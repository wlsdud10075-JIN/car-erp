<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Settlement;
use App\Models\User;
use App\Services\SecondaryCloseService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;

/**
 * 2차 정산 일괄 마감 — 화면과 **같은 계산**(`SecondaryCloseService::closeOne`)으로 귀속월 단위로 닫는다 (jin 2026-12-03).
 *
 * ## 왜 필요한가
 * 정산 화면의 일괄 마감은 「2차 가능」만 닫고 「비용 대기」는 한 건씩이다. 금액 정리가 끝난 옛 달의 비용 대기가 수백 건씩
 * 남아 있었다(12-03 실측: ssancarerp 귀속 10월 430건 · 9월까지 805건 / heymanerp 39 · 114건).
 *
 * ## 무엇을 하나
 * 지정한 귀속월(또는 그 달까지)의 **지급 완료 · 2차 대기** 정산을 닫는다. 기본은 미리보기이고 `--apply` 를 줘야 쓴다.
 *   - 기본 = 화면과 같은 마감: 이월(`carryover_out_krw`)이 붙는다 → 다음 월정산 제출 때 「미청산 이월」로 실린다.
 *   - `--no-carryover` = 이월 없이 닫는다(차액을 버린다). 화면에는 없는 길 — 금액 정리가 이미 끝난 달 전용.
 * 🚫 마감은 화면에서 되돌릴 수 없다(`settlements:reopen-secondary` 뿐). 그래서 `--apply` 에는 실행자(`--by`)가 필수다.
 *
 *   php artisan settlements:close-secondary --month=2026-10 --only=waiting                    # 미리보기
 *   php artisan settlements:close-secondary --month=2026-10 --only=waiting --by=a@b.c --apply
 *   php artisan settlements:close-secondary --until=2026-09 --no-carryover --by=a@b.c --apply
 */
class CloseSecondarySettlements extends Command
{
    protected $signature = 'settlements:close-secondary
        {--month= : 귀속월 (YYYY-MM) — 그 달만}
        {--until= : 귀속월 상한 (YYYY-MM) — 그 달까지 전부(귀속월이 빈 행은 대상 아님)}
        {--only=all : waiting(비용 대기) · ready(2차 가능) · all}
        {--no-carryover : 이월을 만들지 않는다(차액을 버린다)}
        {--by= : 실행자 이메일 — 감사로그에 남는다(--apply 에 필수)}
        {--apply : 실제 적용 (미지정 시 미리보기)}';

    protected $description = '귀속월 단위로 2차 정산을 일괄 마감한다 — 화면과 같은 계산 (기본 미리보기)';

