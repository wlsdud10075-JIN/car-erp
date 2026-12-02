<?php

use App\Models\AuditLog;
use App\Models\FinalPayment;
use App\Models\InterVehicleTransfer;
use App\Models\PurchaseBalancePayment;
use App\Models\ReceivableHistory;
use App\Models\Vehicle;
use App\Support\SearchTerm;
use App\Services\InterVehicleTransferService;
use App\Services\PaymentConfirmationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Support\StackedHeaderSort;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * 큐 19-F-C — 재무 처리 대기 페이지 (회의록 2026-05-16).
 *
 * 관리 승인 후 실물 자금 처리·시스템 마킹을 기다리는 자금 이체 목록.
 * 5상태 머신 중 2 상태가 본 페이지 대상:
 *   approved_awaiting_finance  → 정방향 이체 재무 확정 대기
 *   voided_awaiting_finance    → 취소 이체 재무 확정 대기
 *
 * 권한 (SoD 분리):
 *   - settlement 미들웨어 통과 (super/admin/정산/관리)
 *   - 추가 가드: canConfirmFinanceTransfer() — 관리 role 명시 차단
 *   - self-confirm 차단: approver_id === auth->id 시 처리 버튼 비활성
 */
new #[Layout('components.layouts.app')] class extends Component {
    use WithPagination;
    use StackedHeaderSort;   // 🔼🔽 헤더정렬공용 (jin 2026-11-22 «헤더가 있는 곳은 전체 적용»)

    /**
     * 헤더 키 → 정렬 선언. **탭마다 표가 다르다** — 자금 이체 / 잔금(판매·매입, `{T}` = 그 탭의 표).
     * 뺀 칸: 자금 이체의 유형·경로·바이어·승인자(상태에서 파생되거나 차량 둘을 잇는 글) · 잔금의 바이어/구입처(탭에 따라 다른 칸).
     * 탭을 바꾸면 정렬은 기본으로 돌아간다(`updatedTabType`).
     */
    private const SORTABLE_TRANSFER = [
        'amount' => ['col', 'amount'], 'status' => ['text', 'status'], 'elapsed' => ['rev', 'updated_at'],   // ▲ = 경과가 짧은 것(방금 처리된 것)부터
    ];

    private const SORTABLE_PAYMENT = [
        'vehicle' => ['rel', 'vehicles', '{T}.vehicle_id', 'vehicle_number'],
        'progress' => ['order', '(SELECT progress_status_cache FROM vehicles WHERE vehicles.id = {T}.vehicle_id LIMIT 1)', self::PROGRESS_ORDER],   // 업무 순서(글자순 아님)
        'amount' => ['col', 'amount'], 'payment_date' => ['col', 'payment_date'],
        'memo' => ['text', 'note'],
        'status' => ['expr', '(confirmed_at IS NOT NULL)'],   // ▲ 대기 먼저 · ▼ 확정 먼저(확정 시각순이 아니다)
    ];

    private function sortSpecs(): array
    {
        return $this->tabType === 'transfer' ? self::SORTABLE_TRANSFER : self::SORTABLE_PAYMENT;
    }

    protected function sortableKeys(): array
    {
        return array_keys($this->sortSpecs());
    }

    protected function applySortKey($q, string $col, string $dir)
    {
        $spec = $this->sortSpecs()[$col];
        $table = $this->tabType === 'sale_payment' ? 'final_payments' : 'purchase_balance_payments';

        return $this->applySortSpec($q, array_map(fn ($v) => is_string($v) ? str_replace('{T}', $table, $v) : $v, $spec), $dir);
    }

    protected function descFirstKeys(): array
    {
        return ['amount'];   // 금액 칸 — 첫 클릭에 큰 것부터
    }

    protected function afterSortChanged(): void
    {
        unset($this->transfers, $this->salePayments, $this->purchasePayments);
        $this->resetPage();
    }


    /** 큐 20-C — 'transfer' (자금 이체) / 'sale_payment' (판매 잔금) / 'purchase_payment' (매입 잔금) */
    #[Url]
    public string $tabType = 'transfer';

    #[Url]
    public string $statusFilter = 'awaiting';   // awaiting / all / executed / voided / finance_rejected

    #[Url]
    public int $perPage = 10;

    /**
     * 검색 (jin 2026-09-08) — **차량번호 · 매입처 · 담당자**. 세 탭 공통.
     *
     * 🚨 프로퍼티와 같은 이름의 메서드를 만들지 말 것 — 버튼이 요청조차 안 보내고 죽는다(SKILLS §8 #32).
     *    바인딩이 `wire:model.live.debounce` 라 갱신은 `updatedSearch()` 훅이 받는다.
     */
    #[Url]
    public string $search = '';

    /**
     * ☑️ 선택 합계 (jin 2026-10-20 — 판매·매입 잔금 탭) — 잔금 **한 줄** 단위로 고른다(한 차에 잔금이 여러 줄일 수 있다).
     *    페이지를 넘겨도 유지, 탭을 바꾸면 비운다. 값은 체크박스라 문자열로 들어온다 — 쿼리에서 int 로 거른다.
     */
    public array $selectedPaymentIds = [];

    /** 진행상태로 거르기 (판매·매입 잔금 탭, jin 2026-10-20 「로컬에서 봐볼게」) — 차량관리 pill 과 같은 scope(progressStage). */
    #[Url(as: 'stage')]
    public string $stageFilter = '';

    public bool $showModal = false;

    public ?int $modalTransferId = null;

    /** 큐 20-C — 잔금 모달용 (sale_payment / purchase_payment) */
    public ?int $modalPaymentId = null;

    public string $financeNote = '';

    /**
     * 22-A-2 — 매입 잔금 모달 자동 표시 (사용자 안건 2).
     * purchase_payment 모달 열 때 vehicle.purchase_seller_* 4컬럼 + purchase_from 을 한 번에 로드.
     * 재무가 매번 차량 편집 패널 매입 탭으로 이동하지 않아도 송금 정보 즉시 확인 + finance_note 자동 기입.
     * purchase_seller_account 는 encrypted cast → accessor 자동 복호화. 권한 가드: canConfirmFinanceTransfer().
     */
    public ?string $modalPurchaseFrom = null;

    public ?string $modalPurchaseBank = null;

    public ?string $modalPurchaseAccount = null;

    public ?string $modalPurchaseHolder = null;

    public ?string $modalPurchaseBankMemo = null;

    /** 2026-05-21 사용자 피드백 — 매입가/매도비/총금액 + 판매가 등 차량 회계 정보 표시. */
    public array $modalVehicleData = [];

    /** 큐 19-K — 'confirm' (재무 처리 완료) / 'reject' (재무 거부) */
    public string $decisionMode = 'confirm';

    public string $rejectReason = '';

    /**
     * 큐 22-C 핵심 (2026-05-20) — 매입 잔금 신규 row 입력 모달 (Spec-E 입력+확정 통합 UI).
     * 재무가 자동 PBP Draft 외에 별도 row 추가 가능 (분할 지급·추가 비용 등).
     * 권한: mount() 의 canConfirmFinanceTransfer 가드 + PBP::creating 의 canConfirmFinance 가드 양쪽 보호.
     */
    public bool $showNewPbpModal = false;

    public string $newPbpVehicleId = '';

    public string $newPbpAmountStr = '';

    public string $newPbpDate = '';

    public string $newPbpNote = '';

    /**
     * 신규 매입잔금 「즉시 확정」 — **기본 해제**(jin 2026-09-08).
     *
     * 켜져 있으면 모달을 열자마자 확정 상태라, 금액만 넣고 저장하면 **재무 확인 없이 지급 기록이 확정**된다.
     * 확정은 회계 락(2차 마감)의 입력이 되는 값이라 되돌리기 어렵다 ⇒ 사람이 명시적으로 켜게 한다.
     * ⚠️ 기본값이 **세 곳**(선언·열기·닫기)에 있다 — 하나만 고치면 모달을 다시 열 때 되살아난다.
     */
    public bool $newPbpImmediateConfirm = false;

    /**
     * 잔금 수정·삭제 (jin 2026-09-22 «재무처리에 … 금액을 수정하고, 삭제할 수 있는 기능이 없어»).
     *
     * 대상 = 판매·매입 잔금 2탭 × **미확정 + 확정(2차 마감 전)**. 이체 탭은 「거부」로 충분(jin 09-23).
     * 🚫 버튼 노출은 권한이 아니다(§8 #26) — 서버 판정은 `editablePayment()` 한 곳이 한다.
     * - 이체 링크 행(`transfer_id`)·2차 마감 차량은 화면에도 안 보이고 서버도 거부.
     * - 모델 인스턴스 save/delete 만 쓴다 — bulk 는 캐시·감사·현금 재배분·미러를 전부 건너뛴다(SKILLS §2).
     * - 판매잔금 삭제는 채권관리 미러(ReceivableHistory)를 **먼저** 지운다(`final_payment_id` 가 nullOnDelete 라
     *   FP 를 직접 지우면 짝 잃은 「입금」 줄이 남는다 — 실측 4건).
     * - 미수가 되살아나면 그 차의 **확정 전 정산(pending·calculating)을 지운다**(jin 09-23) — 재완납 시 자동 재생성.
     */
    public bool $showEditPaymentModal = false;

    public ?int $editPaymentId = null;

    public string $editAmountStr = '';

    public string $editDate = '';

    public string $editNote = '';

    // 🔒 매입 지급 락 (#2) — 2번째 지급~ && 그 차 판매금 <50% 입금 시 차단. 관리 승인 우회(1회).
    public bool $showPaymentGate = false;

    public array $paymentGateInfo = [];

    public string $paymentGateReason = '';

    public bool $paymentGateApproved = false;

    public function mount(): void
    {
        if (! auth()->user()?->canConfirmFinanceTransfer()) {
            abort(403, __('transfer.forbidden'));
        }
    }

    public function updatedTabType(): void
    {
        $this->resetPage();
        $this->statusFilter = 'awaiting';
        $this->selectedPaymentIds = [];
        $this->stageFilter = '';
        [$this->sortColumn, $this->sortDirection, $this->sortExtra] = ['', 'asc', []];   // 탭마다 표가 달라 정렬 키가 안 이어진다
    }

    public function updatedStageFilter(): void
    {
        $this->resetPage();
    }

    /** 머리 체크박스 — 이 페이지 줄이 다 골라져 있으면 빼고, 아니면 전부 넣는다. */
    public function togglePageSelection(array $ids): void
    {
        $ids = array_map('strval', $ids);
        $all = array_diff($ids, $this->selectedPaymentIds) === [];
        $this->selectedPaymentIds = $all
            ? array_values(array_diff($this->selectedPaymentIds, $ids))
            : array_values(array_unique([...$this->selectedPaymentIds, ...$ids]));
    }

    public function clearSelection(): void
    {
        $this->selectedPaymentIds = [];
    }

    /**
     * 고른 잔금 줄의 합계 — 통화별(판매 잔금은 차량 통화가 섞인다) + 차량 대수.
     *
     * @return array{rows: array<int, array{currency: string, total: float}>, count: int, vehicles: int}
     */
    #[Computed]
    public function selectedTotals(): array
    {
        $ids = array_values(array_filter(array_map('intval', $this->selectedPaymentIds)));
        if ($ids === [] || $this->tabType === 'transfer') {
            return ['rows' => [], 'count' => 0, 'vehicles' => 0];
        }
        $isSale = $this->tabType === 'sale_payment';
        $table = $isSale ? 'final_payments' : 'purchase_balance_payments';
        // 열 이름에 테이블을 붙인다 — 판매는 vehicles 와 조인해 id·vehicle_id 가 모호해진다.
        $base = ($isSale ? FinalPayment::query() : PurchaseBalancePayment::query())->whereIn("{$table}.id", $ids)->whereHas('vehicle');
        $count = (clone $base)->count();
        $vehicles = (clone $base)->distinct()->count("{$table}.vehicle_id");
        $rows = $isSale
            ? (clone $base)->join('vehicles', 'vehicles.id', '=', 'final_payments.vehicle_id')
                ->selectRaw('vehicles.currency as currency, SUM(final_payments.amount) as total')->groupBy('vehicles.currency')->get()
            : (clone $base)->selectRaw("'KRW' as currency, SUM({$table}.amount) as total")->get();

        return [
            'rows' => $rows->map(fn ($r) => ['currency' => (string) ($r->currency ?: 'KRW'), 'total' => (float) $r->total])->sortBy('currency')->values()->all(),
            'count' => $count,
            'vehicles' => $vehicles,
        ];
    }

    public function updatedPerPage(): void
    {
        if (! in_array($this->perPage, [10, 30, 50, 100], true)) {
            $this->perPage = 10;
        }
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    /**
     * 검색 실행 — 버튼·Enter 로만 (jin 2026-09-08).
     * 🚨 `search()` 로 짓지 말 것 — 프로퍼티와 겹쳐 버튼이 요청조차 안 보내고 죽는다(SKILLS §8 #32).
     * 1페이지로 되돌린다 — 3페이지에서 검색하면 결과가 있는데 빈 화면이 된다.
     */
    public function searchNow(): void
    {
        $this->resetPage();
    }

    public function clearSearch(): void
    {
        $this->search = '';
        $this->resetPage();
    }

    /**
     * 세 탭의 차량 검색 조건 **단일 출처** — 차량번호 · 매입처 · 담당자.
     *
     * 🚫 탭마다 옮겨 적지 말 것. 갈리면 「매입 잔금에선 담당자로 찾아지는데 판매 잔금에선 안 되는」
     *    형태가 되고, 사람은 그걸 「데이터가 없다」로 읽는다(SKILLS §8 #44).
     */
    private function applyVehicleSearch($query, string $relation = 'vehicle')
    {
        $term = SearchTerm::of($this->search);
        if ($term === '') {
            return $query;
        }
        $like = SearchTerm::like($term);

        return $query->whereHas($relation, fn ($q) => $q
            ->where('vehicle_number', 'like', $like)
            ->orWhere('purchase_from', 'like', $like)
            ->orWhereHas('salesman', fn ($q2) => $q2->where('name', 'like', $like)));
    }

    /**
     * 자금 이체 빌더 — **목록과 합계가 같은 것을 본다**.
     * 🚫 합계를 페이지 컬렉션에서 `sum()` 하지 말 것. 그러면 「10건만 더한 합계」가 된다.
     */
    private function transfersQuery()
    {
        $query = InterVehicleTransfer::query()
            ->whereNotIn('kind', InterVehicleTransfer::RETIRED_KINDS)   // 보증금 계열 제거(2026-07-29) — 잔존 행이 standard 로 오인 처리되지 않게
            ->with(['sourceVehicle', 'targetVehicle', 'buyer', 'requester', 'approver', 'financeConfirmer'])
            ->when($this->statusFilter === 'awaiting', fn ($q) => $q->whereIn('status', [
                InterVehicleTransfer::STATUS_APPROVED_AWAITING_FINANCE,
                InterVehicleTransfer::STATUS_VOIDED_AWAITING_FINANCE,
            ]))
            ->when($this->statusFilter === 'executed', fn ($q) => $q->where('status', InterVehicleTransfer::STATUS_EXECUTED))
            ->when($this->statusFilter === 'voided', fn ($q) => $q->where('status', InterVehicleTransfer::STATUS_VOIDED))
            ->when($this->statusFilter === 'finance_rejected', fn ($q) => $q->where('status', InterVehicleTransfer::STATUS_FINANCE_REJECTED));

        // 이체는 차량이 둘이다(출금/입금) — 어느 쪽에 걸려도 잡는다.
        $term = SearchTerm::of($this->search);
        if ($term !== '') {
            $like = SearchTerm::like($term);
            $query->where(fn ($q) => $q
                ->whereHas('sourceVehicle', fn ($q2) => $q2->where('vehicle_number', 'like', $like)
                    ->orWhere('purchase_from', 'like', $like)
                    ->orWhereHas('salesman', fn ($q3) => $q3->where('name', 'like', $like)))
                ->orWhereHas('targetVehicle', fn ($q2) => $q2->where('vehicle_number', 'like', $like)
                    ->orWhere('purchase_from', 'like', $like)
                    ->orWhereHas('salesman', fn ($q3) => $q3->where('name', 'like', $like)))
                ->orWhereHas('buyer', fn ($q2) => $q2->where('name', 'like', $like)));
        }

        return $query;
    }

    #[Computed]
    public function transfers()
    {
        return $this->transfersQuery()
            ->when(! $this->isDefaultSort(), fn ($q) => $this->applyStackedSort($q), fn ($q) => $q
                ->orderByDesc('updated_at')
                // 동점 tie-break (jin 2026-09-11) — SKILLS §8 #92. 정렬키가 같으면 페이지가 흔들린다.
                ->orderByDesc('id'))
            ->paginate($this->perPage);
    }

    #[Computed]
    public function awaitingCount(): int
    {
        return InterVehicleTransfer::whereNotIn('kind', InterVehicleTransfer::RETIRED_KINDS)
            ->whereIn('status', [
                InterVehicleTransfer::STATUS_APPROVED_AWAITING_FINANCE,
                InterVehicleTransfer::STATUS_VOIDED_AWAITING_FINANCE,
            ])->count();
    }

    /** 큐 20-C — 판매 잔금 (영업 직접 입력 = transfer_id IS NULL).
     * 회의확장씬 (2026-05-22) — vehicle soft delete 시 PBP/FP 자동 제외 (whereHas('vehicle')).
     * Vehicle SoftDeletes + PBP/FP 는 미사용 → vehicles.deleted_at IS NULL 자동 매칭.
     */
    private function salePaymentsQuery()
    {
        return $this->applyVehicleSearch(
            FinalPayment::query()
                ->whereHas('vehicle')
                ->when($this->stageFilter !== '', fn ($q) => $q->whereHas('vehicle', fn ($v) => $v->progressStage($this->stageFilter)))
                ->whereNull('transfer_id')
                ->when($this->statusFilter === 'awaiting', fn ($q) => $q->whereNull('confirmed_at'))
                ->when($this->statusFilter === 'executed', fn ($q) => $q->whereNotNull('confirmed_at'))
        );
    }

    #[Computed]
    public function salePayments()
    {
        return $this->salePaymentsQuery()
            ->with(['vehicle:id,vehicle_number,nice_reg_vin,buyer_id,currency,progress_status_cache', 'vehicle.buyer:id,name', 'financeConfirmer:id,name'])
            ->when(! $this->isDefaultSort(), fn ($q) => $this->applyStackedSort($q), fn ($q) => $q
                ->orderByDesc('created_at')
                // 동점 tie-break (jin 2026-09-11) — SKILLS §8 #92. 정렬키가 같으면 페이지가 흔들린다.
                ->orderByDesc('id'))
            ->paginate($this->perPage);
    }

    #[Computed]
    public function salePaymentAwaitingCount(): int
    {
        return FinalPayment::whereHas('vehicle')
            ->whereNull('transfer_id')
            ->whereNull('confirmed_at')
            ->count();
    }

    /** 큐 20-C — 매입 잔금. */
    private function purchasePaymentsQuery()
    {
        return $this->applyVehicleSearch(
            PurchaseBalancePayment::query()
                ->whereHas('vehicle')
                ->when($this->stageFilter !== '', fn ($q) => $q->whereHas('vehicle', fn ($v) => $v->progressStage($this->stageFilter)))
                ->when($this->statusFilter === 'awaiting', fn ($q) => $q->whereNull('confirmed_at'))
                ->when($this->statusFilter === 'executed', fn ($q) => $q->whereNotNull('confirmed_at'))
        );
    }

    #[Computed]
    public function purchasePayments()
    {
        return $this->purchasePaymentsQuery()
            ->with(['vehicle:id,vehicle_number,nice_reg_vin,purchase_from,salesman_id,progress_status_cache', 'vehicle.salesman:id,name', 'financeConfirmer:id,name'])
            ->when(! $this->isDefaultSort(), fn ($q) => $this->applyStackedSort($q), fn ($q) => $q
                ->orderByDesc('created_at')
                // 동점 tie-break (jin 2026-09-11) — SKILLS §8 #92. 정렬키가 같으면 페이지가 흔들린다.
                ->orderByDesc('id'))
            ->paginate($this->perPage);
    }

    /**
     * 지금 탭·필터·검색으로 걸러진 것의 **합계** — 화면 위에 띄운다 (jin 2026-09-08, 차량관리와 같은 방식).
     *
     * 🚨 **통화별로 나눠서 낸다.** 판매 잔금은 차량 통화(USD·EUR·JPY…)가 섞여 있어 그냥 더하면
     *    「9,000」 같은 아무 뜻 없는 숫자가 된다. 매입 잔금은 원화 하나뿐이라 자연히 한 줄이다.
     * 🚫 페이지 컬렉션에서 더하지 말 것 — 지금 보이는 10건만 더한 합계가 된다.
     *
     * @return array<int, array{currency: string, total: float, count: int}>
     */
    #[Computed]
    public function tabTotals(): array
    {
        if ($this->tabType === 'transfer') {
            $rows = $this->transfersQuery()
                ->selectRaw('currency, SUM(amount) as total, COUNT(*) as cnt')
                ->groupBy('currency')->get();
        } elseif ($this->tabType === 'sale_payment') {
            // 통화는 차량이 들고 있다 — 조인해서 그 기준으로 묶는다.
            $rows = $this->salePaymentsQuery()
                ->join('vehicles', 'vehicles.id', '=', 'final_payments.vehicle_id')
                ->selectRaw('vehicles.currency as currency, SUM(final_payments.amount) as total, COUNT(*) as cnt')
                ->groupBy('vehicles.currency')->get();
        } else {
            $rows = $this->purchasePaymentsQuery()
                ->selectRaw("'KRW' as currency, SUM(amount) as total, COUNT(*) as cnt")
                ->get();
        }

        return $rows
            ->filter(fn ($r) => (int) $r->cnt > 0)
            ->map(fn ($r) => [
                'currency' => (string) ($r->currency ?: 'KRW'),
                'total' => (float) $r->total,
                'count' => (int) $r->cnt,
            ])
            ->sortBy('currency')->values()->all();
    }

    #[Computed]
    public function purchasePaymentAwaitingCount(): int
    {
        return PurchaseBalancePayment::whereHas('vehicle')->whereNull('confirmed_at')->count();
    }

    /** 큐 20-C — 잔금 모달 열기 (sale_payment / purchase_payment 공용). */
    public function openPaymentModal(int $id): void
    {
        if ($this->tabType === 'sale_payment') {
            $p = FinalPayment::find($id);
            if (! $p || $p->confirmed_at !== null || $p->transfer_id !== null) {
                $this->dispatch('notify', message: __('transfer.msg.only_awaiting_sale'), type: 'warning');

                return;
            }
        } elseif ($this->tabType === 'purchase_payment') {
            $p = PurchaseBalancePayment::find($id);
            if (! $p || $p->confirmed_at !== null) {
                $this->dispatch('notify', message: __('transfer.msg.only_awaiting_purchase'), type: 'warning');

                return;
            }
        } else {
            return;
        }

        $this->modalPaymentId = $id;
        $this->decisionMode = 'confirm';
        $this->financeNote = '';
        $this->modalPurchaseFrom = null;
        $this->modalPurchaseBank = null;
        $this->modalPurchaseAccount = null;
        $this->modalPurchaseHolder = null;
        $this->modalPurchaseBankMemo = null;
        $this->modalVehicleData = [];

        // 22-A-2 — 매입 잔금 모달일 때 매입처 4컬럼 자동 표시 + finance_note default 자동 기입.
        if ($this->tabType === 'purchase_payment' && isset($p) && $p->vehicle) {
            $v = $p->vehicle;
            $this->modalPurchaseFrom = $v->purchase_from;
            $this->modalPurchaseBank = $v->purchase_seller_bank;
            $this->modalPurchaseAccount = $v->purchase_seller_account;
            $this->modalPurchaseHolder = $v->purchase_seller_holder;
            $this->modalPurchaseBankMemo = $v->purchase_bank_memo;

            // 2026-05-21 사용자 피드백 — 매입가/매도비/총금액 표시.
            $this->modalVehicleData = [
                'purchase_price' => (int) ($v->purchase_price ?? 0),
                'selling_fee' => (int) ($v->selling_fee ?? 0),
                'purchase_total' => (int) ($v->purchase_price ?? 0) + (int) ($v->selling_fee ?? 0),
            ];

            $target = $this->modalPurchaseFrom ?: __('transfer.remit_target_fallback');
            $bank = $this->modalPurchaseBank ?: '';
            // claudefinalreview 3-2 — 송금메모에서 계좌번호 제외(암호화 우회 방지).
            // 계좌는 화면(modalPurchaseAccount)에만 복호화 표시, finance_note 평문엔 미저장.
            if ($bank !== '' || ($this->modalPurchaseFrom ?: '') !== '') {
                $parts = array_values(array_filter([$target, $bank], fn ($s) => $s !== ''));
                $this->financeNote = implode('/', $parts).__('transfer.remit_suffix');
            }
        }

        // 2026-05-21 — 판매 잔금 모달일 때 판매가/커미션/자동하역비/TAX-DC/통화 표시.
        if ($this->tabType === 'sale_payment' && isset($p) && $p->vehicle) {
            $v = $p->vehicle;
            $this->modalVehicleData = [
                'currency' => $v->currency,
                'sale_price' => (int) ($v->sale_price ?? 0),
                'commission' => (int) ($v->commission ?? 0),
                'auto_loading' => (int) ($v->auto_loading ?? 0),
                'tax_dc' => (int) ($v->tax_dc ?? 0),
                'transport_fee' => (int) ($v->transport_fee ?? 0),
                'sale_total' => (int) ($v->sale_total_amount ?? 0),
                'buyer_name' => $v->buyer?->name,
            ];
        }

        $this->showModal = true;
    }

    /** 큐 20-C — 잔금 재무 확정 실행 (sale_payment / purchase_payment 공용). */
    public function confirmPayment(): void
    {
        try {
            $service = app(PaymentConfirmationService::class);
            $note = trim($this->financeNote) !== '' ? trim($this->financeNote) : null;

            if ($this->tabType === 'sale_payment') {
                $p = FinalPayment::find($this->modalPaymentId);
                if (! $p) {
                    throw new \DomainException(__('transfer.msg.sale_not_found'));
                }
                $service->confirmPayment($p, auth()->user(), $note);
                $msg = __('transfer.msg.sale_confirmed');
            } elseif ($this->tabType === 'purchase_payment') {
                $p = PurchaseBalancePayment::find($this->modalPaymentId);
                if (! $p) {
                    throw new \DomainException(__('transfer.msg.purchase_not_found'));
                }
                $service->confirmPurchasePayment($p, auth()->user(), $note);
                $msg = __('transfer.msg.purchase_confirmed');
            } else {
                throw new \DomainException(__('transfer.msg.unknown_tab'));
            }

            $this->dispatch('notify', message: $msg, type: 'success');
            $this->closeModal();
        } catch (\Throwable $e) {
            $this->dispatch('notify', message: __('transfer.msg.confirm_failed', ['error' => $e->getMessage()]), type: 'error');
            $this->closeModal();
        }
    }

    /**
     * 이 페이지 잔금 행들 중 **2차 마감된 차량** id — 행마다 `hasClosedSecondarySettlement()` 를 부르면
     * N+1 이라 페이지 단위로 한 번 묻는다. 화면의 수정·삭제 버튼 노출용(판정 자체는 `editablePayment()`).
     */
    #[Computed]
    public function closedSettlementVehicleIds(): array
    {
        $rows = match ($this->tabType) {
            'sale_payment' => $this->salePayments->items(),
            'purchase_payment' => $this->purchasePayments->items(),
            default => [],
        };
        $ids = collect($rows)->pluck('vehicle_id')->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return \App\Models\Settlement::query()
            ->whereIn('vehicle_id', $ids)
            ->where('secondary_status', 'closed')
            ->pluck('vehicle_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * 수정·삭제 가능한 잔금 행을 **서버에서** 고른다(권한 · 탭 · 이체 링크 · 2차 마감). 아니면 DomainException.
     * 모델 가드(FinalPayment/PurchaseBalancePayment updating·deleting)가 뒤에서 한 번 더 막지만,
     * 여기서 먼저 거르면 사용자에게 「왜 안 되는지」를 말해 줄 수 있다.
     */
    private function editablePayment(int $id): FinalPayment|PurchaseBalancePayment
    {
        if (! auth()->user()?->canConfirmFinanceTransfer()) {
            throw new \DomainException(__('transfer.forbidden'));
        }
        $p = match ($this->tabType) {
            'sale_payment' => FinalPayment::find($id),
            'purchase_payment' => PurchaseBalancePayment::find($id),
            default => null,
        };
        if (! $p) {
            throw new \DomainException(__('transfer.msg.payment_not_found'));
        }
        if ($p->transfer_id !== null) {
            throw new \DomainException(__('transfer.msg.edit_transfer_linked'));
        }
        if ($p->vehicle?->hasClosedSecondarySettlement()) {
            throw new \DomainException(__('transfer.msg.edit_closed'));
        }

        return $p;
    }

    public function openEditPaymentModal(int $id): void
    {
        try {
            $p = $this->editablePayment($id);
        } catch (\DomainException $e) {
            $this->dispatch('notify', message: $e->getMessage(), type: 'warning');

            return;
        }

        $this->editPaymentId = $p->id;
        // 신규 매입잔금 모달과 같은 규칙 — 숫자만(콤마 없이). 소수점 잔재(.00)는 지운다.
        $this->editAmountStr = rtrim(rtrim(number_format((float) $p->amount, 2, '.', ''), '0'), '.');
        $this->editDate = $p->payment_date?->format('Y-m-d') ?? '';
        $this->editNote = (string) ($p->note ?? '');
        $this->showEditPaymentModal = true;
    }

    public function closeEditPaymentModal(): void
    {
        $this->showEditPaymentModal = false;
        $this->editPaymentId = null;
        $this->editAmountStr = '';
        $this->editDate = '';
        $this->editNote = '';
        $this->resetErrorBag();
    }

    public function saveEditedPayment(): void
    {
        $this->validate([
            'editAmountStr' => ['required', 'numeric', 'gt:0'],
            'editDate' => ['required', 'date'],
            'editNote' => ['nullable', 'string', 'max:255'],
        ], [], [
            'editAmountStr' => __('transfer.attr.amount'),
            'editDate' => __('transfer.attr.date'),
            'editNote' => __('transfer.attr.memo'),
        ]);

        try {
            $p = $this->editablePayment((int) $this->editPaymentId);
            $new = [
                'amount' => (float) str_replace(',', '', $this->editAmountStr),
                'payment_date' => $this->editDate,
                'note' => $this->editNote !== '' ? $this->editNote : null,
            ];

            DB::transaction(function () use ($p, $new) {
                $p->amount = $new['amount'];
                $p->payment_date = $new['payment_date'];
                $p->note = $new['note'];
                // 💱 자동 기록 기간 — 미확정 판매 입금 줄의 입금일이 바뀌었거나 환율이 비어 있으면 「입금일 전날 마감」으로 다시 적는다
                //    (2026-12-02 — 차량 창·채권관리는 그랬는데 여기만 옛 날짜 환율이 남았다). 확정 줄은 안 건드린다.
                $rateRefreshed = false;
                if ($p instanceof FinalPayment && $p->confirmed_at === null && \App\Models\Setting::paymentRateAutoActive()) {
                    $cur = $p->vehicle?->currency;
                    if ($cur && $cur !== 'KRW' && ($p->isDirty('payment_date') || $p->exchange_rate === null)) {
                        $p->fill(FinalPayment::autoRateFieldsOrBlank($cur, (string) $new['payment_date']));
                        $rateRefreshed = true;
                    }
                }
                $p->save();   // 모델 훅 = 현금 게이트(감액 통과)·재배분·캐시·(확정분) 감사

                // 채권관리 미러(입금 줄)도 같은 숫자를 보여야 한다. 모델 save 는 RH::saved → syncFinalPayment 로
                //   되돌아오므로 query builder 로만 맞춘다(미수 계산엔 안 쓰이는 표시용 행).
                if ($p instanceof FinalPayment) {
                    ReceivableHistory::query()->where('final_payment_id', $p->id)
                        ->update(['amount' => $new['amount'], 'collected_at' => $new['payment_date']]
                            + ($rateRefreshed ? ['exchange_rate' => $p->exchange_rate] : []));
                }

                // 🔀 2026-10-23 — 감사는 모델 훅(PaymentAudit)이 확정 여부와 상관없이 남긴다. 여기서 또 적으면 이중 기록이다.

                if ($p instanceof FinalPayment) {
                    $this->reconcileSettlementAfterShrink($p->vehicle);
                }
            });

            $this->dispatch('notify', message: __('transfer.msg.payment_edited'), type: 'success');
            $this->closeEditPaymentModal();
        } catch (\DomainException $e) {
            $this->dispatch('notify', message: __('transfer.msg.edit_failed', ['error' => $e->getMessage()]), type: 'error');
        } catch (\Throwable $e) {
            Log::warning('transfers payment edit failed', ['id' => $this->editPaymentId, 'msg' => $e->getMessage()]);
            $this->dispatch('notify', message: __('transfer.msg.edit_failed', ['error' => $e->getMessage()]), type: 'error');
        }
    }

    public function deletePayment(int $id): void
    {
        try {
            $p = $this->editablePayment($id);
            $vehicle = $p->vehicle;

            DB::transaction(function () use ($p, $vehicle) {
                // 삭제 감사는 모델 deleted 훅(PaymentAudit)이 남긴다 — 트랜잭션 안이라 실패하면 같이 되돌려진다(2026-10-23).
                if ($p instanceof FinalPayment) {
                    // 미러 먼저 — RH::deleted 가 짝 FP 를 데려가며 FP::deleting 가드도 정상 발화한다.
                    ReceivableHistory::query()->where('final_payment_id', $p->id)->get()->each->delete();
                    if (FinalPayment::query()->whereKey($p->id)->exists()) {
                        $p->delete();   // 미러가 없던 행
                    }
                    $this->reconcileSettlementAfterShrink($vehicle);
                } else {
                    $p->delete();
                }
            });

            $this->dispatch('notify', message: __('transfer.msg.payment_deleted'), type: 'success');
        } catch (\DomainException $e) {
            $this->dispatch('notify', message: __('transfer.msg.delete_failed', ['error' => $e->getMessage()]), type: 'error');
        } catch (\Throwable $e) {
            Log::warning('transfers payment delete failed', ['id' => $id, 'msg' => $e->getMessage()]);
            $this->dispatch('notify', message: __('transfer.msg.delete_failed', ['error' => $e->getMessage()]), type: 'error');
        }
    }

    /**
     * 판매 잔금을 줄이거나 지워 **미수가 되살아난** 차량의 정산 정리(jin 2026-09-23).
     * 확정 전 정산(pending·calculating)은 완납이 존재 근거라 지운다 — 다시 완납되면 `createSettlementIfComplete`
     * 가 재생성한다(`already_exists` 는 소프트삭제 행을 안 센다). confirmed/paid 는 건드리지 않고 경고만.
     * 🚫 `secondary_status='pending'` 으로 고르지 말 것 — 그건 paid 정산의 「2차 대기」다.
     */
    private function reconcileSettlementAfterShrink(?Vehicle $vehicle): void
    {
        if (! $vehicle instanceof Vehicle) {
            return;
        }
        // 🔀 2026-10-23 — 판정은 Vehicle::reconcileSettlementsAfterUnpaidRevived 단일 출처(차량 패널·채권관리와 같음).
        $r = $vehicle->reconcileSettlementsAfterUnpaidRevived();
        if ($r['removed'] > 0) {
            $this->dispatch('notify', message: __('transfer.msg.settlement_pending_removed', ['count' => $r['removed']]), type: 'warning');
        }
        if ($r['locked'] && (float) $vehicle->fresh()->sale_unpaid_amount > 0) {
            $this->dispatch('notify', message: __('transfer.msg.settlement_locked_warning'), type: 'warning');
        }
    }

    public function openModal(int $id, string $mode = 'confirm'): void
    {
        $transfer = InterVehicleTransfer::find($id);
        if (! $transfer || ! in_array($transfer->status, [
            InterVehicleTransfer::STATUS_APPROVED_AWAITING_FINANCE,
            InterVehicleTransfer::STATUS_VOIDED_AWAITING_FINANCE,
        ], true)) {
            $this->dispatch('notify', message: __('transfer.msg.only_awaiting_transfer'), type: 'warning');

            return;
        }
        if ($transfer->approver_id === auth()->id()) {
            $this->dispatch('notify', message: __('transfer.msg.self_confirm_block'), type: 'warning');

            return;
        }
        // 큐 19-K/L — 거부 모드는 awaiting 2종(정방향/void) 모두 가능.
        if ($mode === 'reject' && ! in_array($transfer->status, [
            InterVehicleTransfer::STATUS_APPROVED_AWAITING_FINANCE,
            InterVehicleTransfer::STATUS_VOIDED_AWAITING_FINANCE,
        ], true)) {
            $this->dispatch('notify', message: __('transfer.msg.reject_only_awaiting'), type: 'warning');

            return;
        }
        $this->modalTransferId = $id;
        $this->decisionMode = in_array($mode, ['confirm', 'reject'], true) ? $mode : 'confirm';
        $this->financeNote = '';
        $this->rejectReason = '';
        $this->showModal = true;
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->modalTransferId = null;
        $this->modalPaymentId = null;
        $this->decisionMode = 'confirm';
        $this->financeNote = '';
        $this->rejectReason = '';
        $this->modalPurchaseFrom = null;
        $this->modalPurchaseBank = null;
        $this->modalPurchaseAccount = null;
        $this->modalPurchaseHolder = null;
        $this->modalPurchaseBankMemo = null;
        $this->modalVehicleData = [];
    }

    /**
     * 신규 매입잔금 대상 차량 (큐 22-C 모달) — **콤보박스용 `{id,name}`** (jin 2026-09-08).
     *
     * 🚫 **`limit(50)` 을 되살리지 말 것.** 종전엔 `<select>` + 최근 50대라, 그보다 오래된 차는
     *    **목록에 아예 없어서 잔금을 넣을 방법이 없었다**(에러도 안 뜬다 — 그냥 안 보인다).
     *    검색이 붙은 지금은 더 위험하다: 사람이 차량번호를 쳐도 안 나오면 「없는 차」로 읽는다.
     * 💡 부담은 없다 — 이 모달은 `showNewPbpModal` 조건부라 **열 때만** 렌더되고, 실어 보내는 건
     *    id·표시문자열 두 개뿐이다(SKILLS §8 #79 의 그 비용은 목록 36칸짜리 얘기다).
     *
     * 정렬 = **매입 미지급이 남은 차가 위로**. 실무에서 고르는 차가 거의 항상 그쪽이다.
     */
    #[Computed]
    public function purchaseEligibleVehicles()
    {
        return \App\Models\Vehicle::query()
            ->where('purchase_price', '>', 0)
            ->whereDoesntHave('settlements', fn ($q) => $q->where('settlement_status', 'paid'))
            ->with('salesman:id,name')
            ->orderByRaw(\App\Models\Vehicle::purchaseUnpaidRawExpr().' > 0 DESC', [now()->toDateString()])
            ->orderByDesc('id')
            ->get(['id', 'vehicle_number', 'nice_reg_vin', 'purchase_from', 'salesman_id'])
            ->map(fn ($v) => (object) [
                'id' => $v->id,
                // 콤보박스는 이 문자열 하나로 검색한다 — 차량번호·차대번호·매입처·담당자를 다 담아야
                // 「매입처로 찾기」가 목록 검색과 같은 감각으로 동작한다.
                'name' => trim($v->vehicle_number
                    .($v->nice_reg_vin ? ' · '.$v->nice_reg_vin : '')
                    .' ('.($v->purchase_from ?: __('transfer.new_pbp_modal.vehicle_unassigned')).')'
                    .($v->salesman?->name ? ' · '.$v->salesman->name : '')),
            ]);
    }

    public function openNewPbpModal(): void
    {
        $this->showNewPbpModal = true;
        $this->newPbpVehicleId = '';
        $this->newPbpAmountStr = '';
        $this->newPbpDate = now()->toDateString();
        $this->newPbpNote = '';
        $this->newPbpImmediateConfirm = false;
        $this->resetPaymentGate();
    }

    public function closeNewPbpModal(): void
    {
        $this->showNewPbpModal = false;
        $this->newPbpVehicleId = '';
        $this->newPbpAmountStr = '';
        $this->newPbpDate = '';
        $this->newPbpNote = '';
        $this->newPbpImmediateConfirm = false;
        $this->resetPaymentGate();
    }

    private function resetPaymentGate(): void
    {
        $this->showPaymentGate = false;
        $this->paymentGateInfo = [];
        $this->paymentGateReason = '';
        $this->paymentGateApproved = false;
    }

    /**
     * 🔒 매입 지급 락 (#2) — 첫 매입 지급(계약금 성격)은 허용, 기존 PBP 1건 이상일 때(2번째~)
     * 그 차 판매 미수율 > 50% 면 게이트. 판매 전(ratio null)은 게이트 안 함.
     */
    private function shouldGatePurchasePayment(\App\Models\Vehicle $vehicle): bool
    {
        if ($vehicle->purchaseBalancePayments()->count() < 1) {
            return false;   // 첫 지급(계약금) — 자유
        }
        $ratio = $vehicle->unpaid_ratio;

        return $ratio !== null && $ratio > \App\Models\Setting::lockThreshold('purchase_payment');
    }

    public function approvePaymentGate(): void
    {
        abort_unless(auth()->user()?->canApproveUnpaidExport(), 403);
        if (trim($this->paymentGateReason) === '') {
            $this->addError('paymentGateReason', __('transfer.pbp_gate.reason_required'));

            return;
        }
        $this->paymentGateApproved = true;
        $this->showPaymentGate = false;
        $this->createNewPbp();   // 재실행 — 게이트 통과 + override 감사
    }

    public function cancelPaymentGate(): void
    {
        $this->showPaymentGate = false;
        $this->paymentGateReason = '';
        $this->paymentGateApproved = false;
    }

    public function createNewPbp(): void
    {
        $this->validate([
            'newPbpVehicleId' => ['required', 'exists:vehicles,id'],
            'newPbpAmountStr' => ['required', 'numeric', 'gt:0'],
            'newPbpDate' => ['required', 'date'],
            'newPbpNote' => ['nullable', 'string', 'max:255'],
        ], [], [
            'newPbpVehicleId' => __('transfer.attr.vehicle'),
            'newPbpAmountStr' => __('transfer.attr.amount'),
            'newPbpDate' => __('transfer.attr.date'),
            'newPbpNote' => __('transfer.attr.memo'),
        ]);

        // 🔒 매입 지급 락 (#2) — 락 ON + 2번째 지급~ + 그 차 판매금 <50% 입금 → 차단, 관리 승인 우회.
        $vehicle = \App\Models\Vehicle::find((int) $this->newPbpVehicleId);
        if (! $this->paymentGateApproved
            && $vehicle
            && \App\Models\Setting::lockEnabled('purchase_payment')
            && $this->shouldGatePurchasePayment($vehicle)) {
            $this->paymentGateInfo = [
                'vehicle' => $vehicle->vehicle_number,
                'ratio' => round(($vehicle->unpaid_ratio ?? 0) * 100, 1),
            ];
            $this->paymentGateReason = '';
            $this->showPaymentGate = true;

            return;   // 차단 — 승인 모달
        }

        try {
            $pbp = PurchaseBalancePayment::create([
                'vehicle_id' => (int) $this->newPbpVehicleId,
                'amount' => (float) str_replace(',', '', $this->newPbpAmountStr),
                'payment_date' => $this->newPbpDate,
                'note' => $this->newPbpNote ?: null,
                'created_by_user_id' => auth()->id(),
            ]);

            // 미수 우회 승인 기록 — 누가 언제 <50% 차량 매입 지급을 승인했나 (감사).
            if ($this->paymentGateApproved && $vehicle) {
                \App\Models\AuditLog::create([
                    'user_id' => auth()->id(),
                    'auditable_type' => \App\Models\Vehicle::class,
                    'auditable_id' => $vehicle->id,
                    'action' => 'purchase_payment_gate_override',
                    'column_name' => 'purchase_balance_payments',
                    'old_value' => '판매 미수율 '.round(($vehicle->unpaid_ratio ?? 0) * 100, 1).'%',
                    'new_value' => '매입 지급 승인: '.$this->paymentGateReason,
                    'ip_address' => request()?->ip(),
                ]);
            }

            if ($this->newPbpImmediateConfirm) {
                app(PaymentConfirmationService::class)
                    ->confirmPurchasePayment($pbp, auth()->user(), __('transfer.msg.pbp_immediate_note'));
                $msg = __('transfer.msg.pbp_added_confirmed');
            } else {
                $msg = __('transfer.msg.pbp_added_draft');
            }

            $this->dispatch('notify', message: $msg, type: 'success');
            $this->closeNewPbpModal();
        } catch (\Throwable $e) {
            $this->dispatch('notify', message: __('transfer.msg.pbp_add_failed', ['error' => $e->getMessage()]), type: 'error');
        }
    }

    public function confirm(): void
    {
        $transfer = InterVehicleTransfer::find($this->modalTransferId);
        if (! $transfer) {
            $this->dispatch('notify', message: __('transfer.msg.transfer_not_found'), type: 'error');
            $this->closeModal();

            return;
        }

        try {
            $service = app(InterVehicleTransferService::class);
            $note = trim($this->financeNote) !== '' ? trim($this->financeNote) : null;

            if (in_array($transfer->kind, InterVehicleTransfer::RETIRED_KINDS, true)) {
                throw new \DomainException('보증금 적용·매입 선지급은 더 이상 지원하지 않습니다.');
            }
            if ($transfer->status === InterVehicleTransfer::STATUS_APPROVED_AWAITING_FINANCE) {
                $service->confirmByFinance($transfer, auth()->user(), $note);
                $msg = __('transfer.msg.transfer_confirmed');
            } elseif ($transfer->status === InterVehicleTransfer::STATUS_VOIDED_AWAITING_FINANCE) {
                $service->confirmVoidByFinance($transfer, auth()->user(), $note);
                $msg = __('transfer.msg.void_confirmed');
            } else {
                throw new \DomainException(__('transfer.msg.not_awaiting'));
            }

            $this->dispatch('notify', message: $msg, type: 'success');
            $this->closeModal();
        } catch (\Throwable $e) {
            $this->dispatch('notify', message: __('transfer.msg.confirm_failed', ['error' => $e->getMessage()]), type: 'error');
            $this->closeModal();
        }
    }

    /**
     * 큐 19-K / 19-L — 재무 거부 (정방향: finance_rejected / void: executed 복귀).
     * status에 따라 rejectByFinance vs rejectVoidByFinance 자동 분기.
     */
    public function reject(): void
    {
        $this->validate(
            ['rejectReason' => ['required', 'string', 'min:5']],
            ['rejectReason.required' => __('transfer.msg.reject_reason_min'), 'rejectReason.min' => __('transfer.msg.reject_reason_min')],
        );

        $transfer = InterVehicleTransfer::find($this->modalTransferId);
        if (! $transfer) {
            $this->dispatch('notify', message: __('transfer.msg.transfer_not_found'), type: 'error');
            $this->closeModal();

            return;
        }

        try {
            $service = app(InterVehicleTransferService::class);
            if ($transfer->status === InterVehicleTransfer::STATUS_APPROVED_AWAITING_FINANCE) {
                $service->rejectByFinance($transfer, auth()->user(), $this->rejectReason);
                $msg = __('transfer.msg.reject_done');
            } elseif ($transfer->status === InterVehicleTransfer::STATUS_VOIDED_AWAITING_FINANCE) {
                $service->rejectVoidByFinance($transfer, auth()->user(), $this->rejectReason);
                $msg = __('transfer.msg.void_reject_done');
            } else {
                throw new \DomainException(__('transfer.msg.not_awaiting_reject'));
            }

            $this->dispatch('notify', message: $msg, type: 'success');
            $this->closeModal();
        } catch (\Throwable $e) {
            $this->dispatch('notify', message: __('transfer.msg.reject_failed', ['error' => $e->getMessage()]), type: 'error');
            $this->closeModal();
        }
    }
}; ?>

{{-- UX #6 (2026-05-20) — wire:poll.30s — 사이드바 뱃지 + 페이지 데이터 30초 자동 갱신. --}}
<div wire:poll.30s>
<div class="flex h-full flex-col gap-4 p-3 md:p-6">

    {{-- 헤더 --}}
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold text-gray-800">{{ __('transfer.title') }}</h2>
            <p class="mt-1 text-xs text-gray-500">
                {{ __('transfer.subtitle') }}
            </p>
        </div>
        <div class="flex items-center gap-3">
            <select wire:model.live="perPage" class="input-filter">
                <option value="10">{{ __('common.per_page', ['count' => 10]) }}</option>
                <option value="30">{{ __('common.per_page', ['count' => 30]) }}</option>
                <option value="50">{{ __('common.per_page', ['count' => 50]) }}</option>
                <option value="100">{{ __('common.per_page', ['count' => 100]) }}</option>
            </select>
        </div>
    </div>

    {{-- 큐 20-C — 유형 탭 (자금 이체 / 매입 잔금 / 판매 잔금) --}}
    <div class="card flex flex-wrap items-center gap-2">
        @foreach([
            'transfer' => [__('transfer.tab.transfer'), $this->awaitingCount],
            'sale_payment' => [__('transfer.tab.sale_payment'), $this->salePaymentAwaitingCount],
            'purchase_payment' => [__('transfer.tab.purchase_payment'), $this->purchasePaymentAwaitingCount],
        ] as $key => [$label, $cnt])
        <button wire:click="$set('tabType', '{{ $key }}')"
                class="rounded-lg px-4 py-2 text-sm font-medium transition
                       {{ $tabType === $key ? 'bg-violet-600 text-white shadow-sm' : 'bg-gray-100 text-gray-600 hover:bg-gray-200' }}">
            {{ $label }}
            @if($cnt > 0)
            <span class="ml-1 rounded-full {{ $tabType === $key ? 'bg-white/30' : 'bg-amber-500' }} px-1.5 text-[10px] font-bold {{ $tabType === $key ? 'text-white' : 'text-white' }}">
                {{ $cnt }}
            </span>
            @endif
        </button>
        @endforeach
    </div>

    {{-- 상태 필터 + 검색 --}}
    <div class="card flex flex-wrap items-center gap-2">
        <div class="flex gap-1 flex-wrap">
            @if($tabType === 'transfer')
                @foreach(['awaiting' => __('transfer.filter.awaiting'), 'executed' => __('transfer.filter.executed_transfer'), 'voided' => __('transfer.filter.voided'), 'finance_rejected' => __('transfer.filter.finance_rejected'), 'all' => __('transfer.filter.all')] as $val => $label)
                <button wire:click="$set('statusFilter', '{{ $val }}')"
                        class="rounded-full px-3 py-1 text-xs font-medium transition
                               {{ $statusFilter === $val ? 'bg-violet-600 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200' }}">
                    {{ $label }}
                    @if($val === 'awaiting' && $this->awaitingCount > 0)
                    <span class="ml-1 rounded-full bg-amber-500 px-1.5 text-[10px] font-bold text-white">{{ $this->awaitingCount }}</span>
                    @endif
                </button>
                @endforeach
            @else
                @foreach(['awaiting' => __('transfer.filter.awaiting'), 'executed' => __('transfer.filter.executed_payment'), 'all' => __('transfer.filter.all')] as $val => $label)
                <button wire:click="$set('statusFilter', '{{ $val }}')"
                        class="rounded-full px-3 py-1 text-xs font-medium transition
                               {{ $statusFilter === $val ? 'bg-violet-600 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200' }}">
                    {{ $label }}
                </button>
                @endforeach
                {{-- 진행상태로 거르기 (jin 2026-10-20) — 차량관리 진행상태 버튼과 같은 판정(매입중·말소완료는 넓은 뜻). --}}
                <select wire:model="stageFilter" class="input-filter text-xs" title="{{ __('transfer.stage.filter_hint') }}">
                    <option value="">{{ __('transfer.stage.all') }}</option>
                    @foreach(['매입중', '매입완료', '말소완료', '판매중', '판매완료', '선적중', '선적완료', '통관중', '통관완료', '거래완료'] as $st)
                    <option value="{{ $st }}">{{ __('domain.progress.'.$st) }}</option>
                    @endforeach
                </select>
            @endif
        </div>

        {{-- 검색 — 차량번호 · 매입처 · 담당자 (jin 2026-09-08).
             🔎 **버튼(또는 Enter)으로만** 돈다 — 타이핑마다 왕복하면 이 화면의 `wire:poll.30s` 와 겹친다.
                다른 검색칸(차량·재고·바이어·정산)과 같은 형태. --}}
        <div class="ml-auto flex items-center gap-2">
            <input type="text" wire:model="search" wire:keydown.enter="searchNow"
                   placeholder="{{ __('transfer.search.placeholder') }}"
                   class="input-base w-full sm:w-64" />
            <button wire:click="searchNow" class="btn-search">{{ __('common.search') }}</button>
            @if($search !== '')
            <button type="button" wire:click="clearSearch"
                    class="whitespace-nowrap rounded-lg bg-gray-100 px-3 py-2 text-xs text-gray-600 hover:bg-gray-200">
                {{ __('transfer.search.clear') }}
            </button>
            @endif
        </div>
    </div>

    {{-- 탭별 합계 (jin 2026-09-08) — 지금 탭·상태·검색으로 걸러진 것 전체의 합. 보이는 페이지가 아니다. --}}
    @php $totals = $this->tabTotals; @endphp
    <div class="card flex flex-wrap items-center gap-x-6 gap-y-2">
        <span class="text-xs font-medium text-gray-500">{{ __('transfer.total.label') }}</span>
        @forelse($totals as $t)
        <span class="flex items-baseline gap-1.5">
            <span class="text-[11px] font-semibold text-gray-400">{{ $t['currency'] }}</span>
            <span class="text-lg font-bold text-gray-900">{{ number_format($t['total'], $t['currency'] === 'KRW' ? 0 : 2) }}</span>
            <span class="text-xs text-gray-400">({{ __('transfer.total.count', ['n' => number_format($t['count'])]) }})</span>
        </span>
        @empty
        <span class="text-sm text-gray-400">{{ __('transfer.total.empty') }}</span>
        @endforelse
    </div>

    {{-- ☑️ 선택 합계 (jin 2026-10-20) — 판매·매입 잔금 탭에서 체크한 줄만. 위 합계(필터 전체)와 따로 보인다. --}}
    @if($tabType !== 'transfer' && count($selectedPaymentIds) > 0)
    @php $sel = $this->selectedTotals; @endphp
    <div class="card flex flex-wrap items-center gap-x-6 gap-y-2 border-violet-200 bg-violet-50/60" data-selected-totals>
        <span class="text-xs font-medium text-violet-700">{{ __('transfer.selected.label', ['n' => number_format($sel['count']), 'v' => number_format($sel['vehicles'])]) }}</span>
        @foreach($sel['rows'] as $t)
        <span class="flex items-baseline gap-1.5">
            <span class="text-[11px] font-semibold text-violet-400">{{ $t['currency'] }}</span>
            <span class="text-lg font-bold text-violet-900">{{ number_format($t['total'], $t['currency'] === 'KRW' ? 0 : 2) }}</span>
        </span>
        @endforeach
        <button type="button" wire:click="clearSelection" class="ml-auto rounded-lg bg-white px-3 py-1.5 text-xs text-violet-700 hover:bg-violet-100">{{ __('transfer.selected.clear') }}</button>
    </div>
    @endif

    @if($tabType === 'transfer')
    {{-- 데스크탑 테이블 --}}
    <div class="hidden sm:block overflow-x-auto">
        <table class="w-full text-sm border-separate border-spacing-0">
            <thead>
                <tr class="border-b border-gray-200 text-left text-xs text-gray-500">
                    <th class="pb-2 pr-4 font-medium">{{ __('transfer.col.type') }}</th>
                    <th class="pb-2 pr-4 font-medium">{{ __('transfer.col.route') }}</th>
                    <th class="pb-2 pr-4 font-medium">{{ __('transfer.col.buyer') }}</th>
                    <th class="pb-2 pr-4 font-medium text-right">{{ $this->sortTh('amount', __('transfer.col.amount'), 'right') }}</th>
                    <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('status', __('transfer.col.status')) }}</th>
                    <th class="pb-2 pr-4 font-medium">{{ __('transfer.col.approver') }}</th>
                    <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('elapsed', __('transfer.col.elapsed')) }}</th>
                    <th class="pb-2 font-medium text-right">{{ __('transfer.col.action') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($this->transfers as $t)
                @php
                    $isVoid = in_array($t->status, [InterVehicleTransfer::STATUS_VOIDED_AWAITING_FINANCE, InterVehicleTransfer::STATUS_VOIDED], true);
                    $isAwaiting = in_array($t->status, [InterVehicleTransfer::STATUS_APPROVED_AWAITING_FINANCE, InterVehicleTransfer::STATUS_VOIDED_AWAITING_FINANCE], true);
                    $selfConfirm = $t->approver_id === auth()->id();
                    $decisionRef = $t->updated_at ?? $t->created_at;
                @endphp
                <tr class="border-b border-gray-100 hover:bg-gray-50">
                    <td class="py-3 pr-4">
                        @if($isVoid)
                        <span class="text-[11px] font-semibold text-red-600">{{ __('transfer.type_void') }}</span>
                        @else
                        <span class="text-[11px] font-semibold text-violet-600">{{ __('transfer.type_transfer') }}</span>
                        @endif
                    </td>
                    <td class="py-3 pr-4 text-xs">
                        <div class="space-y-0.5">
                            <div>
                                <span class="text-gray-400">{{ __('transfer.col.source') }}</span>
                                <span class="font-mono text-gray-800">{{ $t->sourceVehicle?->vehicle_number ?? '#'.$t->source_vehicle_id }}</span>
                                @if($t->sourceVehicle?->nice_reg_vin)
                                    <span class="font-mono text-[10px] text-gray-400">{{ $t->sourceVehicle->nice_reg_vin }}</span>
                                @endif
                            </div>
                            <div>
                                <span class="text-gray-400">{{ __('transfer.col.target') }}</span>
                                <span class="font-mono text-gray-800">{{ $t->targetVehicle?->vehicle_number ?? '#'.$t->target_vehicle_id }}</span>
                                @if($t->targetVehicle?->nice_reg_vin)
                                    <span class="font-mono text-[10px] text-gray-400">{{ $t->targetVehicle->nice_reg_vin }}</span>
                                @endif
                            </div>
                        </div>
                    </td>
                    <td class="py-3 pr-4 text-gray-700 text-xs">{{ $t->buyer?->name ?? '#'.$t->buyer_id }}</td>
                    <td class="py-3 pr-4 text-right font-semibold {{ $isVoid ? 'text-red-600' : 'text-violet-700' }}">
                        {{ number_format($t->amount, 0) }} {{ $t->currency }}
                    </td>
                    <td class="py-3 pr-4">
                        <span class="badge {{ $t->status_badge }}">{{ __('transfer.status.'.$t->status) }}</span>
                    </td>
                    <td class="py-3 pr-4 text-xs text-gray-600">
                        {{ $t->approver?->name ?? '-' }}
                    </td>
                    <td class="py-3 pr-4 text-xs text-gray-500">
                        @if($isAwaiting)
                            {{ $decisionRef?->diffForHumans() }}
                        @elseif($t->status === InterVehicleTransfer::STATUS_EXECUTED)
                            {{ $t->confirmed_at?->format('Y-m-d H:i') ?? $t->executed_at?->format('Y-m-d H:i') }}
                        @else
                            {{ $t->voided_at?->format('Y-m-d H:i') }}
                        @endif
                    </td>
                    <td class="py-3 text-right">
                        @if($isAwaiting)
                            @if($selfConfirm)
                            <button type="button" disabled
                                    title="{{ __('transfer.sod_block_title') }}"
                                    class="rounded bg-gray-200 px-2.5 py-1 text-xs font-medium text-gray-400 cursor-not-allowed">
                                {{ __('transfer.sod_block') }}
                            </button>
                            @else
                            <div class="flex justify-end gap-1">
                                <button wire:click="openModal({{ $t->id }}, 'confirm')"
                                        class="rounded bg-emerald-500 px-2.5 py-1 text-xs font-medium text-white hover:bg-emerald-600">
                                    {{ __('transfer.process_done') }}
                                </button>
                                {{-- 큐 19-K/L — awaiting 2종 모두 거부 가능 (정방향: 송금 불가 / void: 환불 불가) --}}
                                @if(in_array($t->status, [InterVehicleTransfer::STATUS_APPROVED_AWAITING_FINANCE, InterVehicleTransfer::STATUS_VOIDED_AWAITING_FINANCE], true))
                                <button wire:click="openModal({{ $t->id }}, 'reject')"
                                        title="{{ $t->status === InterVehicleTransfer::STATUS_VOIDED_AWAITING_FINANCE ? __('transfer.reject_void_title') : __('transfer.reject_normal_title') }}"
                                        class="rounded bg-red-500 px-2.5 py-1 text-xs font-medium text-white hover:bg-red-600">
                                    {{ __('transfer.reject') }}
                                </button>
                                @endif
                            </div>
                            @endif
                        @elseif($t->status === InterVehicleTransfer::STATUS_FINANCE_REJECTED)
                            <span class="text-xs text-red-600">
                                {{ __('transfer.rejected_by', ['name' => $t->financeRejecter?->name ?? __('transfer.finance_fallback')]) }}
                            </span>
                        @else
                            <span class="text-xs text-gray-400">
                                @if($t->confirmed_by_user_id)
                                {{ __('transfer.confirmed_by', ['name' => $t->financeConfirmer?->name ?? __('transfer.finance_fallback')]) }}
                                @else
                                {{ __('transfer.processed') }}
                                @endif
                            </span>
                        @endif
                    </td>
                </tr>
                @empty
                <tr><td colspan="8" class="py-12 text-center text-sm text-gray-400">{{ __('transfer.empty_transfer') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- 모바일 카드 --}}
    <div class="block sm:hidden space-y-2">
        @forelse($this->transfers as $t)
        @php
            $isVoid = in_array($t->status, [InterVehicleTransfer::STATUS_VOIDED_AWAITING_FINANCE, InterVehicleTransfer::STATUS_VOIDED], true);
            $isAwaiting = in_array($t->status, [InterVehicleTransfer::STATUS_APPROVED_AWAITING_FINANCE, InterVehicleTransfer::STATUS_VOIDED_AWAITING_FINANCE], true);
            $selfConfirm = $t->approver_id === auth()->id();
        @endphp
        <div class="card-tight">
            <div class="flex items-center justify-between">
                <div class="font-medium text-gray-800">
                    @if($isVoid)
                    <span class="text-red-600">{{ __('transfer.type_void') }}</span>
                    @else
                    <span class="text-violet-600">{{ __('transfer.type_transfer') }}</span>
                    @endif
                    · <span class="font-mono text-xs">{{ $t->sourceVehicle?->vehicle_number ?? '#'.$t->source_vehicle_id }}</span>
                    →
                    <span class="font-mono text-xs">{{ $t->targetVehicle?->vehicle_number ?? '#'.$t->target_vehicle_id }}</span>
                </div>
                <span class="badge {{ $t->status_badge }}">{{ __('transfer.status.'.$t->status) }}</span>
            </div>
            <div class="mt-1 text-xs text-gray-600">
                {{ $t->buyer?->name ?? '#'.$t->buyer_id }} · {{ __('transfer.col.approver') }} {{ $t->approver?->name ?? '-' }}
            </div>
            {{-- 차대번호 — 좁은 화면이라 출발→도착 줄에 붙이면 넘쳐서 별도 줄로 뺀다(jin 2026-08-05). --}}
            @if($t->sourceVehicle?->nice_reg_vin || $t->targetVehicle?->nice_reg_vin)
            <div class="mt-0.5 break-all font-mono text-[10px] text-gray-400">
                {{ $t->sourceVehicle?->nice_reg_vin ?? '-' }} → {{ $t->targetVehicle?->nice_reg_vin ?? '-' }}
            </div>
            @endif
            <div class="mt-1 text-sm font-semibold {{ $isVoid ? 'text-red-600' : 'text-violet-700' }}">
                {{ number_format($t->amount, 0) }} {{ $t->currency }}
            </div>
            @if($isAwaiting)
            <div class="mt-2 flex flex-col gap-1">
                @if($selfConfirm)
                <button disabled class="w-full rounded bg-gray-200 px-3 py-1.5 text-xs font-medium text-gray-400 cursor-not-allowed">
                    {{ __('transfer.sod_block_mobile') }}
                </button>
                @else
                <button wire:click="openModal({{ $t->id }}, 'confirm')"
                        class="w-full rounded bg-emerald-500 px-3 py-1.5 text-xs font-medium text-white">
                    {{ __('transfer.process_done') }}
                </button>
                @if(in_array($t->status, [InterVehicleTransfer::STATUS_APPROVED_AWAITING_FINANCE, InterVehicleTransfer::STATUS_VOIDED_AWAITING_FINANCE], true))
                <button wire:click="openModal({{ $t->id }}, 'reject')"
                        class="w-full rounded bg-red-500 px-3 py-1.5 text-xs font-medium text-white">
                    {{ $t->status === InterVehicleTransfer::STATUS_VOIDED_AWAITING_FINANCE ? __('transfer.reject_void_mobile') : __('transfer.reject_normal_mobile') }}
                </button>
                @endif
                @endif
            </div>
            @endif
        </div>
        @empty
        <div class="py-12 text-center text-sm text-gray-400">{{ __('transfer.empty_transfer') }}</div>
        @endforelse
    </div>

    <div>{{ $this->transfers->links() }}</div>
    @endif

    @if($tabType === 'sale_payment' || $tabType === 'purchase_payment')
    @php
        $isSale = $tabType === 'sale_payment';
        $payments = $isSale ? $this->salePayments : $this->purchasePayments;
    @endphp

    {{-- 큐 22-C 핵심 (2026-05-20) — 매입 잔금 탭: 재무가 신규 row 직접 추가 (Spec-E 입력+확정 통합). --}}
    @if($tabType === 'purchase_payment')
    <div class="card flex flex-wrap items-center justify-between gap-2">
        <div class="text-xs text-gray-600">
            {{ __('transfer.new_pbp_hint') }}
        </div>
        <button wire:click="openNewPbpModal"
                class="rounded bg-emerald-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-emerald-700">
            {{ __('transfer.new_pbp_btn') }}
        </button>
    </div>
    @endif

    {{-- 데스크탑 테이블 (판매·매입 잔금 공용) --}}
    <div class="hidden sm:block overflow-x-auto">
        <table class="w-full text-sm border-separate border-spacing-0">
            <thead>
                @php
                    $pageIds = $payments->pluck('id')->map(fn ($i) => (string) $i)->all();
                    $pageAll = $pageIds !== [] && array_diff($pageIds, $selectedPaymentIds) === [];
                    $stageBadge = fn (?string $st) => match (true) {
                        in_array($st, ['매입중', '매입완료', '말소완료'], true) => 'badge-blue',
                        in_array($st, ['판매중', '판매완료'], true) => 'badge-purple',
                        in_array($st, ['선적중', '선적완료'], true) => 'badge-amber',
                        in_array($st, ['통관중', '통관완료'], true) => 'badge-green',
                        default => 'badge-gray',
                    };
                @endphp
                <tr class="border-b border-gray-200 text-left text-xs text-gray-500">
                    <th class="w-8 pb-2 pr-2"><input type="checkbox" class="rounded" @checked($pageAll) wire:click="togglePageSelection(@js($pageIds))" title="{{ __('transfer.selected.page_hint') }}" /></th>
                    <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('vehicle', __('transfer.col.vehicle')) }}</th>
                    <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('progress', __('transfer.col.progress')) }}</th>
                    <th class="pb-2 pr-4 font-medium">{{ $isSale ? __('transfer.col.buyer') : __('transfer.col.buyer_or_purchase') }}</th>
                    <th class="pb-2 pr-4 font-medium text-right">{{ $this->sortTh('amount', __('transfer.col.amount'), 'right') }}</th>
                    <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('payment_date', $isSale ? __('transfer.col.date_sale') : __('transfer.col.date_purchase')) }}</th>
                    <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('memo', __('transfer.col.memo')) }}</th>
                    <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('status', __('transfer.col.status')) }}</th>
                    <th class="pb-2 font-medium text-right">{{ __('transfer.col.action') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($payments as $p)
                @php $isAwaiting = $p->confirmed_at === null; $st = $p->vehicle?->progress_status_cache; @endphp
                <tr class="border-b border-gray-100 hover:bg-gray-50 {{ in_array((string) $p->id, $selectedPaymentIds, true) ? 'bg-violet-50/60' : '' }}">
                    <td class="py-3 pr-2"><input type="checkbox" class="rounded" wire:model.live="selectedPaymentIds" value="{{ $p->id }}" /></td>
                    <td class="py-3 pr-4 font-mono text-xs text-gray-800">
                        <div>{{ $p->vehicle?->vehicle_number ?? '#'.$p->vehicle_id }}</div>
                        {{-- 차대번호(VIN) — 번호판은 재발급으로 바뀌므로 재무가 지급 대상을 확정할 때 실제 식별키(jin 2026-08-05) --}}
                        @if($p->vehicle?->nice_reg_vin)
                            <div class="text-[10px] font-normal text-gray-400">{{ $p->vehicle->nice_reg_vin }}</div>
                        @endif
                    </td>
                    <td class="py-3 pr-4">
                        @if($st)<span class="badge {{ $stageBadge($st) }}" title="{{ __('domain.progress_hint.'.$st) }}">{{ __('domain.progress.'.$st) }}</span>@else<span class="text-xs text-gray-400">-</span>@endif
                    </td>
                    <td class="py-3 pr-4 text-xs text-gray-700">
                        @if($isSale)
                            {{ $p->vehicle?->buyer?->name ?? '-' }}
                        @else
                            <div>{{ $p->vehicle?->purchase_from ?? '-' }}</div>
                            <div class="text-[10px] text-gray-500">{{ $p->vehicle?->salesman?->name ?? '-' }}</div>
                        @endif
                    </td>
                    <td class="py-3 pr-4 text-right font-semibold text-violet-700">
                        {{-- 🔀 2026-11-14 — 판매 잔금은 차량 통화다(구: 늘 「원」 → USD 2,000 이 「2,000 원」). 원화만 「원」. --}}
                        @php $rowCur = $isSale ? ($p->vehicle?->currency ?: 'KRW') : 'KRW'; $rowAmt = (float) $p->amount; $rowAmtTxt = number_format($rowAmt, fmod($rowAmt, 1) != 0.0 ? 2 : 0); @endphp
                        @if($rowCur === 'KRW')
                        {{ $rowAmtTxt }} <span class="text-[10px] text-gray-500">{{ __('transfer.unit_won') }}</span>
                        @else
                        <span class="text-[10px] text-gray-500">{{ $rowCur }}</span> {{ $rowAmtTxt }}
                        @endif
                    </td>
                    <td class="py-3 pr-4 text-xs text-gray-600">{{ $p->payment_date?->format('Y-m-d') ?? '-' }}</td>
                    <td class="py-3 pr-4 text-xs text-gray-500 max-w-xs truncate" title="{{ $p->note ?? '' }}">{{ $p->note ?? '' }}</td>
                    <td class="py-3 pr-4">
                        @if($isAwaiting)
                        <span class="badge badge-amber">{{ __('transfer.pending') }}</span>
                        @else
                        <span class="badge badge-green">{{ __('transfer.confirmed') }}</span>
                        <div class="mt-0.5 text-[10px] text-gray-500">
                            {{ $p->financeConfirmer?->name ?? __('transfer.finance_fallback') }} · {{ $p->confirmed_at?->format('Y-m-d H:i') }}
                        </div>
                        @endif
                    </td>
                    <td class="py-3 text-right">
                        @php $canEditRow = $p->transfer_id === null && ! in_array((int) $p->vehicle_id, $this->closedSettlementVehicleIds, true); @endphp
                        <div class="flex flex-wrap items-center justify-end gap-1">
                        @if($isAwaiting)
                        <button wire:click="openPaymentModal({{ $p->id }})"
                                class="rounded bg-emerald-500 px-2.5 py-1 text-xs font-medium text-white hover:bg-emerald-600">
                            {{ __('transfer.process_done') }}
                        </button>
                        @else
                        <span class="text-xs text-gray-400">{{ __('transfer.processed') }}</span>
                        @endif
                        @if($canEditRow)
                        <button wire:click="openEditPaymentModal({{ $p->id }})" type="button"
                                class="rounded border border-gray-300 px-2 py-1 text-xs text-gray-600 hover:bg-gray-50">{{ __('transfer.edit_btn') }}</button>
                        <button wire:click="deletePayment({{ $p->id }})" type="button"
                                wire:confirm="{{ __('transfer.delete_confirm', ['amount' => number_format((float) $p->amount, 0)]) }}"
                                class="rounded border border-red-200 px-2 py-1 text-xs text-red-600 hover:bg-red-50">{{ __('transfer.delete_btn') }}</button>
                        @endif
                        </div>
                    </td>
                </tr>
                @empty
                <tr><td colspan="9" class="py-12 text-center text-sm text-gray-400">{{ __('transfer.empty_payment') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- 모바일 카드 (판매·매입 잔금 공용) --}}
    <div class="block sm:hidden space-y-2">
        @forelse($payments as $p)
        @php $isAwaiting = $p->confirmed_at === null; $st = $p->vehicle?->progress_status_cache; @endphp
        <div class="card-tight {{ in_array((string) $p->id, $selectedPaymentIds, true) ? 'ring-1 ring-violet-300' : '' }}">
            <div class="flex items-center justify-between">
                <label class="flex items-center gap-2 font-mono text-xs text-gray-800">
                    <input type="checkbox" class="rounded" wire:model.live="selectedPaymentIds" value="{{ $p->id }}" />
                    {{ $p->vehicle?->vehicle_number ?? '#'.$p->vehicle_id }}
                    @if($p->vehicle?->nice_reg_vin)
                        <span class="ml-1 text-[10px] font-normal text-gray-400">{{ $p->vehicle->nice_reg_vin }}</span>
                    @endif
                </label>
                <span class="badge {{ $isAwaiting ? 'badge-amber' : 'badge-green' }}">{{ $isAwaiting ? __('transfer.pending') : __('transfer.confirmed') }}</span>
            </div>
            <div class="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-gray-600">
                @if($st)<span class="badge {{ $stageBadge($st) }}">{{ __('domain.progress.'.$st) }}</span>@endif
                @if($isSale)
                    {{ $p->vehicle?->buyer?->name ?? '-' }}
                @else
                    {{ $p->vehicle?->purchase_from ?? '-' }} · {{ $p->vehicle?->salesman?->name ?? '-' }}
                @endif
            </div>
            <div class="mt-1 text-sm font-semibold text-violet-700">
                @php $rowCur = $isSale ? ($p->vehicle?->currency ?: 'KRW') : 'KRW'; $rowAmt = (float) $p->amount; $rowAmtTxt = number_format($rowAmt, fmod($rowAmt, 1) != 0.0 ? 2 : 0); @endphp
                {{ $rowCur === 'KRW' ? $rowAmtTxt.' '.__('transfer.unit_won') : $rowCur.' '.$rowAmtTxt }}
                <span class="ml-2 text-[10px] text-gray-500">{{ $p->payment_date?->format('Y-m-d') ?? '-' }}</span>
            </div>
            @if($p->note)
            <div class="mt-1 text-[11px] text-gray-500">{{ $p->note }}</div>
            @endif
            @if($isAwaiting)
            <button wire:click="openPaymentModal({{ $p->id }})"
                    class="mt-2 w-full rounded bg-emerald-500 px-3 py-1.5 text-xs font-medium text-white">
                {{ __('transfer.process_done') }}
            </button>
            @else
            <div class="mt-1 text-[10px] text-gray-500">
                {{ $p->financeConfirmer?->name ?? __('transfer.finance_fallback') }} · {{ $p->confirmed_at?->format('Y-m-d H:i') }}
            </div>
            @endif
            @if($p->transfer_id === null && ! in_array((int) $p->vehicle_id, $this->closedSettlementVehicleIds, true))
            <div class="mt-2 flex gap-2">
                <button wire:click="openEditPaymentModal({{ $p->id }})" type="button"
                        class="flex-1 rounded border border-gray-300 px-3 py-2 text-xs text-gray-600">{{ __('transfer.edit_btn') }}</button>
                <button wire:click="deletePayment({{ $p->id }})" type="button"
                        wire:confirm="{{ __('transfer.delete_confirm', ['amount' => number_format((float) $p->amount, 0)]) }}"
                        class="flex-1 rounded border border-red-200 px-3 py-2 text-xs text-red-600">{{ __('transfer.delete_btn') }}</button>
            </div>
            @endif
        </div>
        @empty
        <div class="py-12 text-center text-sm text-gray-400">{{ __('transfer.empty_payment') }}</div>
        @endforelse
    </div>

    <div>{{ $payments->links() }}</div>
    @endif

</div>

{{-- 재무 확정 / 거부 모달 (큐 19-K — decisionMode 분기) --}}
@if($showModal)
<div class="fixed inset-0 z-[60] flex items-center justify-center bg-black/50 p-3"
     wire:click.self="closeModal">
    <div class="card max-w-md mx-4 shadow-2xl max-h-[90vh] overflow-y-auto">
        @if($decisionMode === 'reject')
        @php
            $modalTransfer = $modalTransferId ? \App\Models\InterVehicleTransfer::find($modalTransferId) : null;
            $isVoidReject = $modalTransfer?->status === \App\Models\InterVehicleTransfer::STATUS_VOIDED_AWAITING_FINANCE;
        @endphp
        <h3 class="text-base font-semibold text-red-700">{{ $isVoidReject ? __('transfer.reject_modal.title_void') : __('transfer.reject_modal.title_normal') }}</h3>
        <p class="mt-2 text-sm text-gray-600">
            @if($isVoidReject)
            {{ __('transfer.reject_modal.desc_void_1') }}
            <strong>{{ __('transfer.reject_modal.desc_void_strong') }}</strong>{{ __('transfer.reject_modal.desc_void_2') }}
            @else
            {{ __('transfer.reject_modal.desc_normal_1') }}
            <strong>{{ __('transfer.reject_modal.desc_normal_strong') }}</strong>
            {{ __('transfer.reject_modal.desc_normal_2') }}
            @endif
        </p>
        <div class="mt-3">
            <label class="block text-xs text-gray-500 mb-1">{{ __('transfer.reject_modal.reason_label') }}</label>
            <textarea wire:model="rejectReason" rows="3"
                      class="input-base"
                      placeholder="{{ __('transfer.reject_modal.reason_ph') }}"></textarea>
            @error('rejectReason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
        </div>
        <div class="mt-5 flex justify-end gap-2">
            <button wire:click="closeModal"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('common.cancel') }}</button>
            <button wire:click="reject"
                    wire:loading.attr="disabled"
                    class="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700">
                {{ __('transfer.reject_modal.submit') }}
            </button>
        </div>
        @else
        @php
            // 큐 20-C — tabType별 confirm 액션 분기
            $confirmAction = $tabType === 'transfer' ? 'confirm' : 'confirmPayment';
            $confirmTitle = match($tabType) {
                'sale_payment' => __('transfer.confirm_modal.title_sale'),
                'purchase_payment' => __('transfer.confirm_modal.title_purchase'),
                default => __('transfer.confirm_modal.title_default'),
            };
            $confirmDesc = match($tabType) {
                'sale_payment' => __('transfer.confirm_modal.desc_sale'),
                'purchase_payment' => __('transfer.confirm_modal.desc_purchase'),
                default => __('transfer.confirm_modal.desc_default'),
            };
        @endphp
        <h3 class="text-base font-semibold text-gray-900">{{ $confirmTitle }}</h3>
        <p class="mt-2 text-sm text-gray-600">{{ $confirmDesc }}</p>

        {{-- 22-A-2 — 매입 잔금: 매입처 송금 정보 자동 표시 (사용자 안건 2) --}}
        @if($tabType === 'purchase_payment' && ($modalPurchaseFrom || $modalPurchaseBank || $modalPurchaseAccount))
        <div class="mt-3 rounded-lg border border-blue-200 bg-blue-50 p-3 text-xs">
            <div class="mb-1 font-medium text-blue-900">{{ __('transfer.confirm_modal.remit_title') }}</div>
            <dl class="grid grid-cols-[80px_1fr] gap-y-1 text-gray-700">
                <dt class="text-gray-500">{{ __('transfer.confirm_modal.remit_from') }}</dt><dd>{{ $modalPurchaseFrom ?: '-' }}</dd>
                <dt class="text-gray-500">{{ __('transfer.confirm_modal.remit_bank') }}</dt><dd>{{ $modalPurchaseBank ?: '-' }}</dd>
                <dt class="text-gray-500">{{ __('transfer.confirm_modal.remit_account') }}</dt><dd class="font-mono">{{ $modalPurchaseAccount ?: '-' }}</dd>
                <dt class="text-gray-500">{{ __('transfer.confirm_modal.remit_holder') }}</dt><dd>{{ $modalPurchaseHolder ?: '-' }}</dd>
                @if($modalPurchaseBankMemo)
                <dt class="text-gray-500">{{ __('transfer.confirm_modal.remit_memo') }}</dt><dd class="text-gray-600">{{ $modalPurchaseBankMemo }}</dd>
                @endif
            </dl>
        </div>
        @endif

        {{-- 2026-05-21 사용자 피드백 — 매입 잔금: 매입가/매도비/총금액 표시 --}}
        @if($tabType === 'purchase_payment' && ! empty($modalVehicleData))
        <div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs">
            <div class="mb-1 font-medium text-amber-900">{{ __('transfer.confirm_modal.purchase_amount_title') }}</div>
            <dl class="grid grid-cols-[80px_1fr] gap-y-1 text-gray-700">
                <dt class="text-gray-500">{{ __('transfer.confirm_modal.purchase_price') }}</dt><dd class="text-right">₩{{ number_format($modalVehicleData['purchase_price'] ?? 0) }}</dd>
                <dt class="text-gray-500">{{ __('transfer.confirm_modal.selling_fee') }}</dt><dd class="text-right">₩{{ number_format($modalVehicleData['selling_fee'] ?? 0) }}</dd>
                <dt class="text-gray-500 font-medium border-t border-amber-200 pt-1">{{ __('transfer.confirm_modal.purchase_total') }}</dt>
                <dd class="text-right font-bold text-amber-900 border-t border-amber-200 pt-1">₩{{ number_format($modalVehicleData['purchase_total'] ?? 0) }}</dd>
            </dl>
        </div>
        @endif

        {{-- 2026-05-21 사용자 피드백 — 판매 잔금: 판매가/커미션 등 표시 --}}
        @if($tabType === 'sale_payment' && ! empty($modalVehicleData))
        <div class="mt-3 rounded-lg border border-purple-200 bg-purple-50 p-3 text-xs">
            <div class="mb-1 font-medium text-purple-900">{{ __('transfer.confirm_modal.sale_amount_title') }} {{ $modalVehicleData['buyer_name'] ? '('.__('transfer.confirm_modal.sale_buyer').': '.$modalVehicleData['buyer_name'].')' : '' }}</div>
            @php $curr = $modalVehicleData['currency'] ?? 'KRW'; $sym = $curr === 'KRW' ? '₩' : ''; @endphp
            <dl class="grid grid-cols-[100px_1fr] gap-y-1 text-gray-700">
                <dt class="text-gray-500">{{ __('transfer.confirm_modal.sale_price') }}</dt><dd class="text-right">{{ $sym }}{{ number_format($modalVehicleData['sale_price'] ?? 0) }} {{ $curr !== 'KRW' ? $curr : '' }}</dd>
                @if(($modalVehicleData['commission'] ?? 0) > 0)
                <dt class="text-gray-500">{{ __('transfer.confirm_modal.commission') }}</dt><dd class="text-right">{{ $sym }}{{ number_format($modalVehicleData['commission']) }} {{ $curr !== 'KRW' ? $curr : '' }}</dd>
                @endif
                @if(($modalVehicleData['auto_loading'] ?? 0) > 0)
                <dt class="text-gray-500">{{ __('transfer.confirm_modal.auto_loading') }}</dt><dd class="text-right">{{ $sym }}{{ number_format($modalVehicleData['auto_loading']) }} {{ $curr !== 'KRW' ? $curr : '' }}</dd>
                @endif
                @if(($modalVehicleData['tax_dc'] ?? 0) > 0)
                <dt class="text-gray-500">{{ __('transfer.confirm_modal.tax_dc') }}</dt><dd class="text-right text-red-500">{{ $sym }}{{ number_format($modalVehicleData['tax_dc']) }} {{ $curr !== 'KRW' ? $curr : '' }}</dd>
                @endif
                @if(($modalVehicleData['transport_fee'] ?? 0) > 0)
                <dt class="text-gray-500">{{ __('transfer.confirm_modal.transport_fee') }}</dt><dd class="text-right">{{ $sym }}{{ number_format($modalVehicleData['transport_fee']) }} {{ $curr !== 'KRW' ? $curr : '' }}</dd>
                @endif
                <dt class="text-gray-500 font-medium border-t border-purple-200 pt-1">{{ __('transfer.confirm_modal.sale_total') }}</dt>
                <dd class="text-right font-bold text-purple-900 border-t border-purple-200 pt-1">{{ $sym }}{{ number_format($modalVehicleData['sale_total'] ?? 0) }} {{ $curr !== 'KRW' ? $curr : '' }}</dd>
            </dl>
        </div>
        @endif

        <div class="mt-3">
            <label class="block text-xs text-gray-500 mb-1">{{ __('transfer.confirm_modal.note_label') }}</label>
            <textarea wire:model="financeNote" rows="3"
                      class="input-base"
                      placeholder="{{ __('transfer.confirm_modal.note_ph') }}"></textarea>
        </div>
        <div class="mt-5 flex justify-end gap-2">
            <button wire:click="closeModal"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('common.cancel') }}</button>
            <button wire:click="{{ $confirmAction }}"
                    wire:loading.attr="disabled"
                    class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-700">
                {{ __('transfer.process_done') }}
            </button>
        </div>
        @endif
    </div>
