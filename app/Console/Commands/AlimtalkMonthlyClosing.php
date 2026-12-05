<?php

namespace App\Console\Commands;

use App\Models\AlimtalkLog;
use App\Models\ExternalSettlementPay;
use App\Models\PayrollEntry;
use App\Models\Salesman;
use App\Models\Setting;
use App\Models\Settlement;
use App\Models\SettlementPayoutAdjustment;
use App\Models\SettlementPayoutBatch;
use App\Models\Vehicle;
use App\Services\BizmAlimtalkService;
use App\Services\Payout\BatchPayoutBreakdown;
use App\Support\AlimtalkRecipients;
use App\Support\AlimtalkTemplates;
use App\Support\SettlementCkBatch;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * 대표 월 결산 알림톡 (erp_monthly_closing) — 전월(귀속월) 결산.
 *
 * 🚨 발송 시점 = **월정산 정산이 최종 승인된 때** (jin 2026-07-31).
 *   종전엔 익월 첫 영업일에 무조건 나갔는데, 그 시점엔 전월 정산이 아직 확정 전이라
 *   총마진·지급총액·회사이익이 통째로 과소보고됐다("정산 전부 완료되기 전에는 나갈 수 없다" — jin).
 *   이제 스케줄 추측 대신 **확정 신호**(SettlementPayoutBatch::isMonthClosed)를 쓴다.
 *
 * 트리거 2경로 (둘 다 같은 게이트를 통과해야 발송):
 *   ① 배치 최종 승인 직후 (SettlementPayoutBatch::approveBy) — 빠른 경로
 *   ② 매일 09:00 스케줄 — ①이 실패했거나 마감이 늦어진 달을 따라잡는 재시도
 *
 * 집계 앵커 = **attributed_month**(완납월) — 배치가 정산을 고를 때 쓰는 것과 동일하다.
 *   confirmed_at(확정일)을 쓰면 "마감됐다"고 판정한 집합과 실제로 더하는 집합이 달라진다.
 */
class AlimtalkMonthlyClosing extends Command
{
    protected $signature = 'alimtalk:monthly-closing {month? : 귀속월 YYYY-MM (기본 = 지난달)}';

    protected $description = '대표 월 결산 알림톡 — 월정산 정산이 최종 승인된 달만 발송.';

    /** 이 달 결산을 이미 보냈는지 기록하는 Setting 키. */
    public static function sentKey(string $month): string
    {
        return "alimtalk_monthly_closing_sent_{$month}_".Setting::companyTemplateSet();
    }

    /** 마감이 이만큼 늦어지면 조용히 기다리지 말고 에러로 올린다(익월 15일). */
    private const ESCALATE_DAY = 15;

