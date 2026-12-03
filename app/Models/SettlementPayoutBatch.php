<?php

namespace App\Models;

use App\Console\Commands\AlimtalkMonthlyClosing;
use App\Services\BizmAlimtalkService;
use App\Services\Payout\BatchPayoutBreakdown;
use App\Support\AlimtalkRecipients;
use App\Support\ColumnLabel;
use App\Support\SettlementCkBatch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

/**
 * Phase 2 (jin 2026-07-07) — 월정산 정산지급 승인 사다리.
 *
 * [관리](rank1)/업무관리자(rank2) 제출 → 제출자보다 위 계단이 순서대로 서명(current_level 정확 일치) →
 * 대표(admin, rank3=TOP) 최종 승인 시 배치 전 confirmed 정산 일괄 paid(상태만). super(4)=override 즉시 완료.
 * 정산 지급(1차)만 대상. 2차+환차는 carryover 이월(별개).
 */
class SettlementPayoutBatch extends Model
{
    public const TOP_RANK = 3;   // 대표(admin) — 고객사 사다리 최상단

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'month', 'submitter_id', 'submitter_rank', 'current_level', 'current_step', 'status',
        // 🚪 종류(월정산/퇴사 정산) + 퇴사 배치의 그 한 사람 (jin 2026-10-15). 마이그레이션 2026_10_15_000002 주석 참조.
        'kind', 'salesman_id',
        'breakdown_snapshot',
        'total_payout', 'settlement_count', 'submitted_at', 'decided_at', 'reject_reason', 'finalized_at', 'finalized_by',
        // 2026-10-07 jin — 승인요청 마지막 발송 시각(재전송 연타 방지 · 발송 결과 표시). 마이그레이션 주석 참조.
        'request_notified_at',
    ];

    protected $casts = [
        'submitted_at' => 'datetime',
        'decided_at' => 'datetime',
        'finalized_at' => 'datetime',
        'request_notified_at' => 'datetime',
        'breakdown_snapshot' => 'array',
    ];

    // ── 🚪 배치 종류 (jin 2026-10-15 「퇴사자 사용 씬」) ──────────────────────────────────────────
    /** 월정산 — 그 달 확정 정산 전부(종전). 월 마감·「월당 pending 1건」은 이 종류만 센다. */
    public const KIND_MONTH = 'month';

    /** 퇴사 정산 — 프리랜서 퇴사자 한 사람의 미지급 정산·미청산 이월을 날짜와 무관하게 바로 결재에 올린다. 달을 닫지 않는다. */
    public const KIND_LEAVER = 'leaver';

    public function isLeaverBatch(): bool
    {
        return $this->kind === self::KIND_LEAVER;
    }

    /**
     * 🧾 내수직원 월정산 (jin 2026-11-03) — 그 달 평가수수료 표가 올라온 내수직원들의 「총 평가사수수료」를 별도 결재선으로 지급.
     * 정산(차량)은 0건, 총액 = 그 사람들의 그 달 급여 줄 합. 달을 닫지 않는다 · 월결산 보고를 안 부른다.
     * 회사 토글(Setting::domesticPayoutEnabled)이 켜진 회사에서만 생긴다.
     */
    public const KIND_DOMESTIC = 'domestic';

    public function isDomesticBatch(): bool
    {
        return $this->kind === self::KIND_DOMESTIC;
    }

    public function scopeDomestic($q)
    {
        return $q->where('kind', self::KIND_DOMESTIC);
    }

    /** 사내직원 월정산 화면 쪽 — 월정산·퇴사 정산(내수직원 월정산 제외). */
    public function scopeNotDomestic($q)
    {
        return $q->where('kind', '!=', self::KIND_DOMESTIC);
    }

    /** 그 달 내수직원 월정산에 들어갈 사람 id — 조건은 급여 인원과 같은 곳(BatchPayoutBreakdown) 한 곳. */
    public static function domesticSalesmanIds(string $month): Collection
    {
        return BatchPayoutBreakdown::domesticSalesmanIds($month);
    }

    /** 내수직원 월정산 총액 = 그 사람들의 그 달 급여 줄 합(업로드가 「총 평가사수수료」 한 줄로 넣는다). */
    public static function domesticPayoutTotal(string $month, Collection $ids): int
    {
        return (int) PayrollEntry::query()->where('month', $month)->whereIn('salesman_id', $ids)->countedInPay()->sum('amount');
    }

    /** 퇴사 배치의 그 한 사람(월정산은 NULL). */
    public function salesman(): BelongsTo
    {
        return $this->belongsTo(Salesman::class);
    }

    public function scopeMonthly($q)
    {
        return $q->where('kind', self::KIND_MONTH);
    }

    public function scopeLeaver($q)
    {
        return $q->where('kind', self::KIND_LEAVER);
    }

    /**
     * 해당 월(Y-m)이 마감됐나 — 승인(지급)된 **월정산** 배치가 1건이라도 있으면 닫힘 (jin 2026-07-18).
     * 🚪 퇴사 배치(kind=leaver)는 세지 않는다 — 10월 20일 퇴사 배치 승인이 10월을 닫으면 월결산 보고가 반쪽으로 나가고
     *    뒤늦게 생긴 정산이 다음 달로 밀린다(2026-10-15). 가드 = LeaverSettlementTest.
     * "6월 마감되면 그 순간 끝. 늦게 완성된 건은 완성된 달(현재 열린 달)에 포함" 규칙의 기준.
     * pending/rejected/cancelled 배치는 마감 아님 (approved = execute()로 실지급 상태만).
     */
    public static function isMonthClosed(string $ym): bool
    {
        return self::monthly()->where('month', $ym)->where('status', self::STATUS_APPROVED)->exists();
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitter_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(SettlementPayoutApproval::class, 'batch_id');
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(Settlement::class, 'payout_batch_id');
    }

    // ── 월정산 v3 결재선 (jin 2026-10-08) ──────────────────────────────────────
    //   행이 있으면 **steps 모드**(상신 때 고른 부장 → 상무 → 대표, 건너뛴 직급은 행 없음), 없으면 종전 사다리(current_level).
    //   모드는 **배치 단위**다 — 직급을 아무도 안 넣은 회사(또는 배포 전에 올라간 배치)는 행이 0개라 종전과 똑같이 돈다.

    public function steps(): HasMany
    {
        return $this->hasMany(SettlementPayoutBatchStep::class, 'batch_id')->orderBy('seq');
    }

    public function batchChanges(): HasMany   // ⚠️ `changes` 는 Eloquent 가 쓰는 속성 이름(getChanges)이라 관계 이름으로 못 쓴다
    {
        return $this->hasMany(SettlementPayoutBatchChange::class, 'batch_id')->orderBy('id');
    }

    public function isStepsMode(): bool
    {
        return $this->relationLoaded('steps') ? $this->steps->isNotEmpty() : $this->steps()->exists();
    }

    /** 지금 결재 차례인 칸(steps 모드). */
    public function currentStep(): ?SettlementPayoutBatchStep
    {
        if ($this->current_step === null) {
            return null;
        }
        $steps = $this->relationLoaded('steps') ? $this->steps : $this->steps()->get();

        return $steps->firstWhere('seq', (int) $this->current_step);
    }

    /**
     * 지금 결재할 사람들 — steps 모드 = 그 칸의 한 사람 / 종전 = 그 계단 전원(permission). 알림톡 수신자·화면 라벨이 이것만 본다.
     *
     * @return Collection<int, User>
     */
    public function currentApprovers(): Collection
    {
        if ($this->isStepsMode()) {
            $u = $this->currentStep()?->approver;

            return $u ? collect([$u]) : collect();
        }

        return AlimtalkRecipients::payoutApproverUsers((int) $this->current_level);
    }

    /** 화면 라벨 — steps 모드 「부장 박부장」 / 종전은 호출부가 levelLabel(current_level). */
    public function currentStepLabel(): ?string
    {
        $step = $this->currentStep();

        return $step ? $step->title.' '.($step->approver?->name ?? '-') : null;
    }

    /** 승인 대기 중이고 이 사람 차례인 배치 — 사이드바 뱃지·목록이 같은 판정을 쓴다. */
    public function scopeAwaitingDecisionBy($q, User $u)
    {
        $q->where('status', self::STATUS_PENDING);
        if ($u->isSuperAdmin()) {
            return $q;
        }

        return $q->where(function ($w) use ($u) {
            $w->where(fn ($legacy) => $legacy->whereDoesntHave('steps')->where('current_level', $u->approvalRank()))
                ->orWhereHas('steps', fn ($st) => $st->whereColumn('seq', 'settlement_payout_batches.current_step')
                    ->where('approver_user_id', $u->id)->where('status', 'pending'));
        });
    }

    /**
     * 결재선 선택지 — 직급(부장/상무/대표)별 최고관리자. 비어 있으면 그 회사는 종전 사다리로만 돈다.
     *
     * @return array<string, Collection<int, User>> title => users
     */
    public static function approvalLineOptions(): array
    {
        $users = User::query()->where('permission', 'admin')->where('is_viewer', false)->whereIn('approval_title', User::APPROVAL_TITLES)->orderBy('name')->get();
        $out = [];
        foreach (User::APPROVAL_TITLES as $title) {
            $picked = $users->where('approval_title', $title)->values();
            if ($picked->isNotEmpty()) {
                $out[$title] = $picked;
            }
        }

        return $out;
    }

    /** 지난번 steps 모드 배치의 결재선(title => user_id) — 제출 모달 기본값. */
    public static function lastStepsLine(): array
    {
        $last = self::query()->whereHas('steps')->orderByDesc('id')->with('steps')->first();
        if (! $last) {
            return [];
        }

        return $last->steps->mapWithKeys(fn ($st) => [$st->title => (int) $st->approver_user_id])->all();
    }

    /**
     * 상신 뒤 바뀐 칸 — salesman_id => [field, …]. 카드가 노란 표시에 쓴다.
     * `$bd`(카드 데이터)를 주면 「제출 뒤 실지급이 바뀐 정산」이 있는 사람에 'settlement_pay' 를 더한다(2026-10-21).
     */
    public function changedFieldsBySalesman(?array $bd = null): array
    {
        $changes = $this->relationLoaded('batchChanges') ? $this->batchChanges : $this->batchChanges()->get();

        $out = $changes->whereNotNull('salesman_id')->groupBy('salesman_id')
            ->map(fn ($g) => $g->pluck('field')->unique()->values()->all())->all();
        if ($bd !== null) {
            foreach (self::settlementPayoutChangesIn($bd) as $c) {
                $out[$c['salesman_id']] = array_values(array_unique([...($out[$c['salesman_id']] ?? []), 'settlement_pay']));
            }
        }

        return $out;
    }

    /**
     * 🧾 **제출 뒤 실지급이 바뀐 정산** (jin 2026-10-21 «바뀐걸 찾아낼 수 있는 방안»).
     *
     * 기준 = 제출 때 박제(`settlements.payout_submitted_krw`) ↔ 카드의 차량 실지급(진행 중 = 지금 값, 끝난 배치 = 승인 때 박제).
     * 🔑 훅으로 잡지 않고 **값을 비교**한다 — 판매가·환율·비용·잔금·일괄 도구 어느 길로 바뀌어도 잡힌다(§8 #102 「계기」 문제).
     * 무엇이 바뀌었는지는 그 차의 감사로그(제출 뒤 회계 칸)로 붙인다.
     *
     * @return list<array{salesman_id:int, name:string, settlement_id:int, vehicle_number:string, before:int, after:int, hints:list<string>}> hints = 「판매가 9,947 → 9,317 (10-12 이름)」
     */
    public function settlementPayoutChanges(?array $bd = null): array
    {
        $rows = self::settlementPayoutChangesIn($bd ?? $this->breakdownForDisplay());
        if ($rows === []) {
            return [];
        }
        $vehicleIds = Settlement::withTrashed()->whereIn('id', array_column($rows, 'settlement_id'))->pluck('vehicle_id', 'id');
        $logs = AuditLog::query()
            ->where('auditable_type', Vehicle::class)
            ->whereIn('auditable_id', $vehicleIds->values()->filter()->all())
            ->where('action', 'updated')
            ->whereIn('column_name', self::PAYOUT_DRIVER_COLUMNS)
            ->when($this->submitted_at, fn ($q) => $q->where('created_at', '>=', $this->submitted_at))
            ->when($this->decided_at, fn ($q) => $q->where('created_at', '<=', $this->decided_at))
            ->with('user:id,name')->orderBy('id')->get()->groupBy('auditable_id');
        foreach ($rows as &$r) {
            $vid = (int) ($vehicleIds[$r['settlement_id']] ?? 0);
            // 예: 「판매가 9,947 → 9,317 (10-12 홍길동)」 — 숫자는 콤마, 소수 .00 은 떼고
            $num = fn ($v) => is_numeric($v) ? number_format((float) $v, fmod((float) $v, 1.0) == 0.0 ? 0 : 2) : (string) $v;
            $r['hints'] = ($logs->get($vid) ?? collect())->map(fn (AuditLog $a) => ColumnLabel::column('vehicles', $a->column_name)
                .' '.$num($a->old_value).' → '.$num($a->new_value)
                .' ('.$a->created_at?->format('m-d').($a->user?->name ? ' '.$a->user->name : '').')')->values()->all();
        }
        unset($r);

        return $rows;
    }

    /** 실지급을 움직이는 차량 칸 — 「무엇이 바뀌었나」 힌트용(감사 대상 칸만 잡힌다). */
    public const PAYOUT_DRIVER_COLUMNS = [
        'sale_price', 'commission', 'auto_loading', 'tax_dc', 'exchange_rate', 'currency',
        'purchase_price', 'selling_fee',
        'cost_deregistration', 'cost_license', 'cost_towing', 'cost_carry', 'cost_shoring',
        'cost_insurance', 'cost_transfer', 'cost_parking', 'cost_extra1', 'cost_extra2',
    ];

    /** 카드 데이터에서 「제출 때 ≠ 지금」 차량만 뽑는다(쿼리 없음). */
    public static function settlementPayoutChangesIn(array $bd): array
    {
        $out = [];
        foreach ($bd['people'] ?? [] as $p) {
            foreach ($p['vehicles'] ?? [] as $v) {
                $before = $v['submitted_payout'] ?? null;
                if ($before === null || (int) $before === (int) $v['actual_payout']) {
                    continue;
                }
                $out[] = [
                    'salesman_id' => (int) $p['salesman_id'], 'name' => (string) $p['name'],
                    'settlement_id' => (int) $v['id'], 'vehicle_number' => (string) $v['vehicle_number'],
                    'before' => (int) $before, 'after' => (int) $v['actual_payout'], 'hints' => [],
                ];
            }
        }

        return $out;
    }

    public function recordChange(User $by, ?int $salesmanId, string $field, ?int $before, ?int $after, ?string $note = null): SettlementPayoutBatchChange
    {
        return $this->batchChanges()->create([
            'user_id' => $by->id, 'salesman_id' => $salesmanId, 'field' => $field,
            'before' => $before, 'after' => $after, 'note' => $note !== null ? mb_substr($note, 0, 200) : null, 'created_at' => now(),
        ]);
    }

    /** 조정·인센티브를 손댈 수 있는 사람 — 제출 권한자 + 최고관리자(결재자 전원, jin «기존 최고관리자와 동일 권한 + 금액 고칠 수 있게»). */
    public static function canEditAdjustments(User $u): bool
    {
        return $u->canSubmitPayoutBatch() || $u->isAdmin();
    }

    /**
     * 결재 중 추가 인센티브(사람당 N건). 결재는 **멈춘 단계부터 이어서** — step 포인터를 건드리지 않고 변경 이력만 남긴다.
     * ⚠️ 이미 나간 알림톡의 「총액」은 그 시점 값이다(재발송 안 함 — 카드가 노란 표시로 알린다).
     */
    public function addIncentive(User $by, int $salesmanId, int $amount, string $reason): SettlementPayoutAdjustment
    {
        $before = (int) $this->adjustments()->where('salesman_id', $salesmanId)->where('kind', SettlementPayoutAdjustment::KIND_INCENTIVE)->sum('amount');
        $adj = $this->addAdjustment($by, $salesmanId, $amount, $reason, null, SettlementPayoutAdjustment::KIND_INCENTIVE);
        $this->recordChange($by, $salesmanId, SettlementPayoutBatchChange::FIELD_INCENTIVE, $before, $before + $amount, $reason);

        return $adj;
    }

    public function removeIncentive(User $by, int $adjustmentId): void
    {
        $adj = $this->adjustments()->find($adjustmentId);
        if (! $adj) {
            return;
        }
        $before = (int) $this->adjustments()->where('salesman_id', $adj->salesman_id)->where('kind', $adj->kind)->sum('amount');
        $this->removeAdjustment($by, $adjustmentId);
        $field = $adj->kind === SettlementPayoutAdjustment::KIND_INCENTIVE ? SettlementPayoutBatchChange::FIELD_INCENTIVE : SettlementPayoutBatchChange::FIELD_ADJUSTMENT;
        $this->recordChange($by, (int) $adj->salesman_id, $field, $before, $before - (int) $adj->amount, '삭제: '.$adj->reason);
    }

    /** 카드 데이터 — 끝난 배치(승인·반려)는 박제, 진행 중은 지금 값. 반려돼도 내용이 그대로 보인다(jin). */
    public function breakdownForDisplay(): array
    {
        if ($this->status === self::STATUS_PENDING) {
            return BatchPayoutBreakdown::forBatch($this);
        }
        if (is_array($this->breakdown_snapshot) && isset($this->breakdown_snapshot['people'])) {
            return $this->breakdown_snapshot;
        }
        // 🧾 배포 전에 끝난 배치(박제 없음)는 **처음 그릴 때 박제**한다 — 안 하면 뒤에 들어온 급여·2차 마감이 지난달 카드를 바꾼다.
        //    ⚠️ 반려 배치는 정산이 이미 풀려 있어 사람 카드가 비어 있을 수 있다(그 시점엔 되돌릴 자료가 없다) — 그래도 박제해 더는 흔들리지 않게.
        $bd = BatchPayoutBreakdown::forBatch($this);
        $this->forceFill(['breakdown_snapshot' => $bd])->saveQuietly();

        return $bd;
    }

    /** 월정산 수동 조정 (jin 2026-07-08) — 담당자별 +/− 조정, 배치 총액에만 반영. */
    public function adjustments(): HasMany
    {
        return $this->hasMany(SettlementPayoutAdjustment::class, 'batch_id');
    }

    /** 배치 총액 재계산 — 정산 실지급 합 + 조정 합(음수 포함). 조정 변경 시 호출. 내수직원 월정산 = 그 사람들의 그 달 급여 합. */
    public function recomputeTotal(): void
    {
        if ($this->isDomesticBatch()) {
            $ids = BatchPayoutBreakdown::domesticIdsOf($this);
            $this->total_payout = self::domesticPayoutTotal($this->month, $ids);
            $this->settlement_count = $ids->count();
            $this->save();

            return;
        }
        $settleSum = (int) $this->settlements()->get()->sum(fn ($s) => $s->actual_payout);
        $adjSum = (int) $this->adjustments()->sum('amount');
        $this->total_payout = max(0, $settleSum + $adjSum);
        $this->save();
    }

    /**
     * 조정 추가 — pending 배치 + 관리 권한. 사유 필수. 총액 재계산 + 감사로그.
     *
     * 2026-08-06 (jin) — 입력 경로는 **정산관리 제출 모달 하나**다(월정산 화면의 조정 UI 제거).
     * `$cancelVehicleIds` 가 있으면 매입취소 손실 차감이라는 뜻이고, 배치 최종 승인 시
     * 그 차량들의 `cancel_loss_settled_at` 이 자동으로 찍힌다.
     *
     * @param  array<int, int>|null  $cancelVehicleIds
     */
    public function addAdjustment(User $by, int $salesmanId, int $amount, string $reason, ?array $cancelVehicleIds = null, ?string $kind = null): SettlementPayoutAdjustment
    {
        // 종류(v3) — 손실 차감은 cancel_vehicle_ids 로 자명하므로 생략 가능. 그 외 기본 manual.
        $kind ??= $cancelVehicleIds ? SettlementPayoutAdjustment::KIND_LOSS : SettlementPayoutAdjustment::KIND_MANUAL;
        if (! in_array($kind, SettlementPayoutAdjustment::KINDS, true)) {
            throw new \DomainException('알 수 없는 조정 종류입니다.');
        }
        if ($this->status !== self::STATUS_PENDING) {
            throw new \DomainException('승인 대기 중인 배치에만 조정을 추가할 수 있습니다.');
        }
        if (! self::canEditAdjustments($by)) {
            throw new \DomainException('조정 입력 권한이 없습니다.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new \DomainException('조정 사유는 필수입니다.');
        }
        if ($amount === 0) {
            throw new \DomainException('조정 금액은 0이 될 수 없습니다.');
        }

        return DB::transaction(function () use ($by, $salesmanId, $amount, $reason, $cancelVehicleIds, $kind) {
            $adj = $this->adjustments()->create([
                'salesman_id' => $salesmanId,
                'amount' => $amount,
                'kind' => $kind,
                'reason' => $reason,
                'cancel_vehicle_ids' => $cancelVehicleIds ?: null,
                'created_by' => $by->id,
            ]);
            $this->recomputeTotal();
            AuditLog::create([
                'user_id' => $by->id, 'approval_request_id' => null,
                'auditable_type' => self::class, 'auditable_id' => $this->id,
                'action' => 'payout_adjustment_added', 'column_name' => 'amount',
                'old_value' => null, 'new_value' => $amount.' ('.$reason.')',
                'ip_address' => request()?->ip(),
            ]);

            return $adj;
        });
    }

    /** 조정 삭제 — pending 배치 + 관리 권한. 총액 재계산 + 감사로그. */
    public function removeAdjustment(User $by, int $adjustmentId): void
    {
        if ($this->status !== self::STATUS_PENDING) {
            throw new \DomainException('승인 대기 중인 배치에서만 조정을 삭제할 수 있습니다.');
        }
        if (! self::canEditAdjustments($by)) {
            throw new \DomainException('조정 삭제 권한이 없습니다.');
        }
        $adj = $this->adjustments()->find($adjustmentId);
        if (! $adj) {
            return;
        }

        DB::transaction(function () use ($by, $adj) {
            $amount = $adj->amount;
            $reason = $adj->reason;
            $adj->delete();
            $this->recomputeTotal();
            AuditLog::create([
                'user_id' => $by->id, 'approval_request_id' => null,
                'auditable_type' => self::class, 'auditable_id' => $this->id,
                'action' => 'payout_adjustment_removed', 'column_name' => 'amount',
                'old_value' => $amount.' ('.$reason.')', 'new_value' => null,
                'ip_address' => request()?->ip(),
            ]);
        });
    }

    /**
     * 그 달에 배치로 나갈 수 있는 확정 정산 id — **제출 미리보기와 실제 제출의 단일 출처**.
     *
     * 정산관리 제출 모달이 "무엇이 얼마나 나가나"를 보여주고, submitForMonth 가 같은 목록으로
     * 배치를 만든다. 두 곳이 각자 조건을 들고 있으면 미리보기와 실제가 조용히 갈린다.
     *
     * @return Collection<int, int>
     */
    public static function eligibleSettlementIds(string $month): Collection
    {
        // A-3 (2026-07-08) — 귀속월 앵커 = attributed_month(완납월, 달력 1일~말일). NULL(백필 전/누락)은 기존 앵커 fallback.
        [$start, $end] = SettlementCkBatch::monthRange($month);
        $monthStart = $month.'-01';

        $ids = Settlement::query()
            ->where('settlement_status', 'confirmed')
            ->whereNull('payout_batch_id')
            ->where(function ($q) use ($monthStart, $start, $end) {
                // 성능(jin 2026-07-23): attributed_month 인덱스 유지 위해 whereDate→시간경계 범위(DB tier 불일치 대응).
                $q->whereBetween('attributed_month', [$monthStart.' 00:00:00', $monthStart.' 23:59:59'])
                    ->orWhere(function ($q2) use ($start, $end) {
                        $q2->whereNull('attributed_month')
                            ->whereRaw('COALESCE(confirmed_at, created_at) >= ?', [$start])
                            ->whereRaw('COALESCE(confirmed_at, created_at) < ?', [$end]);
                    });
            })
            ->pluck('id');

        if ($ids->isEmpty()) {
            return $ids;
        }

        // 지급 게이트 (jin 2026-07-08) — 미수 있는 차량의 정산은 배치에서 제외(지급보류).
        //   근거: 받을 돈(미수)을 다 못 받았는데 영업 정산을 지급하면 회사 리스크 + 수금 동기 약화.
        //   완납 기준 A-3로 생성돼도, 운임비 후입력 등으로 완납 후 미수가 재발하면 지급 시점에 재차단.
        //   비파괴적 — 정산은 유지(귀속월·스냅샷 보존), 지급만 보류. 완납되면 다음 배치에 자동 재진입.
        //   🚪 예외(게이트 오버라이드)가 걸린 정산은 통과 — 판정은 `isPayoutHeldByUnpaid()` 단일 출처
        //      (조건을 여기 옮겨 적으면 「뱃지는 없는데 배치에서 빠지는」 형태가 된다 — §8 #44).
        // 🚪 지급 대상이 아닌 담당자(자매 회사 계정 등)의 정산은 배치에 안 넣는다 (jin 2026-09-16).
        //    판정은 `isPayoutExcludedBySalesman()` 단일 출처 — 조건을 여기 옮겨 적으면
        //    「목록엔 빠졌다고 뜨는데 배치엔 들어가는」 형태가 된다(§8 #44).
        // 🚪 프리랜서 퇴사자의 정산은 퇴사 배치 전용 (jin 2026-10-15 «이중으로 정산되지 않게») — 판정은 `isReservedForLeaverBatch()` 한 곳.
        return Settlement::whereIn('id', $ids)->with(['vehicle', 'salesman'])->get()
            ->reject(fn (Settlement $s) => $s->isPayoutExcludedBySalesman())
            ->reject(fn (Settlement $s) => $s->isReservedForLeaverBatch())
            ->reject(fn (Settlement $s) => $s->isPayoutHeldByUnpaid())
            ->pluck('id');
    }

    /**
     * 🚪 **퇴사 배치로 나갈 수 있는 그 사람의 확정 정산 id** — 정산관리 「퇴사자」 미리보기와 `submitForLeaver` 의 단일 출처 (jin 2026-10-15).
     *
     * 월과 무관하게 **그 사람의 미배치 확정 정산 전부**. 미수 보류·지급 대상 제외는 월정산과 같은 판정을 그대로 쓴다.
     * 이중 지급은 두 겹으로 막는다 — ①`payout_batch_id` 가 비어 있는 것만(한 정산은 한 배치) ②월정산 후보는 이 사람 몫을
     * `isReservedForLeaverBatch()` 로 뺀다. 그래서 어느 쪽이 먼저 제출돼도 같은 정산이 두 배치에 들어갈 수 없다.
     *
     * @return Collection<int, int>
     */
    /**
     * 🚪 **퇴사 정산을 막는 것** — 미확정(pending·calculating) · 미수 보류(확정인데 차량 미수, 예외 대상 아님) 건수 (jin 2026-10-15
     * «이게 전부 정리되어야 정산을 해준다»). 하나라도 있으면 제출 불가. 미수 보류는 정산관리 「예외 대상」(gate override)으로 등록하면 풀린다 —
     * 판정은 `isPayoutHeldByUnpaid()` 가 예외를 이미 본다. 화면(퇴사자 표)과 `submitForLeaver` 가 같은 함수를 쓴다(§8 #44).
     *
     * @return array{unconfirmed:int, held:int}
     */
    public static function leaverBlockers(Salesman $sm): array
    {
        $open = Settlement::query()->where('salesman_id', $sm->id)->whereNull('payout_batch_id')
            ->with(['vehicle.finalPayments', 'vehicle.receivableHistories', 'salesman'])->get();

        return [
            'unconfirmed' => $open->whereIn('settlement_status', ['pending', 'calculating'])->count(),
            'held' => $open->filter(fn (Settlement $s) => $s->isPayoutHeldByUnpaid())->count(),
        ];
    }

    public static function leaverEligibleSettlementIds(Salesman $sm): Collection
    {
        if (! $sm->settlesImmediatelyOnLeave()) {
            return collect();
        }

        return Settlement::query()
            ->where('salesman_id', $sm->id)
            ->where('settlement_status', 'confirmed')
            ->whereNull('payout_batch_id')
            ->with(['vehicle', 'salesman'])
            ->get()
            ->reject(fn (Settlement $s) => $s->isPayoutExcludedBySalesman())
            ->reject(fn (Settlement $s) => $s->isPayoutHeldByUnpaid())
            ->pluck('id');
    }

    /**
     * 월정산 제출 — 배치 + 조정을 **한 트랜잭션**으로 만들고, 그 합계로 알림톡을 보낸다.
     *
     * 🔀 2026-08-06 (jin) — 조정을 제출 시점으로 앞당겼다.
     *   구: 제출 → 카톡 발송 → 그제서야 월정산 화면에서 조정. 조정은 pending 동안만 가능한데
     *       카톡은 이미 나간 뒤라 **승인자가 본 총액과 실제 지급액이 어긋났다**. 승인자가 바로
     *       승인해버리면 조정 기회 자체가 사라졌고, 매입취소 손실은 사람이 기억해서 넣어야 했다.
     *   신: 정산관리의 제출 확인 모달에서 차감을 확정하고 넘긴다 → 카톡 총액이 정확하다.
     *
     * @param  array<int, array{salesman_id:int, amount:int, reason:string, cancel_vehicle_ids?:array<int,int>|null}>  $adjustments
     */
    /**
     * 💸 **미청산 이월 → 이번 배치의 자동 조정 줄** (jin 2026-10-06 「너 추천으로 하자」).
     *
     * 담당자별 `Salesman::unconsumed_carryover`(= Σ마감 이월 − Σ흡수 − Σ청산)를 조정 한 줄로 가져온다.
     * 제출 모달 미리보기와 `submitForMonth` 가 **같은 이 함수**를 부른다 — 갈리면 「모달엔 있는데 배치엔 없다」(§8 #44).
     *
     * - **+ 이월(담당자가 받을 돈)은 전액** — 이번 배치에 그 담당자 정산이 없어도 조정만 있는 행으로 들어간다.
     * - **− 이월(회사가 돌려받을 돈)은 그 담당자의 이번 배치 지급액까지만** 차감하고, 넘치는 몫은 미청산으로 남겨
     *   다음 배치에서 또 가져온다. 지급이 0 인 사람에게서 돈을 걷는 줄은 못 만든다(매입취소 손실도 같은 규칙).
     * - 담당자 `payout_excluded`(지급 대상 아님)는 건너뛴다.
     *
     * @param  Collection<int, Settlement>  $settlements  이번 배치에 들어갈 정산(제출 전 미리 읽은 것)
     * @return array<int, array{salesman_id:int, name:string, amount:int, unconsumed:int, partial:bool, reason:string}>
     */
    public static function carryoverLinesFor($settlements, ?Salesman $only = null): array
    {
        $payoutBySalesman = $settlements->groupBy('salesman_id')->map(fn ($g) => (int) $g->sum(fn ($s) => $s->actual_payout));

        $lines = [];
        // 🚪 퇴사 배치(`$only`)는 그 한 사람만. 월정산은 즉시 정산 퇴사자(프리랜서)를 건너뛴다 — 그 이월은 퇴사 배치가 가져간다(2026-10-15).
        //    같은 사람 이월이 두 배치에 들어가는 일은 CarryoverClearance(제출 시 생성 → unconsumed 0)가 한 번 더 막는다.
        $people = $only ? collect([$only]) : Salesman::orderBy('name')->get();
        foreach ($people as $sm) {
            // 지급 대상 아닌 담당자 — `Settlement::isPayoutExcludedBySalesman()` 과 같은 칸(salesmen.payout_excluded)을 본다.
            if ((bool) $sm->payout_excluded) {
                continue;
            }
            if ($only === null && $sm->settlesImmediatelyOnLeave()) {
                continue;
            }
            $unconsumed = (int) $sm->unconsumed_carryover;
            if ($unconsumed === 0) {
                continue;
            }
            $amount = $unconsumed > 0
                ? $unconsumed
                : -min(abs($unconsumed), max(0, (int) ($payoutBySalesman[$sm->id] ?? 0)));
            if ($amount === 0) {
                continue;   // 음수 이월인데 이번 달 지급이 없다 — 다음 배치로
            }
            $lines[] = [
                'salesman_id' => (int) $sm->id,
                'name' => (string) $sm->name,
                'amount' => $amount,
                'unconsumed' => $unconsumed,
                'partial' => $amount !== $unconsumed,
                'reason' => __('settlement.batch.carryover_reason', ['amount' => number_format(abs($unconsumed))])
                    .($amount !== $unconsumed ? ' '.__('settlement.batch.carryover_partial', ['rest' => number_format(abs($unconsumed - $amount))]) : ''),
            ];
        }

        return $lines;
    }

    /**
     * ⏸ 지급보류분 줄 — 사내직원관리에서 「월정산 추가」한(queued) 보류를 사람당 한 줄로 (jin 2026-11-06).
     * carryoverLinesFor 와 같은 자리·같은 규칙: 퇴사 배치는 그 사람만, 월정산은 즉시 정산 퇴사자를 건너뛴다. 금액은 전액(+/−, jin «전액만»).
     *
     * @return array<int, array{salesman_id:int, name:string, amount:int, reason:string, hold_ids:list<int>}>
     */
    public static function heldReleaseLinesFor(?Salesman $only = null): array
    {
        return self::releaseLinesFor(PayoutHold::KIND_HOLD, $only);
    }

    /** ➕ 다음 월정산에 들어갈 지급추가분 줄(사람별) — 보류분과 같은 모양, 종류만 다르다(회사이익 차감). */
    public static function extraReleaseLinesFor(?Salesman $only = null): array
    {
        return self::releaseLinesFor(PayoutHold::KIND_EXTRA, $only);
    }

    /** @return array<int, array{salesman_id:int, name:string, amount:int, reason:string, hold_ids:list<int>}> */
    private static function releaseLinesFor(string $kind, ?Salesman $only): array
    {
        $holds = PayoutHold::query()->where('status', PayoutHold::QUEUED)->ofKind($kind)
            ->when($only, fn ($q) => $q->where('salesman_id', $only->id))
            ->with('salesman')->orderBy('month')->get()->groupBy('salesman_id');

        $lines = [];
        foreach ($holds as $salesmanId => $rows) {
            $sm = $rows->first()->salesman;
            if (! $sm || (! $only && $sm->settlesImmediatelyOnLeave())) {
                continue;
            }
            $lines[] = [
                'salesman_id' => (int) $salesmanId, 'name' => (string) $sm->name,
                'amount' => (int) $rows->sum('amount_krw'), 'reason' => PayoutHold::reasonFor($rows),
                'hold_ids' => $rows->pluck('id')->map(fn ($i) => (int) $i)->all(),
            ];
        }

        return $lines;
    }

    /** 이 배치(승인된 사내직원 월정산)의 보류 줄 — 사람별 묶음(한 사람이 일부씩 여러 줄일 수 있다). 취소된 것은 뺀다. */
    public function holdsBySalesman(string $kind = PayoutHold::KIND_HOLD): Collection
    {
        return PayoutHold::query()->where('payout_batch_id', $this->id)->ofKind($kind)->where('status', '!=', PayoutHold::CANCELLED)->orderBy('id')->get()->groupBy('salesman_id');
    }

    /** ➕ 이 배치의 지급추가 줄 — 사람별 묶음(취소 제외). */
    public function extrasBySalesman(): Collection
    {
        return $this->holdsBySalesman(PayoutHold::KIND_EXTRA);
    }

    /** 이 배치에서 사람별 보류 합(취소 제외) — 카드 「실제 송금액」·엑셀 「보류」 열. */
    public function heldAmountsBySalesman(): array
    {
        return $this->holdsBySalesman()->map(fn ($rows) => (int) $rows->sum('amount_krw'))->all();
    }

    /** 이 배치에서 사람별 지급추가 합(취소 제외) — 카드 「실제 송금액」(+)·엑셀 「추가」 열. */
    public function extraAmountsBySalesman(): array
    {
        return $this->extrasBySalesman()->map(fn ($rows) => (int) $rows->sum('amount_krw'))->all();
    }

    /** 보류·추가가 있는 승인 배치인가(실제 송금액 겹침 표시 여부). */
    public function hasHoldLedger(): bool
    {
        return $this->kind === self::KIND_MONTH && $this->status === self::STATUS_APPROVED
            && PayoutHold::query()->where('payout_batch_id', $this->id)->where('status', '!=', PayoutHold::CANCELLED)->exists();
    }

    /** ⏸➕ 이 배치에 적힌 보류·추가 줄 전부(취소 포함 — 호출부가 거른다). 포털 미러(2026-11-09)가 본인 것만 eager load 한다. */
    public function holdLedger(): HasMany
    {
        return $this->hasMany(PayoutHold::class, 'payout_batch_id');
    }

    /** 이 배치의 「○월 지급보류분·지급추가분」 조정 줄이 반영한 원본 보류·추가 줄(released_batch_id = 이 배치). */
    public function releasedHolds(): HasMany
    {
        return $this->hasMany(PayoutHold::class, 'released_batch_id');
    }

    public function finalizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by');
    }

    /** ✅ 최종 확정됐나 — 보류·추가 장부가 잠긴 상태. */
    public function isFinalized(): bool
    {
        return $this->finalized_at !== null;
    }

    /**
     * ✅ 월정산 최종 확정 (jin 2026-11-06 «월정산 최종 확정 버튼을 넣고 한 번에 종료») — 대표 승인 뒤 보류·추가를 다 적은 상태를 잠근다.
     * 권한 = 제출자·최고관리자. 승인된 사내직원 월정산만. 이후 이 배치엔 보류·추가·취소를 더 못 적는다(이미 사내직원관리로 넘어간
     * 보류금·추가금 처리는 그대로). 엑셀은 확정본(사람별 실제 송금 열·도장)으로 나간다. 상태(approved)·박제·총액은 그대로.
     */
    public function finalize(User $by): void
    {
        if (! self::canEditAdjustments($by)) {
            throw new \DomainException(__('payout_batch.hold.forbidden'));
        }
        if ($this->kind !== self::KIND_MONTH || $this->status !== self::STATUS_APPROVED) {
            throw new \DomainException(__('payout_batch.hold.only_approved_month'));
        }
        if ($this->isFinalized()) {
            throw new \DomainException(__('payout_batch.hold.finalize_already'));
        }
        DB::transaction(function () use ($by) {
            $this->forceFill(['finalized_at' => now(), 'finalized_by' => $by->id])->save();
            // ➕ 이 달 추가금은 「실제 송금액」에 들어가 이번 송금으로 나간다 — 열린 줄(보류 중·대기)을 지급 완료로 닫는다(jin 11-06 «추가는 지급완료로»).
            //    그래서 다음 월정산 줄로 또 가지 않고, (가) 월정산 밖 추가 지급으로 그 달 회사이익에서 빠진다. 보류 줄은 그대로(사내직원관리에서 처리).
            PayoutHold::query()->where('payout_batch_id', $this->id)->ofKind(PayoutHold::KIND_EXTRA)->whereIn('status', PayoutHold::OPEN)
                ->update(['status' => PayoutHold::RELEASED_PAID, 'released_by' => $by->id, 'released_at' => now()]);
            AuditLog::create([
                'user_id' => $by->id, 'auditable_type' => self::class, 'auditable_id' => $this->id,
                'action' => 'payout_finalized', 'column_name' => 'finalized_at',
                'old_value' => null, 'new_value' => $this->month.' 월정산 #'.$this->id.' 최종 확정 — 보류 '.number_format(array_sum($this->heldAmountsBySalesman())).'원 · 추가 '.number_format(array_sum($this->extraAmountsBySalesman())).'원(이번 송금에 포함)',
                'ip_address' => request()?->ip(),
            ]);
        });
    }

    private function guardNotFinalized(): void
    {
        if ($this->isFinalized()) {
            throw new \DomainException(__('payout_batch.hold.finalized'));
        }
    }

    /**
     * ➕ 이 배치에서 「지급(월정산 밖)」으로 나간 추가금 합 — (가) jin 2026-11-06: 그 달 회사이익에서 뺀다
     * (카드 합계 띠·엑셀 요약·관리자 대시보드·월결산 알림톡 네 곳이 같이 본다). 다음 월정산 줄로 간 추가금은 그 달 extra_release 가 맡는다.
     */
    /**
     * 🚪 **그 달에 승인된 퇴사 정산의 회사 몫 합** (jin 2026-11-22 «카드에도 퇴사 정산 합쳐줘»).
     * 퇴사 정산은 따로 결재되는 배치라 월정산 카드의 회사 순이익에 안 들어 있었다 — 월결산 알림톡은 그 달에 넣으므로
     * 같은 달 두 숫자가 그만큼 갈렸다(실측 ssancarerp 2026-10: 319,152원). 카드·승인 링크·엑셀이 **표시할 때** 더한다(박제는 안 건드린다).
     *   값 = 퇴사 배치 카드의 회사 기여 합 + 회사 몫 환차. 🚫 그 카드의 company_net 을 쓰지 않는다 — 그 달 급여가 공통 인건비로
     *   한 번 더 빠질 수 있다(급여는 월정산 카드가 이미 뺐다).
     */
    public function leaverCompanyNet(): int
    {
        if ($this->kind !== self::KIND_MONTH) {
            return 0;
        }

        return (int) self::query()->where('kind', self::KIND_LEAVER)->where('month', $this->month)
            ->where('status', self::STATUS_APPROVED)->get()
            ->sum(function (self $b) {
                $tt = $b->breakdownForDisplay()['totals'] ?? [];

                return (int) ($tt['contribution_sum'] ?? 0) + (int) ($tt['company_fx'] ?? 0);
            });
    }

    /**
     * 🏷️ **그 달 귀속인 「지급 대상 아님」 계정(자매 회사 등)의 정산 회사 몫 합** (jin 2026-11-22 «판 건 판 것 — 회사이익으로 보는 게 맞아»).
     * 그 정산은 월정산 배치에 실리지 않아(돈이 안 나간다) 카드의 회사 순이익에 없었다 — 월결산 알림톡은 넣으므로 두 숫자가 갈렸다.
     * 카드·승인 링크·엑셀이 **표시할 때** 더한다(박제·결재 금액은 안 건드린다). 모집단은 월결산 알림톡과 같은 함수
     * (귀속월의 확정·지급 정산, 미수 보류 제외). ⚠️ 박제가 아니라 지금 값이다 — 그 차의 금액을 고치면 따라 움직인다.
     */
    public function excludedCompanyNet(): int
    {
        if ($this->kind !== self::KIND_MONTH) {
            return 0;
        }

        return (int) AlimtalkMonthlyClosing::settlementsFor((string) $this->month)
            ->filter(fn (Settlement $s) => $s->isPayoutExcludedBySalesman() && ! $s->isPayoutHeldByUnpaid())
            ->sum(fn (Settlement $s) => (int) $s->company_net);
    }

    public function extraPaidOutsideTotal(): int
    {
        return (int) PayoutHold::query()->where('payout_batch_id', $this->id)->ofKind(PayoutHold::KIND_EXTRA)
            ->where('status', PayoutHold::RELEASED_PAID)->sum('amount_krw');
    }

    /** 여러 배치의 「월정산 밖 추가 지급」 — `[salesman_id => 합]`. 대시보드·월결산이 쓴다. */
    public static function extraPaidOutsideBySalesman(array $batchIds, ?array $salesmanIds = null): array
    {
        if ($batchIds === []) {
            return [];
        }

        return PayoutHold::query()->whereIn('payout_batch_id', $batchIds)->ofKind(PayoutHold::KIND_EXTRA)->where('status', PayoutHold::RELEASED_PAID)
            ->when($salesmanIds !== null, fn ($q) => $q->whereIn('salesman_id', $salesmanIds))
            ->selectRaw('salesman_id, SUM(amount_krw) t')->groupBy('salesman_id')->pluck('t', 'salesman_id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * ⏸ 지급보류 (jin 2026-11-06) — 대표까지 승인된 사내직원 월정산에서 한 사람의 그 달 지급합계(+/−)를 보류.
     * `$amount` = 보류할 금액(null = 전액). 일부만 보류하면 나머지는 그대로 지급(jin «150만 지급·180만 보류»). 부호는 지급합계와 같아야 하고
     * 이미 보류한 몫과 합쳐 지급합계를 넘을 수 없다. 승인 박제·총액은 그대로 — 보류 장부에만 남긴다(화면·엑셀이 「실송금」으로 겹쳐 표시).
     */
    public function holdPayout(User $by, int $salesmanId, ?int $amount = null, ?string $note = null): PayoutHold
    {
        if (! self::canEditAdjustments($by)) {
            throw new \DomainException(__('payout_batch.hold.forbidden'));
        }
        if ($this->kind !== self::KIND_MONTH || $this->status !== self::STATUS_APPROVED) {
            throw new \DomainException(__('payout_batch.hold.only_approved_month'));
        }
        $this->guardNotFinalized();
        $person = collect($this->breakdownForDisplay()['people'] ?? [])->firstWhere('salesman_id', $salesmanId);
        if (! $person) {
            throw new \DomainException(__('payout_batch.hold.not_in_batch'));
        }
        // 🔀 2026-11-09 (jin «지급추가한 금액 포함하여 지급보류») — 보류 한도 = 지급합계 + 이 배치의 지급추가(취소 제외).
        //    실제 송금액 = 지급 − 보류 + 추가 이므로 둘을 합친 만큼 보류하면 송금 0 이 된다. 단일 출처 = holdBase().
        $payout = $this->holdBase($salesmanId, (int) $person['payout']);
        if ($payout === 0) {
            throw new \DomainException(__('payout_batch.hold.zero'));
        }
        $already = (int) ($this->heldAmountsBySalesman()[$salesmanId] ?? 0);
        $room = $payout - $already;   // 아직 보류 안 된 몫
        if ($room === 0) {
            throw new \DomainException(__('payout_batch.hold.already'));
        }
        $amount ??= $room;
        if ($amount === 0 || ($amount <=> 0) !== ($payout <=> 0) || abs($amount) > abs($room)) {
            throw new \DomainException(__('payout_batch.hold.amount_invalid', ['max' => number_format($room)]));
        }
        $note = PayoutHold::requireNote($note);   // 사유 필수(jin 11-06 «무엇 때문에 보류하는지»)

        return DB::transaction(function () use ($by, $salesmanId, $amount, $note) {
            $hold = PayoutHold::create([
                'salesman_id' => $salesmanId, 'payout_batch_id' => $this->id, 'kind' => PayoutHold::KIND_HOLD, 'month' => $this->month,
                'amount_krw' => $amount, 'status' => PayoutHold::HELD, 'held_by' => $by->id, 'note' => $note,
            ]);
            AuditLog::create([
                'user_id' => $by->id, 'auditable_type' => Salesman::class, 'auditable_id' => $salesmanId,
                'action' => 'payout_held', 'column_name' => 'payout_hold',
                'old_value' => null, 'new_value' => $this->month.' 월정산 #'.$this->id.' '.number_format($hold->amount_krw).'원 · '.$hold->note,
                'ip_address' => request()?->ip(),
            ]);

            return $hold;
        });
    }

    /** 보류할 수 있는 바탕 = 그 사람 지급합계 + 이 배치의 지급추가 합(취소 제외). 카드·모델이 같이 쓴다(2026-11-09). */
    public function holdBase(int $salesmanId, int $payout): int
    {
        return $payout + (int) ($this->extraAmountsBySalesman()[$salesmanId] ?? 0);
    }

    /**
     * ⏸ 보류 구성 (jin 2026-11-09 «보류 1,321만과 추가 300만이 따로 서면 중복으로 보인다 — 최종 금액 하나만, 구성은 그 안에»).
     * 보류가 지급합계를 **넘은 만큼**은 지급추가를 흡수한 것이다(holdBase 가 추가까지 허용하므로). 그 몫은 「➕ 추가」로 따로 세우지 않고
     * 보류 뱃지 안의 「지급 X + 추가 Y」 구성으로만 보여 준다. 흡수되지 않은 추가(보류가 지급합계 이하)만 ➕ 로 남는다.
     * 카드·사내직원관리·포털 미러가 전부 이 함수를 쓴다 — 🚫 조건을 옮겨 적지 말 것.
     *
     * @return array{held:int, held_payout:int, held_extra:int, extra:int, extra_outside:int}
     */
    public function holdCompositionFor(int $salesmanId, ?int $payout = null): array
    {
        $payout ??= (int) (collect($this->breakdownForDisplay()['people'] ?? [])->firstWhere('salesman_id', $salesmanId)['payout'] ?? 0);
        $held = (int) ($this->heldAmountsBySalesman()[$salesmanId] ?? 0);
        $extra = (int) ($this->extraAmountsBySalesman()[$salesmanId] ?? 0);
        $absorbed = PayoutHold::sameSignMin($held - $payout, $extra);

        return ['held' => $held, 'held_payout' => $held - $absorbed, 'held_extra' => $absorbed, 'extra' => $extra, 'extra_outside' => $extra - $absorbed];
    }

    /**
     * ➕ 지급추가 (jin 2026-11-06) — 대표가 따로 정해 기안자가 기입하는 추가 지급(+/−, 사유 필수). 결재는 안 탄다(대표가 이미 정한 것).
     * 승인된 사내직원 월정산의 그 사람 줄에 적고, 돈은 「월정산 밖 지급」 또는 다음 월정산 줄(extra_release — 그 달 회사이익 차감)로 나간다.
     * 박제·총액은 그대로 — 장부에만 남고 화면·엑셀이 「실제 송금액 = 송금 총액 − 보류 + 추가」로 겹쳐 보여 준다.
     */
    public function addExtraPayout(User $by, int $salesmanId, ?int $amount, ?string $note): PayoutHold
    {
        if (! self::canEditAdjustments($by)) {
            throw new \DomainException(__('payout_batch.hold.forbidden'));
        }
        if ($this->kind !== self::KIND_MONTH || $this->status !== self::STATUS_APPROVED) {
            throw new \DomainException(__('payout_batch.hold.only_approved_month'));
        }
        $this->guardNotFinalized();
        if (! collect($this->breakdownForDisplay()['people'] ?? [])->contains(fn ($p) => (int) $p['salesman_id'] === $salesmanId)) {
            throw new \DomainException(__('payout_batch.hold.not_in_batch'));
        }
        if (! $amount) {
            throw new \DomainException(__('payout_batch.hold.extra_zero'));
        }
        $note = PayoutHold::requireNote($note);

        return DB::transaction(function () use ($by, $salesmanId, $amount, $note) {
            $row = PayoutHold::create([
                'salesman_id' => $salesmanId, 'payout_batch_id' => $this->id, 'kind' => PayoutHold::KIND_EXTRA, 'month' => $this->month,
                'amount_krw' => $amount, 'status' => PayoutHold::HELD, 'held_by' => $by->id, 'note' => $note,
            ]);
            AuditLog::create([
                'user_id' => $by->id, 'auditable_type' => Salesman::class, 'auditable_id' => $salesmanId,
                'action' => 'payout_extra_added', 'column_name' => 'payout_hold',
                'old_value' => null, 'new_value' => $this->month.' 월정산 #'.$this->id.' '.number_format($row->amount_krw).'원 · '.$row->note,
                'ip_address' => request()?->ip(),
            ]);

            return $row;
        });
    }

    /** 보류·추가 취소 — 아직 월정산에 안 들어가고 지급도 안 된 줄(보류 중·다음 월정산 대기) 전부(jin 11-06 «잘못 기입해서 다시 다른 금액으로»). */
    public function cancelHold(User $by, int $salesmanId, string $kind = PayoutHold::KIND_HOLD): void
    {
        if (! self::canEditAdjustments($by)) {
            throw new \DomainException(__('payout_batch.hold.forbidden'));
        }
        $this->guardNotFinalized();
        $rows = PayoutHold::query()->where('payout_batch_id', $this->id)->where('salesman_id', $salesmanId)->ofKind($kind)->whereIn('status', PayoutHold::OPEN)->get();
        if ($rows->isEmpty()) {
            throw new \DomainException(__('payout_batch.hold.cannot_cancel'));
        }
        PayoutHold::whereIn('id', $rows->pluck('id'))->update(['status' => PayoutHold::CANCELLED, 'released_by' => $by->id, 'released_at' => now()]);
        // 감사 액션은 글자 그대로(§8 #41 정적 검사)
        $action = $kind === PayoutHold::KIND_EXTRA ? 'payout_extra_cancelled' : 'payout_hold_cancelled';
        AuditLog::create([
            'user_id' => $by->id, 'auditable_type' => Salesman::class, 'auditable_id' => $salesmanId,
            'action' => $action, 'column_name' => 'payout_hold',
            'old_value' => $this->month.' '.number_format((int) $rows->sum('amount_krw')).'원', 'new_value' => null, 'ip_address' => request()?->ip(),
        ]);
    }

    /**
     * @param  array<string, int|null>  $line  결재선 title => user_id (steps 모드). 비면 종전 사다리.
     *                                         ⚠️ 하나라도 고르면 **대표가 있어야** 한다 — 최종 승인자가 없는 결재선은 영영 안 끝난다.
     */
    public static function submitForMonth(User $submitter, string $month, array $adjustments = [], array $line = []): self
    {
        if (! $submitter->canSubmitPayoutBatch()) {
            throw new \DomainException('월정산 제출 권한이 없습니다.');
        }
        // 월당 진행중(pending) 배치 1개 — 동시 제출로 정산이 재지목돼 phantom 배치가 되는 것 방지. 🚪 퇴사 배치는 따로 센다.
        if (self::monthly()->where('month', $month)->where('status', self::STATUS_PENDING)->exists()) {
            throw new \DomainException('해당 월에 이미 승인 대기 중인 배치가 있습니다.');
        }

        $ids = self::eligibleSettlementIds($month);
        if ($ids->isEmpty()) {
            throw new \DomainException('지급 가능한 정산이 없습니다 (해당 월 확정 정산이 없거나, 전부 미수 있는 차량이라 지급보류됨. 완납 후 지급).');
        }

        return self::openBatch($submitter, $month, $ids, $adjustments, self::normalizeLine($line));
    }

    /**
     * 🚪 **퇴사 정산 제출** — 프리랜서 퇴사자 한 사람의 미지급 확정 정산 + 미청산 이월 + 조정(예치금 반환 등 수동)을 한 배치로 (jin 2026-10-15).
     *
     * 월정산과 같은 결재선·같은 알림톡 3종. 다른 점 — `kind=leaver`·`salesman_id`, `month` = 퇴사월(표시·급여 조회 기준일 뿐 달을 닫지 않는다).
     * 이중 지급 가드 ①그 사람의 pending 퇴사 배치가 있으면 거부 ②정산은 `payout_batch_id` 비어 있는 것만 ③이월은 그 사람 것만.
     * 정산이 0건이어도 이월·조정이 있으면 올릴 수 있다(마지막 2차 마감 차액만 남은 사람).
     *
     * @param  array<int, array{amount:int, reason:string, kind?:string}>  $adjustments  담당자는 이 사람으로 고정
     */
    public static function submitForLeaver(User $submitter, Salesman $sm, array $adjustments = [], array $line = []): self
    {
        if (! $submitter->canSubmitPayoutBatch()) {
            throw new \DomainException('월정산 제출 권한이 없습니다.');
        }
        if (! $sm->settlesImmediatelyOnLeave()) {
            throw new \DomainException('퇴사 정산은 퇴사일이 적힌 프리랜서만 올릴 수 있습니다 (사내직원은 월정산에서 지급).');
        }
        if (self::leaver()->where('salesman_id', $sm->id)->where('status', self::STATUS_PENDING)->exists()) {
            throw new \DomainException('이 사람의 퇴사 정산이 이미 승인 대기 중입니다.');
        }
        $blockers = self::leaverBlockers($sm);
        if ($blockers['unconfirmed'] > 0 || $blockers['held'] > 0) {
            throw new \DomainException(__('settlement.batch.leaver_blocked', ['u' => $blockers['unconfirmed'], 'h' => $blockers['held']]));
        }

        $ids = self::leaverEligibleSettlementIds($sm);
        $carry = self::carryoverLinesFor(Settlement::whereIn('id', $ids)->get(), $sm);
        if ($ids->isEmpty() && $carry === [] && $adjustments === []) {
            throw new \DomainException('올릴 것이 없습니다 (미지급 확정 정산·미청산 이월·조정이 전부 없음).');
        }
        // 💰 예치금 반환 줄 — 모달이 보유액 전액을 선입력하고 사람이 줄이거나 뺄 수 있다(일부 반환·회사 귀속). 한 줄, 1 ~ 보유액.
        $depositLines = array_values(array_filter($adjustments, fn ($a) => ($a['kind'] ?? null) === SettlementPayoutAdjustment::KIND_DEPOSIT));
        if (count($depositLines) > 1) {
            throw new \DomainException('예치금 반환 줄은 하나만 넣을 수 있습니다.');
        }
        if ($depositLines !== []) {
            $amt = (int) $depositLines[0]['amount'];
            $held = (int) ($sm->deposit_krw ?? 0);
            if ($amt <= 0 || $amt > $held) {
                throw new \DomainException('예치금 반환액은 1원 이상, 보유액('.number_format($held).'원) 이하여야 합니다.');
            }
        }

        $adjustments = array_map(fn ($a) => $a + ['salesman_id' => (int) $sm->id], $adjustments);
        $month = $sm->left_at->format('Y-m');

        return self::openBatch($submitter, $month, $ids, $adjustments, self::normalizeLine($line), [
            'kind' => self::KIND_LEAVER, 'salesman_id' => (int) $sm->id,
        ], $sm);
    }

    /**
     * 🧾 **내수직원 월정산 제출** (jin 2026-11-03) — 그 달 평가수수료 표가 올라온 내수직원 전원을 한 배치로, 결재선은 사내직원 월정산과 같다.
     * 올리는 사람 = 내수직원 월정산을 볼 수 있게 지정된 사람(canSeeDomesticPayout). 결재선 필수(종전 사다리는 안 쓴다 — 지정자가 rank 3 일 수 있다).
     * 이중 지급 가드 = 그 달 진행 중·승인된 내수 배치가 있으면 거부(반려·취소 뒤엔 다시 올린다).
     */
    public static function submitForDomestic(User $submitter, string $month, array $line = []): self
    {
        if (! $submitter->canSeeDomesticPayout()) {
            throw new \DomainException('내수직원 월정산 제출 권한이 없습니다.');
        }
        if (self::domestic()->where('month', $month)->whereIn('status', [self::STATUS_PENDING, self::STATUS_APPROVED])->exists()) {
            throw new \DomainException('해당 월 내수직원 월정산이 이미 결재 중이거나 승인됐습니다.');
        }
        $steps = self::normalizeLine($line);
        if ($steps === []) {
            throw new \DomainException('결재선을 골라 주세요 (대표 포함).');
        }
        $ids = self::domesticSalesmanIds($month);
        if ($ids->isEmpty()) {
            throw new \DomainException('이 달에 올라온 평가수수료 표가 없습니다 (사내직원관리 → 평가수수료 업로드).');
        }

        return self::openBatch($submitter, $month, collect(), [], $steps, [
            'kind' => self::KIND_DOMESTIC,
            'total_payout' => self::domesticPayoutTotal($month, $ids),
            'settlement_count' => $ids->count(),
        ]);
    }

    /**
     * 배치 + 조정 + 이월 줄을 **한 트랜잭션**으로 만들고 첫 결재자에게 알림톡 — 월정산·퇴사 정산 공용 본체.
     *
     * @param  Collection<int, int>  $ids
     * @param  array<int, array{title: string, user_id: int}>  $steps
     * @param  array<string, mixed>  $extra  kind·salesman_id (퇴사 배치)
     * @param  Salesman|null  $carryOnly  이월 줄을 이 사람 것만(퇴사 배치). null = 월정산(즉시 정산 퇴사자 제외 전원)
     */
    private static function openBatch(User $submitter, string $month, Collection $ids, array $adjustments, array $steps, array $extra = [], ?Salesman $carryOnly = null): self
    {
        $rank = $submitter->approvalRank();

        $batch = DB::transaction(function () use ($submitter, $month, $rank, $ids, $adjustments, $steps, $extra, $carryOnly) {
            $settlements = Settlement::whereIn('id', $ids)->get();
            $batch = self::create($extra + [
                'kind' => self::KIND_MONTH, 'salesman_id' => null,   // 월정산 기본 — 반환 인스턴스에도 kind 가 실리게(DB 기본값만 믿지 않는다)
                'month' => $month,
                'submitter_id' => $submitter->id,
                'submitter_rank' => $rank,
                // steps 모드면 current_level 은 TOP_RANK 로 둔다 — 종전 소비자(board API·뱃지·라벨)가 null 을 안 보게.
                'current_level' => $steps === [] ? $rank + 1 : self::TOP_RANK,
                'current_step' => $steps === [] ? null : 1,
                'status' => self::STATUS_PENDING,
                'total_payout' => (int) $settlements->sum(fn ($s) => $s->actual_payout),
                'settlement_count' => $settlements->count(),
                'submitted_at' => now(),
            ]);
            Settlement::whereIn('id', $ids)->update(['payout_batch_id' => $batch->id]);
            // 💱 환차 제외 판정 박제(jin 2026-11-17) — bulk update 라 saving 훅이 안 돈다. 위 total_payout 과 같은 판정(아직 안 정한 정산 = 설정 기준).
            Settlement::pinFxForIds($ids);
            // 🧾 제출 때 실지급액 박제 (jin 2026-10-21) — 결재 중에 판매가 등이 바뀌면 「제출 때 ↔ 지금」으로 띄운다(settlementPayoutChanges).
            foreach ($settlements as $s) {
                Settlement::whereKey($s->id)->update(['payout_submitted_krw' => (int) $s->actual_payout]);
            }
            foreach ($steps as $i => $st) {
                $batch->steps()->create(['seq' => $i + 1, 'title' => $st['title'], 'approver_user_id' => $st['user_id'], 'status' => 'pending']);
            }

            // 조정은 감사 경로(addAdjustment)를 그대로 탄다 — 총액 재계산·AuditLog 포함. kind(수기/인센티브)는 그대로 넘긴다.
            foreach ($adjustments as $a) {
                $batch->addAdjustment(
                    $submitter,
                    (int) $a['salesman_id'],
                    (int) $a['amount'],
                    (string) $a['reason'],
                    $a['cancel_vehicle_ids'] ?? null,
                    $a['kind'] ?? null,
                );
            }

            // 💸 미청산 이월 자동 조정 줄 (jin 2026-10-06) — 제출 모달 미리보기와 **같은 함수**로 뽑는다.
            //    🧾 내수직원 월정산은 이월을 안 가져간다 — carryOnly=null 이 「전원」이라 다른 직원 이월을 흡수(CarryoverClearance)해 놓고
            //       총액(급여 합)엔 안 넣어 그 돈이 사라진다(2026-11-03). 이월은 사내직원 월정산이 가져간다.
            $carryLines = ($extra['kind'] ?? null) === self::KIND_DOMESTIC ? [] : self::carryoverLinesFor($settlements, $carryOnly);
            foreach ($carryLines as $line) {
                $batch->addAdjustment($submitter, $line['salesman_id'], $line['amount'], $line['reason'], null, SettlementPayoutAdjustment::KIND_CARRYOVER);
                CarryoverClearance::create([
                    'salesman_id' => $line['salesman_id'], 'payout_batch_id' => $batch->id,
                    'amount_krw' => $line['amount'], 'direction' => $line['amount'] > 0 ? 'pay' : 'collect',
                    'cleared_by' => $submitter->id, 'note' => ($carryOnly ? '퇴사 정산 #' : '월정산 #').$batch->id.' 자동 흡수',
                ]);
            }

            // ⏸ 지급보류분 줄(2026-11-06) — 이월과 같은 자리·같은 제외(내수직원 월정산은 안 가져간다). 반려되면 rejectBy 가 queued 로 되돌린다.
            $heldLines = ($extra['kind'] ?? null) === self::KIND_DOMESTIC ? [] : self::heldReleaseLinesFor($carryOnly);
            foreach ($heldLines as $line) {
                if ($line['amount'] !== 0) {   // +/− 가 맞물려 0 이면 줄 없이 처리만(조정은 0원 줄을 안 받는다)
                    $batch->addAdjustment($submitter, $line['salesman_id'], $line['amount'], $line['reason'], null, SettlementPayoutAdjustment::KIND_HELD_RELEASE);
                }
                PayoutHold::whereIn('id', $line['hold_ids'])->update([
                    'status' => PayoutHold::RELEASED_BATCH, 'released_batch_id' => $batch->id,
                ]);
            }
            // ➕ 지급추가분 줄(2026-11-06) — 보류분과 같은 흐름, 다른 종류(송금에도 회사이익 차감에도 들어간다).
            $extraLines = ($extra['kind'] ?? null) === self::KIND_DOMESTIC ? [] : self::extraReleaseLinesFor($carryOnly);
            foreach ($extraLines as $line) {
                if ($line['amount'] !== 0) {
                    $batch->addAdjustment($submitter, $line['salesman_id'], $line['amount'], $line['reason'], null, SettlementPayoutAdjustment::KIND_EXTRA_RELEASE);
                }
                PayoutHold::whereIn('id', $line['hold_ids'])->update([
                    'status' => PayoutHold::RELEASED_BATCH, 'released_batch_id' => $batch->id,
                ]);
            }

            return $batch;
        });

        // 커밋 후 fire-and-forget — 첫 승인 계단에게 '승인 요청 도착' 알림톡(조정 반영된 총액).
        $batch->notifyPayoutRequest();

        return $batch;
    }

    /** 현재 단계에서 이 사용자가 승인/반려할 수 있나 — rank 정확 일치 또는 super override. */
    /**
     * 결재선 정리 — APPROVAL_TITLES 순서로, 고른 사람이 실제 그 직급의 최고관리자일 때만 칸이 된다.
     * 비어 있으면 [] (종전 사다리). 하나라도 있는데 대표가 없으면 예외.
     *
     * @return array<int, array{title: string, user_id: int}>
     */
    public static function normalizeLine(array $line): array
    {
        $out = [];
        foreach (User::APPROVAL_TITLES as $title) {
            $id = (int) ($line[$title] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $u = User::find($id);
            if (! $u || $u->permission !== 'admin' || $u->approval_title !== $title) {
                throw new \DomainException("{$title} 결재권자가 올바르지 않습니다.");
            }
            $out[] = ['title' => $title, 'user_id' => $id];
        }
        if ($out !== [] && ! collect($out)->contains('title', '대표')) {
            throw new \DomainException('결재선에 대표(최종 승인자)가 없습니다.');
        }

        return $out;
    }

    public function canDecide(User $u): bool
    {
        if ($this->status !== self::STATUS_PENDING) {
            return false;
        }
        if ($u->isSuperAdmin()) {
            return true;
        }
        if ($u->isViewer()) {
            return false;   // 👁️ 뷰어(읽기 전용)는 결재하지 못한다
        }
        if ($this->isStepsMode()) {
            return (int) ($this->currentStep()?->approver_user_id ?? 0) === (int) $u->id;
        }

        return $u->approvalRank() === $this->current_level;
    }

    public function approveBy(User $u, ?string $note = null): void
    {
        if (! $this->canDecide($u)) {
            throw new \DomainException('이 배치의 현재 승인 단계 권한이 없습니다.');
        }

        $becameFinal = false;
        DB::transaction(function () use ($u, $note, &$becameFinal) {
            // 🔒 더블클릭 가드(2026-11-09) — 같은 승인이 두 번 들어오면 두 번째는 첫 번째 커밋을 기다렸다가 「이미 처리됨」으로 멈춘다.
            //    11-06 ssancarerp #9 에서 대표 링크가 5초 사이 2번 처리돼 승인행 2·완료 알림톡 2통씩 나갔다(canDecide 는 트랜잭션 밖이라 못 막았다).
            $fresh = self::query()->lockForUpdate()->find($this->id);
            if (! $fresh || $fresh->status !== self::STATUS_PENDING || (int) $fresh->current_step !== (int) $this->current_step || (int) $fresh->current_level !== (int) $this->current_level) {
                throw new \DomainException('이미 처리된 결재입니다.');
            }
            $this->approvals()->create([
                'approver_id' => $u->id, 'approver_rank' => $u->approvalRank(),
                'action' => 'approved', 'note' => $note ?: null, 'created_at' => now(),
            ]);

            if ($this->isStepsMode()) {
                // steps 모드 — 이 칸에 서명하고 다음 pending 칸으로. 다음이 없으면 최종.
                // 🔀 2026-11-22 (jin) — 시스템관리자 대행도 **그 단계만** 넘긴다(구: 그 순간 최종 승인).
                $step = $this->currentStep();
                if ($step && ! $u->isSuperAdmin()) {
                    $step->update(['status' => 'approved', 'acted_at' => now(), 'note' => $note ?: null]);
                } elseif ($step) {
                    $step->update(['status' => 'approved', 'acted_at' => now(), 'note' => ($note ?: '').' (시스템관리자 대행)']);
                }
                $this->unsetRelation('steps');
                $next = $this->steps()->where('status', 'pending')->orderBy('seq')->first();
                $final = $next === null;
            } else {
                // 대표(TOP) 서명 → 완료 + 일괄 paid. 아니면 다음 계단으로(시스템관리자 대행도 한 계단만 — jin 2026-11-22).
                $final = $this->current_level >= self::TOP_RANK;
                $next = null;
            }

            if ($final) {
                // 🧾 총액을 승인 시점 값으로 다시 잰다 (jin 2026-10-21) — 제출 뒤 판매가 등이 바뀌면 제출 때 총액이 그대로 남아
                //    완료 알림톡 「총액」과 실제 지급이 어긋났다(ssancarerp #5 196다2669 20만 → 10만).
                $this->recomputeTotal();
                // 🧾 박제 — 최종 승인 시점의 사람별 카드(급여·2차 마감이 뒤에 바뀌어도 역사는 그대로). execute 전에 찍는다.
                $this->breakdown_snapshot = BatchPayoutBreakdown::forBatch($this);
                $this->status = self::STATUS_APPROVED;
                $this->decided_at = now();
                $this->current_step = null;
                $this->save();
                $this->execute();
                $this->markCancelLossesSettled();
                $this->settleDepositReturns();
                $becameFinal = true;
            } elseif ($next !== null) {
                $this->current_step = (int) $next->seq;
                $this->save();
            } else {
                $this->current_level++;
                $this->save();
            }
        });

        // 커밋 후 fire-and-forget 알림톡 — 최종 승인=제출자에게 완료, 전진=다음 계단에게 요청.
        if ($becameFinal) {
            $this->sendPayoutAlimtalk('erp_payout_done', $this->payoutNoticePhones('erp_payout_done'), [
                '귀속월' => $this->month,
                '건수' => (string) $this->settlement_count,
                '총액' => number_format($this->total_payout).'원',
            ]);

            // 🚨 최종 승인 = "그 달 정산이 끝났다"는 확정 신호 → 대표 월 결산 보고를 이때 보낸다(jin 2026-07-31).
            //    종전엔 익월 첫 영업일에 무조건 나가서, 아직 확정 전인 정산이 통째로 빠진 채 보고됐다.
            //    fire-and-forget — 결산 알림 실패가 지급 승인을 깨면 안 된다(스케줄이 다음 날 재시도).
            //    🚪 퇴사 배치는 달을 닫지 않으므로 여기서 안 부른다(월정산 승인 때 그 달 보고가 나간다, 2026-10-15).
            if ($this->kind === self::KIND_MONTH) {
                try {
                    Artisan::call('alimtalk:monthly-closing', ['month' => $this->month]);
                } catch (\Throwable $e) {
                    Log::warning('월 결산 알림톡 트리거 실패', ['month' => $this->month, 'error' => $e->getMessage()]);
                }
            }
        } else {
            $this->notifyPayoutRequest();
        }
    }

    /**
     * 최종 승인 시 — 이 배치의 매입취소 손실 조정이 덮는 차량에 반영 도장을 찍는다 (jin 2026-08-06).
     *
     * 구: 월정산 화면의 「반영 표시」 버튼을 사람이 눌렀다. **반려된 배치에 잘못 누르면 차감하지도
     *     않은 손실이 반영됨으로 사라져 영영 청구가 안 됐고**, 안 누르면 다음 달에 또 청구됐다.
     * 신: 최종 승인(=실제로 그 금액이 나간 시점)에만 자동으로 찍는다. 반려되면 안 찍힌다.
     *
     * ⚠️ 승인 시점에 "그 담당자의 미반영 손실 전부"로 다시 계산하면 안 된다 — 제출과 승인 사이에
     *    생긴 새 취소건까지 반영됨으로 찍혀 조용히 누락된다. 그래서 조정 행에 차량 id 를 박아뒀다.
     * ⚠️ bulk update 라 모델 이벤트가 안 뜬다(SKILLS §2). cancel_loss_settled_at 은 어떤 캐시에도
     *    안 물려 있어 안전하다 — 다른 컬럼을 여기 얹지 말 것.
     */
    private function markCancelLossesSettled(): void
    {
        $vehicleIds = $this->adjustments()
            ->whereNotNull('cancel_vehicle_ids')
            ->get()
            ->flatMap(fn (SettlementPayoutAdjustment $a) => $a->cancel_vehicle_ids ?? [])
            ->unique()
            ->values();

        if ($vehicleIds->isEmpty()) {
            return;
        }

        Vehicle::whereIn('id', $vehicleIds)
            ->whereNull('cancel_loss_settled_at')
            ->update(['cancel_loss_settled_at' => now()]);
    }

    /**
     * 💰 최종 승인 시 — 예치금 반환 줄(kind=deposit)만큼 그 사람의 `deposit_krw` 를 줄인다 (jin 2026-10-15 퇴사자 예치금).
     *
     * 돈이 실제로 나가는 시점(최종 승인)에만 찍는다 — 반려되면 보유액이 그대로라 되돌릴 것이 없다.
     * 바닥은 0(보유액보다 큰 줄은 제출 가드가 막지만, 제출 뒤 사내직원관리에서 보유액을 줄였을 수 있다).
     * Salesman 엔 감사 훅이 없어 여기서 직접 남긴다(사내직원관리 저장부와 같은 `AuditLog::recordChange`).
     */
    private function settleDepositReturns(): void
    {
        $byPerson = $this->adjustments()->where('kind', SettlementPayoutAdjustment::KIND_DEPOSIT)->get()->groupBy('salesman_id');
        foreach ($byPerson as $salesmanId => $lines) {
            $sm = Salesman::find($salesmanId);
            if (! $sm) {
                continue;
            }
            $was = (int) ($sm->deposit_krw ?? 0);
            $now = max(0, $was - (int) $lines->sum('amount'));
            if ($now === $was) {
                continue;
            }
            $sm->update(['deposit_krw' => $now]);
            AuditLog::recordChange($sm, 'deposit_krw', $was, $now);
        }
    }

    /** 이 배치의 예치금 반환 + 지급보류분 합 — 지급 총액엔 들어가지만 회사이익에선 뺀다(그 사람 돈 / 원래 달에 이미 잡힘, 2026-11-06). */
    public function depositReturnTotal(): int
    {
        return (int) $this->adjustments()->whereIn('kind', [SettlementPayoutAdjustment::KIND_DEPOSIT, SettlementPayoutAdjustment::KIND_HELD_RELEASE])->sum('amount');
    }

    public function rejectBy(User $u, string $reason): void
    {
        if (! $this->canDecide($u)) {
            throw new \DomainException('이 배치의 현재 승인 단계 권한이 없습니다.');
        }

        DB::transaction(function () use ($u, $reason) {
            $this->approvals()->create([
                'approver_id' => $u->id, 'approver_rank' => $u->approvalRank(),
                'action' => 'rejected', 'note' => $reason, 'created_at' => now(),
            ]);
            // 🧾 박제 — 정산을 풀기 **전에** 찍는다. 안 찍으면 반려된 배치는 정산이 0건이라 카드가 비어 혼동을 부른다(jin 2026-10-07).
            $this->breakdown_snapshot = BatchPayoutBreakdown::forBatch($this);
            $this->currentStep()?->update(['status' => 'rejected', 'acted_at' => now(), 'note' => $reason]);
            $this->status = self::STATUS_REJECTED;
            $this->decided_at = now();
            $this->reject_reason = $reason;
            $this->current_step = null;
            $this->save();

            // 멤버 정산 배치 해제 → 재배치 가능 (settlement_status=confirmed 유지)
            // 💱 환차 제외 박제도 푼다(지급 전이라) — 다시 제출될 때 그때 귀속월·설정으로 다시 정한다(jin 2026-11-17).
            $this->settlements()->where('settlement_status', '!=', 'paid')->update(['fx_excluded' => null]);
            $this->settlements()->update(['payout_batch_id' => null, 'payout_submitted_krw' => null]);
            // 💸 이 배치가 가져갔던 미청산 이월을 되돌린다 — 안 되돌리면 반려된 배치가 돈을 「처리한 것」이 되어
            //    다음 제출에서 그 이월이 안 나온다(조정 줄은 반려 배치의 역사로 남는다). (jin 2026-10-06)
            CarryoverClearance::where('payout_batch_id', $this->id)->delete();
            // ⏸ 이 배치에 실렸던 지급보류분도 「월정산 추가 대기」로 되돌린다 — 안 되돌리면 반려된 배치가 그 돈을 먹는다(2026-11-06).
            PayoutHold::where('released_batch_id', $this->id)->where('status', PayoutHold::RELEASED_BATCH)
                ->update(['status' => PayoutHold::QUEUED, 'released_batch_id' => null]);
        });

        // 커밋 후 fire-and-forget — 제출자(+체크한 역할·결재선 전원)에게 반려 통보(사유 포함).
        $this->sendPayoutAlimtalk('erp_payout_rejected', $this->payoutNoticePhones('erp_payout_rejected'), [
            '귀속월' => $this->month,
            '건수' => (string) $this->settlement_count,
            '사유' => $reason,
        ]);
    }

    /**
     * 현재 계단(current_level) 승인자에게 '승인 요청 도착' 알림톡 — 승인자별 서명 링크 버튼 포함.
     * 버튼 = 그 승인자·이 배치로 바인딩된 만료 서명 URL(5일). 카톡에서 바로 승인/반려 페이지로.
     */
    /**
     * 회사이익 요약 (승인 화면·알림톡 공용 단일 출처) — jin 2026-07-09.
     * 공식 = 총마진(Σ total_margin) − 지급총액(배치 total_payout, 조정 포함).
     * 관리자 대시보드 companyProfit / 월결산 알림톡과 동일 공식. 손실이면 음수.
     *
     * 🚨 2026-08-06 (jin) — **`+ 환차` 항 제거.** 그 항은 구 모델에서 actual_payout 에
     *   1:1 로 더해지던 환차를 상쇄하려던 것이다. 이제 환차는 총마진의 환율(실효 입금환율)로
     *   들어오고 payout 엔 안 더해지므로, 그대로 두면 회사이익이 환차만큼 부풀려진다.
     *   'fx' 는 실현 환차 총액의 **정보 표시용**으로만 남긴다(company_profit 에 이미 반영됨).
     */
    public function profitStats(): array
    {
        // 💡 관계를 미리 얹는다 — `total_margin` → `sales_amount_krw` → `settlement_exchange_rate`
        //    → `sale_unpaid_amount` 가 차량마다 잔금·회수이력을 읽는다. 560건 배치면 그대로 N+1 이다.
        $settlements = $this->settlements()
            ->with(['salesman', 'vehicle.finalPayments', 'vehicle.receivableHistories'])
            ->get();
        $totalMargin = (int) $settlements->sum(fn (Settlement $s) => (int) $s->total_margin);
        $fx = (int) $settlements->sum(fn (Settlement $s) => (int) ($s->exchange_difference_krw ?? 0));
        $payout = (int) $this->total_payout;
        // 🚨 2026-08-31 — 발송비(EMS·DHL)는 회사가 먼저 치른 돈이라 회사이익에서 빼야 한다.
        //   여기만 `company_net` 을 그대로 못 쓴다 — payout 이 정산 합이 아니라 **조정 포함 배치 총액**이라
        //   실지급액을 두 번 빼게 된다. 발송비 항만 같은 accessor 로 더한다.
        $shipping = (int) $settlements->sum(fn (Settlement $s) => (int) $s->shipping_fee);
        // 💰 예치금 반환(퇴사 정산)은 지급 총액엔 있지만 회사 비용이 아니다 — 그 사람 돈을 돌려주는 것. 회사이익에서 되돌린다.
        $depositReturn = $this->depositReturnTotal();
        // 💱 환차를 정산에서 뺀 정산의 환차 = 회사 몫(2026-11-17). company_net 을 못 쓰는 자리라(위 주석) 같은 함수로 더한다.
        $companyFx = (int) $settlements->sum(fn (Settlement $s) => $s->companyFxKrw());

        return [
            'total_margin' => $totalMargin,
            'payout' => $payout,
            'fx' => $fx,
            'shipping' => $shipping,
            'deposit_return' => $depositReturn,
            'company_fx' => $companyFx,
            'company_profit' => $totalMargin - ($payout - $depositReturn) - $shipping + $companyFx,
            // 💴 월정산 v3 — 급여(사내·검차)까지 뺀 회사 순이익. 승인 알림톡 「회사이익」 변수와 승인 화면이 이것을 쓴다(문구 무변경, 숫자만).
            'company_profit_after_payroll' => BatchPayoutBreakdown::forBatch($this)['totals']['company_net'],
            // 📊 배치 전체 마진율 (jin 2026-09-18) — Σ총마진 / Σ판매금원화. 내수는 양쪽에서 빠진다.
            'margin_rate' => Settlement::marginRateOf($settlements),
            // 💰 기본급 합계 — **표시 전용**. 회사이익·지급총액 어디에도 안 들어간다.
            'base_salary' => $this->baseSalaryTotal($settlements),
        ];
    }

    /**
     * 💰 **이 배치 사람들 + 정산이 없어도 월급이 나가는 직원의 기본급 합** (jin 2026-09-18 → 2026-10-06 확대).
     *
     * 화면의 「+ 기본급 합계 = 이달 송금 예상」이 이 값을 쓴다 — 통장에서 나갈 돈을 한 번에 보려는 것이다.
     *
     * 🚫 **배치 총액에 더하지 않는다** — `total_payout` 은 정산만이고, 회사이익
     *    (`총마진 − 지급 − 발송비`)도 그대로다. 급여를 섞으면 그 지표의 뜻이 바뀐다(§8 #72).
     * 🔀 **10-06 (jin) — 그 달에 정산 건이 없는 사내직원도 들어간다.** 구: 「배치에 이름이 있는 사람만」이라
     *    정산 0건인 직원의 월급이 송금 예상에서 조용히 빠졌다. 신: 배치 사람들(정산·조정) ∪
     *    `Salesman::salariedForBatch()`(재직·지급대상·기본급>0). 두 집합을 **id 로** 합쳐 한 번만 센다.
     * 🔑 조정만 있는 사람도 배치의 일원이라 함께 센다(승인 화면이 그렇게 그린다).
     *
     * @param  Collection<int, Settlement>|null  $settlements  이미 읽어둔 정산(재조회 방지)
     * @param  Collection<int, Salesman>|null  $salaryOnly  이미 구한 「기본급만」 명부(재조회 방지 — 화면이 줄도 그린다)
     */
    public function baseSalaryTotal($settlements = null, $salaryOnly = null): int
    {
        $settlements ??= $this->relationLoaded('settlements')
            ? $this->settlements
            : $this->settlements()->with('salesman')->get();
        // 이미 읽어둔 관계가 있으면 그걸 쓴다 — 월정산 화면은 배치 60개를 한 번에 그린다.
        $adjustments = $this->relationLoaded('adjustments')
            ? $this->adjustments
            : $this->adjustments()->with('salesman')->get();

        $inBatch = $settlements->pluck('salesman')
            ->merge($adjustments->pluck('salesman'))
            ->filter()
            ->unique('id');

        return (int) $inBatch
            ->merge($salaryOnly ?? $this->salaryOnlyPeople($settlements, $adjustments))
            ->sum(fn (Salesman $sm) => (int) ($sm->base_salary_krw ?? 0));
    }

    /**
     * 💴 **정산도 조정도 없는데 이달 월급은 나가는 직원** (jin 2026-10-06
     * *「정산이 0명인 사람은 월급만 나올 수 있게 변경이 되어야 해」*).
     *
     * 월정산 드릴다운·승인 breakdown 이 이 목록으로 「기본급만」 줄을 그리고, `baseSalaryTotal` 이 같은
     * 목록을 합한다 — **세 곳이 같은 메서드를 부르므로** 줄의 합과 합계가 어긋나지 않는다.
     * 대상 조건은 `Salesman::salariedForBatch()` 한 곳. 배치에 이미 있는 사람은 **id 로** 뺀다
     * (이름 키로 빼면 동명이인이 사라진다).
     *
     * ⚠️ **지금의 명부다** — 옛 배치를 오늘 열면 그 뒤 입사한 직원도 보인다. `base_salary_krw` 자체가
     *    박제 없이 실시간으로 읽히므로(수정하면 과거 화면도 바뀐다) 같은 결로 둔다.
     *
     * @param  Collection<int, Settlement>  $settlements
     * @param  Collection<int, SettlementPayoutAdjustment>  $adjustments
     * @return Collection<int, Salesman>
     */
    public function salaryOnlyPeople($settlements, $adjustments): Collection
    {
        $ids = $settlements->pluck('salesman_id')
            ->merge($adjustments->pluck('salesman_id'))
            ->filter()
            ->unique()
            ->values();

        return Salesman::query()
            ->salariedForBatch()
            ->whereNotIn('id', $ids)
            ->orderBy('name')
            ->get();
    }

    public function notifyPayoutRequest(): void
    {
        $svc = BizmAlimtalkService::active();
        $vars = [
            '귀속월' => $this->month,
            '건수' => (string) $this->settlement_count,
            '총액' => number_format($this->total_payout).'원',
            // 🧾 내수직원 월정산엔 총마진이 없다 — 계산하면 「−급여 합」이 회사이익으로 찍힌다(2026-11-03).
            '회사이익' => $this->isDomesticBatch() ? '해당 없음' : number_format($this->profitStats()['company_profit_after_payroll']).'원',
            // 🚪 퇴사 배치는 「제출」 칸(20자 자동컷)에 퇴사자 이름을 싣는다 — 본문·줄 구성은 BizM 등록본 그대로라 변수 값으로만 알린다(jin 2026-10-15 (가)).
            '제출자' => match (true) {
                $this->isLeaverBatch() => ($this->salesman?->leaverTag() ?? '퇴사정산').' · '.($this->submitter?->name ?? '-'),
                // 🧾 내수직원 월정산 — 등록본 문구 그대로, 제출 칸에 「내수」를 실어 사내직원 월정산과 가른다(퇴사 정산과 같은 방식).
                $this->isDomesticBatch() => '내수 · '.($this->submitter?->name ?? '-'),
                default => $this->submitter?->name ?? '-',
            },
        ];
        // 지금 차례인 사람에게만 — steps 모드 = 그 칸의 한 사람(부장·상무·대표 각자 차례에 1회, jin (가)) / 종전 = 그 계단 전원.
        foreach ($this->currentApprovers()->filter(fn (User $u) => trim((string) $u->phone) !== '') as $user) {
            $url = $this->approvalLinkFor($user);
            $svc->send('erp_payout_request', (string) $user->phone, $vars, ['user_id' => $user->id], [
                ['name' => '승인/반려 바로가기', 'url' => $url],
            ]);
        }
        // 📨 마지막 발송 시각 — 재전송 연타 방지·발송 결과 표시의 기준(2026-10-07). 상태 컬럼이 아니라 조용히 저장.
        $this->forceFill(['request_notified_at' => now()])->saveQuietly();
    }

    /**
     * 재전송할 수 있는 사람 — **관리 · 업무관리자만**(= 월정산 제출 권한 `canSubmitPayoutBatch()`, rank 1~2).
     * jin 2026-10-07: 「제출한 쪽이 승인 쪽을 재촉하는 버튼」. 최고관리자는 받는 사람(자기에게 보내는 버튼이 되고,
     * 폰 승인 화면에서 [승인] 위치가 밀린다), 시스템관리자는 서버에서 직접 보낼 수 있어 뺀다.
     * ⚠️ 「관리 이상 = 넷 전부」 기본값의 **명시적 예외**다(메모리 feedback_manager_and_above).
     */
    public static function canResendRequest(?User $u): bool
    {
        return $u !== null && ! $u->isSuperAdmin() && $u->canSubmitPayoutBatch();   // super 는 제출은 되지만(10-15 점검용) 재촉 버튼은 종전대로 없다
    }

    /** 재전송 대기 — 마지막 발송 뒤 이 시간 안에는 다시 못 보낸다(대표 카톡 도배 방지). */
    public const RESEND_COOLDOWN_MINUTES = 10;

    /** 지금 재전송까지 남은 분(0 = 가능). 발송 기록이 없으면 0. */
    public function resendWaitMinutes(): int
    {
        if (! $this->request_notified_at) {
            return 0;
        }
        $elapsed = $this->request_notified_at->diffInSeconds(now(), false);
        $left = self::RESEND_COOLDOWN_MINUTES * 60 - (int) $elapsed;

        return $left > 0 ? (int) ceil($left / 60) : 0;
    }

    /**
     * 📨 마지막 승인요청 발송 결과 — 이 배치의 `request_notified_at` 이후 `erp_payout_request` 로그(배치 id 가 로그에 없어서 시각으로 맺는다).
     * 'delivered'(전달 확인) · 'sent'(발송·전달 확인 전) · 'failed'(실패·미전달) · 'skipped'(게이트 차단) · null(기록 없음).
     * 같은 시각대에 다른 배치 요청이 겹칠 수 있으나 월당 진행 배치는 1개라 사실상 이 배치 것이다.
     */
    public function lastRequestDelivery(): ?string
    {
        if (! $this->request_notified_at) {
            return null;
        }
        $logs = AlimtalkLog::query()
            ->where('template_code', 'like', 'erp_payout_request%')
            ->where('created_at', '>=', $this->request_notified_at->copy()->subMinute())
            ->get(['status', 'report_status']);
        if ($logs->isEmpty()) {
            return null;
        }
        if ($logs->contains(fn ($l) => $l->status === 'failed' || $l->report_status === 'undelivered')) {
            return 'failed';
        }
        if ($logs->every(fn ($l) => $l->report_status === 'delivered')) {
            return 'delivered';
        }
        if ($logs->every(fn ($l) => $l->status === 'skipped')) {
            return 'skipped';
        }

        return 'sent';
    }

    /**
     * 화면 뱃지용 두 갈래 (jin 2026-10-07 「발송성공·실패 이 둘만」) — true 초록 / false 빨강 / null 기록 없음(안 그림).
     * 성공 = 발송 접수(sent)·전달(delivered). 실패 = 실패·미전달·설정 차단(skipped — 대표에게 안 갔으니 실패로 본다).
     */
    public function requestSendOk(): ?bool
    {
        $d = $this->lastRequestDelivery();

        return $d === null ? null : in_array($d, ['delivered', 'sent'], true);
    }

    /**
     * 📨 **승인요청 재전송** (jin 2026-10-07) — 대표가 카톡을 놓쳤을 때 제출 권한자가 월정산 화면에서 다시 보낸다.
     * 현재 승인 계단의 사람에게만, 서명 링크를 새로 만들어 보낸다(배치 내용 불변). 연타 방지 10분 · 감사로그.
     */
    public function resendPayoutRequest(User $by): void
    {
        if ($this->status !== self::STATUS_PENDING) {
            throw new \DomainException(__('payout_batch.resend.not_pending'));
        }
        if (! self::canResendRequest($by)) {
            throw new \DomainException(__('payout_batch.resend.forbidden'));
        }
        if (($wait = $this->resendWaitMinutes()) > 0) {
            throw new \DomainException(__('payout_batch.resend.wait', ['min' => $wait]));
        }
        $this->notifyPayoutRequest();
        AuditLog::recordEvent($this, 'payout_request_resent');
    }

    /**
     * 이 배치 × 승인자에 바인딩된 만료 서명 승인 링크(5일). 카톡 버튼 URL 로 주입.
     *
     * 🚨 **도메인을 APP_URL 로 고정한다** (2026-09-04) — 카카오는 발송 버튼의 링크를 승인본
     *    (`https://heysellcar.com/a/payout/#{url}`)과 대조해서, 다르면 발송을 통째로 거부한다
     *    (`K108:NoMatchedTemplateButtonException` = 「등록된 버튼과 다름」).
     *
     *    이 서버는 nginx `server_name` 이 **세 개**다 — `heysellcar.com` · `www.heysellcar.com` · IP.
     *    그런데 이 링크는 제출 화면(HTTP 요청) 안에서 만들어지고, 요청 컨텍스트의 서명 URL 은
     *    **접속한 호스트를 그대로** 쓴다. 제출자가 www 나 IP 로 들어와 있으면 버튼 링크가 달라져
     *    그 배치의 승인 요청이 아무에게도 안 간다(조용히 실패 — 화면엔 제출 성공으로 보인다).
     *
     *    실측 근거(heymanerp): K108 5건이 **전부 이 템플릿**이고, 같은 버튼 코드를 쓰지만
     *    cron 에서 만드는 `erp_capital_weekly` 는 0건이다 — 그쪽은 요청 호스트가 없어 APP_URL 을 쓴다.
     *
     * ⚠️ **서명은 호스트까지 포함해 계산된다** — 만든 뒤에 도메인만 바꿔치면 링크가 깨진다.
     *    반드시 만들기 **전에** 고정하고, 끝나면 되돌린다(다른 URL 생성에 영향이 없게).
     */
    public function approvalLinkFor(User $user): string
    {
        URL::forceRootUrl(config('app.url'));

        try {
            return URL::temporarySignedRoute('payout.approve.show', now()->addDays(5), [
                'batch' => $this->id,
                'u' => $user->id,
            ]);
        } finally {
            URL::forceRootUrl(null);
        }
    }

    /** 제출자 전화번호(있으면 1건). */
    private function submitterPhones(): array
    {
        $phone = trim((string) ($this->submitter?->phone ?? ''));

        return $phone !== '' ? [$phone] : [];
    }

    /**
     * 🪜 지급 결재 **결과**(승인완료·반려) 수신자 (jin 2026-10-15 «반려되면 전원에게, 완료돼도 다 가는 거고»).
     *   제출자 본인(항상) ∪ 「결재선 전원」(안내 화면 체크, 기본 ON) ∪ 체크한 역할(재무·관리).
     *   결재선 전원 = steps 모드의 결재선 승인자 ∪ 이 배치에 실제로 승인/반려 서명한 사람(종전 사다리도 덮는다).
     *   반려한 본인도 받는다(결재선의 한 명). 요청(erp_payout_request)은 종전대로 그 차례 한 사람만.
     */
    private function payoutNoticePhones(string $code): array
    {
        $phones = $this->submitterPhones();
        if (AlimtalkRecipients::wantsApprovalLine($code)) {
            $users = $this->steps()->with('approver')->get()->map(fn ($st) => $st->approver)
                ->merge($this->approvals()->with('approver')->get()->map(fn ($a) => $a->approver))
                ->filter();
            foreach ($users as $u) {
                $phones[] = trim((string) ($u->phone ?? ''));
            }
        }
        $phones = array_merge($phones, AlimtalkRecipients::forBroadcast($code));   // 재무·관리 등 체크한 역할(결재선 토큰은 빈 배열)

        return collect($phones)->map(fn ($p) => preg_replace('/[^0-9]/', '', (string) $p))->filter()->unique()->values()->all();
    }

    /** 알림톡 발송 — fire-and-forget(BizmAlimtalkService 가 예외 흡수·게이트 off 시 skipped). */
    private function sendPayoutAlimtalk(string $code, array $phones, array $vars): void
    {
        if (empty($phones)) {
            return;
        }
        $svc = BizmAlimtalkService::active();
        foreach ($phones as $phone) {
            $svc->send($code, $phone, $vars);
        }
    }

    /** 대표 최종 승인 시 — 배치 전 confirmed 정산을 paid 일괄 전환(상태만, 실제 이체는 별건). */
    private function execute(): void
    {
        Settlement::$allowBatchPayout = true;
        try {
            foreach ($this->settlements()->where('settlement_status', 'confirmed')->get() as $s) {
                $s->settlement_status = 'paid';
                $s->paid_at = now();
                $s->save();   // Settlement::saving 훅: secondary_status='pending' + confirmed_snapshot 자동
            }
        } finally {
            Settlement::$allowBatchPayout = false;
        }
    }
}
