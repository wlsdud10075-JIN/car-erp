<?php

namespace App\Models;

use App\Exceptions\ClaimUsageException;
use App\Services\BuyerCashService;
use App\Services\ClaimUsage;
use App\Support\PaymentAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReceivableHistory extends Model
{
    protected $fillable = [
        'vehicle_id', 'final_payment_id', 'collected_at',
        'collector_id', 'method', 'amount', 'exchange_rate', 'note',
    ];

    protected $casts = [
        'collected_at' => 'date',
        'amount' => 'decimal:2',
        'exchange_rate' => 'decimal:4',
    ];

    /**
     * 회수방법 단일 출처 — 검증·UI·DB enum 이 전부 이 목록을 따른다.
     *
     * 🚨 값을 추가하면 **반드시 마이그레이션으로 DB enum 도 같이 늘릴 것.** 2026-07-28 적립금 배포가
     *    이걸 빠뜨려 3사에서 적립금 사용이 통째로 죽었다(1265 Data truncated → 차량 저장 롤백).
     *    로컬 SQLite 는 enum 을 강제하지 않아 테스트로도 안 잡힌다([[project_db_tier_mismatch]]).
     *    가드 = ReceivableMethodEnumTest (이 상수 ↔ 마이그레이션 enum 문자열 대조).
     */
    public const METHODS = ['deposit', 'cash', 'offset', 'other', 'write_off', 'savings', 'misc_loss', 'company_income'];   // company_income = 과입금 → 회사이익 전환(2026-10-16, 버튼 전용)

    /**
     * 사람이 회수이력 폼에서 **직접 고를 수 있는** 방법 — 검증이 이 목록을 쓴다.
     *
     * 🚫 `misc_loss`(잡손실)는 여기 없다. 그건 **과입금 정리 버튼만** 만드는 기록이라,
     *    손으로 넣으면 잔금 감액 없이 행만 생겨 실사 때 「정리했다는 기록인데 돈은 그대로」가 된다.
     *    미수 계산에서도 제외되는 미러 항목이라 넣어도 아무 숫자가 안 움직인다.
     *
     * 🧭 목록이 둘인 이유 = SKILLS §8 #59 의 「받을 수 있는 것 / 그릴 수 있는 것」과 같은 갈래.
     *    `METHODS` 는 **DB enum 과 대조하는 전체 목록**이고, 이쪽은 입력 허용분이다.
     */
    public const MANUAL_METHODS = ['deposit', 'cash', 'offset', 'other', 'write_off', 'savings'];

    /**
     * 소급 적재가 「미수를 0 으로 만들려고」 남긴 회수이력의 표식 (2026-08-28 ssancarerp 적재).
     *
     * 그 행은 **실제로 받은 돈이 아니다** — 적재 시점에 미납이던 금액을 기타(other) 로 적어
     * 미수를 0 으로 눕힌 기록이다(jin 확정, 🚫손실처리 아님). 그래서 화면상 완납인데
     * 실제로는 받아야 할 돈이 남아 있는 차가 생긴다(실측 ssancarerp 317 건 — 그중 45 대는
     * 금액이 **운임비와 정확히 일치**한다 = 물건값은 받고 운임만 못 받은 선적 묶음).
     *
     * 🔑 **표식은 이 문자열 하나뿐이다.** 채권관리 「임포트 정리분」 탭과
     *    `ssancarerp:convert-import-receivables` 가 같은 값을 본다 — 옮겨 적지 말 것(SKILLS §8 #45).
     * 🧭 `method='other'` 만으로 고르지 않는 이유 = 기타는 **사람이 실제 회수에도 쓰는** 방법이라
     *    그것만 보면 진짜 받은 돈까지 「안 받은 돈」으로 뜬다(오탐이 나는 목록은 곧 무시당한다).
     */
    public const IMPORT_CLEARED_NOTE_PREFIX = '과거데이터 임포트';

    /** 위 표식이 붙은 「미수 정리」 행 — 단일 출처. */
    public function scopeImportCleared($query)
    {
        return $query->where('method', 'other')
            ->where('note', 'like', self::IMPORT_CLEARED_NOTE_PREFIX.'%');
    }

    /**
     * 적립금(method=savings) 행이 vehicles.savings_used 를 갱신하는 걸 건너뛰는 플래그 (2026-07-28).
     * 판매탭에서 savings_used 가 바뀌면 Vehicle H6 가 기록용 미러 행을 만드는데, 그 행이 다시
     * savings_used 를 더하면 이중 반영된다 → Vehicle 이 이 플래그를 try/finally 로 세운다.
     * (deposit ↔ final_payments 미러의 FinalPayment::$skipReceivableSync 와 같은 패턴.)
     */
    public static bool $skipSavingsSync = false;

    /**
     * ✍️ 채권관리 「수정」에서 사람이 정한 입금 환율 (jin 2026-12-02 «채권관리에서는 입금된 금액의 환율을 수정할 수 있도록 —
     *    환차 정산은 안 해도 회사 매출을 정확히 적으려면 판매가에 넣은 환율로 계산해야 하는 금액이 이따금 있다»).
     *   자동 기록 기간에도 **이미 있는 「입금」 줄의 수정**에서만, 그 저장 한 번만 쓴다 — 화면이 값을 넣고 finally 로 비운다.
     *   확정된 입금 줄에도 적용된다(구: 자동 기록 기간엔 확정 줄 환율을 못 바꿨다). 출처 두 칸은 비운다 = 「사람이 적은 값」 표식.
     *   🚫 새 줄·다른 화면에서 켜지 않는다(새 줄은 서버가 전날 마감을 적는다). 2차 마감 차는 화면 가드가 먼저 막는다.
     */
    public static ?float $manualDepositRate = null;

    /** 판매탭 「클레임 사용」이 만든 상계 줄인가 (jin 2026-11-20) — 채권관리에서는 못 고친다(App\Services\ClaimUsage 만). */
    public function isClaimUse(): bool
    {
        return $this->source === ClaimUsage::SOURCE;
    }

    protected static function booted(): void
    {
        // 🧾 클레임 사용 줄은 서비스만 고친다 — 화면마다 막지 않고 여기서 막는다. 차량 삭제(DB cascade)는 모델을 안 거쳐 무관.
        $claimGuard = function (ReceivableHistory $h) {
            if ($h->getOriginal('source') === ClaimUsage::SOURCE && ! ClaimUsage::$writing) {
                throw new ClaimUsageException(__('vehicle.valmsg.claim_row_locked'));
            }
        };
        static::updating($claimGuard);
        static::deleting($claimGuard);

        // 🧾 감사 기록(jin 2026-11-03) — 현금·상계·기타·손실 줄. 판단·형식은 PaymentAudit 한 곳.
        static::created(fn (ReceivableHistory $h) => PaymentAudit::historyCreated($h));
        static::updated(fn (ReceivableHistory $h) => PaymentAudit::historyUpdated($h));
        static::deleted(fn (ReceivableHistory $h) => PaymentAudit::historyDeleted($h));

        static::saved(function (ReceivableHistory $h) {
            $h->syncFinalPayment();
            $h->syncSavingsUsed();
            $h->vehicle?->refreshCaches();

            /*
             * 🧾 **회수로 완납이 되면 정산을 만든다** (jin 2026-09-16).
             *
             * 정산 자동생성의 계기는 셋뿐이었다 — 판매 잔금 저장 · 거래완료 진입 · 인코텀즈/운임비 변경.
             * 그런데 미수를 0 으로 만드는 길은 그것만이 아니다. 채권관리에서 짜투리를 「기타」로 털면
             * 미수는 0 이 되는데 **판매 잔금이 안 생기고**(미러링은 「입금」 한 종류뿐),
             * 캐시 갱신은 raw update 라 `Vehicle::saved` 도 안 뜬다(SKILLS §8 #43).
             * ⇒ **아무 계기도 안 울려 정산이 영영 안 만들어진다.** 예외도 로그도 없다.
             *   실사고 = ssancarerp `263버8577`(2026-09-16 jin 제보) — 완납·인코텀즈·운임 다 넣었는데
             *   막는 사유가 `[]` 인 채로 정산이 0 건이었다.
             *
             * 🔑 사람 눈엔 「입금」으로 털든 「기타」로 털든 **같은 행위**다. 결과가 갈리면 안 된다.
             * ⚠️ `createSettlementIfComplete` 가 완납·담당자·정산없음·운임확정을 **전부 재가드**하므로
             *    조건 미달이면 no-op 이고, 「입금」처럼 잔금이 생기는 경로는 이미 만들어진 뒤라
             *    `already_exists` 로 걸려 **두 번 만들어지지 않는다**.
             * ⚠️ `fresh()` 로 다시 읽는다 — 훅 안의 `$h->vehicle` 은 방금 넣은 회수이력을 모를 수 있다(§8 #43).
             * ⚠️ auth 가드 = 시드·적재·artisan 대량 유입 차단(다른 두 계기와 같은 정책).
             */
            if (auth()->check()) {
                $h->vehicle?->fresh()?->createSettlementIfComplete('자동 생성 — 채권 회수로 완납 진입 시');
            }
        });

        static::deleted(function (ReceivableHistory $h) {
            if ($h->method === 'savings') {
                // 적립금 행 삭제 = 사용 취소 → savings_used 되돌림(음수 delta → SavingsStatus REFUND).
                $h->applySavingsUsedDelta(-(float) $h->amount);

                return;   // applySavingsUsedDelta 안의 vehicle save → refreshCaches 연쇄
            }
            if ($h->final_payment_id) {
                FinalPayment::find($h->final_payment_id)?->delete();

                // FinalPayment::deleted 트리거 → 부모 차량 refreshCaches
                return;
            }
            $h->vehicle?->refreshCaches();
        });
    }

    /**
     * 적립금 회수(method=savings) ↔ vehicles.savings_used 동기화 (2026-07-28, jin).
     *
     * 채권관리 드로어에서 "적립금"으로 회수를 기록하면 그 금액만큼 savings_used 를 증감시킨다.
     * 잔액 차감(SavingsStatus USED/REFUND)·미수 반영은 전부 Vehicle H6 가 delta 를 보고 처리하므로
     * 여기서는 컬럼만 옮기면 된다 — 적립금 잔액 로직을 두 벌 만들지 않는 게 핵심.
     *
     * - 신규(savings) → +amount
     * - 금액 수정      → +(new - old)
     * - 방법 변경(savings → 다른 것) → 이전 금액만큼 되돌림
     */
    public function syncSavingsUsed(): void
    {
        if (self::$skipSavingsSync) {
            return;   // Vehicle H6 가 만든 미러 행 — 이미 savings_used 에 반영된 값이다
        }

        $wasSavings = $this->getOriginal('method') === 'savings';
        $isSavings = $this->method === 'savings';
        if (! $wasSavings && ! $isSavings) {
            return;
        }

        $oldAmount = $wasSavings && $this->exists ? (float) ($this->getOriginal('amount') ?? 0) : 0.0;
        $newAmount = $isSavings ? (float) ($this->amount ?? 0) : 0.0;
        $delta = $newAmount - $oldAmount;

        $this->applySavingsUsedDelta($delta);
    }

    /** savings_used 에 delta 적용 — Vehicle H6 가 잔액(SavingsStatus)·미수를 이어서 처리한다. */
    private function applySavingsUsedDelta(float $delta): void
    {
        if (abs($delta) < 0.01) {
            return;
        }
        $vehicle = $this->vehicle;
        if (! $vehicle) {
            return;
        }

        Vehicle::$skipSavingsHistory = true;   // 미러 행 재생성 방지 (이 행이 곧 그 기록)
        try {
            $vehicle->savings_used = (float) ($vehicle->savings_used ?? 0) + $delta;
            $vehicle->save();
        } finally {
            Vehicle::$skipSavingsHistory = false;
        }
    }

    /**
     * final_payments와의 양방향 미러링 동기화.
     *
     * - method=deposit + 미연결 → 새 final_payment 생성 + 링크
     * - method=deposit + 연결됨 → 링크된 final_payment 갱신
     * - method!=deposit + 연결됨 → 링크된 final_payment 삭제 (method 변경 케이스)
     * - method!=deposit + 미연결 → 무동작
     */
    public function syncFinalPayment(): void
    {
        if ($this->method === 'deposit') {
            // 🧾 판매 잔금이 먼저 생겨 거꾸로 미러된 회수 줄(FinalPayment::created) — 금액·날짜는 이미 같고,
            //    여기서 다시 쓰면 실무자가 적은 잔금 비고가 「회수: 판매 잔금 자동 미러링」으로 덮인다(jin 2026-11-14).
            //    getChanges() 가 비어 있음 = 이번 저장이 insert — 같은 요청에서 그 줄을 이어서 고치면 종전대로 넘긴다.
            if ($this->wasRecentlyCreated && $this->final_payment_id && $this->getChanges() === []) {
                return;
            }

            $payload = [
                'amount' => $this->amount,
                'payment_date' => $this->collected_at,
            ];
            // 비고는 채권관리에서 회수 줄을 새로 만들거나 비고를 고쳤을 때만 잔금으로 넘긴다 —
            //   금액·날짜만 고쳐도 비고까지 다시 쓰면 잔금에 적힌 비고가 매번 덮인다.
            if (! $this->final_payment_id || $this->wasChanged('note')) {
                $payload['note'] = '회수: '.($this->note ?? '');
            }
            // 환율 편집 반영 (Phase 3, 2026-07-13) — 환율이 명시된 경우에만 미러링.
            //   ⚠️ null 을 항상 넣으면 역방향 미러(FinalPayment::created→RH)가 FP 기존 환율을 null 로 덮어씀.
            //   raw update 라 FinalPayment::saving 훅 미발동 → amount_krw 를 훅과 동일 공식으로 직접 계산.
            // 💱 판매잔금 환율 자동 기록 기간(jin 2026-11-17) — 채권관리 입금도 사람이 적은 환율 대신 「입금일 전날 마감」.
            //    새 잔금 · 미확정 잔금의 날짜가 바뀐 때 · 미확정인데 환율이 빈 때만. 확정된 잔금의 환율은 그대로 둔다.
            $autoRate = null;
            $cur = $this->vehicle?->currency;
            if (Setting::paymentRateAutoActive() && $cur && $cur !== 'KRW') {
                $linked = $this->final_payment_id ? FinalPayment::find($this->final_payment_id) : null;
                $date = substr((string) $this->collected_at, 0, 10);
                $autoRate = ($linked && self::$manualDepositRate !== null)
                    ? ['exchange_rate' => self::$manualDepositRate, 'rate_source_date' => null, 'rate_kind' => null]   // ✍️ 사람이 정한 값
                    : ((! $linked || ($linked->confirmed_at === null
                        && ($linked->payment_date?->toDateString() !== $date || $linked->exchange_rate === null)))
                    ? FinalPayment::autoRateFieldsOrBlank($cur, $date)
                    : []);   // 확정 잔금 — 환율을 안 건드린다
                // 환율은 그대로 두는 줄도 금액이 바뀌면 원화 환산은 다시 맞춘다 (2026-12-02 — raw update 라 훅이 안 돌아
                //   자동 기록 기간에 금액만 고치면 amount_krw 가 옛 금액으로 남았다. 정산 계산엔 안 쓰이는 보관값).
                if ($autoRate === [] && $linked && $linked->exchange_rate !== null) {
                    $amt = (float) ($this->amount ?? 0);
                    $payload['amount_krw'] = $amt > 0 ? round($amt * (float) $linked->exchange_rate, 2) : null;
                }
            }
            if ($autoRate !== null) {
                if ($autoRate !== []) {
                    $rate = (float) ($autoRate['exchange_rate'] ?? 0);
                    $amt = (float) ($this->amount ?? 0);
                    $payload += $autoRate;
                    $payload['amount_krw'] = ($rate > 0 && $amt > 0) ? round($amt * $rate, 2) : null;
                    static::query()->whereKey($this->id)->update(['exchange_rate' => $autoRate['exchange_rate']]);   // 회수 줄도 같은 값(raw — 재진입 방지)
                }
            } elseif ($this->exchange_rate !== null) {
                $rate = (float) $this->exchange_rate;
                $amt = (float) ($this->amount ?? 0);
                $payload['exchange_rate'] = $this->exchange_rate;
                $payload['amount_krw'] = ($rate > 0 && $amt > 0) ? round($amt * $rate, 2) : null;
            }

            if ($this->final_payment_id) {
                // 🧾 raw update 라 판매 입금 줄 훅이 안 뜬다 — 채권관리에서 금액·날짜·환율을 고친 것이 로그에 안 남았다(2026-11-03).
                //    막 생긴 회수 줄(= 판매 잔금이 먼저 생겨 거꾸로 미러된 것)은 같은 값을 다시 쓰는 것뿐이라 남기지 않는다.
                if (! $this->wasRecentlyCreated) {
                    PaymentAudit::updatingRow(FinalPayment::with('vehicle')->find($this->final_payment_id), $payload);
                }
                $amountBefore = (float) (FinalPayment::whereKey($this->final_payment_id)->value('amount') ?? 0);
                FinalPayment::where('id', $this->final_payment_id)->update($payload);
                // query builder update — 모델 이벤트 미발생. 캐시는 saved 핸들러에서 별도 refresh.
                // 🚨 바이어 현금 원장(2026-09-04) — 모델 훅이 안 뜨므로 배분을 직접 다시 맞춘다.
                //   안 부르면 확정분의 금액만 바뀌고 현금은 그대로라 둘이 조용히 어긋난다.
                // 🧭 **금액이 바뀐 때만** 다시 맞춘다 (jin 2026-12-02 «수정인데 왜 현금이 부족하다고 뜨지?») — 환율·날짜·비고만 고친
                //    저장은 현금을 더 쓰지 않는다. 구: 매번 「현금이 충분한가」를 검사해, 현금 기재 없이 확정된 입금 줄은
                //    환율만 고쳐도 「필요 5,000 / 남은 현금 0」으로 막혔다.
                $fp = FinalPayment::find($this->final_payment_id);
                if ($fp && abs((float) $fp->amount - $amountBefore) > 0.005) {
                    app(BuyerCashService::class)->resyncAfterRawUpdate($fp);
                }
            } else {
                // 큐 10 H5 — FinalPayment::created가 또 ReceivableHistory를 만들지 못하게 flag.
                FinalPayment::$skipReceivableSync = true;
                try {
                    $fp = FinalPayment::create(array_merge($payload, ['vehicle_id' => $this->vehicle_id]));
                } finally {
                    FinalPayment::$skipReceivableSync = false;
                }
                // self-update를 query builder로 처리해서 saved 재진입 방지
                static::query()->where('id', $this->id)->update(['final_payment_id' => $fp->id]);
                $this->final_payment_id = $fp->id;
            }

            return;
        }

        // method가 deposit이 아닌데 링크가 남아 있으면 (method 변경된 경우) 정리
        if ($this->final_payment_id) {
            FinalPayment::find($this->final_payment_id)?->delete();
            static::query()->where('id', $this->id)->update(['final_payment_id' => null]);
            $this->final_payment_id = null;
        }
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collector_id');
    }

    public function finalPayment(): BelongsTo
    {
        return $this->belongsTo(FinalPayment::class);
    }
}
