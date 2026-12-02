<?php

namespace App\Models;

use App\Services\BuyerCashService;
use App\Support\PaymentAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class FinalPayment extends Model
{
    protected $fillable = [
        'vehicle_id', 'transfer_id', 'type', 'amount', 'payment_date', 'note',
        // 회의확장씬 #7 (2026-05-22) — 잔금 row 별 입금 시점 환율 저장.
        'exchange_rate',
        // 회의확장씬 #6 보강 (2026-05-23) — KRW 환산 snapshot (amount × exchange_rate). saving 훅 자동 계산.
        'amount_krw',
        'confirmed_by_user_id', 'confirmed_at', 'finance_note',
        // 전시문(전신환 송금증) 경로 — 잔금 금액별 증빙 (jin 2026-07-20). 회계 잠금 대상 아님.
        'proof_path',
        // 💱 2026-11-17 jin — 시스템이 자동 기록한 환율의 출처(마감 날짜·종류). 사람이 적은 행은 NULL.
        'rate_source_date', 'rate_kind',
    ];

    /**
     * 정산 재설계 선행결함2 (2026-07-06, c-2) — 재무확정 잔금의 사후 정정을 감사 추적하는 컬럼.
     * 확정(confirmed_at≠null) 후 잠금해제 토큰으로 정정 시 updated 훅이 old→new 를 AuditLog 기록.
     */
    public const AUDITED_LEDGER_COLUMNS = ['amount', 'exchange_rate', 'payment_date', 'amount_krw'];

    /**
     * 🚨 **DB 기본값(`balance`)을 모델에도 둔다** — jin 2026-09-07 실사고.
     *
     * 운영의 두 생성 경로가 `type` 을 안 넘긴다(판매탭 잔금 N행 · 채권관리 「입금」 미러).
     * DB 기본값은 **INSERT 때만** 적용되므로 `created` 훅이 보는 메모리 모델의 `type` 은 **NULL** 이었고,
     * `BuyerCashService::gated()` 의 `type !== 'balance'` 가 참이 되어 **현금 차감이 통째로 꺼져 있었다**
     * (heymanerp: AUTO SCOUT 9,130 EUR 입금 → 확정 잔금 2건 → 배분 0건).
     *
     * ⚠️ 이 부류는 **기능 테스트로 원리상 못 잡는다** — 테스트는 `type => balance` 를 명시해서 만들고,
     *    DB 에는 올바른 값이 들어가 화면·집계도 전부 정상으로 보인다. 훅만 다른 값을 본다.
     * 🧭 **모델 훅이 읽는 컬럼에 DB 기본값을 쓰지 말 것** — 쓰려면 여기 같이 적는다.
     */
    protected $attributes = [
        'type' => 'balance',
    ];

    protected $casts = [
        'payment_date' => 'date',
        'confirmed_at' => 'datetime',
        'exchange_rate' => 'decimal:4',
        'amount_krw' => 'decimal:2',
        'rate_source_date' => 'date',
    ];

    /**
     * 💱 **판매잔금 환율 자동 기록 값** (jin 2026-11-17 «12월 1일부터 기입란이 없어지고 전날 마감으로»).
     *   입금일 전날(직전 영업일) 마감 — 종류는 기능설정(Setting::paymentRateKind). 사람 입력 대신 이 값을 적는다.
     *   못 찾으면 [] — 호출자는 환율을 비워 둔다(계산은 판매환율로 떨어져 환차 0, 회사이익에도 안 잡힘) + 로그.
     *   ⚠️ 전날 마감이 아직 수집 안 됐으면 그 전 영업일 값이 들어간다 — rate_source_date 로 가려낸다.
     *
     * @return array{exchange_rate?: float, rate_source_date?: string, rate_kind?: string}
     */
    public static function autoRateFields(string $currency, ?string $paymentDate): array
    {
        if ($currency === 'KRW' || ! $paymentDate) {
            return [];
        }
        // 🔇 입금일을 치는 도중의 미완성 값("2"·"2026"·"2026112")은 조회하지 않는다 (2026-12-02 — 운영 로그에
        //    「환율 없음」 경고가 글자마다 남아 진짜 경고와 섞였다). 날짜가 다 차면 화면 훅·저장이 다시 부른다.
        $day = substr($paymentDate, 0, 10);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || ! checkdate((int) substr($day, 5, 2), (int) substr($day, 8, 2), (int) substr($day, 0, 4))) {
            return [];
        }
        $kind = Setting::paymentRateKind();
        $hit = DailyExchangeRate::closingBefore($currency, $day, $kind);
        if ($hit === null) {
            Log::warning('판매잔금 자동 환율 없음', ['currency' => $currency, 'payment_date' => $paymentDate, 'kind' => $kind]);

            return [];
        }

        // ✂️ 소수점 아래는 버린다 (jin 2026-11-27 «판매잔금에 들어갈 때 소숫점은 절삭») — 1,474.64 → 1,474.
        //    반올림이 아니라 버림이다. 수집해 둔 마감환율(daily_exchange_rates)과 대시보드·board 표시는 원래 값 그대로이고,
        //    입금 줄에 「적히는 값」만 정수다. 출처(rate_source_date·rate_kind)는 그대로 남아 원래 값을 되짚을 수 있다.
        //    💴 엔화는 수집값이 **100엔당**(네이버 관례 — 831.35)이고 차량 판매환율은 1엔당(8.31)이다 (2026-12-02).
        //       100엔당 값의 소수점을 버린 뒤 100 으로 나눈다(831.35 → 8.31). 그냥 버리면 8 이 되어 약 4% 가 사라지고,
        //       나누지 않으면 원화 환산이 100배가 된다 — 칸이 숨어 있어 사람이 고칠 수도 없다.
        $rate = floor($hit['rate']) / self::rateUnit($currency);

        return ['exchange_rate' => (float) $rate, 'rate_source_date' => $hit['date'], 'rate_kind' => $kind];
    }

    /** 수집 환율의 단위 — 엔화만 100엔당, 그 밖은 1단위당. */
    public static function rateUnit(string $currency): int
    {
        return $currency === 'JPY' ? 100 : 1;
    }

    /**
     * 기존 입금 줄의 환율을 다시 정할 때 — 찾으면 그 값, 못 찾으면 **세 칸을 같이 비운다**.
     *   환율만 비우면 옛 출처(rate_source_date·rate_kind)가 남아 「그 날짜 마감값이 적힌 줄」처럼 보인다.
     *
     * @return array{exchange_rate: float|null, rate_source_date: string|null, rate_kind: string|null}
     */
    public static function autoRateFieldsOrBlank(string $currency, ?string $paymentDate): array
    {
        return self::autoRateFields($currency, $paymentDate)
            ?: ['exchange_rate' => null, 'rate_source_date' => null, 'rate_kind' => null];
    }

    /**
     * 큐 10 H5 — ReceivableHistory.syncFinalPayment 안에서 FinalPayment를 생성할 때
     * 역방향(FinalPayment::created → ReceivableHistory::create) 발동을 차단하는 short-lived flag.
     * ReceivableHistory에서 직접 set한 뒤 try/finally로 해제.
     */
    public static bool $skipReceivableSync = false;

    /**
     * 큐 19-C 보강 — 자금 이체로 생성된 final_payment(transfer_id≠null)는 append-only.
     * Service의 void 흐름(19-E)에서만 보호 우회 (반대 부호 거래 추가 = 변경 아닌 신규).
     */
    public static bool $allowTransferLinkedMutation = false;

    /**
     * 큐 20-D — confirmed_at SET 후 UPDATE/DELETE 차단 lock 우회 플래그.
     * 정상 흐름에서는 retroactive 변경 차단(회계 무결성). InterVehicleTransferService 의
     * void 페어 생성(append-only)은 위 $allowTransferLinkedMutation 플래그로 분기되며 별개.
     */
    public static bool $allowConfirmedMutation = false;

    /**
     * 바이어 현금 원장(2026-09-04) 게이트 우회 — 기획 docs/design/buyer-cash-ledger.md
     *
     * 정상 흐름은 우회하지 않는다. 마이그레이션·복구 스크립트처럼 **이미 받은 돈을 사후에 적는**
     * 경우에만 쓴다(그때는 현금 원장에 대응 입금이 없어 전부 막히기 때문).
     * ⚠️ 콘솔·시드는 이 플래그가 없어도 통과한다 — 게이트가 `auth()->check()` 를 먼저 본다.
     */
    public static bool $skipCashGate = false;

    protected static function booted(): void
    {
        // 회의확장씬 #6 보강 (2026-05-23) — amount_krw 자동 계산 (amount × exchange_rate snapshot).
        // amount 또는 exchange_rate 가 dirty 일 때만 재계산 → confirmed lock 과 자연 정합.
        // exchange_rate IS NULL → amount_krw NULL 유지 (미설정 보존).
        static::saving(function (FinalPayment $p) {
            if (! $p->exists || $p->isDirty('amount') || $p->isDirty('exchange_rate')) {
                $rate = $p->exchange_rate !== null ? (float) $p->exchange_rate : null;
                $amount = (float) ($p->amount ?? 0);
                $p->amount_krw = ($rate !== null && $amount > 0) ? round($amount * $rate, 2) : null;
            }
        });

        static::saved(function (FinalPayment $p) {
            $p->vehicle?->refreshCaches();
            // A-3 (2026-07-08) — 판매완료(완납) 진입 시 정산 자동 생성. 완납은 잔금 저장으로 일어나고
            //   차량 캐시는 refreshCaches()=raw update 라 Vehicle::saved 가 안 뜸 → 여기서 트리거.
            //   auth 가드 = 시드·artisan 대량 유입 차단(import 등은 정산 자동생성 안 함).
            if (auth()->check()) {
                $p->vehicle?->createSettlementIfComplete('자동 생성 — 판매완료(완납) 진입 시');
            }
        });
        static::deleted(fn (FinalPayment $p) => $p->vehicle?->refreshCaches());

        // 큐 22-A-2 — 신규 FP 차단 (PBP creating 훅과 대칭).
        // 정산 락 개편 통일 (jin 2026-08-26) — 트리거가 'paid' → 2차 정산 마감(closed).
        //   구 규칙은 "입금은 정산 전 완료 전제"였으나, 운임비처럼 paid 후에 확정되는 매출 항목이
        //   미수로 남으면 ①잔금을 못 넣고 ②미수 탓에 2차 마감(완납 게이트)도 못 하는 데드락이 됐다
        //   (실사고 248가4049·29마0712 — 각 1,528 EUR). 매입 쪽은 2026-07-24 에 이미 완화됨(54가6191).
        //   마감 전 추가분은 정산이 carryover_out 으로 흡수하므로 회계 무결성은 closed 경계가 지킨다.
        // 시드·artisan(auth 없음) 우회 — Service 가드 별도 보장.
        static::creating(function (FinalPayment $p) {
            if (! auth()->check()) {
                return;
            }
            // 🚪 게이트 예외(jin 2026-09-12) — 예외로 지급한 정산은 **신규 잔금 추가만** 유예한다.
            //    나중에 들어온 돈을 기록할 길이 없으면 예외가 반쪽이 된다. 미수가 0 이 되면 자동 재잠금.
            //    🚫 `hasClosedSecondarySettlement()` 로 되돌리지 말 것 — 기존 잔금 수정·삭제는
            //       그쪽을 그대로 보고 있고, 열리는 것은 **이 경로뿐**이다.
            $vehicle = $p->vehicle;
            if ($vehicle && $vehicle->ledgerLockedForNewPayments()) {
                throw new \DomainException('2차 정산 마감된 차량에 신규 판매 잔금을 추가할 수 없습니다 (회계 무결성).');
            }
        });

        // ── 바이어 현금 원장 (jin 2026-09-04) — 기획 docs/design/buyer-cash-ledger.md ──
        //
        // 🔑 **소진 시점 = 재무 확정 시점**이다(미수가 주는 시점과 같다). 생성 시점에 빼면
        //    Draft 구간에서 「현금은 줄었는데 미수는 그대로」가 되어 두 숫자를 대조할 수 없다.
        //    실측: 채권관리 「입금」이 만드는 미러 잔금은 Draft 로 생성되고 미수가 안 준다.
        // 🚫 조건 판정은 BuyerCashService::gated 단일 출처다 — 여기에 옮겨 적지 말 것.
        //
        // 세 소비 경로(차량 판매탭 save · 채권관리 saveHistory · PaymentConfirmationService)는
        // 전부 DB::transaction 안이고 DomainException 을 잡아 토스트로 보여준다 → 안전하게 롤백된다.
        static::creating(function (FinalPayment $p) {
            if ($p->confirmed_at !== null) {
                app(BuyerCashService::class)->assertAvailable($p);
            }
        });
        static::created(function (FinalPayment $p) {
            if ($p->confirmed_at !== null) {
                app(BuyerCashService::class)->allocate($p);
            }
        });

        // 확정으로 넘어가는 순간, 그리고 확정분의 금액이 정정되는 순간(마감 전엔 허용된다) 다시 본다.
        static::updating(function (FinalPayment $p) {
            $becomesConfirmed = $p->isDirty('confirmed_at') && $p->confirmed_at !== null;
            $amountMoved = $p->isDirty('amount') && $p->confirmed_at !== null;
            if ($becomesConfirmed || $amountMoved) {
                app(BuyerCashService::class)->assertAvailable($p);
            }
        });
        static::updated(function (FinalPayment $p) {
            $service = app(BuyerCashService::class);
            if ($p->confirmed_at === null) {
                // 확정이 풀렸다(시스템 우회 경로) → 현금을 돌려놓는다.
                if ($p->wasChanged('confirmed_at')) {
                    $service->release($p);
                }

                return;
            }
            if ($p->wasChanged('confirmed_at')) {
                $service->allocate($p);          // 새로 확정됐다 — 배분 행이 없는 게 정상이라 새로 깐다
            } elseif ($p->wasChanged('amount')) {
                // 금액만 정정됐다 — **이미 원장에 물려 있을 때만** 다시 깐다. 토글 전에 확정된
                //   잔금은 배분 행이 없어서, 감액인데도 전액을 배분하려다 현금 부족으로 죽는다.
                $service->reallocateIfTracked($p);
            }
        });
        // 삭제는 DB cascade(buyer_cash_allocations.final_payment_id)가 처리한다 —
        //   그게 「회수」의 구현 자체다(jin: 그 잔금 행을 지운다). 여기 코드가 따로 없는 게 맞다.

        // 큐 19-C — transfer로 만들어진 잔금은 직접 수정·삭제 불가.
        static::updating(function (FinalPayment $p) {
            if ($p->getOriginal('transfer_id') !== null && ! self::$allowTransferLinkedMutation) {
                throw new \DomainException('차량 간 자금 이체로 생성된 잔금은 수정할 수 없습니다. 이체 취소(void)는 별도 승인 흐름을 사용하세요.');
            }

            // 큐 20-D — confirmed_at SET 후 retroactive UPDATE 차단 (회계 무결성).
            // 2026-07-06 (정산 재설계) — 선행결함1: exchange_rate/amount_krw 잠금 추가.
            //   선행결함2(c-2): 금액·날짜·환율 정정은 관리 승인 잠금해제 토큰 1회 소비 시 허용
            //   (확정 해제·이체 링크는 토큰으로도 불가 — 절대 보호). $allowConfirmedMutation 는 시스템 우회.
            $originalConfirmedAt = $p->getOriginal('confirmed_at');
            if ($originalConfirmedAt !== null && ! self::$allowConfirmedMutation) {
                // 구조적 변경(확정 해제·이체 링크)은 c-2 잠금해제로도 불가.
                if ($p->isDirty('confirmed_at') || $p->isDirty('transfer_id')) {
                    throw new \DomainException('재무 확정된 잔금의 confirmed_at / transfer_id 는 수정할 수 없습니다 (회계 무결성).');
                }
                // 금액·날짜·환율 정정 = 잠금해제 토큰(c-2) 1회 소비 시에만 통과.
                //   토큰 발급 = VehicleLedgerUnlockService::unlockForFinalPayment(관리 승인 + 사유 10자 + AuditLog).
                //   실제 old→new 변경 기록은 updated 훅.
                if ($p->isDirty('amount') || $p->isDirty('payment_date')
                    || $p->isDirty('exchange_rate') || $p->isDirty('amount_krw')) {
                    // 정산 락 개편 (jin 2026-07-24) — 2차 정산 마감(closed) 전엔 자유 정정(정산이 carryover 로 흡수),
                    //   마감 후엔 잠금해제 토큰(c-2) 1회 소비 시에만 통과. confirmed 잔금만으론 더 이상 안 막힘.
                    if ($p->vehicle?->hasClosedSecondarySettlement()
                        && $p->consumeLedgerUnlockToken() === null) {
                        throw new \DomainException('2차 정산 마감된 차량의 확정 잔금 amount / payment_date / exchange_rate 는 잠금 해제(관리 승인) 후에만 수정할 수 있습니다 (회계 무결성).');
                    }
                }
            }
        });
        static::deleting(function (FinalPayment $p) {
            if ($p->transfer_id !== null && ! self::$allowTransferLinkedMutation) {
                throw new \DomainException('차량 간 자금 이체로 생성된 잔금은 삭제할 수 없습니다. 이체 취소(void)는 별도 승인 흐름을 사용하세요.');
            }
            // 정산 락 개편 (jin 2026-07-24) — 2차 정산 마감(closed) 후에만 확정 잔금 삭제 차단.
            //   마감 전엔 자유 삭제(정산이 흡수). $allowConfirmedMutation 는 시스템(void 페어) 우회.
            if ($p->confirmed_at !== null && ! self::$allowConfirmedMutation
                && $p->vehicle?->hasClosedSecondarySettlement()) {
                throw new \DomainException('2차 정산 마감된 차량의 재무 확정 잔금은 삭제할 수 없습니다 (회계 무결성).');
            }
        });

        // 선행결함2 (2026-07-06, c-2) — 재무확정 잔금의 사후 정정(금액·환율·날짜) old→new AuditLog.
        //   확정 후 변경은 잠금해제 토큰 경유로만 도달 → "잠금해제 사유"(서비스 기록) + "실제 변경값"(여기) 2단 추적.
        //   미확정 잔금의 일상 수정은 감사 대상 아님(getOriginal('confirmed_at') null → skip).
        // 🔀 2026-10-23 (jin «계약금·판매잔금 기록이 없다») — 확정 여부와 상관없이 줄 추가·수정·삭제·확정을 남긴다.
        //    판정·형식은 PaymentAudit 단일 출처. ⚠️ 차량 패널의 bulk 삭제·수정은 훅을 안 타서 그 자리에서 따로 부른다.
        static::created(fn (FinalPayment $p) => PaymentAudit::created($p));
        static::updated(fn (FinalPayment $p) => PaymentAudit::updated($p));
        static::deleted(fn (FinalPayment $p) => PaymentAudit::deleted($p));

        // 큐 10 H5 — FinalPayment 신규 생성 시 ReceivableHistory(method=deposit) 자동 미러링.
        // ReceivableHistory에서 시작된 생성은 skipReceivableSync로 차단 (중복 방지).
        static::created(function (FinalPayment $p) {
            if (self::$skipReceivableSync) {
                return;
            }
            ReceivableHistory::create([
                'vehicle_id' => $p->vehicle_id,
                'final_payment_id' => $p->id,
                'collected_at' => $p->payment_date ?? now()->toDateString(),
                'collector_id' => null,
                'method' => 'deposit',
                'amount' => $p->amount,
                'note' => '판매 잔금 자동 미러링',
            ]);
        });
    }

    /**
     * 선행결함2 (2026-07-06, c-2) — 잔금 row 단위 잠금해제 cache key 단일 출처.
     * Vehicle::ledgerUnlockCacheKey(차량 단위)와 별개 네임스페이스 — 잔금 개별 정정용.
     */
    public static function ledgerUnlockCacheKey(int $finalPaymentId): string
    {
        return "final_payment_ledger_unlock:{$finalPaymentId}";
    }

    /**
     * 잠금해제 토큰 1회 소비 (읽기 + 즉시 삭제) — 정정 저장 1회 후 자동 재잠금.
     * VehicleLedgerUnlockService::unlockForFinalPayment 로 발급된 토큰을 updating 훅이 소비.
     */
    public function consumeLedgerUnlockToken(): ?array
    {
        if (! $this->id) {
            return null;
        }

        return Cache::pull(self::ledgerUnlockCacheKey($this->id));
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(InterVehicleTransfer::class, 'transfer_id');
    }

    public function financeConfirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }
}
