<?php

use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\BuyerCashFee;
use App\Models\BuyerCashReceipt;
use App\Models\FinalPayment;
use App\Models\ReceivableHistory;
use App\Models\Salesman;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\BuyerCashService;
use App\Services\VehicleLedgerUnlockService;
use App\Support\SearchTerm;
use App\Support\StackedHeaderSort;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new #[Layout('components.layouts.app')] class extends Component {
    use WithPagination;

    // ── URL 파라미터 ───────────────────────────────────────
    // 큐 16 — channel 파라미터 제거 (sales_channel 단일화 후 채널 탭 무의미).
    #[Url] public string $search = '';
    #[Url] public string $dateFrom = '';
    #[Url] public string $dateTo = '';
    #[Url] public string $salesmanFilter = '';
    #[Url] public string $buyerFilter = '';
    #[Url] public string $progressFilter = '';
    #[Url] public string $riskFilter = '';        // safe/caution/danger/critical

    /** 🏷️ 거래 유형 DP/FD/none (B2B 파트너스, jin 2026-11-01) — 차량관리와 같은 축. */
    #[Url(as: 'deal')] public string $dealFilter = '';
    #[Url] public string $unpaidRatioMin = '';    // 30 / 50 / 70

    /**
     * 🚢 운항 토글 (jin 2026-10-26 «차량관리의 운항중·도착예정 토글을 채권관리에도») — 차량관리와 같은 버튼·같은 판정(`Vehicle::scopeSailing`).
     *   알바니아 RORO 처럼 선적대기 항로는 미수 100% 로도 승인 없이 실리고, 회사는 선적사 RORO 리스트를 넣을 때 그걸 안다 —
     *   그때 「운항중 + 미수」를 두 번 클릭으로 보려는 토글. 바이어·담당자 필터와 AND 로 걸린다(buildQuery 안).
     *   KPI·탭 건수도 같이 따라간다(다른 필터와 같은 자리). 🚫 조건을 옮겨 적지 말 것 — scopeSailing 만.
     */
    #[Url(as: 'sailing')] public string $sailingFilter = '';
    /*
     * 📅 정렬 (jin 2026-09-15) — 'unpaid' 미납금 큰 순(종전 기본) / 'age' 오래된 순.
     *
     * 왜 필요한가: 등급만으로는 **같은 칸 안에서 무엇이 급한지** 알 수 없다.
     * 실측(싼카 2026-09-15) 「위험」 41대에 **26일짜리와 279일짜리가 섞여** 있었고,
     * 「주의」 317대 중 124대는 한 달도 안 된 정상 거래였다.
     * 🚫 기본값을 바꾸지 말 것 — 종전 순서(미납금 큰 순)를 그대로 둔다. 바꾸면 익숙한 화면이 흔들린다.
     */
    #[Url(as: 'sort')] public string $sortKey = 'unpaid';

    use StackedHeaderSort;

    /**
     * 🔼🔽 헤더 정렬 (jin 2026-10-26 «채권관리탭에도 하는 김에») — 규칙·겹침은 `StackedHeaderSort`(차량관리와 같은 동작).
     *   기본 정렬(sortColumn='')은 종전대로 미수 큰 순(`$sortKey`=unpaid) / 오래된 순(`$sortKey`=age — 대시보드 링크 `?sort=age` 호환).
     *   헤더 키 → 정렬식. 바이어는 화면과 같은 폴백(통관 바이어 → 판매 바이어). 총판매가·미수율은 Vehicle::SALE_TOTAL_SQL(§13 분모).
     */
    private const SORTABLE = ['no', 'vehicle_no', 'brand_type', 'vin', 'salesman', 'buyer', 'sale_total', 'unpaid',
        'unpaid_ratio', 'progress', 'bl', 'age', 'risk', 'manager'];

    protected function sortableKeys(): array
    {
        return self::SORTABLE;
    }

    protected function descFirstKeys(): array
    {
        return ['sale_total', 'unpaid', 'unpaid_ratio'];   // 금액 칸 — 첫 클릭에 큰 것부터
    }

    protected function afterSortChanged(): void
    {
        unset($this->vehicles);
        $this->resetPage();
    }

    /** 기본 정렬(아무 칸도 안 누름)일 땐 종전 기준(미수순/오래된순)을 그 칸에 ▼ 로 보여 준다. */
    protected function headerIndicator(string $col): string
    {
        $ind = $this->sortIndicator($col);

        return ($ind === '' && $this->isDefaultSort() && $col === ($this->sortKey === 'age' ? 'age' : 'unpaid')) ? '▼' : $ind;
    }

    protected function applySortKey($q, string $col, string $dir)
    {
        $name = fn (string $table, string $fk) => "(SELECT name FROM {$table} WHERE {$table}.id = {$fk} LIMIT 1)";

        return match ($col) {
            'no' => $q->orderBy('vehicles.id', $dir),
            'vehicle_no' => $q->orderBy('vehicles.vehicle_number', $dir),
            'brand_type' => $q->orderByRaw($this->emptyLastExpression('vehicles.brand', true))->orderBy('vehicles.brand', $dir)->orderBy('vehicles.model_type', $dir),
            'vin' => $q->orderByRaw($this->emptyLastExpression('vehicles.nice_reg_vin', true))->orderBy('vehicles.nice_reg_vin', $dir),
            'salesman' => $q->orderByRaw($name('salesmen', 'vehicles.salesman_id').' IS NULL ASC')->orderByRaw($name('salesmen', 'vehicles.salesman_id')." {$dir}"),
            'buyer' => $q->orderByRaw($name('buyers', 'COALESCE(vehicles.export_buyer_id, vehicles.buyer_id)').' IS NULL ASC')
                ->orderByRaw($name('buyers', 'COALESCE(vehicles.export_buyer_id, vehicles.buyer_id)')." {$dir}"),
            'sale_total' => $q->orderByRaw(Vehicle::SALE_TOTAL_SQL." {$dir}"),
            'unpaid' => $q->orderBy('vehicles.sale_unpaid_amount_krw_cache', $dir),
            'unpaid_ratio' => $q->orderByRaw('(vehicles.sale_unpaid_amount_krw_cache * 1.0 / NULLIF('.Vehicle::SALE_TOTAL_SQL." * COALESCE(vehicles.exchange_rate, 0), 0)) {$dir}"),
            'progress' => $this->orderByListed($q, 'vehicles.progress_status_cache', self::PROGRESS_ORDER, $dir),   // 🧭 업무 순서(2026-11-22)
            'bl' => $q->orderByRaw("(vehicles.bl_document IS NOT NULL) {$dir}"),
            // 경과일 = 판매일부터 — ▲(오름차순) = 경과일 적은 순 = 판매일 최신순. 빈 판매일은 뒤로.
            'age' => $q->orderByRaw('vehicles.sale_date IS NULL ASC')->orderBy('vehicles.sale_date', $dir === 'asc' ? 'desc' : 'asc'),
            'risk' => $q->orderByRaw("(CASE vehicles.receivable_risk WHEN 'critical' THEN 5 WHEN 'danger' THEN 4 WHEN 'caution' THEN 3 WHEN 'grace' THEN 2 WHEN 'safe' THEN 1 ELSE 0 END) {$dir}"),
            // 채권담당 = 지정한 사람, 없으면 영업담당자(Vehicle::receivable_manager_name 과 같은 규칙, 2026-11-14)
            'manager' => $q->orderByRaw('COALESCE('.$name('users', 'vehicles.receivable_manager_id').', '.$name('salesmen', 'vehicles.salesman_id').') IS NULL ASC')
                ->orderByRaw('COALESCE('.$name('users', 'vehicles.receivable_manager_id').', '.$name('salesmen', 'vehicles.salesman_id').") {$dir}"),
        };
    }
    // 큐 10 확장 — G3 미수 분류 (회의록 v5 §G3, 사용자 결정 2026-05-18).
    // '' 전체 / 'before_shipping' 선적전 / 'after_shipping' 선적후 / 'deposit' 디파짓(적립금 사용분).
    #[Url] public string $classification = '';
    // 매입취소 필터 (jin 2026-07-18) — '' 전체 / 'cancelled' 매입취소만 / 'normal' 정상만
    //   ➕ 'overpaid' 과입금만 (jin 2026-08-25). 실측 5대 전부 cancel=none 이라 매입취소와 안 겹친다.
    //   ⚠️ 과입금은 미수가 **음수**라 「완납」 탭에만 있다 — 고르면 탭을 같이 바꿔 준다(updatedCancelFilter).
    #[Url] public string $cancelFilter = '';

    // KPI 카드 통화 표시 — '' 전체(₩ 환산 합계) / 'USD'·'JPY'·'KRW'… 그 통화 차량만 판매시점 원금액 합계(재환산 없음).
    //   목록은 그대로 두고 상단 KPI 카드만 통화별로 본다 (jin 2026-07-16).
    #[Url] public string $displayCurrency = '';

    #[Url] public int $perPage = 10;

    // 판매탭 잠금 잔금 '채권관리에서 수정' 진입 시 해당 차량 패널 자동 오픈 (jin 2026-07-07).
    #[Url] public ?int $openVehicle = null;

    // ── 슬라이드 패널 (회수 이력) ──────────────────────────
    public bool $showPanel = false;
    public ?int $selectedVehicleId = null;

    // 채권담당자 지정
    public string $managerIdInput = '';

    // 「받았음」 청산 (jin 2026-09-10) — 임포트 정리분 줄에서 실제 수령을 기록한다.
    public ?int $settleHistoryId = null;

    public string $settleAmount = '';

    public string $settleDate = '';

    // 과입금 전환 사유 — **2차 정산 마감 차량에서만** 요구한다(jin 2026-08-26).
    //   마감 전엔 자유 정정이 원칙이라(정산 락 개편 2026-07-24) 묻지 않는다.
    public string $overpayReason = '';

    /** 과입금 정리 두 갈래 — 적립금(바이어 크레딧) / 잡손실(회사 몫). */
    private const OVERPAY_TO_SAVINGS = 'savings';

    private const OVERPAY_TO_MISC_LOSS = 'misc_loss';

    /** 과입금 → 회사이익 (jin 2026-10-16 «잡손실같이 떨구는 게 아니라 회사이익으로 전환») — 관리자 대시보드 회사 순이익에 더해진다(B안). */
    private const OVERPAY_TO_COMPANY_INCOME = 'company_income';

    // 회수 이력 입력 폼
    public ?int $historyEditId = null;
    public string $hCollectedAt = '';
    public string $hCollectorId = '';
    public string $hMethod = 'deposit';
    public string $hAmount = '';
    public string $hExchangeRate = '';   // 입금(deposit) 환율 편집 (Phase 3, 외화만)
    public string $hNote = '';

    public function mount(): void
    {
        // 큐 14-2 보강 — admin + 정산/관리 role 접근 허용 (모니터링 광범위 + 회수 책임자).
        if (! auth()->user()?->canViewReceivables()) {
            abort(403, __('receivable.forbidden'));
        }

        // 🚫 기간 기본값을 주지 않는다 (jin 2026-08-20). 미수는 "지금 못 받고 있는 돈"(재고)이라
        //    기간으로 자를 대상이 아니다. 게다가 자르는 컬럼이 매입일이라 **오래 못 받은 돈일수록
        //    먼저 화면에서 사라졌다**(실측 heymanerp: 3개월 기본값 때문에 미수 3대 834만원이 목록에서 누락).
        //    기본값이 없어야 채권관리 = 관리자 대시보드 = 대표 알림톡 세 곳의 숫자가 같아진다.
        //    필터 자체는 남겨 둔다 — 사용자가 명시적으로 넣으면 그때만 좁혀진다.

        // 🚨 `$search` 는 `#[Url]` 이라 `?search=…` 로 **직접 들어오면 updatedSearch() 가 안 뜬다**
        //    (하이드레이션은 훅을 안 태운다). 공유 링크·뒤로가기·타 화면 딥링크가 여기 해당하므로
        //    같은 판정을 여기서도 한 번 돌린다. URL 로 탭을 함께 지정했으면 그게 이긴다(안에서 검사).
        $this->jumpToPaidUpIfOnlyMatchThere();

        // 판매탭 잠금 잔금 → '채권관리에서 수정' 진입: 해당 차량 수정 패널 바로 오픈 (재검색 불필요).
        if ($this->openVehicle) {
            try {
                $this->openPanel($this->openVehicle);
            } catch (\Throwable $e) {
            }
        }
    }

    /**
     * 검색어 변경 시 페이지 리셋 (Livewire 자동 훅 — 이 화면은 wire:model.live 바인딩).
     * ⚠️ 이름을 search() 로 두면 $search 프로퍼티와 충돌해 호출조차 안 된다(wire:click 도 죽음).
     *    상세 = tests/Feature/VoltPropertyMethodCollisionTest.
     */
    /**
     * 검색 실행 — 버튼·Enter 로만 (jin 2026-09-08).
     * 🚨 `search()` 로 짓지 말 것 — 프로퍼티와 겹쳐 버튼이 요청조차 안 보내고 죽는다(SKILLS §8 #32).
     */
    public function searchNow(): void
    {
        $this->jumpToPaidUpIfOnlyMatchThere();
        $this->resetPage();
    }

    /**
     * 검색한 차가 **완납이면 「완납」 탭으로 옮긴다** (jin 2026-08-28).
     *
     * 🚨 종전엔 완납 차를 검색하면 **탭 pill 엔 「완납 1」이 떠 있는데 목록은 0건**이었다.
     *    기본 탭(채권 전체 = 미수 > 0)이 그 차를 떨어뜨리기 때문이다. 실무자에겐
     *    「검색이 안 된다」로 보인다 — 숫자는 보이는데 행이 없으니 더 헷갈린다.
     *
     * 🧭 조용히 조건만 덮지 않고 **눈에 보이는 탭을 바꿔** 화면이 스스로 설명하게 한다
     *    (`updatedCancelFilter` 의 과입금 처리와 같은 형태 — 그게 먼저 승인된 선례다).
     *
     * ⚠️ **기본 탭일 때만** 옮긴다. 사용자가 「선적전 미수」 같은 탭을 일부러 골라 뒀으면
     *    건드리지 않는다 — 고른 조건을 검색 한 번에 뺏으면 그게 또 다른 혼란이다.
     * ⚠️ 되돌리지 않는다(sticky) — 검색어를 지워도 완납 탭에 남는다. 「직전 탭」을 따로
     *    들고 있으면 `#[Url]` 과 어긋나기 시작해 디버깅이 어렵다. 탭이 보이므로 사용자가
     *    스스로 되돌릴 수 있다.
     * 🧭 판정 쿼리를 새로 쓰지 않는다 — `applyClassification` 단일 출처를 그대로 쓴다
     *    (조건을 옮겨 적으면 탭과 갈린다, SKILLS §8 #44). `exists()` 라 탭 카운트보다 싸다.
     */
    private function jumpToPaidUpIfOnlyMatchThere(): void
    {
        if (SearchTerm::of($this->search) === '' || $this->classification !== '') {
            return;
        }

        if (self::applyClassification($this->buildQuery(false), '')->exists()) {
            return;   // 채권 전체에서 이미 나온다 — 현행 그대로.
        }

        if (self::applyClassification($this->buildQuery(false), 'paid_up')->exists()) {
            $this->classification = 'paid_up';
        }
    }

    /**
     * 담당자를 바꾸면 바이어 선택을 검사한다 — 남겨두면 「A 담당자 + B 의 바이어」 조합이 되어
     * **조용히 0건**이 나온다. 사용자는 필터를 건드린 적이 없으니 이유를 못 찾는다.
     */
    /**
     * 과입금을 고르면 탭도 「완납」으로 옮긴다.
     *
     * 🧭 과입금은 미수가 음수라 기본 탭(채권 전체 = 미수 > 0)과 **조건이 충돌해 0건**이 된다.
     *    조용히 조건만 덮어쓰면 「왜 여기선 다르지」가 되므로, **눈에 보이는 탭을 바꿔** 화면이 스스로 설명하게 한다.
     */
    public function updatedCancelFilter(): void
    {
        // 미수가 0 이하인 부류는 기본 탭(채권 전체 = 미수>0)에서 **0 건**이 뜬다 — 탭을 같이 옮겨 준다.
        //   과입금 = 미수 음수 / 임포트 정리분 = 적재가 0 으로 눕힌 것. 둘 다 「완납」 탭에 있다.
        if (in_array($this->cancelFilter, ['overpaid', 'import_cleared'], true)) {
            $this->classification = 'paid_up';
        }
        unset($this->importClearedTotals);
        $this->resetPage();
    }

    public function updatedSalesmanFilter(): void
    {
        if ($this->buyerFilter !== '' && ! $this->buyers->contains('id', (int) $this->buyerFilter)) {
            $this->buyerFilter = '';
        }
        unset($this->buyers);
        $this->resetPage();
    }

    /** 🚢 운항 토글 — 같은 걸 다시 누르면 해제. ⚠️ 메서드명을 `sailingFilter` 로 하지 말 것(§8 #32). */
    public function toggleSailing(string $phase): void
    {
        if (! in_array($phase, Vehicle::SAILING_PHASES, true)) {
            return;
        }
        $this->sailingFilter = ($this->sailingFilter === $phase) ? '' : $phase;
        unset($this->vehicles, $this->sailingCounts);
        $this->resetPage();
    }

    /** 🏷️ 거래 유형 토글 DP/FD/none — 차량관리와 같은 버튼. ⚠️ 메서드명 ≠ 프로퍼티명(§8 #32). */
    public function toggleDeal(string $val): void
    {
        if ($val !== 'none' && ! array_key_exists($val, Vehicle::DEAL_TYPES)) {
            return;
        }
        $this->dealFilter = ($this->dealFilter === $val) ? '' : $val;
        unset($this->vehicles, $this->dealCounts);
        $this->resetPage();
    }

    /** 토글 옆 숫자 = 그 유형에서 미수가 남은 차 대수·미수 합계 — 운항 토글과 같은 규칙(이 토글 제외 현재 필터). */
    #[Computed]
    public function dealCounts(): array
    {
        $saved = $this->dealFilter;
        $this->dealFilter = '';
        try {
            $base = $this->buildQuery(false)->where('sale_unpaid_amount_krw_cache', '>', 0);
        } finally {
            $this->dealFilter = $saved;
        }
        $out = [];
        foreach (['DP', 'FD'] as $val) {
            $q = (clone $base)->dealType($val);
            $out[$val] = ['count' => (clone $q)->count(), 'unpaid_krw' => (int) (clone $q)->sum('sale_unpaid_amount_krw_cache')];
        }

        return $out;
    }

    /**
     * 운항 토글 옆 숫자 = 그 단계에서 **미수가 남은 차** 대수·미수 합계(원화) — 토글을 제외한 현재 필터 기준.
     *   「전체 몇 대」가 아니라 미수 대수를 보여 주는 이유 = 채권관리에서 묻는 건 「배 위/도착한 차 중 받을 돈」이라서.
     */
    #[Computed]
    public function sailingCounts(): array
    {
        $saved = $this->sailingFilter;
        $this->sailingFilter = '';
        try {
            $base = $this->buildQuery(false)->where('sale_unpaid_amount_krw_cache', '>', 0);
        } finally {
            $this->sailingFilter = $saved;
        }
        $out = [];
        foreach (Vehicle::SAILING_PHASES as $phase) {
            $q = (clone $base)->sailing($phase);
            $out[$phase] = ['count' => (clone $q)->count(), 'unpaid_krw' => (int) (clone $q)->sum('sale_unpaid_amount_krw_cache')];
        }

        return $out;
    }

    /**
     * 🚨 메서드 이름을 프로퍼티(`$sortKey`)와 같게 짓지 말 것 — Volt 에서 이름이 겹치면
     *    `wire:click` 이 **요청조차 안 보내고 조용히 죽는다**(§8 #32).
     */
    public function applySort(string $key): void
    {
        if (! in_array($key, ['unpaid', 'age'], true)) {
            return;
        }
        $this->sortKey = $key;
        $this->resetSort();   // 헤더 겹침 정렬을 비우고 종전 기준(미수순/오래된순)으로
    }

    public function updatedPerPage(): void
    {
        if (! in_array($this->perPage, [10, 30, 50, 100], true)) {
            $this->perPage = 10;
        }
        $this->resetPage();
    }

    // 큐 16 — setChannel() 제거 (채널 단일화).

    #[Computed]
    public function vehicles()
    {
        return $this->buildQuery()
            ->with(['exportBuyer', 'buyer', 'salesman', 'receivableManager'])
            // 📅 오래된 순 = 판매일 오름차순. 판매일이 빈 행은 **맨 뒤로** 보낸다
            //    (MySQL 은 NULL 을 ASC 에서 맨 앞에 놓는다 — 그대로 두면 「가장 오래된 것」 자리에 빈칸이 온다).
            // 🔼🔽 헤더 정렬(겹침)이 있으면 그걸로(id 동점 고정 포함). 기본이면 종전 미수순/오래된순.
            ->when(! $this->isDefaultSort(), fn ($q) => $this->applyStackedSort($q, 'vehicles.id'), fn ($q) => $q
                ->when($this->sortKey === 'age',
                    fn ($q2) => $q2->orderByRaw('sale_date IS NULL, sale_date ASC'),
                    fn ($q2) => $q2->orderByDesc('sale_unpaid_amount_krw_cache'))
                // 동점 tie-break (jin 2026-09-11) — 정렬키가 같은 행의 순서는 DB 가 안 정해 준다.
                //   페이지네이션에서 같은 행이 두 페이지에 나오거나 통째로 빠질 수 있다(SKILLS §8 #92).
                //   🚨 오래된 순은 **같은 판매일이 무더기**로 생긴다(적재 한 번이면 수백 대) — 여기가 특히 중요하다.
                ->orderByDesc('id'))
            ->paginate($this->perPage);
    }

    #[Computed]
    public function summary(): array
    {
        // 결제대기(grace) 제외 — 총 채권금액(총판매액·총입금·총미수)은 grace 미포함 (jin 2026-07-06).
        //   목록(vehicles)에는 grace 차량이 결제대기 뱃지로 계속 보이되, 채권 총액 집계에서만 빠진다.
        //   총미수만 빼면 total_paid = 총판매-총미수 가 grace 만큼 부풀어 안 맞으므로 base 전체에서 제외.
        // ⚠️ **KPI 는 분류 탭을 타지 않는다** — `buildQuery(false)` (jin 2026-08-20).
        //    「전체」탭을 채권(미수>0)으로 좁힌 뒤에도 미수율 분모는 **완납 포함 판매총액**이어야 한다.
        //    완납을 분모에서 빼면 17.1% 가 **49.5%** 로 튄다(실측) — 그게 바로 대표 알림톡이 이상했던 원인이다.
        //    탭을 바꿔도 KPI 가 안 흔들리는 편이 "어느 화면에서 보든 같은 숫자" 라는 목적에도 맞는다.
        $base = $this->buildQuery(false)->excludeReceivableGrace();
        $cur = $this->displayCurrency;   // '' = 전체(₩ 환산) / 통화코드 = 그 통화 차량만 원금액

        // 총미수는 **미수>0 인 행만** 합산한다. 초과입금(미수 음수)까지 더하면 탭 합계와 어긋난다
        //   (실측 heymanerp: 초과입금 5대 −308만원 때문에 9.61억이 9.58억으로 찍혔다). 초과입금은 완납 탭에서 따로 본다.
        $unpaidOnly = fn ($q) => (clone $q)->where('sale_unpaid_amount_krw_cache', '>', 0);


        // 통화별 보기: 재환산 없이 그 통화 차량의 판매시점 원금액 합산 (jin 2026-07-16 — "그때 찍힌 금액 그대로").
        //   전체 보기: 기존대로 행 단위 KRW 환산 후 합산.
        if ($cur !== '') {
            $base = (clone $base)->where('currency', $cur);
            $totalSale = (clone $base)->lazyById(500)->sum(fn ($v) => $v->sale_total_amount);
            $totalUnpaid = $unpaidOnly($base)->lazyById(500)->sum(fn ($v) => $v->sale_unpaid_amount);
        } else {
            $totalSale = (clone $base)->lazyById(500)->sum(function ($v) {
                $total = $v->sale_total_amount;

                return $v->currency === 'KRW' ? $total : $total * ($v->exchange_rate ?: 0);
            });
            $totalUnpaid = (int) $unpaidOnly($base)->sum('sale_unpaid_amount_krw_cache');
        }
        // 비중(미수 총액 대비) — 대표 알림톡과 **같은 계산**. 통화 필터 시엔 그 통화 차량끼리의 비중이 된다.
        //   ⚠️ $totalUnpaid 가 정해진 뒤에 정의한다(값 캡처).
        $shareOf = function ($q) use ($cur, $totalUnpaid): ?float {
            if ($totalUnpaid <= 0) {
                return null;
            }
            $q = (clone $q)->excludeReceivableGrace();
            $part = $cur !== ''
                ? (float) (clone $q)->where('currency', $cur)->lazyById(500)->sum(fn ($v) => $v->sale_unpaid_amount)
                : (float) (clone $q)->sum('sale_unpaid_amount_krw_cache');

            return round($part / $totalUnpaid * 100, 1);
        };

        $totalPaid = max(0, (int) $totalSale - (int) $totalUnpaid);
        $riskCount = (clone $base)->whereIn('receivable_risk', ['danger', 'critical'])->count();

        // 결제대기(grace) — 채권 총액에선 제외됐지만 별도 카드로 보여줘 정합 확인 (jin 2026-07-06).
        //   base 는 grace 제외본이라, grace 는 buildQuery(목록·grace 포함) 에서 따로 집계.
        $graceQuery = $this->buildQuery(false)->onlyReceivableGrace()->where('sale_unpaid_amount_krw_cache', '>', 0);
        if ($cur !== '') {
            $graceRows = (clone $graceQuery)->where('currency', $cur)->get();
            $graceUnpaid = $graceRows->sum(fn ($v) => $v->sale_unpaid_amount);
            $graceCount = $graceRows->count();
        } else {
            $graceUnpaid = (int) (clone $graceQuery)->sum('sale_unpaid_amount_krw_cache');
            $graceCount = (clone $graceQuery)->count();
        }

        // 키 이름은 하위호환(_krw) 유지 — 전체 모드는 KRW 값(테스트·기존 동작), 통화 모드는 원금액.
        //   'currency' 로 카드 포맷을 분기한다(fmtSummaryMoney).
        return [
            'currency' => $cur !== '' ? $cur : 'KRW',
            'total_sale_krw' => (int) $totalSale,
            'total_paid_krw' => (int) $totalPaid,
            'total_unpaid_krw' => (int) $totalUnpaid,
            'risk_count' => $riskCount,
            'grace_unpaid_krw' => (int) $graceUnpaid,
            'grace_count' => $graceCount,
            // 미수율·입금률 (jin 2026-08-06) — 위에서 이미 구한 합계를 나누기만 한다.
            //   ⚠️ 분모를 새로 만들지 말 것. $totalSale 은 SKILLS §13 집계식(Σ sale_total_amount × 환율,
            //   환율 0 이면 0 기여 = 사실상 제외)이고 $totalUnpaid 는 그 짝(캐시 null 은 SUM 에서 자동 제외)이라
            //   분자·분모 모집단이 이미 맞춰져 있다. 다른 조합으로 계산하면 의미 없는 비율이 된다.
            //   ⚠️ grace_unpaid_krw 는 base(=grace 제외) 밖의 별도 모수라 이 분모로 나누면 안 된다 → % 없음.
            'unpaid_ratio_pct' => $totalSale > 0 ? round($totalUnpaid / $totalSale * 100, 1) : null,
            'paid_ratio_pct' => $totalSale > 0 ? round($totalPaid / $totalSale * 100, 1) : null,
            // 모수 — "17.1% 가 뭐에 대한 비율인가" 를 화면에 적기 위한 값 (jin 2026-08-20).
            //   이게 없으면 완납이 분모에 들어간다는 사실이 안 보여서, 같은 수치를 계속 다르게 읽게 된다.
            'sold_count' => (clone $base)->count(),
            'unpaid_count' => $unpaidOnly($base)->count(),
            // 미납률 — **미수 차량만** 놓고 본 비율(jin 2026-08-20: "완납은 빼고 잔금 남은 것들끼리
            //   나눠야 채권관리에 의미가 있지 않나"). 미수율(완납 포함)과 나란히 둬야 둘 다 뜻이 산다.
            //   ⚠️ 라벨 없이 두 % 를 붙여 두면 또 섞여 읽힌다 — 각 카드에 모수를 함께 적는다.
            'unpaid_only_sale_krw' => $unpaidOnlySale = (int) round($unpaidOnly($base)->lazyById(500)->sum(
                fn ($v) => $cur !== '' ? $v->sale_total_amount
                    : ($v->currency === 'KRW' ? $v->sale_total_amount : $v->sale_total_amount * ($v->exchange_rate ?: 0))
            )),
            'default_ratio_pct' => $unpaidOnlySale > 0 ? round($totalUnpaid / $unpaidOnlySale * 100, 1) : null,
            // 선적전·선적후 **비중**(미수 총액 대비) — 대표 알림톡이 보내는 바로 그 두 % 다.
            //   알림톡에서 「선적후 74%」 를 보고 화면을 열면 같은 숫자가 있어야 한다.
            'before_share_pct' => $shareOf(self::applyClassification($this->buildQuery(false), 'before_shipping')),
            'after_share_pct' => $shareOf(self::applyClassification($this->buildQuery(false), 'after_shipping')),
            // 초과입금(미수 음수) = 돌려줘야 할 돈. 완납에 묻혀 있어 아무도 못 보던 것.
            'overpaid_count' => (clone $base)->where('sale_unpaid_amount_krw_cache', '<', 0)->count(),
            'overpaid_krw' => abs((int) (clone $base)->where('sale_unpaid_amount_krw_cache', '<', 0)->sum('sale_unpaid_amount_krw_cache')),
        ];
    }

    /** 채권관리 KPI 카드에 나타나는 통화 옵션(실제 데이터에 존재하는 통화만, 전체 pill 은 blade). */
    #[Computed]
    public function currencyOptions(): array
    {
        // KRW 는 '전체(₩)' 가 기본 환산 기준이라 제외 — 외화만 pill 로 (jin 2026-07-16).
        return (clone $this->buildQuery())
            ->select('currency')->distinct()->pluck('currency')
            ->filter(fn ($c) => $c && $c !== 'KRW')->sort()->values()->all();
    }

    /**
     * KPI 카드 금액 표시 — displayCurrency 에 따라 포맷.
     *   전체('')·KRW → 기존 @krw 축약(억/만) + '원'. 그 외 통화 → 통화코드 + 정확 금액.
     */
    public function fmtSummaryMoney(int|float $amount): \Illuminate\Support\HtmlString
    {
        $cur = $this->displayCurrency;
        if ($cur === '' || $cur === 'KRW') {
            $tag = \App\Support\Money::krwTag($amount);

            return new \Illuminate\Support\HtmlString($tag.'<span class="ml-1 text-sm font-normal text-gray-500">'.e(__('receivable.unit_won')).'</span>');
        }
        // 판매탭과 정합 — 소수점 버림(0자리) 표시 (jin 2026-07-20). KRW·외화 동일.
        return new \Illuminate\Support\HtmlString('<span>'.e($cur.' '.number_format($amount, 0)).'</span>');
    }

    #[Computed]
    public function buyers()
    {
        // 담당자를 고르면 그 담당자의 바이어만 (jin 2026-08-25).
        //   실측 heymanerp — 바이어 23명 전원 `salesman_id` 보유, 차량 담당자와 258/261 일치.
        //   ⚠️ 남는 3대는 엑셀 임포트 잔재라 그 담당자에 배정된 바이어가 아직 없다(jin: 지정되면 그때부터 잡힌다).
        //      그 사이엔 「목록엔 차가 있는데 드롭다운은 비는」 상태가 되는데, 그건 배정으로 풀 일이다.
        return Buyer::where('is_active', true)
            ->when($this->salesmanFilter !== '', fn ($q) => $q->where('salesman_id', $this->salesmanFilter))
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function salesmen()
    {
        return Salesman::where('is_active', true)->sales()->orderBy('name')->get();   // sales() = 검차직원 제외(월정산 v3)
    }

    #[Computed]
    public function staff()
    {
        // 회수 담당자 / 채권담당자 셀렉트용 — 모든 활성 사용자
        return User::orderBy('name')->get(['id', 'name', 'permission']);
    }

    #[Computed]
    public function selectedVehicle(): ?Vehicle
    {
        if (! $this->selectedVehicleId) {
            return null;
        }

        // ⚠️ `finalPayment:id,confirmed_at` — 「재무 확정 대기」 표시가 이 값을 본다.
        //    부분 select 에서 confirmed_at 을 빼면 **모든 입금이 대기중으로 보인다**(예외 0 · SKILLS §8 #83).
        return Vehicle::with(['receivableHistories.collector', 'receivableHistories.finalPayment:id,confirmed_at',
            'receivableManager', 'salesman', 'buyer', 'exportBuyer'])
            ->find($this->selectedVehicleId);
    }

    public function openPanel(int $vehicleId): void
    {
        $vehicle = Vehicle::find($vehicleId);
        if (! $vehicle) {
            return;
        }

        $this->selectedVehicleId = $vehicleId;
        $this->managerIdInput = $vehicle->receivable_manager_id ? (string) $vehicle->receivable_manager_id : '';

        $this->resetHistoryForm();
        $this->showPanel = true;
    }

    public function closePanel(): void
    {
        $this->showPanel = false;
        $this->selectedVehicleId = null;
        $this->resetHistoryForm();
        unset($this->selectedVehicle);
    }

    public function assignManager(): void
    {
        $vehicle = $this->selectedVehicle;
        if (! $vehicle) {
            return;
        }

        $vehicle->update([
            'receivable_manager_id' => $this->managerIdInput !== '' ? (int) $this->managerIdInput : null,
        ]);

        unset($this->selectedVehicle, $this->vehicles, $this->summary);
        session()->flash('panel_success', __('receivable.manager_assigned'));
    }

    public function editHistory(int $historyId): void
    {
        $h = ReceivableHistory::find($historyId);
        if (! $h || $h->vehicle_id !== $this->selectedVehicleId) {
            return;
        }
        // 🧾 클레임으로 턴 줄은 판매탭 「클레임 사용」에서만 고친다(삭제는 모델 가드가 같은 문구로 막는다).
        if ($h->isClaimUse()) {
            session()->flash('panel_error', __('vehicle.valmsg.claim_row_locked'));

            return;
        }

        $this->historyEditId = $h->id;
        $this->hCollectedAt = $h->collected_at?->format('Y-m-d') ?? '';
        $this->hCollectorId = (string) $h->collector_id;
        $this->hMethod = $h->method;
        $this->hAmount = (string) $h->amount;
        // 💱 환율 칸에는 **입금 줄에 실제로 적힌 값**을 보여 준다 (2026-12-02) — 판매 탭에서 넣은 입금은 회수 줄 쪽 환율이 비어 있어
        //    칸이 빈 채로 떴다. 고칠 수 있는지는 화면이 가른다(자동 기록 기간 = 이미 있는 「입금」 줄만).
        $rate = $h->final_payment_id ? (\App\Models\FinalPayment::find($h->final_payment_id)?->exchange_rate ?? $h->exchange_rate) : $h->exchange_rate;
        $this->hExchangeRate = $rate !== null ? (string) (float) $rate : '';
        $this->hNote = $h->note ?? '';
    }

    public function saveHistory(): void
    {
        $this->validate([
            'hCollectedAt' => ['required', 'date'],
            'hCollectorId' => ['required', 'exists:users,id'],
            // 🚫 MANUAL_METHODS — 잡손실은 과입금 정리 버튼만 만든다(손으로 못 넣는다).
            'hMethod' => ['required', 'in:'.implode(',', ReceivableHistory::MANUAL_METHODS)],
            'hAmount' => ['required', 'numeric', 'min:0'],
            'hExchangeRate' => ['nullable', 'numeric', 'min:0'],
            'hNote' => ['nullable', 'string', 'max:500'],
        ], [], [
            'hCollectedAt' => __('receivable.field.date'),
            'hCollectorId' => __('receivable.field.collector'),
            'hMethod' => __('receivable.field.method'),
            'hAmount' => __('receivable.field.amount_attr'),
            'hExchangeRate' => __('receivable.field.rate'),
            'hNote' => __('receivable.field.memo'),
        ]);

        $vehicle = $this->selectedVehicle;
        if (! $vehicle) {
            return;
        }

        $payload = [
            'vehicle_id' => $vehicle->id,
            'collected_at' => $this->hCollectedAt,
            'collector_id' => (int) $this->hCollectorId,
            'method' => $this->hMethod,
            'amount' => (float) $this->hAmount,
            'exchange_rate' => $this->hExchangeRate !== '' ? (float) $this->hExchangeRate : null,
            'note' => $this->hNote ?: null,
        ];

        // 2차 마감(closed) 차량엔 '입금(deposit)' **신규** 추가 불가 — 미러링이 신규 잔금(FinalPayment)
        // 생성을 시도해 FinalPayment::creating 가드에 막혀 500 + 고아 RH 가 됨. 현금/상계/기타로 안내.
        //   정산 락 개편 통일 (jin 2026-08-26) — 트리거가 'paid' → closed. paid·2차대기 차량은 이제 통과.
        // ⚠️ 이미 미러 잔금이 붙어 있는 행의 **수정**은 여기서 막지 말 것 — 그 경로는 FP 를 새로 안 만들고
        //   update 만 한다. 여기서 선점하면 아래 환율 소급변경 가드(err_closed_no_rate_edit)의 정확한
        //   안내가 «방식이 잘못됐다»는 엉뚱한 메시지로 덮인다(가드 = ReceivableRateEditTest).
        $editingHistory = $this->historyEditId ? ReceivableHistory::find($this->historyEditId) : null;
        $wouldCreateMirror = $editingHistory === null || $editingHistory->final_payment_id === null;

        // 💱 지금 입금 줄에 적힌 환율(없으면 회수 줄 값) — 「환율을 바꿨나」의 기준. 판매 탭에서 넣은 입금은 회수 줄 환율이 비어 있다.
        $linkedFp = $editingHistory?->final_payment_id ? \App\Models\FinalPayment::find($editingHistory->final_payment_id) : null;
        $baseRate = (float) ($linkedFp?->exchange_rate ?? $editingHistory?->exchange_rate ?? 0);
        $newRate = $this->hExchangeRate !== '' ? (float) $this->hExchangeRate : 0.0;
        $rateChanged = abs($newRate - $baseRate) > 0.0001;
        // ✍️ 자동 기록 기간 — 이미 있는 「입금」 줄의 환율을 사람이 고쳤을 때만 그 값을 쓴다(jin 2026-12-02). 그 밖엔 회수 줄 환율을 건드리지 않는다.
        $rateAuto = \App\Models\Setting::paymentRateAutoActive() && $vehicle->currency !== 'KRW';
        $manualRate = null;
        if ($rateAuto) {
            if ($linkedFp && $this->hMethod === 'deposit' && $rateChanged) {
                if ($newRate <= 0) {
                    $this->addError('hExchangeRate', __('receivable.err_rate_required'));

                    return;
                }
                $manualRate = $newRate;
            } else {
                $payload['exchange_rate'] = $editingHistory?->exchange_rate;
            }
        }
        // 🚪 게이트 예외(jin 2026-09-12) — 미러가 신규 잔금을 만드는 경로라 B-① 과 같은 술어를 본다.
        if ($this->hMethod === 'deposit' && $wouldCreateMirror && $vehicle->ledgerLockedForNewPayments()) {
            $this->addError('hMethod', __('receivable.err_closed_no_deposit'));

            return;
        }

        // 적립금 회수 (2026-07-28) — 바이어 잔액 초과 사용 차단. DB CHECK 로도 막히지만 그건 QueryException
        //   일반 메시지라, 여기서 남은 잔액을 알려준다. 수정 시엔 기존 금액만큼은 이미 빠져 있으므로 되돌려 계산.
        if ($this->hMethod === 'savings') {
            if (! $vehicle->buyer_id) {
                $this->addError('hMethod', __('receivable.savings.no_buyer'));

                return;
            }
            $balance = (float) (\App\Models\SavingsStatus::where('buyer_id', $vehicle->buyer_id)
                ->where('currency', $vehicle->currency)
                ->orderByDesc('id')->first()?->balance ?? 0);
            $prev = $this->historyEditId
                ? (float) (ReceivableHistory::find($this->historyEditId)?->method === 'savings'
                    ? ReceivableHistory::find($this->historyEditId)?->amount ?? 0
                    : 0)
                : 0.0;
            if ((float) $this->hAmount - $prev > $balance + 0.01) {
                $this->addError('hAmount', __('receivable.savings.insufficient', [
                    'balance' => number_format($balance, 2),
                    'currency' => $vehicle->currency,
                ]));

                return;
            }
        }

        // 2차 마감(closed) 정산 차량은 확정 잔금의 **소급 변경 전부** 차단 — 프리랜서(ratio) 환차가
        //   이미 확정됐을 수 있음(회계 무결성). per_unit 사내직원은 환차 미반영이라 실질 영향은
        //   없으나, 프리랜서 대비 방어 가드(2차 마감 차량만 막음).
        //
        // 🚨 금액·수금일도 여기서 막아야 한다 (2026-08-26). 이 경로는 syncFinalPayment 가
        //    `FinalPayment::where('id', ...)->update()` 로 확정 잔금을 고치는데, **query-builder
        //    update 라 모델 updating 락·잠금해제 토큰·AuditLog 가 하나도 안 뜬다** — 조용히 통과한다.
        //    예전엔 위쪽 deposit 차단이 트리거 'paid' 로 넓게 걸려 이 경로를 선점하고 있었고
        //    (closed 는 실무상 항상 paid), 락을 closed 로 좁히면서 그 가림막이 사라졌다.
        //    ⇒ 「윗줄 가드가 대신 막아주던 것」을 좁힐 땐 그 아래에 무엇이 남는지 확인할 것.
        if ($this->historyEditId && $this->hMethod === 'deposit'
            && $vehicle->settlements()->where('secondary_status', 'closed')->exists()) {
            $orig = ReceivableHistory::find($this->historyEditId);

            if ($rateChanged) {
                $this->addError('hExchangeRate', __('receivable.err_closed_no_rate_edit'));

                return;
            }

            if (abs((float) $this->hAmount - (float) ($orig?->amount ?? 0)) > 0.0001) {
                $this->addError('hAmount', __('receivable.err_closed_no_amount_edit'));

                return;
            }

            if ($this->hCollectedAt !== ($orig?->collected_at?->format('Y-m-d') ?? '')) {
                $this->addError('hCollectedAt', __('receivable.err_closed_no_date_edit'));

                return;
            }
        }

        // 미러링(saved 훅 → FinalPayment 생성)이 가드 예외를 던지면 RH 도 함께 롤백 → 고아 RH 방지.
        try {
            ReceivableHistory::$manualDepositRate = $manualRate;
            DB::transaction(function () use ($payload, $manualRate) {
                if ($this->historyEditId) {
                    $row = ReceivableHistory::find($this->historyEditId);
                    $row?->fill($payload);
                    // 환율만 고친 저장은 회수 줄에 바뀐 칸이 없을 수 있다 — 그러면 saved 훅이 안 돌아 입금 줄에 반영되지 않는다.
                    if ($row && $manualRate !== null && ! $row->isDirty()) {
                        $row->exchange_rate = $manualRate;
                    }
                    $row?->save();
                } else {
                    ReceivableHistory::create($payload);
                }
            });
        } catch (\DomainException $e) {
            $this->addError('hMethod', $e->getMessage());

            return;
        } catch (\Illuminate\Database\QueryException $e) {
            // DB 제약(금액 overflow 등)이 미러링을 뚫고 온 경우 — 500 대신 친절 안내.
            \Log::warning('ReceivableHistory save QueryException', ['msg' => $e->getMessage()]);
            $this->addError('hMethod', __('receivable.save_failed'));

            return;
        } finally {
            ReceivableHistory::$manualDepositRate = null;   // 그 저장 한 번만 — 실패해도 남기지 않는다
        }

        session()->flash('panel_success', $this->historyEditId ? __('receivable.saved_edit') : __('receivable.saved_add'));
        $this->resetHistoryForm();
        unset($this->selectedVehicle, $this->vehicles, $this->summary);
    }

    /**
     * 「받았음」 — 임포트 정리분을 실제 수령으로 청산한다 (jin 2026-09-10).
     *
     * 사람이 두 동작을 순서 맞춰 하던 것을 **한 트랜잭션**으로 묶는다:
     *   ① 회수이력 「현금」 생성  ② 「기타」 줄을 그만큼 차감(전액이면 삭제)
     *
     * 🔑 **버튼의 존재 이유는 「원자성」이다.** 사람이 손으로 두 단계를 하면 그 사이가 위험하다 —
     *    「기타」를 먼저 지우면 미수가 살아나 v5 규칙(「출고일 + 완납」)이 깨지고 **거래완료가
     *    판매중으로 떨어진다**. 거기서 두 번째 단계를 잊으면 그 상태가 그대로 남는다.
     *    ⚠️ 이 메서드 안에서는 **순서가 결과를 안 바꾼다**(한 트랜잭션 + 끝에 refreshCaches 로 최종 확정).
     *       일부러 뒤집어 돌려봐도 결과가 같았다 — 「현금 먼저」는 의도를 드러내는 배치일 뿐이다.
     * 🔑 **현금(cash)을 쓰는 이유** = 「입금(deposit)」은 판매 잔금 미러를 만들어 2차 마감 차량에서
     *    `FinalPayment::creating` 가드에 막힌다(실측 대상 317 중 228 이 마감). 현금은 회수이력이
     *    직접 미수를 깎아 잔금을 안 만들므로 마감 차량에서도 된다 — 화면 안내도 그렇게 돼 있다.
     * 🧾 회계는 안 움직인다 — 매출은 판매 시점에 이미 인식됐고, 「기타」도 「현금」도 똑같이
     *    실입금 KRW 에 들어간다(`sale_received_krw_accumulated`). 바뀌는 것은 **기록의 뜻**뿐이다.
     */
    public function openSettleImport(int $historyId): void
    {
        $h = ReceivableHistory::find($historyId);
        if (! $h || $h->vehicle_id !== $this->selectedVehicleId) {
            return;
        }
        $this->settleHistoryId = $h->id;
        $this->settleAmount = (string) (float) $h->amount;   // 기본 = 전액
        $this->settleDate = now()->toDateString();
        $this->resetValidation();
    }

    public function closeSettleImport(): void
    {
        $this->settleHistoryId = null;
        $this->settleAmount = '';
        $this->settleDate = '';
        $this->resetValidation();
    }

    public function settleImportCleared(): void
    {
        $h = ReceivableHistory::find($this->settleHistoryId);
        // 🔒 표식이 붙은 행만 — 사람이 넣은 「기타」를 이 버튼으로 지우게 두지 않는다.
        if (! $h || $h->vehicle_id !== $this->selectedVehicleId
            || ! ReceivableHistory::query()->importCleared()->whereKey($h->id)->exists()) {
            $this->closeSettleImport();

            return;
        }

        $this->validate([
            'settleAmount' => ['required', 'numeric', 'gt:0', 'lte:'.(float) $h->amount],
            'settleDate' => ['required', 'date'],
        ], [], [
            'settleAmount' => __('receivable.field.amount_attr'),
            'settleDate' => __('receivable.field.date'),
        ]);

        $amount = (float) $this->settleAmount;
        $vehicleId = $h->vehicle_id;

        DB::transaction(function () use ($h, $amount) {
            // ① 실제 수령 — 현금
            ReceivableHistory::create([
                'vehicle_id' => $h->vehicle_id,
                'method' => 'cash',
                'amount' => $amount,
                'collected_at' => $this->settleDate,
                'collector_id' => auth()->id(),
                'note' => __('receivable.import_cleared_settled_note'),
            ]);

            // ② 「기타」 줄 차감 — 전액이면 삭제(그 순간 목록에서 빠진다), 부분이면 남은 금액만 남긴다.
            if ($amount >= (float) $h->amount) {
                $h->delete();
            } else {
                $h->amount = (float) $h->amount - $amount;
                $h->save();
            }
        });

        // 두 훅이 각각 캐시를 갱신하지만, 최종 상태로 한 번 더 확정한다(refreshCaches 가 스스로 refresh 한다).
        Vehicle::find($vehicleId)?->refreshCaches();

        $this->closeSettleImport();
        unset($this->selectedVehicle, $this->vehicles, $this->summary, $this->importClearedTotals, $this->hasImportCleared);
        session()->flash('panel_success', __('receivable.import_cleared_settled'));
    }

    public function deleteHistory(int $historyId): void
    {
        $h = ReceivableHistory::find($historyId);
        if (! $h || $h->vehicle_id !== $this->selectedVehicleId) {
            return;
        }

        // 미러 삭제 cascade — 연결된 final_payment 가 재무확정(confirmed)이면 FinalPayment::deleting 이
        //   DomainException 을 던진다. try/catch 없으면 500 Ignition(jin 2026-07-08 채권 500 정체).
        //   ⚠️ RH::deleted 훅은 RH 삭제 後 FP 삭제 → 트랜잭션으로 감싸야 FP 실패 시 RH 도 롤백(고아 방지).
        $vehicle = $h->vehicle;
        $unpaidBefore = (float) ($vehicle?->sale_unpaid_amount ?? 0);
        try {
            DB::transaction(function () use ($h) {
                $h->delete();   // saved/deleted 이벤트가 final_payment 미러링 + 캐시 갱신 처리
            });
        } catch (\DomainException $e) {
            session()->flash('panel_error', $e->getMessage());

            return;
        } catch (\Illuminate\Database\QueryException $e) {
            \Log::warning('ReceivableHistory delete QueryException', ['id' => $historyId, 'msg' => $e->getMessage()]);
            session()->flash('panel_error', __('receivable.delete_failed'));

            return;
        }
        // 🧾 입금을 지워 미수가 되살아났으면 확정 전 정산 정리(2026-10-23 — 차량 패널·재무처리와 같은 단일 출처).
        $msg = __('receivable.deleted');
        if ($vehicle && $unpaidBefore <= 0) {
            $r = $vehicle->reconcileSettlementsAfterUnpaidRevived();
            if ($r['removed'] > 0) {
                $msg .= ' '.__('transfer.msg.settlement_pending_removed', ['count' => $r['removed']]);
            }
        }
        unset($this->selectedVehicle, $this->vehicles, $this->summary);
        session()->flash('panel_success', $msg);
    }

    /**
     * 과입금 → 적립금 전환 (jin 2026-07-09).
     *
     * 초과분을 바이어 **적립금(EARNED)** 으로 옮기고 미수를 0 으로 만든다.
     */
    public function convertOverpayToSavings(): void
    {
        $this->resolveOverpay(self::OVERPAY_TO_SAVINGS);
    }

    /**
     * 과입금 → 잡손실 전환 (jin 2026-09-09).
     *
     * 초과분을 **회사 몫**으로 돌리고 미수를 0 으로 만든다. 바이어에게 크레딧을 주지 않는다.
     *
     * 🧭 왜 필요한가 — 바이어들이 송금 수수료 명목으로 조금씩 더 보내서 금액이 몇십 단위로 남는다.
     *    우리가 수수료를 떠안은 것도 있으니 그 잔돈은 돌려줄 돈이 아니라 회사 돈이다. 적립금으로
     *    돌리면 「나중에 쓸 수 있는 바이어 크레딧」이 되어 뜻이 달라진다.
     *
     * 🚫 「누적 셀러부담액」 카드와 상계하지 않는다(jin 2026-09-09 확인) — 그 카드는 영업이 바이어에게
     *    «이만큼 떠안았다»고 들이미는 협상 숫자라, 여기서 깎으면 그 용도가 무너진다.
     */
    public function convertOverpayToMiscLoss(): void
    {
        $this->resolveOverpay(self::OVERPAY_TO_MISC_LOSS);
    }

    /**
     * 과입금 → 회사이익 전환 (jin 2026-10-16 «B 맞아»).
     *
     * 잡손실과 같은 배관(잔금 감액 → 원장 되돌림 → 회수이력 한 줄)이지만 **뜻이 다르다** — 잡손실은 「기록만」이고
     * 회사이익은 관리자 대시보드 회사 순이익에 「과입금 회사이익 +N」 줄로 **더해진다**(`admin/dashboard` computeCompanyProfit).
     * 월결산 알림톡·월정산 카드는 정산 단위라 안 들어간다(화면 하나에만 반영 — 그 비대칭은 jin 이 알고 골랐다).
     */
    public function convertOverpayToCompanyIncome(): void
    {
        $this->resolveOverpay(self::OVERPAY_TO_COMPANY_INCOME);
    }

    /**
     * 과입금 정리 **단일 출처** — 두 버튼이 이 하나를 쓴다 (2026-09-09 통합).
     *
     * ① 초과분만큼 확정 잔금(FinalPayment) 감액 → received 감소 → 미수 0.
     *    정산 paid 여부와 무관하게 회계 잠금을 시스템 우회($allowConfirmedMutation)로 감액한다.
     *    감액 자체(amount old→new)는 FinalPayment::updated 훅이 AuditLog 로 자동 기록.
     * ② 🚨 **되돌아온 현금을 바이어 현금 원장에서 뺀다.**
     * ③ 갈림 — 적립금: buyer×currency 풀에 EARNED / 잡손실: 회수이력 `misc_loss` 행.
     * ④ 전환 사실을 Vehicle 단위 AuditLog 로 기록.
     *
     * 권한 = canConfirmFinance (관리·재무·업무관리자·admin/super) — 채권관리 진입 권한과 동일 범위.
     * 메모: 정산 마진은 판매가 기준이라 과입금 전환은 이미 지급된 정산금에 영향 없음.
     * 안전장치: 초과분이 확정 잔금 총액을 넘으면(기타회수 등 다른 출처 과입금) 자동 처리 대신 차단(수동 확인).
     */
    private function resolveOverpay(string $mode): void
    {
        $user = auth()->user();
        abort_unless((bool) $user?->canConfirmFinance(), 403);

        $vehicle = $this->selectedVehicle;
        if (! $vehicle) {
            return;
        }

        $isForeign = $vehicle->currency !== 'KRW';
        $excess = round(-$vehicle->sale_unpaid_amount, $isForeign ? 2 : 0);

        if ($excess <= 0) {
            session()->flash('panel_error', __('receivable.overpay.not_overpaid'));

            return;
        }
        // 적립금은 받을 주체가 필요하다. 잡손실은 회사 몫이라 바이어가 없어도 성립하지만,
        //   원장 정리(②)를 위해서도 바이어가 있는 게 정상이라 두 경로 모두 같은 조건을 쓴다.
        if (! $vehicle->buyer_id) {
            session()->flash('panel_error', __('receivable.overpay.no_buyer'));

            return;
        }

        // 2차 정산 마감(closed) 후 — **사유를 쓰면 통과**한다 (jin 2026-08-26).
        //
        // 🔑 원래는 무조건 차단이었다. 그건 이 버튼을 만든 2026-07-09 의 규칙이고,
        //    **2026-07-24 정산 락 개편에서 「마감 후엔 사유를 남기고 정정」으로 완화**됐는데
        //    이 소비자만 안 따라왔다(`FinalPayment::updating` 은 그때 토큰 방식으로 갱신됐다).
        //    그래서 잠금을 풀어도 이 버튼은 안 열렸다 — 여긴 토큰을 안 보기 때문이다.
        //
        // ⚠️ 마감 전에는 사유를 묻지 않는다. 개편의 요지가 «마감 전 자유 수정»이라
        //    거기에 마찰을 더하면 취지에 역행한다.
        // 🚫 승인 사다리는 두지 않는다(jin) — 사유만 남기고 본인이 진행한다.
        //    두 경로가 **같은 게이트**를 쓴다 — 잡손실이 더 느슨하면 그쪽으로 우회하게 된다.
        $closed = $vehicle->hasClosedSecondarySettlement();
        $reason = trim($this->overpayReason);
        if ($closed) {
            if (! $user->canApprove()) {
                session()->flash('panel_error', __('receivable.overpay.closed_denied'));

                return;
            }
            if (mb_strlen($reason) < VehicleLedgerUnlockService::MIN_REASON_LENGTH) {
                session()->flash('panel_error', __('receivable.overpay.reason_required',
                    ['n' => VehicleLedgerUnlockService::MIN_REASON_LENGTH]));

                return;
            }
        }

        // 확정 잔금(최근 입력분부터)으로 초과분 커버 — 마지막 입금이 초과분인 게 일반적.
        //   초과분이 확정 잔금 총액을 넘으면(기타회수/이체 등 다른 출처) 안전 차단.
        //   transfer 연결 잔금(append-only)은 감액 대상 제외 — 커버 못 하면 exceeds_confirmed 로 걸림.
        $confirmedFps = $vehicle->finalPayments()
            ->whereNotNull('confirmed_at')
            ->whereNull('transfer_id')
            ->where('amount', '>', 0)
            ->orderByDesc('id')
            ->get();
        if ($excess > (float) $confirmedFps->sum('amount') + 0.001) {
            session()->flash('panel_error', __('receivable.overpay.exceeds_confirmed'));

            return;
        }

        try {
            DB::transaction(function () use ($vehicle, $confirmedFps, $excess, $user, $closed, $reason, $mode, $isForeign) {
                // 감액 전 원장 잔액 — ②에서 「얼마가 되돌아왔나」를 이 차이로 구한다.
                $cashBefore = $this->ledgerBalanceOf($vehicle);

                // ① 초과분만큼 확정 잔금 감액 (큰 것부터, 회계 잠금 시스템 우회)
                $remaining = $excess;
                FinalPayment::$allowConfirmedMutation = true;
                try {
                    foreach ($confirmedFps as $fp) {
                        if ($remaining <= 0.001) {
                            break;
                        }
                        $cut = min((float) $fp->amount, $remaining);
                        $newAmount = (float) $fp->amount - $cut;
                        $fp->update(['amount' => $newAmount]);
                        // 미러 deposit 회수이력 금액도 동기화 (query builder — 이벤트/루프 없음, 목록 표시 정합).
                        ReceivableHistory::where('final_payment_id', $fp->id)
                            ->where('method', 'deposit')
                            ->update(['amount' => $newAmount]);
                        $remaining -= $cut;
                    }
                } finally {
                    FinalPayment::$allowConfirmedMutation = false;
                }

                // ② 🚨 되돌아온 현금을 원장에서 뺀다 — 이게 없으면 **이중 크레딧**이다.
                //
                //    잔금을 감액하면 `FinalPayment::updated` → `reallocateIfTracked` 가 배분을 줄이고,
                //    그만큼 현금이 바이어 지갑으로 **되돌아온다**. 그 상태로 적립금까지 주면 과입금 30 에
                //    크레딧이 60 이 된다(2026-09-09 재현 실측). 잡손실이면 「회사 돈」이라는 말 자체가 거짓이 된다.
                //
                //    🧭 되돌아온 금액을 배분 계산을 다시 짜서 구하지 않고 **잔액 차이**로 구한다 —
                //       그래야 배분 규칙이 바뀌어도 따라온다(공식을 옮겨 적지 않는다, SKILLS §8 #45).
                //    ⚠️ 원장을 안 쓰거나(토글 OFF·KRW·바이어 없음) 원장 밖에서 확정된 잔금이면 차이가
                //       0 이라 아무 행도 안 생긴다 — 2026-09-07 에 고친 「원장 밖 돈은 원장 밖에」가 유지된다.
                //    ⚠️ FIFO 라 되돌아온 그 입금이 아니라 **가장 오래된 입금**에서 빠질 수 있다.
                //       총액은 같으므로 정상이다 — 「엉뚱한 입금에서 빠졌다」고 고치지 말 것.
                $returned = round($this->ledgerBalanceOf($vehicle) - $cashBefore, 2);
                if ($returned > 0.005) {
                    $fee = BuyerCashFee::create([
                        'buyer_id' => $vehicle->buyer_id,
                        'currency' => $vehicle->currency,
                        'kind' => BuyerCashFee::KIND_OVERPAY,
                        'charged_date' => today(),
                        'amount' => $returned,
                        'note' => __('receivable.overpay.ledger_note', ['plate' => $vehicle->vehicle_number]),
                        'created_by' => $user->id,
                    ]);
                    // 모자라면 던진다 → 트랜잭션 통째 롤백(감액도 되돌아간다).
                    app(BuyerCashService::class)->chargeFee($fee);
                }

                // ③ 갈림 — 적립금(바이어 크레딧) / 잡손실(기록만) / 회사이익(대시보드 회사 순이익에 더함)
                if ($mode === self::OVERPAY_TO_SAVINGS) {
                    $vehicle->syncSavingsDeposit($excess);
                } else {
                    // 잡손실·회사이익 — 회수이력에 항목으로 남긴다(회계실사 매칭용). 미수 계산에서는 제외된다
                    //   (`Vehicle::MIRRORED_RECEIVABLE_METHODS`) — 안 그러면 0 으로 만든 미수가 다시 음수가 된다.
                    ReceivableHistory::create([
                        'vehicle_id' => $vehicle->id,
                        'collected_at' => today(),
                        // 🐛 2026-10-26 — `$user->salesman?->id` 를 넣고 있었다. collector_id 는 **users.id** 인데 Salesman id 가 들어가
                        //    10-14 명부 확장으로 재무·관리도 Salesman 으로 미러된 뒤 일반사용자의 전환이 전부 FK 오류(ssancarerp 박수정 5회).
                        //    업무관리자는 Salesman 이 없어 NULL 로 통과했다 — 「관리는 안 되고 업무관리자는 된다」의 정체.
                        'collector_id' => $user->id,
                        'method' => $mode,   // 'misc_loss' | 'company_income'
                        'amount' => $excess,
                        'exchange_rate' => $isForeign ? $vehicle->exchange_rate : null,
                        'note' => $mode === self::OVERPAY_TO_COMPANY_INCOME ? __('receivable.overpay.company_income_note') : __('receivable.overpay.misc_loss_note'),
                    ]);
                }

                // ④ 전환 사실 감사로그 (잔금 감액 old→new 는 FinalPayment::updated 가 별도 기록)
                AuditLog::create([
                    'user_id' => $user->id,
                    'auditable_type' => Vehicle::class,
                    'auditable_id' => $vehicle->id,
                    'action' => match ($mode) {
                        self::OVERPAY_TO_SAVINGS => 'overpay_converted_to_savings',
                        self::OVERPAY_TO_COMPANY_INCOME => 'overpay_converted_to_company_income',
                        default => 'overpay_converted_to_misc_loss',
                    },
                    'column_name' => $mode === self::OVERPAY_TO_SAVINGS ? 'savings_earned' : $mode,
                    // 마감 후 전환이면 사유를 남긴다 — 「왜 지급 끝난 차를 건드렸나」가 여기서만 보인다.
                    'old_value' => $closed ? mb_substr($reason, 0, 500) : null,
                    'new_value' => $vehicle->currency.' '.$excess,
                    'ip_address' => request()?->ip(),
                ]);
            });
        } catch (\Throwable $e) {
            \Log::warning('resolveOverpay failed', ['vehicle' => $vehicle->id, 'mode' => $mode, 'msg' => $e->getMessage()]);
            // DomainException 은 «사람에게 보여주려고» 만든 문장이다(현금 부족·마감 등). 일반 실패로
            //   덮으면 원인이 화면에서 사라져 「그냥 안 된다」가 된다 — 2026-09-07 현금 원장 건이 그랬다.
            session()->flash('panel_error', $e instanceof \DomainException
                ? $e->getMessage()
                : __('receivable.overpay.failed'));

            return;
        }

        $this->overpayReason = '';
        unset($this->selectedVehicle, $this->vehicles, $this->summary);
        $amountLabel = $vehicle->currency.' '.number_format($excess, $isForeign ? 2 : 0);
        session()->flash('panel_success', match ($mode) {
            self::OVERPAY_TO_SAVINGS => __('receivable.overpay.done', ['amount' => $amountLabel]),
            self::OVERPAY_TO_COMPANY_INCOME => __('receivable.overpay.done_company_income', ['amount' => $amountLabel]),
            default => __('receivable.overpay.done_misc_loss', ['amount' => $amountLabel]),
        });
    }

    /**
     * 그 차량 바이어·통화의 원장 남은 현금 — 원장을 안 쓰는 경우는 0 을 준다.
     *
     * 🔑 0 을 주면 위 ②의 「잔액 차이」가 자동으로 0 이 되어 아무 행도 안 생긴다.
     *    조건을 `BuyerCashService::gated()` 와 나란히 두지 않고 여기서 다시 판단하는 이유 =
     *    거긴 **잔금 1건**을 보는 판정이고 여긴 **바이어 지갑**을 보는 조회라 대상이 다르다.
     */
    private function ledgerBalanceOf(Vehicle $vehicle): float
    {
        if (! Setting::buyerCashEnabled() || ! $vehicle->buyer_id || ! BuyerCashService::currencyInLedger($vehicle->buyer_id, $vehicle->currency)) {
            return 0.0;
        }

        return BuyerCashReceipt::balanceFor($vehicle->buyer_id, $vehicle->currency);
    }

    public function resetHistoryForm(): void
    {
        $this->historyEditId = null;
        $this->hCollectedAt = now()->format('Y-m-d');
        $this->hCollectorId = (string) (auth()->id() ?? '');
        $this->hMethod = 'deposit';
        $this->hAmount = '';
        $this->hExchangeRate = '';
        $this->hNote = '';
        $this->resetValidation();
    }

    /**
     * 분류 탭 SQL — 단일 출처 (jin 2026-08-20).
     * 목록·탭 카운트·대시보드 카드가 **같은 정의**를 쓰게 한다. 조건을 옮겨 적으면 갈린다(SKILLS §8 #44).
     *
     * ⚠️ '' (채권 전체) 의 뜻이 바뀌었다 — 구: 판매된 차 전부(완납 포함 250대) / 신: **잔금 남은 차 전부**(76대).
     *    채권 화면의 「전체」가 완납까지 세면 선적전+선적후와 안 맞아 보인다(jin 지적). 완납은 별도 탭으로 뺐다.
     */
    public static function applyClassification($q, string $classification)
    {
        return match ($classification) {
            // 채권 전체 = 유예 + 선적전 + 선적후. 세 탭의 합이 이 숫자와 정확히 맞는다.
            '' => $q->where('sale_unpaid_amount_krw_cache', '>', 0),

            // 결제대기(유예) — 잔금은 남았지만 판매일+유예일 미경과. 채권 총액에선 빠지지만 행방은 보여야 한다.
            'grace' => $q->where('sale_unpaid_amount_krw_cache', '>', 0)->onlyReceivableGrace(),

            // 미수 분류 — pivot=「이미 떠났나」 = 출고일 또는 B/L (jin 2026-07-18 → 08-20).
            //   ⚠️ 조건을 여기 옮겨 적지 말 것 — Vehicle::scopeDeparted/notDeparted 단일 출처(SKILLS §8 #45).
            'before_shipping' => $q->notDeparted()
                ->where('sale_unpaid_amount_krw_cache', '>', 0)
                ->excludeReceivableGrace(),
            'after_shipping' => $q->departed()
                ->where('sale_unpaid_amount_krw_cache', '>', 0),

            'deposit' => $q->where('savings_used', '>', 0),

            // 완납 — 회수이력 조회용(실측 heymanerp 174대 중 81대가 회수이력 보유)+ **초과입금 5대**가
            //   여기 묻혀 있다(미수 음수 = 돌려줘야 할 돈). 목록에서 빨강으로 표시한다.
            'paid_up' => $q->where(fn ($q2) => $q2
                ->where('sale_unpaid_amount_krw_cache', '<=', 0)
                ->orWhereNull('sale_unpaid_amount_krw_cache')),

            /*
             * 🚫 **미수 조건을 걸지 않는다** — 매입취소 카드 전용 (jin 2026-09-14).
             *
             * 관리자 대시보드 「매입취소」 카드는 **취소된 차 전부**를 센다. 그런데 링크가 기본 분류
             * (`''` = 미수 > 0)로 열려서 **위약금을 다 받은 차(취소완료)가 목록에서 통째로 사라졌다** —
             * 카드 라벨이 약속한 집합과 달랐다. 이 값으로 들어오면 취소 필터만 걸고 미수는 안 본다.
             * ⚠️ `default` 에 기대지 않고 이름을 붙였다 — 기대면 다음 사람이 우연인 줄 안다.
             */
            'cancelled_all' => $q,

            default => $q,
        };
    }

    /**
     * 공통 쿼리 빌더 — 목록 / 필터링.
     *
     * @param  bool  $withClassification  false = 분류 탭을 빼고(탭 카운트·KPI 분모용)
     */
    private function buildQuery(bool $withClassification = true)
    {
        return Vehicle::query()
            // 큐 16 — sales_channel 단일화로 채널 필터 제거.
            // 채권관리는 판매단계 이후 차량만 (sale_price > 0)
            ->where('sale_price', '>', 0)
            // 선박명(VSL)·컨테이너번호로도 찾을 수 있어야 한다 (jin 2026-07-29) —
            // "그 배에 실린 차들 미수" 처럼 선적 단위로 채권을 묻는 흐름. 차량목록 검색과 같은 기준.
            // 차대번호(VIN)도 같은 칸에서 찾는다 (jin 2026-08-28) — 바이어가 차대번호로 문의하는데
            //   채권관리에서만 안 찾아져 실무자가 차량관리를 거쳐 오고 있었다.
            //   ⚠️ 차량관리는 숫자·코드 충돌 때문에 VIN 을 별도 칸으로 뒀지만, 채권관리는 검색칸이
            //      하나뿐이라 통합한다. 끝 6자리 같은 짧은 입력은 다른 컬럼과도 부분 매칭될 수 있다.
            ->when(SearchTerm::of($this->search), fn ($q) => $q->where(fn ($q2) => $q2
                ->where('vehicle_number', 'like', SearchTerm::like($this->search))
                ->orWhere('brand', 'like', SearchTerm::like($this->search))
                ->orWhere('vessel_name', 'like', SearchTerm::like($this->search))
                ->orWhere('container_number', 'like', SearchTerm::like($this->search))
                ->orWhere('nice_reg_vin', 'like', SearchTerm::like($this->search))
            ))
            ->when($this->dateFrom, fn ($q) => $q->where('purchase_date', '>=', $this->dateFrom))
            ->when($this->dateTo, fn ($q) => $q->where('purchase_date', '<=', $this->dateTo))
            ->when($this->salesmanFilter, fn ($q) => $q->where('salesman_id', $this->salesmanFilter))
            ->when($this->buyerFilter, fn ($q) => $q->where(function ($q2) {
                $q2->where('buyer_id', $this->buyerFilter)
                   ->orWhere('export_buyer_id', $this->buyerFilter);
            }))
            ->when($this->progressFilter, fn ($q) => $q->where('progress_status_cache', $this->progressFilter))
            ->when($this->riskFilter, fn ($q) => $q->where('receivable_risk', $this->riskFilter))
            ->when($this->dealFilter !== '' && Setting::b2bPartnersEnabled(), fn ($q) => $q->dealType($this->dealFilter))
            // 🚢 운항 토글 — 차량관리와 같은 판정(선적일+ETA, 오늘 기준). 단일 출처 Vehicle::scopeSailing.
            ->when(in_array($this->sailingFilter, Vehicle::SAILING_PHASES, true), fn ($q) => $q->sailing($this->sailingFilter))
            // 매입취소 필터 — 취소차도 위약금(sale_price)이 채권으로 잡히므로 기본은 함께 노출, 필터로 분리.
            ->when($this->cancelFilter === 'cancelled', fn ($q) => $q->where('cancel_status', '!=', Vehicle::CANCEL_NONE))
            ->when($this->cancelFilter === 'normal', fn ($q) => $q->where('cancel_status', Vehicle::CANCEL_NONE))
            // 과입금 = 돌려줄 돈. 채권관리 배너·전환 버튼과 같은 기준(`< 0`)을 쓴다.
            //   🚫 차량 편집 판매탭의 `<= -1` 을 쓰지 말 것 — 두 화면이 -0.5 를 다르게 판정하게 된다.
            ->when($this->cancelFilter === 'overpaid', fn ($q) => $q->where('sale_unpaid_amount_krw_cache', '<', 0))
            // 임포트 정리분 (jin 2026-09-10) — **화면상 완납인데 실제로는 안 받은 돈**이 있는 차.
            //   2026-08-28 소급 적재가 미납을 회수이력 「기타」로 적어 미수를 0 으로 눕혔다.
            //   🔑 분류 탭이 아니라 **여기(드롭박스)** 에 둔다 — 탭은 KPI·합계를 안 타는데(buildQuery(false))
            //      드롭박스는 탄다. 그래서 바이어를 함께 고르면 「이 바이어한테 얼마」가 바로 나온다.
            //   🔑 표식 = ReceivableHistory::scopeImportCleared 단일 출처(전환 명령이 같은 행을 본다).
            ->when($this->cancelFilter === 'import_cleared',
                fn ($q) => $q->whereHas('receivableHistories', fn ($h) => $h->importCleared()))
            // 미납률 30/50/70%↑ 필터는 receivable_risk 캐시 컬럼 매핑으로 대신.
            // 정확한 ratio 슬라이더 필요 시 raw SQL로 확장 가능 (현재는 카테고리 매핑으로 충분).
            ->when($this->unpaidRatioMin === '30', fn ($q) => $q->whereIn('receivable_risk', ['caution', 'danger', 'critical']))
            ->when($this->unpaidRatioMin === '50', fn ($q) => $q->whereIn('receivable_risk', ['danger', 'critical']))
            ->when($this->unpaidRatioMin === '70', fn ($q) => $q->where('receivable_risk', 'critical'))
            // 미수 분류 탭 — applyClassification 단일 출처(위). 조건을 여기 옮겨 적지 말 것.
            ->when($withClassification, fn ($q) => self::applyClassification($q, $this->classification));
    }

    /**
     * 드롭박스에 「임포트 정리분」을 노출할지 — **대상이 있을 때만** (jin 2026-09-10).
     * 소급 적재를 한 회사에만 생기는 상태다. 회사별 분기를 코드에 박지 않고,
     * 다 받아 정리하면 선택지가 저절로 사라진다(SKILLS §8 #67).
     */
    #[Computed]
    public function hasImportCleared(): bool
    {
        return ReceivableHistory::query()->importCleared()->exists();
    }

    /**
     * 「임포트 정리분」 합계 — **목록과 같은 조건**으로 통화별 합산 (jin 2026-09-10).
     *
     * 미수는 0 이라 KPI 카드엔 한 푼도 안 잡힌다. 청구하려면 이 숫자가 필요하다.
     * 🔑 바이어·담당자·검색을 그대로 타므로 **바이어를 고르면 그 바이어에게 받을 금액**이 나온다.
     * 🚫 통화를 섞어 더하지 않는다 — USD 와 EUR 를 합치면 아무 뜻이 없는 숫자가 된다.
     */
    #[Computed]
    public function importClearedTotals(): array
    {
        if ($this->cancelFilter !== 'import_cleared') {
            return [];
        }

        return ReceivableHistory::query()->importCleared()
            ->whereIn('vehicle_id', $this->buildQuery()->select('vehicles.id'))
            ->join('vehicles', 'vehicles.id', '=', 'receivable_histories.vehicle_id')
            ->selectRaw('vehicles.currency as cur, SUM(receivable_histories.amount) as total,'
                .' COUNT(DISTINCT vehicles.id) as cars')
            ->groupBy('vehicles.currency')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($r) => ['cur' => $r->cur, 'total' => (float) $r->total, 'cars' => (int) $r->cars])
            ->all();
    }

    /**
     * 큐 10 확장 — G3 분류별 카운트 (탭 라벨 N건 표시).
     * buildQuery 전 단계의 base (sale_price > 0)에서 분류 SQL만 분기.
     */
    public function getClassificationCountsProperty(): array
    {
        // 🐛 구버전은 자체 base(필터 없음)를 써서 **탭 숫자와 목록이 어긋났다** (jin 2026-08-20 발견).
        //    탭엔 「선적전 23」이 떠 있는데 눌러 들어가면 20건 — 기간 필터를 탭만 안 탔기 때문.
        //    이제 buildQuery(false) = 분류만 뺀 같은 필터를 공유한다. 눌렀을 때 그 숫자가 그대로 나온다.
        $counts = [];
        foreach (['', 'grace', 'before_shipping', 'after_shipping', 'deposit', 'paid_up'] as $key) {
            $counts[$key === '' ? 'all' : $key] = self::applyClassification($this->buildQuery(false), $key)->count();
        }

        return $counts;
    }
}; ?>

