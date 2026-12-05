<?php

namespace App\Services\Dashboard;

use App\Models\Vehicle;

/**
 * 📊 관리자 대시보드의 월별 추이 · 담당자별 판매 성과 계산 — 화면과 AI 커넥터 도구(`sales_monthly`)가 **같은 함수**를 쓴다
 * (2026-12-04 — 화면 안에 있던 계산을 그대로 꺼냈다. 값 · 조건은 바꾸지 않았다. SKILLS §8 #44 · #45: 옮겨 적지 않는다).
 *
 * ⚠️ 두 숫자의 모집단이 다르다(화면이 원래 그렇다 — 여기서 「맞추지」 않는다):
 *   - 대수(counts) = 그 날짜 칸이 그 달인 차 **전부**(매입취소 차 · 판매가 없는 차 포함).
 *   - 판매금액(sales_krw) = 판매가 × 판매환율(원화 차는 판매가 그대로). 판매가 > 0 · 매입취소 제외 · 환율 없는 외화 차는 0 으로.
 *     운임 · 커미션 · AL 은 안 들어간다 — 총판매가(받을 돈) · 정산 기준액과 다른 숫자다(돈 ③ §1).
 */
class MonthlySalesStats
{
    /**
     * 그 해의 월별 대수(매입일 · 판매일 · B/L 발행일)와 월별 판매금액(원).
     *
     * @param  array<int>|null  $salesmanIds  null = 전체 · 배열 = 그 담당자들만(관리의 담당 범위)
     * @return array{counts: array{purchase: list<int>, sale: list<int>, completed: list<int>}, sales_krw: list<int>}
     */
    public static function monthly(int $year, ?array $salesmanIds): array
    {
        $ids = $salesmanIds;

        $countByMonth = function (string $column) use ($year, $ids): array {
            $buckets = array_fill(1, 12, 0);
            // ⚡ 모델 청크 + Carbon 캐스팅 대신 날짜 문자열만 뽑는다 — 4,700대 × 3열이면 1.1초 → 수십 ms.
            //    드라이버 무관(SQLite 테스트 · MySQL 운영): 'YYYY-MM-DD…' 의 6~7번째 글자가 월이다.
            $dates = Vehicle::query()->cars()
                ->when($ids !== null, fn ($q) => $q->whereIn('salesman_id', $ids))
                ->whereYear($column, $year)
                ->whereNotNull($column)
                ->toBase()
                ->pluck($column);
            foreach ($dates as $d) {
                $m = (int) substr((string) $d, 5, 2);
                if ($m >= 1 && $m <= 12) {
                    $buckets[$m]++;
                }
            }

            return array_values($buckets);
        };

        // 판매가 KRW 환산 합계 — currency=KRW면 sale_price, 외화면 sale_price * exchange_rate.
        // 환율 NULL/0이면 KRW 환산 불가 → 합계에서 제외 (큐 2.5 C1과 동일 정책).
        $salesBuckets = array_fill(1, 12, 0);
        Vehicle::query()->cars()
            ->when($ids !== null, fn ($q) => $q->whereIn('salesman_id', $ids))
            ->whereYear('sale_date', $year)
            ->whereNotNull('sale_date')
            ->where('sale_price', '>', 0)
            ->where('cancel_status', Vehicle::CANCEL_NONE)   // 매입취소 제외 — 판매실적 오염 방지 (jin 2026-07-18)
            ->select('sale_date', 'sale_price', 'currency', 'exchange_rate')
            ->toBase()
            // 🩹 2026-12-04 — 판매일만으로 줄을 세우면 같은 날짜의 차가 1,000대 묶음 경계에서 겹치거나 빠진다(§8 #92).
            //    운영 실측 ssancarerp 2026년: 화면 합 107,498,840,503 ↔ 실제 107,454,727,425(4,411만 원 많음). id 를 붙여 순서를 고정한다.
            ->orderBy('sale_date')->orderBy('id')
            ->chunk(1000, function ($rows) use (&$salesBuckets) {
                // ⚡ toBase() — 모델 hydration 과 Carbon 캐스팅 없이 월은 문자열에서 자른다(값은 같다).
                foreach ($rows as $r) {
                    $m = (int) substr((string) $r->sale_date, 5, 2);
                    if ($m < 1 || $m > 12) {
                        continue;
                    }
                    $krw = $r->currency === 'KRW'
                        ? (int) $r->sale_price
                        : ($r->exchange_rate > 0 ? (int) ($r->sale_price * $r->exchange_rate) : 0);
                    $salesBuckets[$m] += $krw;
                }
            });

        return [
            'counts' => [
                'purchase' => $countByMonth('purchase_date'),
                'sale' => $countByMonth('sale_date'),
                'completed' => $countByMonth('bl_issue_date'),  // TODO: 정식 거래완료일 컬럼 도입 시 교체
            ],
            'sales_krw' => array_values($salesBuckets),
        ];
    }