</div>
@endif

{{-- 큐 22-C 핵심 (2026-05-20) — 매입 잔금 신규 row 입력+확정 통합 모달. --}}
@if($showNewPbpModal)
<div class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 p-3"
     wire:click.self="closeNewPbpModal"
     wire:key="new-pbp-modal">
    <div class="card max-w-md mx-4 shadow-2xl max-h-[90vh] overflow-y-auto" @click.stop>
        <h3 class="text-base font-semibold text-gray-900">{{ __('transfer.new_pbp_modal.title') }}</h3>
        <p class="mt-1 text-xs text-gray-500">{{ __('transfer.new_pbp_modal.subtitle') }}</p>

        <div class="mt-3 space-y-3">
            <div>
                <label class="block text-xs text-gray-500 mb-1">{{ __('transfer.new_pbp_modal.vehicle_label') }}</label>
                {{-- 차량관리·재고관리와 같은 콤보박스 (jin 2026-09-08) — 타이핑으로 차량번호·매입처·담당자 검색.
                     wire:key 를 선택값에 묶어야 저장·초기화 뒤 Alpine 상태가 다시 잡힌다(컴포넌트 주석 참조). --}}
                <x-erp.combobox model="newPbpVehicleId"
                                :options="$this->purchaseEligibleVehicles"
                                :selected="$newPbpVehicleId"
                                :placeholder="__('transfer.new_pbp_modal.vehicle_select')"
                                wire:key="new-pbp-vehicle-{{ $newPbpVehicleId }}" />
                @error('newPbpVehicleId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label class="block text-xs text-gray-500 mb-1">{{ __('transfer.new_pbp_modal.amount_label') }}</label>
                <input wire:model="newPbpAmountStr" type="text" class="input-base" placeholder="0" />
                @error('newPbpAmountStr') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label class="block text-xs text-gray-500 mb-1">{{ __('transfer.new_pbp_modal.date_label') }}</label>
                <input wire:model="newPbpDate" type="date" class="input-base" />
                @error('newPbpDate') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label class="block text-xs text-gray-500 mb-1">{{ __('transfer.new_pbp_modal.memo_label') }}</label>
                <textarea wire:model="newPbpNote" rows="2" class="input-base"
                          placeholder="{{ __('transfer.new_pbp_modal.memo_ph') }}"></textarea>
            </div>

            <label class="flex items-center gap-2 text-xs text-gray-700 cursor-pointer">
                <input wire:model="newPbpImmediateConfirm" type="checkbox" class="rounded" />
                <span>{{ __('transfer.new_pbp_modal.immediate') }}</span>
            </label>
        </div>

        <div class="mt-5 flex justify-end gap-2">
            <button wire:click="closeNewPbpModal" type="button"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('common.cancel') }}</button>
            <button wire:click="createNewPbp" wire:loading.attr="disabled" wire:target="createNewPbp"
                    class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-700">
                <span wire:loading.remove wire:target="createNewPbp">{{ __('transfer.new_pbp_modal.submit') }}</span>
                <span wire:loading wire:target="createNewPbp">{{ __('transfer.new_pbp_modal.processing') }}</span>
            </button>
        </div>
    </div>
