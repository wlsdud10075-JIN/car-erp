<?php

namespace App\Console\Commands;

use App\Models\Vehicle;
use App\Services\BizmAlimtalkService;
use App\Services\LockThresholdResolver;
use App\Support\AlimtalkRecipients;
use App\Support\AlimtalkSchedule;
use App\Support\AlimtalkText;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * 보증금 매입 바이어 입금 독촉 알림톡 (2026-07-23, jin) — 매일 아침.
 *   대상 = 보증금으로 매입(is_deposit_purchase)한 차 중 아직 출고 전(warehouse_out_date NULL·거래완료 아님)
 *          이고 판매 입금이 선적 기준(LockThresholdResolver, 바이어별 재정의 우선)에 미달해 선적 보류 중인 차.
 *          ⚠️ 반입지(bl_loading_location)가 아니라 **출고일** 이 기준이다 — 항구 주차장 대기(RORO
 *             선적대기 허용 항로)는 반입지가 먼저 찍히지만 아직 출항 전이라 독촉이 계속돼야 한다.
 *   ⏱ 도장(deposit_purchase_at) 후 경과일 분기:
 *     - D+5 ~ D+10 (독촉)  → erp_deposit_cash_due : 담당 영업(본인 차) + 관리(전체 목록).
 *     - D+10 초과 (에스컬)  → erp_deposit_cash_overdue : 대표(처분 판단 요청). 독촉 대상에선 제외.
 *   ✅ 자동 중단 = 매 실행 시 unpaid_ratio 재계산 → 바이어가 기준 넘기면 목록에서 빠짐(발송 정지).
 *   토글 OFF·tmplId 미입력이면 BizmAlimtalkService 가 skip 로그(발송 0) — 배포≠작동.
 */
class AlimtalkDepositCash extends Command
{
    protected $signature = 'alimtalk:deposit-cash';

    protected $description = '보증금 매입 바이어 입금 독촉(영업·관리) + 초과분 처분요청(대표) 알림톡.';

