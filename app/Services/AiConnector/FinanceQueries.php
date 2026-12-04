<?php

namespace App\Services\AiConnector;

use App\Models\Setting;
use App\Models\SettlementPayoutBatch;
use App\Models\User;
use App\Services\CapitalStatusService;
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
            'note' => '배치에 저장된 값입니다. 회사 순이익 · 사람별 지급액 · 급여는 제공하지 않습니다 — ERP 「월정산」 화면에서 확인하세요.',
        ];
    }
}