</div>
@endif

{{-- 잔금 수정 모달 (jin 2026-09-22) — 금액·지급일·메모. 대상 판정은 서버 editablePayment(). --}}
@if($showEditPaymentModal)
<div class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 p-3"
     wire:click.self="closeEditPaymentModal"
     wire:key="edit-payment-modal-{{ $editPaymentId }}">
    <div class="card max-w-md mx-4 shadow-2xl max-h-[90vh] overflow-y-auto" @click.stop>
        <h3 class="text-base font-semibold text-gray-900">{{ $tabType === 'sale_payment' ? __('transfer.edit_modal.title_sale') : __('transfer.edit_modal.title_purchase') }}</h3>
        <p class="mt-1 text-xs text-gray-500">{{ __('transfer.edit_modal.subtitle') }}</p>

        <div class="mt-3 space-y-3">
            <div>
                <label class="block text-xs text-gray-500 mb-1">{{ __('transfer.edit_modal.amount_label') }}</label>
                <input wire:model="editAmountStr" type="text" class="input-base" placeholder="0" />
                @error('editAmountStr') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="block text-xs text-gray-500 mb-1">{{ __('transfer.edit_modal.date_label') }}</label>
                <input wire:model="editDate" type="date" class="input-base" />
                @error('editDate') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="block text-xs text-gray-500 mb-1">{{ __('transfer.edit_modal.memo_label') }}</label>
                <textarea wire:model="editNote" rows="2" class="input-base"></textarea>
                @error('editNote') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
        </div>

        <div class="mt-5 flex justify-end gap-2">
            <button wire:click="closeEditPaymentModal" type="button"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('common.cancel') }}</button>
            <button wire:click="saveEditedPayment" wire:loading.attr="disabled" wire:target="saveEditedPayment"
                    class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-700">
                {{ __('transfer.edit_modal.submit') }}
            </button>
        </div>
    </div>