    public function handle(): int
    {
        try {
            // 🔇 꺼진 알림은 대상을 모으지도 않는다 — 「건너뜀」 행도 안 남긴다 (jin 2026-10-19, BizmAlimtalkService::canSend).
            if (! BizmAlimtalkService::active()->canSend(AlimtalkTemplates::activeCode('erp_monthly_closing'))) {
                $this->info('monthly-closing: 꺼짐·미설정 — skip.');

                return self::SUCCESS;
            }

            $month = (string) ($this->argument('month') ?: now()->subMonthNoOverflow()->format('Y-m'));

            $recipients = AlimtalkRecipients::forBroadcast('erp_monthly_closing');
            if (empty($recipients)) {
                $this->info('monthly-closing: 수신자(대표) 없음 — skip.');

                return self::SUCCESS;
            }

            if (Setting::get(self::sentKey($month))) {
                $this->info("monthly-closing: {$month} 은 이미 발송함 — skip.");

                return self::SUCCESS;
            }

            if ($reason = $this->blockedReason($month)) {
                // 왜 안 나갔는지 로그 화면에 남긴다 — laravel.log 에만 남기면 아무도 모른다(SKILLS §8 #38).
                //   🔇 2026-12-03 (jin «건너뜀은 쌓일 필요 없다») — 같은 사유는 **한 줄만**. 종전엔 승인될 때까지 매일 · 받는 사람마다
                //   한 줄씩 쌓였다(3일에 12줄). 사유 문구에 귀속월이 들어 있어 달이 바뀌면 새로 한 줄 남는다.
                $already = AlimtalkLog::where('template_code', 'erp_monthly_closing')->where('status', 'skipped')->where('error', $reason)->exists();
                if (! $already) {
                    AlimtalkLog::create([
                        'template_code' => 'erp_monthly_closing',
                        'phone' => preg_replace('/[^0-9]/', '', (string) reset($recipients)),
                        'status' => 'skipped',
                        'error' => $reason,
                    ]);
                }
                $this->info("monthly-closing: {$month} — {$reason}");

                return self::SUCCESS;
            }

            $vars = self::buildVars($month);
            $svc = BizmAlimtalkService::active();
            // 링크 후속본(v2)이 승인·tmplId 입력됐으면 그 코드로, 버튼은 APP_URL + path (jin 2026-09-22, AlimtalkTemplates 참조).
            $code = AlimtalkTemplates::activeCode('erp_monthly_closing');
            $buttons = AlimtalkTemplates::linkButtons($code);
            $sent = 0;
            foreach ($recipients as $phone) {
                $log = $svc->send($code, $phone, $vars, [], $buttons);
                $sent += $log->status === 'sent' ? 1 : 0;
            }

            // ⚠️ 발송에 성공했을 때만 도장 — 실패(미설정·게이트 off)면 다음 날 다시 시도한다.
            if ($sent > 0) {
                Setting::updateOrCreate(['key' => self::sentKey($month)], ['value' => now()->toDateTimeString(), 'type' => 'string']);
            }
            $this->info("monthly-closing: {$month} — ".count($recipients).'명 발송 시도, 성공 '.$sent.'건.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('alimtalk:monthly-closing 실패', ['error' => $e->getMessage()]);
            $this->error('monthly-closing 실패: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * 발송을 막는 사유(한글) — 없으면 null.
     *
     * 마감 전 발송이 이 기능의 원래 사고였으므로 게이트는 여기 하나로 모은다.
     */
    private function blockedReason(string $month): ?string
    {
        if (! SettlementPayoutBatch::isMonthClosed($month)) {
            // 마냥 기다리다 영영 안 나가는 걸 막는다 — 늦어지면 사람이 알아채게 올린다.
            if (now()->day >= self::ESCALATE_DAY && now()->format('Y-m') !== $month) {
                Log::error('alimtalk:monthly-closing — 월정산 정산이 아직 마감되지 않아 결산 보고가 지연되고 있습니다.', [
                    'month' => $month,
                ]);
            }

            return "{$month} 월정산 정산이 아직 최종 승인되지 않아 대기 중";
        }

        if (self::settlementsFor($month)->isEmpty()) {
            // 정산이 0건이면 "전부 확정"이 자동으로 참이 되어 마진 0원짜리 보고가 나간다.
            return "{$month} 귀속 정산이 없어 보고할 결산이 없음";
        }

        return null;
    }

    /**
     * 그 달 귀속 정산 — 배치가 쓰는 앵커(attributed_month, NULL 이면 confirmed_at fallback)와 동일.
     *
     * @return Collection<int, Settlement>
     */
    public static function settlementsFor(string $month): Collection
    {
        [$start, $end] = SettlementCkBatch::monthRange($month);
        $monthStart = $month.'-01';

        return Settlement::query()
            ->whereIn('settlement_status', ['confirmed', 'paid'])
            ->where(function ($q) use ($monthStart, $start, $end) {
                $q->whereBetween('attributed_month', [$monthStart.' 00:00:00', $monthStart.' 23:59:59'])
                    ->orWhere(function ($q2) use ($start, $end) {
                        // ⚠️ SettlementPayoutBatch::submitForMonth 과 **글자 그대로 같은 fallback** 이어야 한다.
                        //    다르면 "마감됐다"고 판정한 집합과 실제로 더하는 집합이 어긋난다.
                        $q2->whereNull('attributed_month')
                            ->whereRaw('COALESCE(confirmed_at, created_at) >= ?', [$start])
                            ->whereRaw('COALESCE(confirmed_at, created_at) < ?', [$end]);
                    });
            })
            ->with('salesman')
            ->get();
    }

    /** @param  string|null  $month  귀속월 YYYY-MM (기본 = 지난달) */
    public static function buildVars(?string $month = null): array
    {
        // 🧾 기준을 바꾸면 `AlimtalkTemplates::BASIS['erp_monthly_closing']`(AI 커넥터가 답하는 설명)도 같이 고친다.
        $month ??= now()->subMonthNoOverflow()->format('Y-m');
        $anchor = Carbon::parse($month.'-01');
        $start = $anchor->copy()->startOfMonth();
        $end = $anchor->copy()->endOfMonth();

        // 매출은 판매일 기준 달력월 — 정산 귀속월(완납월)과 축이 다르지만, 대표가 보는 "그 달 매출"의 정의다.
        $saleRows = Vehicle::query()->cars()   // 품목은 매출 · 판매 대수에 넣지 않는다
            ->where('sale_price', '>', 0)
            ->whereBetween('sale_date', [$start->toDateString(), $end->toDateString()])
            ->get(['sale_price', 'currency', 'exchange_rate']);
        $revenue = (int) $saleRows->sum(fn (Vehicle $v) => $v->currency === 'KRW'
            ? (int) $v->sale_price
            : (int) ((float) $v->sale_price * (float) ($v->exchange_rate ?? 0)));

        // 🚪 미수로 지급보류 중인 정산은 세지 않는다 (jin 2026-11-20) — 아직 지급되지 않았고 월정산 배치에도 안 들어간 돈이다.
        //    세면 승인 때 본 월정산 카드의 회사이익과 어긋난다(실측 ssancarerp 10월: 1건 328,082원). 완납되면 열린 달로 옮겨져
        //    (Settlement::reanchorReleased) 그 달 결산에 들어간다. ⚠️ settlementsFor 자체는 그대로 — 「보고할 정산이 있나」 판정이 같이 쓴다.
        $settlements = self::settlementsFor($month)->reject(fn (Settlement $s) => $s->isPayoutHeldByUnpaid())->values();

        $totalMargin = (int) $settlements->sum(fn (Settlement $s) => (int) $s->total_margin);
        $totalPayout = (int) $settlements->sum(fn (Settlement $s) => (int) $s->actual_payout);
        // 회사이익(회사순이익) = 총마진 − 실지급. 관리자 대시보드 companyProfit 과 동일 공식(같은 정산셋 기준).
        // 🚨 2026-08-06 (jin) — `+ 환차` 제거. 환차는 총마진의 환율(실효 입금환율)로 이미 들어와 있어
        //   다시 더하면 대표에게 가는 월결산 회사이익이 환차만큼 부풀려진다.
        // 🚨 2026-08-31 — 발송비(EMS·DHL)를 뺀다. 실지급액에서 되받지만 회사가 우체국·DHL 에
        //   먼저 치른 돈이라, 빼는 쪽만 반영하면 받은 적 없는 수익이 생긴다.
        //   단일 출처 = Settlement::company_net (이 공식은 3곳에 복제돼 있다 — 같이 고칠 것).
        $companyProfit = (int) $settlements->sum(fn (Settlement $s) => (int) $s->company_net);
        // 💴 월정산 v3 (jin 2026-10-08 «알림톡 문구는 그대로, 숫자만») — 그 달 급여(사내·검차)와 월정산 조정(인센티브 포함)을 뺀 회사 순이익.
        //    정의는 BatchPayoutBreakdown totals.company_net 과 같다. 3곳(대시보드·여기·승인화면)이 같은 뜻이어야 한다(§8 #72).
        // 🔀 2026-10-21 — 사내직원 판매수당은 빼고(정산금과 같은 돈) 헤이맨 정산금은 지급총액에만 더한다(회사이익 밖, 카드와 같은 정의).
        // 🧾 내수직원 월정산이 켜진 회사(2026-11-03) — 내수직원 급여는 따로 결재·지급되고, 회사이익엔 「총 회사수익」(평가사 지급 뒤)이 들어간다.
        //    단일 출처 = BatchPayoutBreakdown::domesticProfitForMonth(월정산 카드·관리자 대시보드와 같은 값).
        $splitDomestic = Setting::domesticPayoutEnabled();
        $payroll = (int) PayrollEntry::query()->where('month', $month)->countedInPay()
            ->when($splitDomestic, fn ($q) => $q->whereNotIn('salesman_id', Salesman::query()->where('type', 'domestic_staff')->select('id')))
            ->sum('amount');
        $externalPay = (int) ExternalSettlementPay::query()->where('month', $month)->sum('amount');
        $adjQ = fn () => SettlementPayoutAdjustment::query()
            ->whereIn('batch_id', SettlementPayoutBatch::query()->where('month', $month)->where('status', 'approved')->pluck('id'));
        $adjustments = (int) $adjQ()->sum('amount');
        // 🚪 예치금 반환(kind=deposit)은 그 사람 돈을 돌려주는 것 — 지급총액엔 들어가고 회사이익엔 안 들어간다
        //    (SettlementPayoutAdjustment::KIND_DEPOSIT 주석, jin 2026-10-15). 2026-10-19 전엔 여기서 같이 빼고 있었다.
        //    ⏸ 지급보류분(held_release, 2026-11-06)도 같다 — 원래 달 회사이익에서 이미 빠졌다.
        $depositReturns = (int) $adjQ()->whereIn('kind', [SettlementPayoutAdjustment::KIND_DEPOSIT, SettlementPayoutAdjustment::KIND_HELD_RELEASE])->sum('amount');
        $companyProfit -= $payroll + ($adjustments - $depositReturns);
        $companyProfit += BatchPayoutBreakdown::domesticProfitForMonth($month);
        // ➕ 「지급(월정산 밖)」으로 나간 추가금(jin 2026-11-06 (가)) — 그 달 승인 월정산의 장부에서. 회사이익에서 빼고 지급총액에 더한다.
        $extraPaidOutside = (int) array_sum(SettlementPayoutBatch::extraPaidOutsideBySalesman(
            SettlementPayoutBatch::query()->where('month', $month)->where('status', 'approved')->pluck('id')->all()));
        $companyProfit -= $extraPaidOutside;
        // 💴 지급총액 = 정산 실지급 + 급여 + 월정산 조정 (jin 2026-10-19 — 대표가 「총마진 − 지급총액」으로 맞춰 볼 수 있게).
        //    급여가 없는 회사(heymanerp)는 종전과 같다. 발송비는 실지급에서 이미 빠져 있어 별도 항이 남는다.
        $totalPayout += $payroll + $adjustments + $externalPay + $extraPaidOutside;

        $perSalesman = $settlements->groupBy(fn (Settlement $s) => $s->salesman?->name ?? '미지정')
            ->map(fn ($g) => (int) $g->sum(fn (Settlement $s) => (int) $s->actual_payout))
            ->sortDesc()
            ->map(fn ($amt, $name) => "▶ {$name}: ".number_format($amt).'원')
            ->implode("\n");
        if ($perSalesman === '') {
            $perSalesman = '- 전월 정산 없음';
        }

        return [
            '대상월' => $anchor->format('Y년 n월').'분',
            '총매출' => number_format($revenue).'원',
            '총마진' => number_format($totalMargin).'원',
            '지급총액' => number_format($totalPayout).'원',
            '회사이익' => number_format($companyProfit).'원',
            '인원별지급' => $perSalesman,
        ];
    }
}