<div wire:poll.30s>
<div class="flex h-full flex-col gap-4 p-3 md:p-6">

    {{-- 헤더 — 모바일 세로 스택, 데스크탑 좌우 분리 --}}
    <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h2 class="text-xl font-bold text-gray-800">{{ __('receivable.title') }}</h2>
            <p class="text-xs text-gray-500 mt-1">{{ __('receivable.subtitle') }}</p>
        </div>
        <div class="flex items-center gap-3">
            <select wire:model.live="perPage" class="input-filter">
                <option value="10">{{ __('common.per_page', ['count' => 10]) }}</option>
                <option value="30">{{ __('common.per_page', ['count' => 30]) }}</option>
                <option value="50">{{ __('common.per_page', ['count' => 50]) }}</option>
                <option value="100">{{ __('common.per_page', ['count' => 100]) }}</option>
            </select>
            <div class="hidden whitespace-nowrap text-xs text-gray-400 sm:block">{{ __('receivable.admin_only') }}</div>
        </div>
    </div>

    {{-- 큐 16 — 채널 탭 제거 (단일 채널). --}}

    {{-- 큐 10 확장 — G3 미수 분류 탭 (회의록 v5 §G3, 사용자 결정 2026-05-18) --}}
    @php $cc = $this->classificationCounts; @endphp
    <div class="card -mb-1 flex flex-wrap items-center gap-2 overflow-x-auto py-2">
        <button wire:click="$set('classification', '')"
                class="tab-pill {{ $classification === '' ? 'is-active' : '' }}">
            {{ __('receivable.tab.all') }} <span class="pill-count">{{ $cc['all'] }}</span>
        </button>
        <button wire:click="$set('classification', 'grace')"
                class="tab-pill {{ $classification === 'grace' ? 'is-active' : '' }}">
            {{ __('receivable.tab.grace') }} <span class="pill-count">{{ $cc['grace'] }}</span>
        </button>
        <button wire:click="$set('classification', 'before_shipping')"
                class="tab-pill {{ $classification === 'before_shipping' ? 'is-active' : '' }}">
            {{ __('receivable.tab.before_shipping') }} <span class="pill-count">{{ $cc['before_shipping'] }}</span>
        </button>
        <button wire:click="$set('classification', 'after_shipping')"
                class="tab-pill {{ $classification === 'after_shipping' ? 'is-active' : '' }}">
            {{ __('receivable.tab.after_shipping') }} <span class="pill-count">{{ $cc['after_shipping'] }}</span>
        </button>
        <button wire:click="$set('classification', 'deposit')"
                class="tab-pill {{ $classification === 'deposit' ? 'is-active' : '' }}">
            {{ __('receivable.tab.deposit') }} <span class="pill-count">{{ $cc['deposit'] }}</span>
        </button>
        {{-- 완납 — 채권은 아니지만 회수이력 조회 + 초과입금(돌려줄 돈) 확인용 (jin 2026-08-20) --}}
        <button wire:click="$set('classification', 'paid_up')"
                class="tab-pill {{ $classification === 'paid_up' ? 'is-active' : '' }}">
            {{ __('receivable.tab.paid_up') }} <span class="pill-count">{{ $cc['paid_up'] }}</span>
        </button>
    </div>

    {{-- 탭 합계가 눈으로 닫히게 (jin 2026-08-20) — 「채권 전체 = 결제대기 + 선적전 + 선적후」.
         구 「전체」는 완납까지 세서 250 이었고, 선적전·선적후와 아귀가 안 맞아 보였다. --}}
    <p class="-mt-2 mb-1 text-[11px] text-gray-400">
        {{ __('receivable.tab_math', [
            'all' => $cc['all'], 'grace' => $cc['grace'],
            'before' => $cc['before_shipping'], 'after' => $cc['after_shipping'],
        ]) }}
        <span class="ml-1">· {{ __('receivable.period_note') }}</span>
    </p>

    {{-- 임포트 정리분을 골랐을 때 — **미수가 0 이라 KPI 엔 한 푼도 안 잡힌다.** 청구하려면 이 숫자가 필요하다.
         왜 완납인데 여기 있는지도 같이 적는다 — 안 적으면 사람이 멀쩡한 기록을 손본다(SKILLS §8 #60·#85). --}}
    @if($cancelFilter === 'import_cleared')
    <div class="card-sm -mt-1 mb-1 border-amber-200 bg-amber-50/60 text-[12px] text-amber-800">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            <span class="badge badge-amber">{{ __('receivable.import_cleared_badge') }}</span>
            {{-- 🚫 통화를 섞어 더하지 않는다 — 합치면 아무 뜻이 없는 숫자가 된다. --}}
            @foreach($this->importClearedTotals as $t)
            <span class="font-semibold">{{ $t['cur'] }} {{ number_format($t['total'], 2) }}</span>
            <span class="text-amber-700">({{ __('receivable.import_cleared_cars', ['n' => $t['cars']]) }})</span>
            @endforeach
            @if($this->importClearedTotals === [])
            <span>{{ __('receivable.import_cleared_empty') }}</span>
            @endif
        </div>
        <p class="mt-1 leading-relaxed">{{ __('receivable.import_cleared_note') }}</p>
    </div>
    @endif

    {{-- 초과입금 — 완납에 묻혀 아무도 못 보던 「돌려줄 돈」. 있을 때만 뜬다 (jin 2026-08-20). --}}
    @if($this->summary['overpaid_count'] > 0)
    <button type="button" wire:click="$set('classification', 'paid_up')"
            class="card-sm -mt-1 mb-1 flex w-full items-center gap-2 border-red-200 bg-red-50/50 text-left text-[12px] text-red-700 transition hover:bg-red-50">
        <span class="badge badge-red">{{ __('receivable.overpaid_badge') }}</span>
        {{ __('receivable.overpaid_note', [
            'count' => number_format($this->summary['overpaid_count']),
            'amount' => number_format($this->summary['overpaid_krw']),
        ]) }}
    </button>
    @endif

    {{-- 통화 선택 — 재환산 없이 그 통화 차량의 판매시점 원금액 (전체=₩ 환산). 목록은 그대로 (jin 2026-07-16). --}}
    {{-- 외화가 1종이어도 「전체(₩) ↔ 그 통화」는 서로 다른 값이라 고를 이유가 있다(jin 2026-08-06).
         구 조건은 > 1(외화 2종 이상)이라 USD 만 쓰는 회사에서는 줄 자체가 안 보였다. --}}
    @if(count($this->currencyOptions) >= 1)
    <div class="mb-2 flex flex-wrap items-center gap-1.5">
        <span class="mr-1 text-xs text-gray-500">{{ __('receivable.currency_label') }}</span>
        <button wire:click="$set('displayCurrency', '')"
                class="tab-pill {{ $displayCurrency === '' ? 'is-active' : '' }}">{{ __('receivable.currency_all') }}</button>
        @foreach ($this->currencyOptions as $c)
        <button wire:click="$set('displayCurrency', '{{ $c }}')"
                class="tab-pill {{ $displayCurrency === $c ? 'is-active' : '' }}">{{ $c }}</button>
        @endforeach
    </div>
    @endif

    {{-- KPI 5개 (미수는 결제대기 제외, 결제대기는 별도 카드로 정합 표시 — jin 2026-07-06) --}}
    <div class="grid grid-cols-2 gap-3 xl:grid-cols-5">
        <div class="card">
            <div class="text-xs text-gray-500">{{ __('receivable.kpi.total_sale') }}</div>
            <div class="mt-1 text-2xl font-bold text-gray-800">{!! $this->fmtSummaryMoney($this->summary['total_sale_krw']) !!}</div>
            {{-- 모수 명시 (jin 2026-08-20) — 미수율의 분모에 **완납 차도 들어간다**는 걸 안 적으면
                 같은 17.1% 를 매번 다르게 읽게 된다. 실제로 대표 알림톡·화면이 어긋난 원인이었다. --}}
            <div class="mt-0.5 text-[11px] text-gray-400">
                {{ __('receivable.kpi.basis_note', [
                    'sold' => number_format($this->summary['sold_count']),
                    'unpaid' => number_format($this->summary['unpaid_count']),
                ]) }}
            </div>
        </div>
        @php
            // 통화 필터를 걸면 KPI 가 원화 환산이 아니라 그 통화 원금액이라(위 summary 주석),
            // % 도 "그 통화끼리" 의 비율이 된다. 숫자는 맞지만 원화 기준으로 오해하지 않게 기준을 붙인다(jin 2026-08-06).
            $ratioBasis = $this->summary['currency'] !== 'KRW'
                ? ' '.__('receivable.kpi.ratio_basis', ['cur' => $this->summary['currency']])
                : '';
        @endphp
        <div class="card">
            <div class="text-xs text-gray-500">{{ __('receivable.kpi.total_paid') }}</div>
            <div class="mt-1 text-2xl font-bold text-blue-600">{!! $this->fmtSummaryMoney($this->summary['total_paid_krw']) !!}</div>
            @if($this->summary['paid_ratio_pct'] !== null)
                <div class="mt-0.5 text-[11px] text-gray-400">{{ __('receivable.kpi.paid_ratio', ['pct' => $this->summary['paid_ratio_pct']]) }}{{ $ratioBasis }}</div>
            @endif
        </div>
        <div class="card">
            <div class="text-xs text-gray-500">{{ __('receivable.kpi.total_unpaid') }}</div>
            <div class="mt-1 text-2xl font-bold text-red-600">{!! $this->fmtSummaryMoney($this->summary['total_unpaid_krw']) !!}</div>
            @if($this->summary['unpaid_ratio_pct'] !== null)
                <div class="mt-0.5 text-[11px] font-medium text-red-400">{{ __('receivable.kpi.unpaid_ratio', ['pct' => $this->summary['unpaid_ratio_pct']]) }}{{ $ratioBasis }}</div>
            @endif
            {{-- 미납률 — 완납을 뺀 「미수 차량끼리」의 비율 (jin 2026-08-20).
                 미수율(완납 포함)과 뜻이 달라 라벨에 모수를 함께 적는다. 안 적으면 두 % 가 섞여 읽힌다. --}}
            @if($this->summary['default_ratio_pct'] !== null)
                <div class="mt-0.5 text-[11px] text-gray-400">
                    {{ __('receivable.kpi.default_ratio', [
                        'pct' => $this->summary['default_ratio_pct'],
                        'count' => number_format($this->summary['unpaid_count']),
                    ]) }}
                </div>
            @endif
            {{-- 대표 알림톡이 보내는 바로 그 두 % — 여기 없으면 카톡을 받고도 화면에서 대조할 수가 없다. --}}
            @if($this->summary['before_share_pct'] !== null && $this->summary['after_share_pct'] !== null)
                <div class="mt-0.5 text-[11px] text-gray-400">
                    {{ __('receivable.kpi.share_split', [
                        'before' => $this->summary['before_share_pct'],
                        'after' => $this->summary['after_share_pct'],
                    ]) }}
                </div>
            @endif
        </div>
        <div class="card">
            <div class="text-xs text-gray-500">{{ __('receivable.kpi.grace') }}</div>
            <div class="mt-1 text-2xl font-bold text-gray-500">{!! $this->fmtSummaryMoney($this->summary['grace_unpaid_krw']) !!}</div>
            <div class="mt-0.5 text-[11px] text-gray-400">{{ __('receivable.kpi.grace_hint', ['count' => $this->summary['grace_count']]) }}</div>
        </div>
        <div class="card">
            <div class="text-xs text-gray-500">{{ __('receivable.kpi.risk_count') }}</div>
            <div class="mt-1 text-2xl font-bold text-orange-600">{{ $this->summary['risk_count'] }}<span class="ml-1 text-sm font-normal text-gray-500">{{ __('receivable.unit_count') }}</span></div>
        </div>
    </div>

    {{-- 필터 바 --}}
    <div class="card flex flex-wrap items-center gap-2">
        {{-- 🔎 검색은 **버튼(또는 Enter)으로만** 돈다 (jin 2026-09-08).
             타이핑마다 서버 왕복이면 `LIKE '%…%'` 가 글자 수만큼 돌고, 이 화면은
             `wire:poll` 까지 겹친다. 다른 검색칸(차량·재고·바이어·정산)과 같은 형태다. --}}
        <x-erp.search-bar :placeholder="__('receivable.search_ph')" width="w-52" />
        <input type="date" wire:model="dateFrom" class="input-filter" />
        <span class="text-xs text-gray-400">~</span>
        <input type="date" wire:model="dateTo" class="input-filter" />
        {{-- 🔽 드롭박스콤보공용 (jin 2026-11-22 «지금 할 때 하는 게 낫지 않나») — 담당자도 치면서 찾는다. 비우면(×) 전체. --}}
        <x-erp.combobox wire:key="rcv-sm-filter-{{ $salesmanFilter }}" model="salesmanFilter" :options="$this->salesmen"
            :selected="$salesmanFilter" placeholder="{{ __('receivable.all_salesman') }}" class="w-40" deferred />
        {{-- 🔽 드롭박스콤보공용 (2026-11-22) — 바이어가 수백 명이라 치면서 찾는다. --}}
        <x-erp.combobox wire:key="rcv-buyer-filter-{{ $salesmanFilter }}-{{ $buyerFilter }}" model="buyerFilter" :options="$this->buyers"
            :selected="$buyerFilter" placeholder="{{ __('receivable.all_buyer') }}" class="w-44" deferred />
        <select wire:model="progressFilter" class="input-filter">
            <option value="">{{ __('receivable.all_progress') }}</option>
            @foreach (['판매중','판매완료','선적중','선적완료','통관중','통관완료','거래완료'] as $s)
            <option value="{{ $s }}">{{ __('domain.progress.'.$s) }}</option>
            @endforeach
        </select>
        <select wire:model="riskFilter" class="input-filter">
            <option value="">{{ __('receivable.all_risk') }}</option>
            <option value="grace">{{ __('receivable.risk.grace') }}</option>
            <option value="safe">{{ __('receivable.risk.safe') }}</option>
            <option value="caution">{{ __('receivable.risk.caution') }}</option>
            <option value="danger">{{ __('receivable.risk.danger') }}</option>
            <option value="critical">{{ __('receivable.risk.critical') }}</option>
        </select>
        <select wire:model="cancelFilter" class="input-filter">
            <option value="">{{ __('receivable.cancel.all') }}</option>
            <option value="cancelled">{{ __('receivable.cancel.only') }}</option>
            <option value="normal">{{ __('receivable.cancel.normal') }}</option>
            <option value="overpaid">{{ __('receivable.cancel.overpaid') }}</option>
            {{-- 대상이 있는 회사에서만 보인다 — 소급 적재를 한 회사에만 생기는 상태라
                 회사별 분기를 코드에 박을 필요가 없고, 다 받아 정리하면 저절로 사라진다(SKILLS §8 #67). --}}
            @if($this->hasImportCleared || $cancelFilter === 'import_cleared')
            <option value="import_cleared">{{ __('receivable.cancel.import_cleared') }}</option>
            @endif
        </select>
        <select wire:model="unpaidRatioMin" class="input-filter">
            <option value="">{{ __('receivable.ratio_all') }}</option>
            <option value="30">{{ __('receivable.ratio_min', ['percent' => 30]) }}</option>
            <option value="50">{{ __('receivable.ratio_min', ['percent' => 50]) }}</option>
            <option value="70">{{ __('receivable.ratio_min', ['percent' => 70]) }}</option>
        </select>
        {{-- 🏷️ 칩 = 행 뱃지와 같은 모양(jin 2026-11-20·11-22 통일) — 꺼짐 흐리게 · 켜짐 테두리. 주소(?…)는 그대로다. --}}
        {{-- 🚢 운항 토글 (jin 2026-10-26) — 차량관리와 같은 버튼. 숫자 = 그 단계의 미수 차 대수 · 미수 합계. --}}
        <div class="flex flex-wrap items-center gap-1 border-l border-gray-200 pl-3">
            @foreach([
                ['phase' => 'in_transit', 'icon' => '🚢', 'label' => __('domain.sailing.'.\App\Models\Vehicle::SAILING_IN_TRANSIT),
                 'badge' => 'bg-blue-100 text-blue-700'],
                ['phase' => 'arrived',    'icon' => '⚓', 'label' => __('domain.sailing.'.\App\Models\Vehicle::SAILING_ARRIVED),
                 'badge' => 'bg-emerald-100 text-emerald-700'],
            ] as $s)
            @php $isOn = $sailingFilter === $s['phase']; $sc = $this->sailingCounts[$s['phase']]; @endphp
            <button type="button" wire:click="toggleSailing('{{ $s['phase'] }}')"
                    title="{{ __('receivable.sailing_hint') }}{{ $isOn ? __('domain.sailing_hint_on') : '' }}"
                    class="cursor-pointer whitespace-nowrap rounded-full px-1.5 py-0.5 text-[10px] font-bold {{ $s['badge'] }} {{ $isOn ? 'ring-2' : 'opacity-60 hover:opacity-100' }}">
                {{ $s['icon'] }} {{ $s['label'] }} ({{ number_format($sc['count']) }}{{ $sc['unpaid_krw'] > 0 ? ' · '.\App\Support\Money::krwShort($sc['unpaid_krw']) : '' }})
            </button>
            @endforeach
        </div>
        {{-- 🏷️ 거래 유형 DP/FD 토글 (B2B 파트너스, jin 2026-11-01 «드롭박스보단 뱃지 필터») — 운항 토글과 같은 모양·직교 축.
             색은 뱃지와 같은 보라/파랑(빌드 CSS 에 있음, §8 #50). 숫자 = 현재 필터(이 토글 제외) 기준 대수. --}}
        @if(Setting::b2bPartnersEnabled())
        <div class="flex flex-wrap items-center gap-1 border-l border-gray-200 pl-3" data-deal-pills>
            @foreach([
                ['val' => 'DP', 'label' => 'DP', 'title' => \App\Models\Vehicle::DEAL_TYPES['DP']['title'], 'on' => 'bg-purple-600 text-white shadow-sm', 'off' => 'bg-purple-100 text-purple-700 hover:bg-purple-200'],
                ['val' => 'FD', 'label' => 'FD', 'title' => \App\Models\Vehicle::DEAL_TYPES['FD']['title'], 'on' => 'bg-blue-600 text-white shadow-sm', 'off' => 'bg-blue-100 text-blue-700 hover:bg-blue-200'],
            ] as $d)
            @php $isOn = $dealFilter === $d['val']; @endphp
            <button type="button" wire:click="toggleDeal('{{ $d['val'] }}')" title="{{ $d['title'] }}{{ $isOn ? __('domain.sailing_hint_on') : '' }}"
                    class="cursor-pointer whitespace-nowrap rounded-full px-1.5 py-0.5 text-[10px] font-bold {{ \App\Models\Vehicle::DEAL_TYPES[$d['val']]['class'] }} {{ $isOn ? 'ring-2' : 'opacity-60 hover:opacity-100' }}">
                {{ $d['label'] }} ({{ number_format($this->dealCounts[$d['val']]['count'] ?? 0) }}{{ ($this->dealCounts[$d['val']]['unpaid_krw'] ?? 0) > 0 ? ' · '.\App\Support\Money::krwShort($this->dealCounts[$d['val']]['unpaid_krw']) : '' }})
            </button>
            @endforeach
        </div>
        @endif
    </div>

    {{-- 테이블 (데스크탑) --}}
    <div class="card overflow-x-auto hidden sm:block">
        <table class="w-full text-sm">
            <thead class="border-b border-gray-200 text-xs uppercase text-gray-500">
                {{-- 🔼🔽 정렬 헤더 = 헤더정렬공용(`sortTh` → <x-erp.sort-th>). 기본 정렬일 때 종전 기준 칸의 ▼ 는 headerIndicator() 가 그린다. --}}
                <tr>
                    <th class="py-2 pr-3 text-left">{{ $this->sortTh('no', __('receivable.col.no'), 'left', 'uppercase') }}</th>
                    <th class="py-2 pr-3 text-left">{{ $this->sortTh('vehicle_no', __('receivable.col.vehicle_no'), 'left', 'uppercase') }}</th>
                    <th class="py-2 pr-3 text-left">{{ $this->sortTh('brand_type', __('receivable.col.brand_type'), 'left', 'uppercase') }}</th>
                    <th class="py-2 pr-3 text-left">{{ $this->sortTh('vin', __('receivable.col.vin'), 'left', 'uppercase') }}</th>
                    <th class="py-2 pr-3 text-left">{{ $this->sortTh('salesman', __('receivable.col.salesman'), 'left', 'uppercase') }}</th>
                    <th class="py-2 pr-3 text-left">{{ $this->sortTh('buyer', __('receivable.col.buyer'), 'left', 'uppercase') }}</th>
                    <th class="py-2 pr-3 text-right">{{ $this->sortTh('sale_total', __('receivable.col.sale_total'), 'right', 'uppercase') }}</th>
                    <th class="py-2 pr-3 text-right">{{ $this->sortTh('unpaid', __('receivable.col.unpaid'), 'right', 'uppercase') }}</th>
                    <th class="py-2 pr-3 text-right">{{ $this->sortTh('unpaid_ratio', __('receivable.col.unpaid_ratio'), 'right', 'uppercase') }}</th>
                    <th class="py-2 pr-3 text-left">{{ $this->sortTh('progress', __('receivable.col.progress'), 'left', 'uppercase') }}</th>
                    <th class="py-2 pr-3 text-left">{{ $this->sortTh('bl', __('receivable.col.bl'), 'left', 'uppercase') }}</th>
                    <th class="py-2 pr-3 text-right">{{ $this->sortTh('age', __('receivable.col.age'), 'right', 'uppercase') }}</th>
                    <th class="py-2 pr-3 text-left">{{ $this->sortTh('risk', __('receivable.col.risk'), 'left', 'uppercase') }}</th>
                    <th class="py-2 pr-3 text-left">{{ $this->sortTh('manager', __('receivable.col.manager'), 'left', 'uppercase') }}</th>
                    {{-- 큐 16 — 계산서1/2 컬럼 제거 (헤이맨/카풀 폐기). --}}
                </tr>
            </thead>
            <tbody>
                @forelse ($this->vehicles as $v)
                @php
                    $rowBg = match($v->receivable_risk) {
                        'critical' => 'bg-red-50',
                        'danger'   => 'bg-orange-50',
                        'caution'  => 'bg-yellow-50',
                        'safe'     => 'bg-blue-50',
                        default    => '',
                    };
                    $riskBadge = match($v->receivable_risk) {
                        'safe'     => 'badge-blue',
                        'caution'  => 'badge-amber',
                        'danger'   => 'badge-amber',
                        'critical' => 'badge-red',
                        default    => 'badge-gray',
                    };
                    // SKILLS §13 단일 출처 — unpaid_ratio accessor 사용 (0~1 또는 null).
                    $unpaidRatio = $v->unpaid_ratio !== null ? round($v->unpaid_ratio * 100, 1) : 0;
                    // 큐 16 — sales_channel 단일 (export) → exportBuyer 우선, fallback buyer.
                    $primaryBuyer = $v->exportBuyer ?? $v->buyer;
                @endphp
                {{-- 큐 14-2 보강 — vehicles와 동일한 미납 게이지 + 호버 툴팁 (data-* 속성으로 JS 자동 처리) --}}
                @php $gaugeRatio = $v->unpaid_ratio; @endphp
                <tr class="cursor-pointer border-b border-gray-100 {{ $gaugeRatio === null ? $rowBg : '' }} hover:bg-violet-50"
                    wire:click="openPanel({{ $v->id }})"
                    @if($gaugeRatio !== null)
                        data-ratio="{{ number_format($gaugeRatio, 6, '.', '') }}"
                        data-unpaid="{{ (int) round($v->sale_unpaid_amount) }}"
                        data-total="{{ (int) round($v->sale_total_amount) }}"
                        data-currency="{{ $v->currency }}"
                    @endif>
                    <td class="py-2 pr-3 text-gray-500">{{ $v->id }}</td>
                    <td class="py-2 pr-3 font-medium text-gray-800">{{ $v->vehicle_number }}</td>
                    <td class="py-2 pr-3 text-gray-600">{{ trim(($v->brand ?? '').' '.($v->model_type ?? '')) ?: '-' }}<x-erp.deal-badge :type="$v->deal_type" /></td>
                    <td class="py-2 pr-3 font-mono text-xs text-gray-500">{{ $v->nice_reg_vin ?: '-' }}</td>
                    <td class="py-2 pr-3 text-gray-600">{{ $v->salesman?->name ?? '-' }}</td>
                    <td class="py-2 pr-3 text-gray-600">{{ $primaryBuyer?->name ?? '-' }}</td>
                    <td class="py-2 pr-3 text-right text-gray-700">{{ $v->currency }} {{ number_format($v->sale_total_amount, 0) }}</td>
                    <td class="py-2 pr-3 text-right font-medium text-red-600">{{ $v->currency }} {{ number_format($v->sale_unpaid_amount, 0) }}</td>
                    <td class="py-2 pr-3 text-right text-gray-700">{{ $unpaidRatio }}%</td>
                    <td class="py-2 pr-3">
                        <span class="badge badge-gray">{{ $v->progress_status_cache ? __('domain.progress.'.$v->progress_status_cache) : '-' }}</span>
                        @if($v->isPurchaseCancelled())<span class="badge {{ in_array($v->cancel_status_label, ['미수마감', '취소완료'], true) ? 'badge-gray' : 'badge-red' }}" data-cancel-badge>{{ $v->cancel_status_label }}</span>@endif
                    </td>
                    <td class="py-2 pr-3 text-center text-xs">{{ $v->bl_document ? '✓' : '-' }}</td>
                    {{-- 📅 경과일 — 판매일부터 오늘까지. 단일 출처 = Vehicle::days_since_sale (위험도 등급이 쓰는 그 값).
                         🚫 여기에 색(빨강/주황)을 넣지 말 것 — 90일 규칙은 **아직 안 떠난 차**에만 적용된다.
                            떠난 차에 같은 색을 칠하면 옆칸 위험도와 **다른 답**을 하는 화면이 된다. 숫자만 보여준다. --}}
                    <td class="py-2 pr-3 text-right text-gray-600">{{ $v->days_since_sale !== null ? __('receivable.age_days', ['days' => number_format($v->days_since_sale)]) : '-' }}</td>
                    <td class="py-2 pr-3"><span class="badge {{ $riskBadge }}">{{ $v->receivable_risk ? __('receivable.risk.'.$v->receivable_risk) : '-' }}</span></td>
                    <td class="py-2 pr-3 text-gray-600">{{ $v->receivable_manager_name ?? '-' }}</td>
                    {{-- 큐 16 — tax_invoice 컬럼 제거 --}}
                </tr>
                @empty
                <tr>
                    <td colspan="14" class="py-8 text-center text-gray-400">{{ __('receivable.empty') }}</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- 카드 리스트 (모바일) --}}
    {{-- 📱 데스크탑은 표 머리글을 눌러 정렬하는데 카드엔 머리글이 없다 —
         그것만으로 「폰에선 정렬이 안 된다」가 되므로 같은 두 가지를 버튼으로 둔다.
         h-9 = 손가락 크기(§8 #98). --}}
    <div class="mb-2 flex gap-2 sm:hidden">
        @foreach (['unpaid', 'age'] as $key)
        <button type="button" wire:click="applySort('{{ $key }}')"
                class="h-9 flex-1 rounded-lg border px-3 text-xs {{ $sortKey === $key ? 'border-violet-300 bg-violet-50 font-medium text-violet-700' : 'border-gray-200 text-gray-500' }}">
            {{ __('receivable.sort.'.$key) }}
        </button>
        @endforeach
    </div>
    <div class="block sm:hidden space-y-2">
        @forelse ($this->vehicles as $v)
        @php
            $rowBg = match($v->receivable_risk) {
                'critical' => 'bg-red-50 border-red-200',
                'danger'   => 'bg-orange-50 border-orange-200',
                'caution'  => 'bg-yellow-50 border-yellow-200',
                'safe'     => 'bg-blue-50 border-blue-200',
                default    => 'bg-white border-gray-200',
            };
            $riskBadge = match($v->receivable_risk) {
                'safe'     => 'badge-blue',
                'caution'  => 'badge-amber',
                'danger'   => 'badge-amber',
                'critical' => 'badge-red',
                default    => 'badge-gray',
            };
            // SKILLS §13 단일 출처 — unpaid_ratio accessor 사용 (0~1 또는 null).
            $unpaidRatio = $v->unpaid_ratio !== null ? round($v->unpaid_ratio * 100, 1) : 0;
            // 큐 16 — sales_channel 단일 (export) → exportBuyer 우선, fallback buyer.
            $primaryBuyer = $v->exportBuyer ?? $v->buyer;
        @endphp
        <div wire:click="openPanel({{ $v->id }})"
             class="cursor-pointer rounded-lg border px-3 py-3 transition hover:bg-violet-50 {{ $rowBg }}">
            {{-- 상단: 차량번호 + 위험도 --}}
            <div class="flex items-center justify-between gap-2">
                <div class="min-w-0">
                    <div class="flex items-center gap-2">
                        <span class="text-xs text-gray-400">#{{ $v->id }}</span>
                        <span class="text-sm font-medium text-gray-800">{{ $v->vehicle_number }}</span><x-erp.deal-badge :type="$v->deal_type" />
                    </div>
                    @if($v->nice_reg_vin)
                    <span class="block truncate font-mono text-[11px] text-gray-400" title="{{ $v->nice_reg_vin }}">{{ $v->nice_reg_vin }}</span>
                    @endif
                </div>
                <span class="badge {{ $riskBadge }} shrink-0">{{ $v->receivable_risk ? __('receivable.risk.'.$v->receivable_risk) : '-' }}</span>
            </div>
            {{-- 중간: 바이어 + 담당자 --}}
            <div class="mt-1 flex items-center justify-between gap-2 text-xs text-gray-500">
                <span class="truncate" title="{{ $primaryBuyer?->name }}">{{ $primaryBuyer?->name ?? __('receivable.buyer_none') }}</span>
                <span>{{ $v->salesman?->name ?? '-' }}</span>
            </div>
            {{-- 하단: 미납금 + 미납률 --}}
            <div class="mt-2 flex items-end justify-between gap-2">
                <div class="text-xs text-gray-500">
                    {{ __('receivable.mobile_unpaid') }} <span class="font-medium text-red-600">{{ $v->currency }} {{ number_format($v->sale_unpaid_amount, 0) }}</span>
                </div>
                {{-- 데스크탑엔 컬럼 헤더가 있어 무슨 숫자인지 알지만 모바일엔 없어서 라벨을 붙인다 --}}
                <div class="flex items-center gap-2 text-xs text-gray-700">
                    <span><span class="text-gray-400">{{ __('receivable.col.unpaid_ratio') }}</span> {{ $unpaidRatio }}%</span>
                    @if($v->days_since_sale !== null)
                    <span><span class="text-gray-400">{{ __('receivable.col.age') }}</span> {{ __('receivable.age_days', ['days' => number_format($v->days_since_sale)]) }}</span>
                    @endif
                </div>
            </div>
        </div>
        @empty
        <div class="rounded-lg border border-dashed border-gray-200 px-3 py-8 text-center text-sm text-gray-400">{{ __('receivable.empty') }}</div>
        @endforelse
    </div>

    {{-- 페이지네이션 --}}
    <div class="mt-2">{{ $this->vehicles->links() }}</div>
</div>

{{-- ── 슬라이드 패널: 회수 이력 ────────────────────────── --}}
@if ($showPanel && $this->selectedVehicle)
@php $sv = $this->selectedVehicle; @endphp
<div class="fixed inset-0 z-50 flex justify-end" wire:keydown.escape="closePanel">
    {{-- backdrop --}}
    <div class="absolute inset-0 bg-black/40" wire:click="closePanel"></div>

    {{-- panel --}}
    <div class="relative ml-auto flex h-full w-full sm:w-[700px] lg:w-[820px] flex-col overflow-y-auto bg-white shadow-xl">
        {{-- 헤더 --}}
        <div class="sticky top-0 z-10 border-b border-gray-200 bg-white px-5 py-4">
            <div class="flex items-start justify-between">
                <div>
                    <div class="text-xs uppercase tracking-wide text-gray-400">{{ __('receivable.history') }}</div>
                    <div class="mt-0.5 text-lg font-bold text-gray-800">{{ $sv->vehicle_number }}</div>
                    {{-- 차량관리 → 채권관리 링크는 있었는데 반대 방향이 없었다(jin 2026-11-20) — 그 차 판매탭으로 바로. --}}
                    <a href="{{ route('erp.vehicles.index', ['openVehicle' => $sv->id, 'openTab' => 'sale']) }}" wire:navigate data-open-vehicle-sale
                       class="mt-0.5 inline-block text-xs text-violet-600 hover:underline">{{ __('receivable.open_vehicle_sale') }}</a>
                    <div class="mt-0.5 text-xs text-gray-500">
                        {{ $sv->brand }} {{ $sv->model_type }}<x-erp.deal-badge :type="$sv->deal_type" /> · {{ __('receivable.col.salesman') }} {{ $sv->salesman?->name ?? '-' }}
                    </div>
                </div>
                <x-erp.modal-close wire:click="closePanel" />
            </div>

            {{-- 미납 요약 --}}
            @php
                $rb = match($sv->receivable_risk) {
                    'safe'     => 'badge-blue',
                    'caution'  => 'badge-amber',
                    'danger'   => 'badge-amber',
                    'critical' => 'badge-red',
                    default    => 'badge-gray',
                };
            @endphp
            <div class="mt-3 grid grid-cols-3 gap-2">
                <div class="card-sm">
                    <div class="text-xs text-gray-500">{{ __('receivable.col.sale_total') }}</div>
                    <div class="mt-0.5 text-sm font-semibold text-gray-800">{{ $sv->currency }} {{ number_format($sv->sale_total_amount, 0) }}</div>
                </div>
                <div class="card-sm">
                    <div class="text-xs text-gray-500">{{ __('receivable.col.unpaid') }}</div>
                    <div class="mt-0.5 text-sm font-semibold text-red-600">
                        {{ $sv->currency }} {{ number_format($sv->sale_unpaid_amount, 0) }}
                        {{-- 차량 1대라 §13 accessor 를 그대로 쓴다(집계 분모 계산 불필요). null = 판매가 미입력 --}}
                        @if($sv->unpaid_ratio !== null)
                            <span class="ml-1 text-[11px] font-normal text-red-400">{{ round($sv->unpaid_ratio * 100, 1) }}%</span>
                        @endif
                    </div>
                </div>
                <div class="card-sm">
                    <div class="text-xs text-gray-500">{{ __('receivable.col.risk') }}</div>
                    <div class="mt-0.5"><span class="badge {{ $rb }}">{{ $sv->receivable_risk ? __('receivable.risk.'.$sv->receivable_risk) : '-' }}</span></div>
                </div>
            </div>
        </div>

        @if (session('panel_success'))
        <div class="mx-5 mt-3 rounded border border-green-200 bg-green-50 px-3 py-2 text-xs text-green-700">{{ session('panel_success') }}</div>
        @endif
        @if (session('panel_error'))
        <div class="mx-5 mt-3 rounded border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">{{ session('panel_error') }}</div>
        @endif

        {{-- 과입금 → 적립금 전환 (음수 미수 = 과입금 시에만) --}}
        @if ($sv->sale_unpaid_amount < 0 && auth()->user()?->canConfirmFinance())
        @php
            $overpayLabel = $sv->currency.' '.number_format(-$sv->sale_unpaid_amount, 0);
            // 2차 마감 차량은 사유를 받는다. 🚫 화면에서 감추지 말 것 — 왜 막혔는지 안 보이면
            //    「눌러도 아무 일이 없다」가 되고, 그게 07-24 이후 실제로 벌어진 상태였다.
            $overpayClosed = $sv->hasClosedSecondarySettlement();
            $overpayAllowed = ! $overpayClosed || auth()->user()?->canApprove();
        @endphp
        <div class="mx-5 mt-3 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <div class="text-xs font-semibold text-amber-800">{{ __('receivable.overpay.title') }} <span class="font-bold">{{ $overpayLabel }}</span></div>
                    <div class="mt-0.5 text-[11px] text-amber-600">{{ __('receivable.overpay.hint') }}</div>
                    <div class="mt-0.5 text-[11px] text-amber-600">{{ __('receivable.overpay.hint_choice') }}</div>
                </div>
                {{-- 두 갈래 — 적립금(바이어가 나중에 쓴다) / 잡손실(회사 몫으로 끝낸다).
                     🚫 라벨을 줄이지 말 것: 「전환」만 두면 어느 쪽인지 모른 채 누른다. --}}
                <div class="flex shrink-0 flex-wrap gap-1.5">
                    <button type="button" wire:click="convertOverpayToSavings"
                            wire:confirm="{{ __('receivable.overpay.confirm', ['amount' => $overpayLabel]) }}"
                            @disabled(! $overpayAllowed)
                            class="rounded-md bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-amber-700 disabled:cursor-not-allowed disabled:bg-gray-300">
                        {{ __('receivable.overpay.btn') }}
                    </button>
                    <button type="button" wire:click="convertOverpayToCompanyIncome" data-overpay-company-income
                            wire:confirm="{{ __('receivable.overpay.confirm_company_income', ['amount' => $overpayLabel]) }}"
                            @disabled(! $overpayAllowed)
                            class="rounded-md bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:bg-gray-300">
                        {{ __('receivable.overpay.btn_company_income') }}
                    </button>
                    <button type="button" wire:click="convertOverpayToMiscLoss"
                            wire:confirm="{{ __('receivable.overpay.confirm_misc_loss', ['amount' => $overpayLabel]) }}"
                            @disabled(! $overpayAllowed)
                            class="rounded-md border border-amber-600 bg-white px-3 py-1.5 text-xs font-semibold text-amber-700 hover:bg-amber-100 disabled:cursor-not-allowed disabled:border-gray-300 disabled:text-gray-400">
                        {{ __('receivable.overpay.btn_misc_loss') }}
                    </button>
                </div>
            </div>
            @if ($overpayClosed)
            <div class="mt-2 border-t border-amber-200 pt-2">
                <div class="text-[11px] text-amber-700">{{ __('receivable.overpay.closed_note') }}</div>
                @if ($overpayAllowed)
                <input type="text" wire:model="overpayReason" maxlength="500"
                       placeholder="{{ __('receivable.overpay.reason_ph', ['n' => \App\Services\VehicleLedgerUnlockService::MIN_REASON_LENGTH]) }}"
                       class="input-base mt-1.5 w-full text-xs" />
                @else
                <div class="mt-1 text-[11px] font-semibold text-amber-800">{{ __('receivable.overpay.closed_denied') }}</div>
                @endif
            </div>
            @endif
        </div>
        @endif

        {{-- 채권담당자 지정 --}}
        <div class="px-5 py-4">
            <div class="section-header">
                <span class="section-dot bg-violet-500"></span>
                <span class="section-title">{{ __('receivable.manager_section') }}</span>
            </div>
            <div class="mt-2 flex items-center gap-2">
                {{-- 사람 고르는 칸 = 공용 콤보(jin 2026-12-02 «여기도 드롭박스콤보로 안 들어가 있네»). 비우면 영업담당자가 채권담당(2026-11-14) —
                     그 안내가 빈 칸 글자(placeholder)로 보인다. deferred = 고르기만 하고 [지정]을 눌러야 저장된다(종전과 같다). --}}
                <x-erp.combobox class="flex-1" wire:key="rcv-manager-{{ $selectedVehicleId }}-{{ $managerIdInput }}" model="managerIdInput" deferred
                    :options="$this->staff->map(fn ($u) => (object) ['id' => $u->id, 'name' => $u->name.' ('.$u->permission.')'])"
                    :selected="$managerIdInput"
                    :placeholder="$this->selectedVehicle?->salesman ? __('receivable.manager_same_as_salesman', ['name' => $this->selectedVehicle->salesman->name]) : __('receivable.manager_unassigned')" />
                <button type="button" wire:click="assignManager" class="btn-primary px-3 py-1.5 text-sm">{{ __('receivable.assign') }}</button>
            </div>
        </div>

        <hr class="section-divider mx-5">

        {{-- 회수 이력 추가/수정 폼 --}}
        <div class="px-5 py-4">
            <div class="section-header">
                <span class="section-dot bg-emerald-500"></span>
                <span class="section-title">{{ $historyEditId ? __('receivable.form_title_edit') : __('receivable.form_title_add') }}</span>
            </div>

            <div class="mt-2 grid grid-cols-2 gap-2">
                <div>
                    <label class="label-base">{{ __('receivable.field.date') }} *</label>
                    <input type="date" wire:model="hCollectedAt" class="input-base" />
                    @error('hCollectedAt')<div class="mt-1 text-xs text-red-500">{{ $message }}</div>@enderror
                </div>
                <div>
                    <label class="label-base">{{ __('receivable.field.collector') }} *</label>
                    <x-erp.combobox wire:key="rcv-collector-{{ $selectedVehicleId }}-{{ $historyEditId }}-{{ $hCollectorId }}" model="hCollectorId" deferred
                        :options="$this->staff" :selected="$hCollectorId" :placeholder="__('receivable.field.select')" data-rcv-collector />
                    @error('hCollectorId')<div class="mt-1 text-xs text-red-500">{{ $message }}</div>@enderror
                </div>
                <div>
                    <label class="label-base">{{ __('receivable.field.method') }} *</label>
                    <select wire:model="hMethod" class="input-base">
                        <option value="deposit">{{ __('receivable.method_deposit_full') }}</option>
                        <option value="cash">{{ __('receivable.method.cash') }}</option>
                        <option value="offset">{{ __('receivable.method.offset') }}</option>
                        <option value="other">{{ __('receivable.method.other') }}</option>
                        <option value="write_off">{{ __('receivable.method.write_off') }}</option>
                        <option value="savings">{{ __('receivable.method.savings') }}</option>
                    </select>
                    @error('hMethod')<div class="mt-1 text-xs text-red-500">{{ $message }}</div>@enderror
                    @if ($hMethod === 'deposit')
                    <div class="mt-1 rounded border border-amber-200 bg-amber-50 px-2 py-1 text-[11px] leading-snug text-amber-800">
                        {{ __('receivable.deposit_two_step') }}
                    </div>
                    @endif
                    @if ($hMethod === 'savings')
                        @php
                            $savBal = (float) (\App\Models\SavingsStatus::where('buyer_id', $sv->buyer_id)
                                ->where('currency', $sv->currency)->orderByDesc('id')->first()?->balance ?? 0);
                        @endphp
                        <div class="mt-1 text-[11px] text-violet-600">
                            {{ __('receivable.savings.balance_hint', ['balance' => number_format($savBal, 2), 'currency' => $sv->currency]) }}
                        </div>
                    @endif
                </div>
                <div>
                    <label class="label-base">{{ __('receivable.field.amount') }} ({{ $sv->currency }}) *</label>
                    <input type="number" step="0.01" wire:model="hAmount" class="input-base" placeholder="0" />
                    @error('hAmount')<div class="mt-1 text-xs text-red-500">{{ $message }}</div>@enderror
                </div>
                @if($sv->currency !== 'KRW' && ! \App\Models\Setting::paymentRateAutoActive())
                <div>
                    <label class="label-base">{{ __('receivable.field.rate') }}</label>
                    <input type="number" step="0.0001" wire:model="hExchangeRate" class="input-base" placeholder="0" />
                    @error('hExchangeRate')<div class="mt-1 text-xs text-red-500">{{ $message }}</div>@enderror
                </div>
                @elseif($sv->currency !== 'KRW' && $historyEditId && $hMethod === 'deposit' && \App\Models\ReceivableHistory::whereKey($historyEditId)->whereNotNull('final_payment_id')->exists())
                {{-- ✍️ 2026-12-02 jin — 자동 기록 기간에도 **이미 있는 「입금」 줄**은 환율을 고칠 수 있다(판매가 환율로 계산해야 하는 금액). 새 줄은 아래처럼 자동. --}}
                <div data-rh-rate-manual>
                    <label class="label-base">{{ __('receivable.field.rate') }}</label>
                    <input type="number" step="0.0001" wire:model="hExchangeRate" class="input-base" placeholder="0" />
                    <p class="mt-1 text-[11px] text-gray-500">{{ __('receivable.rate_manual_hint') }}</p>
                    @error('hExchangeRate')<div class="mt-1 text-xs text-red-500">{{ $message }}</div>@enderror
                </div>
                @elseif($sv->currency !== 'KRW')
                {{-- 💱 2026-11-17 jin — 자동 기록 기간: 입금 환율은 저장 때 「입금일 전날 마감」으로(ReceivableHistory::syncFinalPayment). --}}
                <div data-rh-rate-auto>
                    <label class="label-base">{{ __('receivable.field.rate') }}</label>
                    <p class="mt-1 text-[11px] text-gray-500">{{ __('vehicle.panel.rate_auto_hint') }}</p>
                </div>
                @endif
                <div class="col-span-2">
                    <label class="label-base">{{ __('receivable.field.memo') }}</label>
                    <textarea wire:model="hNote" rows="2" class="input-base" placeholder="{{ __('receivable.memo_ph') }}"></textarea>
                </div>
            </div>

            <div class="mt-3 flex items-center justify-end gap-2">
                @if ($historyEditId)
                <button type="button" wire:click="resetHistoryForm" class="rounded border border-gray-300 px-3 py-1.5 text-sm text-gray-600 hover:bg-gray-50">{{ __('common.cancel') }}</button>
                @endif
                <button type="button" wire:click="saveHistory" class="btn-primary px-4 py-1.5 text-sm">{{ $historyEditId ? __('receivable.btn_edit_save') : __('receivable.btn_add') }}</button>
            </div>
        </div>

        <hr class="section-divider mx-5">

        {{-- 회수 이력 목록 --}}
        <div class="px-5 py-4 pb-8">
            <div class="section-header">
                <span class="section-dot bg-blue-500"></span>
                <span class="section-title">{{ __('receivable.list_title') }}</span>
            </div>

            @php $histories = $sv->receivableHistories->sortByDesc('collected_at'); @endphp

            @if ($histories->isEmpty())
            <div class="mt-3 rounded border border-dashed border-gray-200 px-3 py-6 text-center text-xs text-gray-400">
                {{ __('receivable.list_empty') }}
            </div>
            @else
            <div class="mt-2 space-y-2">
                @foreach ($histories as $h)
                @php
                    $methodLabel = __('receivable.method.'.$h->method);
                    $methodBadge = match ($h->method) {
                        'deposit' => 'badge-blue',
                        'write_off' => 'badge-red',
                        'savings' => 'badge-purple',
                        default => 'badge-gray',
                    };
                @endphp
                <div class="rounded border border-gray-200 px-3 py-2">
                    <div class="flex items-start justify-between">
                        <div class="flex-1">
                            <div class="flex items-center gap-2 text-sm">
                                <span class="font-medium text-gray-800">{{ $h->collected_at->format('Y-m-d') }}</span>
                                <span class="badge {{ $methodBadge }}">{{ $methodLabel }}</span>
                                @if ($h->isClaimUse())
                                <span class="badge badge-amber" data-claim-row title="{{ __('receivable.claim_row_title') }}">{{ __('receivable.claim_row_badge') }}</span>
                                @endif
                                {{-- 「기타」 줄 중 소급 적재가 남긴 것 — 실제로 받은 돈이 아니라 **아직 받을 돈**이다.
                                     표시가 없으면 진짜 회수한 「기타」와 구분이 안 돼 청구 대상을 못 고른다.
                                     판정 = ReceivableHistory::scopeImportCleared 와 같은 표식(jin 2026-09-10). --}}
                                @php $isImportCleared = $h->method === 'other'
                                    && str_starts_with((string) $h->note, \App\Models\ReceivableHistory::IMPORT_CLEARED_NOTE_PREFIX); @endphp
                                @if ($isImportCleared)
                                <span class="badge badge-amber" title="{{ __('receivable.tab.import_cleared_hint') }}">{{ __('receivable.import_cleared_badge') }}</span>
                                {{-- 「받았음」 — 현금 기록 + 이 줄 차감을 한 번에. 순서를 코드에 박아 진행상태가 안 흔들린다. --}}
                                <button type="button" wire:click="openSettleImport({{ $h->id }})"
                                        class="rounded border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[11px] font-medium text-emerald-700 hover:bg-emerald-100">
                                    {{ __('receivable.import_cleared_settle') }}
                                </button>
                                @endif
                                <span class="text-xs text-gray-500">{{ $h->collector?->name ?? '-' }}</span>
                                @if ($h->final_payment_id)
                                <span class="text-xs text-blue-500" title="{{ __('receivable.mirror_title') }}">↔ #{{ $h->final_payment_id }}</span>
                                {{-- 🚨 「입금」만 2단계다 — 판매잔금을 미확정으로 만들고, 재무가 확정해야 미수가 준다.
                                     표시가 없으면 현금 행과 똑같이 보여 「입금은 왜 안 먹지?」가 된다(jin 2026-09-09).
                                     다른 방식(현금·상계·기타·손실)은 회수이력 자체가 곧바로 미수를 깎는다. --}}
                                @if (! $h->finalPayment?->confirmed_at)
                                <span class="badge badge-amber" title="{{ __('receivable.pending_confirm_title') }}">{{ __('receivable.pending_confirm') }}</span>
                                @endif
                                @endif
                            </div>
                            <div class="mt-1 text-base font-semibold text-gray-800">{{ $sv->currency }} {{ number_format($h->amount, 0) }}</div>
                            @if ($h->note)
                            <div class="mt-0.5 text-xs text-gray-500">{{ $h->note }}</div>
                            @endif
                        </div>
                        <div class="flex items-center gap-2">
                            @if ($h->isClaimUse())
                            <a href="{{ route('erp.vehicles.index', ['openVehicle' => $sv->id, 'openTab' => 'sale']) }}" wire:navigate class="whitespace-nowrap text-xs text-violet-600 hover:underline">{{ __('receivable.claim_row_edit') }}</a>
                            @else
                            <button type="button" wire:click="editHistory({{ $h->id }})" class="text-xs text-violet-600 hover:underline">{{ __('common.edit') }}</button>
                            <button type="button" wire:click="deleteHistory({{ $h->id }})" wire:confirm="{{ __('receivable.delete_confirm') }}" class="text-xs text-red-500 hover:underline">{{ __('common.delete') }}</button>
                            @endif
                        </div>
                    </div>

                    {{-- 「받았음」 입력 — 금액·수금일만 받는다. 부분 수령이면 남은 금액이 계속 뜬다. --}}
                    @if ($settleHistoryId === $h->id)
                    <div class="mt-2 rounded border border-emerald-200 bg-emerald-50/60 p-2">
                        <p class="mb-2 text-[11px] leading-relaxed text-emerald-800">{{ __('receivable.import_cleared_settle_hint') }}</p>
                        <div class="flex flex-wrap items-end gap-2">
                            <label class="text-[11px] text-gray-600">
                                {{ __('receivable.field.amount_attr') }}
                                <input type="text" wire:model="settleAmount" data-money class="input-base mt-0.5 w-32 text-sm">
                            </label>
                            <label class="text-[11px] text-gray-600">
                                {{ __('receivable.field.date') }}
                                <input type="text" wire:model="settleDate" data-date class="input-base mt-0.5 w-32 text-sm">
                            </label>
                            <button type="button" wire:click="settleImportCleared" class="btn-primary px-3 py-1 text-xs">{{ __('receivable.import_cleared_settle') }}</button>
                            <button type="button" wire:click="closeSettleImport" class="px-2 py-1 text-xs text-gray-500 hover:underline">{{ __('common.cancel') }}</button>
                        </div>
                        @error('settleAmount') <p class="mt-1 text-[11px] text-red-600">{{ $message }}</p> @enderror
                        @error('settleDate') <p class="mt-1 text-[11px] text-red-600">{{ $message }}</p> @enderror
                    </div>
                    @endif
                </div>
                @endforeach
            </div>
            @endif
        </div>
    </div>
</div>
@endif
</div>