</div>
@endif

{{-- 🔒 매입 지급 락 (#2) 승인 모달 — 2번째 지급~ && 그 차 판매금 <50% 입금. 관리/관리자만 승인. --}}
@if($showPaymentGate)
<div class="fixed inset-0 z-[110] flex items-center justify-center bg-black/60 p-3"
     wire:click.self="cancelPaymentGate" wire:key="pbp-gate-modal">
    <div class="card max-w-md mx-4 shadow-2xl border-rose-200 max-h-[90vh] overflow-y-auto" @click.stop>
        <h3 class="text-base font-semibold text-rose-700">🔒 {{ __('transfer.pbp_gate.title') }}</h3>
        <p class="mt-2 text-sm text-gray-700">
            {{ __('transfer.pbp_gate.body', ['vehicle' => $paymentGateInfo['vehicle'] ?? '', 'ratio' => $paymentGateInfo['ratio'] ?? 0, 'req' => \App\Models\Setting::lockRequiredPaidPct('purchase_payment')]) }}
        </p>
        @if(auth()->user()?->canApproveUnpaidExport())
            <div class="mt-3">
                <label class="block text-xs text-gray-500 mb-1">{{ __('transfer.pbp_gate.reason_label') }}</label>
                <textarea wire:model="paymentGateReason" rows="2" class="input-base"
                          placeholder="{{ __('transfer.pbp_gate.reason_ph') }}"></textarea>
                @error('paymentGateReason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div class="mt-5 flex justify-end gap-2">
                <button wire:click="cancelPaymentGate" type="button"
                        class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('common.cancel') }}</button>
                <button wire:click="approvePaymentGate" wire:loading.attr="disabled" wire:target="approvePaymentGate"
                        class="rounded-lg bg-rose-600 px-4 py-2 text-sm font-medium text-white hover:bg-rose-700">{{ __('transfer.pbp_gate.approve') }}</button>
            </div>
        @else
            <p class="mt-3 rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-700">{{ __('transfer.pbp_gate.need_manager') }}</p>
            <div class="mt-4 flex justify-end">
                <button wire:click="cancelPaymentGate" type="button"
                        class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('common.cancel') }}</button>
            </div>
        @endif
    </div>
</div>
@endif

</div>
