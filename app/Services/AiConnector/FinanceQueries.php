<?php

namespace App\Services\AiConnector;

use App\Models\Salesman;
use App\Models\Setting;
use App\Models\SettlementPayoutBatch;
use App\Models\User;
use App\Services\CapitalStatusService;
use App\Services\Payout\BatchPayoutBreakdown;
use Illuminate\Support\Carbon;

/**
 * 🤖 AI 커넥터 — 재무 조회 (jin 2026-12-04 «금액적인 것도 권한대로의 역할대로 열면 어때 … ERP 의 권한 역할 그대로»).
 *
 * **도구마다 그 화면의 ERP 권한 함수를 그대로 쓴다** — 화면에서 보는 사람은 AI 로도 보고, 못 보는 사람은 못 본다. AI 앱의 종류 · 요금제는 보지 않는다.
 *  - 자금 현황 = 관리자 대시보드 자금 손익 · 대표 주간 자금보고와 같은 값. 권한 = `canViewCapital()`(지금 = 최고 · 시스템관리자).
 *    `CapitalStatusService::derive()`(청산가치 · 순자산 공식의 단일 출처)를 그대로 부른다.
 *  - 월정산 내역 = 「월정산」 화면을 보는 사람(`canSeeStaffPayout()` — 기능설정 지정, 저장 전엔 관리 이상). 내수직원 월정산 배치는 `canSeeDomesticPayout()` 인 사람에게만 섞는다.
 *    배치에 **저장된 값**(총 지급액 · 건수 · 상태)만. 🚫 회사 순이익은 싣지 않는다 — 카드 · 대시보드 · 월결산 알림톡이 서로 다르게 조립한다
 *    (`docs/core/money-5-payout-batch.md` §9). 네 번째 조립을 만들지 않으려고 뺐다.
 * 🚫 급여 · 사람별 지급액은 내보내지 않는다(개인 금액 — 화면도 칸별로 볼 사람을 따로 지정한다).
 * 권한 판정을 여기 옮겨 적지 않는다 — 화면이 쓰는 `User::can*()` 를 부른다. 화면의 권한이 바뀌면 여기도 같이 바뀐다.
 */
class FinanceQueries
{
    public function canSeeCapital(User $user): bool
    {
        return $user->canViewCapital();
    }

    public function canSeePayouts(User $user): bool
    {
        return $user->canSeeStaffPayout() || $this->canSeeDomestic($user);
    }

    private function canSeeDomestic(User $user): bool
    {
        return Setting::domesticPayoutEnabled() && $user->canSeeDomesticPayout();
    }

    /** 자금 현황 — 가장 최근에 통장 마감잔액을 입력한 날 기준. */
    public function capital(User $user): array
    {
        if (! $this->canSeeCapital($user)) {
            return ['error' => '자금 현황을 볼 권한이 없습니다(ERP 관리자 대시보드의 자금 손익과 같은 권한입니다).'];
        }
        $svc = app(CapitalStatusService::class);
        $d = $svc->derive($svc->latest());
        if (empty($d['has_data'])) {
            return ['note' => '입력된 통장 마감잔액이 없어 자금 현황을 계산할 수 없습니다.'];
        }
        $rows = [
            ['통장 현금(원화 환산)', $d['cash_krw']], ['선적 전 재고', $d['inventory_krw']], ['미판매 재고', $d['unsold_inventory_krw']],
            ['판매 미수(입력 시점 환율)', $d['receivable_krw']], ['경매 보증금', $d['auction_deposit_krw']], ['선수금(선적 전에 받은 대금)', $d['advance_payment_krw']],
            ['매입 미지급', $d['payable_krw']], ['가수금(갚을 돈)', $d['advance_krw']],
            ['총자산', $d['total_assets_krw']], ['부채', $d['liabilities_krw']], ['순자산(자본)', $d['working_capital_krw']], ['청산가치', $d['liquidation_krw']],
            ['투입 원금', $d['principal_krw']], ['손익 — 미수를 정상 회수할 때(순자산 − 원금)', $d['net_profit_krw']], ['손익 — 미수를 못 받는 최악 가정(청산가치 − 원금)', $d['profit_krw']],
        ];

        return [
            'as_of' => Carbon::parse($d['date'])->toDateString(),
            'basis' => '통장 마감잔액을 입력한 날의 값입니다(매일 자동이 아님 — 입력한 날만 있음). 공식: 총자산 = 통장현금 + 미판매재고 + 미수 + 경매보증금 / 부채 = 미지급 + 가수금 / 순자산 = 총자산 − 부채 / 청산가치 = 통장현금 + 선적전재고 − 선수금 + 경매보증금 − 미지급 − 가수금(미수 제외).',
            'bank' => ['krw' => $d['balance_krw'], 'usd' => $d['balance_usd'], 'eur' => $d['balance_eur'], 'fx_usd' => $d['fx_usd'], 'fx_eur' => $d['fx_eur']],
            'items' => array_map(fn ($r) => ['item' => $r[0], 'krw' => $r[1] === null ? null : (int) $r[1]], $rows),
            'excel' => ExcelSpec::sheet('자금현황', '자금현황', 'items', [['item', '항목', 'text'], ['krw', '금액(원)', 'num']]),
            'note' => '대표 주간 자금보고 · 관리자 대시보드 자금 손익과 같은 값입니다. 회사 내부 재무 정보이니 다루는 곳에 주의하세요.',
        ];
    }