    public function handle(): int
    {
        $month = (string) $this->option('month');
        $until = (string) $this->option('until');
        $only = (string) $this->option('only');
        $withCarryover = ! $this->option('no-carryover');
        $apply = (bool) $this->option('apply');

        if (($month === '') === ($until === '')) {
            $this->error('--month 또는 --until 중 정확히 하나를 준다. 전량을 실수로 닫는 것을 막는다.');

            return self::FAILURE;
        }
        foreach ([$month, $until] as $ym) {
            if ($ym !== '' && ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
                $this->error("귀속월 형식이 아니다: {$ym} (YYYY-MM)");

                return self::FAILURE;
            }
        }
        if (! in_array($only, ['waiting', 'ready', 'all'], true)) {
            $this->error('--only 는 waiting · ready · all 중 하나다.');

            return self::FAILURE;
        }

        $actor = null;
        if ($apply) {
            $actor = User::where('email', (string) $this->option('by'))->first();
            if (! $actor || ! $actor->canCorrectSecondaryCosts()) {
                $this->error('--apply 에는 --by=<2차 마감 권한이 있는 사용자의 이메일> 이 필요하다.');

                return self::FAILURE;
            }
            Auth::setUser($actor);   // 정산 변경 감사로그에 실행자가 남는다
        }

        $rows = Settlement::query()
            ->where('settlement_status', 'paid')
            ->when($only === 'all', fn ($q) => $q->where('secondary_status', 'pending'), fn ($q) => $q->secondaryFilter($only))
            ->when($month !== '', fn ($q) => $q->attributedMonth($month))
            // 「그 달까지」 = 다음 달 1일 **미만**으로 비교한다 — SQLite 는 날짜 칸을 'Y-m-d 00:00:00' 로 저장해 `<= 'Y-m-01'` 이 그 달을 놓친다.
            ->when($until !== '', fn ($q) => $q->whereNotNull('attributed_month')
                ->where('attributed_month', '<', Carbon::parse($until.'-01')->addMonth()->toDateString()))
            // 미리보기가 행마다 실지급액 · 건당 재평가를 읽는다 — 입금 줄 · 회수 기록 · 바이어를 같이 싣는다(안 실으면 행마다 쿼리).
            ->with(['vehicle.finalPayments', 'vehicle.receivableHistories', 'salesman'])
            ->orderBy('id')
            ->get();

        $closed = 0;
        $skipped = [];
        $carryCount = 0;
        $plus = 0;
        $minus = 0;
        $bySalesman = [];

        foreach ($rows as $s) {
            $blocker = SecondaryCloseService::blocker($s);
            if ($blocker !== null) {
                $skipped[] = ($s->vehicle?->vehicle_number ?? '#'.$s->id).' — '.__($blocker);

                continue;
            }
            if ($apply) {
                [, $carry] = SecondaryCloseService::closeOne($s, $withCarryover);
            } else {
                // 미리보기 — 실행과 같은 계산(SecondaryCloseService::previewClose, 사내직원 건당 재평가분 포함 · 2026-12-05).
                $pv = SecondaryCloseService::previewClose($s, $withCarryover);
                $carry = $pv['carry'];
                if ($pv['per_unit_to'] !== null) {
                    $this->line(sprintf('  건당 재평가 %s → %s — %s (정산 #%d)', number_format($pv['per_unit_from']), number_format($pv['per_unit_to']), $s->vehicle?->vehicle_number ?? '-', $s->id));
                }
            }
            $closed++;
            if ($carry !== 0) {
                $carryCount++;
                $carry > 0 ? $plus += $carry : $minus += $carry;
                $bySalesman[$s->salesman_id] = ($bySalesman[$s->salesman_id] ?? 0) + $carry;
                $this->line(sprintf('  이월 %s — %s (정산 #%d · 담당자 #%d)', number_format($carry), $s->vehicle?->vehicle_number ?? '-', $s->id, $s->salesman_id));
            }
        }

        $scope = ($month !== '' ? "귀속 {$month}" : "귀속 {$until} 까지").' · '.['waiting' => '비용 대기', 'ready' => '2차 가능', 'all' => '2차 대기 전체'][$only]
            .' · '.($withCarryover ? '이월 붙임' : '이월 없이');
        $this->info(sprintf('%s %s — 대상 %d건 · %s %d건 · 건너뜀 %d건 · 이월 %d건 (+%s / %s) · 담당자 %d명',
            $apply ? '[적용]' : '[미리보기]', $scope, $rows->count(), $apply ? '마감' : '마감 예정', $closed, count($skipped),
            $carryCount, number_format($plus), number_format($minus), count($bySalesman)));
        foreach (array_slice($skipped, 0, 20) as $line) {
            $this->warn('  건너뜀: '.$line);
        }
        if (count($skipped) > 20) {
            $this->warn('  … 외 '.(count($skipped) - 20).'건');
        }

        if ($apply && $closed > 0) {
            AuditLog::create([
                'user_id' => $actor->id,
                'auditable_type' => Settlement::class,
                'auditable_id' => (int) $rows->first()->id,
                'action' => 'secondary_bulk_closed',
                'column_name' => 'secondary_status',
                'old_value' => null,
                'new_value' => mb_substr(sprintf('%s — 마감 %d건 · 이월 %d건 (+%s / %s)', $scope, $closed, $carryCount, number_format($plus), number_format($minus)), 0, 250),
                'ip_address' => null,
            ]);
        }
        if (! $apply) {
            $this->comment('미리보기입니다. 적용하려면 --by=<이메일> --apply 를 붙인다.');
        }

        return self::SUCCESS;
    }
}
