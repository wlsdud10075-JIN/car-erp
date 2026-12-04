<?php

namespace App\Services\AiConnector;

use App\Models\Salesman;
use App\Models\User;
use App\Services\Dashboard\MonthlySalesStats;

/**
 * 🤖 AI 커넥터 — 월별 판매 통계 (jin 2026-12-04 — 첫날 최고관리자 · 시스템관리자가 둘 다 물었는데 도구가 없었다).
 *
 * 숫자 = **관리자 대시보드의 월별 추이 · 담당자별 판매 성과와 같은 함수**(`MonthlySalesStats`). 권한도 그 화면 그대로(`canViewAdminDashboard` = 최고 · 시스템관리자).
 * 🚫 여기서 조건을 다시 적지 않는다. 마진 · 정산액 · 회사이익은 싣지 않는다(조립이 여러 갈래 — 돈 ⑤ §9).
 */
class SalesQueries
{
    public function canSee(User $user): bool
    {
        return $user->canViewAdminDashboard();
    }

    public function monthly(User $user, ?int $year = null): array
    {
        if (! $this->canSee($user)) {
            return ['error' => '월별 판매 통계를 볼 권한이 없습니다(ERP 관리자 대시보드와 같은 권한입니다).'];
        }
        $thisYear = (int) now()->year;
        $year = $year === null || $year < 2000 || $year > $thisYear + 1 ? $thisYear : $year;

        // 이 도구를 쓰는 사람(최고 · 시스템관리자)은 화면에서도 전체 범위다(대시보드 `managerScopeSalesmanIds()` = null).
        $cur = MonthlySalesStats::monthly($year, null);
        $prev = MonthlySalesStats::monthly($year - 1, null);

        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $months[] = [
                'month' => sprintf('%04d-%02d', $year, $i + 1),
                'purchase_count' => $cur['counts']['purchase'][$i],
                'sale_count' => $cur['counts']['sale'][$i],
                'bl_issued_count' => $cur['counts']['completed'][$i],
                'sales_krw' => $cur['sales_krw'][$i],
                'prev_year_sale_count' => $prev['counts']['sale'][$i],
                'prev_year_sales_krw' => $prev['sales_krw'][$i],
            ];
        }

        $agg = array_slice(MonthlySalesStats::bySalesman('sale_date', "{$year}-01-01", "{$year}-12-31", null), 0, 10, true);
        $names = Salesman::whereIn('id', array_keys($agg))->pluck('name', 'id');
        $bySalesman = [];
        foreach ($agg as $id => $a) {
            $bySalesman[] = ['salesman' => (string) ($names[$id] ?? '(삭제된 담당자)'), 'sale_count' => $a['count'], 'sales_krw' => $a['total_krw'],
                'avg_krw' => $a['count'] > 0 ? (int) ($a['total_krw'] / $a['count']) : 0];
        }

        return [
            'year' => $year,
            'basis' => [
                'sale_count' => '판매일이 그 달인 차량 대수(관리자 대시보드 「월별 추이」와 같음 — 매입취소 차 · 판매가를 아직 안 넣은 차도 판매일이 있으면 셉니다).',
                'sales_krw' => '판매가 × 판매환율의 합(원화 차는 판매가 그대로). 판매가가 있는 차만 · 매입취소 차 제외 · 환율이 없는 외화 차는 0 원으로 들어갑니다. 운임 · 커미션 등 부대 금액은 포함하지 않습니다 — 「총판매가(받을 돈)」나 「정산 기준액」과 다른 숫자입니다.',
                'purchase_count' => '매입일이 그 달인 차량 대수.',
                'bl_issued_count' => 'B/L 발행일이 그 달인 차량 대수.',
                'by_salesman' => '그 해 판매일 기준 · 판매가가 있는 차 · 매입취소 제외 · 담당자 없는 차 제외 · 판매금액 큰 순 10명.',
            ],
            'months' => $months,
            'sale_count_total' => array_sum($cur['counts']['sale']),
            'sales_krw_total' => array_sum($cur['sales_krw']),
            'prev_year_sale_count_total' => array_sum($prev['counts']['sale']),
            'prev_year_sales_krw_total' => array_sum($prev['sales_krw']),
            'by_salesman' => $bySalesman,
            'excel' => [
                'months' => ExcelSpec::sheet('월별판매통계', '월별판매통계', 'months', [
                    ['month', '월', 'text'], ['purchase_count', '매입 대수', 'num'], ['sale_count', '판매 대수', 'num'], ['bl_issued_count', 'B/L 발행 대수', 'num'],
                    ['sales_krw', '판매금액(원)', 'num'], ['prev_year_sale_count', '전년 판매 대수', 'num'], ['prev_year_sales_krw', '전년 판매금액(원)', 'num'],
                ]),
                'by_salesman' => ExcelSpec::sheet('담당자별판매', '담당자별판매', 'by_salesman', [
                    ['salesman', '담당자', 'text'], ['sale_count', '판매 대수', 'num'], ['sales_krw', '판매금액(원)', 'num'], ['avg_krw', '대당 평균(원)', 'num'],
                ]),
            ],
            'caveats' => [
                '아직 오지 않은 달은 0 입니다. 이번 달은 오늘까지 입력된 값입니다.',
                '마진 · 정산액 · 회사이익은 이 도구에 없습니다 — ERP 관리자 대시보드 · 월정산 화면에서 확인하세요.',
            ],
        ];
    }
}