    /**
     * 급여 합계를 보여 줘도 되나 — 화면은 급여를 칸별(사내직원 · 검차 · 관리 … )로 볼 사람을 따로 지정한다(`canSeePayrollCategory`).
     * 합계는 모든 칸이 섞인 숫자라 **사내 월정산에 실리는 칸을 전부 볼 수 있는 사람**에게만 준다(jin 2026-12-04). 내수직원 칸은 따로 결재돼 여기 급여에 안 들어가므로 보지 않는다.
     */
    public function canSeePayrollTotals(User $user): bool
    {
        foreach (array_keys(Salesman::PAYROLL_VIEW_CATEGORIES) as $category) {
            if ($category !== 'domestic' && ! $user->canSeePayrollCategory($category)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 💸 월정산 송금 구성 — 최근 N 회차를 나란히 (jin 2026-12-04 «정산 건수는 줄었는데 급여 포함 송금액은 왜 같으냐 … 지난달 대비 · 6개월 증감을 묻는다»).
     *
     * 숫자 = 「월정산」 화면 카드와 **같은 것**이다: 승인된 회차는 승인 때 박제(`breakdown_snapshot`), 결재 중인 회차는 지금 값(`BatchPayoutBreakdown::forBatch`).
     * 사람별 줄을 종류별로 더한다 — 정산 실지급 + 조정 6종 + 급여 + 헤이맨 정산금 = 송금 총액(`transfer_total`). 안 맞으면 `unexplained_krw` 로 그대로 보여 준다(추정하지 않는다).
     * 🚫 사람별 금액 · 회사 순이익은 싣지 않는다. 급여 합계는 `canSeePayrollTotals` 인 사람에게만 — 아닌 사람에게는 급여와 송금 총액을 둘 다 뺀다(빼기로 급여가 드러나지 않게).
     * 🚫 박제가 없는 옛 승인 배치는 여기서 박제하지 않는다(커넥터는 읽기 전용) — 지금 값으로 계산하고 표시한다.
     */
    public function payoutComposition(User $user, int $months = 2): array
    {
        if (! $user->canSeeStaffPayout()) {
            return ['error' => '월정산 송금 구성을 볼 권한이 없습니다(ERP 「월정산」 화면과 같은 권한입니다).'];
        }
        $months = max(1, min(6, $months));   // 결재 중인 회차는 부를 때마다 다시 계산한다 — 한 번에 6회차까지
        $withPayroll = $this->canSeePayrollTotals($user);
        $statusLabel = [SettlementPayoutBatch::STATUS_PENDING => '결재 진행 중(지금 값 — 승인 전이라 바뀔 수 있음)', SettlementPayoutBatch::STATUS_APPROVED => '승인 완료(승인 때 고정된 값)'];
        $live = [SettlementPayoutBatch::STATUS_PENDING, SettlementPayoutBatch::STATUS_APPROVED];
        $batches = SettlementPayoutBatch::query()->monthly()->whereIn('status', $live)->orderByDesc('month')->orderByDesc('id')->get()
            ->unique('month')->take($months)->values();

        $rows = [];
        foreach ($batches as $b) {
            $fixed = $b->status === SettlementPayoutBatch::STATUS_APPROVED && is_array($b->breakdown_snapshot) && isset($b->breakdown_snapshot['people']);
            $bd = $fixed ? $b->breakdown_snapshot : BatchPayoutBreakdown::forBatch($b);
            $people = (array) ($bd['people'] ?? []);
            $sum = fn (string $key): int => (int) array_sum(array_map(fn ($p) => (int) ($p[$key] ?? 0), $people));
            $settlement = (int) array_sum(array_map(fn ($p) => (int) array_sum(array_column((array) ($p['vehicles'] ?? []), 'actual_payout')), $people));
            $payroll = $sum('payroll');
            $items = [
                'settlement_payout_krw' => $settlement,
                'adj_carryover_krw' => $sum('adj_carry'),
                'adj_manual_krw' => $sum('adj_manual'),
                'adj_incentive_krw' => $sum('incentive'),
                'adj_extra_krw' => $sum('adj_extra'),
                'adj_held_release_krw' => $sum('adj_held'),
                'adj_deposit_return_krw' => $sum('adj_deposit'),
                'heyman_settlement_krw' => $sum('heyman_pay'),
            ];
            $transfer = (int) ($bd['totals']['transfer_total'] ?? 0);
            $others = SettlementPayoutBatch::query()->where('month', $b->month)->where('status', SettlementPayoutBatch::STATUS_APPROVED);
            $row = [
                'month' => (string) $b->month,
                'pay_due' => Carbon::parse($b->month.'-01')->addMonth()->format('Y-m').'-10 무렵',
                'status' => ($statusLabel[$b->status] ?? (string) $b->status).($b->status === SettlementPayoutBatch::STATUS_APPROVED && ! $fixed ? ' · 고정값이 없어 지금 값으로 계산' : ''),
                'settlement_count' => (int) array_sum(array_map(fn ($p) => (int) ($p['count'] ?? 0), $people)),
                'batch_total_krw' => (int) $b->total_payout,
            ] + $items;
            // 👥 인원 — 그 회차 카드에 실린 사람 수(유형별). 금액이 아니라 누구에게나 준다.
            $byType = [];
            foreach ($people as $p) {
                $label = (string) ($p['type_label'] ?? $p['type'] ?? '기타');
                $byType[$label] = ($byType[$label] ?? 0) + 1;
            }
            $row['headcount'] = count($people);
            $row['headcount_by_type'] = implode(' · ', array_map(fn ($k, $v) => $k.' '.$v.'명', array_keys($byType), $byType));
            if ($withPayroll) {
                $approved = $b->status === SettlementPayoutBatch::STATUS_APPROVED;
                $held = $approved ? (int) $b->holdsBySalesman()->flatten()->sum('amount_krw') : 0;
                $extra = $approved ? (int) $b->extrasBySalesman()->flatten()->sum('amount_krw') : 0;
                $row += [
                    'payroll_krw' => $payroll,
                    'transfer_total_krw' => $transfer,
                    'unexplained_krw' => $transfer - array_sum($items) - $payroll,
                    'of_which_pension_krw' => (int) ($bd['totals']['pension_total'] ?? 0),
                    'held_after_approval_krw' => $held,
                    'extra_after_approval_krw' => $extra,
                    'actual_transfer_krw' => $transfer - $held + $extra,
                    // 💼 회사 순이익 = **월정산 카드가 보여 주는 값 그대로**(jin 2026-12-04 «월정산 카드 기준으로 실어 줘») — 식은 카드 합계 띠(`components/payout/totals`)와 같다:
                    //    카드 합계 − 월정산 밖 추가 지급 + 같은 달 퇴사 정산 회사 몫 + 지급 대상 아님 계정의 회사 몫. 🚫 다른 조립(대시보드 · 월결산 알림톡)을 섞지 않는다(돈 ⑤ §9).
                    //    옛 퇴사 배치에 박제가 없으면 계산이 저장을 시도한다 → 읽기 전용이라 막히고, 그때는 값을 비운다.
                    'company_net_krw' => Setting::isKaraba() || ! isset($bd['totals']['company_net']) ? null : rescue(
                        fn () => (int) $bd['totals']['company_net'] - ($approved ? $b->extraPaidOutsideTotal() : 0) + $b->leaverCompanyNet() + $b->excludedCompanyNet(), null, false),
                ];
            }
            $row['separate_leaver_batches_krw'] = (int) (clone $others)->where('kind', SettlementPayoutBatch::KIND_LEAVER)->sum('total_payout');
            if ($this->canSeeDomestic($user)) {
                $row['separate_domestic_batch_krw'] = (int) (clone $others)->where('kind', SettlementPayoutBatch::KIND_DOMESTIC)->sum('total_payout');
            }
            $rows[] = $row;
        }
        $columns = [['month', '귀속월', 'text'], ['pay_due', '지급', 'text'], ['status', '상태', 'text'], ['settlement_count', '정산 건수', 'num'], ['batch_total_krw', '정산 · 조정 승인액(원)', 'num'],
            ['settlement_payout_krw', '정산 실지급(원)', 'num'], ['adj_carryover_krw', '이월(원)', 'num'], ['adj_manual_krw', '수기 조정 · 손실(원)', 'num'], ['adj_incentive_krw', '추가 인센티브(원)', 'num'],
            ['adj_extra_krw', '앞 달 지급추가분(원)', 'num'], ['adj_held_release_krw', '앞 달 지급보류분(원)', 'num'], ['adj_deposit_return_krw', '예치금 반환(원)', 'num'], ['heyman_settlement_krw', '헤이맨 정산금(원)', 'num'], ['headcount', '인원', 'num'], ['headcount_by_type', '유형별 인원', 'text']];
        if ($withPayroll) {
            array_push($columns, ['payroll_krw', '급여(원)', 'num'], ['transfer_total_krw', '송금 총액(원)', 'num'], ['unexplained_krw', '미설명 차액(원)', 'num'], ['of_which_pension_krw', '그중 퇴직연금 전환(원)', 'num'],
                ['held_after_approval_krw', '승인 뒤 지급보류(원)', 'num'], ['extra_after_approval_krw', '승인 뒤 지급추가(원)', 'num'], ['actual_transfer_krw', '실제 송금액(원)', 'num'], ['company_net_krw', '회사 순이익(원)', 'num']);
        }

        return [
            'months' => $rows,
            'payroll_included' => $withPayroll,
            'basis' => [
                'source' => 'ERP 「월정산」 화면의 카드와 같은 값입니다. 승인된 회차는 승인 때 고정된 값, 결재 중인 회차는 지금 값입니다 — status 를 같이 알려 주고, 고정값과 진행 중인 값을 비교할 때는 그 점을 밝히세요.',
                'batch_total_krw' => '정산 · 조정 승인액 = 정산 실지급 + 조정 6종(이월 · 수기/손실 · 인센티브 · 지급추가분 · 지급보류분 · 예치금 반환). 결재 금액이 이것이고, 급여 · 헤이맨 정산금은 들어 있지 않습니다.',
                'transfer_total_krw' => '송금 총액(통장에서 나갈 돈) = 정산 · 조정 승인액의 항목들 + 급여 + 헤이맨 정산금. 퇴직연금 전환액은 사람 통장 대신 퇴직연금으로 가는 몫으로 송금 총액 안에 들어 있습니다(of_which — 따로 더하지 않습니다).',
                'payroll_krw' => '그 달 급여 지급합계(사내직원 · 검차 · 관리 등 — 사내직원의 「판매수당」 줄은 정산금과 같은 돈이라 뺀 값). 내수직원 급여는 따로 결재돼 여기 없습니다.',
                'actual_transfer_krw' => '실제 송금액 = 송금 총액 − 승인 뒤 지급보류 + 승인 뒤 지급추가(월정산 화면의 「실제 송금액」).',
                'company_net_krw' => '회사 순이익 = 월정산 화면 카드에 보이는 값 그대로입니다(카드 합계 − 월정산 밖 추가 지급 + 같은 달 퇴사 정산의 회사 몫 + 지급 대상이 아닌 계정의 정산 회사 몫). 관리자 대시보드 · 월결산 알림톡의 회사이익과는 세는 범위가 달라 숫자가 다를 수 있습니다. 결재 중인 회차는 지금 값이라 바뀔 수 있고, 값이 비어 있으면 계산할 수 없는 회차입니다.',
                'headcount' => '그 회차 월정산 카드에 실린 사람 수(정산 · 조정 · 그 달 급여가 있는 사람). 내수직원은 따로 결재돼 여기 없습니다.',
                'unexplained_krw' => '송금 총액 − 위 항목 합. 0 이 아니면 항목으로 설명되지 않는 차액입니다 — 추정하지 말고 그대로 알려 주세요.',
                'separate' => '같은 달의 퇴사 정산 · 내수직원 월정산은 따로 결재 · 지급되어 송금 총액에 들어 있지 않습니다(승인된 것의 결재 금액만 참고로 싣습니다).',
                'settlement_count' => '정산 건수가 줄어도 송금 총액이 비슷할 수 있습니다 — 급여는 건수와 무관하고, 정산 실지급은 건수가 아니라 건별 금액(프리랜서 비율 정산은 마진에 비례)으로 정해집니다. 어느 항목이 얼마나 움직였는지는 두 달의 항목별 차이로 답하세요.',
            ],
            'how_to_compare' => '두 달 비교 · 여러 달 추이를 물으면 months 의 값으로 항목별 증감과 증감률을 직접 계산해 표로 보여 주세요(계산은 여기 값으로만). 항목별 증감의 합 = 송금 총액의 증감이어야 합니다.',
            'excel' => ExcelSpec::sheet('월정산송금구성', '월정산송금구성', 'months', $columns),
            'caveats' => array_values(array_filter([
                $withPayroll ? null : '급여 합계와 송금 총액은 급여 칸을 전부 볼 수 있는 사람에게만 제공합니다 — 이 계정에는 급여를 뺀 구성만 보입니다.',
                '사람별 금액은 이 도구에 없습니다 — 담당자별 정산 실지급은 settlement_by_salesman, 급여는 ERP 「월정산」 화면에서 확인하세요.',
            ])),
        ];
    }

    /** 내수직원 월정산 구성을 볼 수 있나 — 볼 사람으로 지정된 사람 + 최고관리자 이상(jin 2026-12-04). 회사 토글이 꺼져 있으면 아무도. */
    public function canSeeDomesticComposition(User $user): bool
    {
        return Setting::domesticPayoutEnabled() && ($user->canSeeDomesticPayout() || $user->isAdmin());
    }

    /**
     * 🧾 내수직원 월정산 구성 — 최근 N 달을 나란히(결재 상태 · 지급 총액 · 인원 · 평가수수료 표 합계 · 총 회사수익). 사람별 금액은 싣지 않는다.
     * 합계 항목 · 회사수익 = 월정산 카드의 내수 합계 줄과 같은 함수(`BatchPayoutBreakdown::domesticFeeTotalForMonth` · `domesticProfitForMonth`) — 지금 표 기준이다.
     */
    public function domesticComposition(User $user, int $months = 3): array
    {
        if (! $this->canSeeDomesticComposition($user)) {
            return ['error' => '내수직원 월정산을 볼 권한이 없습니다(볼 사람으로 지정된 사람과 최고관리자 이상이 봅니다).'];
        }
        $months = max(1, min(12, $months));
        $label = [SettlementPayoutBatch::STATUS_PENDING => '결재 진행 중', SettlementPayoutBatch::STATUS_APPROVED => '승인 완료'];
        $batches = SettlementPayoutBatch::query()->where('kind', SettlementPayoutBatch::KIND_DOMESTIC)->whereIn('status', array_keys($label))
            ->orderByDesc('month')->orderByDesc('id')->get()->unique('month')->take($months)->values();
        $rows = $batches->map(function (SettlementPayoutBatch $b) use ($label) {
            $people = is_array($b->breakdown_snapshot) ? ($b->breakdown_snapshot['people'] ?? null) : null;
            $fee = BatchPayoutBreakdown::domesticFeeTotalForMonth((string) $b->month);

            return [
                'month' => (string) $b->month,
                'status' => $label[$b->status],
                'payout_total_krw' => (int) $b->total_payout,
                'headcount' => is_array($people) ? count($people) : BatchPayoutBreakdown::domesticIdsOf($b)->count(),
                'company_profit_krw' => BatchPayoutBreakdown::domesticProfitForMonth((string) $b->month),
                'fee_table_totals' => implode(' · ', array_map(fn ($i) => $i['label'].' '.(is_numeric($i['value']) ? number_format((float) $i['value']) : (string) $i['value']), (array) ($fee['items'] ?? []))),
            ];
        })->all();

        return [
            'months' => $rows,
            'basis' => '내수직원 월정산은 사내직원 월정산과 따로 결재 · 지급됩니다. payout_total_krw = 결재 금액(내수직원 급여 합), headcount = 그 달 평가수수료 표가 있는 내수직원 수, company_profit_krw = 평가수수료 표의 「총 회사수익」 합(평가사 지급 뒤 값 — 사내 월정산 카드의 회사 순이익에 더해지는 숫자), fee_table_totals = 표의 열 합계(지금 표 기준).',
            'how_to_compare' => '달별 증감과 증감률은 months 의 값으로 직접 계산해 표로 보여 주세요. 사내직원 월정산과 비교할 때는 payout_composition 의 headcount · 금액과 나란히 놓습니다.',
            'excel' => ExcelSpec::sheet('내수직원월정산', '내수직원월정산', 'months', [['month', '귀속월', 'text'], ['status', '상태', 'text'], ['payout_total_krw', '지급 총액(원)', 'num'],
                ['headcount', '인원', 'num'], ['company_profit_krw', '총 회사수익(원)', 'num'], ['fee_table_totals', '표 합계 항목', 'text']]),
            'caveats' => ['사람별 금액은 제공하지 않습니다 — ERP 「내수직원 월정산」 화면에서 확인하세요.'],
        ];
    }

    /** 월정산 · 퇴사 정산 · 내수직원 월정산 배치 — 저장된 값만(최근 것부터). */
    public function payoutBatches(User $user, int $limit = 12): array
    {
        if (! $this->canSeePayouts($user)) {
            return ['error' => '월정산 내역을 볼 권한이 없습니다(ERP 「월정산」 화면과 같은 권한입니다).', 'batches' => []];
        }
        $kind = [SettlementPayoutBatch::KIND_MONTH => '월정산', SettlementPayoutBatch::KIND_LEAVER => '퇴사 정산', SettlementPayoutBatch::KIND_DOMESTIC => '내수직원 월정산'];
        $status = [SettlementPayoutBatch::STATUS_PENDING => '결재 중', SettlementPayoutBatch::STATUS_APPROVED => '승인 · 지급', SettlementPayoutBatch::STATUS_REJECTED => '반려', SettlementPayoutBatch::STATUS_CANCELLED => '취소'];
        // 화면과 같게 가른다 — 사내직원 월정산(월정산 · 퇴사 정산)과 내수직원 월정산은 볼 사람이 따로다.
        $kinds = array_merge(
            $user->canSeeStaffPayout() ? [SettlementPayoutBatch::KIND_MONTH, SettlementPayoutBatch::KIND_LEAVER] : [],
            $this->canSeeDomestic($user) ? [SettlementPayoutBatch::KIND_DOMESTIC] : [],
        );
        $batches = SettlementPayoutBatch::query()->whereIn('kind', $kinds)->orderByDesc('month')->orderByDesc('id')->limit(max(1, min(36, $limit)))->get();

        return [
            'batches' => $batches->map(fn (SettlementPayoutBatch $b) => [
                'month' => (string) $b->month, 'kind' => $kind[$b->kind] ?? (string) $b->kind, 'status' => $status[$b->status] ?? (string) $b->status,
                'total_payout_krw' => (int) $b->total_payout, 'settlement_count' => (int) $b->settlement_count,
                'submitted' => optional($b->submitted_at)->toDateString(), 'decided' => optional($b->decided_at)->toDateString(),
                'finalized' => optional($b->finalized_at)->toDateString(),
            ])->all(),
            'excel' => ExcelSpec::sheet('월정산내역', '월정산내역', 'batches', [
                ['month', '귀속월', 'text'], ['kind', '종류', 'text'], ['status', '상태', 'text'], ['total_payout_krw', '총 지급액(원)', 'num'],
                ['settlement_count', '정산 건수', 'num'], ['submitted', '제출일', 'date'], ['decided', '결재일', 'date'], ['finalized', '최종 확정일', 'date'],
            ]),
            'note' => '배치에 저장된 결재 금액(정산 + 조정)입니다 — 급여 · 헤이맨 정산금은 들어 있지 않습니다. 급여 포함 송금 총액 · 항목별 구성 · 달별 비교는 payout_composition 도구를 쓰세요. 회사 순이익 · 사람별 지급액은 제공하지 않습니다.',
        ];
    }
}