    /**
     * 담당자별 판매 대수 · 판매금액(원) — 판매금액이 큰 순. 날짜 칸($column)이 기간 안이고 판매가 > 0 · 매입취소 제외 · 담당자 없는 차 제외.
     *
     * @param  array<int>|null  $salesmanIds
     * @return array<int, array{count:int, total_krw:int}> salesman_id => 집계
     */
    public static function bySalesman(string $column, ?string $from, ?string $to, ?array $salesmanIds): array
    {
        $aggregates = [];

        Vehicle::query()->cars()
            ->when($salesmanIds !== null, fn ($q) => $q->whereIn('salesman_id', $salesmanIds))
            ->when($from, fn ($q) => $q->where($column, '>=', $from))
            ->when($to, fn ($q) => $q->where($column, '<=', $to))
            ->whereNotNull('salesman_id')
            ->where('sale_price', '>', 0)
            ->where('cancel_status', Vehicle::CANCEL_NONE)   // 매입취소 제외 — 인원별 판매실적 오염 방지 (jin 2026-07-18)
            ->select('salesman_id', 'sale_price', 'currency', 'exchange_rate')
            ->chunk(1000, function ($rows) use (&$aggregates) {
                foreach ($rows as $r) {
                    $krw = $r->currency === 'KRW'
                        ? (int) $r->sale_price
                        : ($r->exchange_rate > 0 ? (int) ($r->sale_price * $r->exchange_rate) : 0);
                    $id = $r->salesman_id;
                    if (! isset($aggregates[$id])) {
                        $aggregates[$id] = ['count' => 0, 'total_krw' => 0];
                    }
                    $aggregates[$id]['count']++;
                    $aggregates[$id]['total_krw'] += $krw;
                }
            });

        uasort($aggregates, fn ($a, $b) => $b['total_krw'] <=> $a['total_krw']);

        return $aggregates;
    }

    /**
     * 판매를 한 칸(바이어 · 도착항 등)으로 묶은 대수 · 판매금액(원) — 금액 큰 순. AI 커넥터 도구용(2026-12-04).
     * 모집단 = `monthly()` 의 판매금액과 **같다**(판매일이 기간 안 · 판매가 > 0 · 매입취소 제외 · 환율 없는 외화 차는 0 원) — 그래서 묶음의 합 = 그 기간 월별 판매금액의 합.
     * 그 칸이 빈 차는 키 0 으로 모은다(빼지 않는다 — 합이 맞아야 한다).
     *
     * @return array<int, array{count:int, total_krw:int}> 묶는 칸의 id(빈 값 = 0) => 집계
     */
    public static function salesGrouped(string $groupColumn, string $from, string $to): array
    {
        $aggregates = [];
        Vehicle::query()->cars()
            ->where('sale_date', '>=', $from)->where('sale_date', '<=', $to.' 23:59:59')
            ->where('sale_price', '>', 0)
            ->where('cancel_status', Vehicle::CANCEL_NONE)
            ->select('id', $groupColumn, 'sale_price', 'currency', 'exchange_rate')
            ->toBase()
            ->orderBy('id')
            ->chunk(1000, function ($rows) use (&$aggregates, $groupColumn) {
                foreach ($rows as $r) {
                    $krw = $r->currency === 'KRW'
                        ? (int) $r->sale_price
                        : ($r->exchange_rate > 0 ? (int) ($r->sale_price * $r->exchange_rate) : 0);
                    $id = (int) ($r->{$groupColumn} ?? 0);
                    $aggregates[$id] ??= ['count' => 0, 'total_krw' => 0];
                    $aggregates[$id]['count']++;
                    $aggregates[$id]['total_krw'] += $krw;
                }
            });
        uasort($aggregates, fn ($a, $b) => $b['total_krw'] <=> $a['total_krw']);

        return $aggregates;
    }

    /**
     * 그 해의 월별 매입가 합(원) — 모집단은 `monthly()` 의 매입 대수와 같다(매입일이 그 달인 차 전부 · 매입취소 차 포함). 매도비는 안 들어간다.
     *
     * @return array{krw: list<int>, cancelled_count: int, cancelled_krw: int}
     */
    public static function purchaseKrwByMonth(int $year): array
    {
        $buckets = array_fill(1, 12, 0);
        $cancelledCount = 0;
        $cancelledKrw = 0;
        $rows = Vehicle::query()->cars()->whereYear('purchase_date', $year)->whereNotNull('purchase_date')
            ->toBase()->get(['purchase_date', 'purchase_price', 'cancel_status']);
        foreach ($rows as $r) {
            $m = (int) substr((string) $r->purchase_date, 5, 2);
            if ($m < 1 || $m > 12) {
                continue;
            }
            $buckets[$m] += (int) $r->purchase_price;
            if ($r->cancel_status !== Vehicle::CANCEL_NONE) {
                $cancelledCount++;
                $cancelledKrw += (int) $r->purchase_price;
            }
        }

        return ['krw' => array_values($buckets), 'cancelled_count' => $cancelledCount, 'cancelled_krw' => $cancelledKrw];
    }
}
