<?php

namespace App\Services\Stats;

use App\Models\DailyStatSnapshot;
use App\Models\Vehicle;
use App\Services\Dashboard\WorkDashboardData;
use Carbon\CarbonImmutable;

/**
 * 📅 그날의 숫자 — 무엇을 적는지의 단일 출처 (jin 2026-12-04).
 *
 * 값은 전부 **화면이 쓰는 함수 · 스코프 그대로**(회사 전체) — 🚫 조건을 여기 다시 적지 않는다:
 *   재고 = 재고관리 스코프(`inStock` · `generalStock` · `preShippingStock` · `generalStockOverAge` · `awaitingPurchasePayment`)
 *   미수 · 미지급 = 업무 대시보드 재무 뷰(`WorkDashboardData::moneyOverview`)
 *   진행 단계 = 업무 대시보드 진행 단계 줄(`WorkDashboardData::progressCounts`)
 * 미수는 캐시 칸을 더하므로 05:00 재계산(`vehicles:rebuild-caches`) **뒤에** 적는다(예약 05:30).
 * 지표를 더하려면 `collect()` 와 `TOPICS` 에 한 줄씩 — 지난 날짜에는 값이 없다(그날부터 쌓인다).
 */
class DailyStats
{
    /** 주제 => [지표 이름 => 화면에 보일 이름]. 진행 단계는 단계 이름이 지표 뒤에 붙는다(`progress:매입중`). */
    public const TOPICS = [
        'stock' => [
            'stock_count' => '재고 대수', 'stock_krw' => '재고 매입가 합(원)',
            'general_stock_count' => '일반재고 대수', 'general_stock_krw' => '일반재고 매입가 합(원)',
            'pre_shipping_stock_count' => '선적 전 재고 대수', 'pre_shipping_stock_krw' => '선적 전 재고 매입가 합(원)',
            'general_stock_over_age_count' => '일반재고 중 3개월 넘은 대수',
            'awaiting_purchase_count' => '지급대기 대수', 'awaiting_purchase_krw' => '지급대기 매입가 합(원)',
        ],
        'receivable' => [
            'receivable_count' => '미수 차량 대수', 'receivable_krw' => '미수 합(원)',
            'receivable_before_count' => '선적 전 미수 대수', 'receivable_before_krw' => '선적 전 미수(원)',
            'receivable_after_count' => '선적 후 미수 대수', 'receivable_after_krw' => '선적 후 미수(원)',
            'receivable_grace_count' => '결제대기(유예) 대수', 'receivable_grace_krw' => '결제대기(유예) 미수(원)',
            'receivable_risk_count' => '위험 · 심각 대수', 'receivable_risk_krw' => '위험 · 심각 미수(원)',
            'payable_count' => '매입 미지급 대수', 'payable_krw' => '매입 미지급(원)',
        ],
        'progress' => [],
    ];

    public const STAGES = ['매입중', '매입완료', '말소완료', '판매중', '판매완료', '선적중', '선적완료', '통관중', '통관완료', '거래완료'];