    public function handle(): int
    {
        try {
            // 🔇 둘 다 꺼졌으면 대상을 모으지도 않는다 (jin 2026-10-19). 하나만 꺼졌으면 그쪽만 아래에서 건너뛴다.
            $svcGate = BizmAlimtalkService::active();
            $dueOn = $svcGate->canSend('erp_deposit_cash_due');
            // 🗓️ 「초과」만 회사별 발송 주기를 탄다(jin 2026-12-02) — 「독촉」은 5~9일째 5일 창이라 주기를 늘리면 한 번도 못 받는 차가 생긴다.
            $overdueOn = $svcGate->canSend('erp_deposit_cash_overdue') && AlimtalkSchedule::claim('erp_deposit_cash_overdue');
            if (! $dueOn && ! $overdueOn) {
                $this->info('deposit-cash: 꺼짐·미설정 — skip.');

                return self::SUCCESS;
            }

            // 🚨 임계는 **차량마다 그 바이어 기준**으로 해석한다 (jin 2026-08-21 바이어별 락).
            //    여기서 1회 계산해 루프에 넘기면 바이어 재정의가 통째로 무시되는데 예외도 로그도 안 난다
            //    — 07-30 에 이 cron 이 옛 pivot 을 써서 독촉이 7대 조용히 꺼져 있던 것과 같은 형태다.
            //    `with('buyer')` 로 이미 eager load 돼 있어 추가 쿼리는 없다.
            $now = now()->startOfDay();

            $candidates = Vehicle::query()
                ->where('is_deposit_purchase', true)
                ->whereNotNull('deposit_purchase_at')
                // ⚠️ 출고일 pivot (jin 2026-07-30) — 구: whereNull('bl_loading_location').
                //   RORO 알바니아(DURRESS)처럼 「선적대기 허용 항로」는 항구 주차장에 세워두려고
                //   반입지를 먼저 찍는다. 반입지 기준이면 돈이 한 푼도 안 들어온 차의 독촉이
                //   주차했다는 이유로 조용히 꺼진다(실측 heymanerp 7대, 그중 5대가 입금 0%).
                //   2026-07-18 에 채권 선적전/후 pivot 을 이미 출고일로 통일했는데(SKILLS §14,
                //   Port::allow_shipping_wait 안내문) 이 cron 만 옛 기준으로 남아 있었다.
                //   승인된 알림톡 문구("선적이 보류 중인 차량")도 출고 전에만 참이다.
                //   2026-08-20: 같은 판정을 쓰는 4곳이 각자 조건을 적고 있어 `notDeparted()` 단일 출처로 묶었다.
                ->notDeparted()   // 아직 출고(출항) 안 함 = 선적 보류 중
                ->with(['buyer', 'salesman'])
                ->get()
                ->filter(function (Vehicle $v) {
                    $r = $v->unpaid_ratio;

                    return $r !== null
                        && $r > LockThresholdResolver::threshold($v->buyer, 'shipping_entry');   // 여전히 기준 미달(락 유지)
                });

            if ($candidates->isEmpty()) {
                $this->info('deposit-cash: 대상 0건 — skip.');

                return self::SUCCESS;
            }

            // 경과일 분기
            $due = collect();
            $overdue = collect();
            foreach ($candidates as $v) {
                $days = (int) $v->deposit_purchase_at->copy()->startOfDay()->diffInDays($now);
                if ($days >= Vehicle::DEPOSIT_CASH_OVERDUE_DAYS) {
                    $overdue->push([$v, $days]);
                } elseif ($days >= Vehicle::DEPOSIT_CASH_DUE_DAYS) {
                    $due->push([$v, $days]);
                }
            }

            $cap = 20;   // 본문 1000자 제한 — 목록 상한. 상세는 채권관리.
            // 🔀 2026-10-27 (jin, 폰 가독성) — 「★ 바이어 차량번호」 한 줄 + 「입금률 · 경과일」 한 줄, 경과일 큰 순.
            //   「기준 N%」는 줄마다 반복하지 않고 맨 위 한 줄(전역값)로. 바이어 재정의가 전역과 다른 차만 줄 끝에 붙인다.
            //   변수 안쪽만 바뀐다(승인 본문 무변경, §8 #40). 미리보기 = 2026-10-27 아티팩트 「알림톡 모바일 미리보기」.
            $globalReq = LockThresholdResolver::requiredPaidPct(null, 'shipping_entry');
            $line = function (Vehicle $v, int $days, bool $showReq) use ($globalReq): string {
                $req = LockThresholdResolver::requiredPaidPct($v->buyer, 'shipping_entry');
                $tail = ($showReq && $req !== $globalReq) ? " · 기준 {$req}%" : '';

                return sprintf("★ %s %s\n  %d%% 입금 · %d일째%s",
                    AlimtalkText::buyerShort($v->buyer?->name), $v->vehicle_number,
                    (int) round((1 - (float) $v->unpaid_ratio) * 100), $days, $tail);
            };
            $listOf = function (array $rows, bool $showReq) use ($cap, $line, $globalReq): string {
                $sorted = collect($rows)->sortByDesc(fn ($x) => $x[1])->values();
                $body = $sorted->take($cap)->map(fn ($x) => $line($x[0], $x[1], $showReq))->implode("\n");
                $head = $showReq ? "기준 {$globalReq}% 미달 · 경과일 순\n" : '';

                return $head.$body.($sorted->count() > $cap ? "\n외 ".($sorted->count() - $cap).'건 → 채권관리' : '');
            };

            $svc = BizmAlimtalkService::active();
            $sent = 0;

            // ① 독촉 (D+5~10) — 🎯 사람마다 **자기가 볼 수 있는 차만** (jin 2026-08-24).
            //    구 코드는 역할 전체 발송 + 담당자 자동 발송 2중이었다. 「영업」을 체크하면
            //    영업 전원이 전체 목록을 받고 본인 목록을 또 받아 **중복 + 남의 차 유출**이 났다.
            //    이제 체크가 유일한 스위치고, 범위는 canScopeVehicle 이 정한다.
            if ($dueOn && $due->isNotEmpty()) {
                // $due 는 [Vehicle, 경과일] 쌍이라 차량만 넘기고 경과일은 id 로 되찾는다.
                $daysById = $due->mapWithKeys(fn ($x) => [$x[0]->id => $x[1]]);
                $targets = AlimtalkRecipients::scopedFor('erp_deposit_cash_due', $due->map(fn ($x) => $x[0]));
                foreach ($targets as $phone => $mine) {
                    $list = $listOf($mine->map(fn ($v) => [$v, $daysById[$v->id]])->all(), true);
                    $svc->send('erp_deposit_cash_due', $phone, ['보증금목록' => $list], ['once_per_day' => true]);
                    $sent++;
                }
            }

            // ② 초과 (D+10~) — 대표 처분 요청
            if ($overdueOn && $overdue->isNotEmpty()) {
                $ovList = $listOf($overdue->all(), false);
                foreach (AlimtalkRecipients::forBroadcast('erp_deposit_cash_overdue') as $phone) {
                    $svc->send('erp_deposit_cash_overdue', $phone, ['초과목록' => $ovList], ['once_per_day' => true]);
                    $sent++;
                }
            }

            $this->info("deposit-cash: 독촉 {$due->count()}대 / 초과 {$overdue->count()}대 → {$sent}건 발송 시도.");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('alimtalk:deposit-cash 실패', ['error' => $e->getMessage()]);
            $this->error('deposit-cash 실패: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
