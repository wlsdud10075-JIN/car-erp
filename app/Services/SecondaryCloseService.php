<?php

namespace App\Services;

use App\Models\Settlement;
use Illuminate\Support\Facades\DB;

/**
 * 2차 정산 마감 — 정산 화면(단건 · 일괄)과 콘솔 명령(`settlements:close-secondary`)이 같이 쓰는 **단일 출처**.
 *
 * 2026-12-03 (jin «10월 것은 서버에 적용해 줘. 비용대기 → 최종마무리, 이월되게») — 마감 계산이 정산 화면(Volt) 안
 * private 메서드에만 있어서 수백 건을 화면 밖에서 닫을 길이 없었다. 계산을 옮겨 적지 않고 그대로 꺼냈다.
 * 규칙 = `docs/core/money-4-secondary-lock.md` §2.
 */
class SecondaryCloseService
{
    /**
     * 마감을 막는 사유 — null = 마감 가능 / 문자열 = 번역 키.
     * 막는 것은 둘뿐이다: 2차 대기가 아님 · 외화 차인데 판매환율이 없어 환차를 계산할 수 없음. 미수가 남아 있어도 마감된다(jin 10-06).
     */
    public static function blocker(Settlement $settlement): ?string
    {
        if ($settlement->secondary_status !== 'pending') {
            return 'settlement.notify.close_not_pending';
        }
        if ($settlement->computeExchangeDifference() === null) {
            return 'settlement.notify.close_needs_rate';
        }

        return null;
    }

    /**
     * 마감하면 어떻게 되나 — **쓰지 않고** 이월과 건당 재평가를 미리 계산한다 (2026-12-05).
     *
     * 12-03 일괄 마감에서 미리보기는 6건 −162,646 인데 실행은 7건 −212,646 이었다 — 사내직원 건당액이 마감 때 다시 매겨지는
     * 건(10만 → 5만)을 미리보기가 못 봤다. 화면 일괄 마감 창과 콘솔 미리보기가 이 함수를 같이 쓴다.
     * `closeOne()` 과 같은 순서(재평가 → 실지급액 − 지급 때 박제값)이고, 실지급액 accessor 는 2차 상태를 보지 않으므로
     * 재평가된 건당액을 사본에 얹어 읽으면 실행 결과와 같다(가드 `SecondaryClosePreviewTest`).
     *
     * @return array{carry: int, per_unit_from: int|null, per_unit_to: int|null}
     */
    public static function previewClose(Settlement $settlement, bool $withCarryover = true): array
    {
        $out = ['carry' => 0, 'per_unit_from' => null, 'per_unit_to' => null];
        if (! $withCarryover || $settlement->confirmed_snapshot === null) {
            return $out;
        }
        $work = $settlement;
        $retiered = $settlement->retieredPerUnitAtClose();
        if ($retiered !== null && $settlement->per_unit_amount !== null && $retiered !== (int) $settlement->per_unit_amount) {
            $out['per_unit_from'] = (int) $settlement->per_unit_amount;
            $out['per_unit_to'] = $retiered;
            $work = clone $settlement;   // 저장하지 않는 사본 — 관계(차량 · 담당자)는 그대로 물려받는다
            $work->per_unit_amount = $retiered;
        }
        $out['carry'] = (int) $work->actual_payout - (int) ($settlement->confirmed_snapshot['actual_payout'] ?? 0);

        return $out;
    }

    /**
     * 한 건 마감 — 가드는 **호출 전에** `blocker()` 로 통과시킬 것.
     *
     * @param  bool  $withCarryover  false = 이월을 만들지 않는다(사내직원 등급 재평가도 건너뛴다). 화면에는 이 길이 없다 —
     *                               「금액 정리가 이미 끝난 옛 달」을 한 번 닫는 콘솔 명령 전용이다.
     * @return array{0: float|null, 1: int} [환차 KRW, 이월 KRW]
     */
    public static function closeOne(Settlement $settlement, bool $withCarryover = true): array
    {
        // 🧷 마감 저장 → 건당 재평가 → 이월 저장은 한 묶음이다. 중간에 죽으면 「마감됐는데 이월이 없는」 행이 남고 다시 닫을 수 없다.
        return DB::transaction(function () use ($settlement, $withCarryover) {
            // 환차 계산 (2026-07-06 재피벗) — 실입금KRW − baseline(총판매가×판매환율).
            $exchangeDiff = $settlement->computeExchangeDifference();

            // 💱 분해 박제 (jin 2026-10-06) — 마감 **전** 값으로 환차분/비용분을 계산해 함께 저장한다.
            //    마감 뒤엔 `secondaryBreakdown()` 이 이 저장값만 읽는다(미수 남은 차에 뒤늦게 돈이 들어와도 안 움직인다).
            $breakdown = $settlement->secondaryBreakdown();

            $settlement->update([
                'secondary_status' => 'closed',
                'secondary_closed_at' => now(),
                'exchange_difference_krw' => $exchangeDiff,
                'secondary_fx_krw' => $breakdown['fx'] ?? null,
                'secondary_cost_krw' => $breakdown['cost'] ?? null,
            ]);

            // carryover_out_krw = 마감 시점 실지급액(비용 · 환차 모두 반영) − 지급 때 박제한 실지급액.
            // 🚨 지급 스냅샷이 없는 행(엑셀 적재분 · 스크립트 지급분)은 이월을 만들지 않는다 (2026-09-22).
            //    `?? 0` 이면 「마감 실지급액 − 0」= 실지급액 **전액**이 이월로 둔갑해 다음 정산에서 **한 번 더 지급**된다.
            if (! $withCarryover || $settlement->confirmed_snapshot === null) {
                return [$exchangeDiff, 0];
            }
            // 🔁 사내직원 등급 재평가 (jin 2026-10-21 «(나)») — 지급 뒤 총마진이 바뀌어 등급이 넘어갔으면(20만↔10만·0)
            //    마감 때 새 등급으로 다시 매긴다. 차액은 아래 이월(carryover_out)로 → 다음 월정산 「미청산 이월」 줄.
            //    재무가 직접 넣은 건당액·박제 없는 행은 그대로(Settlement::retieredPerUnitAtClose). per_unit_amount 변경은 감사로그에 남는다.
            $fresh = $settlement->fresh(['vehicle.finalPayments', 'vehicle.receivableHistories', 'salesman']);
            $retiered = $fresh->retieredPerUnitAtClose();
            //    ⚠️ 건당액이 빈칸(null)인 옛 지급분은 원래 실시간 등급이라 손댈 것이 없다(채우면 감사로그 소음만 — ssancarerp 224건).
            if ($retiered !== null && $fresh->per_unit_amount !== null && $retiered !== (int) $fresh->per_unit_amount) {
                $fresh->update(['per_unit_amount' => $retiered]);
            }
            $paidSnapshotPayout = (int) ($settlement->confirmed_snapshot['actual_payout'] ?? 0);
            $closedPayout = $settlement->fresh()->actual_payout;
            $carryoverOut = $closedPayout - $paidSnapshotPayout;
            if ($carryoverOut !== 0) {
                $settlement->update(['carryover_out_krw' => $carryoverOut]);
            }

            return [$exchangeDiff, $carryoverOut];
        });
    }
}