    /** @return array<string, int> 지표 => 값(지금) */
    public static function collect(): array
    {
        $sum = fn ($q) => [(clone $q)->count(), (int) round((float) (clone $q)->sum('purchase_price'))];
        [$stockN, $stockK] = $sum(Vehicle::query()->inStock());
        [$genN, $genK] = $sum(Vehicle::query()->generalStock());
        [$preN, $preK] = $sum(Vehicle::query()->preShippingStock());
        [$awaitN, $awaitK] = $sum(Vehicle::query()->awaitingPurchasePayment());
        $data = app(WorkDashboardData::class);
        $m = $data->moneyOverview(null);

        $out = [
            'stock_count' => $stockN, 'stock_krw' => $stockK, 'general_stock_count' => $genN, 'general_stock_krw' => $genK,
            'pre_shipping_stock_count' => $preN, 'pre_shipping_stock_krw' => $preK,
            'general_stock_over_age_count' => Vehicle::query()->generalStockOverAge()->count(),
            'awaiting_purchase_count' => $awaitN, 'awaiting_purchase_krw' => $awaitK,
            'receivable_count' => (int) $m['receivable_count'], 'receivable_krw' => (int) $m['receivable_krw'],
            'receivable_before_count' => (int) $m['before_count'], 'receivable_before_krw' => (int) $m['before_krw'],
            'receivable_after_count' => (int) $m['after_count'], 'receivable_after_krw' => (int) $m['after_krw'],
            'receivable_grace_count' => (int) $m['grace_count'], 'receivable_grace_krw' => (int) $m['grace_krw'],
            'receivable_risk_count' => (int) $m['risk_count'], 'receivable_risk_krw' => (int) $m['risk_krw'],
            'payable_count' => (int) $m['payable_count'], 'payable_krw' => (int) $m['payable_krw'],
        ];
        foreach ($data->progressCounts(null) as $stage => $count) {
            $out['progress:'.((string) $stage === '' ? '(단계 미계산)' : $stage)] = (int) $count;
        }

        return $out;
    }

    /** 오늘 값을 적는다(같은 날 다시 돌리면 덮어쓴다). 적은 지표 수를 돌려준다. */
    public static function record(?string $date = null): int
    {
        $date ??= now()->toDateString();
        $values = self::collect();
        foreach ($values as $metric => $value) {
            DailyStatSnapshot::query()->updateOrCreate(['snapshot_date' => $date, 'metric' => $metric], ['value' => $value]);
        }

        return count($values);
    }

    /**
     * 한 주제의 날짜별 값 — 기간이 길면 주 단위로 솎는다(가장 최근 날은 늘 포함).
     *
     * @return array{first_recorded:?string, dates:list<string>, metrics:array<string, string>, rows:list<array<string, mixed>>}
     */
    public static function series(string $topic, string $from, string $to): array
    {
        $first = DailyStatSnapshot::query()->min('snapshot_date');
        $base = DailyStatSnapshot::query()->where('snapshot_date', '>=', $from)->where('snapshot_date', '<=', $to.' 23:59:59');
        $base = $topic === 'progress' ? $base->where('metric', 'like', 'progress:%') : $base->whereIn('metric', array_keys(self::TOPICS[$topic]));
        $byDate = $base->orderBy('snapshot_date')->get(['snapshot_date', 'metric', 'value'])->groupBy(fn ($r) => substr((string) $r->snapshot_date, 0, 10));

        $dates = $byDate->keys()->all();
        if (count($dates) > 35) {   // 길면 주 단위(마지막 날 기준으로 7일 간격)
            $last = CarbonImmutable::parse(end($dates));
            $dates = array_values(array_filter($dates, fn ($d) => ((int) abs($last->diffInDays(CarbonImmutable::parse($d)))) % 7 === 0));
        }
        $metrics = self::TOPICS[$topic];
        if ($topic === 'progress') {
            $seen = $byDate->flatten(1)->pluck('metric')->unique()->map(fn ($m) => substr($m, 9))->all();
            foreach (array_merge(array_intersect(self::STAGES, $seen), array_diff($seen, self::STAGES)) as $stage) {
                $metrics['progress:'.$stage] = $stage.' 대수';
            }
        }
        $rows = [];
        foreach ($dates as $d) {
            $vals = $byDate[$d]->pluck('value', 'metric');
            $row = ['date' => $d];
            foreach (array_keys($metrics) as $metric) {
                $row[$metric] = isset($vals[$metric]) ? (int) $vals[$metric] : null;
            }
            $rows[] = $row;
        }

        return ['first_recorded' => $first ? substr((string) $first, 0, 10) : null, 'dates' => $dates, 'metrics' => $metrics, 'rows' => $rows];
    }
}
