<?php

use App\Models\ApprovalRequest;
use App\Models\Buyer;
use App\Models\Consignee;
use App\Models\Country;
use App\Models\FinalPayment;
use App\Models\ForwardingCompany;
use App\Models\InterVehicleTransfer;
use App\Models\PurchaseBalancePayment;
use App\Models\Salesman;
use App\Models\ShippingRequest;
use App\Models\TaskAlarm;
use App\Models\Vehicle;
use App\Services\InterVehicleTransferService;
use App\Services\NiceApiService;
use App\Support\SearchTerm;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

use function Livewire\store;

new #[Layout('components.layouts.app')] class extends Component {
    use WithPagination, WithFileUploads;

    // ── 목록 필터 ─────────────────────────────────────────────────
    #[Url] public string $search = '';
    #[Url] public string $dateType = 'all';
    #[Url] public string $dateFrom = '';
    #[Url] public string $dateTo = '';
    /**
     * mount 가 채운 기본 기간(1년) — 「사용자가 기간을 **바꿨나**」를 판정한다.
     * 🧭 이게 없으면 진입 상태에서도 조건이 참이라 안내가 **항상** 뜬다
     *    (기본 기간이 채워져 있고 날짜 기준 기본이 「전체」이므로). jin 2026-09-10:
     *    *"저렇게 계속 자리 차지하고 있는 게 더 이상한데"*.
     * ⚠️ `#[Locked]` — 클라이언트가 바꾸면 안내가 조용히 꺼진다.
     */
    #[Locked]
    public string $defaultDateFrom = '';

    #[Locked]
    public string $defaultDateTo = '';
    // 큐 16 — channelFilter Url 파라미터 제거 (채널 단일).
    #[Url] public string $progressFilter = '';
    // 진행상태 pill 3상태 순환: 미선택(회색) → 이것만(보라, progressFilter) → 제외(빨강, excludeStatuses).
    // 전체 유지 + 완료건 제외 같은 다중 제외 지원. progress_status_cache 인덱스로 whereNotIn.
    #[Url(as: 'exclude')] public array $excludeStatuses = [];
    // 운항 필터 (jin 2026-08-09) — '' 전체 / in_transit 운항중 / arrived 도착.
    // 진행상태와 **직교**한다(선적일+ETA만 봄) — 진행상태 pill 과 함께 걸 수 있다. 판정 = Vehicle::scopeSailing.
    #[Url(as: 'sailing')] public string $sailingFilter = '';

    // 서류 발송(EMS·DHL) 축 — 진행상태와 직교한다. '' 전체 / ems / dhl / none(미발송)
    #[Url(as: 'ship')] public string $shipmentFilter = '';

    // 발송 접수월 (YYYY-MM) — 실무 집계가 「담당자 × 월」 축이라 월로 추리는 일이 잦다.
    #[Url(as: 'shipmonth')] public string $shipmentMonth = '';
    // board 요청 뱃지 필터 (jin 2026-08-12) — 진행상태·운항과 **직교하는 세 번째 축**.
    //   운항과 달리 **다중 선택**이다: 입금요청·계약금·매입잔금은 전부 "내가 처리할 매입 지급"이라
    //   한 화면에서 같이 훑는 게 실제 흐름이다(대금확인만 성격이 달라 따로 보게 된다).
    //   pill 은 **요청이 있는 종류만** 뜬다 — 진행상태 10 + 운항 2 위에 4개를 상시 더하면 붐빈다.
    #[Url(as: 'brq')] public array $boardFilters = [];
    // 매입취소 필터 (jin 2026-07-18) — '' 전체 / active 매입취소(미수) / done 취소완료 / closed 미수마감 / normal 정상만
    #[Url] public string $cancelFilter = '';
    /** 🧩 구분 필터 — '' 전체 / car 차량 / item 품목(부품 · 기타, 2026-12-05). */
    #[Url(as: 'kind')] public string $kindFilter = '';
    /** 🧩 목록에서 홀딩하려고 체크한 품목들 — 차량은 기존 체크박스(shipDocIds)에서 1대를 고른다. */
    public array $holdItemIds = [];

    /** 🏷️ 거래 유형 필터 DP/FD/none (B2B 파트너스, jin 2026-11-01) — 내보내기(`deal`)와 같은 축. */
    #[Url(as: 'deal')] public string $dealFilter = '';
    /**
     * 🗑️ 「말소 필요」 토글 (jin 2026-09-14) — 매입 완납 + 말소 미처리 + 완납 후 N일 경과.
     * 🚫 진행상태에 「말소중」을 만들지 않기로 한 대신 목록에서 찾게 하는 것이다(Vehicle::scopeAction 주석).
     */
    #[Url(as: 'task')] public string $taskFilter = '';
    // 운임비 정확검색 (item 6, jin 2026-07-18) — 메인 검색과 분리(차번호 숫자 충돌 방지). transport_fee = 입력값.
    #[Url] public string $freightExact = '';
    // 차대번호(VIN) 검색 (item 3, jin 2026-07-24) — 메인 검색과 분리(차번호·수출신고번호 등 숫자/코드 충돌 방지).
    //   nice_reg_vin 부분검색(끝 6자리 등). 메인 통합검색에서 분리해 "코드성 식별자" 혼선 제거.
    #[Url] public string $vinSearch = '';
    // 대시보드 처리 필요 액션 카드에서 진입 시 동일 산정 로직으로 필터링.
    // 값: purchase_unpaid / sale_unpaid / clearance_needed / shipping_needed / dhl_needed
    #[Url] public string $action = '';
    #[Url] public string $salesmanId = '';
    // 2026-06-19 — 선적요청 배치 딥링크: ?ids=1,2,3 → 그 차량만 조회(입금률·게이트 한눈에 + 묶음 처리).
    #[Url] public string $ids = '';
    // 정산 등 외부 화면에서 ?openVehicle=ID 로 진입 → 해당 차량 편집 패널 자동 오픈.
    #[Url] public ?int $openVehicle = null;
    // 같이 열 탭(jin 2026-11-20 — 채권관리에서 그 차 판매탭으로 바로). 목록 밖 값이면 종전대로 매입 탭.
    #[Url] public string $openTab = '';

    // 재고관리(일반재고) 등에서 ?create=1 로 진입 → 신규 매입 등록 패널 자동 오픈 (jin 2026-07-18).
    #[Url] public bool $create = false;
    // 회의확장씬 #3 Phase 2-4 (2026-05-23) — 필터바 바이어 select.
    #[Url] public string $buyerId = '';
    /** perPage 특수값 — 목록을 렌더하지 않고 건수만 표시(대량 필터 → 엑셀 흐름용). */
    public const PER_PAGE_COUNT_ONLY = 0;

    // 선적일·ETA 일괄 지정 (jin 2026-07-28) — 현재 필터에 걸린 차량 전체가 대상.
    public bool $bulkDateOpen = false;

    /**
     * 대상 범위 (jin 2026-10-30) — `filter` = 현재 필터 전체(상단 버튼, 종전) / `selected` = 체크한 누적 선택
     *   `shipDocIds`(선택 배너 버튼, 번호 일괄 기입과 같은 대상). 모달·충돌 경고·적용이 전부 `bulkDateTargetQuery()` 를 본다.
     */
    public string $bulkDateScope = 'filter';

    public string $bulkShipDate = '';

    public string $bulkEtaDate = '';

    /** 선박명(VSL) 일괄 (jin 2026-08-12) — 빈 칸이면 기존 값 유지. */
    public string $bulkVessel = '';

    /**
     * 대상 안에 서로 다른 선박명이 섞였을 때 보여줄 분포 `['MV A' => 182, '' => 112]`.
     * 비어 있으면 경고 화면이 아니라 입력 화면이다. 「그래도 덮기」를 누르면 비우고 진행한다.
     */
    public array $bulkVesselConflict = [];

    /** 반입지 일괄 (jin 2026-10-27) — 수출 탭과 같은 항구 마스터(unloading) 이름. 빈 칸이면 기존 값 유지. */
    public string $bulkLoadingLocation = '';

    /** 대상 안에 서로 다른 반입지가 섞였을 때의 분포 — 선박명 충돌 경고와 같은 장치. */
    public array $bulkLoadingConflict = [];

    /** 🚢 수출 정보 묶음(빈칸만 채움, 한 바이어일 때만 — jin 2026-11-18). 키 = BulkVehicleShippingDateService::ROUTE_FIELDS. */
    public bool $bulkRouteOn = false;

    public array $bulkRoute = [];

    // 컨테이너 접두어 일괄 교체 (jin 2026-09-01) — `6.08_G RORO 12-33_5` → `6.09_A RORO 12-33_5`.
    //   선적이 밀려 한 배가 통째로 다음 배로 넘어갈 때 쓴다. 뒤 화물 자리는 그대로 둔다.
    public string $bulkContainerFrom = '';

    public string $bulkContainerTo = '';

    public string $bulkDateReason = '';

    // ── 서류 일괄 업로드 (jin 2026-09-04) — 기획 = docs/design/bulk-document-upload.md ──
    //   대상 = 체크박스 누적 선택($shipDocIds). 「검색으로 N대를 찾고 → 고르고 → 올린다」.
    //   공유형(신고서·체크빌)은 **파일 1개**가 대상 각각에 들어간다. 개별형(말소증)은 3단계.
    public bool $bulkDocOpen = false;

    public string $bulkDocType = '';

    public $bulkDocFile = null;

    /** 📄 일괄 필증 대조 결과(저장 전) — {number, counts{match,mismatch,other_vehicle,amount_unknown}, rows[], can_fix_amount}. 비면 상자 없음. */
    public array $bulkDeclCheck = [];

    /** 🚢 일괄 업로드에서 고른 B/L 의 번호 확인(저장 전) — 번호 · 넣을 차 · B/L 에 없는 차 · 번호가 다른 차. */
    public array $bulkBlCheck = [];

    /** 🚫 이번 일괄 업로드에서 뺀 차 id(「선택에서 빼기」). 창을 열거나 닫거나 종류를 바꾸면 비운다. */
    public array $bulkDocExcludeIds = [];

    /** 이미 파일이 있는 차량도 덮어쓸지 — 기본 꺼짐(실수로 덮는 것 방지, jin). */
    public bool $bulkDocReplace = false;
    /** ✅ 서류와 짝 체크박스(말소·통관)도 함께 켬 — 말소증은 기본 ON (jin 2026-10-15), 통관은 기본 OFF (10-20 · 11-16 수출신고서 → 체크빌로 이동). */
    public bool $bulkDocSetFlag = true;

    /** 같은 번호인데 선택 밖인 차량도 함께 처리할지 — 기본 켬(묶음이 반쪽으로 남지 않게). */
    public bool $bulkDocIncludeOutside = true;

    /** ✅ 통관 체크 일괄 (jin 2026-11-16 A안) — 서류 업로드 → 체크빌 → 체크 순서의 마지막 단계만. 파일 없음. */
    public bool $bulkClearOpen = false;

    public string $bulkClearReason = '';

    /** 번호가 2종 이상 섞였을 때 사람이 명시로 확인했는가. 확인 없이는 진행하지 않는다. */
    public bool $bulkDocMixedAck = false;

    /** 개별형(말소증) 행별 파일 — `차량 id => 업로드`. 빈 칸은 「안 건드림」이지 지우기가 아니다. */
    public array $bulkDocFiles = [];

    public string $bulkDocReason = '';

    // ── 수출신고번호·컨테이너번호 일괄 기입 (jin 2026-09-08) ──
    //   선적요청 묶음 화면에만 있던 기능을 「선택 N대」로 가져온 것. 묶음이 아직 없거나 묶음 경계를
    //   넘나드는 선택에서도 번호를 한 번에 찍을 수 있어야 한다는 요청.
    //   ⚠️ 이 모달은 **live 바인딩을 쓰지 않는다** — 값을 치는 동안 목록을 다시 조회하지 않기 위함(2026-09-08 통일).
    public bool $bulkNumOpen = false;

    public string $bulkNumDecl = '';

    public string $bulkNumContainer = '';

    /** B/L 번호 (jin 2026-09-17) — 선적요청 묶음에만 있던 칸을 여기서도. 🚫 B/L **파일**은 대상이 아니다. */
    public string $bulkNumBl = '';

    /** 기존 값이 2종 이상 섞였는데도 덮을 것인가 — 사람이 명시로 확인해야 진행한다. */
    public bool $bulkNumAck = false;

    public string $bulkNumReason = '';

    #[Url] public int $perPage = 10;

    // #3 다중차량 선적 서류 — 체크박스로 선택한 차량 id (export 차량만). 선택 N대 → 1서류.
    public array $shipDocIds = [];

    public function clearShipDocSelection(): void
    {
        $this->shipDocIds = [];
        unset($this->selectedShipVehicles);
    }

    /**
     * 표 헤더 전체선택 (jin 2026-08-05) — **이 페이지의 export 차량**만 대상.
     *   행 체크박스가 export 에만 붙으므로 같은 기준으로 맞춘다(다른 채널을 담으면 서류 발급에서 튕긴다).
     *   필터 전체가 아니라 현재 페이지인 이유 = shipDocIds 는 검색을 바꿔도 유지되는 누적 셋이라
     *   수백 건을 한 번에 담으면 되돌리기 어렵고, 서류는 어차피 30대 상한이다.
     *   이미 이 페이지가 다 선택돼 있으면 해제로 동작(토글). 다른 페이지에서 고른 건 건드리지 않는다.
     */
    public function toggleAllShipDocs(): void
    {
        $pageIds = $this->pageExportVehicleIds();
        if ($pageIds === []) {
            return;
        }

        $current = array_values(array_unique(array_map('intval', $this->shipDocIds)));

        $next = array_diff($pageIds, $current) === []
            ? array_values(array_diff($current, $pageIds))
            : array_values(array_unique(array_merge($current, $pageIds)));

        // ⚠️ 반드시 **문자열**로 되돌려 저장한다. 행 체크박스는 wire:model.live + value="{id}" 라
        //    브라우저가 문자열을 담고, JS 비교는 엄격해서 [12] 에는 "12" 가 안 걸린다
        //    → 전체선택 뒤 행 체크박스가 안 눌린 것처럼 보이고, 다시 누르면 같은 차량이
        //    12 와 "12" 두 벌로 쌓여 선택 수가 부푼다(jin 2026-08-05 제보). 비교는 정수, 저장은 문자열.
        $this->shipDocIds = array_map('strval', $next);

        unset($this->selectedShipVehicles);
    }

    /** 현재 페이지에서 체크 가능한(export) 차량 id — 헤더 체크박스 표시·토글 공용 단일출처. */
    /** 🧩 선택(shipDocIds)에 품목이 섞여 들어오면 뺀다 — 화면 조작 · 직접 보낸 값 어느 쪽이든. */
    public function updatedShipDocIds(): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $this->shipDocIds))));
        if ($ids === []) {
            return;
        }
        $items = Vehicle::query()->items()->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($items !== []) {
            $this->shipDocIds = array_map('strval', array_values(array_diff($ids, $items)));
            $this->dispatch('notify', message: __('item.bulk_skipped', ['count' => count($items)]), type: 'warning');
        }
    }

    public function pageExportVehicleIds(): array
    {
        return $this->vehicles->getCollection()
            ->where('sales_channel', 'export')
            ->reject(fn ($v) => $v->isItem())   // 🧩 품목은 서류 · 선적 선택에 넣지 않는다(홀딩용 체크는 holdItemIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    // 전자서명 요청 (2026-07-10) — 선택 export 차량(동일 바이어·통화)으로 서명 세션 발급 후 링크 표시(복사→바이어 전달).
    public bool $showSignModal = false;

    public ?string $signUrl = null;

    public ?string $signContractNo = null;

    public function requestSignature(): void
    {
        $ids = collect($this->shipDocIds)->map(fn ($x) => (int) $x)->filter()->unique()->values();
        $byId = \App\Models\Vehicle::whereIn('id', $ids)->get()->keyBy('id');
        $vehicles = $ids->map(fn (int $id) => $byId->get($id))->filter()->values();

        $user = auth()->user();
        if ($vehicles->isEmpty() || ! $vehicles->every(fn ($v) => $user->canScopeVehicle($v))) {
            $this->dispatch('notify', message: __('signed_contract.notify.scope_denied'), type: 'error');

            return;
        }

        try {
            $result = app(\App\Services\Documents\SigningSessionService::class)->issue($vehicles, null, $user->id);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->dispatch('notify', message: $e->validator->errors()->first(), type: 'warning');

            return;
        }

        $this->signUrl = $result['url'];
        $this->signContractNo = $result['contract']->contract_no;
        $this->showSignModal = true;
        $this->dispatch('notify', message: __('signed_contract.notify.issued'), type: 'success');
    }

    /** 서류탭 — 편집 중인 차량 1대의 현 서명 상태(칩). */
    #[Computed]
    public function editingSign(): array
    {
        if (! $this->editingId) {
            return ['status' => 'none'];
        }
        $v = \App\Models\Vehicle::find($this->editingId);
        if (! $v) {
            return ['status' => 'none'];
        }
        $sessions = \App\Models\SignedContract::where('buyer_id', $v->buyer_id)
            ->whereIn('status', [
                \App\Models\SignedContract::STATUS_SIGNED,
                \App\Models\SignedContract::STATUS_VIEWED,
                \App\Models\SignedContract::STATUS_PENDING,
            ])->latest('id')->get();
        $c = \App\Models\SignedContract::pickForSet($sessions, [$this->editingId]);

        return $c ? ['status' => $c->status, 'id' => $c->id] : ['status' => 'none'];
    }

    /** 서류탭 — 편집 중인 차량 1대로 서명 세션 발급. */
    public function requestSignatureForVehicle(): void
    {
        $v = \App\Models\Vehicle::find($this->editingId);
        $user = auth()->user();
        if (! $v || ! $user->canScopeVehicle($v)) {
            $this->dispatch('notify', message: __('signed_contract.notify.scope_denied'), type: 'error');

            return;
        }
        try {
            $result = app(\App\Services\Documents\SigningSessionService::class)->issue(collect([$v]), null, $user->id);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->dispatch('notify', message: $e->validator->errors()->first(), type: 'warning');

            return;
        }
        $this->signUrl = $result['url'];
        $this->signContractNo = $result['contract']->contract_no;
        $this->showSignModal = true;
        unset($this->editingSign);
        $this->dispatch('notify', message: __('signed_contract.notify.issued'), type: 'success');
    }

    /** 활성 세션 링크 재표시(복사) — batch/서류탭 공용. */
    public function showSignLink(int $contractId): void
    {
        $c = \App\Models\SignedContract::find($contractId);
        if (! $c || $c->isSigned()) {
            return;
        }
        $user = auth()->user();
        $vehicles = \App\Models\Vehicle::whereIn('id', $c->vehicle_ids ?? [])->get();
        if ($vehicles->isEmpty() || ! $vehicles->every(fn ($v) => $user->canScopeVehicle($v))) {
            $this->dispatch('notify', message: __('signed_contract.notify.scope_denied'), type: 'error');

            return;
        }
        $this->signContractNo = $c->contract_no;
        $this->signUrl = $c->signingUrl();
        $this->showSignModal = true;
    }

    /** 활성 세션 무르기 — 잘못 발급했을 때 되돌린다. 서명완료는 서비스가 막는다. */
    public function revokeSignature(int $contractId): void
    {
        $c = \App\Models\SignedContract::find($contractId);
        if (! $c) {
            return;
        }
        // §8 #26 — mutating 액션은 매번 재인가(contractId 는 클라이언트가 주입 가능).
        $user = auth()->user();
        $vehicles = \App\Models\Vehicle::whereIn('id', $c->vehicle_ids ?? [])->get();
        if ($vehicles->isEmpty() || ! $vehicles->every(fn ($v) => $user->canScopeVehicle($v))) {
            $this->dispatch('notify', message: __('signed_contract.notify.scope_denied'), type: 'error');

            return;
        }
        try {
            app(\App\Services\Documents\SigningSessionService::class)->revoke($c);
        } catch (\DomainException $e) {
            $this->dispatch('notify', message: $e->getMessage(), type: 'warning');

            return;
        }
        $this->showSignModal = false;
        unset($this->editingSign);
        $this->dispatch('notify', message: __('signed_contract.notify.revoked'), type: 'success');
    }

    /**
     * ② 하이브리드 — 선택한 export 차량들이 "한 선적 묶음(batch)"에 온전히 속하면 그 batch_id 반환.
     * 여러 묶음에 걸치거나 묶음 없으면 null → 면허비 딥링크 비노출(완전묶음만 허용, 부분/혼합 실수 차단).
     */
    #[Computed]
    public function selectedBundle(): ?string
    {
        if (empty($this->shipDocIds)) {
            return null;
        }
        $batches = ShippingRequest::whereIn('vehicle_id', $this->shipDocIds)
            ->where('status', '!=', ShippingRequest::STATUS_CANCELLED)
            ->pluck('batch_id')->unique()->values();

        return $batches->count() === 1 ? (string) $batches->first() : null;
    }

    // ── 누적검색 (차량번호로 하나씩 검색 → 선택셋 shipDocIds 에 누적) ──────────
    //   접이식 검색란. 목록 검색·페이지를 바꿔도 shipDocIds 는 유지되므로(리셋 없음) 여러 검색에 걸쳐 누적된다.
    //   누적된 셋이 곧 「선적요청으로 묶기」 대상. (jin 2026-07-08 — board 지연 대비 ERP 자체 묶음.)
    public bool $accumSearchOpen = false;

    public string $accumSearchTerm = '';

    public function toggleAccumSearch(): void
    {
        $this->accumSearchOpen = ! $this->accumSearchOpen;
    }

    /** 한 번 검색에 쌓는 상한 — 「1」처럼 넓은 검색어로 수천 대가 쌓이지 않게. */
    private const ACCUM_MAX_PER_SEARCH = 100;

    /**
     * 누적검색 (🔀 jin 2026-10-21 재설계) — 검색할 때마다 걸린 차를 **목록에 쌓는다**.
     *   1번 차 검색 → 2번 차 검색 → 3번 차 검색 = 목록에 3대.
     *   구 (a)안(07-09)은 검색어로 목록을 갈아끼워서, 체크한 차만 칩으로 남았다(jin «체크할 때만 누적이 된다»).
     *   - 쌓인 셋 = `ids`(URL ?ids=). 목록 필터 체인(filteredVehicleQuery)이 이미 그걸로 좁힌다 — 새 축을 만들지 않는다.
     *   - 찾는 범위 = 지금 화면 필터 그대로(담당 범위·진행상태 등) — 담았는데 목록에 안 보이는 차가 없게.
     *   - 여러 대가 걸리면 전부(jin). 이미 쌓인 차는 다시 안 넣는다.
     *   - 일괄 작업(선적요청 묶기·서류) 대상은 종전대로 **체크해야** 들어간다(jin).
     */
    public function searchAccum(): void
    {
        $term = SearchTerm::of($this->accumSearchTerm);
        if ($term === '') {
            return;
        }

        $kept = $this->accumIdList();
        [$search, $vin, $ids] = [$this->search, $this->vinSearch, $this->ids];
        // 🎯 차량번호 OR 차대번호 **두 칸만** 본다 (jin 2026-12-02 «차대번호 검색하는데 다른 것이 같이 검색된다»).
        //    구: 메인 검색칸과 같은 넓은 검색(브랜드·차종·소유자·신고번호·선박·컨테이너·B/L·구입처·송금인·발송번호)이라
        //    차대번호 끝자리가 컨테이너번호·B/L 번호 같은 다른 칸에 걸린 차까지 쌓였다. 메인 검색칸은 종전대로 넓다.
        //    쌓인 셋 밖에서 찾아야 하므로 ids 는 잠시 비우고, 메인 검색어도 섞이지 않게 비운다.
        $this->search = '';
        $this->vinSearch = '';
        $this->ids = '';
        try {
            $found = $this->filteredVehicleQuery()
                ->where(fn ($q) => $q->where('vehicles.vehicle_number', 'like', SearchTerm::like($term))
                    ->orWhere('vehicles.nice_reg_vin', 'like', SearchTerm::like($term)))
                ->limit(self::ACCUM_MAX_PER_SEARCH + 1)
                ->pluck('id')->map(fn ($id) => (int) $id)->all();
        } finally {
            [$this->search, $this->vinSearch, $this->ids] = [$search, $vin, $ids];
        }

        if ($found === []) {
            $this->dispatch('notify', message: __('vehicle.accum.none', ['term' => $term]), type: 'error');

            return;
        }
        if (count($found) > self::ACCUM_MAX_PER_SEARCH) {
            $this->dispatch('notify', message: __('vehicle.accum.too_many', ['max' => self::ACCUM_MAX_PER_SEARCH]), type: 'error');

            return;
        }

        $new = array_values(array_diff($found, $kept));
        $this->ids = implode(',', array_merge($kept, $new));
        // 메인 검색칸이 남아 있으면 쌓인 셋과 겹쳐(AND) 방금 쌓은 차가 가려진다 — 비운다.
        $this->search = '';
        $this->vinSearch = '';
        $this->accumSearchTerm = '';
        unset($this->vehicles);
        $this->resetPage();

        $dup = count($found) - count($new);
        $this->dispatch('notify', type: $new === [] ? 'warning' : 'success', message: $new === []
            ? __('vehicle.accum.already', ['count' => $dup])
            : __('vehicle.accum.added', ['count' => count($new), 'total' => count($kept) + count($new)])
                .($dup > 0 ? ' '.__('vehicle.accum.dup_tail', ['count' => $dup]) : ''));
    }

    /** 쌓인 차량 id (순서 = 쌓인 순서). */
    private function accumIdList(): array
    {
        return array_values(array_unique(array_filter(array_map('intval', explode(',', $this->ids)))));
    }

    /** 쌓인 차 하나 빼기. 다 빠지면 목록이 평소대로 돌아온다. */
    public function removeAccumVehicle(int $id): void
    {
        $this->ids = implode(',', array_values(array_diff($this->accumIdList(), [$id])));
        unset($this->vehicles);
        $this->resetPage();
    }

    /** 쌓인 차 전부 비우기. 체크한 선택(shipDocIds)은 건드리지 않는다 — 그건 아래 액션바의 [선택 해제]. */
    public function clearAccum(): void
    {
        $this->ids = '';
        unset($this->vehicles);
        $this->resetPage();
    }

    /**
     * 쌓인 차량 칩 (쌓인 순서). `ids` 는 URL 로도 들어오므로 **볼 수 있는 차만** 그린다
     * (영업·관리가 남의 차 번호를 ?ids= 로 보지 않게 — 목록은 filteredVehicleQuery 가 이미 거른다).
     */
    #[Computed]
    public function accumVehicles()
    {
        $order = array_flip($this->accumIdList());
        if ($order === []) {
            return collect();
        }
        $user = auth()->user();

        return Vehicle::whereIn('id', array_keys($order))->get(['id', 'vehicle_number', 'salesman_id'])
            ->filter(fn ($v) => $user?->canScopeVehicle($v))
            ->sortBy(fn ($v) => $order[$v->id])->values();
    }

    public function removeFromAccumulation(int $id): void
    {
        // 저장은 문자열 — 행 체크박스(wire:model.live + value="{id}")와 타입이 어긋나면
        // 남은 차량이 안 눌린 것처럼 보이고, 다시 누를 때 두 벌로 쌓인다(toggleAllShipDocs 와 동일 규칙).
        $this->shipDocIds = array_map('strval', array_values(array_filter(
            array_map('intval', $this->shipDocIds),
            fn ($x) => $x !== $id
        )));
        unset($this->selectedShipVehicles);
    }

    /** 선택된 선적 묶기 대상 차량 (칩 표시용). 검색·페이지를 바꿔도 유지되는 누적 선택셋. */
    #[\Livewire\Attributes\Computed]
    public function selectedShipVehicles()
    {
        $ids = array_values(array_filter(array_map('intval', $this->shipDocIds)));
        if (empty($ids)) {
            return collect();
        }

        return Vehicle::whereIn('id', $ids)->get(['id', 'vehicle_number']);
    }

    /**
     * 누적/선택한 차량을 하나의 선적요청 묶음(batch)으로 생성 → 「선적요청」 화면으로 이동.
     * board 지연 대비 ERP 자체 묶음(jin 2026-07-08). board 발과 동일 파이프라인 — 이후 씬은 동일.
     *  - 권한 = canAccessClearance (관리·수출통관·admin·manager). 차량별 canScopeVehicle 재인가(IDOR).
     *  - export 채널만. 이미 open 묶음(requested/in_progress)인 차량은 skip(이중 묶음 방지).
     *  - 값 = 각 차량 export 값 그대로(buyer/consignee/method). method 미지정이면 RORO(컬럼 NOT NULL). status=requested.
     */
    public function bundleToShipping(): void
    {
        $user = auth()->user();
        abort_unless((bool) $user?->canAccessClearance(), 403);

        $ids = array_values(array_unique(array_map('intval', $this->shipDocIds)));
        if (empty($ids)) {
            $this->dispatch('notify', message: __('vehicle.accum.bundle_empty'), type: 'error');

            return;
        }

        $vehicles = Vehicle::whereIn('id', $ids)->get();
        $batchId = (string) \Illuminate\Support\Str::uuid();
        $created = [];
        $skipped = [];

        \Illuminate\Support\Facades\DB::transaction(function () use ($vehicles, $user, $batchId, &$created, &$skipped) {
            foreach ($vehicles as $vehicle) {
                if (! $user->canScopeVehicle($vehicle)) {
                    $skipped[] = $vehicle->vehicle_number;   // 스코프 밖

                    continue;
                }
                if ($vehicle->sales_channel !== 'export') {
                    $skipped[] = $vehicle->vehicle_number;   // 수출 채널만

                    continue;
                }
                $inOpen = ShippingRequest::where('vehicle_id', $vehicle->id)
                    ->whereIn('status', ShippingRequest::OPEN_STATUSES)
                    ->exists();
                if ($inOpen) {
                    $skipped[] = $vehicle->vehicle_number;   // 이미 진행중 묶음 있음

                    continue;
                }

                ShippingRequest::create([
                    'batch_id' => $batchId,
                    'vehicle_id' => $vehicle->id,
                    // 🔀 2026-11-14 — 수출 탭 바이어가 아직 비어 있으면 판매 바이어로. 비워 두면 board 가 그 영업의 묶음을 다시 못 보낸다
                    //    (ssancarerp 2묶음 실측 — 이한성 11-09 · 임윤태 09-30, 둘 다 이 화면에서 묶였다).
                    'buyer_id' => $vehicle->export_buyer_id ?: ($vehicle->buyer_id ?: null),
                    'consignee_id' => $vehicle->export_consignee_id ?: null,
                    // 컬럼 NOT NULL — 미지정 차량은 RORO 기본값(선적요청 화면/차량편집에서 정정 가능)
                    'shipping_method' => in_array($vehicle->shipping_method, ShippingRequest::METHODS, true)
                        ? $vehicle->shipping_method : ShippingRequest::METHODS[0],
                    'requested_by_email' => $user->email,
                    'status' => ShippingRequest::STATUS_REQUESTED,
                    'requested_at' => now(),
                ]);
                $this->fireShippingRequestAlarm($vehicle);
                $created[] = $vehicle->id;
            }
        });

        if (empty($created)) {
            $this->dispatch('notify', message: __('vehicle.accum.bundle_all_skipped', ['skipped' => implode(', ', $skipped)]), type: 'error');

            return;
        }

        $this->shipDocIds = [];
        $this->accumSearchOpen = false;

        session()->flash('bundle_created', [
            'count' => count($created),
            'skipped' => $skipped,
        ]);

        $this->redirect(route('erp.shipping-requests.index', ['search' => $batchId]), navigate: true);
    }

    /** 선적요청 알람 — 수출통관(board store() 와 동일). 관리도 scopeVisibleTo 로 가시. */
    private function fireShippingRequestAlarm(Vehicle $vehicle): void
    {
        $alarm = TaskAlarm::firstOrNew([
            'type' => 'shipping_requested', 'vehicle_id' => $vehicle->id, 'resolved_at' => null,
        ]);
        $alarm->target_role = '수출통관';
        $alarm->due_date = now();
        $alarm->message_meta = TaskAlarm::sanitizeMeta([
            'vehicle_number' => $vehicle->vehicle_number,
            'shipping_method' => $vehicle->shipping_method,
        ]);
        $alarm->save();
    }

    // ── 탁송비 명세서 일괄 기입 (건바이건 비용 — 위카 등 업체 명세서 붙여넣기 → 차량번호 매칭) ──
    //   면허비(묶음 n/1)와 정반대 축: 묶음 무관, 전체 차량 대상(canApprove). 비용 컬럼만 기입(BulkVehicleCostService).
    public bool $showCostImport = false;

    public string $costImportColumn = 'cost_towing';

    public string $costImportCompany = 'wika';   // 거래처(서식) — 회사별 좌표 파서 분기

    public string $costImportRaw = '';

    public $costImportFile = null;   // xlsx 직접 업로드 (위카 등 업체 명세서 파일)

    // ['matched' => [['id','number','model','current','amount'], ...], 'unmatched' => [['number','amount'], ...]]
    public array $costImportParsed = [];

    /** 같은 파일을 두 번 올린 것을 알고도 적용(더하기 모드 전용 — 기본 차단). */
    public bool $costImportForce = false;

    /** 더하기 모드 — 🔀 2026-11-26 jin «명세서 기입으로 들어가는 모든 금액은 기존 금액의 플러스로» — 탁송비·면허비·캐리비·보험료 전부.
     *  기존 0원이면 올린 금액 그대로. 이미 적힌 금액은 건드리지 않고 앞으로 올리는 것만 더한다. 정정 재업로드는 차량 창에서 손으로 고친다.
     *  같은 파일 두 번 올리기는 지문으로 막는다(아래). ⚠️ 선적요청 화면 「면허비 n/1」은 다른 경로라 덮어쓰기 그대로(BulkVehicleCostService 기본값).
     *  옛 주석: 보험료만. 달마다 갱신분이 쌓이므로 기존 금액에 더한다(jin 2026-11-02 «덮어쓰기 아니고 + 더해야»). */
    public function costImportAccumulates(): bool
    {
        return in_array($this->costImportColumn, \App\Models\Vehicle::BULK_COST_UPLOAD_FIELDS, true);
    }

    /** 올린 파일의 지문 — 컬럼 + (차량 id:금액) 정렬 목록. 같은 파일을 다시 올리면 같은 값이 나온다. */
    private function costImportFingerprint(array $amounts): string
    {
        ksort($amounts);
        $pairs = [];
        foreach ($amounts as $id => $amt) {
            $pairs[] = $id.':'.$amt;
        }

        return sha1($this->costImportColumn.'|'.implode(',', $pairs));
    }

    /** 최근 적용한 파일 지문 목록(회사별 설정, 최근 50개) — 더하기 모드 재업로드 차단용. */
    private function costImportFingerprintKey(): string
    {
        return 'cost_import_fingerprints_'.\App\Models\Setting::companyTemplateSet();
    }

    // ── EMS / DHL 발송 내역 일괄 기입 (jin 2026-08-31) ────────────
    //   실무 관리표가 「한 발송 = 차대번호 여러 개」 형태라, 그 칸을 그대로 붙여넣으면 되게 만든다.
    //   금액은 총액을 넣고 N/1 로 쪼갠다(나머지 원은 첫 차량).
    public bool $showShipBulk = false;

    public string $shipBulkCarrier = 'ems';

    public string $shipBulkTrackingNo = '';

    public string $shipBulkDate = '';

    public string $shipBulkTotal = '';

    /** 차대번호 또는 차량번호 — 공백·줄바꿈·쉼표 아무거나로 구분. */
    public string $shipBulkRaw = '';

    /** 미리보기 결과 — 실제 기입과 **같은 판정 함수**가 만든다(SKILLS §8 #67). */
    public array $shipBulkPlan = [];

    /** 붙여넣기에서 못 찾은 토큰 — 유령 데이터가 조용히 생기지 않게 화면에 그대로 보여준다. */
    public array $shipBulkUnmatched = [];

    /** 열 때 자동으로 채워진 대상 대수 — 「체크한 3대를 넣었습니다」 안내용(0이면 안 뜬다). */
    public int $shipBulkFromSelection = 0;

    public function openShipmentBulk(): void
    {
        abort_unless(auth()->user()?->canApprove(), 403);
        $this->reset(['shipBulkTrackingNo', 'shipBulkTotal', 'shipBulkRaw', 'shipBulkPlan', 'shipBulkUnmatched']);
        $this->shipBulkCarrier = 'ems';
        $this->shipBulkDate = today()->toDateString();

        // 체크해 둔 차량을 **열 때 바로** 대상칸에 넣는다 (jin 2026-09-01) — 버튼을 한 번 더 누르게 하지 않는다.
        //   ⚠️ `shipDocIds` 는 검색을 바꿔도 유지되는 누적 셋이라, 몇 대가 들어왔는지 화면에 적어준다.
        //      안 적으면 «내가 고른 줄 몰랐던 차» 가 조용히 섞인다.
        $numbers = Vehicle::whereIn('id', array_map('intval', $this->shipDocIds))
            ->pluck('vehicle_number')->filter()->all();
        $this->shipBulkRaw = implode(PHP_EOL, $numbers);
        $this->shipBulkFromSelection = count($numbers);

        $this->showShipBulk = true;
    }

    public function closeShipmentBulk(): void
    {
        $this->showShipBulk = false;
    }

    /**
     * 붙여넣은 토큰 → 차량 id. 차대번호(17자 등 영숫자) 우선, 그 다음 차량번호.
     * 못 찾은 토큰은 **버리지 않고 돌려준다** — 조용히 빠지면 「몇 대가 왜 없지」가 된다.
     *
     * @return array{ids:list<int>, unmatched:list<string>}
     */
    private function resolveShipBulkVehicles(): array
    {
        $tokens = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/u', $this->shipBulkRaw) ?: [])));
        $ids = [];
        $unmatched = [];

        foreach (array_unique($tokens) as $token) {
            $plate = preg_match('/^\d{2,3}[가-힣]\d{4}$/u', $token) === 1;
            $vehicle = $plate
                ? Vehicle::where('vehicle_number', $token)->first()
                : (Vehicle::where('nice_reg_vin', strtoupper($token))->first()
                    ?? (strlen($token) >= 6 ? Vehicle::where('nice_reg_vin', 'like', '%'.strtoupper($token))->first() : null));

            if ($vehicle) {
                $ids[] = $vehicle->id;
            } else {
                $unmatched[] = $token;
            }
        }

        return ['ids' => array_values(array_unique($ids)), 'unmatched' => $unmatched];
    }

    public function previewShipmentBulk(): void
    {
        abort_unless(auth()->user()?->canApprove(), 403);
        $resolved = $this->resolveShipBulkVehicles();
        $this->shipBulkUnmatched = $resolved['unmatched'];
        $this->shipBulkPlan = app(\App\Services\BulkVehicleShipmentService::class)->plan(
            $this->shipBulkCarrier,
            $this->shipBulkTrackingNo,
            $resolved['ids'],
            (int) round((float) str_replace(',', '', $this->shipBulkTotal)),
            auth()->user(),
        );
    }

    public function applyShipmentBulk(): void
    {
        abort_unless(auth()->user()?->canApprove(), 403);
        $resolved = $this->resolveShipBulkVehicles();
        $total = (int) round((float) str_replace(',', '', $this->shipBulkTotal));
        $label = $this->shipBulkCarrier === 'dhl' ? 'DHL' : 'EMS';
        // 📮 접수일이 날짜가 아니면 기입하지 않는다(2026-11-14) — 구: 조용히 빈 날짜로 들어갔다.
        if (trim($this->shipBulkDate) !== '' && \App\Services\BulkVehicleShipmentService::normalizeDate($this->shipBulkDate) === null) {
            $msg = __('vehicle.shipment_bad_date', ['value' => trim($this->shipBulkDate)]);
            $this->addError('shipBulkDate', $msg);
            $this->dispatch('notify', message: $msg, type: 'error');

            return;
        }

        try {
            $out = app(\App\Services\BulkVehicleShipmentService::class)->apply(
                $this->shipBulkCarrier,
                $this->shipBulkTrackingNo,
                $resolved['ids'],
                $total,
                $this->shipBulkDate,
                auth()->user(),
                $label.' 발송 일괄 기입 ('.now()->format('Y-m-d').', 번호 '.$this->shipBulkTrackingNo
                    .', 총 '.number_format($total).'원, '.count($resolved['ids']).'대)',
            );
        } catch (\Throwable $e) {
            $this->dispatch('notify', message: $e->getMessage(), type: 'error');

            return;
        }

        $this->showShipBulk = false;
        unset($this->vehicles);
        $this->dispatch('notify', type: 'success', message: __('vehicle.ship_import.done', [
            'applied' => $out['applied'], 'unchanged' => $out['unchanged'],
            'removed' => $out['removed'], 'skipped' => count($out['skipped']),
        ]));
    }

    public function openCostImport(): void
    {
        abort_unless((bool) auth()->user()?->canCorrectSecondaryCosts(), 403);   // 명세서 기입 = 재무 이상(jin 2026-11-14)
        $this->reset(['costImportRaw', 'costImportFile', 'costImportParsed', 'costImportForce']);
        $this->costImportColumn = 'cost_towing';
        $this->costImportCompany = 'wika';
        $this->showCostImport = true;
    }

    public function closeCostImport(): void
    {
        $this->showCostImport = false;
        $this->reset(['costImportRaw', 'costImportFile', 'costImportParsed', 'costImportForce']);
    }

    /** 대상 비용 전환 시 미리보기 초기화 + 거래처를 해당 비용의 기본값으로 리셋(현대A1 선택 후 면허 전환 시 stale 방지). */
    public function updatedCostImportColumn(): void
    {
        $this->costImportCompany = \App\Models\Vehicle::COST_IMPORT_DEFAULT_COMPANY[$this->costImportColumn] ?? 'wika';
        $this->reset(['costImportRaw', 'costImportFile', 'costImportParsed']);
    }

    /** 거래처(서식) 전환 시 미리보기 초기화 — 회사별 파서 포맷이 달라 잔여 미리보기 혼선 방지. */
    public function updatedCostImportCompany(): void
    {
        $this->reset(['costImportRaw', 'costImportFile', 'costImportParsed']);
    }

    /** 거래처 화이트리스트 검증 — costImportCompany 는 wire:model 이라 클라 주입 가능(IDOR 방어, SKILLS #26). */
    private function assertCostCompanyValid(): void
    {
        $valid = \App\Models\Vehicle::COST_IMPORT_COMPANIES[$this->costImportColumn] ?? [];
        abort_unless(in_array($this->costImportCompany, $valid, true), 422);
    }

    /** 붙여넣은 명세서 파싱 — 줄 단위. */
    public function parseCostImport(): void
    {
        abort_unless((bool) auth()->user()?->canCorrectSecondaryCosts(), 403);   // 명세서 기입 = 재무 이상(jin 2026-11-14)
        abort_unless(in_array($this->costImportColumn, \App\Models\Vehicle::BULK_COST_UPLOAD_FIELDS, true), 422);
        // 붙여넣기는 위카(범용 파서)만 — 좌표 파서 회사는 셀 위치 고정이라 xlsx 전용(차종 숫자 오파싱 방지).
        abort_unless($this->costImportColumn === 'cost_towing' && $this->costImportCompany === 'wika', 422);

        $rows = [];
        foreach (preg_split('/\r\n|\r|\n/', trim($this->costImportRaw)) as $line) {
            $parsed = $this->parseCostLine($line);
            if ($parsed) {
                $rows[] = $parsed;
            }
        }
        $this->applyCostRowsToPreview($rows);
    }

    /** 파일 선택 즉시 자동 파싱 — 「파일 읽기」 누락으로 미리보기 안 뜨는 마찰 제거. */
    public function updatedCostImportFile(): void
    {
        if ($this->costImportFile) {
            $this->parseCostImportFile();
        }
    }

    /** xlsx 업로드 파싱 — 각 행의 셀을 이어붙여 줄 단위 파서에 넣음(위카 시트0: E=차량번호·J=합계 자동). */
    public function parseCostImportFile(): void
    {
        abort_unless((bool) auth()->user()?->canCorrectSecondaryCosts(), 403);   // 명세서 기입 = 재무 이상(jin 2026-11-14)
        abort_unless(in_array($this->costImportColumn, \App\Models\Vehicle::BULK_COST_UPLOAD_FIELDS, true), 422);
        $this->assertCostCompanyValid();
        $this->validate(['costImportFile' => ['required', 'file', 'mimes:xlsx,xls', 'max:10240']]);

        // 면허비 — 뮤추얼만 xlsx 파서(2행 1레코드·수출신고번호 n/1). 성지는 선적요청 딥링크라 업로드 없음.
        if ($this->costImportColumn === 'cost_license') {
            abort_if($this->costImportCompany === 'seongji', 422);
            $this->parseLicenseFile();

            return;
        }

        // 탁송비 — 구천육·현대A1 은 좌표 고정 파서, 위카는 기존 범용 파서.
        if (isset(\App\Models\Vehicle::TOWING_IMPORT_LAYOUTS[$this->costImportCompany])) {
            $rows = $this->parseTowingByLayout(\App\Models\Vehicle::TOWING_IMPORT_LAYOUTS[$this->costImportCompany]);
        } else {
            try {
                $rows = [];
                $sheet = $this->loadCostStatementSheet();
                foreach ($sheet->getRowIterator() as $row) {
                    $cells = [];
                    $it = $row->getCellIterator();
                    $it->setIterateOnlyExistingCells(false);
                    foreach ($it as $cell) {
                        $cells[] = trim((string) $cell->getCalculatedValue());
                    }
                    $parsed = $this->parseCostLine(implode(' ', $cells));
                    if ($parsed) {
                        $rows[] = $parsed;
                    }
                }
            } catch (\Throwable $e) {
                $this->dispatch('notify', message: __('vehicle.cost_import.file_error'), type: 'error');

                return;
            }
        }
        $this->applyCostRowsToPreview($rows);
    }

    /**
     * 명세서 첫 시트를 **값만** 읽는다 (2026-11-03 ssancarerp 128MB 초과 3건 — 업로드 36~66초 뒤 500).
     *   `IOFactory::load()` 는 서식·빈 칸까지 셀 객체로 올려 서식이 넓게 칠해진 명세서에서 메모리가 터졌다.
     *   파서는 값(getCalculatedValue)만 쓰므로 서식·빈 칸은 버린다. 수식은 그대로 남아 계산된다.
     *   ⚠️ 메모리 초과는 Fatal 이라 아래 catch 로 못 잡는다 — 화면이 「파일 오류」 없이 죽는다.
     */
    private function loadCostStatementSheet(): \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet
    {
        return $this->loadCostStatementBook()->getSheet(0);
    }

    /** 명세서 파일 전체(모든 시트)를 값만 읽는다 — 머리글로 시트를 찾는 서식(현대A1)용. */
    private function loadCostStatementBook(): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $path = $this->costImportFile->getRealPath();
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);

        return $reader->load($path);
    }

    /**
     * 머리글로 시트 · 머리글 행 · 열을 찾는다 (2026-12-03 — 현대A1 11월분에서 열이 2개 늘어 L 이 공급가가 됐다).
     *   앞 20행 안에서 「차량번호」 머리글과 금액 머리글이 **같은 줄에** 있는 첫 시트를 쓴다(요약 시트는 건너뛰고,
     *   「통합」 뒤의 담당자별 시트는 읽지 않아 두 번 세지 않는다). 금액 머리글은 $headers['amount'] 의 앞 이름부터.
     *   머리글은 공백 · 줄바꿈을 뺀 뒤 통째로 같아야 한다(「공급가」를 「합계」로 읽지 않게).
     *
     * @return array{0:\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet,1:int,2:string,3:string}|null
     */
    private function locateStatementColumns(\PhpOffice\PhpSpreadsheet\Spreadsheet $book, array $headers): ?array
    {
        foreach ($book->getAllSheets() as $sheet) {
            $lastCol = min(60, \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestColumn()));
            $lastRow = min(20, $sheet->getHighestRow());
            for ($r = 1; $r <= $lastRow; $r++) {
                $byName = [];
                for ($c = 1; $c <= $lastCol; $c++) {
                    $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c);
                    $name = preg_replace('/\s+/u', '', (string) $sheet->getCell($col.$r)->getCalculatedValue());
                    if ($name !== '' && ! isset($byName[$name])) {
                        $byName[$name] = $col;
                    }
                }
                $plateCol = null;
                foreach ($headers['plate'] as $name) {
                    $plateCol ??= $byName[$name] ?? null;
                }
                $amountCol = null;
                foreach ($headers['amount'] as $name) {
                    $amountCol ??= $byName[$name] ?? null;
                }
                if ($plateCol !== null && $amountCol !== null) {
                    return [$sheet, $r, $plateCol, $amountCol];
                }
            }
        }

        return null;
    }

    /**
     * 회사별 좌표 고정 탁송비 파서 — 지정 시작행부터 차량번호열·금액 성분열을 직접 읽는다.
     * 범용 '마지막 숫자' 파서의 차종 숫자(아우디 Q5→5)·비고 오파싱을 피한다. 금액=성분열 합(수식셀 의존 X).
     */
    private function parseTowingByLayout(array $layout): array
    {
        $rows = [];
        try {
            $book = $this->loadCostStatementBook();
            $sheet = $book->getSheet(0);
            if (isset($layout['headers'])) {
                $found = $this->locateStatementColumns($book, $layout['headers']);
                if ($found === null) {
                    $this->dispatch('notify', message: __('vehicle.cost_import.header_not_found', [
                        'plate' => implode(' / ', $layout['headers']['plate']),
                        'amount' => implode(' / ', $layout['headers']['amount']),
                    ]), type: 'error');

                    return [];
                }
                [$sheet, $headerRow, $plateCol, $amountCol] = $found;
                $layout = ['start' => $headerRow + 1, 'plate' => $plateCol, 'amount' => [$amountCol]] + $layout;
            }
            $highest = $sheet->getHighestRow();
            for ($r = $layout['start']; $r <= $highest; $r++) {
                // 차량번호 — 공백 제거 후 칸 안에서 번호 모양을 **찾아 꺼낸다**(합계행·빈행·헤더 skip).
                //   🔀 2026-11-05 — 통째 일치에서 추출로: 글로비스 명세서에 `[08모5171]`(8월분)·`35보9567벤츠`(9월분)처럼
                //   번호 앞뒤에 글자가 붙어 와서 그 줄이 조용히 빠졌다(9월분 2줄 187,000원).
                $cellText = preg_replace('/\s+/u', '', (string) $sheet->getCell($layout['plate'].$r)->getCalculatedValue());
                if (! preg_match('/(?<!\d)\d{2,3}[가-힣]\d{4}(?!\d)/u', $cellText, $plateMatch)) {   // 숫자에 이어 붙은 건 번호가 아니다
                    continue;
                }
                $plate = $plateMatch[0];
                // 금액 = 성분열 합(구천육 F+G) — 총액 정의를 코드에 명시. 현대A1 은 머리글로 찾은 「청구금액」(없으면 「합계」) 한 열.
                $amount = 0;
                foreach ($layout['amount'] as $col) {
                    $amount += (int) str_replace(',', '', (string) $sheet->getCell($col.$r)->getCalculatedValue());
                }
                if ($amount <= 0) {
                    continue;
                }
                $row = ['plate' => $plate, 'amount' => $amount];
                // 차대번호(데일리) — 대문자·공백 제거. 17자가 아니면 없는 것으로 본다(번호만으로 매칭).
                if (isset($layout['vin'])) {
                    $vin = strtoupper(preg_replace('/\s+/u', '', (string) $sheet->getCell($layout['vin'].$r)->getCalculatedValue()));
                    $row['vin'] = strlen($vin) === 17 ? $vin : null;
                }
                $rows[] = $row;
            }
        } catch (\Throwable $e) {
            $this->dispatch('notify', message: __('vehicle.cost_import.file_error'), type: 'error');

            return [];
        }

        return $rows;
    }

    /** 한 줄에서 차량번호(2~3숫자+한글+4숫자) + 금액(차량번호 제외 마지막 숫자=합계) 추출. */
    private function parseCostLine(string $line): ?array
    {
        $line = trim($line);
        if ($line === '' || ! preg_match('/(\d{2,3}\s*[가-힣]\s*\d{4})/u', $line, $m)) {
            return null;
        }
        $plate = preg_replace('/\s+/u', '', $m[1]);
        $rest = str_replace($m[1], ' ', $line);
        if (! preg_match_all('/[\d,]+/', $rest, $nums) || empty($nums[0])) {
            return null;
        }

        return ['plate' => $plate, 'amount' => (int) str_replace(',', '', end($nums[0]))];
    }

    /** 추출 행(plate/amount) → 차량번호 매칭 → 미리보기(matched/unmatched). 같은 차량번호 첫 줄만. */
    private function applyCostRowsToPreview(array $rows): void
    {
        // 같은 차량번호가 여러 줄(취소 후 재진행 등)이면 금액 합산 (jin 2026-07-03). 등장 순서 유지.
        $sums = [];
        $order = [];
        $vins = [];   // 차대번호(있는 서식만) — 같은 번호의 첫 17자 값
        foreach ($rows as $r) {
            if (! isset($sums[$r['plate']])) {
                $order[] = $r['plate'];
                $sums[$r['plate']] = 0;
            }
            $sums[$r['plate']] += $r['amount'];
            if (! empty($r['vin']) && empty($vins[$r['plate']])) {
                $vins[$r['plate']] = $r['vin'];
            }
        }

        $matched = [];
        $unmatched = [];
        foreach ($order as $plate) {
            $amount = $sums[$plate];
            $vin = $vins[$plate] ?? null;
            $note = null;
            $reason = null;
            $byPlate = \App\Models\Vehicle::where('vehicle_number', $plate)->get();
            if ($vin === null) {
                $vehicle = $byPlate->first();
            } else {
                // 🔑 차대번호가 있는 서식(데일리 보험료)은 번호 + 차대번호가 함께 맞아야 한다 (jin 2026-10-01).
                //   번호판은 말소 뒤 재사용되므로 같은 번호의 다른 차에 기입되는 사고를 막는다.
                //   ERP 에 차대번호가 비어 있으면(NICE 미조회) 번호만으로 받는다 — 비교할 것이 없다.
                $vehicle = $byPlate->first(fn ($v) => strtoupper(trim((string) $v->nice_reg_vin)) === $vin)
                    ?? $byPlate->first(fn ($v) => trim((string) $v->nice_reg_vin) === '');
                if (! $vehicle && $byPlate->isNotEmpty()) {
                    $reason = 'vin_mismatch';   // 번호는 있는데 차대번호가 다른 차 — 기입하지 않는다
                } elseif (! $vehicle) {
                    // 번호로 못 찾으면 차대번호로 — 번호판이 바뀐 차(재등록 등). 명세서 번호를 같이 보여준다.
                    $vehicle = \App\Models\Vehicle::where('nice_reg_vin', $vin)->first();
                    $note = $vehicle ? 'vin_only' : null;
                }
            }
            if ($vehicle) {
                $matched[] = [
                    'id' => $vehicle->id,
                    'number' => $vehicle->vehicle_number,
                    'file_number' => $plate,
                    'note' => $note,
                    'model' => trim(($vehicle->brand ?? '').' '.($vehicle->model_type ?? '')),
                    'current' => (int) $vehicle->{$this->costImportColumn},
                    'amount' => $amount,
                    // 2차 정산 마감 차량 = 재업로드로 안 건드림(보호). 미리보기에서 회색 '마감' 표시.
                    'finalized' => $vehicle->settlements()->where('secondary_status', 'closed')->exists(),
                ];
            } else {
                $unmatched[] = ['number' => $plate, 'amount' => $amount, 'reason' => $reason];
            }
        }

        $this->costImportParsed = ['matched' => $matched, 'unmatched' => $unmatched];

        if (empty($matched) && empty($unmatched)) {
            $this->dispatch('notify', message: __('vehicle.cost_import.parse_empty'), type: 'warning');
        }
    }

    /**
     * 면허비 명세서 파싱 — 통관 면허비 시트(2행 1레코드) → 수출신고번호로 ERP 차량 묶음 매칭 → 합계 n/1 분배.
     *   레코드 = 홀수행(신고번호 B·품명 E) + 짝수행(수량 E·합계 J). 합계 = 수수료+부가세(통관 면허비 총액).
     *   n/1 분모 = 파일 수량(짝수행 E). 매칭수 ≠ 수량이면 미리보기에 경고(수량 기준 분배 유지 — 개별 몫 왜곡 방지).
     */
    private function parseLicenseFile(): void
    {
        try {
            $records = $this->extractLicenseRecords($this->loadCostStatementSheet());
        } catch (\Throwable $e) {
            $this->dispatch('notify', message: __('vehicle.cost_import.file_error'), type: 'error');

            return;
        }
        $this->applyLicenseRecordsToPreview($records);
    }

    /** 면허비 시트에서 레코드 추출 — B열 숫자 10자리 이상 = 신고번호 행(홀수), 다음 행(짝수)에서 수량(E)·합계(J). */
    private function extractLicenseRecords(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): array
    {
        $records = [];
        $highest = $sheet->getHighestRow();
        for ($r = 1; $r <= $highest; $r++) {
            $decl = trim((string) $sheet->getCell('B'.$r)->getCalculatedValue());
            // 신고번호 판별: 숫자 10자리 이상(날짜 8자리·헤더 텍스트와 구분).
            if (strlen(preg_replace('/\D/', '', $decl)) < 10) {
                continue;
            }
            $qty = (int) preg_replace('/\D/', '', (string) $sheet->getCell('E'.($r + 1))->getCalculatedValue());
            $total = (int) str_replace(',', '', (string) $sheet->getCell('J'.($r + 1))->getCalculatedValue());
            if ($total <= 0) {
                continue;
            }
            $records[] = [
                'decl' => $decl,
                'car_name' => trim((string) $sheet->getCell('E'.$r)->getCalculatedValue()),
                'qty' => $qty,
                'total' => $total,
            ];
        }

        return $records;
    }

    /** 추출 레코드 → 수출신고번호 정규화 매칭 → 수량 n/1 → 미리보기(matched 평탄화 + groups 요약 + unmatched). */
    private function applyLicenseRecordsToPreview(array $records): void
    {
        $matched = [];
        $unmatched = [];
        $groups = [];
        foreach ($records as $rec) {
            $norm = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $rec['decl']));
            if ($norm === '') {
                continue;
            }
            // 저장 포맷 변동(대시·공백·끝문자) 흡수 — 정규화 후 비교.
            $vehicles = \App\Models\Vehicle::whereRaw(
                "UPPER(REPLACE(REPLACE(REPLACE(export_declaration_number,'-',''),' ',''),'.','')) = ?",
                [$norm]
            )->get();

            $count = $vehicles->count();
            // 분모 = 파일 수량 우선(진짜 대수), 없으면 매칭수. 매칭 0 이면 미매칭 처리.
            $divisor = $rec['qty'] > 0 ? $rec['qty'] : $count;
            if ($count === 0 || $divisor === 0) {
                $unmatched[] = ['number' => $rec['decl'], 'amount' => $rec['total']];

                continue;
            }

            $per = intdiv($rec['total'], $divisor);
            // 정수나눗셈 반올림 잔여는 파일수량==매칭수(전부 ERP에 존재)일 때만 첫 차량에 흡수.
            // 수량 불일치(매칭<파일수량)면 누락 차 몫은 버림 → 미리보기 per 와 기입값 일치 (jin 2026-07-02).
            $remainder = $count === $divisor ? $rec['total'] - $per * $divisor : 0;
            $i = 0;
            foreach ($vehicles as $v) {
                $matched[] = [
                    'id' => $v->id,
                    'number' => $v->vehicle_number,
                    'model' => trim(($v->brand ?? '').' '.($v->model_type ?? '')),
                    'current' => (int) $v->cost_license,
                    'amount' => $per + ($i === 0 ? $remainder : 0),
                    'finalized' => $v->settlements()->where('secondary_status', 'closed')->exists(),
                    'decl' => $rec['decl'],
                ];
                $i++;
            }
            $groups[] = [
                'decl' => $rec['decl'],
                'car_name' => $rec['car_name'],
                'qty' => $rec['qty'],
                'matched' => $count,
                'total' => $rec['total'],
                'per' => $per,
                'mismatch' => $rec['qty'] > 0 && $rec['qty'] !== $count,
            ];
        }

        $this->costImportParsed = ['matched' => $matched, 'unmatched' => $unmatched, 'mode' => 'license', 'groups' => $groups];

        if (empty($matched) && empty($unmatched)) {
            $this->dispatch('notify', message: __('vehicle.cost_import.lic_parse_empty'), type: 'warning');
        }
    }

    /** 미리보기 확정 → 매칭 차량에 비용 일괄 기입(fleet-wide, 잠금해제 자동 + 감사). */
    public function applyCostImport(): void
    {
        abort_unless((bool) auth()->user()?->canCorrectSecondaryCosts(), 403);   // 명세서 기입 = 재무 이상(jin 2026-11-14)

        $amounts = [];
        $finalizedCount = 0;
        foreach ($this->costImportParsed['matched'] ?? [] as $row) {
            if (! empty($row['finalized'])) {
                $finalizedCount++;   // 2차 마감 = 재업로드로 안 건드림(제외)

                continue;
            }
            $amt = (int) round((float) str_replace(',', '', (string) ($row['amount'] ?? 0)));
            if ($amt < 0) {
                continue;
            }
            $amounts[(int) $row['id']] = $amt;
        }
        if (empty($amounts)) {
            $this->dispatch('notify', message: __('vehicle.cost_import.no_matched'), type: 'error');

            return;
        }

        $label = __('vehicle.field.'.$this->costImportColumn);
        $accumulate = $this->costImportAccumulates();
        $reason = $label.' 명세서 일괄 기입 ('.now()->format('Y-m-d').', '.count($amounts).'대'.($accumulate ? ', 기존 금액에 더함' : '').')';

        // 🔁 더하기 모드 재업로드 차단 — 같은 파일을 두 번 올리면 두 배가 된다(덮어쓰기엔 없던 위험).
        //   지문 = 컬럼 + 매칭 차량 id:금액 목록. 알고도 올리는 경우(같은 금액이 실제로 두 달 연속일 때)는 체크박스로 통과.
        $fp = $this->costImportFingerprint($amounts);
        $seen = json_decode((string) \App\Models\Setting::get($this->costImportFingerprintKey(), '[]'), true) ?: [];
        if ($accumulate && ! $this->costImportForce) {
            foreach ($seen as $row) {
                if (($row['fp'] ?? '') === $fp) {
                    $this->dispatch('notify', message: __('vehicle.cost_import.dup_blocked', ['at' => $row['at'] ?? '?', 'count' => $row['count'] ?? '?']), type: 'error');

                    return;
                }
            }
        }
        try {
            $res = app(\App\Services\BulkVehicleCostService::class)
                ->apply($this->costImportColumn, $amounts, auth()->user(), $reason, true, $accumulate);
        } catch (\Throwable $e) {
            // 한 대라도 저장 가드/제약에 걸리면 전체 롤백 — 사유를 토스트로 노출(무반응 방지).
            $this->dispatch('notify', message: __('vehicle.cost_import.apply_failed', ['msg' => $e->getMessage()]), type: 'error');

            return;
        }

        if ($accumulate && ($res['applied'] ?? 0) > 0) {
            $seen[] = ['fp' => $fp, 'at' => now()->format('Y-m-d H:i'), 'count' => count($amounts), 'user' => auth()->id()];
            \App\Models\Setting::updateOrCreate(['key' => $this->costImportFingerprintKey()],
                ['value' => json_encode(array_slice($seen, -50), JSON_UNESCAPED_UNICODE), 'type' => 'string']);
        }

        $this->closeCostImport();
        $msg = __('vehicle.cost_import.applied', ['count' => $res['applied']]);
        if (($res['unchanged'] ?? 0) > 0) {
            $msg .= ' '.__('vehicle.cost_import.unchanged_suffix', ['count' => $res['unchanged']]);
        }
        if ($finalizedCount > 0) {
            $msg .= ' '.__('vehicle.cost_import.finalized_suffix', ['count' => $finalizedCount]);
        }
        $this->dispatch('notify', message: $msg, type: 'success');
    }

    // 회의확장씬 #10 Phase 2-3 (2026-05-23) — 헤더 클릭 정렬.
    // localStorage 가 캐시 (Alpine), 진실은 Livewire property (server-side orderBy).
    public string $sortColumn = 'created_at';

    public string $sortDirection = 'desc';

    // DB 컬럼만 정렬 허용 (accessor 정렬 X — 페이지네이션 + accessor 호환 X).
    private const SORTABLE_COLUMNS = [
        'vehicle_number', 'brand', 'progress_status_cache',
        'purchase_date', 'sale_date', 'shipping_date', 'bl_issue_date',
        'salesman_id', 'sale_price', 'purchase_price', 'transport_fee', 'transport_fee_usd',
        'currency', 'exchange_rate', 'sales_channel', 'buyer_id', 'consignee_id', 'created_at',
        // 2026-08-09 — 아래 4개는 헤더에 정렬 버튼이 **이미 있었는데** 이 목록에 없어서
        //   눌러도 아무 일이 없었다(setSort 가 화이트리스트 밖이면 조용히 return — 에러도 안 난다).
        //   가드 = VehicleSortableColumnsTest(버튼과 화이트리스트 정적 대조).
        'eta_date', 'deregistration_date', 'nice_reg_vin', 'purchase_from',
        // 운항 필터와 짝 — 같은 배에 실린 차를 모아 본다.
        'vessel_name', 'export_declaration_number',
        // 서류 발송(EMS·DHL) — 등기번호·운송장번호·발송비·접수일 (jin 2026-08-31).
        'ems_tracking_no_cache', 'dhl_tracking_no_cache', 'shipping_fee_total_cache', 'shipping_sent_date_cache',
        'ems_fee_total_cache', 'dhl_fee_total_cache',
        // 전 컬럼 정렬 (jin 2026-10-14 «안 되는 항목도 있더라») — 컨테이너·B/L 번호·미수금(KRW 캐시).
        'container_number', 'bl_number', 'sale_unpaid_amount_krw_cache',
    ];

    /**
     * DB 컬럼이 아닌 표시 컬럼의 정렬식 (jin 2026-10-14 «모든 컬럼 오름차순·내림차순»).
     * 키 = 헤더 `$sortBtn` 키. 값 = ORDER BY 에 그대로 들어가는 SQL(MySQL·SQLite 공통 문법만).
     *  - purchase_total / sale_total = 화면 accessor(`purchase_total_amount` / `sale_total_amount`)와 같은 식.
     *  - unpaid_ratio = 미수 KRW 캐시 ÷ (총판매가 × 환율) — 화면의 `unpaid_ratio` 와 같은 분모(SKILLS §13). 환율 0·미입력은 NULL.
     *  - settlement_stage = 정산 유무·지급 여부 순(none < 있음 < paid). 화면 뱃지(운임대기 등)의 완전한 순서는 아니다 —
     *    뱃지는 accessor 체인(`settlementStage()`)이라 SQL 로 못 옮긴다. 「정산됨을 모으기」 용도.
     */
    /** 총판매가 SQL (= Vehicle::sale_total_amount, SKILLS §13 분모). ⚠️ freightTotalsByCurrency() 의 SUM 식도 같은 항이다 — 항을 바꾸면 같이. */
    private const SALE_TOTAL_SQL = '(COALESCE(vehicles.sale_price, 0) + COALESCE(vehicles.transport_fee, 0) + COALESCE(vehicles.sale_other_costs, 0) + COALESCE(vehicles.commission, 0) + COALESCE(vehicles.auto_loading, 0) - COALESCE(vehicles.tax_dc, 0))';

    private const SORT_EXPRESSIONS = [
        'purchase_total' => '(COALESCE(vehicles.purchase_price, 0) + COALESCE(vehicles.selling_fee, 0))',
        'sale_total' => self::SALE_TOTAL_SQL,
        'unpaid_ratio' => '(vehicles.sale_unpaid_amount_krw_cache * 1.0 / NULLIF('.self::SALE_TOTAL_SQL.' * COALESCE(vehicles.exchange_rate, 0), 0))',
        'settlement_stage' => "(CASE WHEN (SELECT s.settlement_status FROM settlements s WHERE s.vehicle_id = vehicles.id AND s.deleted_at IS NULL ORDER BY s.id DESC LIMIT 1) = 'paid' THEN 2 WHEN EXISTS (SELECT 1 FROM settlements s2 WHERE s2.vehicle_id = vehicles.id AND s2.deleted_at IS NULL) THEN 1 ELSE 0 END)",
    ];

    /**
     * 🔢 겹친 정렬 (jin 2026-10-19 «개별도 되지만 중복 적용도 — 기본적으로 되게») — 첫 정렬(sortColumn) 다음에 붙는 2·3번째 키.
     *   쓰는 장면: 말소완료 → 담당자 ▲ → 수출신고번호 ▲ 로 「담당자별로 신고번호 안 넣은 차」를 위로.
     *   헤더 클릭이 **기본으로 이어 붙는다**(별도 버튼·Shift 없음). 각 원소 = ['col' => 키, 'dir' => asc|desc].
     */
    public array $sortExtra = [];

    /**
     * 🔽 첫 클릭에 **큰 것부터(▼)** 서는 칸 — 금액 칸 (jin 2026-11-22 «금액적인 부분들 … 차량관리탭에도»). ▼ → ▲ → 빠짐.
     *    다른 화면은 `StackedHeaderSort::descFirstKeys()` 가 같은 일을 한다. 환율·날짜·글자 칸은 종전대로 ▲ 먼저.
     */
    private const DESC_FIRST = ['purchase_price', 'purchase_total', 'sale_price', 'sale_total', 'transport_fee', 'transport_fee_usd',
        'sale_unpaid_amount_krw_cache', 'unpaid_ratio', 'shipping_fee_total_cache', 'ems_fee_total_cache', 'dhl_fee_total_cache'];

    /** 🧭 진행상태 = 업무 순서(매입중 → … → 거래완료). 글자순이면 ▲ 에서 거래완료가 맨 위로 온다 (jin 2026-11-22). 단계가 늘면 여기에도. */
    private const PROGRESS_ORDER = ['매입중', '매입완료', '말소완료', '판매중', '판매완료', '선적중', '선적완료', '통관중', '통관완료', '거래완료'];

    private function firstDir(string $col): string
    {
        return in_array($col, self::DESC_FIRST, true) ? 'desc' : 'asc';
    }

    private function sortable(string $col): bool
    {
        return in_array($col, self::SORTABLE_COLUMNS, true) || array_key_exists($col, self::SORT_EXPRESSIONS);
    }

    /** 기본 정렬(등록 최신순)인가 — 이 상태에서 첫 클릭은 「겹치기」가 아니라 그 칸으로 바꾼다. */
    private function isDefaultSort(): bool
    {
        return $this->sortColumn === 'created_at' && $this->sortDirection === 'desc' && $this->sortExtra === [];
    }

    /**
     * 헤더 클릭 = 기본으로 겹친다. 처음(기본 정렬)이면 그 칸 ▲ 으로 시작하고, 이후 다른 칸은 뒤에 ▲ 로 붙는다.
     * 이미 정렬에 있는 칸은 ▲ → ▼ → 빠짐. 첫 칸이 빠지면 다음 칸이 첫 정렬이 되고, 다 빠지면 기본 정렬로 돌아간다.
     */
    public function clickSort(string $col): void
    {
        if (! $this->sortable($col)) {
            return;
        }
        if ($this->isDefaultSort()) {
            $this->setSort($col);

            return;
        }
        if ($this->sortColumn === $col) {
            if ($this->sortDirection === $this->firstDir($col)) {
                $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';

                return;
            }
            $next = array_shift($this->sortExtra);
            [$this->sortColumn, $this->sortDirection] = $next
                ? [$next['col'], ($next['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc']
                : ['created_at', 'desc'];

            return;
        }
        $this->addSort($col);
    }

    /** 정렬 전부 해제 — 기본(등록 최신순). */
    public function resetSort(): void
    {
        $this->sortColumn = 'created_at';
        $this->sortDirection = 'desc';
        $this->sortExtra = [];
    }

    /** 겹친 키 이어 붙이기 — 이미 있으면 ▲ → ▼ → 빠짐, 처음이면 ▲ 로 맨 뒤에. */
    public function addSort(string $col): void
    {
        if (! $this->sortable($col) || $this->sortColumn === $col) {
            return;
        }
        foreach ($this->sortExtra as $i => $k) {
            if (($k['col'] ?? null) === $col) {
                if (($k['dir'] ?? 'asc') === $this->firstDir($col)) {
                    $this->sortExtra[$i]['dir'] = $this->firstDir($col) === 'asc' ? 'desc' : 'asc';
                } else {
                    unset($this->sortExtra[$i]);
                    $this->sortExtra = array_values($this->sortExtra);
                }

                return;
            }
        }
        if (count($this->sortExtra) >= 4) {
            return;   // 첫 정렬 포함 5단계면 충분 — 무한히 쌓이는 걸 막는다
        }
        $this->sortExtra[] = ['col' => $col, 'dir' => $this->firstDir($col)];
    }

    /** 정렬 키 하나를 쿼리에 적용 — 첫 정렬·겹친 정렬이 같은 규칙(컨사이니 폴백·계산식)을 쓴다. */
    private function applySortKey($q, string $col, string $dir)
    {
        $dir = $dir === 'asc' ? 'asc' : 'desc';

        return match (true) {
            // 🧭 진행상태 = 업무 순서 · 담당자·바이어 = **이름순**(종전엔 등록 번호순이라 묶이기만 하고 순서에 뜻이 없었다) — jin 2026-11-22
            $col === 'progress_status_cache' => $q->orderByRaw(
                '(CASE vehicles.progress_status_cache '.implode(' ', array_map(fn ($i) => "WHEN ? THEN {$i}", array_keys(self::PROGRESS_ORDER))).' ELSE NULL END) '.$dir,
                self::PROGRESS_ORDER
            ),
            $col === 'salesman_id' => $q->orderByRaw('(SELECT name FROM salesmen WHERE salesmen.id = vehicles.salesman_id LIMIT 1) '.$dir),
            $col === 'buyer_id' => $q->orderByRaw('(SELECT name FROM buyers WHERE buyers.id = vehicles.buyer_id LIMIT 1) '.$dir),
            $col === 'consignee_id' => $q->orderByRaw(Vehicle::effectiveConsigneeSortExpression().' '.$dir),
            array_key_exists($col, self::SORT_EXPRESSIONS) => $q->orderByRaw(self::SORT_EXPRESSIONS[$col].' '.$dir),
            default => $q->orderBy('vehicles.'.$col, $dir),
        };
    }

    public function setSort(string $col): void
    {
        if (! $this->sortable($col)) {
            return;
        }
        $this->sortExtra = [];   // 일반 클릭 = 개별 정렬
        if ($this->sortColumn === $col) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortColumn = $col;
            $this->sortDirection = $this->firstDir($col);
        }
    }

    // ── 슬라이드 패널 상태 ────────────────────────────────────────
    public bool $showPanel = false;
    public ?int $editingId = null;

    // 동시 편집 잠금 (2026-06-30) — 한 차량을 두 사람이 동시에 수정해 덮어쓰는 사고 방지.
    //   캐시 TTL 잠금 + wire:poll 하트비트. 2번째로 연 사람은 읽기 전용(저장·승인·삭제는 서버에서 423 차단).
    //   클라이언트가 못 바꾸도록 #[Locked].
    #[\Livewire\Attributes\Locked]
    public bool $editLockedByOther = false;
    /** 옛 폼 저장 거부용 지문 (jin 2026-10-02) — openEdit 때 Vehicle::editFingerprint(), save() 트랜잭션 안에서 대조. */
    public string $formFingerprint = '';

    // 🪟 여러 탭 동기화 (jin 2026-10-08) — 「탭3에서 저장했는데 탭1은 옛 폼」을 저장 시점이 아니라 **먼저** 알아챈다.
    //   remoteChanged = 다른 창·다른 사용자가 이 차량을 먼저 저장했고, 이 탭은 입력 중이라 조용히 못 덮는다 → 배너.
    //   formDirty     = 패널을 연 뒤 사용자가 폼 칸을 건드렸나(목록 필터 제외). 안 건드렸으면 조용히 다시 연다.
    //   판정의 단일 출처는 여전히 editFingerprint() — 신호(BroadcastChannel·하트비트)는 「지금 비교해 봐」일 뿐.
    public bool $remoteChanged = false;

    public bool $formDirty = false;

    #[\Livewire\Attributes\Locked]
    public string $editLockOwnerName = '';
    // 큐 14-4-4 — 신규 등록 직후 같은 패널이 편집 모드로 재로드될 때(H14 next-step 동선),
    // 헤더 배지·차량번호 readonly 강조로 "이미 저장됨"을 시각적으로 알리기 위한 마커.
    // close()/openEdit() 진입 시 reset.
    public ?int $justCreatedId = null;

    // ── 큐 21 — Ledger 잠금 상태 (회의록 2026-05-18) ───────────────
    // confirmed FinalPayment OR PurchaseBalancePayment 1건 이상 → isLedgerLocked = true.
    // super/admin·본인 팀 관리가 [잠금 해제] 모달에서 사유 입력 → unlock 토큰 발급 → hasLedgerUnlockToken = true.
    // 저장 1회 후 토큰 소비되어 다시 false로. openEdit / save 후 갱신.
    public bool $isLedgerLocked = false;
    public bool $hasLedgerUnlockToken = false;
    // 잠금 해제 권한 = super/admin(전체) + role '관리'(본인 팀). refreshLedgerLockState 에서 편집 차량 기준 갱신.
    public bool $canUnlockLedger = false;

    // ── 큐 21 후속 — 말소·수출통관 체크/문서 mismatch 확인 모달 (사용자 결정 2026-05-18) ──
    // 운영 흐름상 체크와 서류 업로드 순서가 비순차적. 강제 차단 대신 모달로 인지 강제.
    public bool $showDocCheckModal = false;
    public bool $userConfirmedDocCheckMismatch = false;
    public array $docCheckMismatches = [];

    // 미래 날짜 확인 모달 (jin 2026-07-21) — 매입일/판매일이 오늘보다 미래면 저장 전 확인
    public bool $showFutureDateModal = false;
    public bool $userConfirmedFutureDates = false;
    public array $futureDates = [];

    // ── 기본정보 ──────────────────────────────────────────────────
    public string $vehicle_number = '';
    public string $sales_channel = 'export';
    public string $brand      = '';
    public string $model_type = '';
    public string $year_str   = '';
    public string $cc_str     = '';
    public string $weight_kg_str = '';
    public string $mileage_str   = '';
    public string $color = '';

    // ── NICE API 등록정보 12 ──────────────────────────────────────
    public string $nice_reg_vin          = '';
    public string $nice_reg_engine_no    = '';
    public string $nice_reg_fuel_type    = '';
    public string $nice_reg_use_type     = '';
    public string $nice_reg_vehicle_form = '';
    public string $nice_reg_first_date   = '';
    public string $nice_reg_date         = '';
    public string $nice_reg_owner_name   = '';
    public string $nice_reg_owner_addr   = '';
    public string $nice_reg_owner_rrn    = '';
    public string $nice_reg_max_load_str = '';
    public string $nice_reg_passengers_str = '';

    // ── NICE API 제원정보 (2026-10-02 죽은 칸 변속기·구동방식·축거 제거 · 서류가 쓰는 5칸+검사기간 추가) ──────────────────────────────────────
    public string $nice_spec_maker           = '';
    public string $nice_spec_model           = '';
    public string $nice_spec_year            = '';
    public string $nice_spec_displacement_str = '';
    public string $nice_spec_length_str      = '';
    public string $nice_spec_width_str       = '';
    public string $nice_spec_height_str      = '';
    public string $nice_spec_curb_weight_str = '';
    public string $nice_spec_fuel_efficiency = '';
    public string $nice_spec_control_no      = '';   // 제원관리번호 (통관 G5·말소증 E9)
    public string $nice_spec_form_name       = '';   // 형식 (통관 G4)
    public string $nice_spec_max_power       = '';   // 최대출력 "152/5500" (통관 G11)
    public string $nice_spec_cylinders_str   = '';   // 기통수 (통관 G12)
    public string $nice_inspection_start     = '';   // 검사 유효기간 시작 (통관 I10)
    public string $nice_inspection_end       = '';   // 검사 유효기간 종료 (통관 I11)

    // NICE 조회 응답 원본(ssancar data) — 저장 시 nice_raw 컬럼에 보존 (미매핑 필드 재조회 없이 활용).
    public array $niceRaw = [];

    // ── 매입 ──────────────────────────────────────────────────────
    public string $purchase_date = '';
    public string $salesman_id_str = '';
    // 2026-11 ② — 송금인 Name·ID (board 기록, 차량 단위). 기본정보 탭 영업담당자 옆 2칸.
    public string $remitter_name = '';
    public string $remitter_id = '';
    public string $purchase_from  = '';
    // karaba 전용 매입탭 2단 캐스케이드 (Phase 1, 2026-07-22) — 매입등록(1단) → 증빙유형(2단) + 매매상 체크
    public string $purchase_registration_type = '';
    public string $purchase_evidence_subtype  = '';
    public bool $is_dealer_purchase = false;

    // 보증금 매입 마커 (2026-07-23) — 편집 패널 헤더 뱃지용. null/'waiting'/'paid'. openEdit 시 로드.
    public ?string $deposit_purchase_state = null;

    // 보증금 매입 체크 (jin 2026-07-30) — "이 차 매입대금을 바이어 보증금으로 냈다".
    //   켜는 순간 Vehicle::saving 이 deposit_purchase_at 을 찍고 독촉 알림톡 타이머가 시작된다.
    //   ⚠️ 저장 권한은 canConfirmFinance 만 — save() 에서 재검사한다(체크박스 disabled 는 UI 편의일 뿐).
    public bool $is_deposit_purchase = false;

    // 무담보로 지급한 계약금 표시 (jin 2026-08-10) — 회사가 바이어 대신 낸 계약금만 체크한다.
    //   계약금 행만으로는 그 돈이 누구 것인지 알 수 없어서 사람이 명시한다. [관리] 이상만 변경 가능.
    public bool $is_unsecured_down = false;

    /** 바이어 미정 매입(투기) — 켜야만 바이어 없이 신규 등록이 통과한다 (jin 2026-08-09). */
    public bool $buyer_undecided = false;

    /** 🏷️ 거래 유형 DP/FD — 빈 문자열 = 없음. 저장은 관리 이상만(그 외는 키를 안 보낸다 — 값 보존). */
    public string $deal_type = '';

    /**
     * 저당 설정 표시 (jin 2026-08-21) — 딜러 입금완료 알림톡에 「저당 해지를 부탁드립니다」 를 실을지 가른다.
     * ⚠️ 해제가 수동이다. 딜러가 저당을 풀어도 안 꺼지므로 발송 확인창에서 매번 포함 여부를 보여준다.
     */
    public bool $has_mortgage = false;

    /** 1단(매입등록) 변경 시 2단(증빙유형)이 새 캐스케이드에 없으면 리셋. */
    public function updatedPurchaseRegistrationType(): void
    {
        $opts = \App\Models\Vehicle::KARABA_EVIDENCE_CASCADE[$this->purchase_registration_type] ?? [];
        if (! in_array($this->purchase_evidence_subtype, $opts, true)) {
            $this->purchase_evidence_subtype = '';
        }
    }
    // 큐 20-A/C — 매입처 계좌 4컬럼 (account는 모델 cast로 자동 암호화)
    public string $purchase_seller_bank    = '';
    public string $purchase_seller_account = '';
    public string $purchase_seller_holder  = '';
    public string $purchase_bank_memo      = '';
    // 매도비 계좌 (매입가 계좌와 별도 주체, 2026-07-03)
    public string $purchase_fee_bank    = '';
    public string $purchase_fee_account = '';
    public string $purchase_fee_holder  = '';
    public string $purchase_price_str    = '';
    public string $selling_fee_str       = '';
    public string $cost_deregistration_str = '';
    public string $cost_license_str   = '';
    public string $cost_towing_str    = '';
    public string $cost_carry_str     = '';
    public string $cost_shoring_str   = '';
    public string $cost_insurance_str = '';
    public string $cost_transfer_str  = '';
    public string $cost_parking_str   = '';   // 주차료 (jin 2026-08-26) — 3사 공통 10번째 비용칸
    public string $cost_extra1_str    = '';
    public string $cost_extra2_str    = '';
    public string $cost_inspection_str = '';    // karaba 비용 4개 (Phase 2)
    public string $cost_performance_str = '';
    public string $cost_repair_str    = '';
    public string $cost_advertising_str = '';
    public string $parts_amount_str   = '';     // karaba 부품(기록만·미추적)
    public string $transport_fee_usd_str = '';  // 운임비 USD 기록칸(순수 메모 — 계산 미포함)
    public string $purchase_vat_amount_str = ''; // karaba 매입세액VAT (Phase 3 정산용, 수기)
    public string $down_payment_str        = '';
    public string $selling_fee_payment_str = '';
    public string $purchase_remittance_memo = '';
    public string $registration_number = '';
    public string $reg_cert_number = '';
    public bool   $is_deregistered = false;
    public string $deregistration_date = '';   // 말소등록일 (NICE 비제공 수동입력, 통관 구매리스트 B7)
    public array  $purchaseBalancePayments = [];
    // 📎 딜러 입금완료 📨 모달 (jin 2026-10-23) — ['kind','pbp_id','amount','proof_name','proof_url'] · 붙여넣기/파일 업로드
    public ?array $paidNotice = null;
    public $paidProofUpload = null;
    /**
     * 2026-07-28 — type별 이체(보증금 적용) 유입액. 4항목 박스가 "수기 입력분"만 보여주게 되면서
     * 박스 옆에 "+ 보증금 적용 N" 을 표시하기 위한 읽기 전용 데이터. 표시 전용이라 저장에 안 쓰임.
     */
    public array  $transferAppliedByType = [];
    public string $cancelStatus = 'none';   // 매입취소 상태(표시용) — 실변경은 서버 액션(mark/unmark/close)만
    public int    $cancelShortfallKrw = 0;  // 미수 마감 동결 부족분(표시용)
    public bool   $cancelFullyPaid = false; // 위약금 미수 0 (표시용 — 마감 버튼 숨김 · 마감 취소 버튼 노출)
    public string $cancelStatusLabel = '';  // 매입취소/취소완료/미수마감 계산 라벨(표시용)

    // ── 판매 ──────────────────────────────────────────────────────
    public string $sale_date    = '';
    public string $currency     = 'USD';
    public string $exchange_rate_str = '';
    public string $usd_rate_memo = '';   // board 매입 때 USD 환율(표시만 — 저장 배열에 없음, jin 2026-10-22)
    public string $buyer_id_str     = '';
    public string $consignee_id_str = '';
    public string $sale_price_str       = '';
    public string $tax_dc_str           = '';
    public string $commission_str       = '';
    public string $transport_fee_str    = '';
    public string $auto_loading_str     = '';
    public string $sale_other_costs_str = '';
    // 22-A-3a 사용자 정정 (2026-05-20) — 4 항목 _str 복귀.
    // 4 input 은 입금 분류 메타데이터 (계약금/중도금/선수금) — 재무·관리자만 입력.
    // 실 저장은 final_payments.type 별 confirmed row. 화면 표시는 type별 합산.
    public string $deposit_down_payment_str = '';
    public string $interim_payment_str = '';
    public string $advance_payment1_str = '';
    public string $fee_str               = '';   // 2026-05-28 — 구 선수금2(advance_2) → 송금 수수료(fee) 재용도화 (셀러 부담)
    /**
     * openEdit 이 불러온 4항목 문자열 스냅샷 (2026-09-11). save() 의 sync 가 「사람이 이 칸을
     * 건드렸나」를 판정하는 단일 출처 — 폼 값이 이것과 같으면 아무것도 하지 않는다.
     * ⚠️ 클라이언트가 주입하면 삭제된 행을 되살릴 수 있으므로 `#[Locked]`.
     */
    #[Locked]
    public array $loadedPaymentBreakdown = [];
    public string $savings_used_str     = '';   // 💳 「이번에 쓸 금액」 1회성 (jin 2026-10-15) — 저장하면 누적(vehicles.savings_used)에 더하고 비운다. 이력은 여기서 안 보여준다(바이어 적립금 탭).
    public string $claim_used_str       = '';   // 🧾 「클레임 사용」 — 이 차에 쓴 **합계**(적립금 칸과 달리 누적값 자체를 고친다, jin 2026-11-20). 저장 = App\Services\ClaimUsage.
    // 회의확장씬 #12 (2026-05-22) — 적립금 적립 입력 (한 번 저장 → SavingsStatus EARNED 거래 → reset).
    // 누적 표시는 buyerSavingsBalance computed (SavingsStatus 단일 출처).
    public string $savings_deposit_str  = '';
    public array  $finalPayments = [];

    // 판매탭 미납률 표시 (수정 불가, openEdit 시 갱신)
    //   null  = 판매 전 (sale_total_amount=0) → "—"
    //   0     = 완납
    //   > 0   = 미납 (0~1)
    public ?float $panelUnpaidRatio = null;

    // 판매탭 총판매가·남은잔금 표시 (수정 불가, openEdit 시 갱신 — panelUnpaidRatio 와 동일 스냅샷)
    //   null = 판매 전 (sale_total_amount <= 0) → "—"
    public ?float $panelSaleTotal = null;   // sale_total_amount (SKILLS §13 미수율 분모, 통화 단위)
    public ?float $panelSaleUnpaid = null;  // sale_unpaid_amount (남은 잔금, 통화 단위)

    // 매입탭 미지급 요약 (판매탭 미러링, openEdit 스냅샷). null = 매입 전 (purchase_price <= 0) → "—"
    //   총매입액 = purchase_price + selling_fee / 미지급 = purchase_unpaid_amount(SKILLS §13, KRW)
    public ?int $panelPurchaseTotal = null;
    public ?int $panelPurchasePaid = null;
    public ?int $panelPurchaseUnpaid = null;
    // karaba 요약 항목별 완납 (구입금액 / 매도비 각각 owed vs paid) — A3
    public ?int $panelPurchasePriceTotal = null;   // 구입금액 owed = purchase_price
    public ?int $panelPurchasePricePaid = null;    // 구입금액 paid = 계약금 + 확정 잔금(PBP)
    public ?int $panelSellingFeeTotal = null;       // 매도비 owed = selling_fee
    public ?int $panelSellingFeePaid = null;        // 매도비 paid = 매도비 지급

    // 매입 과입금 정정 사유 (인라인, 재무 권한 · 사유 필수). correctPurchaseOverpay 에서 소비.
    public string $purchaseOverpayReason = '';

    // "저장하고 계속" — 저장 후 패널을 닫지 않고 재로드(스냅샷 즉시 갱신). 확정 모달 바운스 넘어서 유지되도록 프로퍼티.
    public bool $keepPanelOpen = false;

    // 큐 19-C — 차량 간 자금 이체 요청 모달 상태
    public bool $showTransferRequestModal = false;

    public string $transferTargetVehicleId = '';

    public string $transferAmountStr = '';

    public string $transferReason = '';

    public string $transferNotes = '';

    // 큐 19-E — 이체 취소(void) 요청 모달 상태
    public bool $showTransferVoidModal = false;

    // board 요청 「거절」 모달 (jin 2026-10-12) — 섬 안. 사유 필수(200자). 권한·대상 가드는 confirmBoardRequest 와 같다.
    public bool $showBoardRejectModal = false;

    public ?int $boardRejectId = null;

    public string $boardRejectReason = '';

    public ?int $voidTransferId = null;

    public string $voidReason = '';

    // UX #3 (2026-05-20) — 영업 저장 확인 모달.
    // 사용자 정정: 영업 [저장] → 모달에 매입+판매 필수 항목 미리보기 → [확인] 시 실제 save.
    // 다른 role (admin/재무/관리/통관) 은 모달 없이 직접 save (빠른 처리).
    public bool $showSaveConfirmModal = false;
    // 회의확장씬 (2026-05-22) — 저장 확인 모달 탭별 미리보기 분기.
    //   'purchase' / 'sale' / 'export' / 'bl' — 그 외(basic/dhl/docs) 즉시 save (모달 X). (2026-10-20 clearance → export)
    public string $activeTabForSave = 'purchase';

    // 큐 16 — 카풀/헤이맨 계산서 5 properties 제거 (DB 5컬럼 drop과 동기).

    // ── 수출통관 ──────────────────────────────────────────────────
    public string $export_buyer_id_str     = '';
    public string $export_consignee_id_str = '';
    public string $forwarding_company_id_str = '';
    public string $export_declaration_amount_str  = '';
    public string $export_declaration_number      = '';
    public string $shipping_date     = '';
    public string $eta_date          = '';
    public string $shipping_method   = '';
    public string $port_of_loading   = '';
    // 2026-05-21 — CIPL 이식 — 인코텀즈 + 도착항 마스터 FK
    public string $incoterms              = '';
    public string $discharge_port_id_str  = '';
    public bool   $is_export_cleared = false;

    // ── 작업2 (2026-05-27) — 바이어·컨사이니 인라인 quick-add (패널 안 닫고 즉석 등록) ──
    public bool   $quickAddOpen     = false;
    public string $quickAddType     = '';   // 'buyer' | 'consignee'
    public string $quickAddContext  = '';   // 'sale' | 'export' | 'bl'
    public string $quickAddBuyerName = '';   // consignee 등록 시 종속 바이어명 표시용
    public string $qaName         = '';
    public string $qaCountryId    = '';
    public string $qaSalesmanId   = '';
    public string $qaContactName  = '';
    public string $qaContactPhone = '';

    // ── 미수 매입 게이트 (2026-07-08) — 바이어 미수율 초과 시 신규 등록 차단 + 관리 인라인 승인 ──
    //   게이트는 등록 시점(신규 or 바이어 교체)만 발동 → 지속 우회 토큰 불필요. (가)=그 차 1건만 통과 자동충족.
    public bool   $showPurchaseGate     = false;
    public array  $purchaseGateInfo     = [];   // ['buyer','ratio','unpaid','count']
    public string $purchaseGateReason   = '';
    public bool   $purchaseGateApproved = false;

    // ── 선적 (B/L) ────────────────────────────────────────────────
    public string $bl_buyer_id_str     = '';
    public string $bl_consignee_id_str = '';
    public string $bl_number           = '';
    public string $container_number    = '';
    public string $bl_loading_location = '';
    public string $vessel_name         = '';
    public string $bl_type             = '';   // 오리지널/써랜더 — 이중가드 관리 확인값(영업 요청 = shipping_requests.bl_type)
    public string $bl_issue_date       = '';
    public string $document_deadline_date = '';   // item 6 — 선적 서류마감일 (5일전 알람 트리거)

    // ── EMS / DHL 서류 발송 ───────────────────────────────────────
    /**
     * 발송 이력 N건 — [['id'=>?int, 'carrier'=>'ems|dhl', 'tracking_no'=>'', 'fee'=>'', 'sent_date'=>''], ...]
     *
     * 한 차량이 재발송되면 행이 늘어난다. 칸 1개씩만 두면 나중 발송이 앞 발송을 덮어
     * **금액이 조용히 사라진다**(실측 DHL 73대 · 연 132만원, jin 2026-08-31).
     */
    public array $shipments = [];

    // ── DHL (레거시 — 운영 3사 전부 0건이라 입력칸은 걷어냈다. 컬럼은 남긴다) ──
    public string $dhl_recipient_name    = '';
    public string $dhl_recipient_address = '';
    public string $dhl_recipient_phone   = '';
    public string $dhl_sender_name       = '';
    public string $dhl_sender_address    = '';
    public string $dhl_weight_str        = '';
    public string $dhl_dimensions        = '';
    public bool   $dhl_request           = false;

    public string $memo = '';

    /**
     * 탭별 메모 — `탭 key => 값`. 목록은 `Vehicle::TAB_MEMOS` 단일 출처라 여기서 열거하지 않는다
     * (열거하면 탭을 늘릴 때 조용히 한 곳이 빠진다). 하단 공통 `memo` 는 그대로 별개다.
     */
    public array $tabMemos = [];

    // ── 파일 업로드 ───────────────────────────────────────────────
    public $deregistrationDocFile    = null;
    public $exportDeclarationDocFile = null;
    /** 📄 필증 확인 결과(파일을 고른 순간 읽는다, 저장 전) — ExportDeclarationReader::check 모양 + number_note. 비면 상자 없음. */
    public array $declCheck = [];

    /** 🚢 B/L 파일을 고른 순간의 번호 확인 결과(차량 창) — 비어 있으면 안 그린다. */
    public array $blCheck = [];
    public $blDocFile                = null;
    public $checkbillFile            = null;   // 체크빌(B/L 발급 전 확인용, jin 2026-07-18)

    // 기존 파일 경로 (수정 시 표시용)
    public string $deregistration_document_path     = '';
    public string $export_declaration_document_path = '';
    public string $bl_document_path                 = '';
    public string $checkbill_document_path          = '';

    // 국내 딜러 말소등록증 알림톡 전달용 번호. 사용자가 직접 입력·저장하며 deregistration_notice_phone
    // 컬럼에 유지된다(바이어 번호 아님 — 국내 딜러 대상, jin 2026-07-10).
    public string $deregistrationBuyerPhone         = '';

    // "기존 파일 삭제" 액션 플래그 (UI 버튼 → save 시 컬럼 null + 디스크 삭제)
    public bool $clearDeregistrationDoc    = false;
    public bool $clearExportDeclarationDoc = false;
    public bool $clearBlDoc                = false;
    public bool $clearCheckbill            = false;

    // ── 차량 첨부 (사진·PDF·Excel·Word·HWP 등 — vehicle_photos 테이블) ──────
    // 한도는 VehiclePhoto 가 단일 출처(화면·연동이 같은 값을 봐야 한다). 10건 → 30건 (2026-08-25 jin).
    public const MAX_PHOTOS = \App\Models\VehiclePhoto::MAX_BASIC;

    public array $photoFiles = [];      // 누적 버퍼 — 여러 번 선택해도 합쳐짐 (updatedPhotoUpload 가 merge)
    public array $photoUpload = [];     // input 바인딩 (선택 즉시 photoFiles 로 누적 후 비움)
    public array $existingPhotos = [];  // 저장된 사진 [['id'=>, 'url'=>], ...] (편집 시 표시)
    public array $deletePhotoIds = [];  // 개별 삭제 staged → save 시 DB row + 디스크 제거

    // ── 전시문(전신환 송금증) — 판매 잔금 금액별 증빙 (jin 2026-07-20) ──
    //   finalPayments 배열 idx 로 키. save 시 해당 잔금 row 의 proof_path 로 저장(회계 잠금 대상 아님).
    public array $finalPaymentProofFiles = [];   // idx => 업로드 파일 (staged)
    public array $clearFinalPaymentProofs = [];  // idx => true (기존 전시문 삭제 staged)

    // ── 선적 탭 선박 사진 (vehicle_photos category='shipping') ──
    // 기본정보 탭 차량사진과 같은 machinery, 별도 갤러리로 분리 (2026-07-06 jin).
    // 선적 사진은 여러 컷이 필요해 30건 (2026-07-07 jin). 2026-08-25 부터 기본정보도 같은 30건.
    public const MAX_SHIP_PHOTOS = \App\Models\VehiclePhoto::MAX_SHIPPING;

    public array $shipPhotoFiles = [];
    public array $shipPhotoUpload = [];
    public array $existingShipPhotos = [];
    public array $deleteShipPhotoIds = [];

    // 원부조회 (carmodoo) — 차량번호로 등록원부(압류/저당/구조+제원) on-demand 조회. 저장 안 함.
    public bool $showWonbuModal = false;

    public ?array $wonbuResult = null;

    public string $wonbuError = '';

    // 메일 발송 (서류 탭 → 바이어에게 업로드 문서 전달)
    public bool $showMailModal = false;

    public string $mailTo = '';

    public string $mailSubject = '';

    public string $mailBody = '';

    public array $mailDocIds = [];       // 선택된 첨부 key ('photo:{id}' | 'file:{col}' | 'gen:{type}')

    public array $mailDocsUpload = [];   // 기본정보 탭 업로드 사진·첨부 (category != shipping) [['key'=>, 'name'=>], ...]

    public array $mailDocsShip = [];     // 선적 탭 선박 사진·첨부 (category = shipping)

    public array $mailDocsFile = [];     // 단계 업로드 파일(말소·수출신고서·B/L)

    public array $mailDocsGen = [];      // 자동생성 서류(서류 탭)

    public ?string $mailNotice = null;   // 발신 설정 미완 등 안내

    // 메일 첨부 후보 — 단계 업로드 파일 컬럼 / 자동생성 서류 type (VehicleDocumentController 와 정합)
    private const MAIL_STAGE_FILES = ['deregistration_document', 'export_declaration_document', 'bl_document'];

    private const MAIL_GEN_ALL = ['deregistration_set', 'poa', 'clearance', 'clearance_v2'];

    private const MAIL_GEN_EXPORT = ['invoice', 'sales_contract', 'container_invoice_packing', 'container_contract', 'roro_invoice_packing', 'roro_contract'];

    /**
     * 표시 중인 컬럼 키 (jin 2026-09-07 성능) — **화면이 알려 주는 값**이다.
     *
     * 컬럼 토글은 localStorage 에 있어 서버가 모른다. 그래서 지금까지 **49열을 전부 그린 뒤
     * CSS 로 가렸다**. 100행이면 안 보이는 칸 2,200 개가 만들어져 전송된다 —
     * 실측(4,288대 복제 DB): 20행 167KB → **100행 908KB**, td 3,600개.
     * gzip 후 60~90KB 로 운영 로그의 「60KB+ = 평균 1.58초」 구간과 정확히 겹친다.
     *
     * 🔑 **빈 배열 = 아직 모름 → 전부 그린다**(현행 동작 보존). 화면이 알려 준 뒤부터 줄어든다.
     *    `x-show` 는 그대로 두었다 — 서버가 그린 것은 클라이언트가 가리므로 첫 렌더도 정확하다.
     */
    public array $visibleColumns = [];

    /** 이 컬럼을 서버가 그릴까. 모르면(빈 배열) 그린다 — 안전한 쪽으로 기운다. */
    public function colOn(string $key): bool
    {
        return $this->visibleColumns === [] || in_array($key, $this->visibleColumns, true);
    }

    /**
     * 🔤 컬럼 토글 드롭다운의 [키 → 라벨] — **PHP 에서 만든다.**
     *
     * 🚨 JS 쪽(`vehicleColumnsToggle`)에 `@json(__('...'))` 로 두면 안 된다.
     *    그 `<script>` 는 0열이라 Livewire 4 가 별도 JS 모듈로 뽑아 가는데
     *    **그 경로엔 Blade 컴파일이 없다** — 브라우저가 `@json(` 글자를 그대로 받아
     *    `Uncaught SyntaxError` 로 죽고, 모듈 전체가 실행되지 않는다.
     *    그러면 컬럼 드롭다운이 죽는 것은 물론, `syncVisibleColumns` 도 안 불려
     *    서버가 「모르면 전부 그린다」 폴백으로 **36칸을 다 렌더**한다(§8 #79 가 무효화된다).
     *    ⇒ 라벨은 여기서 만들고 `x-data` 로 넘긴다(그쪽은 HTML 본문이라 정상 컴파일된다).
     *
     * @return list<array{key:string,label:string}>
     */
    public function columnToggleOptions(): array
    {
        return [
            ['key' => 'brand_model', 'label' => __('vehicle.col.brand_model')],
            ['key' => 'vin', 'label' => __('vehicle.col.vin')],
            ['key' => 'purchase_date', 'label' => __('vehicle.col.purchase_date')],
            ['key' => 'sale_date', 'label' => __('vehicle.col.sale_date')],
            ['key' => 'shipping_date', 'label' => __('vehicle.col.shipping_date')],
            ['key' => 'eta_date', 'label' => __('vehicle.col.eta_date')],
            ['key' => 'bl_issue_date', 'label' => __('vehicle.col.bl_issue_date')],
            ['key' => 'deregistration_date', 'label' => __('vehicle.col.deregistration_date')],
            ['key' => 'export_declaration_number', 'label' => __('vehicle.col.export_declaration_number')],
            ['key' => 'vessel_name', 'label' => __('vehicle.col.vessel_name')],
            ['key' => 'container_number', 'label' => __('vehicle.col.container_number')],
            ['key' => 'bl_number', 'label' => __('vehicle.col.bl_number')],
            ['key' => 'ems_tracking', 'label' => __('vehicle.col.ems_tracking')],
            ['key' => 'dhl_tracking', 'label' => __('vehicle.col.dhl_tracking')],
            ['key' => 'shipping_sent_date', 'label' => __('vehicle.col.shipping_sent_date')],
            ['key' => 'ems_fee', 'label' => __('vehicle.col.ems_fee')],
            ['key' => 'dhl_fee', 'label' => __('vehicle.col.dhl_fee')],
            ['key' => 'shipping_fee', 'label' => __('vehicle.col.shipping_fee')],
            ['key' => 'purchase_from', 'label' => __('vehicle.col.purchase_from')],
            ['key' => 'buyer', 'label' => __('vehicle.col.buyer')],
            ['key' => 'consignee', 'label' => __('vehicle.col.consignee')],
            ['key' => 'sales_channel', 'label' => __('vehicle.col.channel')],
            ['key' => 'currency_rate', 'label' => __('vehicle.col.currency_rate')],
            ['key' => 'purchase_price', 'label' => __('vehicle.col.purchase_price')],
            ['key' => 'purchase_total', 'label' => __('vehicle.col.purchase_total')],
            ['key' => 'sale_price', 'label' => __('vehicle.col.sale_price')],
            ['key' => 'sale_total', 'label' => __('vehicle.col.sale_total')],
            ['key' => 'settlement_stage', 'label' => __('vehicle.col.settlement_stage')],
            ['key' => 'transport_fee', 'label' => __('vehicle.col.transport_fee')],
            ['key' => 'transport_fee_usd', 'label' => __('vehicle.col.transport_fee_usd')],
            ['key' => 'unpaid_amount', 'label' => __('vehicle.col.unpaid_amount')],
            ['key' => 'unpaid_ratio', 'label' => __('vehicle.col.unpaid_ratio')],
        ];
    }

    /** 표시 컬럼·화면폭을 기억하는 쿠키 (1년). 🔑 **세션이 아니라 쿠키인 이유** = 아래 `mount()` 참고. */
    private const PREF_COOKIE_DAYS = 365;

    /**
     * 화면(localStorage)이 알려 준 표시 컬럼을 기억한다.
     * 세션 + **쿠키** 양쪽에 남긴다 — 쿠키라야 **다음 로그인의 첫 요청부터** 안다.
     */
    public function syncVisibleColumns(array $keys): void
    {
        $this->visibleColumns = array_values(array_filter($keys, 'is_string'));
        session()->put('vehicles_visible_columns', $this->visibleColumns);
        \Illuminate\Support\Facades\Cookie::queue(
            'veh_cols', implode(',', $this->visibleColumns), 60 * 24 * self::PREF_COOKIE_DAYS
        );
    }

    /**
     * 📱 **이 화면이 폰인가** — `null` = 아직 모름.
     *
     * 서버는 화면 폭을 모르므로 예전엔 **데스크탑 표와 모바일 카드를 둘 다** 그려 보내고
     * CSS(`sm:hidden`)로 한쪽을 가렸다. 100행이면 **같은 목록이 두 벌**이다
     * (실측 2026-09-21 운영 4,960대 · 100행: 674KB/13,962요소 → **540KB/9,720요소**).
     * 안 보이는 칸을 그려서 가리던 §8 #79 와 **같은 문제의 블록판**이다.
     *
     * 🔑 **모르면 둘 다 그린다** — §8 #79 의 그 규칙. 반대로 두면 화면이 알려 주기 전
     *    첫 렌더에서 목록이 통째로 사라진다. 폰에서 그러면 「아무것도 안 나온다」가 된다.
     * 📌 **저장은 쿠키 = 브라우저 단위**다. 사용자 단위(DB)로 두면 같은 사람이 PC 와 폰을
     *    오갈 때 틀리고, 세션만 두면 **로그인할 때마다 첫 화면이 무겁다**.
     */
    #[\Livewire\Attributes\Locked]
    public ?bool $isMobileViewport = null;

    /** 화면이 자기 폭을 알려 준다. 값이 같으면 JS 쪽에서 왕복조차 하지 않는다. */
    public function syncViewport(bool $mobile): void
    {
        $this->isMobileViewport = $mobile;
        session()->put('vehicles_is_mobile', $mobile);
        \Illuminate\Support\Facades\Cookie::queue(
            'veh_mobile', $mobile ? '1' : '0', 60 * 24 * self::PREF_COOKIE_DAYS
        );
    }

    /** 데스크탑 표를 그릴까 (모르면 그린다). */
    public function renderDesktopList(): bool
    {
        return $this->isMobileViewport !== true;
    }

    /** 모바일 카드를 그릴까 (모르면 그린다). */
    public function renderMobileList(): bool
    {
        return $this->isMobileViewport !== false;
    }

    // ══ 🏝️ 편집 패널 = Livewire 4 「섬(island)」 (jin 2026-09-22 «섬방식 시도해보자») ═════════════════
    //   실측(ssancarerp 100행, F12 Local metrics): 패널 닫기 클릭 INP **2,248ms** — 목록·패널이 한 컴포넌트라
    //   패널 안 조작(닫기·탭·잔금 행 추가·wire:model.live) 하나에도 서버 왕복 뒤 100행 전체가 morph 됐다.
    //   패널을 `@island(name: 'panel', always: true)` 로 감싸면 **패널 안에서 시작한 액션은 패널만** 다시 그린다
    //   (Livewire 가 root render 를 skip 하고 그 섬 조각만 보낸다). 목록 쪽(root)에서 시작한 액션은 종전대로 전체.
    //
    //   🔑 단 하나의 예외 = **DB 에 무언가를 썼으면 전체를 다시 그린다.** 저장·삭제·일괄기입 뒤 목록이 옛 값으로
    //   남으면 안 되기 때문. 판정은 「이번 요청에 쓰기 쿼리가 있었나」(DB::listen) — 메서드마다 손으로 표시하면
    //   빠뜨린다(§8 #38 의 그 형태). 캐시·세션 테이블 쓰기(편집 잠금 하트비트)는 쓰기로 안 센다.
    //   ⚠️ 패널이 여는 모달(메일·원부·확인·이체·quick-add·게이트·전자서명 링크)은 **전부 섬 안**에 있어야 한다 —
    //      root 에 두면 패널 액션이 root 를 skip 해서 모달이 안 뜬다. 가드 = VehiclePanelIslandTest(정적).
    private static bool $islandWriteSeen = false;

    public function boot(): void
    {
        static::$islandWriteSeen = false;
        // 리스너는 앱 인스턴스당 1회 — 정적 플래그로 막으면 테스트마다 앱이 새로 떠서 리스너 없는 앱이 생긴다.
        if (app()->bound('vehicles.island-write-listener')) {
            return;
        }
        app()->instance('vehicles.island-write-listener', true);
        DB::listen(function ($q) {
            if (! preg_match('/^\s*(insert|update|delete|replace)\b/i', $q->sql)) {
                return;
            }
            if (preg_match('/^\s*(insert\s+into|update|delete\s+from|replace\s+into)\s+[`"]?(cache|cache_locks|sessions|jobs|failed_jobs)[`"]?\b/i', $q->sql)) {
                return;
            }
            static::$islandWriteSeen = true;
        });
    }

    /** 섬 렌더 훅 — 패널에서 시작한 액션이 DB 를 썼으면 섬 대신 전체를 다시 그린다(목록 최신화). */
    public function renderIsland($name, $content = null, $mode = 'morph', $with = [], $mount = false)
    {
        if ($name === 'panel' && static::$islandWriteSeen) {
            store($this)->set('skipRender', false);

            return;
        }
        parent::renderIsland($name, $content, $mode, $with, $mount);
    }

    /** 테스트 전용 — 「이번 요청에 쓰기가 있었나」 판정 노출. */
    public static function islandWriteSeen(): bool
    {
        return static::$islandWriteSeen;
    }

    public function mount(): void
    {
        // 지난 방문에 화면이 알려 준 표시 컬럼 — 첫 렌더부터 안 보이는 칸을 안 그린다.
        //   세션 → 쿠키 순. 🔑 **쿠키라야 로그인 직후 첫 요청부터** 안다
        //   (세션만 쓰면 로그인할 때마다 그 한 번이 36칸 × 100행 = 1,000KB 로 나간다).
        $this->visibleColumns = (array) session('vehicles_visible_columns', []);
        if ($this->visibleColumns === []) {
            $cookie = (string) request()->cookie('veh_cols', '');
            $this->visibleColumns = $cookie === ''
                ? []
                : array_values(array_filter(explode(',', $cookie), fn ($k) => $k !== ''));
        }

        // 📱 지난 방문에 알려 준 화면 폭 — 첫 렌더부터 한쪽 목록만 그린다.
        //    셋 다 없으면 null(모름) 이고, 그때는 **둘 다** 그린다(§8 #79 의 「모르면 그린다」).
        $mobile = session('vehicles_is_mobile', request()->cookie('veh_mobile'));
        $this->isMobileViewport = $mobile === null ? null : (bool) (int) $mobile;

        // URL 로 `?shipmonth=202607` 이 와도 화면 입력과 같은 규칙으로 받아준다.
        $this->shipmentMonth = self::normalizeMonth($this->shipmentMonth);

        // perPage 는 #[Url] 이라 ?perPage=… 로 직접 들어온다. 0 이 「건수만」이라는 의미를 갖게 된 뒤로는
        // 잘못된 값이 그대로 paginate() 에 새면 빈 목록의 이유를 알 수 없다 → 진입 시 한 번 정규화.
        if (! in_array($this->perPage, [self::PER_PAGE_COUNT_ONLY, 10, 30, 50, 100], true)) {
            $this->perPage = 10;
        }

        // 정산 등에서 ?openVehicle=ID 진입 → 해당 차량 편집 패널 자동 오픈 + 매입 탭(기타비용 수정 동선).
        if ($this->openVehicle) {
            try {
                $this->openEdit($this->openVehicle);
                $this->dispatch('switch-tab', tab: in_array($this->openTab, ['basic', 'purchase', 'sale', 'export', 'bl', 'dhl', 'docs'], true) ? $this->openTab : 'purchase');
            } catch (\Throwable $e) {
                // 접근 불가(스코프/미존재) — 조용히 목록만 표시
            }
        }

        // 재고관리 일반재고에서 ?create=1 진입 → 신규 매입 등록 패널 (바이어 없이 매입만 등록 = 일반재고, A안).
        if ($this->create) {
            $this->openCreate();
        }

        // 대시보드에서 진입한 경우 — action(처리 필요 카드) 또는 progressFilter(파이프라인 스트립):
        // 날짜 기본 필터를 적용하지 않는다. 카드 카운트와 목록 카운트의 정합성을 위해
        // 산정 로직(전체 기간)과 동일 범위에서 목록을 보여줘야 함.
        if ($this->action !== '' || $this->progressFilter !== '' || $this->ids !== '') {
            return;
        }

        $this->dateFrom = $this->dateFrom ?: now()->subYear()->format('Y-m-d');
        $this->dateTo = $this->dateTo ?: now()->format('Y-m-d');
        // 이 값과 달라졌을 때만 「기간 미적용」을 알린다(applyFilters). 진입 상태에서는 조용하다.
        $this->defaultDateFrom = $this->dateFrom;
        $this->defaultDateTo = $this->dateTo;
    }

    public function applyFilters(): void
    {
        unset($this->vehicles);
        $this->resetPage();

        // ⚠️ 「전체」 기준에서는 기간이 안 걸린다 — 조용히 무시되면 사람은 좁혀진 줄 안다.
        //    실사고(2026-09-10): 1년 기간을 넣고 엑셀을 받았는데 기준이 「전체」라 ssancarerp
        //    4,700대가 전량 나가 메모리 초과로 500 이 났다.
        //    🧭 **기간을 바꿨을 때만** 알린다 — 기본 기간(1년)이 이미 채워져 있어서
        //       조건만 보면 늘 참이고, 그러면 안내가 화면에 상주하게 된다(jin 제보).
        //    🚫 자동으로 기준을 바꾸지 않는다 — 「전체」를 일부러 보던 사람의 목록이 줄어든다(jin 결정).
        if ($this->dateType === 'all'
            && ($this->dateFrom !== '' || $this->dateTo !== '')
            && ($this->dateFrom !== $this->defaultDateFrom || $this->dateTo !== $this->defaultDateTo)) {
            $this->dispatch('notify', message: __('vehicle.date_range_ignored_hint'), type: 'warning');
        }
    }

    /** 초기화 — 차량관리 진입 직후 상태로 원복(검색·기간·진행·담당·바이어·누적·정렬 전부 리셋). */
    public function resetFilters(): void
    {
        $this->reset([
            'search', 'dateType', 'progressFilter', 'excludeStatuses', 'cancelFilter', 'kindFilter', 'action',
            'salesmanId', 'ids', 'buyerId', 'shipDocIds', 'accumSearchTerm', 'accumSearchOpen', 'dealFilter',
            'sortColumn', 'sortDirection', 'sortExtra', 'freightExact', 'vinSearch', 'sailingFilter',
            'shipmentFilter', 'shipmentMonth', 'taskFilter',
        ]);
        // dateType='all' 로 리셋되므로 기간 필터는 무시되지만, 진입 시 기본값과 동일하게 채워둔다.
        $this->dateFrom = now()->subYear()->format('Y-m-d');
        $this->dateTo = now()->format('Y-m-d');
        unset($this->vehicles);
        $this->resetPage();
    }

    // 자동생성 서류 type → 서류 탭 라벨(vehicle.docs.*) 매핑
    private function mailGenLabel(string $type): string
    {
        $map = [
            'deregistration_set' => 'deregistration_set',
            'deregistration' => 'deregistration', 'deregistration_contract' => 'derg_contract', 'poa' => 'poa',
            'invoice' => 'invoice', 'sales_contract' => 'sales_contract',
            'container_invoice_packing' => 'container_invoice_packing', 'container_contract' => 'container_contract',
            'roro_invoice_packing' => 'roro_invoice_packing', 'roro_contract' => 'roro_contract',
            'clearance' => 'clearance_set', 'clearance_v2' => 'clearance_set_v2',
        ];

        return __('vehicle.docs.'.($map[$type] ?? $type));
    }

    private function mailStageLabel(string $col): string
    {
        return match ($col) {
            'deregistration_document' => __('vehicle.mail.file_deregistration'),
            'export_declaration_document' => __('vehicle.mail.file_export_declaration'),
            'bl_document' => __('vehicle.mail.file_bl'),
            default => $col,
        };
    }

    private function mailGenAllowed(\App\Models\Vehicle $v, string $type): bool
    {
        if (in_array($type, self::MAIL_GEN_ALL, true)) {
            return true;
        }

        return in_array($type, self::MAIL_GEN_EXPORT, true) && $v->sales_channel === 'export';
    }

    /**
     * 매입취소 전환/해제 (jin 2026-07-18) — 위약금은 판매 탭 sale_price 로 입력(채권 배관 재사용).
     * 이 액션은 cancel_status 마커만 즉시 변경(none↔cancelled). 판매통계 제외·정산 자동생성 가드가 마커에 걸림.
     * 미수 마감(cancelled_closed)은 별도(Layer 5). 권한 = canScopeVehicle(편집 스코프) 재인가(IDOR #26).
     */
    public function markPurchaseCancelled(): void
    {
        $v = $this->scopedEditingVehicle();
        if (! $v) {
            return;
        }
        if ($v->cancel_status === Vehicle::CANCEL_CLOSED) {
            return;   // 마감건은 되돌리지 않음(수금 포기 확정)
        }
        $v->cancel_status = Vehicle::CANCEL_ACTIVE;
        $v->cancelled_at = $v->cancelled_at ?? now();
        $v->save();
        $this->cancelStatus = $v->cancel_status;
        $this->cancelStatusLabel = $v->cancel_status_label ?? '';
        $this->cancelFullyPaid = $v->sale_unpaid_amount <= 0;
        $this->dispatch('notify', message: __('vehicle.cancel.marked'), type: 'success');
    }

    public function unmarkPurchaseCancelled(): void
    {
        $v = $this->scopedEditingVehicle();
        if (! $v) {
            return;
        }
        if ($v->cancel_status === Vehicle::CANCEL_CLOSED) {
            $this->dispatch('notify', message: __('vehicle.cancel.closed_no_unmark'), type: 'warning');

            return;
        }
        $v->cancel_status = Vehicle::CANCEL_NONE;
        $v->cancelled_at = null;
        $v->save();
        $this->cancelStatus = $v->cancel_status;
        $this->cancelStatusLabel = '';
        $this->dispatch('notify', message: __('vehicle.cancel.unmarked'), type: 'success');
    }

    /**
     * 매입취소 미수 마감 (jin 2026-07-18) — 위약금 수금 포기 확정.
     * cancelled → cancelled_closed + 부족분(미수 KRW @판매환율) 동결(cancel_shortfall_krw).
     * 프리랜서 부담 몫(부족분/2)은 월정산 손실요약에서 담당자별 소계로 노출 → 재무가 월정산 조정에 수기 입력.
     * 권한 = canConfirmFinance(재무·관리·업무관리자·admin) + canScopeVehicle 재인가(IDOR #26). payout 영향.
     */
    public function closePurchaseCancelUnpaid(): void
    {
        $v = $this->scopedEditingVehicle();
        if (! $v) {
            return;
        }
        abort_unless((bool) auth()->user()?->canConfirmFinance(), 403);
        if ($v->cancel_status !== Vehicle::CANCEL_ACTIVE) {
            $this->dispatch('notify', message: __('vehicle.cancel.close_only_active'), type: 'warning');

            return;
        }
        if ($v->sale_unpaid_amount <= 0) {
            $this->dispatch('notify', message: __('vehicle.cancel.close_no_unpaid'), type: 'warning');

            return;
        }

        $shortfallKrw = (int) round($v->sale_unpaid_amount * ($v->exchange_rate ?: 1));
        $v->cancel_status = Vehicle::CANCEL_CLOSED;
        $v->cancel_shortfall_krw = $shortfallKrw;
        $v->save();

        \App\Models\AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => Vehicle::class, 'auditable_id' => $v->id,
            'action' => 'purchase_cancel_closed', 'column_name' => 'cancel_shortfall_krw',
            'old_value' => null, 'new_value' => (string) $shortfallKrw,
            'ip_address' => request()?->ip(),
        ]);

        $this->cancelStatus = $v->cancel_status;
        $this->cancelShortfallKrw = $shortfallKrw;
        $this->cancelStatusLabel = $v->cancel_status_label ?? '';
        $this->dispatch('notify', message: __('vehicle.cancel.closed', ['amount' => number_format($shortfallKrw)]), type: 'success');
    }

    /**
     * 미수 마감 취소 (jin 2026-10-16) — 마감 **뒤에** 위약금이 다 들어온 차만 되돌린다.
     * 실사고 ssancarerp 60두1818: 매입취소 전환 5초 뒤 미수 마감 → 87초 뒤 잔금 입력. 전액 받았는데
     * 「손실 500,003원 확정」이 남고 되돌릴 길이 없었다(「마감건은 되돌리지 않음」 규칙).
     *   조건 = cancelled_closed · 미수 0 · 손실이 아직 월정산에 반영되지 않음(`cancel_loss_settled_at` NULL —
     *   반영됐으면 프리랜서 지급을 이미 깎았으므로 되돌리지 않는다). 권한 = 마감과 같은 canConfirmFinance.
     *   결과 = cancelled(미수 0 이라 라벨 「취소완료」) + 동결 손실 NULL + 감사로그 purchase_cancel_reopened.
     */
    public function reopenPurchaseCancelClosed(): void
    {
        $v = $this->scopedEditingVehicle();
        if (! $v) {
            return;
        }
        abort_unless((bool) auth()->user()?->canConfirmFinance(), 403);
        if ($v->cancel_status !== Vehicle::CANCEL_CLOSED) {
            $this->dispatch('notify', message: __('vehicle.cancel.reopen_only_closed'), type: 'warning');

            return;
        }
        if ($v->sale_unpaid_amount > 0) {
            $this->dispatch('notify', message: __('vehicle.cancel.reopen_has_unpaid'), type: 'warning');

            return;
        }
        if ($v->cancel_loss_settled_at) {
            $this->dispatch('notify', message: __('vehicle.cancel.reopen_already_settled'), type: 'warning');

            return;
        }

        $old = (string) $v->cancel_shortfall_krw;
        $v->cancel_status = Vehicle::CANCEL_ACTIVE;
        $v->cancel_shortfall_krw = null;
        $v->save();

        \App\Models\AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => Vehicle::class, 'auditable_id' => $v->id,
            'action' => 'purchase_cancel_reopened', 'column_name' => 'cancel_shortfall_krw',
            'old_value' => $old, 'new_value' => null,
            'ip_address' => request()?->ip(),
        ]);

        $this->cancelStatus = $v->cancel_status;
        $this->cancelShortfallKrw = 0;
        $this->cancelFullyPaid = true;
        $this->cancelStatusLabel = $v->cancel_status_label ?? '';
        $this->dispatch('notify', message: __('vehicle.cancel.reopened', ['amount' => number_format((int) $old)]), type: 'success');
    }

    /** editingId 차량을 스코프 재인가하여 반환(IDOR #26). editingId 없으면 null, 스코프 밖이면 abort(403). */
    private function scopedEditingVehicle(): ?Vehicle
    {
        if ($this->editingId === null) {
            return null;
        }
        $user = auth()->user();
        $v = Vehicle::find($this->editingId);
        if (! $v || ! $user?->canScopeVehicle($v)) {
            abort(403, __('vehicle.toast.edit_own_only'));
        }

        return $v;
    }

    /**
     * 매입 과입금 인라인 정정 (jin 2026-07-10) — 국내 지급이라 실과지급은 거의 없고 99% 단순 오기입.
     * 판매(적립금 전환)와 달리 매입엔 크레딧 개념이 없어, 초과분만큼 확정 PBP 를 깎아 완납으로 정정하고
     * 사유를 남긴다. 매입 PBP 는 정산 마진·환차·이월과 무관(마진=purchase_price 기준)이라 secondary-closed
     * 가드 불필요(판매 convertOverpayToSavings 와 이 점이 다름).
     *   권한 = canConfirmFinance(관리·업무관리자·재무·admin) + canScopeVehicle 재인가(IDOR #26). 사유 필수.
     *   초과분이 확정 PBP 총액을 넘으면 차단(다른 출처 과지급 — 개별 확인). PBP saved 훅이 캐시 자동 갱신(매입완료 flip).
     */
    public function correctPurchaseOverpay(): void
    {
        if ($this->editingId === null) {
            return;
        }
        $user = auth()->user();
        $vehicle = \App\Models\Vehicle::find($this->editingId);
        if (! $vehicle || ! $user?->canScopeVehicle($vehicle)) {
            abort(403, __('vehicle.toast.edit_own_only'));
        }
        abort_unless((bool) $user->canConfirmFinance(), 403);

        $reason = trim($this->purchaseOverpayReason);
        if ($reason === '') {
            $this->dispatch('notify', message: __('vehicle.overpay.reason_required'), type: 'warning');

            return;
        }

        $excess = -1 * (int) $vehicle->purchase_unpaid_amount;   // 과입금 = 음수 미지급의 절대값 (매입=KRW 정수)
        if ($excess <= 0) {
            $this->dispatch('notify', message: __('vehicle.overpay.not_overpaid'), type: 'warning');

            return;
        }

        // 확정 PBP(최근분부터)로 초과분 커버. 초과분이 확정 PBP 총액 초과 시 차단(다른 출처 과지급).
        $confirmedPbps = $vehicle->purchaseBalancePayments()
            ->whereNotNull('confirmed_at')
            ->where('amount', '>', 0)
            ->orderByDesc('id')
            ->get();
        if ($excess > (int) $confirmedPbps->sum('amount')) {
            $this->dispatch('notify', message: __('vehicle.overpay.exceeds_confirmed'), type: 'warning');

            return;
        }

        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($vehicle, $confirmedPbps, $excess, $user, $reason) {
                $remaining = $excess;
                \App\Models\PurchaseBalancePayment::$allowConfirmedMutation = true;
                try {
                    foreach ($confirmedPbps as $pbp) {
                        if ($remaining <= 0) {
                            break;
                        }
                        $cut = min((int) $pbp->amount, $remaining);
                        // 사유를 finance_note 에 append — 재무가 transfers 매입 잔금에서 "왜 줄었나" 바로 확인.
                        $note = trim(($pbp->finance_note ? $pbp->finance_note."\n" : '')
                            .'[과입금정정 '.now()->format('Y-m-d').'] '.$reason.' (−'.number_format($cut).')');
                        $pbp->update(['amount' => (int) $pbp->amount - $cut, 'finance_note' => $note]);
                        $remaining -= $cut;
                    }
                } finally {
                    \App\Models\PurchaseBalancePayment::$allowConfirmedMutation = false;
                }

                \App\Models\AuditLog::create([
                    'user_id' => $user->id,
                    'auditable_type' => \App\Models\Vehicle::class,
                    'auditable_id' => $vehicle->id,
                    'action' => 'purchase_overpay_corrected',
                    'column_name' => 'purchase_balance_payments',
                    'old_value' => '과입금 '.number_format($excess),
                    'new_value' => $reason,
                    'ip_address' => request()?->ip(),
                ]);
            });
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('correctPurchaseOverpay failed', ['vehicle' => $vehicle->id, 'msg' => $e->getMessage()]);
            $this->dispatch('notify', message: __('vehicle.overpay.failed'), type: 'error');

            return;
        }

        // 매입 요약 스냅샷 갱신 (openEdit 매입 파트와 동일 규칙).
        $v = $vehicle->fresh();
        $purchaseTotal = (int) ($v->purchase_price ?? 0) + (int) ($v->selling_fee ?? 0);
        $this->panelPurchaseTotal = $purchaseTotal > 0 ? $purchaseTotal : null;
        $this->panelPurchaseUnpaid = $purchaseTotal > 0 ? (int) $v->purchase_unpaid_amount : null;
        $this->panelPurchasePaid = $purchaseTotal > 0 ? $purchaseTotal - $this->panelPurchaseUnpaid : null;
        // karaba 항목별 (구입금액/매도비) — 매도비 paid = confirmed·기일도래 PBP type='selling_fee' 합.
        $sellingFeePaid = $this->confirmedSellingFeePaid($v);
        $this->panelPurchasePriceTotal = $purchaseTotal > 0 ? (int) $v->purchase_price : null;
        $this->panelSellingFeeTotal = $purchaseTotal > 0 ? (int) $v->selling_fee : null;
        $this->panelSellingFeePaid = $purchaseTotal > 0 ? $sellingFeePaid : null;
        $this->panelPurchasePricePaid = $purchaseTotal > 0 ? $this->panelPurchasePaid - $sellingFeePaid : null;
        $this->purchaseOverpayReason = '';

        $this->dispatch('notify', message: __('vehicle.overpay.done', ['amount' => number_format($excess)]), type: 'success');
    }

    /**
     * 매도비 지급액 = confirmed·기일도래 PBP type='selling_fee' 합.
     * 구 selling_fee_payment 컬럼은 22-C-E 에서 DROP(PBP type enum 통합)됐으므로 그 컬럼을
     * 읽으면 항상 0 → karaba 항목별 매도비 paid 가 안 빠지던 버그. §13 미지급 필터와 대칭(jin 2026-07-14).
     */
    private function confirmedSellingFeePaid(Vehicle $v): int
    {
        return (int) $v->purchaseBalancePayments
            ->filter(fn ($p) => $p->confirmed_at !== null
                && $p->payment_date !== null
                && $p->payment_date->lte(now())
                && $p->type === 'selling_fee')
            ->sum('amount');
    }

    // 원부조회 — 현재 폼의 차량번호로 등록원부 조회(압류/저당/구조+제원). 결과는 모달 표시, 저장 안 함.
    // 유료 아님(무료 조회) + on-demand: 클릭 시에만 1건 조회(자동발동/일괄조회 없음).
    public function openWonbuLookup(): void
    {
        $plate = trim($this->vehicle_number);
        if ($plate === '') {
            $this->dispatch('notify', message: __('vehicle.wonbu.need_plate'), type: 'warning');

            return;
        }

        // 편집 모드면 스코프 재인가 (영업 본인/관리 팀/통관·재무·admin 전체) — IDOR 방지.
        if ($this->editingId !== null) {
            $vehicle = \App\Models\Vehicle::find($this->editingId);
            if (! $vehicle || ! auth()->user()?->canScopeVehicle($vehicle)) {
                abort(403, __('vehicle.toast.edit_own_only'));
            }
        }

        $this->wonbuError = '';
        $this->wonbuResult = null;
        $result = \App\Services\CarmodooService::fromConfig()->lookup($plate);

        if (($result['success'] ?? false) !== true) {
            $this->wonbuError = $result['message'] ?? __('vehicle.wonbu.failed');
        } else {
            $this->wonbuResult = $result;
        }
        $this->showWonbuModal = true;
    }

    public function closeWonbuModal(): void
    {
        $this->showWonbuModal = false;
        $this->wonbuResult = null;
        $this->wonbuError = '';
    }

    // 메일 발송 모달 열기 — 첨부 후보 3그룹(업로드/단계파일/자동생성) + 바이어 이메일 프리필.
    public function openMailModal(): void
    {
        if ($this->editingId === null) {
            return;
        }
        $vehicle = \App\Models\Vehicle::with(['buyer', 'photos'])->find($this->editingId);
        if (! $vehicle || ! auth()->user()?->canScopeVehicle($vehicle)) {
            abort(403, __('vehicle.toast.edit_own_only'));
        }

        // ① 업로드 사진·첨부
        // 업로드 사진첨부 = 기본정보(category != shipping) / 선적(category = shipping) 그룹 분리 (jin 2026-07-06)
        $this->mailDocsUpload = $vehicle->photos->where('category', '!=', 'shipping')
            ->map(fn ($p) => ['key' => 'photo:'.$p->id, 'name' => $p->filename])->values()->all();
        $this->mailDocsShip = $vehicle->photos->where('category', 'shipping')
            ->map(fn ($p) => ['key' => 'photo:'.$p->id, 'name' => $p->filename])->values()->all();

        // ② 단계 업로드 파일 (있는 것만)
        $stage = [];
        foreach (self::MAIL_STAGE_FILES as $col) {
            if (! empty($vehicle->$col)) {
                $stage[] = ['key' => 'file:'.$col, 'name' => $this->mailStageLabel($col).' ('.basename($vehicle->$col).')'];
            }
        }
        $this->mailDocsFile = $stage;

        // ③ 자동생성 서류 (채널별)
        $genTypes = self::MAIL_GEN_ALL;
        if ($vehicle->sales_channel === 'export') {
            $genTypes = array_merge($genTypes, self::MAIL_GEN_EXPORT);
        }
        $this->mailDocsGen = array_map(fn ($t) => ['key' => 'gen:'.$t, 'name' => $this->mailGenLabel($t)], $genTypes);

        $this->mailDocIds = [];
        $this->mailTo = $vehicle->buyer?->contact_email ?? '';

        $company = \App\Support\CompanyMailConfig::active();
        $this->mailSubject = $company->companyLabel().' - '.$vehicle->vehicle_number;
        $this->mailBody = __('vehicle.mail.body_default', ['company' => $company->companyLabel()]);
        $this->mailNotice = $company->isConfigured() ? null : __('vehicle.mail.not_configured');
        $this->resetErrorBag(['mailTo']);
        $this->showMailModal = true;
    }

    public function closeMailModal(): void
    {
        $this->showMailModal = false;
    }

    // 🏦 서류탭 은행 기록 × — 이 차에서만 뗀다(마지막 차면 기록·파일 삭제). 권한·범위 검사는 서비스가 한다(jin 11-24).
    public function removeBankRemittance(int $id): void
    {
        if (! $this->editingId || $this->editLockedByOther) {
            return;
        }
        \App\Services\BankRemittanceService::removeFromVehicle(auth()->user(), Vehicle::findOrFail($this->editingId), $id);
        $this->dispatch('notify', message: __('vehicle.bank.removed'), type: 'success');
    }

    // 발송 — 회사 방식(Gmail/SES)대로. 선택 첨부는 이 차량 소속만(IDOR 방지). 결과는 로그 기록.
    public function sendVehicleMail(): void
    {
        if ($this->editingId === null) {
            return;
        }
        $vehicle = \App\Models\Vehicle::with('photos')->find($this->editingId);
        if (! $vehicle || ! auth()->user()?->canScopeVehicle($vehicle)) {
            abort(403, __('vehicle.toast.edit_own_only'));
        }

        $to = trim($this->mailTo);
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->addError('mailTo', __('vehicle.mail.to_invalid'));

            return;
        }

        $company = \App\Support\CompanyMailConfig::active();
        if (! $company->isConfigured()) {
            $this->dispatch('notify', message: __('vehicle.mail.not_configured'), type: 'warning');

            return;
        }

        // 선택 key 해석 — 이 차량 소속만(IDOR 방지)
        $storedFiles = [];   // 업로드 사진·단계 파일
        $genTypes = [];      // 자동생성 서류 type
        $docNames = [];
        foreach ($this->mailDocIds as $key) {
            if (str_starts_with($key, 'photo:')) {
                $p = $vehicle->photos->firstWhere('id', (int) substr($key, 6));
                if ($p) {
                    $storedFiles[] = ['path' => $p->path, 'name' => $p->filename];
                    $docNames[] = $p->filename;
                }
            } elseif (str_starts_with($key, 'file:')) {
                $col = substr($key, 5);
                if (in_array($col, self::MAIL_STAGE_FILES, true) && ! empty($vehicle->$col)) {
                    $storedFiles[] = ['path' => $vehicle->$col, 'name' => basename($vehicle->$col)];
                    $docNames[] = basename($vehicle->$col);
                }
            } elseif (str_starts_with($key, 'gen:')) {
                $type = substr($key, 4);
                if ($this->mailGenAllowed($vehicle, $type)) {
                    $genTypes[] = $type;
                }
            }
        }

        // 자동생성 서류 → xlsx 바이너리 (실패 시 발송 중단)
        $dataFiles = [];
        try {
            foreach ($genTypes as $type) {
                $filler = new \App\Services\Documents\DocumentFiller($vehicle);
                $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($filler->spreadsheet($type));
                $writer->setPreCalculateFormulas(false);
                ob_start();
                $writer->save('php://output');
                $binary = ob_get_clean();
                $name = $filler->filename($type);
                $dataFiles[] = ['data' => $binary, 'name' => $name, 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
                $docNames[] = $name;
            }
        } catch (\Throwable $e) {
            $this->dispatch('notify', message: __('vehicle.mail.gen_failed'), type: 'error');

            return;
        }

        $subject = trim($this->mailSubject) !== '' ? trim($this->mailSubject) : $company->companyLabel();
        $mailable = (new \App\Mail\VehicleDocumentMail($subject, (string) $this->mailBody, $storedFiles, $dataFiles))->to($to);

        $logBase = [
            'vehicle_id' => $vehicle->id,
            'user_id' => auth()->id(),
            'channel' => $company->channel,
            'from_address' => $company->fromAddress,
            'to_email' => $to,
            'subject' => $subject,
            'document_names' => $docNames,
        ];

        try {
            $company->send($mailable);
        } catch (\Throwable $e) {
            \App\Models\MailDeliveryLog::create($logBase + ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
            $this->dispatch('notify', message: __('vehicle.mail.send_failed'), type: 'error');

            return;
        }

        \App\Models\MailDeliveryLog::create($logBase + ['status' => 'sent', 'error' => null]);
        $this->showMailModal = false;
        $this->dispatch('notify', message: __('vehicle.mail.sent'), type: 'success');
    }

    public function updatedChannelFilter(): void
    {
        unset($this->vehicles);
        $this->resetPage();
    }

    public function updatedProgressFilter(): void
    {
        unset($this->vehicles);
        $this->resetPage();
    }

    /**
     * 진행상태 pill 3상태 순환.
     *  - '전체'('') 클릭 → 포함·제외 전부 리셋
     *  - 회색(미선택) → 보라(이것만 보기, progressFilter 단일)  ※ 제외 목록도 클리어
     *  - 보라(이것만)  → 빨강(제외, excludeStatuses 에 추가)
     *  - 빨강(제외)    → 회색(미선택, excludeStatuses 에서 제거)
     * 제외는 다중 가능, 포함(이것만)은 단일. 둘은 상호 배타.
     */
    public function cycleProgress(string $val): void
    {
        if ($val === '') {
            $this->progressFilter = '';
            $this->excludeStatuses = [];
        } elseif ($this->progressFilter === $val) {
            $this->progressFilter = '';
            $this->excludeStatuses = array_values(array_unique([...$this->excludeStatuses, $val]));
        } elseif (in_array($val, $this->excludeStatuses, true)) {
            $this->excludeStatuses = array_values(array_filter($this->excludeStatuses, fn ($s) => $s !== $val));
        } else {
            $this->progressFilter = $val;
            $this->excludeStatuses = [];
        }

        unset($this->vehicles);
        $this->resetPage();
    }

    /**
     * 운항 필터 토글 (jin 2026-08-09) — 같은 걸 다시 누르면 해제.
     * 진행상태 pill 과 **직교**라 서로 건드리지 않는다(운항중 + 통관중 동시 조회 가능).
     */
    public function toggleSailing(string $phase): void
    {
        $this->sailingFilter = ($this->sailingFilter === $phase) ? '' : $phase;

        unset($this->vehicles, $this->sailingCounts);
        $this->resetPage();
    }

    /** 🏷️ 거래 유형 토글 DP/FD/none — 같은 걸 다시 누르면 해제. 다른 축과 직교. ⚠️ 메서드명 ≠ 프로퍼티명(§8 #32). */
    public function toggleDeal(string $val): void
    {
        if ($val !== 'none' && ! array_key_exists($val, \App\Models\Vehicle::DEAL_TYPES)) {
            return;
        }
        $this->dealFilter = ($this->dealFilter === $val) ? '' : $val;

        unset($this->vehicles, $this->dealCounts);
        $this->resetPage();
    }

    /** 토글 옆 숫자 — 이 토글을 뺀 현재 필터 기준 대수(운항 토글의 sailingCounts 와 같은 규칙). */
    #[Computed]
    public function dealCounts(): array
    {
        $saved = $this->dealFilter;
        $this->dealFilter = '';
        try {
            $base = $this->filteredVehicleQuery(false);
        } finally {
            $this->dealFilter = $saved;
        }

        return [
            'DP' => (clone $base)->dealType('DP')->count(),
            'FD' => (clone $base)->dealType('FD')->count(),
        ];
    }

    /**
     * 🗑️ 작업 필터 토글 (말소 필요) — 같은 걸 다시 누르면 해제(운항 필터와 같은 동작).
     * ⚠️ 메서드명을 `taskFilter` 로 하지 말 것 — 프로퍼티와 같은 이름이면 버튼이 조용히 죽는다(§8 #32).
     */
    public function toggleTask(string $key): void
    {
        $this->taskFilter = ($this->taskFilter === $key) ? '' : $key;

        unset($this->vehicles);
        $this->resetPage();
    }

    /** 발송 구분 토글 — 같은 걸 다시 누르면 해제(운항 필터와 같은 동작). */
    public function toggleShipmentFilter(string $key): void
    {
        $this->shipmentFilter = ($this->shipmentFilter === $key) ? '' : $key;
        unset($this->vehicles);
        $this->resetPage();
    }

    public function updatedShipmentMonth(): void
    {
        $this->shipmentMonth = self::normalizeMonth($this->shipmentMonth);
        unset($this->vehicles);
        $this->resetPage();
    }

    /**
     * `202607` · `2026-7` · `2026/07` · `2026.07` → `2026-07`. 못 알아보면 **그대로 둔다**
     * (타이핑 중일 수 있다 — 지우면 글자를 못 넣는다). 쿼리는 완성형만 보므로 중간값은 무해하다.
     */
    public static function normalizeMonth(string $raw): string
    {
        $v = trim($raw);
        if (preg_match('/^(\d{4})[-\/.]?(\d{1,2})$/', $v, $m) === 1) {
            $mm = (int) $m[2];
            if ($mm >= 1 && $mm <= 12) {
                return sprintf('%s-%02d', $m[1], $mm);
            }
        }

        return $v;
    }

    /** pill 카운트 — 운항 필터를 뺀 현재 조건 기준. 목록과 같은 요청에서 계산한다(캐시 금지: 자정에 경계가 움직임). */
    #[Computed]
    public function sailingCounts(): array
    {
        $base = $this->filteredVehicleQuery(false);

        return [
            'in_transit' => (clone $base)->sailing('in_transit')->excludeClosedDeals()->count(),
            'arrived' => (clone $base)->sailing('arrived')->excludeClosedDeals()->count(),
        ];
    }

    /**
     * board 요청 뱃지 필터 토글 (jin 2026-08-12) — 다중. 같은 걸 다시 누르면 해제.
     * ⚠️ `TYPE_META` 로 화이트리스트 검증한다. `#[Url]` 배열이라 주소창으로 아무 값이나 들어온다.
     */
    public function toggleBoardRequest(string $type): void
    {
        if (! array_key_exists($type, \App\Models\BoardRequest::TYPE_META)) {
            return;
        }
        $this->boardFilters = in_array($type, $this->boardFilters, true)
            ? array_values(array_filter($this->boardFilters, fn ($t) => $t !== $type))
            : [...$this->boardFilters, $type];

        unset($this->vehicles, $this->boardRequestCounts);
        $this->resetPage();
    }

    /**
     * 정제된 board 필터 — 목록 쿼리·export 링크의 단일 출처.
     * ⚠️ 주소창(`?brq=...`)으로 들어온 값을 그대로 쓰면 안 된다. `TYPE_META` 교집합만 남긴다.
     */
    private function boardFilterTypes(): array
    {
        return array_values(array_intersect($this->boardFilters, array_keys(\App\Models\BoardRequest::TYPE_META)));
    }

    /**
     * pill 카운트 — **board 필터를 뺀** 현재 조건 기준(운항 pill 과 같은 원칙: 자기 자신으로 자기를
     * 세면 누를수록 숫자가 줄어 못 쓴다). type 당 **차량 수**라 한 차에 신호가 둘이어도 각 1대로 센다.
     *
     * 🗂️ `TYPE_META` 가 아니라 **실제 열린 행**을 돌려준다 — 0 건인 종류는 키가 없어 pill 이 안 뜬다.
     *    (폐기한 `purchase_payment` 도 남은 행이 있는 동안만 자동으로 뜨고, 소진되면 사라진다.)
     */
    #[Computed]
    public function boardRequestCounts(): array
    {
        $vehicleIds = $this->filteredVehicleQuery(true, false)->select('vehicles.id');

        return \App\Models\BoardRequest::query()
            ->where('status', \App\Models\BoardRequest::STATUS_OPEN)
            ->whereIn('vehicle_id', $vehicleIds)
            ->selectRaw('type, COUNT(DISTINCT vehicle_id) as c')
            ->groupBy('type')
            ->pluck('c', 'type')
            ->map(fn ($c) => (int) $c)
            ->all();
    }

    /**
     * 🏷️ 바이어 미정 차 수 — 지금 걸린 필터 안에서(board 요청 pill 과 같은 방식). 0 이면 토글이 안 뜬다(jin 2026-11-05).
     * 작업 필터(taskFilter)는 빼고 센다 — 「미수금」이 켜져 있어도 바꿔 누를 수 있게.
     */
    #[Computed]
    public function buyerUndecidedCount(): int
    {
        $task = $this->taskFilter;
        $this->taskFilter = '';
        try {
            return (int) $this->filteredVehicleQuery(true, false)->where('vehicles.buyer_undecided', true)->count();
        } finally {
            $this->taskFilter = $task;
        }
    }

    /** 🆕 최근 바이어 지정된 차 수 — 미정 수와 같은 방식(작업 필터는 빼고 센다). 0 이면 버튼이 안 뜬다. */
    #[Computed]
    public function buyerAssignedCount(): int
    {
        $task = $this->taskFilter;
        $this->taskFilter = '';
        try {
            return (int) $this->filteredVehicleQuery(true, false)->buyerAssignedRecently()->count();
        } finally {
            $this->taskFilter = $task;
        }
    }

    public function updatedSalesmanId(): void
    {
        unset($this->vehicles);
        $this->resetPage();
    }

    /**
     * 바이어 필터 — 다른 필터와 같은 형태. **원래 없었다**(2026-08-26 combobox 전환 때 발견).
     * 없으면 3페이지에서 바이어를 바꿨을 때 결과가 그보다 적어 **빈 목록**이 뜬다.
     * combobox 는 `$wire.set()` 으로 값을 넣는데 그것도 이 훅을 태운다(재고관리와 동일).
     */
    public function updatedBuyerId(): void
    {
        unset($this->vehicles);
        $this->resetPage();
    }

    public function updatedCancelFilter(): void
    {
        unset($this->vehicles);
        $this->resetPage();
    }

    public function updatedPerPage(): void
    {
        if (! in_array($this->perPage, [self::PER_PAGE_COUNT_ONLY, 10, 30, 50, 100], true)) {
            $this->perPage = 10;
        }
        unset($this->vehicles);
        $this->resetPage();
    }

    #[Computed]
    public function vehicles()
    {
        // 건수만 모드 (jin 2026-07-28) — 선박명 등으로 수백 대를 걸러 엑셀로 받을 때, 화면은 건수만 알면 된다.
        //   행을 안 불러오면 eager load 5종 + 행마다 도는 computed(progress_status·unpaid_ratio 등)가 통째로 빠진다.
        //   빈 paginator 를 돌려주므로 total()·links() 를 쓰는 기존 뷰가 그대로 동작한다.
        if ($this->perPage === self::PER_PAGE_COUNT_ONLY) {
            return new \Illuminate\Pagination\LengthAwarePaginator(
                [], $this->filteredVehicleQuery()->count(), 10, 1, ['path' => request()->url()]
            );
        }

        // 컨사이니 3칸(통관·선적·판매) eager load — 목록 컬럼이 effective_consignee 폴백을 쓴다(N+1 방지).
        //   boardRequests(open) = 차량번호 옆 board 신호 뱃지용.
        $q = $this->filteredVehicleQuery()
            ->with([
                'buyer', 'consignee', 'blConsignee', 'exportConsignee', 'salesman',
                'finalPayments', 'purchaseBalancePayments', 'receivableHistories',
                'boardRequests' => fn ($q2) => $q2->open(),
                'holdVehicle:id,vehicle_number',   // 🧩 품목이 묶인 차(「○○ 에 묶임」)
            ])
            ->withCount('heldItems')   // 🧩 차에 묶인 품목 수(「묶음 N」 뱃지)
            // 「정산」 컬럼용 — 정산 상태를 서브쿼리 1회로 실어 온다(행마다 관계를 읽으면 20행=20쿼리).
            //   판정은 Vehicle::settlementStage() 단일 출처. 차량당 정산은 1건이 원칙이라 최신 1건을 본다.
            ->addSelect(['settlement_status_peek' => \App\Models\Settlement::query()
                ->select('settlement_status')
                ->whereColumn('vehicle_id', 'vehicles.id')
                ->latest('id')
                ->limit(1),
            ]);

        // 컨사이니 정렬은 폴백 우선순위(COALESCE)로 — consignee_id 만 보면 신규 차량이 전부 NULL 이라 정렬이 무의미.
        $q = $this->applySortKey($q, $this->sortColumn, $this->sortDirection);
        // 🔢 겹친 정렬 — 첫 정렬이 같은 차들 안에서 차례로. 클라이언트가 보낼 수 있는 값이라 화이트리스트를 다시 본다.
        foreach ($this->sortExtra as $k) {
            if (is_array($k) && is_string($k['col'] ?? null) && $k['col'] !== $this->sortColumn && $this->sortable($k['col'])) {
                $q = $this->applySortKey($q, $k['col'], (string) ($k['dir'] ?? 'asc'));
            }
        }

        // 🚨 동점 tie-break 필수 (jin 2026-09-11) — 기본 정렬이 `created_at` 인데 **일괄 적재분은
        //    초 단위 시각이 전부 같다**(실측 ssancarerp 4,794대 중 4,693대 · 한 초에 최대 79대).
        //    동점 행의 순서는 DB 가 보장하지 않으므로, LIMIT/OFFSET 페이지네이션에서 **같은 차가
        //    두 페이지에 나오거나 어떤 차는 어느 페이지에도 안 나올 수 있다**(예외 0 · 로그 0).
        //    id 를 마지막 정렬키로 붙이면 순서가 확정된다 — 시각이 다른 차들의 순서는 안 바뀐다.
        //    방향을 주 정렬과 맞춰야 「최신순인데 동점 구간만 거꾸로」가 안 생긴다.
        $q = $q->orderBy('vehicles.id', $this->sortDirection === 'asc' ? 'asc' : 'desc');

        $page = $q->paginate($this->perPage);
        // 🧩 묶인 품목은 그 차 바로 아래 줄에 붙인다(같은 쪽에 있을 때) — 부모 · 자식처럼 보이게.
        $rows = $page->getCollection();
        if ($rows->contains(fn ($v) => $v->hold_vehicle_id !== null)) {
            $ids = $rows->pluck('id')->all();
            $children = $rows->filter(fn ($v) => $v->hold_vehicle_id !== null && in_array($v->hold_vehicle_id, $ids, true))->groupBy('hold_vehicle_id');
            $ordered = collect();
            foreach ($rows as $v) {
                if ($v->hold_vehicle_id !== null && isset($children[$v->hold_vehicle_id])) {
                    continue;   // 부모 뒤에 붙는다
                }
                $ordered->push($v);
                foreach ($children[$v->id] ?? [] as $child) {
                    $ordered->push($child);
                }
            }
            $page->setCollection(new \Illuminate\Database\Eloquent\Collection($ordered->all()));
        }

        return $page;
    }

    /**
     * 필터 결과 금액 총계 (item 6, jin 2026-07-18) — 헤더. 페이지 무관 전체 필터 결과.
     *   sum = 운임비 합, sale_total_sum = 판매총액 합(sale_price+운임+기타+commission+auto_loading−tax_dc).
     *   ⚠ 통화별 환산 없이 컬럼 표시값 원단위 그대로 합산 — 다중통화 혼재 시 참고용(대개 단일통화 필터로 봄).
     */
    #[Computed]
    public function freightTotals(): array
    {
        // 통화별 소계(freightTotalsByCurrency, GROUP BY 1쿼리)를 재사용해 grand total 을 PHP 합산.
        //   #[Computed] 캐시로 byCurrency 는 요청당 1회만 실행 — 예전 count/sum/selectRaw 3쿼리 제거.
        //   GROUP BY currency 는 전체 행을 분할하므로 소계 합 = 전체 합(NULL currency→'KRW' 포함).
        $byCurrency = $this->freightTotalsByCurrency;

        return [
            'count' => array_sum(array_column($byCurrency, 'cnt')),
            'sum' => array_sum(array_column($byCurrency, 'freight')),
            'sale_total_sum' => array_sum(array_column($byCurrency, 'sale_total')),
            // 🧾 운임비 USD 기록칸(순수 메모)은 차량 통화와 무관하게 늘 USD 라 통화별로 안 쪼갠다 (jin 2026-10-21).
            'freight_usd_sum' => array_sum(array_column($byCurrency, 'freight_usd')),
        ];
    }

    /**
     * 필터 결과 **발송비 합계** — 우편요금(EMS) · 청구금액(DHL) (jin 2026-09-01).
     *
     * 🅿️ 통화 분기가 없다 — 발송비는 국내에서 치르는 실비라 **항상 원화**다
     *    (운임비·판매총액은 차량 통화라 통화별로 쪼갠다).
     * 합계는 캐시 컬럼을 SUM 한다 — 행을 훑으면 필터가 넓을 때 수천 건이 된다.
     */
    #[Computed]
    public function shipmentTotals(): array
    {
        $r = $this->filteredVehicleQuery()
            ->selectRaw('COALESCE(SUM(COALESCE(ems_fee_total_cache,0)),0) AS ems, '
                .'COALESCE(SUM(COALESCE(dhl_fee_total_cache,0)),0) AS dhl')
            ->reorder()->first();

        return ['ems' => (int) ($r->ems ?? 0), 'dhl' => (int) ($r->dhl ?? 0)];
    }

    /**
     * 필터 결과 통화별 합산 (jin 2026-07-20) — 운임비합·판매총액합을 통화(USD/JPY/…)별로 쪼개 표시.
     *   다중통화 혼재 시 단일 원단위 합산은 의미 없으므로 통화별 소계를 카드에 함께 노출.
     *   운임비·판매총액 컴포넌트는 각 차량 currency 단위 값(SKILLS §13). 환율 환산 없이 통화별 그대로 합산.
     *   반환: [['currency'=>'USD','freight'=>..,'sale_total'=>..,'cnt'=>..], ...] (건수 많은 통화 우선).
     */
    #[Computed]
    public function freightTotalsByCurrency(): array
    {
        return $this->filteredVehicleQuery()
            ->selectRaw(
                "COALESCE(currency,'KRW') AS cur, "
                .'COALESCE(SUM(COALESCE(transport_fee,0)),0) AS freight, '
                // ⚠️ 같은 항이 SALE_TOTAL_SQL(정렬식)에도 있다 — 항을 바꾸면 같이 (§8 #45).
                .'COALESCE(SUM(COALESCE(sale_price,0)+COALESCE(transport_fee,0)+COALESCE(sale_other_costs,0)'
                .'+COALESCE(commission,0)+COALESCE(auto_loading,0)-COALESCE(tax_dc,0)),0) AS sale_total, '
                .'COALESCE(SUM(COALESCE(transport_fee_usd,0)),0) AS freight_usd, '
                // 📉 미수금 (jin 2026-10-21) — 받은 돈을 뺀 **남은** 미수만. 과입금(음수)은 더하지 않는다.
                //   차량 통화 단위 = 미수 KRW 캐시 ÷ 판매환율(캐시 = sale_unpaid_amount × exchange_rate, Vehicle::refreshCaches).
                //   🚫 행마다 accessor 를 돌리지 말 것 — 필터 전체(수천 대)를 훑게 된다(§8 #79).
                //   환율 미입력 외화 차는 캐시가 NULL 이라 빠진다(채권관리 KPI 와 같다).
                .'COALESCE(SUM(CASE WHEN sale_unpaid_amount_krw_cache > 0 THEN '
                ."CASE WHEN COALESCE(currency,'KRW') = 'KRW' THEN sale_unpaid_amount_krw_cache "
                .'ELSE sale_unpaid_amount_krw_cache * 1.0 / NULLIF(exchange_rate,0) END ELSE 0 END),0) AS unpaid, '
                // 💵 입금금액 (재무 요청, jin 2026-11-24 «판매총액 합 − 미수금 합 = 입금금액 합») — 차마다 판매총액 − 미수(캐시).
                //   미수 캐시는 과입금이면 음수라 **실제로 받은 만큼**이 된다(위 「미수금 합」은 과입금을 빼고 센다).
                //   받은 돈 = 확정 입금 + 회수 기록 + 적립금 사용(money-3 §2) — 그래서 적립금으로 받은 몫도 여기 들어 있다.
                //   캐시가 없는 차(환율 미입력 외화)는 미수금 합처럼 뺀다 — 🚫 미수를 SQL 로 다시 세지 않는다.
                .'COALESCE(SUM(CASE WHEN sale_unpaid_amount_krw_cache IS NOT NULL THEN '
                .'(COALESCE(sale_price,0)+COALESCE(transport_fee,0)+COALESCE(sale_other_costs,0)'
                .'+COALESCE(commission,0)+COALESCE(auto_loading,0)-COALESCE(tax_dc,0)) - '
                ."CASE WHEN COALESCE(currency,'KRW') = 'KRW' THEN sale_unpaid_amount_krw_cache "
                .'ELSE sale_unpaid_amount_krw_cache * 1.0 / NULLIF(exchange_rate,0) END ELSE 0 END),0) AS received, '
                // 🎟️ 적립금 사용 (재무 요청, 같은 날) — 판매탭 「적립금 사용」 칸 합(차량 통화).
                .'COALESCE(SUM(COALESCE(savings_used,0)),0) AS savings, '
                .'COUNT(*) AS cnt'
            )
            ->groupBy('cur')
            ->orderByDesc('cnt')
            ->get()
            ->map(fn ($r) => [
                'currency' => $r->cur ?: 'KRW',
                'freight' => (int) $r->freight,
                'sale_total' => (int) $r->sale_total,
                'freight_usd' => (int) $r->freight_usd,
                'unpaid' => (int) round((float) $r->unpaid),
                'received' => (int) round((float) $r->received),
                'savings' => (int) round((float) $r->savings),
                'cnt' => (int) $r->cnt,
            ])->all();
    }

    /**
     * 💸 매입 미지급 총액 — 화면의 검색·필터·정렬 조건 그대로 (jin 2026-09-10).
     *
     * 「내가 지금 지급해야 할 돈이 얼마인가」를 목록 위에서 바로 본다. 매입은 원화 단일이라
     * 판매총액처럼 통화별로 쪼개지 않는다(`freightTotalsByCurrency` 와 다른 이유).
     *
     * 🔑 **대상은 `action('purchase_unpaid_all')` 단일 출처** — 숫자를 누르면 `action` 이 그 값으로
     *    세팅돼 **그 숫자를 만든 차가 그대로** 나온다(§9 「카운트 = 목록 where」). 조건을 옮겨 적지 말 것.
     * 🚫 기존 `purchase_unpaid`(할일 큐)를 쓰지 않는다 — 거래완료를 빼므로 총액이 빈다
     *    (실측 heymanerp 거래완료 2대·1,480만원).
     * ⚠️ 매입취소도 센다(jin 결정) — 그래서 `cancelled_*` 를 함께 돌려 화면이 꼬리로 밝힌다.
     *
     * @return array{total:int, cnt:int, cancelled_cnt:int, cancelled_total:int}
     */
    #[Computed]
    public function purchaseUnpaidTotals(): array
    {
        $expr = \App\Models\Vehicle::purchaseUnpaidRawExpr();
        $today = now()->toDateString();

        $row = $this->filteredVehicleQuery()
            ->action('purchase_unpaid_all')
            ->selectRaw(
                "COALESCE(SUM({$expr}),0) AS total, COUNT(*) AS cnt, "
                ."COALESCE(SUM(CASE WHEN cancel_status <> 'none' THEN 1 ELSE 0 END),0) AS cancelled_cnt, "
                ."COALESCE(SUM(CASE WHEN cancel_status <> 'none' THEN {$expr} ELSE 0 END),0) AS cancelled_total",
                [$today, $today]
            )
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'cnt' => (int) ($row->cnt ?? 0),
            'cancelled_cnt' => (int) ($row->cancelled_cnt ?? 0),
            'cancelled_total' => (int) ($row->cancelled_total ?? 0),
        ];
    }

    /**
     * 「미지급 총액」 숫자 클릭 — 그 숫자를 만든 차만 보기 / 해제 (jin 2026-09-10).
     *
     * 🧭 왜 진행상태 「매입중」 pill 로는 안 되는가: 미지급 차의 87%가 판매중·선적완료·거래완료라
     *    그 pill 엔 안 잡힌다(실측 heymanerp 30대 중 매입중 4대). 그래서 별도 필터가 필요하다.
     * ⚠️ 이름이 `action` 프로퍼티와 겹치지 않게 둘 것 — 같으면 wire:click 이 조용히 죽는다(§8 #32).
     */
    public function toggleUnpaidFilter(): void
    {
        $this->action = $this->action === 'purchase_unpaid_all' ? '' : 'purchase_unpaid_all';
        unset($this->vehicles, $this->purchaseUnpaidTotals, $this->freightTotals, $this->freightTotalsByCurrency);
        $this->resetPage();
    }

    /**
     * 목록 필터 체인 — vehicles(페이지) · freightTotals(합계) 공용 단일 출처 (item 6, jin 2026-07-18).
     * 정렬·페이지네이션·eager load 는 호출부에서.
     */
    /**
     * 선적일·ETA 일괄 지정 모달 열기 — 대상 건수를 확인시킨 뒤 적용(확인 1단계, jin 2026-07-28).
     */
    /** 서류 일괄 업로드 모달 열기. 권한 있는 서류가 하나도 없으면 애초에 버튼이 안 보인다. */
    public function openBulkDoc(): void
    {
        $allowed = \App\Services\BulkVehicleDocumentService::allowedFor(auth()->user());
        abort_if($allowed === [], 403);

        $this->bulkDocType = in_array($this->bulkDocType, $allowed, true) ? $this->bulkDocType : $allowed[0];
        $this->bulkDocFile = null;
        $this->bulkDocFiles = [];
        $this->bulkDocReplace = false;
        $this->bulkDocSetFlag = $this->bulkDocFlagDefault($this->bulkDocType);
        $this->bulkDocIncludeOutside = true;
        $this->bulkDocMixedAck = false;
        $this->bulkDocReason = '';
        $this->bulkDeclCheck = [];
        $this->bulkBlCheck = [];
        $this->bulkDocExcludeIds = [];
        $this->bulkDocOpen = true;
        unset($this->bulkDocPreview);
    }

    public function closeBulkDoc(): void
    {
        $this->bulkDocOpen = false;
        $this->bulkDocFile = null;
        $this->bulkDocFiles = [];
        $this->bulkDeclCheck = [];
        $this->bulkBlCheck = [];
        $this->bulkDocExcludeIds = [];
        unset($this->bulkDocPreview);
    }

    /**
     * 📄 일괄 업로드에서 필증을 고르면 저장 전에 대상 차마다 대조한다 (jin 2026-11-24).
     *   면장금액은 비교만(고치지 않는다) · 이 차 차대번호가 필증에 없으면 「필증에 없음」 — 11-03 오첨부 4대가 이 경우였다.
     *   신고번호는 저장 때 서비스가 비어 있는 차에만 넣는다(BulkVehicleDocumentService::applyShared).
     */
    public function updatedBulkDocFile(): void
    {
        $this->bulkDeclCheck = [];
        $this->bulkBlCheck = [];
        if ($this->bulkDocType === 'bl') {
            $this->checkBulkBlFile();

            return;
        }
        if ($this->bulkDocType !== 'export_declaration' || ! ($this->bulkDocFile instanceof \Illuminate\Http\UploadedFile)) {
            return;
        }
        $read = \App\Services\ExportDeclarationReader::fromUpload($this->bulkDocFile);
        if ($read === null) {
            return;
        }
        $counts = ['match' => 0, 'mismatch' => 0, 'other_vehicle' => 0, 'amount_unknown' => 0];
        $rows = [];
        // 🔒 저장도 같은 판정(BulkVehicleDocumentService::declarationCheck) — 일치한 차에만 파일이 붙는다(jin 2026-11-24).
        foreach (Vehicle::whereIn('id', $this->bulkDocTargetIds())->orderBy('vehicle_number')->get() as $v) {
            $c = \App\Services\BulkVehicleDocumentService::declarationCheck($v, $read);
            $counts[$c['status']]++;
            if ($c['status'] !== 'match') {
                $rows[] = ['id' => $v->id, 'number' => (string) $v->vehicle_number, 'status' => $c['status'], 'reason' => $c['reason'],
                    'erp' => $c['erp_amount'], 'pdf' => $c['pdf_amount'], 'currency' => $c['pdf_currency'] ?? $c['erp_currency']];
            }
        }
        $this->bulkDeclCheck = ['number' => $read['number'] ?? implode(', ', $read['numbers']), 'counts' => $counts, 'rows' => $rows,
            'can_fix_amount' => (bool) auth()->user()?->canEditVehicleFinancialFields()];
    }

    /**
     * 🚢 일괄 업로드에서 B/L 을 고르면 번호를 읽어 저장 전에 보여 준다 (jin 2026-11-30 «B/L 번호만 들어가면 돼»).
     *   넣는 차 = 이 차 차대번호가 B/L 에 있고 번호 칸이 빈 차(저장 때 BulkVehicleDocumentService::applyShared 가 같은 판정으로 넣는다).
     *   B/L 에 없는 차 · 이미 다른 번호가 적힌 차는 번호를 안 넣고 줄로 알려 준다 — 파일을 붙일지는 종전대로 사람이 정한다(「빼기」).
     */
    private function checkBulkBlFile(): void
    {
        $read = $this->bulkDocFile instanceof \Illuminate\Http\UploadedFile ? \App\Services\BlNumberReader::fromUpload($this->bulkDocFile) : null;
        if ($read === null) {
            return;
        }
        $counts = ['fill' => 0, 'same' => 0, 'other_vehicle' => 0, 'different' => 0, 'no_vin' => 0];
        $rows = [];
        foreach (Vehicle::whereIn('id', $this->bulkDocTargetIds())->orderBy('vehicle_number')->get() as $v) {
            $status = \App\Services\BlNumberReader::check($read, $v->nice_reg_vin)['status'];
            $have = trim((string) $v->bl_number);
            if ($status === 'match') {
                $status = $have === '' ? 'fill' : ($read['number'] !== null && $have === $read['number'] ? 'same' : 'different');
            }
            $counts[$status]++;
            if (in_array($status, ['other_vehicle', 'different', 'no_vin'], true)) {
                $rows[] = ['id' => $v->id, 'number' => (string) $v->vehicle_number, 'status' => $status, 'have' => $have];
            }
        }
        $this->bulkBlCheck = ['number' => $read['number'], 'numbers' => $read['numbers'], 'counts' => $counts, 'rows' => $rows];
    }

    /** 일괄 업로드가 실제로 손댈 차 — 화면 선택 + (켜져 있으면) 같은 번호 선택 밖 − 「선택에서 빼기」 한 차. 미리보기·저장이 같이 쓴다. */
    private function bulkDocTargetIds(): array
    {
        $preview = $this->bulkDocPreview;
        $ids = array_merge(array_column($preview['targets'], 'id'), $this->bulkDocIncludeOutside ? array_column($preview['outside'], 'id') : []);

        return array_values(array_diff(array_map('intval', $ids), array_map('intval', $this->bulkDocExcludeIds)));
    }

    /**
     * ✏️ 일괄 필증 대조에서 「면장금액 다름」인 차를 그 자리에서 필증 금액으로 고친다 (jin 2026-11-24 «틀린 걸 보여 주고 수정하게 해서 일괄로 올리게»).
     * 권한·잠금은 차량 창과 같다 — 면장금액은 회계 칸이라 `canEditVehicleFinancialFields`(관리 이상·영업)만, 2차 마감 차는 모델 잠금이 막는다.
     * 금액은 화면이 보낸 값이 아니라 **필증을 다시 읽어** 그 차 줄의 금액을 쓴다.
     */
    public function fixBulkDeclAmount(int $vehicleId): void
    {
        $user = auth()->user();
        abort_unless((bool) $user?->canAccessClearance() && in_array($vehicleId, $this->bulkDocTargetIds(), true), 403);
        if (! $user->canEditVehicleFinancialFields()) {
            $this->dispatch('notify', type: 'error', message: __('vehicle.decl_check.fix_no_permission'));

            return;
        }
        $vehicle = Vehicle::find($vehicleId);
        abort_unless($vehicle && $user->canScopeVehicle($vehicle), 403);
        $read = $this->bulkDocFile instanceof \Illuminate\Http\UploadedFile ? \App\Services\ExportDeclarationReader::fromUpload($this->bulkDocFile) : null;
        $check = $read ? \App\Services\BulkVehicleDocumentService::declarationCheck($vehicle, $read) : null;
        if (($check['status'] ?? null) !== 'mismatch' || $check['pdf_amount'] === null) {
            $this->updatedBulkDocFile();

            return;
        }
        try {
            $vehicle->export_declaration_amount = $check['pdf_amount'];
            $vehicle->save();
        } catch (\Throwable $e) {
            $this->dispatch('notify', type: 'error', message: __('vehicle.decl_check.fix_failed', ['number' => $vehicle->vehicle_number, 'reason' => $e->getMessage()]));

            return;
        }
        $this->dispatch('notify', type: 'success', message: __('vehicle.decl_check.fix_done', ['number' => $vehicle->vehicle_number, 'amount' => number_format((float) $check['pdf_amount'], 2)]));
        $this->updatedBulkDocFile();
    }

    /** 🚫 이번 일괄 업로드에서 그 차를 뺀다(필증에 없는 차를 같이 고른 경우 등). 차량 선택 자체는 그대로. */
    public function excludeFromBulkDoc(int $vehicleId): void
    {
        if (! in_array($vehicleId, $this->bulkDocExcludeIds, true)) {
            $this->bulkDocExcludeIds[] = $vehicleId;
        }
        $this->updatedBulkDocFile();
    }

    /** 서류 종류를 바꾸면 「섞임 확인」은 다시 받아야 한다 — 종류마다 보는 번호가 다르다. */
    public function updatedBulkDocType(): void
    {
        $this->bulkDocMixedAck = false;
        // 종류가 바뀌면 개별형↔공유형이 갈린다 — 앞서 담은 파일을 그대로 두면 엉뚱한 서류로 나간다.
        $this->bulkDocFile = null;
        $this->bulkDocFiles = [];
        $this->bulkDeclCheck = [];
        $this->bulkBlCheck = [];
        $this->bulkDocExcludeIds = [];
        $this->bulkDocSetFlag = $this->bulkDocFlagDefault($this->bulkDocType);
        unset($this->bulkDocPreview);
    }

    /**
     * 짝 체크박스 기본값 — 통관 체크(체크빌)는 꺼짐, 말소증은 켜짐.
     *   🔀 2026-11-16 통관 체크 옵션이 수출신고서 → 체크빌로 옮겨 왔다. 기본 꺼짐(10-20 이유 그대로):
     *   체크빌을 올렸다고 통관이 끝난 건 아닐 수 있어 켜 두면 통관완료로 건너뛴다. 끝난 묶음에서만 켠다.
     */
    private function bulkDocFlagDefault(string $type): bool
    {
        return $type !== 'checkbill';
    }

    /**
     * 대상·번호분포·선택밖 잔여. **화면과 실행이 같은 판정을 쓴다**(SKILLS §8 #67).
     * ⚠️ 모달이 닫혀 있으면 계산하지 않는다 — 목록 렌더마다 돌 이유가 없다.
     */
    #[Computed]
    public function bulkDocPreview(): array
    {
        $empty = ['targets' => [], 'no_scope' => [], 'breakdown' => [], 'outside' => []];
        if (! $this->bulkDocOpen || $this->bulkDocType === '' || empty($this->shipDocIds)) {
            return $empty;
        }

        try {
            return app(\App\Services\BulkVehicleDocumentService::class)
                ->preview($this->shipDocIds, $this->bulkDocType, auth()->user());
        } catch (\Throwable $e) {
            return $empty;
        }
    }

    /** 파일 1개를 대상 차량 각각에 저장. 대상 id 는 미리보기(서버 판정)에서 나온다. */
    public function applyBulkDoc(): void
    {
        $user = auth()->user();
        $svc = app(\App\Services\BulkVehicleDocumentService::class);

        try {
            $cfg = \App\Services\BulkVehicleDocumentService::config($this->bulkDocType);
        } catch (\Throwable $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());

            return;
        }
        $individual = $cfg['mode'] === \App\Services\BulkVehicleDocumentService::MODE_INDIVIDUAL;
        $fileRule = ['file', 'mimes:'.Vehicle::DOCUMENT_MIMES, 'max:'.Vehicle::DOCUMENT_MAX_KB];

        $this->validate(
            $individual
                ? ['bulkDocFiles.*' => array_merge(['nullable'], $fileRule)]
                : ['bulkDocFile' => array_merge(['required'], $fileRule)],
            [],
            ['bulkDocFile' => __('vehicle.bulk_doc.file'), 'bulkDocFiles.*' => __('vehicle.bulk_doc.file')],
        );

        $preview = $this->bulkDocPreview;
        if ($preview['targets'] === []) {
            $this->dispatch('notify', type: 'error', message: __('vehicle.bulk_doc.no_target'));

            return;
        }

        // 🚦 섞임 — 번호가 2종 이상이면 사람이 명시로 확인해야 진행한다(면장은 신고번호마다 다르다).
        if (\App\Services\BulkVehicleDocumentService::distinctGroupCount($preview['breakdown']) > 1
            && ! $this->bulkDocMixedAck) {
            $this->dispatch('notify', type: 'error', message: __('vehicle.bulk_doc.mixed_block'));

            return;
        }

        $reason = $this->bulkDocReason !== '' ? $this->bulkDocReason : __('vehicle.bulk_doc.reason_default');

        try {
            if ($individual) {
                // 대상 밖 차량의 파일은 버린다 — 화면이 그린 행(스코프 통과분)만 쓴다.
                $allowed = array_flip(array_column($preview['targets'], 'id'));
                $files = array_filter(
                    $this->bulkDocFiles,
                    fn ($f, $id) => $f !== null && isset($allowed[(int) $id]),
                    ARRAY_FILTER_USE_BOTH,
                );
                $result = $svc->applyIndividual($files, $this->bulkDocType, $user, $this->bulkDocReplace, $reason, $this->bulkDocSetFlag);
            } else {
                $ids = $this->bulkDocTargetIds();   // 「선택에서 빼기」 한 차는 뺀다 — 미리보기와 같은 집합
                $result = $svc->applyShared($ids, $this->bulkDocType, $this->bulkDocFile, $user, $this->bulkDocReplace, $reason, $this->bulkDocSetFlag);
            }
        } catch (\Throwable $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());

            return;
        }

        $this->bulkDocOpen = false;
        $this->bulkDocFile = null;
        $this->bulkDocFiles = [];
        unset($this->vehicles, $this->bulkDocPreview);

        // 올린 묶음은 선택에서 비운다 — 다음 묶음을 담으면 된다(jin 「업로드해도 또 나오지 않나」).
        if ($result['applied'] > 0) {
            $this->clearShipDocSelection();
        }

        $this->dispatch('notify', type: 'success', message: __('vehicle.bulk_doc.done', [
            'applied' => $result['applied'],
            'skipped' => count($result['skipped']),
        ]));
        // 📄 필증과 안 맞아 안 올린 차는 차량번호·사유까지(§8 #67 — 건너뛴 것을 조용히 묻지 않는다).
        $declSkipped = array_values(array_filter($result['skipped'], fn ($x) => str_starts_with((string) ($x['reason'] ?? ''), 'decl_')));
        if ($declSkipped !== []) {
            $list = array_map(fn ($x) => $x['number'].'('.__('vehicle.decl_check.skip_reason.'.substr($x['reason'], 5)).')', array_slice($declSkipped, 0, 6));
            $this->dispatch('notify', type: 'warning', message: __('vehicle.decl_check.bulk_skipped', ['count' => count($declSkipped), 'list' => implode(', ', $list)]));
        }
    }

    /** 통관 체크 일괄 모달 — 수출신고서 없는 차는 제외, 체크빌 없는 차는 경고만(jin 2026-11-16). */
    public function openBulkClear(): void
    {
        abort_unless((bool) auth()->user()?->canAccessClearance(), 403);
        $this->bulkClearReason = '';
        $this->bulkClearOpen = true;
        unset($this->bulkClearPreview);
    }

    public function closeBulkClear(): void
    {
        $this->bulkClearOpen = false;
        unset($this->bulkClearPreview);
    }

    /** 화면과 실행이 같은 판정(BulkExportClearedService::classify). 모달이 닫혀 있으면 계산하지 않는다. */
    #[Computed]
    public function bulkClearPreview(): array
    {
        $empty = ['targets' => [], 'no_doc' => [], 'already' => [], 'no_scope' => []];
        if (! $this->bulkClearOpen || empty($this->shipDocIds)) {
            return $empty;
        }

        try {
            return app(\App\Services\BulkExportClearedService::class)->preview($this->shipDocIds, auth()->user());
        } catch (\Throwable $e) {
            return $empty;
        }
    }

    public function applyBulkClear(): void
    {
        $reason = trim($this->bulkClearReason) !== '' ? trim($this->bulkClearReason) : __('vehicle.bulk_clear.reason_default');

        try {
            $result = app(\App\Services\BulkExportClearedService::class)->apply($this->shipDocIds, auth()->user(), $reason);
        } catch (\Throwable $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());

            return;
        }

        $this->bulkClearOpen = false;
        unset($this->vehicles, $this->bulkClearPreview);
        if ($result['applied'] > 0) {
            $this->clearShipDocSelection();
        }

        $errors = collect($result['skipped'])->where('reason', 'error');
        $this->dispatch('notify', type: $errors->isEmpty() ? 'success' : 'error', message: __('vehicle.bulk_clear.done', [
            'applied' => $result['applied'],
            'skipped' => count($result['skipped']),
        ]).($errors->isEmpty() ? '' : ' — '.$errors->map(fn ($s) => $s['number'].': '.($s['message'] ?? ''))->implode(' / ')));
    }

    /** 번호 일괄 기입 모달 열기 — 통관 데이터라 canAccessClearance(선적요청 묶음 폼과 같은 권한). */
    public function openBulkNumber(): void
    {
        abort_unless((bool) auth()->user()?->canAccessClearance(), 403);
        $this->bulkNumDecl = '';
        $this->bulkNumContainer = '';
        $this->bulkNumBl = '';
        $this->bulkNumAck = false;
        $this->bulkNumReason = '';
        $this->bulkNumOpen = true;
        unset($this->bulkNumPreview);
    }

    public function closeBulkNumber(): void
    {
        $this->bulkNumOpen = false;
        unset($this->bulkNumPreview);
    }

    /**
     * 대상 대수 + **기존 값 분포**. 화면과 실행이 같은 판정을 쓴다(SKILLS §8 #67).
     *
     * 🧭 왜 분포를 보는가 — 선적요청은 「묶음」이라 값이 동질이지만 여기 대상은 사람이 아무거나 고른 것이다.
     *    서로 다른 신고번호를 단 차가 섞였는데 모르고 덮으면 **세관에 신고한 번호가 통째로 날아간다**
     *    (선박명 일괄에서 배운 것과 같은 규칙 — jin 2026-08-12).
     * ⚠️ 빈 값은 「다름」으로 세지 않는다. 처음 채우는 게 주 용도라 매번 뜨면 아무도 안 읽는다.
     * ⚠️ 모달이 닫혀 있으면 계산하지 않는다 — 목록 렌더마다 group by 를 돌 이유가 없다.
     */
    #[Computed]
    public function bulkNumPreview(): array
    {
        $empty = ['count' => 0, 'no_scope' => 0, 'export_declaration_number' => [], 'container_number' => [], 'bl_number' => []];
        if (! $this->bulkNumOpen || empty($this->shipDocIds)) {
            return $empty;
        }

        // 🔒 **스코프 밖 차량은 미리보기에서도 빼야 한다** — 서비스가 실행 시 skip 하므로, 여기서 안 빼면
        //    「대상 5대」라고 해놓고 3대만 바뀐다(SKILLS §8 #67 — 미리보기와 실행이 같은 판정을 쓸 것).
        $user = auth()->user();
        $ids = array_values(array_unique(array_map('intval', $this->shipDocIds)));
        $scopedIds = Vehicle::whereIn('id', $ids)->get()
            ->filter(fn ($v) => (bool) $user?->canScopeVehicle($v))
            ->pluck('id')->all();
        $svc = app(\App\Services\BulkVehicleShippingDateService::class);

        return [
            'count' => count($scopedIds),
            'no_scope' => count($ids) - count($scopedIds),
            'export_declaration_number' => $svc->valueBreakdown(Vehicle::whereIn('id', $scopedIds), 'export_declaration_number'),
            'container_number' => $svc->valueBreakdown(Vehicle::whereIn('id', $scopedIds), 'container_number'),
            'bl_number' => $svc->valueBreakdown(Vehicle::whereIn('id', $scopedIds), 'bl_number'),
        ];
    }

    /** 채운 칸 중 기존 값이 2종 이상 섞인 컬럼. 화면 경고와 실행 가드가 같은 판정을 쓴다. */
    public function bulkNumberConflicts(): array
    {
        $prev = $this->bulkNumPreview;
        $out = [];
        foreach ([
            'export_declaration_number' => $this->bulkNumDecl,
            'container_number' => $this->bulkNumContainer,
            'bl_number' => $this->bulkNumBl,
        ] as $col => $val) {
            if (trim((string) $val) === '') {
                continue;   // 빈 칸 = 안 건드림 → 덮을 것이 없다
            }
            if (\App\Services\BulkVehicleShippingDateService::distinctCount($prev[$col] ?? []) > 1) {
                $out[$col] = $prev[$col];
            }
        }

        return $out;
    }

    /**
     * 선택 N대에 수출신고번호·컨테이너번호 일괄 기입 (jin 2026-09-08).
     *
     * 대상 = 사람이 체크박스로 고른 누적 선택. ID 는 사람의 선택이라 그대로 쓰되
     * **차량별 canScopeVehicle 재인가는 서비스가** 한다(SKILLS §8 #26). 스코프 밖은 skip 으로 돌아온다.
     * 빈 칸은 「안 건드림」 — 이 도구로 값을 비울 수는 없다(오조작 한 번에 수십 대가 날아가지 않게).
     *
     * 🚫 성공해도 선택을 비우지 않는다 — 번호를 찍은 그 묶음에 곧바로 면장을 올리는 흐름이라
     *    여기서 비우면 사람이 같은 차를 다시 골라야 한다(서류 일괄 업로드와 의도적으로 다르다).
     */
    public function applyBulkNumber(): void
    {
        $user = auth()->user();
        abort_unless((bool) $user?->canAccessClearance(), 403);

        if (empty($this->shipDocIds)) {
            $this->dispatch('notify', type: 'error', message: __('vehicle.bulk_num.no_target'));

            return;
        }
        if (trim($this->bulkNumDecl) === '' && trim($this->bulkNumContainer) === '' && trim($this->bulkNumBl) === '') {
            $this->dispatch('notify', type: 'error', message: __('vehicle.bulk_num.empty'));

            return;
        }
        if ($this->bulkNumberConflicts() !== [] && ! $this->bulkNumAck) {
            $this->dispatch('notify', type: 'error', message: __('vehicle.bulk_num.mixed_block'));

            return;
        }

        $ids = array_values(array_unique(array_map('intval', $this->shipDocIds)));

        try {
            $result = app(\App\Services\BulkVehicleShippingDateService::class)->apply(
                Vehicle::whereIn('id', $ids),
                [
                    'export_declaration_number' => $this->bulkNumDecl,
                    'container_number' => $this->bulkNumContainer,
                    'bl_number' => $this->bulkNumBl,
                ],
                $user,
                $this->bulkNumReason !== '' ? $this->bulkNumReason : __('vehicle.bulk_num.reason_default'),
            );
        } catch (\Throwable $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());

            return;
        }

        $this->bulkNumOpen = false;
        unset($this->vehicles, $this->bulkNumPreview);
        $this->dispatch('notify', type: 'success', message: __('vehicle.bulk_num.done', [
            'applied' => $result['applied'],
            'unchanged' => $result['unchanged'],
            'skipped' => count($result['skipped']),
        ]));
    }

    public function openBulkDate(string $scope = 'filter'): void
    {
        abort_unless((bool) auth()->user()?->canAccessClearance(), 403);
        $this->bulkDateScope = $scope === 'selected' ? 'selected' : 'filter';
        if ($this->bulkDateScope === 'selected' && empty($this->shipDocIds)) {
            $this->dispatch('notify', type: 'error', message: __('vehicle.bulk_num.no_target'));

            return;
        }
        $this->bulkShipDate = '';
        $this->bulkEtaDate = '';
        $this->bulkVessel = '';
        $this->bulkVesselConflict = [];
        $this->bulkLoadingLocation = '';
        $this->bulkLoadingConflict = [];
        $this->bulkContainerFrom = '';
        $this->bulkContainerTo = '';
        $this->bulkDateReason = '';
        $this->bulkRouteOn = false;
        $this->bulkRoute = [];
        $this->bulkDateOpen = true;
        unset($this->bulkContainerPrefixes, $this->bulkDateTargetCount, $this->bulkRouteInfo);
    }

    /** 🚢 수출 정보 묶음 켜기 — 그 바이어의 가장 많은 조합으로 미리 채운다(대상이 한 바이어일 때만, jin 11-18). */
    public function updatedBulkRouteOn(): void
    {
        unset($this->bulkRouteInfo);
        $info = $this->bulkRouteInfo;
        $this->bulkRoute = ($this->bulkRouteOn && $info['buyer_id'])
            ? app(\App\Services\BulkVehicleShippingDateService::class)->routeDefaults($info['buyer_id'])
            : [];
    }

    /**
     * 묶음 판정·미리보기 — 대상 바이어(한 명인가) · 칸별 빈 차 수 · 컨사이니 현재 분포 · 그 바이어의 컨사이니 목록.
     * ⚠️ 모달이 닫혔거나 묶음을 안 켰으면 계산하지 않는다.
     */
    #[Computed]
    public function bulkRouteInfo(): array
    {
        $blank = ['buyer_id' => null, 'buyer_name' => null, 'buyers' => 0, 'no_buyer' => 0, 'preview' => null, 'consignees' => collect()];
        if (! $this->bulkDateOpen || ! $this->bulkRouteOn) {
            return $blank;
        }
        $svc = app(\App\Services\BulkVehicleShippingDateService::class);
        $q = $this->bulkDateTargetQuery();
        $t = $svc->routeTargetBuyer($q);
        if ($t['buyer_id'] === null) {
            return array_merge($blank, $t);
        }

        return array_merge($t, [
            'buyer_name' => \App\Models\Buyer::withTrashed()->find($t['buyer_id'])?->name,
            'preview' => $svc->routePreview($q),
            'consignees' => Consignee::where('buyer_id', $t['buyer_id'])->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * 일괄 기입 대상 — 범위에 따라 「현재 필터 전체」 또는 「체크한 선택」. 🚫 선택을 필터와 교집합하지 않는다
     *   (jin «클릭한 것만» — 번호 일괄 기입과 같다). 스코프 밖 차량은 서비스가 차량별 canScopeVehicle 로 skip 한다(§8 #26).
     */
    private function bulkDateTargetQuery(): \Illuminate\Database\Eloquent\Builder
    {
        if ($this->bulkDateScope === 'selected') {
            $ids = array_values(array_unique(array_filter(array_map('intval', $this->shipDocIds))));

            return Vehicle::query()->cars()->whereIn('id', $ids === [] ? [0] : $ids);
        }

        return $this->filteredVehicleQuery()->cars();   // 🧩 품목은 선적일 · 반입지가 없다
    }

    /**
     * 모달이 말하는 「N대」 — 실행과 같은 판정(§8 #67). 선택 범위는 스코프 밖 차를 미리 뺀다(번호 일괄 기입 미리보기와 같은 규칙).
     * ⚠️ 모달이 닫혀 있으면 계산하지 않는다.
     */
    #[Computed]
    public function bulkDateTargetCount(): int
    {
        if (! $this->bulkDateOpen) {
            return 0;
        }
        if ($this->bulkDateScope !== 'selected') {
            return $this->bulkDateTargetQuery()->count();
        }
        $user = auth()->user();

        return $this->bulkDateTargetQuery()->get()
            ->filter(fn ($v) => (bool) $user?->canScopeVehicle($v))
            ->count();
    }

    /**
     * 대상 안의 컨테이너 접두어 분포 — 드롭다운과 「몇 대가 바뀌나」 표시에 쓴다.
     *
     * 🔑 **직접 타이핑이 아니라 고르게 한다** — 접두어는 `6.08_G` 처럼 짧고 비슷해서
     *    한 글자만 틀려도 조용히 0 대가 바뀐다(에러가 안 난다). 실제 대상에 있는 값만 보여준다.
     * ⚠️ 모달이 닫혀 있으면 계산하지 않는다 — 목록 렌더마다 수천 행을 훑을 이유가 없다.
     */
    #[Computed]
    public function bulkContainerPrefixes(): array
    {
        if (! $this->bulkDateOpen) {
            return [];
        }

        return array_filter(
            app(\App\Services\BulkVehicleShippingDateService::class)
                ->containerPrefixBreakdown($this->bulkDateTargetQuery()),
            fn ($cnt, $prefix) => $prefix !== '' && $cnt > 0,
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * 대상(`bulkDateTargetQuery()`)에 선적일·ETA·선박명·반입지 적용 — 「필터 전체」 또는 「체크한 선택」(jin 2026-10-30).
     * ⚠️ 필터 범위는 화면이 넘긴 ID 가 아니라 filteredVehicleQuery() 로 서버에서 다시 도출한다(SKILLS §8 #26).
     *    선택 범위의 ID 는 사람의 선택이라 그대로 쓰되 차량별 canScopeVehicle 재인가는 서비스가 한다(번호 일괄 기입과 같다).
     */
    public function applyBulkDate(): void
    {
        $user = auth()->user();
        abort_unless((bool) $user?->canAccessClearance(), 403);

        if ($this->bulkDateScope === 'selected' && empty($this->shipDocIds)) {
            $this->dispatch('notify', type: 'error', message: __('vehicle.bulk_num.no_target'));

            return;
        }

        $service = app(\App\Services\BulkVehicleShippingDateService::class);

        // 🚢 선박명을 덮기 전 한 번 멈춘다 (jin 2026-08-12) — 필터가 여러 배의 차를 함께 걷어왔는데
        //   모르고 덮으면 **다른 배에 실린 차의 배 이름이 수백 대 단위로 날아간다**.
        //   섞여 있으면 분포를 보여주고, 사람이 「그래도 덮기」를 눌러야 진행한다(= 이 배열이 비면 진행).
        //   ⚠️ 빈 값은 "다름" 으로 안 센다 — 처음 채우는 게 주 용도라 매번 뜨면 아무도 안 읽는다.
        if ($this->bulkVessel !== '' && $this->bulkVesselConflict === []) {
            $breakdown = $service->vesselBreakdown($this->bulkDateTargetQuery());
            if (\App\Services\BulkVehicleShippingDateService::distinctCount($breakdown) > 1) {
                $this->bulkVesselConflict = $breakdown;

                return;   // 적용 안 함 — 확인 화면으로 전환
            }
        }
        // 🏗️ 반입지도 같은 장치 (jin 2026-10-27) — 다른 항구에 세워 둔 차의 반입지를 모르고 덮지 않게.
        if ($this->bulkLoadingLocation !== '' && $this->bulkLoadingConflict === []) {
            $breakdown = $service->valueBreakdown($this->bulkDateTargetQuery(), 'bl_loading_location');
            if (\App\Services\BulkVehicleShippingDateService::distinctCount($breakdown) > 1) {
                $this->bulkLoadingConflict = $breakdown;

                return;
            }
        }

        try {
            $result = $service->apply(
                $this->bulkDateTargetQuery(),
                [
                    'shipping_date' => $this->bulkShipDate,
                    'eta_date' => $this->bulkEtaDate,
                    'vessel_name' => $this->bulkVessel,
                    'bl_loading_location' => $this->bulkLoadingLocation,
                ],
                $user,
                $this->bulkDateReason !== '' ? $this->bulkDateReason : __('vehicle.bulk_date.reason_default'),
                // 둘 다 채웠을 때만 접두어를 건드린다 — 한쪽만 쓰면 서비스가 사유를 담아 되돌려준다.
                ($this->bulkContainerFrom !== '' || $this->bulkContainerTo !== '')
                    ? ['from' => $this->bulkContainerFrom, 'to' => $this->bulkContainerTo]
                    : null,
                $this->bulkRouteOn ? $this->bulkRoute : null,
            );
        } catch (\Throwable $e) {
            $this->dispatch('notify', message: $e->getMessage(), type: 'error');

            return;
        }

        $this->bulkDateOpen = false;
        $this->bulkRouteOn = false;
        unset($this->bulkRouteInfo);
        $this->bulkVesselConflict = [];
        $this->bulkLoadingConflict = [];
        unset($this->vehicles, $this->bulkContainerPrefixes, $this->bulkDateTargetCount);
        $this->dispatch('notify', type: 'success', message: __('vehicle.bulk_date.done', [
            'applied' => $result['applied'],
            'unchanged' => $result['unchanged'],
            'skipped' => count($result['skipped']),
        ]));
        // 🚪 제외된 차는 사유까지 보여준다(§8 #67) — 게이트(말소·컨사이니·입금률)에 걸린 반입지 기입이 조용히 빠지면 사람이 모른다.
        $gated = array_values(array_filter($result['skipped'], fn ($x) => str_starts_with((string) $x['reason'], 'gate:')));
        if ($gated !== []) {
            $lines = array_map(fn ($x) => ($x['number'] ?? $x['id']).' — '.substr((string) $x['reason'], 5), array_slice($gated, 0, 5));
            $this->dispatch('notify', type: 'warning', message: __('vehicle.bulk_date.gated', ['count' => count($gated), 'list' => implode(' / ', $lines)]));
        }
    }

    /**
     * @param  bool  $withSailing  운항 필터 적용 여부. pill 카운트는 "운항 필터를 뺀 나머지 조건" 기준이라
     *                             false 로 부른다(자기 자신으로 자기를 세면 항상 전체가 된다).
     * @param  bool  $withBoard  board 요청 뱃지 필터 적용 여부. 위와 같은 이유로 그 pill 카운트에선 false.
     */
    /**
     * 🧩 홀딩(묶음) 따라오기 (jin 2026-12-03 · 12-05 «무엇으로 검색해도 묶인 것은 무조건 따라오게»).
     *
     * 검색 · 필터에 **한쪽만** 걸려도 둘 다 나온다 — 걸린 차에 묶인 품목, 걸린 품목이 묶인 차를 결과에 더한다.
     * 조건마다 따로 처리하지 않고 조회 맨 끝에서 한 번에 붙인다(검색 칸이 늘어도 빠지지 않는다).
     * 목록 · 건수 · 합계 · 엑셀이 전부 이 함수를 거치므로 숫자가 서로 맞는다. 묶음이 하나도 없으면 종전 조회 그대로다.
     * 🚫 일괄 도구(선적일 · 반입지 기입)는 따라온 품목을 대상으로 삼지 않는다 — bulkDateTargetQuery 가 차량만 고른다.
     */
    private function filteredVehicleQuery(bool $withSailing = true, bool $withBoard = true)
    {
        if (! $this->anyHoldExists()) {
            return $this->filteredVehicleQueryCore($withSailing, $withBoard);
        }
        $core = fn () => $this->filteredVehicleQueryCore($withSailing, $withBoard)->reorder();
        // 따라온 줄도 내 담당 범위 안이어야 한다(Core 와 같은 판정)
        $user = auth()->user();
        $own = $user && ! $user->isAdmin() && ! $user->isManager() && $user->role === '영업';
        $team = $user && ! $user->isAdmin() && ! $user->isManager() && $user->role === '관리';

        return Vehicle::query()
            ->when($own, fn ($q) => $q->where('vehicles.salesman_id', $user->ownSalesmanScopeId()))
            ->when($team, fn ($q) => $q->whereIn('vehicles.salesman_id', $user->getSubordinateSalesmanIds()))
            ->where(fn ($w) => $w
                ->whereIn('vehicles.id', $core()->select('vehicles.id'))
                ->orWhereIn('vehicles.hold_vehicle_id', $core()->select('vehicles.id'))
                ->orWhereIn('vehicles.id', $core()->whereNotNull('vehicles.hold_vehicle_id')->select('vehicles.hold_vehicle_id')));
    }

    /** 묶음이 하나라도 있나 — 없으면 따라오기 조회를 아예 만들지 않는다(요청당 한 번만 센다). */
    private ?bool $holdExists = null;

    private function anyHoldExists(): bool
    {
        return $this->holdExists ??= Vehicle::query()->whereNotNull('hold_vehicle_id')->exists();
    }

    private function filteredVehicleQueryCore(bool $withSailing = true, bool $withBoard = true)
    {
        $dateColumn = match ($this->dateType) {
            'sale'           => 'sale_date',
            'deregistration' => 'deregistration_date',
            'shipping'       => 'shipping_date',
            'bl'             => 'bl_issue_date',
            default          => 'purchase_date',
        };
        // dateType='all' → 날짜 무관 전체조회 (기간 필터 skip). 'balance' → 잔금입금 whereHas 별도.
        $applyDateFilter = $this->dateType !== 'all' && $this->dateType !== 'balance';

        // 2026-05-20 #3 — 영업 role 본인 차량 한정. admin/super/관리/통관/재무는 전체.
        $user = auth()->user();
        $restrictToOwnSalesman = $user && ! $user->isAdmin() && ! $user->isManager() && $user->role === '영업';

        // 회의확장씬 #11 (2026-05-22) — [관리] 본인 담당 영업의 차량만.
        $restrictToManagerScope = $user && ! $user->isAdmin() && ! $user->isManager() && $user->role === '관리';
        $managerScopeSalesmanIds = $restrictToManagerScope ? $user->getSubordinateSalesmanIds() : [];

        return Vehicle::query()
            ->when($restrictToOwnSalesman, fn ($q) => $q->where('salesman_id', $user->ownSalesmanScopeId()))
            ->when($restrictToManagerScope, fn ($q) => $q->whereIn('salesman_id', $managerScopeSalesmanIds))
            // 통합검색 — 조건은 `Vehicle::scopeSearchAny` **단일 출처**다(2026-09-05 추출).
            //   🚫 여기에 옮겨 적지 말 것. 바이어 정산현황 화면이 같은 검색을 쓰는데,
            //      두 벌이 되면 한쪽만 고쳐져 「차량관리에선 찾히는데 저기선 안 찾히는」 형태가 된다.
            //   차량관리 UI 는 search / vinSearch 를 별도 칸으로 노출(item 3, 숫자·코드 충돌 방지),
            //   선적요청 검색(searchAccum)은 둘 다 세팅해 '차번호 OR VIN' 통합검색을 유지한다.
            ->searchAny($this->search, $this->vinSearch)
            ->when($this->kindFilter === 'item', fn ($q) => $q->items())
            ->when($this->kindFilter === 'car', fn ($q) => $q->cars())
            ->when($this->ids !== '', fn ($q) => $q->whereIn('id', array_filter(array_map('intval', explode(',', $this->ids)))))
            // 🎯 「매입중」은 넓다 — 매입 잔금이 남았으면 판매중·선적완료여도 매입중이다(jin 2026-09-10).
            //    조건은 Vehicle::scopeProgressStage 단일 출처 — 대시보드 카운트도 같은 걸 써서 숫자가 안 갈린다.
            ->when($this->progressFilter, fn ($q) => $q->progressStage($this->progressFilter))
            ->when($this->excludeStatuses, fn ($q) => $q->notProgressStages($this->excludeStatuses))
            // 운항 필터 (jin 2026-08-09) — 진행상태와 직교하는 축. Vehicle::scopeSailing 단일 출처.
            //   ➕ 「거래완료 + 2차 마감」은 뺀다 (jin 2026-09-10) — 소급 적재분이 pill 을 덮어
            //      도착예정이 전체의 81%였다. 🚫 scopeSailing 자체는 안 건드린다(포털이 그대로 쓴다).
            //      단일 출처 = Vehicle::scopeExcludeClosedDeals. pill 카운트도 같은 줄을 탄다.
            ->when($withSailing && in_array($this->sailingFilter, \App\Models\Vehicle::SAILING_PHASES, true),
                fn ($q) => $q->sailing($this->sailingFilter)->excludeClosedDeals())
            // 발송 구분 — 'none' 은 EMS·DHL 둘 다 없는 차(아직 서류를 안 보낸 차).
            ->when($this->shipmentFilter === 'ems', fn ($q) => $q->whereNotNull('ems_tracking_no_cache'))
            ->when($this->shipmentFilter === 'dhl', fn ($q) => $q->whereNotNull('dhl_tracking_no_cache'))
            ->when($this->shipmentFilter === 'none', fn ($q) => $q->whereNull('ems_tracking_no_cache')->whereNull('dhl_tracking_no_cache'))
            ->when(preg_match('/^\d{4}-\d{2}$/', $this->shipmentMonth) === 1,
                fn ($q) => $q->whereBetween('shipping_sent_date_cache', [
                    $this->shipmentMonth.'-01',
                    \Illuminate\Support\Carbon::parse($this->shipmentMonth.'-01')->endOfMonth()->toDateString(),
                ]))
            // board 요청 뱃지 필터 (jin 2026-08-12) — 다중 = OR(고른 신호 중 **하나라도** 열려 있으면).
            ->when($withBoard && $this->boardFilterTypes() !== [], fn ($q) => $q->whereHas(
                'boardRequests', fn ($q2) => $q2->open()->whereIn('type', $this->boardFilterTypes())
            ))
            // 매입취소 필터 — 진행(미수)/완료(미수0)/마감/정상 구분 (jin 2026-07-18)
            ->when($this->cancelFilter === 'active', fn ($q) => $q->where('cancel_status', \App\Models\Vehicle::CANCEL_ACTIVE)->where('sale_unpaid_amount_krw_cache', '>', 0))
            ->when($this->cancelFilter === 'done', fn ($q) => $q->where('cancel_status', \App\Models\Vehicle::CANCEL_ACTIVE)
                ->where(fn ($q2) => $q2->where('sale_unpaid_amount_krw_cache', '<=', 0)->orWhereNull('sale_unpaid_amount_krw_cache')))
            ->when($this->cancelFilter === 'closed', fn ($q) => $q->where('cancel_status', \App\Models\Vehicle::CANCEL_CLOSED))
            ->when($this->cancelFilter === 'normal', fn ($q) => $q->where('cancel_status', \App\Models\Vehicle::CANCEL_NONE))
            // 🏷️ 거래 유형 DP/FD/none — scopeDealType 단일 출처(내보내기도 같은 scope)
            ->when($this->dealFilter !== '' && \App\Models\Setting::b2bPartnersEnabled(), fn ($q) => $q->dealType($this->dealFilter))
            // 🗑️ 말소 필요 — 조건을 옮겨 적지 말 것. scopeAction 단일 출처(§8 #44).
            ->when($this->taskFilter === 'deregistration', fn ($q) => $q->action('deregistration_due'))
            // 🚦 선적·통관·B/L 필요 — 단계 완료 조건이 빈 차. 조건은 Vehicle::scopeStageGap 단일 출처.
            ->when(in_array($this->taskFilter, \App\Models\Vehicle::STAGE_GAPS, true), fn ($q) => $q->stageGap($this->taskFilter))
            // 💰 미수금 (jin 2026-10-22) — B/L 필요 옆 토글. 기준 = Vehicle::scopeHasReceivable(채권관리 KPI 와 같음).
            ->when($this->taskFilter === 'receivable', fn ($q) => $q->hasReceivable())
            // 🏷️ 바이어 미정 (jin 2026-11-05) — 목록 뱃지와 같은 칸(buyer_undecided). 바이어가 정해지면 저장 훅이 플래그를 내린다.
            ->when($this->taskFilter === 'buyer_undecided', fn ($q) => $q->where('buyer_undecided', true))
            // 🆕 최근 바이어 지정됨 (jin 2026-11-18 «최근 5일») — 조건은 Vehicle::scopeBuyerAssignedRecently 단일 출처(감사로그 1→0).
            ->when($this->taskFilter === 'buyer_assigned', fn ($q) => $q->buyerAssignedRecently())
            ->when($this->salesmanId !== '', fn ($q) => $q->where('salesman_id', $this->salesmanId))
            ->when($this->buyerId !== '', fn ($q) => $q->where('buyer_id', $this->buyerId))
            ->when($this->action !== '', fn ($q) => $this->applyActionFilter($q))
            ->when($applyDateFilter && $this->dateFrom, fn ($q) => $q->where($dateColumn, '>=', $this->dateFrom))
            ->when($applyDateFilter && $this->dateTo, fn ($q) => $q->where($dateColumn, '<=', $this->dateTo))
            // 잔금입금 모드 — 선택 기간에 판매 잔금(final_payments)이 입금된 차량만 (날짜별 잔금입금내역 조회)
            ->when($this->dateType === 'balance', fn ($q) => $q->whereHas('finalPayments', fn ($fp) => $fp
                ->when($this->dateFrom, fn ($x) => $x->whereDate('payment_date', '>=', $this->dateFrom))
                ->when($this->dateTo, fn ($x) => $x->whereDate('payment_date', '<=', $this->dateTo))))
            // 운임비 앞자리 부분검색 (item 6 / jin 2026-07-24) — 콤마·소수점 제거 후 prefix LIKE.
            // 전체 자리 입력 = 사실상 정확일치, 앞 4자리만 입력 = 그 값으로 시작하는 것 전부.
            // CAST(... AS CHAR)만 사용(FLOOR 금지 — SQLite 미지원). prefix라 decimal(.00) 꼬리는 자연히 안 걸림.
            ->when($this->freightExact !== '', function ($q) {
                $digits = preg_replace('/\D/', '', $this->freightExact);

                return $digits === '' ? $q : $q->whereRaw('CAST(transport_fee AS CHAR) LIKE ?', [$digits.'%']);
            });
    }

    /**
     * 대시보드 카드 카운트와 vehicles 목록 SQL where 100% 일치.
     * 14 액션(영업 5 / 통관 7 / 정산 5) + 관리자 2 = 16 케이스를
     * Vehicle::scopeAction()에서 통합 정의. SKILLS.md §9 action 파라미터 패턴.
     */
    private function applyActionFilter($q)
    {
        return $q->action($this->action);
    }

    // jin 2026-07-06 quick win ⑦ — 차량편집 바이어 드롭다운도 [관리]/영업 팀 스코프로 솔팅.
    //   buyersForFilter/buyers/index 와 동일 규칙: admin=전체 / 영업=본인(직접 salesman_id + 차량 간접) / 관리=subordinate.
    //   ⚠ 편집 중 차량의 현재 바이어(판매/통관/B-L)는 스코프 밖이어도 항상 포함 — 드롭다운에서 사라져
    //     저장 시 선택이 소실되는 것 방지. (buyer 없으면 salesman 매칭 필수 = 운영 규칙, jin 수용.)
    /**
     * 🏠 지금 고른 판매 바이어가 내수인데 통화가 아직 원화가 아닌가 — 판매 탭 안내용.
     *
     * 🚫 프로퍼티와 같은 이름을 쓰지 말 것(§8 #32). 여기엔 `$domesticAwaitingKrw` 프로퍼티가 없다.
     * ⚠️ 편집 패널은 차 1대라 조회 1회다 — 목록 행에서는 이걸 쓰지 말고
     *    `$v->isDomesticAwaitingKrw()`(eager load 된 buyer 를 쓴다)를 쓸 것.
     */
    #[Computed]
    public function domesticAwaitingKrw(): bool
    {
        if ($this->currency === 'KRW' || ! $this->buyer_id_str) {
            return false;
        }

        return (bool) \App\Models\Buyer::withTrashed()
            ->whereKey((int) $this->buyer_id_str)
            ->value('is_domestic');
    }

    #[Computed]
    public function buyers()
    {
        $user = auth()->user();
        $restrictToOwnSalesman = $user && ! $user->isAdmin() && ! $user->isManager() && $user->role === '영업';
        $restrictToManagerScope = $user && ! $user->isAdmin() && ! $user->isManager() && $user->role === '관리';
        $managerScopeSalesmanIds = $restrictToManagerScope ? $user->getSubordinateSalesmanIds() : [];

        $selectedIds = array_values(array_filter([
            (int) ($this->buyer_id_str ?: 0),
            (int) ($this->export_buyer_id_str ?: 0),
            (int) ($this->bl_buyer_id_str ?: 0),
        ]));

        return Buyer::query()
            ->where(function ($outer) use ($restrictToOwnSalesman, $restrictToManagerScope, $user, $managerScopeSalesmanIds, $selectedIds) {
                $outer->where(function ($q) use ($restrictToOwnSalesman, $restrictToManagerScope, $user, $managerScopeSalesmanIds) {
                    $q->where('is_active', true);
                    if ($restrictToOwnSalesman) {
                        $ownId = $user->ownSalesmanScopeId();
                        $q->where(fn ($s) => $s->where('salesman_id', $ownId)
                            ->orWhereHas('vehicles', fn ($v) => $v->where('salesman_id', $ownId)));
                    } elseif ($restrictToManagerScope) {
                        $q->where(fn ($s) => $s->whereIn('salesman_id', $managerScopeSalesmanIds)
                            ->orWhereHas('vehicles', fn ($v) => $v->whereIn('salesman_id', $managerScopeSalesmanIds)));
                    }
                });
                if (! empty($selectedIds)) {
                    $outer->orWhereIn('id', $selectedIds);
                }
            })
            ->orderBy('name')
            ->get();
    }

    // 작업2 (2026-05-27) — quick-add 폼 국가 드롭다운용.
    #[Computed]
    public function countries() { return Country::orderBy('name')->get(); }

    // 2026-05-21 — CIPL 드롭다운 (Port 마스터 type 별 활성 목록)
    #[Computed]
    public function loadingPorts() { return \App\Models\Port::ofType('loading')->get(); }

    #[Computed]
    public function unloadingPorts() { return \App\Models\Port::ofType('unloading')->get(); }

    #[Computed]
    public function dischargePorts() { return \App\Models\Port::ofType('discharge')->get(); }

    /**
     * board 요청·확인 신호 — 편집 중인 차량의 열린 신호(드로어 헤더).
     * jin 2026-08-09: 신호는 차량관리에서 보고 여기서 회신한다(재무 처리로 건너가지 않는다).
     */
    #[Computed]
    public function boardRequestsForPanel()
    {
        if ($this->editingId === null) {
            return collect();
        }

        return \App\Models\BoardRequest::query()
            ->where('vehicle_id', $this->editingId)
            ->open()
            ->orderBy('id')
            ->get();
    }

    /**
     * 📨 딜러 입금완료 알림톡을 **지금 보낼 수 있는가** — 버튼 노출 조건 (jin 2026-08-12).
     *
     * 🚦 승인 전에는 버튼이 아예 안 보여야 한다. jin: *"괜히 버튼 있..."* — 눌러도 안 나가는 버튼은
     *    "고장난 기능"으로 읽힌다. 그래서 **기능설정의 tmplId 가 채워질 때 자동으로 켜진다**
     *    (`canSend` = 마스터 on + 계정 설정 + 개별 토글 + 해당 tmplId 존재).
     * 🇰🇷 부수 효과 — 그 회사에 tmplId 가 안 채워져 있으면 영영 안 뜬다.
     *    회사별 분기를 코드에 박을 필요가 없다.
     * ⚡ 잔금 행마다 부르면 Setting 조회가 반복되므로 요청당 한 번만 판정한다.
     */
    #[Computed]
    public function paidNoticeEnabled(): bool
    {
        return $this->paidNoticeCode !== null;
    }

    /**
     * 🧾 세금계산서 발행 요청 알림톡을 **지금 보낼 수 있는가** — 버튼 노출 조건 (jin 2026-09-11).
     *
     * 🚦 위 딜러 입금완료와 같은 원칙 — BizM 승인 전에는 버튼이 아예 안 뜬다. tmplId 가 채워지면
     *    자동으로 켜지므로 회사별 분기를 코드에 박을 필요가 없다(SKILLS §8 #54-B).
     * ⚠️ **사업자등록증 등록 여부는 여기서 안 본다.** 등록을 안 했다는 사실은 눌렀을 때 안내로
     *    알려야 한다 — 버튼이 조용히 사라지면 왜 없는지 아무도 모른다(SKILLS §8 #60).
     */
    #[Computed]
    public function taxInvoiceNoticeEnabled(): bool
    {
        return \App\Support\AlimtalkConfig::active()->canSend('erp_tax_invoice_request');
    }

    /**
     * 실제로 쓸 템플릿 코드 — **v2 가 승인·입력돼 있으면 그쪽**, 아니면 기존 것 (jin 2026-08-21).
     *
     * v2(`erp_purchase_paid_v2`) = 저당 안내 한 줄 + 담당영업 동시 수신. 본문이 다르므로 BizM
     * 재등록·재승인 대상이라, 승인이 끝난 회사부터 **tmplId 를 넣는 순간 자동으로 전환**된다.
     * 그 전에는 기존 `erp_purchase_paid` 로 계속 나간다 — 승인 대기 중에 버튼이 죽지 않는다.
     *
     * ⚠️ **둘 다 없으면 null** → 버튼 자체가 안 뜬다(위 `paidNoticeEnabled`).
     * ⚠️ v2 가 3사 모두 가동된 뒤에야 옛 코드를 지운다. 그 전에 지우면 승인 안 끝난 회사가 죽는다.
     */
    #[Computed]
    public function paidNoticeCode(): ?string
    {
        $cfg = \App\Support\AlimtalkConfig::active();

        if ($cfg->canSend('erp_purchase_paid_v2')) {
            return 'erp_purchase_paid_v2';
        }

        return $cfg->canSend('erp_purchase_paid') ? 'erp_purchase_paid' : null;
    }

    /**
     * 발송 확인창 꼬리말 (jin 2026-08-21) — «지금 누르면 무엇이 나가는가» 를 누르기 전에 보여준다.
     *
     * 🚨 저당 표시는 **해제가 수동**이라 딜러가 풀어도 켜진 채 남는다. 그 상태로 계속 발송하면
     *    이미 해지된 차에 해지 요청이 나간다 — 매번 확인창에 실어 그때 눈에 띄게 한다.
     * ⚠️ 아직 옛 템플릿으로 나가는 회사에서는 저당을 켜도 문구가 안 나간다는 사실을 함께 알린다
     *    (조용히 빠지면 «보냈으니 전달됐겠지» 로 믿게 된다).
     */
    #[Computed]
    public function paidNoticeConfirmSuffix(): string
    {
        $isV2 = $this->paidNoticeCode === 'erp_purchase_paid_v2';

        $suffix = '';
        if ($this->has_mortgage) {
            $suffix .= $isV2
                ? __('vehicle.paidnotice.confirm_mortgage_on')
                : __('vehicle.paidnotice.confirm_mortgage_pending');
        }
        if ($isV2) {
            $suffix .= __('vehicle.paidnotice.confirm_sales');
        }

        return $suffix;
    }

    /**
     * board 신호 회신 — 이 차 1대만 닫는다(묶음 통째가 아니라 부분입금 대응).
     * 권한 = canConfirmFinance(super·admin·업무관리자·role∈{재무,관리}).
     *
     * 대상 = `TYPE_META['manual_confirm']` 인 type 뿐 — 여기서 열거하지 말 것.
     * 구 [입금요청](purchase_payment)은 자동소멸 전용이라 제외된다(버튼도 안 뜬다).
     */
    public function confirmBoardRequest(int $id): void
    {
        $user = auth()->user();
        if (! $user?->canConfirmFinance()) {
            $this->dispatch('notify', message: __('vehicle.board_no_permission'), type: 'warning');

            return;
        }

        $line = \App\Models\BoardRequest::query()
            ->where('vehicle_id', $this->editingId)   // 패널에 연 차량으로 한정 (id 주입 방어)
            ->whereIn('type', \App\Models\BoardRequest::typesWith('manual_confirm'))
            ->open()
            ->find($id);

        // 조용히 return 하면 "버튼을 눌렀는데 아무 일도 안 일어난다"가 된다(원인을 못 찾는 부류).
        if (! $line) {
            $this->dispatch('notify', message: __('vehicle.board_confirm_gone'), type: 'warning');

            return;
        }

        $line->markDone($user);
        unset($this->boardRequestsForPanel, $this->vehicles);
        $this->dispatch('notify', message: __('vehicle.board_confirm_done'), type: 'success');
    }

    /** 거절 대상 조회 — confirmBoardRequest 와 **같은 가드 사슬**(권한 → 이 차 → manual_confirm → open). 갈리면 IDOR 가 한쪽만 뚫린다. */
    private function rejectableBoardRequest(int $id): ?\App\Models\BoardRequest
    {
        return \App\Models\BoardRequest::query()
            ->where('vehicle_id', $this->editingId)
            ->whereIn('type', \App\Models\BoardRequest::typesWith('manual_confirm'))
            ->open()
            ->find($id);
    }

    public function openBoardRejectModal(int $id): void
    {
        if (! auth()->user()?->canConfirmFinance()) {
            $this->dispatch('notify', message: __('vehicle.board_no_permission'), type: 'warning');

            return;
        }
        if (! $this->rejectableBoardRequest($id)) {
            $this->dispatch('notify', message: __('vehicle.board_confirm_gone'), type: 'warning');

            return;
        }
        $this->boardRejectId = $id;
        $this->boardRejectReason = '';
        $this->resetErrorBag('boardRejectReason');
        $this->showBoardRejectModal = true;
    }

    public function closeBoardRejectModal(): void
    {
        $this->showBoardRejectModal = false;
        $this->boardRejectId = null;
        $this->boardRejectReason = '';
        $this->resetErrorBag('boardRejectReason');
    }

    /**
     * board 요청 거절 (jin 2026-10-12) — 「입금 확인」의 반대 회신. 예: 잔금 요청이 왔는데 바이어 돈이 아직 안 들어와 못 보낼 때.
     * 이 차 1대만(묶음 통째가 아니라 라인별 — jin «건당이니까»). 알림톡 없음(board 웹푸시). 감사로그에 사유를 남긴다.
     */
    public function submitBoardReject(): void
    {
        $user = auth()->user();
        if (! $user?->canConfirmFinance()) {
            $this->dispatch('notify', message: __('vehicle.board_no_permission'), type: 'warning');

            return;
        }
        if ($this->boardRejectId === null) {
            return;
        }
        $this->validate([
            'boardRejectReason' => ['required', 'string', 'max:'.\App\Models\BoardRequest::REJECT_REASON_MAX],
        ], [
            'boardRejectReason.required' => __('vehicle.board_reject_reason_required'),
            'boardRejectReason.max' => __('vehicle.board_reject_reason_max', ['max' => \App\Models\BoardRequest::REJECT_REASON_MAX]),
        ]);
        $reason = trim($this->boardRejectReason);
        if ($reason === '') {
            $this->addError('boardRejectReason', __('vehicle.board_reject_reason_required'));

            return;
        }

        $line = $this->rejectableBoardRequest($this->boardRejectId);
        if (! $line) {
            $this->closeBoardRejectModal();
            $this->dispatch('notify', message: __('vehicle.board_confirm_gone'), type: 'warning');

            return;
        }

        $line->markRejected($user, $reason);
        \App\Models\AuditLog::create([
            'user_id' => $user->id,
            'auditable_type' => \App\Models\BoardRequest::class, 'auditable_id' => $line->id,
            'action' => 'board_request_rejected', 'column_name' => 'reject_reason',
            'old_value' => $line->type, 'new_value' => $reason,
            'ip_address' => request()?->ip(),
        ]);

        $this->closeBoardRejectModal();
        unset($this->boardRequestsForPanel, $this->vehicles);
        $this->dispatch('notify', message: __('vehicle.board_reject_done'), type: 'success');
    }

    #[Computed]
    public function consigneesForSale()
    {
        if ($this->buyer_id_str === '') return collect();
        return Consignee::where('buyer_id', $this->buyer_id_str)->where('is_active', true)->orderBy('name')->get();
    }

    #[Computed]
    public function consigneesForExport()
    {
        if ($this->export_buyer_id_str === '') return collect();
        return Consignee::where('buyer_id', $this->export_buyer_id_str)->where('is_active', true)->orderBy('name')->get();
    }

    #[Computed]
    public function consigneesForBl()
    {
        if ($this->bl_buyer_id_str === '') return collect();
        return Consignee::where('buyer_id', $this->bl_buyer_id_str)->where('is_active', true)->orderBy('name')->get();
    }

    #[Computed]
    public function forwardingCompanies() { return ForwardingCompany::where('is_active', true)->orderBy('name')->get(); }

    /**
     * 💳 「입금 외 정리」 — 채권관리에서 입금 행 밖으로 정리된 것(현금·상계·기타·손실)과 적립금 사용 합계 (jin 2026-10-15 «화면을 왔다갔다 해야 하니 불편»).
     * 잔금 행에는 **섞지 않는다** — 그 행의 금액·환율이 실입금 원화·정산환율의 기준이라(SKILLS §13). 보여만 주고 입력은 채권관리·적립금 칸에서.
     *
     * @return array{savings: float, others: array<string, float>, total: float}
     */
    #[Computed]
    public function panelNonCashRecoveries(): array
    {
        $empty = ['savings' => 0.0, 'others' => [], 'total' => 0.0];
        if (! $this->editingId) {
            return $empty;
        }
        $v = Vehicle::with('receivableHistories')->find($this->editingId);
        if (! $v) {
            return $empty;
        }
        // 제외 목록은 미수 accessor 와 같은 상수(deposit·savings = 다른 기록의 미러, misc_loss = 과입금 정리 기록) — 옮겨 적으면 합계가 미수 식과 갈린다(§8 #45).
        $others = $v->receivableHistories->whereNotIn('method', Vehicle::MIRRORED_RECEIVABLE_METHODS)->groupBy('method')
            ->map(fn ($g) => (float) $g->sum('amount'))->filter(fn ($sum) => abs($sum) >= 0.005)->all();
        $savings = (float) ($v->savings_used ?? 0);

        return ['savings' => $savings, 'others' => $others, 'total' => $savings + array_sum($others)];
    }

    // 회의확장씬 #12 (2026-05-22) — 현재 편집 중 차량의 buyer × currency 누적 적립금.
    // SavingsStatus 단일 출처 (vehicles 판매 탭 적립금 + 바이어 페이지 적립금 둘 다 누적).
    // null = 차량 미선택 또는 buyer 미지정.
    #[Computed]
    public function buyerSavingsBalance(): ?float
    {
        if (! $this->editingId) {
            return null;
        }
        $v = Vehicle::find($this->editingId);
        if (! $v || ! $v->buyer_id) {
            return null;
        }
        $latest = \App\Models\SavingsStatus::where('buyer_id', $v->buyer_id)
            ->where('currency', $v->currency)
            ->orderByDesc('id')
            ->first();

        return (float) ($latest?->balance ?? 0);
    }

    // 회의확장씬 #11 (2026-05-22) — [관리]는 본인 담당 영업만 select 노출.
    // admin/super 전체 / 영업 전체 (본인 차량 한정은 query 측 restrictToOwnSalesman 분리).
    // 필터바 select (L2392) + 편집 패널 select (L2802) 양쪽 자동 반영.
    #[Computed]
    public function salesmen()
    {
        $q = Salesman::where('is_active', true)->sales()->orderBy('name');   // sales() = 검차직원 제외(월정산 v3)

        $user = auth()->user();
        if ($user && ! $user->isAdmin() && ! $user->isManager() && $user->role === '관리') {
            $q->whereIn('id', $user->getSubordinateSalesmanIds());
        }

        return $q->get();
    }

    /**
     * 회의확장씬 #3 Phase 2-4 (2026-05-23) — 필터바 바이어 select 옵션.
     * - admin/super/통관/재무: 전체 바이어
     * - 관리: 본인 담당 영업의 바이어만 (direct salesman_id + indirect vehicles.salesman_id)
     * - 영업: 본인 영업의 바이어만 (#11 패턴 동일)
     */
    #[Computed]
    public function buyersForFilter()
    {
        $q = Buyer::orderBy('name');
        $user = auth()->user();

        if (! $user || $user->isAdmin() || $user->isManager()) {
            return $q->get();
        }

        if ($user->role === '관리') {
            $subIds = $user->getSubordinateSalesmanIds();
            $q->where(function ($q2) use ($subIds) {
                $q2->whereIn('salesman_id', $subIds)
                    ->orWhereHas('vehicles', fn ($q3) => $q3->whereIn('salesman_id', $subIds));
            });
        } elseif ($user->role === '영업') {
            $ownId = $user->ownSalesmanScopeId();
            $q->where(function ($q2) use ($ownId) {
                $q2->where('salesman_id', $ownId)
                    ->orWhereHas('vehicles', fn ($q3) => $q3->where('salesman_id', $ownId));
            });
        }

        return $q->get();
    }

    /**
     * 매입 탭에 띄우는 이 차 바이어의 매입 가능 금액 (jin 2026-07-29).
     *   "여기서 매입비를 더 써도 되나"를 판단하는 자리가 매입 탭이라 바이어 화면에만 있으면 소용이 없다.
     *   신규 등록 중이면 폼에서 고른 바이어, 저장된 차량이면 그 차량의 바이어를 본다.
     *   ⚠️ 표시 전용 — 저장을 막지 않는다(매입등록 락은 C5 게이트가 ratio 로 별도 판정).
     */
    /**
     * 무담보 체크를 지금 풀 수 있는가 (jin 2026-08-10).
     *
     * 회사 돈이 아직 나가 있는데(확정 계약금 있음 + 선적 진입 전) 체크를 풀면 한도만 돌아온다.
     * 저장 시점에도 같은 가드가 있고(save), 여기서는 화면에 미리 알려 헛클릭을 막는다.
     */
    #[Computed]
    public function unsecuredLockHeld(): bool
    {
        if (! $this->editingId) {
            return false;
        }
        $v = \App\Models\Vehicle::find($this->editingId);

        return $v
            && $v->is_unsecured_down
            && $v->confirmed_down_payment > 0
            && ! $v->isShippingEntryMet();
    }

    #[Computed]
    public function purchasingRoom(): ?array
    {
        $buyerId = (int) ($this->buyer_id_str ?: 0);
        if ($buyerId <= 0) {
            return null;   // 일반재고(바이어 미정 투기매입) — 표시할 기준이 없다
        }

        return \App\Models\Buyer::find($buyerId)?->receivableGauge();
    }

    /**
     * 포워딩사 화물추적 링크 (jin 2026-08-25) — 선적 탭 선박명 칸 아래.
     *
     * 🔑 **판정은 `Vehicle::tracking_url` 하나뿐이다.** 여기선 그걸 읽어 화면에 넘기기만 한다.
     *    조건(출항 D+1·템플릿·차대번호)을 이 화면에 옮겨 적으면, 나중에 ssancar 포털이나 목록에
     *    같은 버튼을 달 때 **한쪽만 열리는** 상태가 되고 예외도 로그도 안 남는다.
     *
     * ⚠️ Blade 안에서 `Vehicle::find()` 를 부르면 렌더마다 쿼리가 나간다 — computed 로 한 번만.
     */
    #[Computed]
    public function trackingLink(): array
    {
        if (! $this->editingId) {
            return [];
        }

        $v = Vehicle::with('forwardingCompany')->find($this->editingId);

        if (! $v) {
            return [];
        }

        return [
            'url' => $v->tracking_url,
            'reason' => $v->tracking_block_reason,
            'company' => $v->forwardingCompany?->name,
        ];
    }

    /**
     * 큐 2번 — 편집 패널 1대용 흐름도 7노드.
     * 매입 / 말소 / 판매 / 입금 / 선적(반입) / 통관 / B/L. (DHL 흐름 제외 2026-07-04)
     * 상태: done(✓) / warn(!) / progress(진행중) / pending(-).
     * 큐 17 — 폐기 컨셉 제거. disabled 상태 사용처 없어짐.
     * 큐 6 잔여 H13 — warn/pending/progress 노드에 reason 텍스트 부착 (tooltip 안내).
     */
    #[Computed]
    public function progressFlow(): ?array
    {
        if (! $this->editingId) {
            return null;
        }
        $v = Vehicle::with(['finalPayments', 'purchaseBalancePayments', 'receivableHistories'])
            ->find($this->editingId);
        if (! $v) {
            return null;
        }

        // 매입
        $purchaseStatus = $v->purchase_price > 0
            ? ($v->purchase_unpaid_amount <= 0 ? 'done' : 'warn')
            : 'pending';
        $purchaseReason = match (true) {
            $purchaseStatus === 'warn' => __('vehicle.reason.purchase_warn', ['amount' => number_format($v->purchase_unpaid_amount)]),
            $purchaseStatus === 'pending' => __('vehicle.reason.purchase_pending'),
            default => null,
        };

        // 말소
        $deregStatus = $v->is_deregistered && $v->deregistration_document
            ? 'done'
            : ($v->is_deregistered ? 'warn' : 'pending');
        $deregReason = match (true) {
            $deregStatus === 'warn' => __('vehicle.reason.dereg_warn'),
            $deregStatus === 'pending' => __('vehicle.reason.dereg_pending'),
            default => null,
        };

        // 판매
        $saleStatus = $v->sale_price > 0 ? 'done' : 'pending';
        $saleReason = $saleStatus === 'pending' ? __('vehicle.reason.sale_pending') : null;

        // 입금
        $paymentStatus = $v->sale_price > 0
            ? ($v->sale_unpaid_amount <= 0 ? 'done' : 'warn')
            : 'pending';
        $paymentReason = match (true) {
            $paymentStatus === 'warn' => __('vehicle.reason.payment_warn', ['amount' => number_format($v->sale_unpaid_amount)]),
            $paymentStatus === 'pending' => __('vehicle.reason.payment_pending'),
            default => null,
        };

        // 🔀 2026-10-20 (jin) — 흐름도 두 칸을 진행상태 규칙과 같은 입력 순서로 판정.
        //   선적 = 반입지·신고서(진행중) → 선적일(완료) / 통관 = 선적일+ETA(진행중) → 통관 체크(완료).
        //   선적일·ETA 는 반입지나 신고서가 있을 때만 친다 — Vehicle::getProgressStatusAttribute 와 같은 판정.
        $hasLoading = (bool) $v->bl_loading_location || (bool) $v->export_declaration_document;
        $shippingStatus = $hasLoading && $v->shipping_date ? 'done' : ($hasLoading ? 'progress' : 'pending');
        $shippingReason = match ($shippingStatus) {
            'progress' => __('vehicle.reason.shipping_progress'),
            'pending' => __('vehicle.reason.shipping_pending'),
            default => null,
        };

        $clearanceStatus = $v->is_export_cleared ? 'done'
            : ($hasLoading && $v->shipping_date && $v->eta_date ? 'progress' : 'pending');
        $clearanceReason = match ($clearanceStatus) {
            'progress' => __('vehicle.reason.clearance_progress'),
            'pending' => __('vehicle.reason.clearance_pending'),
            default => null,
        };

        // B/L — 문서 업로드 = 완료(거래완료). 통관완료 + 반입지 있으면 진행중.
        $blStatus = $v->bl_document ? 'done'
            : ($v->bl_loading_location && $v->is_export_cleared ? 'progress' : 'pending');
        $blReason = match (true) {
            $blStatus === 'progress' => __('vehicle.reason.bl_progress'),
            $blStatus === 'pending' => __('vehicle.reason.bl_pending'),
            default => null,
        };

        // 실제 업무 순서: 매입 → 말소 → 판매 → 입금 → 선적(반입) → 통관 → B/L(최종).
        // DHL 은 흐름도에서 제외(사용 불명확, 탭은 유지, jin 2026-07-04).
        return [
            ['key' => 'purchase',       'label' => __('vehicle.panel.flow.purchase'),       'tab' => 'purchase',  'anchor' => 'purchase-top', 'status' => $purchaseStatus,  'reason' => $purchaseReason],
            ['key' => 'deregistration', 'label' => __('vehicle.panel.flow.deregistration'), 'tab' => 'purchase',  'anchor' => 'purchase-dereg', 'status' => $deregStatus,     'reason' => $deregReason],
            ['key' => 'sale',           'label' => __('vehicle.panel.flow.sale'),           'tab' => 'sale',      'anchor' => 'sale-top', 'status' => $saleStatus,      'reason' => $saleReason],
            ['key' => 'payment',        'label' => __('vehicle.panel.flow.payment'),        'tab' => 'sale',      'anchor' => 'sale-payment', 'status' => $paymentStatus,   'reason' => $paymentReason],
            // anchor = 그 탭 안 스크롤 위치 (jin 2026-10-20 — 흐름도 칸을 누르면 그 칸의 입력 위치가 패널 맨 위로)
            ['key' => 'shipping',       'label' => __('vehicle.panel.flow.shipping'),  'tab' => 'export',    'anchor' => 'export-top',  'status' => $shippingStatus,  'reason' => $shippingReason],
            ['key' => 'clearance',      'label' => __('vehicle.panel.flow.clearance'), 'tab' => 'export',    'anchor' => 'export-decl', 'status' => $clearanceStatus, 'reason' => $clearanceReason],
            ['key' => 'bl',             'label' => __('vehicle.panel.flow.bl'),        'tab' => 'bl',        'anchor' => 'bl-top', 'status' => $blStatus,        'reason' => $blReason],
        ];
    }

    // 미입금 게이트 상태 — 선적·통관·B/L 탭 배너 공유. export 채널만, 그 외/미편집 null.
    #[Computed]
    public function exportGateStatus(): ?array
    {
        if (! $this->editingId) {
            return null;
        }
        $v = Vehicle::with('unpaidExportOverrides')->find($this->editingId);
        if (! $v || $v->sales_channel !== 'export') {
            return null;
        }
        $ratio = $v->unpaid_ratio;

        // 🔀 2026-10-20 — 안내 박스가 「미수율 > 0.5」로 고정 판정하던 것을 실제 저장 게이트(Vehicle::guardStageOrderForExport)와
        //   같은 기준으로: 설정 필요입금률(기본 60%) · 바이어별 재정의 · 락 OFF · 선적대기 허용 항로. 구: 입금 50~59% 차가
        //   「진입 가능」으로 보이는데 저장하면 막혔다. 🚫 조건을 새로 만들지 말고 게이트와 같은 출처를 쓴다.
        $lockOn = \App\Models\Setting::lockEnabled('shipping_entry') && ! $v->isShippingWaitRoute();
        $threshold = \App\Services\LockThresholdResolver::threshold($v->buyer, 'shipping_entry');

        return [
            'ratio' => $ratio,   // null = 환율 미입력
            'paid_pct' => $ratio === null ? null : round((1 - $ratio) * 100, 1),
            'ratio_pct' => $ratio === null ? null : round($ratio * 100, 1),
            'need_pct' => \App\Services\LockThresholdResolver::requiredPaidPct($v->buyer, 'shipping_entry'),
            'blocked' => $lockOn && $ratio !== null && $ratio > $threshold,
            'lock_on' => $lockOn,
            'entry_override' => $v->hasEntryUnpaidOverride(),
            'has_bl' => ! empty($v->bl_document),
        ];
    }

    // 당사자 축소 (jin 2026-07-09) — 판매 바이어 = 단일 소스 → 선적·통관 바이어 이어받기(라이브).
    //   바이어 바뀌면 선적 컨사이니도 리셋(consignee.buyer_id 종속 무결성).
    public function updatedBuyerIdStr(): void { $this->consignee_id_str = ''; $this->bl_consignee_id_str = ''; $this->inheritParties(); unset($this->consigneesForSale); }
    public function updatedExportBuyerIdStr(): void { $this->export_consignee_id_str = ''; unset($this->consigneesForExport); }
    public function updatedBlBuyerIdStr(): void { $this->bl_consignee_id_str = ''; unset($this->consigneesForBl); }

    /**
     * 당사자 이어받기 (jin 2026-07-09) — 바이어: 판매 → 선적·통관 / 컨사이니: 선적 → 통관.
     * 판매=바이어만·선적=컨사이니만·통관=이어받기만 정책의 단일 authoritative 전파.
     * 방향1(2026-07-08)로 export_buyer_id 는 C5 게이트 트리거가 아니므로 자유 세팅 안전.
     */
    private function inheritParties(): void
    {
        if ($this->buyer_id_str !== '') {
            $this->bl_buyer_id_str = $this->buyer_id_str;
            $this->export_buyer_id_str = $this->buyer_id_str;
        }
        $this->export_consignee_id_str = $this->bl_consignee_id_str;
        unset($this->consigneesForBl, $this->consigneesForExport);
    }

    // 판매 바이어/컨사이니 둘 다 set 된 순간, 선적(B/L) 쌍이 비어있으면 동일 값 자동 전파.
    // 이미 선적에 값이 있으면 존중(덮어쓰지 않음). 쌍 단위 판정 — buyer/consignee 한쪽만
    // 채우는 일이 없어야 종속관계(consignee.buyer_id) 무결성 유지.
    //
    // 2026-06-01 — 통관(export) 당사자 자동 전파 제거.
    //   export_buyer_id 는 C4/C5 게이트의 '통관 진입 신호'(guardStageOrderForExport 의 $hasExportInput,
    //   ManagementWorkflowChecklistTest:375 등이 명시 검증)이기도 해서, 판매 시점에 자동으로 채우면
    //   <50% 입금 차량의 판매 저장이 통째로 막히는 회귀가 발생. 통관 바이어는 실제 통관 단계에서
    //   입력(말소+50% 충족 시점) — 게이트 의도와 정합. B/L 당사자는 게이트 트리거가 아니라 전파 유지.
    public function updatedConsigneeIdStr(): void { $this->propagateSaleParty(); }
    public function updatedBlConsigneeIdStr(): void { $this->inheritParties(); }

    private function propagateSaleParty(): void
    {
        if ($this->buyer_id_str === '' || $this->consignee_id_str === '') {
            return;
        }
        if ($this->bl_buyer_id_str === '' && $this->bl_consignee_id_str === '') {
            $this->bl_buyer_id_str = $this->buyer_id_str;
            $this->bl_consignee_id_str = $this->consignee_id_str;
            unset($this->consigneesForBl);
        }
    }

    // item 8 (jin 2026-07-07) — 선적(bl) 당사자 지정 시 수출통관(export) 당사자도 동일 적용.
    //   근거: 50% 진입 우회가 선적·수출통관 통합(clearance∪shipping) → 선적탭에서 통관 당사자 채움이 도메인상 정합.
    //   ⚠️ export 가 비어있을 때만(명시 통관 당사자 보존). updated 훅은 클라 편집에서만 발화 →
    //      sale→bl 서버 전파가 bl→export 로 연쇄되지 않음(SKILLS #24 판매탭 회귀 회피).
    //   ⚠️ export_buyer_id 는 guardStageOrderForExport 의 통관 진입 신호 — <50% 미우회 차량은 저장이
    //      C5 로 차단되며 이는 의도된 게이트(선적탭에서 통관 당사자 = 통관 진입).
    private function propagateBlToExport(): void
    {
        if ($this->bl_buyer_id_str === '' || $this->bl_consignee_id_str === '') {
            return;
        }
        if ($this->export_buyer_id_str === '' && $this->export_consignee_id_str === '') {
            $this->export_buyer_id_str = $this->bl_buyer_id_str;
            $this->export_consignee_id_str = $this->bl_consignee_id_str;
            unset($this->consigneesForExport);
        }
    }

    // ── 작업2 (2026-05-27) — 차량 패널 내 바이어·컨사이니 즉석 등록 ──────────
    //   context = 'sale' | 'export' | 'bl' (어느 드롭다운에서 호출됐는지).
    //   consignee 는 해당 context 의 바이어가 선택돼 있어야 함 (buyer_id 종속).
    //   ⚠️ 저장 후 *_id_str 를 서버에서 직접 할당 → updatedXxx 훅 안 뜸 →
    //      종속 consignee 리셋·computed unset 을 saveQuickAdd 에서 수동 처리.
    private function contextBuyerId(string $context): string
    {
        return match ($context) {
            'sale'   => $this->buyer_id_str,
            'export' => $this->export_buyer_id_str,
            'bl'     => $this->bl_buyer_id_str,
            default  => '',
        };
    }

    public function openQuickAdd(string $type, string $context): void
    {
        if (! in_array($type, ['buyer', 'consignee'], true) || ! in_array($context, ['sale', 'export', 'bl'], true)) {
            return;
        }

        if ($type === 'consignee') {
            $buyerId = $this->contextBuyerId($context);
            if ($buyerId === '') {
                $this->dispatch('notify', message: __('vehicle.toast.buyer_first'), type: 'warning');

                return;
            }
            $this->quickAddBuyerName = (string) (Buyer::find($buyerId)?->name ?? '');
        }

        $this->quickAddType = $type;
        $this->quickAddContext = $context;
        $this->resetQuickAddForm();

        // 바이어 quick-add: 차량 패널의 현재 선택 영업담당자를 기본값으로 prefill (수정 가능)
        if ($type === 'buyer') {
            $this->qaSalesmanId = $this->salesman_id_str;
        }

        $this->quickAddOpen = true;
    }

    public function saveQuickAdd(): void
    {
        $this->validate([
            'qaName'       => 'required|string|max:100',
            'qaCountryId'  => 'nullable|integer|exists:countries,id',
            'qaSalesmanId' => 'nullable|integer|exists:salesmen,id',
        ]);

        $countryId = $this->qaCountryId !== '' ? (int) $this->qaCountryId : null;

        if ($this->quickAddType === 'buyer') {
            $buyer = Buyer::create([
                'name'          => $this->qaName,
                'country_id'    => $countryId,
                'salesman_id'   => $this->qaSalesmanId !== '' ? (int) $this->qaSalesmanId : null,
                'contact_name'  => $this->qaContactName ?: null,
                'contact_phone' => $this->qaContactPhone ?: null,
                'is_active'     => true,
            ]);
            $this->selectNewBuyer($this->quickAddContext, (string) $buyer->id);
            unset($this->buyers);
            $this->dispatch('notify', message: __('vehicle.toast.buyer_created'), type: 'success');
        } else {
            $buyerId = $this->contextBuyerId($this->quickAddContext);
            if ($buyerId === '') {
                $this->dispatch('notify', message: __('vehicle.toast.buyer_first'), type: 'warning');

                return;
            }
            $consignee = Consignee::create([
                'name'          => $this->qaName,
                'buyer_id'      => (int) $buyerId,
                'country_id'    => $countryId,
                'contact_name'  => $this->qaContactName ?: null,
                'contact_phone' => $this->qaContactPhone ?: null,
                'is_active'     => true,
            ]);
            $this->selectNewConsignee($this->quickAddContext, (string) $consignee->id);
            $this->dispatch('notify', message: __('vehicle.toast.consignee_created'), type: 'success');
        }

        $this->quickAddOpen = false;
        $this->resetQuickAddForm();

        // 패널 dirty 마킹 — morphdom 프로그램적 select 변경은 input/change 이벤트 안 쏨 →
        // 자동선택 후 패널이 clean 으로 보여 ESC/backdrop 닫힘 시 새 항목이 차량에 안 붙는 footgun 방지.
        $this->dispatch('panel-mark-dirty');
    }

    private function selectNewBuyer(string $context, string $id): void
    {
        if ($context === 'sale') {
            $this->buyer_id_str = $id;
            $this->consignee_id_str = '';
            unset($this->consigneesForSale);
        } elseif ($context === 'export') {
            $this->export_buyer_id_str = $id;
            $this->export_consignee_id_str = '';
            unset($this->consigneesForExport);
        } elseif ($context === 'bl') {
            $this->bl_buyer_id_str = $id;
            $this->bl_consignee_id_str = '';
            unset($this->consigneesForBl);
        }
    }

    private function selectNewConsignee(string $context, string $id): void
    {
        // unset 먼저 → 재렌더 시 computed 가 신규 컨사이니 포함하도록 재계산.
        if ($context === 'sale') {
            unset($this->consigneesForSale);
            $this->consignee_id_str = $id;
        } elseif ($context === 'export') {
            unset($this->consigneesForExport);
            $this->export_consignee_id_str = $id;
        } elseif ($context === 'bl') {
            unset($this->consigneesForBl);
            $this->bl_consignee_id_str = $id;
        }
    }

    public function cancelQuickAdd(): void
    {
        $this->quickAddOpen = false;
        $this->resetQuickAddForm();
    }

    private function resetQuickAddForm(): void
    {
        $this->qaName = '';
        $this->qaCountryId = '';
        $this->qaSalesmanId = '';
        $this->qaContactName = '';
        $this->qaContactPhone = '';
        $this->resetErrorBag(['qaName', 'qaCountryId', 'qaSalesmanId']);
    }

    // ── 미수 매입 게이트 (2026-07-08) ────────────────────────────────
    private function purchaseGateBuyerId(): int
    {
        return (int) ($this->buyer_id_str ?: 0);
    }

    /** 게이트 발동 대상? 신규 등록 OR 편집 중 바이어를 다른 바이어로 교체할 때만 (레거시 무바이어 편집은 미발동). */
    private function shouldCheckPurchaseGate(): bool
    {
        if ($this->purchaseGateBuyerId() <= 0) {
            return false;
        }
        if ($this->editingId === null) {
            return true;
        }
        $original = \App\Models\Vehicle::find($this->editingId);

        return $original && (int) $original->buyer_id !== $this->purchaseGateBuyerId();
    }

    /** 관리/admin 인라인 승인 → 사유 기록 후 이 저장 1회 통과. */
    public function approvePurchaseGate(): void
    {
        abort_unless(auth()->user()?->canApproveUnpaidExport(), 403);
        $this->validate([
            'purchaseGateReason' => ['required', 'string', 'min:5', 'max:500'],
        ], [], [
            'purchaseGateReason' => __('vehicle.purchase_gate.reason'),
        ]);
        $this->purchaseGateApproved = true;
        $this->showPurchaseGate = false;
        $this->save();   // 재진입 — 게이트 통과 + save() 내에서 AuditLog 기록
    }

    public function cancelPurchaseGate(): void
    {
        $this->showPurchaseGate = false;
        $this->purchaseGateReason = '';
        $this->purchaseGateApproved = false;
        $this->resetErrorBag(['purchaseGateReason']);
    }

    // C1 — 통화가 KRW로 변경되면 환율 reset (KRW 차량에 환율값 dirty 방지).
    public function updatedCurrency(): void
    {
        if ($this->currency === 'KRW') {
            $this->exchange_rate_str = '';
        }
    }

    // 큐 16 — updatedSalesChannel hook 제거 (sales_channel은 enum 'export' 단일값으로 변경 불가).

    // ── 패널 열기/닫기 ────────────────────────────────────────────
    public function openCreate(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->editingId = null;
        // 회의확장씬 #9 (2026-05-22) — 신규 차량 기타비용 기본기재 (사용자 명세).
        // 운영자가 수정 가능 (또는 0 으로 비움). 2차 정산 단계에서 [관리]/[재무] 가
        // 한 달 뒤 측정된 실제 비용으로 정정 (Phase 1-3 흐름).
        // 회사 프로파일별 기본비용 (karaba=말소 17,300·점검 80,000·주차 50,000 / 그 외=말소 24,000 만)
        //   ⚠️ 값을 여기 적어두면 낡는다 — 2026-09-02 면허·탁송 0 전환 때 실제로 낡았다. 원문은 상수를 볼 것.
        // 키를 이름으로 하나씩 읽지 말 것 — 세트에 고정비를 더해도 UI 만 안 채워진다.
        //   연동 B(PurchaseSyncController)는 루프라, 같은 차가 들어온 경로에 따라 달라진다.
        $defaultCosts = Vehicle::defaultPurchaseCosts();
        foreach ($defaultCosts as $col => $amount) {
            $this->{$col.'_str'} = number_format($amount);
        }
        $this->showPanel = true;
    }

    // ── 큐 7 확장 C7-a — 회계 민감 컬럼 silent restore ─────────────────
    // 정산/통관/관리 role은 아래 컬럼 변경 시 원값 자동 복원.
    // 입금/지급 컬럼(down_payment, deposit_down_payment, final_payments, purchase_balance_payments)은
    // 정산 role의 정상 업무라 제외.
    private const FINANCIAL_FIELD_MAP = [
        'purchase_price_str' => 'purchase_price',
        'selling_fee_str' => 'selling_fee',
        'sale_price_str' => 'sale_price',
        'tax_dc_str' => 'tax_dc',
        'commission_str' => 'commission',
        'transport_fee_str' => 'transport_fee',
        'auto_loading_str' => 'auto_loading',
        'sale_other_costs_str' => 'sale_other_costs',
        'exchange_rate_str' => 'exchange_rate',
        'export_declaration_amount_str' => 'export_declaration_amount',
        'cost_deregistration_str' => 'cost_deregistration',
        'cost_license_str' => 'cost_license',
        'cost_towing_str' => 'cost_towing',
        'cost_carry_str' => 'cost_carry',
        'cost_shoring_str' => 'cost_shoring',
        'cost_insurance_str' => 'cost_insurance',
        'cost_transfer_str' => 'cost_transfer',
        'cost_parking_str' => 'cost_parking',
        'cost_extra1_str' => 'cost_extra1',
        'cost_extra2_str' => 'cost_extra2',
        'cost_inspection_str' => 'cost_inspection',
        'cost_performance_str' => 'cost_performance',
        'cost_repair_str' => 'cost_repair',
        'cost_advertising_str' => 'cost_advertising',
        'purchase_vat_amount_str' => 'purchase_vat_amount',
    ];

    private function restoreFinancialFieldsFromOriginal(): void
    {
        $original = Vehicle::find($this->editingId);
        if (! $original) {
            return;
        }
        $restored = 0;
        // 비용 10개는 재무도 고친다(jin 2026-11-14) — 그 칸만 복원 대상에서 뺀다.
        $costEditable = auth()->user()?->canEditVehicleCostFields() ? Vehicle::DISPLAY_COST_FIELDS : [];
        foreach (self::FINANCIAL_FIELD_MAP as $formField => $dbField) {
            if (in_array($dbField, $costEditable, true)) {
                continue;
            }
            $current = (float) str_replace(',', '', (string) ($this->{$formField} ?? '0'));
            $originalValue = (float) ($original->{$dbField} ?? 0);
            if (abs($current - $originalValue) > 0.001) {
                $this->{$formField} = (string) $originalValue;
                $restored++;
            }
        }

        // 2026-05-19 풀회의 P0-1 — RRN(주민/법인등록번호) silent restore.
        // string 컬럼이라 FINANCIAL_FIELD_MAP의 float 비교 패턴 불가 → 별도 분기.
        // accessor가 자동 복호화하므로 평문 비교 가능.
        //
        // Day 5 보강 (안건 C — 말소 [everyone]) — canHandleDeregistration() 사용자는
        // 말소 처리 시 RRN 입력 필수(H10) → restore 대상에서 제외.
        if (! auth()->user()?->canHandleDeregistration()) {
            $currentRrn = (string) ($this->nice_reg_owner_rrn ?? '');
            $originalRrn = (string) ($original->nice_reg_owner_rrn ?? '');
            if ($currentRrn !== $originalRrn) {
                $this->nice_reg_owner_rrn = $originalRrn;
                $restored++;
            }
        }

        if ($restored > 0) {
            $this->dispatch(
                'notify',
                message: __('vehicle.toast.fields_restored', ['count' => $restored]),
                type: 'warning'
            );
        }
    }

    /**
     * 큐 10 H4 — paid 정산이 있는 차량의 회계 민감 컬럼 변경 차단.
     * 회계 마감된 정산의 표시값(snapshot 기반)과 vehicle 컬럼 사이 drift 방지.
     */
    /**
     * 🔒 **2차 마감된 차 — 확정된 지급 줄은 회계 재조정 뒤에만 고친다** (jin 2026-11-20 «2차 마감 뒤 돈은 회계 재조정으로만»).
     *
     * 이 패널은 판매 입금 줄·매입 지급 줄을 bulk 쿼리로 고치고 지운다(모델 잠금 훅을 안 탄다) — 그 구간에 마감 판정이 없어
     * 마감 차의 **확정 매입 지급 줄**(과 채권관리 거울이 없는 적재분 판매 입금 줄, 매입탭 계약금·매도비 칸)을 그대로 고칠 수 있었다.
     * 재무처리·채권관리 화면은 모델 훅이 막는다 — 같은 규칙을 여기에 맞춘다.
     *
     * 잠그는 것 = 모델 훅과 같다: **확정된 줄**의 금액·날짜(판매는 환율도)·삭제. 새 줄 추가·미확정 줄·비고·전시문은 그대로 된다.
     * 열리는 길 = 정산관리 마감 행의 [🔓 회계 재조정] 토큰(이 저장 한 번).
     * ⚠️ 「이번 저장이 만든 변화인가」로 가른다(§8 #65) — 아무것도 안 바꾼 저장(메모·서류)은 절대 막지 않는다. 숫자는 숫자로 비교.
     *
     * @return string|null 막아야 하면 안내 문구
     */
    private function closedVehiclePaymentRowBlock(\Closure $toDate): ?string
    {
        $v = $this->editingId ? Vehicle::find($this->editingId) : null;
        if (! $v || ! $v->hasClosedSecondarySettlement()) {
            return null;
        }
        if (\Illuminate\Support\Facades\Cache::has(Vehicle::ledgerUnlockCacheKey($v->id))) {
            return null;   // 회계 재조정 저장
        }
        $num = fn ($s) => (float) str_replace(',', '', (string) ($s ?? ''));
        $day = fn ($s) => ($d = $toDate((string) ($s ?? ''))) ? substr($d, 0, 10) : null;
        $rowChanged = function ($p, ?array $row, bool $withRate) use ($num, $day): bool {
            if ($row === null) {
                return true;   // 지웠다
            }
            if (($row['amount'] ?? '') === '' && ($row['payment_date'] ?? '') === '') {
                return false;   // 저장 루프가 건너뛰는 빈 줄 — 아무 일도 안 일어난다
            }
            if (abs($num($row['amount'] ?? '') - (float) $p->amount) > 0.001) {
                return true;
            }
            if ($day($row['payment_date'] ?? '') !== $p->payment_date?->format('Y-m-d')) {
                return true;
            }
            if ($withRate) {
                $new = ($row['exchange_rate'] ?? '') !== '' ? $num($row['exchange_rate']) : null;
                $old = $p->exchange_rate !== null ? (float) $p->exchange_rate : null;
                if (($new === null) !== ($old === null) || ($new !== null && abs($new - $old) > 0.0001)) {
                    return true;
                }
            }

            return false;
        };

        // 매입 지급 줄 (이체 연결 줄은 원래 읽기 전용)
        $submitted = collect($this->purchaseBalancePayments)->filter(fn ($r) => ! empty($r['id']))->keyBy('id');
        foreach ($v->purchaseBalancePayments()->whereNotNull('confirmed_at')->whereNull('transfer_id')->get() as $p) {
            if ($rowChanged($p, $submitted->get($p->id), false)) {
                return __('vehicle.toast.closed_payment_rows_locked', ['what' => __('vehicle.toast.closed_what_purchase')]);
            }
        }
        // 매입탭 계약금·매도비 칸 (재무 이상만 저장된다 — save 의 동기화와 같은 비교)
        if (auth()->user()?->canConfirmFinance()) {
            foreach (['down' => $this->down_payment_str, 'selling_fee' => $this->selling_fee_payment_str] as $type => $str) {
                $sum = (float) $v->purchaseBalancePayments()->where('type', $type)->whereNotNull('confirmed_at')->whereNull('transfer_id')->sum('amount');
                if (abs($num($str) - $sum) >= 0.01) {
                    return __('vehicle.toast.closed_payment_rows_locked', ['what' => __('vehicle.toast.closed_what_purchase')]);
                }
            }
        }
        // 판매 입금 줄 — 채권관리 거울·이체 연결 줄은 원래 읽기 전용이라 뺀다(save 의 $lockedFinalIds 와 같은 목록)
        $lockedFinalIds = array_merge(
            \App\Models\ReceivableHistory::where('vehicle_id', $v->id)->whereNotNull('final_payment_id')->pluck('final_payment_id')->all(),
            FinalPayment::where('vehicle_id', $v->id)->whereNotNull('transfer_id')->pluck('id')->all(),
        );
        $rateAuto = \App\Models\Setting::paymentRateAutoActive() && $this->currency !== 'KRW';   // 자동 기록이면 확정 줄 환율은 서버가 그대로 둔다
        $submittedFp = collect($this->finalPayments)->filter(fn ($r) => ! empty($r['id']))->keyBy('id');
        foreach ($v->finalPayments()->whereNotNull('confirmed_at')->whereNotIn('id', $lockedFinalIds)->get() as $p) {
            if ($rowChanged($p, $submittedFp->get($p->id), ! $rateAuto)) {
                return __('vehicle.toast.closed_payment_rows_locked', ['what' => __('vehicle.toast.closed_what_sale')]);
            }
        }

        return null;
    }

    private function guardFinancialDriftAfterPaid(): void
    {
        $existing = Vehicle::find($this->editingId);
        if (! $existing) {
            return;
        }
        $hasPaid = $existing->settlements()->where('settlement_status', 'paid')->exists();
        if (! $hasPaid) {
            return;
        }

        /*
         * 🔓 **회계 재조정 토큰이 있으면 통과** (jin 2026-09-17).
         *
         * 이 가드는 2026-05(큐 10 H4)에 만든 것이라 트리거가 아직 `paid` 이고, 2026-07-24 락 개편이
         * 도입한 **잠금 해제 토큰을 안 보고 있었다**. 그래서 정산 화면 [🔓 회계 재조정] 이 토큰을
         * 발급해도 **차량 패널 저장이 여기서 먼저 막혀** 기능이 한 번도 동작한 적이 없다
         * (`SettlementReadjustTest` 는 토큰 «발급»까지만 검증해서 5개월간 안 드러났다 — §8 #66).
         * 실사고 = ssancarerp 379우9212(2차 마감 뒤 운임비 기입 불가, jin 2026-09-17).
         *
         * 🚫 **트리거를 `closed` 로 바꾸지 말 것** — 모델 가드와 달리 이 가드는 `paid` 직후
         *    2차 대기(pending) 구간도 덮고 있고, 그 구간의 예외를 재무·관리·admin 으로 좁혀 둔다
         *    (회의확장씬 #8). `canEditVehicleFinancialFields()` 에는 **영업**도 들어 있어서,
         *    트리거만 바꾸면 영업이 2차 대기 중 금액을 고칠 수 있게 되어 범위가 넘친다.
         *
         * ⚠️ **여기서 토큰을 소비하지 않는다**(`Cache::has`, pull 아님) — 소비 지점은
         *    `Vehicle::guardLedgerLockOnSaving()` 한 곳이다. 여기서 당겨 쓰면 정작 모델 가드가
         *    토큰을 못 찾아 같은 저장이 그 다음 줄에서 막힌다.
         */
        if (\Illuminate\Support\Facades\Cache::has(Vehicle::ledgerUnlockCacheKey((int) $this->editingId))) {
            return;
        }

        // 회의확장씬 #8 (2026-05-22) — 2차 정산 대기 동안 [재무]/[관리]/admin 잠금 해제.
        // paid 후 한 달 뒤 측정되는 기타비용(말소·면허·탁송·보험·이전비·기타1,2) 수정 대기.
        // secondary_status='closed' 후 다시 잠금 (회계 무결성 복구).
        //   2026-11-14 — 업무관리자도 포함(재무 이상). 판정 = User::canCorrectSecondaryCosts.
        if (auth()->user()?->canCorrectSecondaryCosts()) {
            $hasSecondaryPending = $existing->settlements()
                ->where('settlement_status', 'paid')
                ->where('secondary_status', 'pending')
                ->exists();
            if ($hasSecondaryPending) {
                return;   // 2차 정산 대기 동안 수정 허용 (회의확장씬 #8)
            }
        }

        $changed = [];
        foreach (self::FINANCIAL_FIELD_MAP as $formField => $dbField) {
            $newVal = (float) str_replace(',', '', (string) ($this->{$formField} ?? '0'));
            $oldVal = (float) ($existing->{$dbField} ?? 0);
            if (abs($newVal - $oldVal) > 0.001) {
                $changed[] = $dbField;
            }
        }
        if (! empty($changed)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'purchase_price_str' => __('vehicle.toast.paid_locked', ['fields' => implode(', ', $changed)]),
            ]);
        }
    }

    // ── 큐 2.6 — admin 미입금 우회 승인 (per-stage append-only) ────────
    public string $overrideStage = '';
    public string $overrideReason = '';

    public function approveUnpaidOverride(): void
    {
        abort_unless(auth()->user()?->canApproveUnpaidExport(), 403, __('vehicle.toast.override_no_perm'));
        abort_unless($this->editingId, 422, __('vehicle.toast.save_first_approve'));
        $this->assertEditable(); // 동시 편집 잠금 — 타인이 잠근 차량엔 우회 승인 차단

        // attribute 라벨(단계·사유)은 validation.php attributes 전역 맵에서 해석 (양쪽 언어).
        $this->validate([
            'overrideStage' => ['required', Rule::in(['clearance', 'shipping', 'bl'])],
            'overrideReason' => ['required', 'string', 'min:20'],
        ]);

        $v = Vehicle::findOrFail($this->editingId);
        // 🪟 승인 기록은 차량 updated_at 을 바꾼다(is_override_active) — 내 저장인데 「다른 창이 먼저 저장」으로 뜨지 않게,
        //    승인 직전 지문이 폼 지문과 같았으면(그 사이 남이 안 바꿨으면) 승인 뒤 지문을 새 기준으로 삼는다(2026-11-14).
        $fingerprintBefore = $v->editFingerprint();

        \App\Models\UnpaidExportOverride::create([
            'vehicle_id' => $v->id,
            'stage' => $this->overrideStage,
            'approved_by' => auth()->id(),
            'reason' => $this->overrideReason,
            'approved_at' => now(),
            'ip_address' => request()->ip(),
            'sale_unpaid_amount_snapshot' => $v->sale_unpaid_amount_krw_cache,
        ]);

        // 중앙 감사로그 미러링 — 전용 테이블(unpaid_export_overrides)과 별개로, 관리자 감사로그 화면
        // (AuditLog 단일 소스)에도 노출되게 한다. 잠금해제(ledger_field_unlocked)와 동일 패턴.
        //   관리자가 영문 없이 읽게: column_name=논리 라벨키(config 한글), new_value=단계 한글 + 사유.
        // 🔀 2026-10-20 — 진입 우회는 통관·선적 하나(수출 진입)이고 필요입금률은 설정·바이어별이다(구: 「통관/선적 진입(50%)」 고정).
        $needPct = \App\Services\LockThresholdResolver::requiredPaidPct($v->buyer, 'shipping_entry');
        $stageLabel = match ($this->overrideStage) {
            'clearance', 'shipping' => "수출 진입({$needPct}%)",
            'bl' => 'B/L 발행(100%)',
            default => $this->overrideStage,
        };
        \App\Models\AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => Vehicle::class,
            'auditable_id' => $v->id,
            'action' => 'unpaid_override_approved',
            'column_name' => 'unpaid_override_stage',
            'new_value' => $stageLabel.' · 사유: '.$this->overrideReason,
            'ip_address' => request()->ip(),
        ]);

        if ($this->formFingerprint !== '' && $fingerprintBefore === $this->formFingerprint) {
            $this->formFingerprint = $v->editFingerprint();
        }
        $this->overrideStage = '';
        $this->overrideReason = '';

        $this->dispatch('notify', message: __('vehicle.toast.override_done'), type: 'success');
    }

    // ── 동시 편집 잠금 (2026-06-30) ──────────────────────────────────────
    private const EDIT_LOCK_TTL = 90; // 초 — 하트비트로 갱신, 자리 비우면(브라우저 닫힘 등) 자동 만료

    private function editLockKey(int $id): string
    {
        return "vehicle-edit-lock:{$id}";
    }

    /** 차량 $id 편집 잠금 획득 시도 — 타인이 보유 중이면 읽기 전용 플래그만 세움(점유 안 함). */
    private function acquireEditLock(int $id): void
    {
        $lock = \Illuminate\Support\Facades\Cache::get($this->editLockKey($id));
        if ($lock && (int) ($lock['user_id'] ?? 0) !== auth()->id()) {
            $this->editLockedByOther = true;
            $this->editLockOwnerName = (string) ($lock['name'] ?? __('vehicle.lock.someone'));

            return;
        }
        // 👁️ 뷰어(읽기 전용)는 잠금을 잡지 않는다 (2026-12-03) — 보기만 하는데 다른 사람에게 「편집 중」으로 떠서 저장을 막으면 안 된다.
        if (auth()->user()?->isViewer()) {
            $this->editLockedByOther = false;
            $this->editLockOwnerName = '';

            return;
        }
        \Illuminate\Support\Facades\Cache::put(
            $this->editLockKey($id),
            ['user_id' => auth()->id(), 'name' => (string) auth()->user()->name],
            self::EDIT_LOCK_TTL,
        );
        $this->editLockedByOther = false;
        $this->editLockOwnerName = '';
    }

    /** 내 잠금이면 해제 (다른 차량으로 이동·패널 닫기 시). 타인 잠금은 건드리지 않음. */
    private function releaseEditLock(?int $id): void
    {
        if (! $id) {
            return;
        }
        $lock = \Illuminate\Support\Facades\Cache::get($this->editLockKey($id));
        if ($lock && (int) ($lock['user_id'] ?? 0) === auth()->id()) {
            \Illuminate\Support\Facades\Cache::forget($this->editLockKey($id));
        }
    }

    /** 변경 액션 가드 — 타인이 잠근 차량이면 423 차단 (읽기전용 UI 우회·클라이언트 변조 방지). */
    private function assertEditable(?int $id = null): void
    {
        $id ??= $this->editingId;
        if (! $id) {
            return;
        }
        $lock = \Illuminate\Support\Facades\Cache::get($this->editLockKey($id));
        if ($lock && (int) ($lock['user_id'] ?? 0) !== auth()->id()) {
            abort(423, __('vehicle.lock.locked_by', ['name' => (string) ($lock['name'] ?? __('vehicle.lock.someone'))]));
        }
    }

    /**
     * 30초 자동 갱신의 **유일한 진입점** (2026-09-12).
     *
     * 예전엔 루트에 `wire:poll.30s`(갱신), 패널 안에 `wire:poll.30s="heartbeat"` 가 **따로** 있었다.
     * 둘은 같은 컴포넌트라 각각 **11,500줄 전체를 다시 그렸다** — 패널을 열어두면 30초마다 2회.
     *
     * 🚫 루트 태그의 `wire:poll` 속성을 `@if` 로 갈아끼우는 식으로 합치지 말 것 —
     *    편집 중 여부에 따라 **속성이 바뀌면** morph 후 폴링이 다시 등록된다는 보장이 없고,
     *    하트비트가 조용히 멈추면 **편집 잠금이 만료돼 남이 같은 차를 연다.**
     *    ⇒ 속성은 고정해 두고 **여기서** 갈린다.
     */
    public function tick(): void
    {
        if ($this->editingId) {
            $this->heartbeat();
        }
        // 패널이 닫혀 있으면 할 일이 없다 — 액션이 끝나면 어차피 전체가 다시 그려져 목록이 갱신된다.
    }

    /** wire:poll 하트비트 — 패널 열린 동안 내 잠금 TTL 갱신. 타인 잠금이 만료됐으면 점유로 전환. */
    public function heartbeat(): void
    {
        if (! $this->editingId) {
            return;
        }
        if ($this->editLockedByOther) {
            // 앞사람이 자리를 비워 잠금이 만료됐으면 내가 이어받아 편집 가능 전환.
            $lock = \Illuminate\Support\Facades\Cache::get($this->editLockKey($this->editingId));
            if (! $lock || (int) ($lock['user_id'] ?? 0) === auth()->id()) {
                $this->acquireEditLock($this->editingId);
                if (! $this->editLockedByOther) {
                    $this->dispatch('notify', message: __('vehicle.lock.now_editable'), type: 'success');
                }
            }

            return;
        }
        \Illuminate\Support\Facades\Cache::put(
            $this->editLockKey($this->editingId),
            ['user_id' => auth()->id(), 'name' => (string) auth()->user()->name],
            self::EDIT_LOCK_TTL,
        );
        // 🪟 다른 사용자가 저장한 것은 30초 안에 따라온다(같은 브라우저 탭은 BroadcastChannel 로 즉시).
        $this->syncWithRemote();
    }

    // ── 여러 탭 동기화 (jin 2026-10-08) ──────────────────────────────────
    //   「탭1에서 수정하고 탭2로 가도 바로 반영」. 옛 폼 저장 거부(StaleFormException)는 그대로 둔다 — 그게 진짜 가드다.
    //   여기는 그 가드가 **터지기 전에** 다른 탭이 알아채게 하는 것뿐이다.
    //   ⚠️ 조용히 다시 여는 것은 formDirty === false 일 때만 — 입력 중인 칸을 말없이 날리면 그게 고치려는 사고보다
    //      크다. 애매하면 배너. formDirty 는 모든 커밋(wire:poll 포함)에 실려 오는 wire:model 갱신으로 선다
    //      (livewire.esm.js getUpdates = diff(canonical, ephemeral) — deferred 도 다음 요청에 실린다).

    /** 목록 필터·정렬·페이지 칸 — 이게 바뀐 건 「폼을 고친 것」이 아니다(#[Url] 프로퍼티 + 정렬·컬럼). */
    private const NON_FORM_PROPS = [
        'search', 'dateType', 'dateFrom', 'dateTo', 'progressFilter', 'excludeStatuses', 'sailingFilter',
        'shipmentFilter', 'shipmentMonth', 'boardFilters', 'cancelFilter', 'kindFilter', 'taskFilter', 'freightExact',
        'vinSearch', 'action', 'salesmanId', 'ids', 'openVehicle', 'openTab', 'create', 'buyerId', 'perPage',
        'holdItemIds',   // 목록에서 홀딩하려고 체크한 품목 — 차량 폼이 아니다
        'sortColumn', 'sortDirection', 'sortExtra', 'visibleColumns', 'page', 'paginators',
        // 미입금 우회 승인 칸 — 차량 폼이 아니라 [승인 기록] 전용 입력이다(2026-11-14)
        'overrideStage', 'overrideReason',
    ];

    /** 클라이언트가 보낸 프로퍼티 갱신 — 패널이 열려 있고 폼 칸이면 dirty. */
    public function updated(string $name): void
    {
        if (! $this->editingId) {
            return;
        }
        $root = explode('.', $name, 2)[0];
        if (! in_array($root, self::NON_FORM_PROPS, true)) {
            $this->formDirty = true;
        }
    }

    /** 지문이 달라졌나 — 안 건드렸으면 조용히 다시 열고, 입력 중이면 배너(저장은 막힌다). */
    private function syncWithRemote(): void
    {
        if (! $this->editingId || $this->editLockedByOther || $this->remoteChanged) {
            return;
        }
        $current = Vehicle::query()->whereKey($this->editingId)->first()?->editFingerprint();
        if ($current === null || $this->formFingerprint === '' || $current === $this->formFingerprint) {
            return;
        }
        // 🪟 **내 저장과 겹친 점검인가** (jin 2026-11-22 «로컬에 나밖에 없는데 다른 창이 먼저 저장했다고 뜬다»).
        //    패널은 섬이라 저장 요청(섬)과 30초 tick(루트)이 **동시에** 나갈 수 있다(Livewire 는 같은 scope 끼리만 줄을 세운다).
        //    tick 은 저장 전 스냅샷(입력 중·옛 지문)을 들고 와서, 방금 한 자기 저장을 「남이 먼저 저장」으로 읽었다.
        //    이 화면(컴포넌트 id)이 방금 저장해 만든 지문이면 남의 저장이 아니다 → 저장이 끝낸 모양 그대로 맞춘다.
        $own = \Illuminate\Support\Facades\Cache::get($this->selfSaveKey());
        if (is_array($own) && (int) ($own['vehicle'] ?? 0) === (int) $this->editingId && ($own['fp'] ?? null) === $current) {
            if (! empty($own['keep'])) {
                $this->openEdit((int) $this->editingId);
            } else {
                $this->close();
            }

            return;
        }
        if ($this->formDirty) {
            $this->remoteChanged = true;
            $this->dispatch('notify', message: __('vehicle.remote.banner'), type: 'warning');

            return;
        }
        $this->openEdit($this->editingId);
        $this->dispatch('notify', message: __('vehicle.remote.reloaded'), type: 'success');
    }

    /** 이 화면(컴포넌트)이 방금 저장한 차량·지문을 잠깐 적어 두는 자리 — syncWithRemote 가 자기 저장을 가려낸다. */
    private function selfSaveKey(): string
    {
        return 'vehicle_self_save:'.$this->getId();
    }

    /** 🧩 품목 창이 저장했다 — 이 요청이 목록을 다시 그린다(할 일은 없다). */
    #[On('item-saved')]
    public function itemSavedRefresh(): void
    {
        $this->holdExists = null;
        unset($this->vehicles, $this->itemCount, $this->heldOfEditing);
    }

    /** 🧩 목록 위 「차량 N대 · 품목 M건」의 품목 수 — 지금 필터에 걸린 것(따라온 줄 포함). 품목이 없으면 0. */
    #[Computed]
    public function itemCount(): int
    {
        return (int) $this->filteredVehicleQuery()->items()->count();
    }

    /** 🧩 지금 열린 차에 묶인 품목들과 「차 · 품목 모두 다 받았나」. */
    #[Computed]
    public function heldOfEditing(): array
    {
        if (! $this->editingId) {
            return ['items' => collect(), 'all_paid' => false];
        }
        $items = Vehicle::query()->items()->where('hold_vehicle_id', $this->editingId)->with(['finalPayments', 'receivableHistories'])->orderBy('id')->get();
        if ($items->isEmpty()) {
            return ['items' => $items, 'all_paid' => false];
        }
        $car = Vehicle::with(['finalPayments', 'receivableHistories'])->find($this->editingId);

        return ['items' => $items, 'all_paid' => $car !== null && (float) $car->sale_price > 0 && $car->sale_unpaid_amount <= 0
            && $items->every(fn (Vehicle $i) => $i->sale_unpaid_amount <= 0)];
    }

    /**
     * 🧩 목록에서 체크로 묶기 (jin 2026-12-05 «차량번호를 바로 모르면 등록 뒤에 묶을 수도») — 체크한 차량 1대에 체크한 품목들을 묶는다.
     * 같은 바이어끼리만 · 둘 다 내 담당 범위 안. 품목 창의 「묶을 차량번호」와 같은 규칙이다.
     */
    public function holdSelected(): void
    {
        $user = auth()->user();
        $itemIds = array_values(array_unique(array_filter(array_map('intval', $this->holdItemIds))));
        $cars = Vehicle::query()->cars()->whereIn('id', array_values(array_filter(array_map('intval', $this->shipDocIds))) ?: [0])->get();
        if ($itemIds === []) {
            return;
        }
        if ($cars->count() !== 1) {
            $this->dispatch('notify', message: __('item.err_hold_one_car', ['count' => $cars->count()]), type: 'warning');

            return;
        }
        $car = $cars->first();
        $items = Vehicle::query()->items()->whereIn('id', $itemIds)->get();
        if (! $user->canScopeVehicle($car) || $items->contains(fn (Vehicle $i) => ! $user->canScopeVehicle($i))) {
            $this->dispatch('notify', message: __('item.err_hold_scope'), type: 'warning');

            return;
        }
        if ($items->contains(fn (Vehicle $i) => (int) $i->buyer_id !== (int) $car->buyer_id)) {
            $this->dispatch('notify', message: __('item.err_hold_buyer'), type: 'warning');

            return;
        }
        foreach ($items as $i) {
            $i->update(['hold_vehicle_id' => $car->id]);
        }
        $this->holdItemIds = [];
        $this->holdExists = null;
        unset($this->vehicles, $this->itemCount, $this->heldOfEditing);
        $this->dispatch('notify', message: __('item.hold_done', ['count' => $items->count(), 'plate' => $car->vehicle_number]));
    }

    /** 🧩 묶음 풀기 — 그 차와 품목을 둘 다 다룰 수 있는 사람만. 자동으로는 풀지 않는다(jin 12-03). */
    public function releaseHold(int $itemId): void
    {
        $user = auth()->user();
        $item = Vehicle::query()->items()->whereNotNull('hold_vehicle_id')->findOrFail($itemId);
        $car = Vehicle::query()->cars()->find($item->hold_vehicle_id);
        abort_unless($user->canScopeVehicle($item) && ($car === null || $user->canScopeVehicle($car)), 403);
        $item->update(['hold_vehicle_id' => null]);
        $this->holdExists = null;
        unset($this->vehicles, $this->itemCount, $this->heldOfEditing);
        $this->dispatch('notify', message: __('item.hold_released'));
    }

    /** 다른 탭(같은 브라우저)이 「차량에 뭔가 썼다」고 알려 왔다 — app.js BroadcastChannel → Livewire.dispatch. */
    #[On('vehicles-changed')]
    public function vehiclesChangedElsewhere(): void
    {
        $this->syncWithRemote();
        // 패널이 닫혀 있어도 이 요청이 전체를 다시 그리므로 목록은 최신이 된다.
    }

    /**
     * 🏦 은행 서류 모달이 송금인 이름을 덮어썼다(jin 2026-11-24) — 열린 패널이 그 차면 기본정보 칸·지문을 새 값으로.
     *    안 하면 패널 저장이 옛 이름으로 되돌리거나 「다른 창이 먼저 저장」으로 막힌다(자기 쓰기).
     */
    #[On('bank-remittance-done')]
    public function bankRemittanceDone(array $ids = [], ?string $name = null): void
    {
        if ($this->editingId && in_array((int) $this->editingId, array_map('intval', $ids), true)) {
            $v = Vehicle::query()->whereKey($this->editingId)->first();
            if ($v) {
                $this->remitter_name = $v->remitter_name ?? '';
                $this->formFingerprint = $v->editFingerprint();
            }
        }
    }

    /** 배너의 [최신으로 다시 열기] — 입력은 버리고 남이 저장한 값으로 다시 연다(사용자가 눌렀을 때만). */
    public function reloadFromRemote(): void
    {
        if (! $this->editingId) {
            return;
        }
        $this->openEdit($this->editingId);
        $this->dispatch('notify', message: __('vehicle.remote.reloaded'), type: 'success');
    }

    /**
     * 이번 요청이 DB 에 썼으면 다른 탭에 알린다 — 판정은 섬 렌더와 같은 DB::listen 플래그(§8 #38: 메서드마다 손으로
     * 표시하면 빠뜨린다). rendered 훅은 SupportEvents 의 dehydrate 보다 먼저 돌아 dispatch 가 실린다
     * (LivewireServiceProvider 기능 등록 순서: SupportEvents → SupportLifecycleHooks).
     */
    /**
     * 🪟 요청 시작 때의 차량 지문 (2026-11-14) — 패널 버튼(매입취소 전환·우회 승인·마감 등)이 차량에 직접 쓰면
     *    updated_at 이 바뀌는데 폼 지문은 save() 만 갱신했다. 그래서 30초 하트비트가 **자기 쓰기**를 남의 저장으로 보고
     *    다시 열거나(입력 중이면) 저장을 막았다. 요청 시작 지문이 폼 지문과 같았고 이번 요청이 썼으면, 끝난 뒤 지문을
     *    새 기준으로 삼는다(그 사이 남이 쓴 경우는 시작 지문이 이미 달라서 그대로 잡힌다).
     */
    private ?string $fingerprintAtStart = null;

    public function hydrate(): void
    {
        $this->fingerprintAtStart = ($this->editingId && $this->formFingerprint !== '' && ! $this->remoteChanged)
            ? Vehicle::query()->whereKey($this->editingId)->first()?->editFingerprint()
            : null;
    }

    public function rendered(): void
    {
        if (static::$islandWriteSeen && $this->editingId && $this->fingerprintAtStart !== null
            && $this->fingerprintAtStart === $this->formFingerprint) {
            $this->formFingerprint = Vehicle::query()->whereKey($this->editingId)->first()?->editFingerprint() ?? $this->formFingerprint;
        }
        // 🔀 2026-11-14 — 보내는 이름을 'vehicles-wrote' 로 갈랐다. 구: 'vehicles-changed' 를 보내 **이 탭의 자기 패널도**
        //    #[On('vehicles-changed')] 로 받아, 저장이 아닌 패널 버튼(매입취소 전환·우회 승인 등)의 자기 쓰기를
        //    「다른 창이 먼저 저장」으로 오인했다(지문은 save() 만 갱신). 다른 탭엔 app.js 가 'vehicles-changed' 로 넘긴다.
        if (static::$islandWriteSeen) {
            $this->dispatch('vehicles-wrote');
        }
    }

    public function openEdit(int $id): void
    {
        // 🚨 직전에 다른 차에서 받은 NICE 원본을 비운다(jin 2026-11-05) — 안 비우면 이 차를 저장할 때 그 원본이
        //    이 차 nice_raw 로 들어간다(신규 등록은 resetForm 이 비웠지만 편집 열기엔 없었다). 3사 830대가 그렇게 섞였다.
        $this->niceRaw = [];
        $v = Vehicle::with(['finalPayments', 'purchaseBalancePayments'])->findOrFail($id);
        // 🧩 품목(부품 · 기타)은 차량 창이 아니라 품목 창이 연다 — 차량 창의 탭 · 서류 · 게이트는 품목에 없다.
        if ($v->isItem()) {
            $this->dispatch('open-item-panel', id: $v->id);

            return;
        }

        // C7-b — 영업 role은 본인 담당 차량만 편집 가능.
        // 관리 role은 본인 팀(부하 영업담당) 차량만 — 목록 스코프(managerScopeSalesmanIds)와 동일 기준.
        // admin/super, 통관/재무는 우회. (claudereview B — openEdit 관리 미스코핑 보정)
        $user = auth()->user();
        if (! $user->isAdmin() && ! $user->isManager() && $user->role === '영업') {
            abort_unless($user->salesman !== null && $v->salesman_id === $user->salesman->id, 403, __('vehicle.toast.edit_own_only'));
        } elseif (! $user->isAdmin() && ! $user->isManager() && $user->role === '관리') {
            abort_unless(in_array($v->salesman_id, $user->getSubordinateSalesmanIds(), true), 403, __('vehicle.toast.edit_team_only'));
        }

        // 동시 편집 잠금 — 다른 차량을 보고 있었으면 그 잠금부터 해제, 그다음 이 차량 잠금 획득.
        if ($this->editingId && $this->editingId !== $id) {
            $this->releaseEditLock($this->editingId);
        }
        $this->acquireEditLock($id);

        // save() 신규 등록 직후 호출인지(justCreatedId == $id) 보존,
        // 다른 차량 열기 시엔 reset.
        if ($this->justCreatedId !== $id) {
            $this->justCreatedId = null;
        }
        $this->editingId = $id;
        $this->formFingerprint = $v->editFingerprint();
        $this->remoteChanged = false;
        $this->formDirty = false;

        $lockedFinalIds = \App\Models\ReceivableHistory::where('vehicle_id', $id)
            ->whereNotNull('final_payment_id')
            ->pluck('final_payment_id')
            ->toArray();

        // 큐 19-C 보강 — 자금 이체로 생성된 final_payment는 append-only (locked + transfer 메타)
        $transferLinkedPayments = FinalPayment::where('vehicle_id', $id)
            ->whereNotNull('transfer_id')
            ->with('transfer.sourceVehicle:id,vehicle_number', 'transfer.targetVehicle:id,vehicle_number')
            ->get()
            ->keyBy('id');
        $lockedFinalIds = array_unique(array_merge($lockedFinalIds, $transferLinkedPayments->keys()->all()));

        // 큐 19-E — 각 transfer에 pending void ApprovalRequest 있는지 확인 (취소 요청 중 표시용)
        $transferIds = $transferLinkedPayments->pluck('transfer_id')->unique()->filter()->all();
        $pendingVoidTransferIds = empty($transferIds) ? [] : ApprovalRequest::query()
            ->where('action_type', ApprovalRequest::TYPE_INTER_VEHICLE_TRANSFER_VOID)
            ->where('status', ApprovalRequest::STATUS_PENDING)
            ->where('target_type', InterVehicleTransfer::class)
            ->whereIn('target_id', $transferIds)
            ->pluck('target_id')
            ->all();

        $this->vehicle_number = $v->vehicle_number;
        $this->sales_channel  = $v->sales_channel;
        $this->brand      = $v->brand ?? '';
        $this->model_type = $v->model_type ?? '';
        $this->year_str      = $v->year      ? (string)$v->year      : '';
        $this->cc_str        = $v->cc        ? (string)$v->cc        : '';
        $this->weight_kg_str = $v->weight_kg ? (string)$v->weight_kg : '';
        $this->mileage_str   = $v->mileage   ? (string)$v->mileage   : '';
        $this->color = $v->color ?? '';

        // NICE 등록
        $this->nice_reg_vin          = $v->nice_reg_vin          ?? '';
        $this->nice_reg_engine_no    = $v->nice_reg_engine_no    ?? '';
        $this->nice_reg_fuel_type    = $v->nice_reg_fuel_type    ?? '';
        $this->nice_reg_use_type     = $v->nice_reg_use_type     ?? '';
        $this->nice_reg_vehicle_form = $v->nice_reg_vehicle_form ?? '';
        $this->nice_reg_first_date   = $v->nice_reg_first_date   ? $v->nice_reg_first_date->format('Y-m-d') : '';
        $this->nice_reg_date         = $v->nice_reg_date         ? $v->nice_reg_date->format('Y-m-d') : '';
        $this->nice_reg_owner_name   = $v->nice_reg_owner_name   ?? '';
        $this->nice_reg_owner_addr   = $v->nice_reg_owner_addr   ?? '';
        $this->nice_reg_owner_rrn    = $v->nice_reg_owner_rrn    ?? '';
        $this->nice_reg_max_load_str    = $v->nice_reg_max_load    ? (string)$v->nice_reg_max_load    : '';
        $this->nice_reg_passengers_str  = $v->nice_reg_passengers  ? (string)$v->nice_reg_passengers  : '';

        // NICE 제원
        $this->nice_spec_maker           = $v->nice_spec_maker           ?? '';
        $this->nice_spec_model           = $v->nice_spec_model           ?? '';
        $this->nice_spec_year            = $v->nice_spec_year            ?? '';
        $this->nice_spec_displacement_str = $v->nice_spec_displacement    ? (string)$v->nice_spec_displacement : '';
        $this->nice_spec_length_str      = $v->nice_spec_length      ? (string)$v->nice_spec_length      : '';
        $this->nice_spec_width_str       = $v->nice_spec_width       ? (string)$v->nice_spec_width       : '';
        $this->nice_spec_height_str      = $v->nice_spec_height      ? (string)$v->nice_spec_height      : '';
        $this->nice_spec_curb_weight_str = $v->nice_spec_curb_weight ? (string)$v->nice_spec_curb_weight : '';
        $this->nice_spec_fuel_efficiency = $v->nice_spec_fuel_efficiency ?? '';
        $this->nice_spec_control_no      = $v->nice_spec_control_no      ?? '';
        $this->nice_spec_form_name       = $v->nice_spec_form_name       ?? '';
        $this->nice_spec_max_power       = $v->nice_spec_max_power       ?? '';
        $this->nice_spec_cylinders_str   = $v->nice_spec_cylinders   ? (string)$v->nice_spec_cylinders   : '';
        $this->nice_inspection_start     = $v->nice_inspection_start ? $v->nice_inspection_start->format('Y-m-d') : '';
        $this->nice_inspection_end       = $v->nice_inspection_end   ? $v->nice_inspection_end->format('Y-m-d')   : '';

        // 매입
        $this->purchase_date       = $v->purchase_date ? $v->purchase_date->format('Y-m-d') : '';
        $this->salesman_id_str     = $v->salesman_id   ? (string)$v->salesman_id : '';
        $this->remitter_name       = $v->remitter_name ?? '';
        $this->remitter_id         = $v->remitter_id ?? '';   // encrypted cast 가 복호화
        $this->purchase_from       = $v->purchase_from ?? '';
        $this->purchase_registration_type = $v->purchase_registration_type ?? '';
        $this->purchase_evidence_subtype  = $v->purchase_evidence_subtype  ?? '';
        $this->is_dealer_purchase = (bool) $v->is_dealer_purchase;
        $this->deposit_purchase_state = $v->deposit_purchase_state;
        $this->is_deposit_purchase = (bool) $v->is_deposit_purchase;
        $this->is_unsecured_down = (bool) $v->is_unsecured_down;
        $this->buyer_undecided = (bool) $v->buyer_undecided;
        $this->deal_type = (string) ($v->deal_type ?? '');
        $this->has_mortgage = (bool) $v->has_mortgage;
        // 큐 20-A/C — 매입처 계좌 4컬럼 (account는 모델 decrypt accessor에서 평문)
        $this->purchase_seller_bank    = $v->purchase_seller_bank    ?? '';
        $this->purchase_seller_account = $v->purchase_seller_account ?? '';
        $this->purchase_seller_holder  = $v->purchase_seller_holder  ?? '';
        $this->purchase_bank_memo      = $v->purchase_bank_memo      ?? '';
        $this->purchase_fee_bank       = $v->purchase_fee_bank       ?? '';
        $this->purchase_fee_account    = $v->purchase_fee_account    ?? '';
        $this->purchase_fee_holder     = $v->purchase_fee_holder     ?? '';
        $this->purchase_price_str  = $v->purchase_price ? number_format($v->purchase_price) : '';
        $this->selling_fee_str     = $v->selling_fee    ? number_format($v->selling_fee)    : '';
        $this->cost_deregistration_str = $v->cost_deregistration ? number_format($v->cost_deregistration) : '';
        $this->cost_license_str    = $v->cost_license   ? number_format($v->cost_license)   : '';
        $this->cost_towing_str     = $v->cost_towing    ? number_format($v->cost_towing)    : '';
        $this->cost_carry_str      = $v->cost_carry     ? number_format($v->cost_carry)     : '';
        $this->cost_shoring_str    = $v->cost_shoring   ? number_format($v->cost_shoring)   : '';
        $this->cost_insurance_str  = $v->cost_insurance ? number_format($v->cost_insurance) : '';
        $this->cost_transfer_str   = $v->cost_transfer  ? number_format($v->cost_transfer)  : '';
        $this->cost_parking_str    = $v->cost_parking   ? number_format($v->cost_parking)   : '';
        $this->cost_extra1_str     = $v->cost_extra1    ? number_format($v->cost_extra1)    : '';
        $this->cost_extra2_str     = $v->cost_extra2    ? number_format($v->cost_extra2)    : '';
        $this->cost_inspection_str  = $v->cost_inspection  ? number_format($v->cost_inspection)  : '';
        $this->cost_performance_str = $v->cost_performance ? number_format($v->cost_performance) : '';
        $this->cost_repair_str      = $v->cost_repair      ? number_format($v->cost_repair)      : '';
        $this->cost_advertising_str = $v->cost_advertising ? number_format($v->cost_advertising) : '';
        $this->parts_amount_str     = $v->parts_amount     ? number_format($v->parts_amount)     : '';
        $this->transport_fee_usd_str = $v->transport_fee_usd ? number_format($v->transport_fee_usd) : '';
        $this->purchase_vat_amount_str = $v->purchase_vat_amount !== null ? number_format($v->purchase_vat_amount) : '';
        // 22-C-E (2026-05-20) — 2 _str = type별 confirmed PBP 합산 (down/selling_fee).
        $confirmedPbp = $v->purchaseBalancePayments->whereNotNull('confirmed_at');
        $sumPbpByType = function (string $type) use ($confirmedPbp): string {
            $sum = $confirmedPbp->where('type', $type)->sum('amount');

            return $sum > 0 ? number_format((int) $sum) : '';
        };
        $this->down_payment_str        = $sumPbpByType('down');
        $this->selling_fee_payment_str = $sumPbpByType('selling_fee');
        $this->purchase_remittance_memo = $v->purchase_remittance_memo ?? '';
        $this->registration_number = $v->registration_number ?? '';
        $this->reg_cert_number = $v->reg_cert_number ?? '';
        $this->is_deregistered = $v->is_deregistered;
        $this->cancelStatus = $v->cancel_status ?? 'none';
        $this->cancelShortfallKrw = (int) ($v->cancel_shortfall_krw ?? 0);
        $this->cancelStatusLabel = $v->cancel_status_label ?? '';
        $this->cancelFullyPaid = $v->cancel_status !== 'none' && $v->sale_unpaid_amount <= 0;
        $this->deregistration_date = $v->deregistration_date ? $v->deregistration_date->format('Y-m-d') : '';
        $this->purchaseBalancePayments = $v->purchaseBalancePayments->map(fn($p) => [
            'id' => $p->id, 'amount' => (string)$p->amount,
            // ⚠️ 이 목록엔 **계약금(down)·매도비(selling_fee) 행도 함께** 들어온다(기존 동작 — 금액칸과
            //    이중 표시된다). 잔금 전용 UI(딜러 입금완료 📨)는 type 을 보고 걸러야 한다.
            'type' => $p->type,
            'payment_date' => $p->payment_date?->format('Y-m-d') ?? '', 'note' => $p->note ?? '',
            // 큐 20-C — 분자 A안 시각화
            'confirmed_at' => $p->confirmed_at?->format('Y-m-d H:i'),
            'finance_confirmer' => $p->financeConfirmer?->name,
            // 2026-07-28 — 매입 선지급(이체) 링크 행은 append-only → 읽기전용 렌더 (판매 잔금 대칭).
            //   save 도 $lockedPurchaseIds 로 동일하게 제외한다(읽기·쓰기 목록 일치).
            'transfer_locked' => $p->transfer_id !== null,
        ])->toArray();

        // 판매
        $this->sale_date         = $v->sale_date ? $v->sale_date->format('Y-m-d') : '';
        $this->currency          = $v->currency ?? 'USD';
        $this->exchange_rate_str = $v->exchange_rate ? (string)$v->exchange_rate : '';
        $this->usd_rate_memo     = (float) $v->usd_exchange_rate > 0 ? rtrim(rtrim(number_format((float) $v->usd_exchange_rate, 4), '0'), '.') : '';
        $this->buyer_id_str      = $v->buyer_id     ? (string)$v->buyer_id     : '';
        $this->consignee_id_str  = $v->consignee_id ? (string)$v->consignee_id : '';
        $this->sale_price_str       = $v->sale_price       ? (string)$v->sale_price       : '';
        $this->tax_dc_str           = $v->tax_dc           ? (string)$v->tax_dc           : '';
        $this->commission_str       = $v->commission       ? (string)$v->commission       : '';
        $this->transport_fee_str    = $v->transport_fee    ? (string)$v->transport_fee    : '';
        $this->auto_loading_str     = $v->auto_loading     ? (string)$v->auto_loading     : '';
        $this->sale_other_costs_str = $v->sale_other_costs ? (string)$v->sale_other_costs : '';
        // 22-A-3a 사용자 정정 (2026-05-20) — 4 _str = type별 confirmed FP 합산.
        // ⚠️ 2026-07-28 — 이체 링크 행(transfer_id≠null)은 제외. 박스는 "수기 입력분"만 뜻하며,
        //    이체분은 아래 $transferSumByType 로 박스 옆에 별도 표시한다(save 의 4항목 sync 와 짝).
        $confirmedFp = $v->finalPayments->whereNotNull('confirmed_at');
        $sumByType = function (string $type) use ($confirmedFp): string {
            $sum = (float) $confirmedFp->where('type', $type)->whereNull('transfer_id')->sum('amount');

            // 🚨 2026-09-11 (jin 제보) — 여기 `(int)` 가 있었다. 외화 cents 가 통째로 날아갔다
            //    (수수료 6.46 → '6'). 단순 표시가 아니라 **편집칸에 들어가는 값**이라,
            //    깎인 값이 다음 save() 의 4항목 sync 에서 「달라졌다」로 읽혀 **DB 를 덮었다**.
            //    ⇒ 계약금·중도금·선수금1 은 읽기 전용인데도(2026-07-06 신규입력 중단) 매 저장마다
            //      재작성됐다 — 그 줄의 "props 불변이라 저장 시 no-op" 전제를 이 캐스팅이 깨고 있었다.
            //    잔금 N행(`(string) $p->amount`)과 같은 정밀도를 쓴다. 뒤 0 은 떨어뜨려 기존 정수
            //    표시('6')를 그대로 유지한다 — '6.00' 으로 바뀌면 사람이 또 손댄다.
            //    (number_format 이 항상 '.XX' 를 붙이므로 '100.00' → '100' 로 안전하게 줄어든다.)
            return $sum > 0 ? rtrim(rtrim(number_format($sum, 2, '.', ''), '0'), '.') : '';
        };
        $this->deposit_down_payment_str = $sumByType('deposit_down');
        $this->interim_payment_str = $sumByType('interim');
        $this->advance_payment1_str = $sumByType('advance_1');
        $this->fee_str               = $sumByType('fee');
        // 🔒 SKILLS §8 #65 ① 「이번 저장이 만든 변화인가」 — 불러온 값을 그대로 기억해 둔다.
        //    save() 는 이것과 폼 값이 같으면 sync 를 통째로 건너뛴다. 없으면, 패널을 열어둔 사이
        //    채권관리에서 지운 행이 폼에 남은 옛 값으로 **되살아난다**(2026-09-11 실사고).
        $this->loadedPaymentBreakdown = [
            'deposit_down' => $this->deposit_down_payment_str,
            'interim' => $this->interim_payment_str,
            'advance_1' => $this->advance_payment1_str,
            'fee' => $this->fee_str,
        ];
        // 박스 옆 보조표시용 — type별 이체(보증금 적용) 유입액. 0 이면 표시 안 함.
        //   이게 없으면 사용자가 박스에서 사라진 금액을 은행 명세와 맞추며 총액으로 다시 타이핑 →
        //   그게 정확히 링크를 파괴하던 편집이라, 이 표시는 필수(코스메틱 아님).
        $this->transferAppliedByType = $v->finalPayments
            ->whereNotNull('confirmed_at')
            ->whereNotNull('transfer_id')
            ->groupBy('type')
            ->map(fn ($rows) => (float) $rows->sum('amount'))
            ->filter(fn ($sum) => abs($sum) >= 0.01)
            ->toArray();
        // 💳 적립금 사용 칸은 1회성 (jin 2026-10-15 «100 쓰고 빈칸, 300 쓰고 FIFO 로 누적») — 누적은 「입금 외 정리」 줄과 바이어 적립금 탭에서.
        $this->savings_used_str     = '';
        $claimUsed = \App\Services\ClaimUsage::usedOn($v->id);
        $this->claim_used_str       = $claimUsed > 0 ? number_format($claimUsed, fmod($claimUsed, 1) == 0.0 ? 0 : 2) : '';
        $this->savings_deposit_str  = '';   // 입력란은 항상 빈 값 (누적은 buyerSavingsBalance computed)
        // 바이어 현금 원장 (jin 2026-09-05) — 「이 잔금이 어느 입금에서 나왔나」 **역방향 추적**.
        //   현금 탭은 「입금 → 어느 차」를 보여주지만 그 반대는 볼 데가 없었다(jin 지적).
        //   ⚠️ 행마다 조회하면 N+1 이다 — 한 번에 받아 잔금 id 로 묶는다.
        $cashByPayment = \App\Models\BuyerCashAllocation::query()
            ->with('receipt:id,received_date,note,amount,currency')
            ->whereIn('final_payment_id', $v->finalPayments->pluck('id'))
            ->orderBy('id')
            ->get()
            ->groupBy('final_payment_id');

        $this->finalPayments = $v->finalPayments->map(function ($p) use ($lockedFinalIds, $transferLinkedPayments, $pendingVoidTransferIds, $cashByPayment) {
            $row = [
                'id' => $p->id, 'amount' => (string) $p->amount,
                // 회의확장씬 #7 (2026-05-22) — 잔금 row 별 입금 시점 환율
                'exchange_rate' => $p->exchange_rate ? (string) $p->exchange_rate : '',
                'payment_date' => $p->payment_date?->format('Y-m-d') ?? '', 'note' => $p->note ?? '',
                'locked' => in_array($p->id, $lockedFinalIds),
                'transfer' => null,
                // 큐 20-C — 분자 A안 시각화: confirmed_at 유무로 row 색 분기
                'confirmed_at' => $p->confirmed_at?->format('Y-m-d H:i'),
                'finance_confirmer' => $p->financeConfirmer?->name,
                // 전시문(전신환 송금증) — 잔금 금액별 증빙 (jin 2026-07-20)
                'proof_path' => $p->proof_path,
                'proof_url' => $p->proof_path ? \App\Support\VehicleDocUrl::for($p->proof_path) : null,
                'proof_name' => $p->proof_path ? basename($p->proof_path) : null,
                // 이 잔금이 소진한 바이어 현금(입금별). 없으면 빈 배열 → 줄 자체가 안 그려진다.
                'cash' => ($cashByPayment[$p->id] ?? collect())->map(fn ($a) => [
                    'date' => $a->receipt?->received_date?->format('Y-m-d') ?? '',
                    // 🔁 이 잔금보다 **나중에** 받은 입금이 메운 줄인가 (jin 2026-09-10 제보).
                    //    먼저 받은 돈을 다른 차가 가져가면 여기로 밀린다 — 표시가 없으면
                    //    「나중 날짜 입금이 이 잔금에 쓰였다」로 보여 시간이 거꾸로 간 것처럼 읽힌다.
                    //    ⚠️ 관계를 직접 심는다 — 안 그러면 usedDate() 가 행마다 잔금을 다시 읽어 N+1.
                    'is_backfill' => $a->setRelation('finalPayment', $p)->isBackfillFor($a->receipt?->received_date),
                    // ⚠️ 두 금액을 반드시 구분해서 보여줄 것 — `amount` 는 **이 잔금이 가져간 몫**이고
                    //    `receipt_total` 이 **그 입금 전체**다. 섞어 쓰면 「850 짜리 입금」으로 읽힌다
                    //    (jin 2026-09-05 실제로 그렇게 읽었다 — 입금은 100,000 인데 850 만 보였다).
                    'amount' => (float) $a->amount,
                    'receipt_total' => (float) ($a->receipt?->amount ?? 0),
                    'currency' => $a->receipt?->currency ?? '',
                    'note' => $a->receipt?->note ?? '',
                ])->all(),
            ];
            if ($linked = $transferLinkedPayments->get($p->id)) {
                $t = $linked->transfer;
                $isExecuted = $t->status === \App\Models\InterVehicleTransfer::STATUS_EXECUTED;
                $pendingVoid = in_array($t->id, $pendingVoidTransferIds, true);
                // 큐 19-E — void 가능 조건: status=executed AND 영업/관리/admin 권한 AND pending void 없음
                $user = auth()->user();
                $canVoid = $isExecuted && ! $pendingVoid && $user && ($user->canApprove() || $user->role === '영업');
                $row['transfer'] = [
                    'id' => $t->id,
                    'amount' => (float) $t->amount,
                    'currency' => $t->currency,
                    'status' => $t->status,
                    'approval_request_id' => $t->approval_request_id,
                    'direction' => $p->amount < 0 ? 'outgoing' : 'incoming',  // 이 차량 기준 출/입
                    'counterpart_id' => $p->amount < 0 ? $t->target_vehicle_id : $t->source_vehicle_id,
                    'counterpart_number' => $p->amount < 0
                        ? $t->targetVehicle?->vehicle_number
                        : $t->sourceVehicle?->vehicle_number,
                    'can_void' => $canVoid,
                    'pending_void' => $pendingVoid,
                ];
            }

            return $row;
        })->toArray();

        // 카풀/헤이맨 계산서
        // 큐 16 — tax_invoice_*·agency_fee 로드 제거 (DB drop됨).

        // 수출통관
        $this->export_buyer_id_str       = $v->export_buyer_id       ? (string)$v->export_buyer_id       : '';
        $this->export_consignee_id_str   = $v->export_consignee_id   ? (string)$v->export_consignee_id   : '';
        $this->forwarding_company_id_str = $v->forwarding_company_id ? (string)$v->forwarding_company_id : '';
        $this->export_declaration_amount_str = $v->export_declaration_amount ? (string)$v->export_declaration_amount : '';
        $this->export_declaration_number     = $v->export_declaration_number ?? '';
        $this->shipping_date   = $v->shipping_date ? $v->shipping_date->format('Y-m-d') : '';
        $this->eta_date        = $v->eta_date      ? $v->eta_date->format('Y-m-d')      : '';
        $this->shipping_method = $v->shipping_method ?? '';
        $this->port_of_loading = $v->port_of_loading ?? '';
        $this->incoterms = $v->incoterms ?? '';
        $this->discharge_port_id_str = $v->discharge_port_id ? (string) $v->discharge_port_id : '';
        $this->is_export_cleared = $v->is_export_cleared;

        // 선적
        $this->bl_buyer_id_str     = $v->bl_buyer_id     ? (string)$v->bl_buyer_id     : '';
        $this->bl_consignee_id_str = $v->bl_consignee_id ? (string)$v->bl_consignee_id : '';
        // 수출 탭 컨사이니는 판매 바이어 기준 (jin 2026-10-20 «바이어는 판매탭에서 그대로 오는 거고, 컨사이니를 정해야 하니까»).
        //   B/L 바이어가 빈 옛 차는 컨사이니 칸이 「바이어 먼저 선택」으로 잠겨 있었다 — save 의 inheritParties() 가 넣는 값과 같다.
        if ($this->bl_buyer_id_str === '' && $this->buyer_id_str !== '') {
            $this->bl_buyer_id_str = $this->buyer_id_str;
        }
        $this->bl_number           = $v->bl_number           ?? '';
        $this->container_number    = $v->container_number    ?? '';
        $this->bl_loading_location = $v->bl_loading_location ?? '';
        $this->vessel_name         = $v->vessel_name         ?? '';
        $this->bl_type             = $v->bl_type             ?? '';
        $this->bl_issue_date       = $v->bl_issue_date ? $v->bl_issue_date->format('Y-m-d') : '';
        $this->document_deadline_date = $v->document_deadline_date ? $v->document_deadline_date->format('Y-m-d') : '';

        // DHL
        $this->dhl_recipient_name    = $v->dhl_recipient_name    ?? '';
        $this->dhl_recipient_address = $v->dhl_recipient_address ?? '';
        $this->dhl_recipient_phone   = $v->dhl_recipient_phone   ?? '';
        $this->dhl_sender_name       = $v->dhl_sender_name       ?? '';
        $this->dhl_sender_address    = $v->dhl_sender_address    ?? '';
        $this->dhl_weight_str        = $v->dhl_weight ? (string)$v->dhl_weight : '';
        $this->dhl_dimensions        = $v->dhl_dimensions ?? '';
        $this->dhl_request           = $v->dhl_request;

        // 발송 이력 — 접수일 순. 구분은 화면에서 섹션을 가르는 데 쓰인다.
        $this->shipments = $v->shipments()
            ->orderBy('sent_date')->orderBy('id')
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'carrier' => $r->carrier,
                'tracking_no' => (string) $r->tracking_no,
                'fee' => $r->fee ? (string) $r->fee : '',
                'sent_date' => $r->sent_date?->format('Y-m-d') ?? '',
            ])->all();

        $this->memo = $v->memo ?? '';
        foreach (\App\Models\Vehicle::TAB_MEMOS as $tabKey => $col) {
            $this->tabMemos[$tabKey] = (string) ($v->{$col} ?? '');
        }

        $this->deregistration_document_path     = $v->deregistration_document     ?? '';
        $this->export_declaration_document_path = $v->export_declaration_document ?? '';
        $this->declCheck = [];
        $this->blCheck = [];
        $this->bl_document_path                 = $v->bl_document                 ?? '';
        $this->checkbill_document_path          = $v->checkbill_document          ?? '';
        $this->deregistrationDocFile = $this->exportDeclarationDocFile = $this->blDocFile = $this->checkbillFile = null;
        $this->deregistrationBuyerPhone         = $v->deregistration_notice_phone ?? '';
        $this->clearDeregistrationDoc = $this->clearExportDeclarationDoc = $this->clearBlDoc = $this->clearCheckbill = false;

        // 차량 사진 로드 (편집 패널 갤러리) — 탭별 분리: 기본정보=차량사진(category != 'shipping'), 선적=선박사진.
        $mapPhoto = fn ($p) => [
            'id'       => $p->id,
            'url'      => $p->url,
            'is_image' => $p->is_image,
            'filename' => $p->filename,
            'ext'      => $p->extension,
        ];
        $this->photoFiles = [];
        $this->photoUpload = [];
        $this->deletePhotoIds = [];
        $this->existingPhotos = $v->photos->where('category', '!=', 'shipping')->map($mapPhoto)->values()->all();

        // 전시문 staged 버퍼 초기화 (편집 진입마다)
        $this->finalPaymentProofFiles = [];
        $this->clearFinalPaymentProofs = [];

        // 선적 탭 선박 사진
        $this->shipPhotoFiles = [];
        $this->shipPhotoUpload = [];
        $this->deleteShipPhotoIds = [];
        $this->existingShipPhotos = $v->photos->where('category', 'shipping')->map($mapPhoto)->values()->all();

        $this->panelUnpaidRatio = $v->unpaid_ratio;
        // 판매 전(분모 0) 이면 null → "—" (unpaid_ratio 와 동일 게이팅)
        $saleTotal = (float) $v->sale_total_amount;
        $this->panelSaleTotal = $saleTotal > 0 ? $saleTotal : null;
        $this->panelSaleUnpaid = $saleTotal > 0 ? (float) $v->sale_unpaid_amount : null;

        // 매입탭 미지급 요약 스냅샷 (KRW). 총매입액 = 매입가 + 매도비. 미지급 = purchase_unpaid_amount(§13 단일 출처).
        $purchaseTotal = (int) ($v->purchase_price ?? 0) + (int) ($v->selling_fee ?? 0);
        if ($purchaseTotal > 0) {
            $this->panelPurchaseTotal = $purchaseTotal;
            $this->panelPurchaseUnpaid = (int) $v->purchase_unpaid_amount;
            $this->panelPurchasePaid = $purchaseTotal - $this->panelPurchaseUnpaid;
            // karaba 항목별 (구입금액/매도비) — 매도비 paid = confirmed·기일도래 PBP type='selling_fee' 합.
            $sellingFeePaid = $this->confirmedSellingFeePaid($v);
            $this->panelPurchasePriceTotal = (int) $v->purchase_price;
            $this->panelSellingFeeTotal = (int) $v->selling_fee;
            $this->panelSellingFeePaid = $sellingFeePaid;
            $this->panelPurchasePricePaid = $this->panelPurchasePaid - $sellingFeePaid;
        } else {
            $this->panelPurchaseTotal = $this->panelPurchasePaid = $this->panelPurchaseUnpaid = null;
            $this->panelPurchasePriceTotal = $this->panelPurchasePricePaid = null;
            $this->panelSellingFeeTotal = $this->panelSellingFeePaid = null;
        }

        // 큐 21 — Ledger 잠금 상태 갱신
        $this->refreshLedgerLockState($v);

        $this->showPanel = true;
    }

    public function close(): void
    {
        $this->resetValidation();
        $this->showPanel = false;
        $this->keepPanelOpen = false;
        // 동시 편집 잠금 — 내 잠금 해제 후 editingId 비움 (순서 중요: 해제는 editingId 기준).
        $this->releaseEditLock($this->editingId);
        $this->editLockedByOther = false;
        $this->editLockOwnerName = '';
        $this->editingId = null;
        $this->justCreatedId = null;
        $this->remoteChanged = false;
        $this->formDirty = false;
        $this->panelUnpaidRatio = null;
        // 큐 19-C — 자금 이체 모달도 동일 정리
        $this->resetTransferRequestForm();
        // 큐 21 — Ledger 잠금 상태 정리 (해제 모달은 정산 화면으로 이동, 2026-07-24)
        $this->isLedgerLocked = false;
        $this->hasLedgerUnlockToken = false;
        // 큐 21 후속 — 말소·수출통관 mismatch 모달 정리
        $this->showDocCheckModal = false;
        $this->userConfirmedDocCheckMismatch = false;
        // 미래 날짜 확인 모달 정리 (jin 2026-07-21)
        $this->showFutureDateModal = false;
        $this->userConfirmedFutureDates = false;
        $this->futureDates = [];
        $this->docCheckMismatches = [];
    }

    // ── 큐 21 후속 — 말소·수출통관 mismatch 감지 + 모달 (사용자 결정 2026-05-18) ────────
    private function detectDocCheckMismatches(): array
    {
        $mismatches = [];

        // 말소: is_deregistered ↔ deregistration_document
        $hasDeregDoc = ($this->deregistrationDocFile !== null)
            || ($this->deregistration_document_path !== '' && ! $this->clearDeregistrationDoc);
        if ($this->is_deregistered xor $hasDeregDoc) {
            $mismatches[] = [
                'stage' => 'deregistration',
                'label' => '말소',
                'tab' => 'purchase',
                'tab_label' => __('vehicle.panel.tab.purchase'),
                'checked' => $this->is_deregistered,
                'has_doc' => $hasDeregDoc,
            ];
        }

        // 수출통관: 통관 체크했는데 수출신고서 없음 — 한 방향만 (jin 2026-10-20 「추천대로」).
        //   🔀 구: XOR(어느 쪽이든 한쪽만이면 모달). 새 규칙(신고서 = 선적중 · 체크 = 통관완료)에서 「신고서만 있고 체크 전」은
        //   선적중~통관중의 정상 상태라, 그대로 두면 그 단계의 모든 차가 저장마다 모달에 걸린다.
        //   [수출 탭으로] 버튼은 'export' 탭으로 간다(구: 없는 탭 키 'export' 를 가리켜 눌러도 안 움직였다 — 합본으로 실재하게 됨).
        $hasExportDoc = ($this->exportDeclarationDocFile !== null)
            || ($this->export_declaration_document_path !== '' && ! $this->clearExportDeclarationDoc);
        if ($this->is_export_cleared && ! $hasExportDoc) {
            $mismatches[] = [
                'stage' => 'export_clearance',
                'label' => '통관',
                'tab' => 'export',
                'tab_label' => __('vehicle.panel.tab.export'),
                'checked' => $this->is_export_cleared,
                'has_doc' => $hasExportDoc,
            ];
        }

        return $mismatches;
    }

    public function confirmSaveWithDocMismatch(): void
    {
        $this->userConfirmedDocCheckMismatch = true;
        $this->showDocCheckModal = false;
        $this->save();
    }

    /** 미래 날짜 확인 모달 — "맞습니다, 저장" → 확인 플래그 set 후 save 재호출. */
    public function confirmSaveWithFutureDates(): void
    {
        $this->userConfirmedFutureDates = true;
        $this->showFutureDateModal = false;
        $this->save();
    }

    /** 미래 날짜 확인 모달 — "날짜 수정" → 모달 닫고 저장 보류(사용자가 날짜 고침). */
    public function dismissFutureDateModal(): void
    {
        $this->showFutureDateModal = false;
        $this->futureDates = [];
        $this->userConfirmedFutureDates = false;
    }

    public function dismissDocCheckModal(string $jumpToTab = ''): void
    {
        $this->showDocCheckModal = false;
        $this->docCheckMismatches = [];
        $this->userConfirmedDocCheckMismatch = false;
        if ($jumpToTab !== '') {
            $this->dispatch('switch-tab', tab: $jumpToTab);
        }
    }

    // ── 큐 21 — Ledger 잠금 상태 메서드 (회의록 2026-05-18) ────────────
    private function refreshLedgerLockState(?Vehicle $vehicle = null): void
    {
        $this->canUnlockLedger = false;
        if (! $this->editingId) {
            $this->isLedgerLocked = false;
            $this->hasLedgerUnlockToken = false;

            return;
        }
        $v = $vehicle ?: Vehicle::find($this->editingId);
        if (! $v) {
            $this->isLedgerLocked = false;
            $this->hasLedgerUnlockToken = false;

            return;
        }
        // 정산 락 개편 (jin 2026-07-24) — 편집 패널 락 UI도 2차 정산 마감(closed) 기준.
        //   confirmed 잔금만 있는 차량은 마감 전이라 회계필드 자유 편집(백엔드 guardLedgerLockOnSaving 과 정합).
        $this->isLedgerLocked = $v->hasClosedSecondarySettlement();
        $this->hasLedgerUnlockToken = \Illuminate\Support\Facades\Cache::has(
            Vehicle::ledgerUnlockCacheKey($v->id)
        );
        $this->canUnlockLedger = auth()->user()?->canUnlockLedger($v) ?? false;
    }

    // 정산 락 개편 (jin 2026-07-24) — Ledger 잠금 해제 UI는 정산 화면(회계 재조정)으로 이동.
    //   해제는 settlements/index openReadjustModal 에서만 시작(토큰 발급→이 패널로 딥링크).
    //   옛 openLedgerUnlockModal/submitLedgerUnlock(차량 패널 발급)은 제거 — RPC 호출 경로까지 봉인.

    private function resetTransferRequestForm(): void
    {
        $this->showTransferRequestModal = false;
        $this->transferTargetVehicleId = '';
        $this->transferAmountStr = '';
        $this->transferReason = '';
        $this->transferNotes = '';
        $this->resetErrorBag(['transferTargetVehicleId', 'transferAmountStr', 'transferReason']);
        $this->resetTransferVoidForm();
    }

    private function resetTransferVoidForm(): void
    {
        $this->showTransferVoidModal = false;
        $this->voidTransferId = null;
        $this->voidReason = '';
        $this->resetErrorBag('voidReason');
    }

    public function removeDeregistrationDoc(): void
    {
        $this->clearDeregistrationDoc = true;
        $this->deregistrationDocFile = null;
        $this->deregistration_document_path = '';
    }

    // 딜러 번호 blur 시 서버에서 하이픈 정규화 — 클라 JS(실시간 미리보기)의 morph 타이밍과
    // 무관하게 확정 포맷을 반영(jin 2026-07-10 — 저장 직후 3-3-5 잔상 방지).
    public function updatedDeregistrationBuyerPhone(): void
    {
        $this->deregistrationBuyerPhone = \App\Support\PhoneFormat::format($this->deregistrationBuyerPhone) ?? '';
        // 📵 2026-11-13 (jin) — 휴대폰 형식이 아니면 칸 아래에 바로 알린다. 저장은 막지 않는다(유선번호를 적어 둔 차가 있다).
        $this->resetErrorBag('deregistrationBuyerPhone');
        if ($this->deregistrationBuyerPhone !== '' && ! \App\Support\PhoneFormat::isMobile($this->deregistrationBuyerPhone)) {
            $this->addError('deregistrationBuyerPhone', __('vehicle.deregnotice.bad_phone'));
        }
    }

    /**
     * 📵 딜러 번호가 휴대폰 형식이 아니면 발송을 막고 경고창을 띄운다 — 세 발송 버튼(말소등록증·세금계산서·입금완료) 공통.
     * BizM 은 틀린 번호도 접수(sent)하고 나중에야 미도달로 돌려줘서, 보내는 사람은 성공으로 알고 지나간다(jin 2026-11-13).
     */
    private function dealerPhoneBlocksSend(string $phone): bool
    {
        if ($phone === '' || \App\Support\PhoneFormat::isMobile($phone)) {
            return false;
        }
        $msg = __('vehicle.deregnotice.bad_phone_send', ['phone' => $phone]);
        $this->addError('deregistrationBuyerPhone', __('vehicle.deregnotice.bad_phone'));
        $this->js('alert('.json_encode($msg, JSON_UNESCAPED_UNICODE).')');

        return true;
    }

    // 국내 바이어에게 말소등록증 전달 알림톡 발송 (수동 버튼). 만료 서명 링크(3일)를 본문에 담아 보낸다.
    // 발송 안전(fire-and-forget)은 BizmAlimtalkService 가 보장 — 여기선 결과 상태만 토스트.
    public function sendDeregistrationAlimtalk(): void
    {
        // 신규 등록(미저장) 상태에선 서명 링크를 만들 차량 id·저장된 말소증이 없어 발송 불가.
        // 블록은 등록 화면에도 노출(번호 미리 입력)하되, 발송은 최초 저장 후 재열람에서만 — 조용한 no-op 대신 안내.
        if ($this->editingId === null) {
            $this->dispatch('notify', message: __('vehicle.deregnotice.save_first'), type: 'warning');

            return;
        }
        $vehicle = \App\Models\Vehicle::find($this->editingId);
        abort_unless($vehicle && auth()->user()->canScopeVehicle($vehicle), 403);

        if (blank($vehicle->deregistration_document)) {
            $this->dispatch('notify', message: __('vehicle.deregnotice.no_doc'), type: 'error');

            return;
        }
        $phone = trim($this->deregistrationBuyerPhone);
        if ($phone === '') {
            $this->dispatch('notify', message: __('vehicle.deregnotice.no_phone'), type: 'error');

            return;
        }
        if ($this->dealerPhoneBlocksSend($phone)) {
            return;
        }

        $link = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'buyer.deregistration', now()->addDays(3), ['vehicle' => $vehicle->id],
        );

        $log = \App\Services\BizmAlimtalkService::active()->send('erp_deregistration_notice', $phone, [
            '차량번호' => $vehicle->vehicle_number,
            '링크' => $link,
        ], ['vehicle_id' => $vehicle->id, 'user_id' => auth()->id()]);

        if ($log->status === 'sent') {
            $this->dispatch('notify', message: __('vehicle.deregnotice.sent'), type: 'success');
        } else {
            $this->dispatch('notify', message: __('vehicle.deregnotice.failed', ['reason' => $log->error ?: $log->status]), type: 'error');
        }
    }

    /**
     * 국내 딜러에게 **세금계산서 발행 요청** 알림톡 (수동 버튼, jin 2026-09-11).
     *
     * 🚫 알림톡은 파일 첨부가 안 된다 — 사업자등록증은 **만료 서명 링크**로 보낸다(말소증과 같은 길).
     *    만료 7일은 **본문에도 적혀 있으므로** 여기 숫자를 바꾸면 BizM 재승인이 필요하다.
     * 📞 수신 번호는 말소등록증·입금완료와 **같은 칸**(`deregistration_notice_phone`)이다 — 세 번째 소비자.
     * 🏢 회사명·사업자번호는 기능설정에서 회사별로 받는다. 하나라도 비면 발송을 막는다 —
     *    빈 값이 그대로 나가면 딜러가 어느 회사의 요청인지 모른다.
     */
    public function sendTaxInvoiceAlimtalk(): void
    {
        // 🔓 권한을 나누지 않는다 — 그 차를 볼 수 있는 사람이면 보낸다(아래 canScopeVehicle, jin 2026-11-22 «누구나로 변경»).
        if ($this->editingId === null) {
            $this->dispatch('notify', message: __('vehicle.taxinvoice.save_first'), type: 'warning');

            return;
        }
        $vehicle = \App\Models\Vehicle::find($this->editingId);
        abort_unless($vehicle && auth()->user()->canScopeVehicle($vehicle), 403);

        // 🚨 **매입 대금을 다 치른 차만** 요청할 수 있다 (jin 2026-09-11).
        //    세금계산서는 대금을 지급한 뒤 받는 것이라, 미지급 상태로 요청하면 딜러가 먼저 발행하게 된다.
        //    ⚠️ 매입가 0 을 함께 보는 이유 — 매입가를 아직 안 넣은 차는 미지급도 0 이라 「완납」으로 읽힌다
        //       (v4 cascade 의 `매입완료` 판정이 같은 두 조건을 쓰는 것과 같은 이유).
        //    🚫 화면 입력값이 아니라 **DB 확정분**(확정 PBP 기준 accessor)을 본다 — 저장 안 한 숫자로
        //       「다 냈다」고 판단하면 거짓 요청이 나간다.
        $unpaid = (int) $vehicle->purchase_unpaid_amount;
        if ((int) $vehicle->purchase_price <= 0 || $unpaid > 0) {
            $this->dispatch('notify', message: __('vehicle.taxinvoice.not_paid', [
                'amount' => number_format(max($unpaid, 0)),
            ]), type: 'error');

            return;
        }

        $phone = trim($this->deregistrationBuyerPhone);
        if ($phone === '') {
            $this->dispatch('notify', message: __('vehicle.taxinvoice.no_phone'), type: 'error');

            return;
        }
        if ($this->dealerPhoneBlocksSend($phone)) {
            return;
        }

        $set = \App\Models\Setting::companyTemplateSet();
        $certPath = \App\Models\Setting::get('biz_cert_'.$set);
        $name = trim((string) \App\Models\Setting::get('biz_cert_name_'.$set, ''));
        $number = trim((string) \App\Models\Setting::get('biz_cert_number_'.$set, ''));

        // 셋 중 하나라도 비면 보내지 않는다 — 빈 값이 나가면 딜러가 어느 회사인지 모른다.
        if (blank($certPath) || $name === '' || $number === '') {
            $this->dispatch('notify', message: __('vehicle.taxinvoice.no_cert'), type: 'error');

            return;
        }

        $link = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'buyer.business-registration', now()->addDays(7), ['vehicle' => $vehicle->id],
        );

        $log = \App\Services\BizmAlimtalkService::active()->send('erp_tax_invoice_request', $phone, [
            '차량번호' => $vehicle->vehicle_number,
            '회사명' => $name,
            '사업자번호' => $number,
            '링크' => $link,
        ], ['vehicle_id' => $vehicle->id, 'user_id' => auth()->id()]);

        if ($log->status === 'sent') {
            $this->dispatch('notify', message: __('vehicle.taxinvoice.sent'), type: 'success');
        } else {
            $this->dispatch('notify', message: __('vehicle.taxinvoice.failed', ['reason' => $log->error ?: $log->status]), type: 'error');
        }
    }

    /**
     * 국내 딜러에게 **매입대금 입금완료** 알림톡 (수동 버튼, jin 2026-08-12).
     *
     * 🧩 계약금·매입잔금이 템플릿 하나(`erp_purchase_paid`)를 `#{구분}` 으로 공유한다.
     *
     * ⚠️ **`$kind='balance'` 는 그 행 하나만 보낸다.** 합계를 보내면 안 된다 —
     *    운영 실측 239대 중 24대가 잔금을 2~3회 분할 지급한다. 두 번째 알림에 누계를 실으면
     *    받는 분이 **"추가로 그만큼 더 들어왔다"** 로 읽는다(금액 오해 = 금전 사고).
     *    계약금은 실측 78대 전부 1건이라 합계 = 그 1건이다.
     *
     * 🔒 **확정(`confirmed_at`)된 지급만** 대상이다 — 미확정은 "줄 예정"이지 "줬다"가 아니다.
     *    화면에서도 확정 행에만 버튼이 뜨지만, 여기서 다시 확인한다(#26 — 액션은 매번 재인가).
     */
    public function sendPurchasePaidAlimtalk(string $kind, ?int $pbpId = null): void
    {
        $this->deliverPurchasePaid($kind, $pbpId, null);
    }

    /**
     * 실제 발송 — 📎 $proofRow(이체확인증이 붙은 지급 행)가 있고 v3 가 승인·입력돼 있으면 「이체확인증 보기」 버튼을 단 v3 로.
     * 없거나 v3 미승인이면 종전 v2/v1 그대로(버튼 없음) — 승인 전에도 📨 가 죽지 않는다.
     */
    private function deliverPurchasePaid(string $kind, ?int $pbpId, ?\App\Models\PurchaseBalancePayment $proofRow): void
    {
        // 💰 매도비(selling_fee)도 같은 딜러 번호로 보낸다(jin 2026-11-24 «매도비도 계약금·매입잔금 받는 번호와 같아»).
        //    승인된 본문의 「구분」이 변수라 재승인 없이 「매도비」로 나간다. 계좌는 매도비 계좌(없으면 매입처 계좌).
        abort_unless(in_array($kind, ['down', 'balance', 'selling_fee'], true), 422);
        // 🔓 딜러 수동 알림톡 3종은 권한을 나누지 않는다 — 그 차를 볼 수 있으면 보낸다(jin 2026-11-22 «누구나로 변경»).

        if ($this->editingId === null) {
            $this->dispatch('notify', message: __('vehicle.paidnotice.save_first'), type: 'warning');

            return;
        }
        $vehicle = \App\Models\Vehicle::find($this->editingId);
        abort_unless($vehicle && auth()->user()->canScopeVehicle($vehicle), 403);

        $phone = trim($this->deregistrationBuyerPhone);
        if ($this->dealerPhoneBlocksSend($phone)) {
            return;
        }

        // 금액 — 화면 draft 가 아니라 **DB 의 확정 행**에서 읽는다(저장 전 입력값을 보내면 거짓 통지).
        //   🔀 2026-11-24 — 버튼이 줄마다 달린다(계약금·매도비 줄 포함) → 줄 번호가 오면 **그 줄 금액**. 번호 없이 부르면(옛 호출)
        //      계약금·매도비는 확정 합계. 잔금은 언제나 줄 단위(나눠 보낸 잔금의 누계 오해 방지).
        if ($pbpId === null && ($kind === 'down' || $kind === 'selling_fee')) {
            $amount = (int) $vehicle->purchaseBalancePayments()
                ->where('type', $kind)->whereNotNull('confirmed_at')->sum('amount');
        } else {
            $row = $vehicle->purchaseBalancePayments()
                ->where('type', $kind)->whereNotNull('confirmed_at')->find($pbpId);
            $amount = (int) ($row->amount ?? 0);
        }

        if ($amount <= 0) {
            $this->dispatch('notify', message: __('vehicle.paidnotice.not_confirmed'), type: 'error');

            return;
        }

        // 어느 템플릿으로 나가는지 — 버튼 노출 때와 같은 판정을 여기서 다시 한다(액션은 매번 재인가).
        $code = $this->paidNoticeCode;
        if ($code === null) {
            $this->dispatch('notify', message: __('vehicle.paidnotice.disabled'), type: 'error');

            return;
        }
        // 📎 이체확인증이 붙었고 v3 가 켜져 있으면 버튼 달린 v3 로(수신 설정은 v2 와 공유 — SUCCESSOR_OF).
        $proofSkipped = false;
        if ($proofRow !== null && $code === 'erp_purchase_paid_v2' && \App\Support\AlimtalkConfig::active()->canSend('erp_purchase_paid_v3')) {
            $code = 'erp_purchase_paid_v3';
        } elseif ($proofRow !== null) {
            $proofSkipped = true;   // 파일은 지급 행에 저장됐지만 버튼 템플릿 승인 전 — 토스트로 알린다
        }
        $isV2 = in_array($code, ['erp_purchase_paid_v2', 'erp_purchase_paid_v3'], true);

        // 📵 딜러 번호가 비어 있으면 — v2/v3 는 **사내 수신자에게만** 보낸다(jin 2026-10-28 «번호 적으면 딜러+담당영업, 안 적으면
        //    담당영업만»). 본문이 「딜러와 사내 담당 임직원에게 발송되는」 이라 사내만 받아도 거짓이 아니다.
        //    옛 템플릿(v1)은 수신 대상이 «딜러» 로 못 박혀 있어 번호 없이는 종전대로 막는다.
        $dealerSkipped = $phone === '';
        if ($dealerSkipped && ! $isV2) {
            $this->dispatch('notify', message: __('vehicle.paidnotice.no_phone'), type: 'error');

            return;
        }

        // 🚨 토글만 하고 저장을 안 했으면 막는다 — 발송은 **DB 값**을 읽으므로 화면과 다른 내용이
        //    나간다. 「저당을 켜고 보냈는데 문구가 없다」 가 되면 아무도 눈치 못 챈다.
        if ($isV2 && $this->has_mortgage !== (bool) $vehicle->has_mortgage) {
            $this->dispatch('notify', message: __('vehicle.paidnotice.mortgage_unsaved'), type: 'warning');

            return;
        }

        $vars = [
            '차량번호' => $vehicle->vehicle_number,
            '구분' => __('vehicle.paidnotice.kind_'.$kind),
            '금액' => number_format($amount).'원',
            '계좌' => $kind === 'selling_fee' ? \App\Support\AccountMask::forSellingFee($vehicle) : \App\Support\AccountMask::forVehicle($vehicle),
            '입금자명' => \App\Support\AlimtalkConfig::active()->companyLabel(),
        ];

        // 저당 안내 — v2 에만 있는 변수다. 🚨 **빈 값을 보내지 않는다**(반려 위험) — 저당이 없으면
        //    「특이사항 없음」 을 채운다. 옛 템플릿으로 나가는 동안엔 이 줄 자체가 없다(아래 토스트로 알린다).
        $meta = ['vehicle_id' => $vehicle->id, 'user_id' => auth()->id()];
        if ($isV2) {
            $vars['특이사항'] = $vehicle->has_mortgage
                ? \App\Support\AlimtalkTemplates::MORTGAGE_NOTICE
                : \App\Support\AlimtalkTemplates::MORTGAGE_NONE;
        }

        // 「이체확인증 보기」 버튼 — 🚨 링크는 APP_URL 로 만든다(§8 #76). 접속 호스트로 만들면 등록 URL 과 달라 K108.
        $buttons = [];
        if ($code === 'erp_purchase_paid_v3') {
            \Illuminate\Support\Facades\URL::forceRootUrl(config('app.url'));
            \Illuminate\Support\Facades\URL::forceScheme(parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'https');   // 요청이 http 여도 등록 URL(https)과 같게
            try {
                $buttons[] = [
                    'name' => \App\Support\AlimtalkTemplates::TEMPLATES[$code]['button'][0]['name'],
                    'url' => \Illuminate\Support\Facades\URL::temporarySignedRoute(
                        'purchase.proof', now()->addDays(\App\Http\Controllers\PurchaseProofController::LINK_TTL_DAYS), ['pbp' => $proofRow->id],
                    ),
                ];
            } finally {
                \Illuminate\Support\Facades\URL::forceRootUrl(null);
                \Illuminate\Support\Facades\URL::forceScheme(null);
            }
        }

        if (! $dealerSkipped) {
            $log = \App\Services\BizmAlimtalkService::active()->send($code, $phone, $vars, $meta, $buttons);

            if ($log->status !== 'sent') {
                $this->dispatch('notify', message: __('vehicle.paidnotice.failed', ['reason' => $log->error ?: $log->status]), type: 'error');

                return;
            }
        }

        // 사내 동시 수신 (jin 2026-08-21) — **v2 에서만**. 옛 본문은 수신 대상을 «딜러» 로 못 박고
        //   있어서 사내에 보내면 그 문장이 거짓이 된다(카카오는 본문으로 수신자를 판별한다).
        //
        // 받는 사람 = ①그 차 **담당 영업**(자동) ②기능설정 → 알림톡에서 **고른 역할 전원**.
        //   ①은 «본인 차» 라 자동이고, ②는 «더 볼 사람» 을 회사가 고르는 자리다(기본 선택 0개).
        //   ⚠️ 역할 '영업' 을 켜면 담당이 아닌 영업까지 전원 받는다 — 둘은 다른 축이다.
        //
        // ⚠️ 딜러 발송이 성공한 뒤에만 보낸다 — 안 나간 통지를 «보냈구나» 로 보여주면 그게 거짓 신호다.
        // ⚠️ 번호는 **숫자만 남겨 비교**한다. 같은 사람이 `010-1111-2222` 와 `01011112222` 로
        //    들어오면 표기가 달라 중복 발송된다(딜러 = 담당영업인 1인 사업자에서 실제로 겹친다).
        // ⚠️ 영업 phone 이 비면 아무 일도 안 일어난다(「phone 비면 조용히 skip」) → 토스트로 알린다.
        $extraNotice = '';
        if ($isV2) {
            $digits = fn (?string $p): string => preg_replace('/\D/', '', (string) $p) ?? '';
            $already = $dealerSkipped ? [] : [$digits($phone)];

            // 🎯 체크가 유일한 스위치, 범위는 역할이 정한다 (jin 2026-08-24).
            //    구 코드는 담당 영업을 **코드에 박아** 자동 발송했다 — 화면에 안 보이니
            //    「영업이 왜 받지?」 를 설명할 수 없었다. 기본값 ['영업'] 이라 동작은 그대로다.
            $extras = array_keys(\App\Support\AlimtalkRecipients::scopedFor($code, [$vehicle]));

            $tried = 0;
            $ok = 0;
            foreach ($extras as $target) {
                $d = $digits($target);
                if ($d === '' || in_array($d, $already, true)) {
                    continue;
                }
                $already[] = $d;
                $tried++;
                if (\App\Services\BizmAlimtalkService::active()->send($code, $target, $vars, $meta, $buttons)->status === 'sent') {
                    $ok++;
                }
            }

            // 📵 딜러 없이 사내도 아무도 못 받았으면 **아무 데도 안 나간 것** — 성공 토스트를 띄우면 거짓 신호다.
            if ($dealerSkipped && $ok === 0) {
                $this->dispatch('notify', message: __('vehicle.paidnotice.internal_only_none'), type: 'error');

                return;
            }
            if ($dealerSkipped) {
                $extraNotice = __('vehicle.paidnotice.internal_only_sent', ['count' => $ok]);
            } elseif ($ok > 0) {
                $extraNotice = __('vehicle.paidnotice.also_sent', ['count' => $ok]);
            } elseif ($tried > 0) {
                $extraNotice = __('vehicle.paidnotice.sales_failed');
            } elseif (in_array('영업', \App\Support\AlimtalkRecipients::selectedRoles($code), true)) {
                // '영업' 을 켰는데 아무도 안 잡혔다 — 담당자 전화 없음이 가장 흔한 이유다.
                //   ⚠️ 여기서 salesman->phone 을 직접 읽지 말 것(AlimtalkScopedRoutingTest 정적 가드).
                //      그건 「체크박스 밖의 숨은 발송」 과 같은 모양이라 되살아나기 쉽다.
                $extraNotice = __('vehicle.paidnotice.sales_no_phone');
            }
        } elseif ($vehicle->has_mortgage) {
            // 저당을 켰는데 옛 템플릿으로 나갔다 — 문구가 조용히 빠지면 딜러는 저당 얘기를 못 듣는다.
            $extraNotice = __('vehicle.paidnotice.mortgage_pending');
        }

        if ($code === 'erp_purchase_paid_v3') {
            $extraNotice = trim(__('vehicle.paidnotice.proof_sent').' '.$extraNotice);
        } elseif ($proofSkipped) {
            $extraNotice = trim(__('vehicle.paidnotice.proof_pending').' '.$extraNotice);
        }

        $message = __('vehicle.paidnotice.sent', ['amount' => number_format($amount)]);
        $this->dispatch('notify', message: trim($message.' '.$extraNotice), type: 'success');
        $this->paidNotice = null;
        $this->paidProofUpload = null;
    }

    /**
     * 📨 → 모달 (jin 2026-10-23 «스크린샷을 Ctrl+V 로 붙여넣어 보내거나, 파일 첨부, 사진 없이 그냥 보내기»).
     *
     * 금액·대상 행은 **DB 확정분**에서 다시 읽는다(발송 액션과 같은 기준). 계약금은 확정된 down 행 중 마지막 행에 붙인다
     * (운영 실측 계약금은 차당 1건).
     */
    public function openPaidNotice(string $kind, ?int $pbpId = null): void
    {
        abort_unless(in_array($kind, ['down', 'balance', 'selling_fee'], true), 422);
        // 🔓 딜러 수동 알림톡 3종은 권한을 나누지 않는다 — 그 차를 볼 수 있으면 보낸다(jin 2026-11-22 «누구나로 변경»).
        if ($this->editingId === null) {
            $this->dispatch('notify', message: __('vehicle.paidnotice.save_first'), type: 'warning');

            return;
        }
        $vehicle = \App\Models\Vehicle::find($this->editingId);
        abort_unless($vehicle && auth()->user()->canScopeVehicle($vehicle), 403);

        $rows = $vehicle->purchaseBalancePayments()->where('type', $kind)->whereNotNull('confirmed_at');
        // 🔀 2026-11-24 — 계약금·매도비도 잔금처럼 줄 버튼이다(jin «잔금 행처럼»). 그 줄 금액을 보내고 이체확인증도 그 줄에.
        //    줄 번호 없이 열리면(옛 호출) 계약금·매도비는 합계 + 마지막 확정 줄.
        $perVehicle = $pbpId === null && ($kind === 'down' || $kind === 'selling_fee');
        $row = $perVehicle ? $rows->orderByDesc('id')->first() : $rows->find($pbpId);
        $amount = $perVehicle
            ? (int) $vehicle->purchaseBalancePayments()->where('type', $kind)->whereNotNull('confirmed_at')->sum('amount')
            : (int) ($row->amount ?? 0);
        if (! $row || $amount <= 0) {
            $this->dispatch('notify', message: __('vehicle.paidnotice.not_confirmed'), type: 'error');

            return;
        }

        $this->paidProofUpload = null;
        $this->resetErrorBag('paidProofUpload');
        $this->paidNotice = [
            'kind' => $kind,
            'pbp_id' => $row->id,
            'per_vehicle' => $perVehicle,   // 합계로 보내는 옛 호출인가(줄 버튼이면 false — 그 줄 금액)
            'amount' => $amount,
            'proof_name' => $row->proof_path ? basename($row->proof_path) : null,
            'proof_url' => $row->proof_path ? \App\Support\VehicleDocUrl::for($row->proof_path) : null,
        ];
    }

    public function cancelPaidNotice(): void
    {
        $this->paidNotice = null;
        $this->paidProofUpload = null;
    }

    /** 붙여넣기·파일로 올린 것을 취소(저장된 이체확인증은 그대로). */
    public function clearPaidProofUpload(): void
    {
        $this->paidProofUpload = null;
    }

    /**
     * 모달의 두 버튼 — [이체확인증과 함께 보내기] / [사진 없이 보내기].
     *
     * 함께 보내기 = 새로 붙인 파일이 있으면 그 지급 행에 저장(옛 파일 교체) → 없으면 이미 저장된 파일을 쓴다.
     * 🚨 파일 쓰기는 실패해도 예외가 안 난다(§8 #47) — `exists()` 로 확인하고, 실패면 보내지 않는다.
     */
    public function sendPaidNotice(bool $withProof): void
    {
        $n = $this->paidNotice;   // 🔓 권한을 나누지 않는다(jin 2026-11-22) — 창을 열 때 차량 범위를 재인가했다

        if ($n === null) {
            return;
        }
        $vehicle = \App\Models\Vehicle::find($this->editingId);
        abort_unless($vehicle && auth()->user()->canScopeVehicle($vehicle), 403);
        $row = $vehicle->purchaseBalancePayments()->whereNotNull('confirmed_at')->find((int) $n['pbp_id']);
        abort_unless($row !== null, 404);

        $proofRow = null;
        if ($withProof) {
            if ($this->paidProofUpload) {
                $this->validate(['paidProofUpload' => 'file|mimes:jpg,jpeg,png,gif,webp,bmp,pdf|max:10240'], [], ['paidProofUpload' => __('vehicle.paidnotice.proof')]);
                $disk = config('filesystems.vehicle_docs_disk');
                $orig = basename((string) $this->paidProofUpload->getClientOriginalName());
                // 붙여넣은 스크린샷은 이름이 「image.png」 — 날짜를 붙여 무엇인지 보이게 한다.
                if ($orig === '' || preg_match('/^image\.(png|jpe?g|gif|webp|bmp)$/i', $orig)) {
                    $orig = 'screenshot-'.now()->format('Ymd-His').'.'.strtolower($this->paidProofUpload->getClientOriginalExtension() ?: 'png');
                }
                $safe = preg_replace('/[^\p{L}\p{N}._-]+/u', '_', $orig) ?: 'proof.png';
                $path = $this->paidProofUpload->storeAs("vehicles/{$vehicle->id}/purchase-proofs/{$row->id}", $safe, $disk);
                if (! $path || ! \Illuminate\Support\Facades\Storage::disk($disk)->exists($path)) {
                    $this->dispatch('notify', message: __('vehicle.paidnotice.proof_store_failed'), type: 'error');

                    return;
                }
                $old = $row->proof_path;
                // 회계 잠금 이벤트를 안 타는 query-builder update — 판매 전시문과 같은 방식(증빙은 잠금 대상 아님).
                \App\Models\PurchaseBalancePayment::where('id', $row->id)->update(['proof_path' => $path]);
                \App\Models\AuditLog::recordChange($row, 'proof_path', $old, $path);
                if ($old && $old !== $path) {
                    \Illuminate\Support\Facades\Storage::disk($disk)->delete($old);
                }
                $row->proof_path = $path;
            }
            if (blank($row->proof_path)) {
                $this->dispatch('notify', message: __('vehicle.paidnotice.proof_missing'), type: 'warning');

                return;
            }
            $proofRow = $row;
        }

        $this->deliverPurchasePaid($n['kind'], ($n['per_vehicle'] ?? false) ? null : $row->id, $proofRow);
    }


    public function removeExportDeclarationDoc(): void
    {
        $this->clearExportDeclarationDoc = true;
        $this->exportDeclarationDocFile = null;
        $this->export_declaration_document_path = '';
        $this->declCheck = [];
    }

    public function removeBlDoc(): void
    {
        $this->clearBlDoc = true;
        $this->blCheck = [];
        $this->blDocFile = null;
        $this->bl_document_path = '';
    }

    public function removeCheckbill(): void
    {
        $this->clearCheckbill = true;
        $this->checkbillFile = null;
        $this->checkbill_document_path = '';
    }

    /**
     * 파일 선택 시 photoFiles 버퍼에 누적.
     * Livewire 는 input 재선택 시 바인딩을 교체하므로, 한 번에 여러 개 선택하거나
     * 여러 번 나눠 선택해도 모두 합쳐지도록 매 선택을 버퍼로 옮기고 input 을 비운다.
     */
    public function updatedPhotoUpload(): void
    {
        $this->validate([
            'photoUpload.*' => ['file', 'mimes:jpeg,jpg,png,gif,webp,bmp,pdf,xlsx,xls,csv,docx,doc,hwp,hwpx,pptx,ppt,txt,zip', 'max:10240'],
        ]);

        foreach ($this->photoUpload as $file) {
            if (count($this->existingPhotos) + count($this->photoFiles) >= self::MAX_PHOTOS) {
                $this->dispatch('notify', message: __('vehicle.toast.max_photos', ['max' => self::MAX_PHOTOS]), type: 'warning');
                break;
            }
            $this->photoFiles[] = $file;
        }

        $this->photoUpload = [];
    }

    /** 신규 업로드 미리보기에서 한 장 제거 (저장 전). */
    public function removeNewPhoto(int $idx): void
    {
        unset($this->photoFiles[$idx]);
        $this->photoFiles = array_values($this->photoFiles);
    }

    /** 기존 사진 한 장 삭제 staged — save 시 DB row + 디스크에서 제거. */
    public function removeExistingPhoto(int $id): void
    {
        if (! in_array($id, $this->deletePhotoIds, true)) {
            $this->deletePhotoIds[] = $id;
        }
        $this->existingPhotos = array_values(array_filter(
            $this->existingPhotos,
            fn ($p) => $p['id'] !== $id,
        ));
    }

    /** 선적 탭 선박 사진 — 파일 선택 누적(기본정보 사진과 동일 방식, 별도 버퍼·30건 한도). */
    public function updatedShipPhotoUpload(): void
    {
        $this->validate([
            'shipPhotoUpload.*' => ['file', 'mimes:jpeg,jpg,png,gif,webp,bmp,pdf,xlsx,xls,csv,docx,doc,hwp,hwpx,pptx,ppt,txt,zip', 'max:10240'],
        ]);

        foreach ($this->shipPhotoUpload as $file) {
            if (count($this->existingShipPhotos) + count($this->shipPhotoFiles) >= self::MAX_SHIP_PHOTOS) {
                $this->dispatch('notify', message: __('vehicle.toast.max_photos', ['max' => self::MAX_SHIP_PHOTOS]), type: 'warning');
                break;
            }
            $this->shipPhotoFiles[] = $file;
        }

        $this->shipPhotoUpload = [];
    }

    public function removeNewShipPhoto(int $idx): void
    {
        unset($this->shipPhotoFiles[$idx]);
        $this->shipPhotoFiles = array_values($this->shipPhotoFiles);
    }

    public function removeExistingShipPhoto(int $id): void
    {
        if (! in_array($id, $this->deleteShipPhotoIds, true)) {
            $this->deleteShipPhotoIds[] = $id;
        }
        $this->existingShipPhotos = array_values(array_filter(
            $this->existingShipPhotos,
            fn ($p) => $p['id'] !== $id,
        ));
    }

    // 버그 2 fix (2026-05-18) — 새 파일 업로드 시 clear flag reset (safety net).
    // [삭제] → 새 파일 업로드 흐름에서 clearBlDoc stale 상태로 인한 save 사이클 충돌 방지.
    public function updatedDeregistrationDocFile(): void
    {
        if ($this->deregistrationDocFile !== null) {
            $this->clearDeregistrationDoc = false;
        }
    }

    public function updatedExportDeclarationDocFile(): void
    {
        if ($this->exportDeclarationDocFile !== null) {
            $this->clearExportDeclarationDoc = false;
        }
        $this->checkExportDeclarationFile();
    }

    /**
     * 📄 필증을 고른 순간 읽는다 (jin 2026-11-24 «신고번호는 자동기입, 면장금액은 매칭만»).
     *   - 이 차 차대번호가 필증에 있으면 신고번호 칸을 채운다(다르면 바꾸고 무엇에서 바뀌었는지 보여 준다).
     *   - 면장금액은 고치지 않는다 — ERP 칸(비었으면 저장 때 자동으로 들어갈 면장 기준액)과 필증 금액이 맞는지만 보여 준다.
     *   - 차대번호가 필증에 없으면 신고번호를 넣지 않고 「다른 차의 필증」 경고(11-03 일괄 업로드 오첨부).
     *   읽지 못하는 파일(그림·엑셀·필증 아님)은 아무것도 안 한다 — 종전처럼 사람이 넣는다.
     */
    private function checkExportDeclarationFile(): void
    {
        $this->declCheck = [];
        $file = $this->exportDeclarationDocFile instanceof \Illuminate\Http\UploadedFile ? $this->exportDeclarationDocFile : null;
        $read = \App\Services\ExportDeclarationReader::fromUpload($file);
        if ($read === null) {
            return;
        }

        $typed = str_replace(',', '', trim($this->export_declaration_amount_str));
        $erpAmount = is_numeric($typed) && (float) $typed > 0 ? (float) $typed : null;
        $erpAuto = false;
        if ($erpAmount === null && $this->editingId) {
            $base = (float) (Vehicle::find($this->editingId)?->declaration_base_amount ?? 0);
            if ($base > 0) {
                $erpAmount = $base;
                $erpAuto = true;
            }
        }

        $check = \App\Services\ExportDeclarationReader::check($read, $this->nice_reg_vin, $erpAmount, $this->currency);
        $check['erp_auto'] = $erpAuto;
        $check['vin_tail'] = substr(trim($this->nice_reg_vin), -6);
        $check['number_note'] = null;

        if ($check['status'] !== 'other_vehicle') {
            $prev = trim($this->export_declaration_number);
            if ($check['number'] === null) {
                $check['number_note'] = __('vehicle.decl_check.number_many');
            } elseif ($prev === $check['number']) {
                $check['number_note'] = __('vehicle.decl_check.number_same', ['number' => $check['number']]);
            } else {
                $this->export_declaration_number = $check['number'];
                $check['number_note'] = $prev === ''
                    ? __('vehicle.decl_check.number_filled', ['number' => $check['number']])
                    : __('vehicle.decl_check.number_changed', ['from' => $prev, 'to' => $check['number']]);
            }
        }
        $this->declCheck = $check;

        [$type, $key] = match ($check['status']) {
            'match' => ['success', 'toast_match'],
            'mismatch' => ['warning', 'toast_mismatch'],
            'other_vehicle' => ['error', 'toast_other'],
            default => [null, null],
        };
        if ($type !== null) {
            $this->dispatch('notify', type: $type, message: __('vehicle.decl_check.'.$key));
        }
    }

    public function updatedBlDocFile(): void
    {
        if ($this->blDocFile !== null) {
            $this->clearBlDoc = false;
        }
        $this->checkBlFile();
    }

    /**
     * 🚢 B/L 파일을 고른 순간 번호를 읽는다 (jin 2026-11-30 «B/L 번호만 들어가면 돼»).
     *   - 번호 칸이 비어 있으면 채운다. 이미 적힌 번호는 **바꾸지 않는다** — 다르면 무엇이 다른지만 보여 준다.
     *   - 이 차 차대번호가 B/L 에 없으면 넣지 않고 「다른 차의 B/L」 경고.
     *   읽지 못하는 파일(그림 · 규칙이 없는 선사)은 아무것도 안 한다 — 종전처럼 사람이 넣는다.
     */
    private function checkBlFile(): void
    {
        $this->blCheck = [];
        $read = $this->blDocFile instanceof \Illuminate\Http\UploadedFile ? \App\Services\BlNumberReader::fromUpload($this->blDocFile) : null;
        if ($read === null) {
            return;
        }
        $check = \App\Services\BlNumberReader::check($read, $this->nice_reg_vin);
        $check['vin_tail'] = substr(trim($this->nice_reg_vin), -6);
        $prev = trim($this->bl_number);
        if ($check['status'] === 'other_vehicle') {
            $check['note'] = 'other_vehicle';
        } elseif ($check['number'] === null) {
            $check['note'] = 'many';
        } elseif ($prev === $check['number']) {
            $check['note'] = 'same';
        } elseif ($prev !== '') {
            $check['note'] = 'different';
            $check['have'] = $prev;
        } else {
            $this->bl_number = $check['number'];
            $check['note'] = 'filled';
        }
        $this->blCheck = $check;
        if ($check['note'] === 'filled') {
            $this->dispatch('notify', type: 'success', message: __('vehicle.bl_check.filled', ['number' => $check['number']]));
        } elseif ($check['note'] === 'other_vehicle') {
            $this->dispatch('notify', type: 'error', message: __('vehicle.bl_check.toast_other'));
        }
    }

    public function updatedCheckbillFile(): void
    {
        if ($this->checkbillFile !== null) {
            $this->clearCheckbill = false;
        }
    }

    private function validateVehicleForm(): void
    {
        $nonNegativeNumeric = function (string $attribute, mixed $value, \Closure $fail) {
            // 앞뒤 공백 방어 — NICE/붙여넣기로 들어온 공백-only 값은 trim 후 빈 값 취급(미입력 허용).
            // (behavior change: ' ' 가 이전엔 '숫자 아님' 에러였으나 이제 빈 칸으로 통과)
            if (is_string($value)) {
                $value = trim($value);
            }
            if ($value === '' || $value === null) {
                return;
            }
            // 큐 19-F/20-C 보강 — finalPayments.*.amount 의 경우 transfer_id 있는 row는 skip.
            // 자금 이체 페어(음수 row)는 UI에서 readonly로 노출되고 영업이 입력한 게 아님.
            if (preg_match('/^finalPayments\.(\d+)\.amount$/', $attribute, $m)) {
                $idx = (int) $m[1];
                $row = $this->finalPayments[$idx] ?? null;
                if (is_array($row) && ! empty($row['transfer'])) {
                    return;
                }
            }
            $cleaned = str_replace(',', '', (string) $value);
            if (! is_numeric($cleaned) || (float) $cleaned < 0) {
                $fail(':attribute은(는) 0 이상의 숫자여야 합니다.');
            }
        };

        $numericFields = [
            'year_str', 'cc_str', 'weight_kg_str', 'mileage_str',
            'nice_reg_max_load_str', 'nice_reg_passengers_str',
            'nice_spec_displacement_str', 'nice_spec_length_str',
            'nice_spec_width_str', 'nice_spec_height_str',
            'nice_spec_cylinders_str', 'nice_spec_curb_weight_str',
            'purchase_price_str', 'selling_fee_str',
            'cost_deregistration_str', 'cost_license_str', 'cost_towing_str',
            'cost_carry_str', 'cost_shoring_str', 'cost_insurance_str',
            'cost_transfer_str', 'cost_parking_str', 'cost_extra1_str', 'cost_extra2_str',
            'cost_inspection_str', 'cost_performance_str', 'cost_repair_str', 'cost_advertising_str', 'parts_amount_str', 'purchase_vat_amount_str',
            'down_payment_str', 'selling_fee_payment_str',
            'exchange_rate_str', 'usd_rate_memo', 'sale_price_str', 'tax_dc_str',
            'commission_str', 'transport_fee_str', 'transport_fee_usd_str', 'auto_loading_str',
            'sale_other_costs_str', 'savings_used_str', 'claim_used_str',
            // 22-A-3a 사용자 정정 — 4 _str 복귀 (재무·관리자 입력)
            'deposit_down_payment_str', 'interim_payment_str',
            'advance_payment1_str', 'fee_str',
            'export_declaration_amount_str', 'dhl_weight_str',
        ];

        $rules = [
            'vehicle_number' => [
                'required', 'string', 'max:20',
                // C6 — soft-delete된 row 제외. closure로 동적 메시지 제공 (방금 저장된 차량인지 힌트 포함).
                function (string $attribute, mixed $value, \Closure $fail) {
                    $q = \App\Models\Vehicle::where('vehicle_number', $value)->whereNull('deleted_at');
                    if ($this->editingId) {
                        $q->where('id', '!=', $this->editingId);
                    }
                    $existing = $q->first(['id', 'vehicle_number', 'created_at']);
                    if (! $existing) {
                        return;
                    }
                    $minutesAgo = (int) $existing->created_at->diffInMinutes(now());
                    $hint = $minutesAgo <= 5 ? __('vehicle.toast.dup_hint') : '';
                    $fail(__('vehicle.toast.dup_vehicle', ['value' => $value, 'id' => $existing->id, 'hint' => $hint]));
                },
            ],
            // 큐 16 — sales_channel은 enum 'export' 단일값. DB 레벨 강제 + 폼은 hidden 유지.
            'sales_channel'   => ['required', 'in:export'],
            'currency'        => ['required', 'in:USD,JPY,EUR,GBP,CNY,KRW'],
            'shipping_method' => ['nullable', 'in:RORO,CONTAINER'],

            'purchase_date'       => ['nullable', 'date'],
            'sale_date'           => ['nullable', 'date'],
            'shipping_date'       => ['nullable', 'date'],
            'eta_date'            => ['nullable', 'date'],
            'bl_issue_date'       => ['nullable', 'date'],
            'document_deadline_date' => ['nullable', 'date'],
            'nice_reg_first_date' => ['nullable', 'date'],
            'nice_reg_date'       => ['nullable', 'date'],
            'nice_inspection_start' => ['nullable', 'date'],
            'nice_inspection_end'   => ['nullable', 'date'],
            // 컬럼 길이(40/40/30)와 맞춘다 — SQLite 테스트는 길이를 안 보고 운영 MySQL 만 1406 으로 죽는다(§8 #36 형태)
            'nice_spec_control_no'  => ['nullable', 'string', 'max:40'],
            'nice_spec_form_name'   => ['nullable', 'string', 'max:40'],
            'nice_spec_max_power'   => ['nullable', 'string', 'max:30'],

            'salesman_id_str'           => [Rule::when($this->salesman_id_str !== '', ['exists:salesmen,id'])],
            'remitter_name'             => ['nullable', 'string', 'max:100'],
            'deal_type'                 => ['nullable', 'in:'.implode(',', array_keys(\App\Models\Vehicle::DEAL_TYPES))],   // B2B 파트너스 DP/FD
            'remitter_id'               => ['nullable', 'string', 'max:64'],
            'buyer_id_str'              => [Rule::when($this->buyer_id_str !== '', ['exists:buyers,id'])],
            'consignee_id_str'          => [Rule::when($this->consignee_id_str !== '', ['exists:consignees,id'])],
            'export_buyer_id_str'       => [Rule::when($this->export_buyer_id_str !== '', ['exists:buyers,id'])],
            'export_consignee_id_str'   => [Rule::when($this->export_consignee_id_str !== '', ['exists:consignees,id'])],
            'forwarding_company_id_str' => [Rule::when($this->forwarding_company_id_str !== '', ['exists:forwarding_companies,id'])],
            'bl_buyer_id_str'           => [Rule::when($this->bl_buyer_id_str !== '', ['exists:buyers,id'])],
            'bl_consignee_id_str'       => [Rule::when($this->bl_consignee_id_str !== '', ['exists:consignees,id'])],

            'deregistrationDocFile'    => ['nullable', 'file', 'mimes:'.Vehicle::DOCUMENT_MIMES, 'max:'.Vehicle::DOCUMENT_MAX_KB],
            'exportDeclarationDocFile' => ['nullable', 'file', 'mimes:'.Vehicle::DOCUMENT_MIMES, 'max:'.Vehicle::DOCUMENT_MAX_KB],
            'blDocFile'                => ['nullable', 'file', 'mimes:'.Vehicle::DOCUMENT_MIMES, 'max:'.Vehicle::DOCUMENT_MAX_KB],
            'checkbillFile'            => ['nullable', 'file', 'mimes:'.Vehicle::DOCUMENT_MIMES, 'max:'.Vehicle::DOCUMENT_MAX_KB],

            // 차량 첨부 — 사진(jpg/png/gif/webp/bmp) + 사무 파일(pdf·xlsx·xls·csv·docx·doc·hwp·hwpx·pptx·ppt·txt·zip), 건당 10MB.
            // 총 건수 제한은 아래 별도 가드. .exe / .php 같은 실행 파일은 mimes 화이트리스트로 자연 차단.
            'photoFiles.*' => ['file', 'mimes:jpeg,jpg,png,gif,webp,bmp,pdf,xlsx,xls,csv,docx,doc,hwp,hwpx,pptx,ppt,txt,zip', 'max:10240'],
            'shipPhotoFiles.*' => ['file', 'mimes:jpeg,jpg,png,gif,webp,bmp,pdf,xlsx,xls,csv,docx,doc,hwp,hwpx,pptx,ppt,txt,zip', 'max:10240'],

            // H9 — RRN(주민/법인등록번호) 형식 검증. 000000-0000000 패턴 강제.
            // 말소신청서·등록증재발급·양도증명서 PDF에 RRN 정확한 입력 필수.
            'nice_reg_owner_rrn' => ['nullable', 'string', 'regex:/^\d{6}-\d{7}$/'],

            'finalPayments.*.amount'           => [$nonNegativeNumeric],
            'finalPayments.*.payment_date'     => ['nullable', 'date'],
            'purchaseBalancePayments.*.amount' => [$nonNegativeNumeric],
            // C2 — 매입 잔금 payment_date 필수 (NULL이면 미지급 계산에서 제외되어 매입완료 오인)
            'purchaseBalancePayments.*.payment_date' => ['required', 'date'],
        ];

        foreach ($numericFields as $field) {
            $rules[$field] = [$nonNegativeNumeric];
        }

        // C1 + 2026-05-19 풀회의 안건 E — 판매 정보 입력(sale_price > 0) 시 필수 필드 강화.
        //   - 회의 명세: "판매일, 바이어, 통화, 판매가, 환율은 반드시 기입"
        //   - currency는 select 강제(default 'USD') → 별도 추가 불필요
        //   - 2026-05-20 사용자 정정: KRW는 환율 입력 불필요 (한국돈). Vehicle::saving 훅이 자동 1 normalize.
        //   - 외화만 사용자 명시 입력 강제 (C1 원형 보존).
        //   - 2026-05-26: buyer_id_str 'required' 는 이제 이 규칙의 단일 enforcement.
        //     (DB CHECK chk_sale_required 가 MySQL 8 error 3823 — FK 컬럼 CHECK 금지 —
        //      때문에 buyer_id 를 제외함. 마이그레이션 2026_05_20_000002 docblock 참조.)
        $salePrice = (float) str_replace(',', '', $this->sale_price_str ?: '0');
        if ($salePrice > 0) {
            $rules['sale_date'] = ['required', 'date'];
            $rules['buyer_id_str'] = ['required', 'exists:buyers,id'];
            if ($this->currency !== 'KRW') {
                $rules['exchange_rate_str'] = ['required', 'numeric', 'gt:0'];
            }
        }

        $attributes = [
            'vehicle_number' => __('vehicle.attr.vehicle_number'),
            'sales_channel'  => __('vehicle.attr.sales_channel'),
            'currency'       => __('vehicle.attr.currency'),
            'shipping_method' => __('vehicle.attr.shipping_method'),
            'purchase_date'  => __('vehicle.attr.purchase_date'),
            'sale_date'      => __('vehicle.attr.sale_date'),
            'shipping_date'  => __('vehicle.attr.shipping_date'),
            'eta_date'       => __('vehicle.attr.eta_date'),
            'bl_issue_date'  => __('vehicle.attr.bl_issue_date'),
            'nice_reg_first_date' => __('vehicle.attr.nice_reg_first_date'),
            'nice_reg_date'  => __('vehicle.attr.nice_reg_date'),
            'nice_inspection_start' => __('vehicle.attr.nice_inspection_start'),
            'nice_inspection_end'   => __('vehicle.attr.nice_inspection_end'),
            'nice_spec_control_no'  => __('vehicle.attr.nice_spec_control_no'),
            'nice_spec_form_name'   => __('vehicle.attr.nice_spec_form_name'),
            'nice_spec_max_power'   => __('vehicle.attr.nice_spec_max_power'),
            'salesman_id_str' => __('vehicle.attr.salesman'),
            'buyer_id_str'    => __('vehicle.attr.buyer'),
            'consignee_id_str' => __('vehicle.attr.consignee'),
            'export_buyer_id_str'     => __('vehicle.attr.export_buyer'),
            'export_consignee_id_str' => __('vehicle.attr.export_consignee'),
            'forwarding_company_id_str' => __('vehicle.attr.forwarder'),
            'bl_buyer_id_str'    => __('vehicle.attr.bl_buyer'),
            'bl_consignee_id_str' => __('vehicle.attr.bl_consignee'),
            'deregistrationDocFile'    => __('vehicle.attr.derg_doc'),
            'exportDeclarationDocFile' => __('vehicle.attr.export_decl_doc'),
            'blDocFile'                => __('vehicle.attr.bl_doc'),
            'checkbillFile'            => __('vehicle.attr.checkbill_doc'),
            'year_str' => __('vehicle.attr.year'), 'cc_str' => __('vehicle.attr.cc'),
            'weight_kg_str' => __('vehicle.attr.weight'), 'mileage_str' => __('vehicle.attr.mileage'),
            'purchase_price_str' => __('vehicle.attr.purchase_price'), 'selling_fee_str' => __('vehicle.attr.selling_fee'),
            'sale_price_str' => __('vehicle.attr.sale_price'), 'exchange_rate_str' => __('vehicle.attr.exchange_rate'),
            'export_declaration_amount_str' => __('vehicle.attr.export_decl_amount'),
            'dhl_weight_str' => __('vehicle.attr.dhl_weight'),
            'nice_reg_owner_rrn' => __('vehicle.attr.owner_rrn'),
            'purchaseBalancePayments.*.amount'       => __('vehicle.attr.purchase_balance_amount'),
            'purchaseBalancePayments.*.payment_date' => __('vehicle.attr.purchase_balance_date'),
            'finalPayments.*.amount'                 => __('vehicle.attr.final_payment_amount'),
            'finalPayments.*.payment_date'           => __('vehicle.attr.final_payment_date'),
        ];

        $messages = [
            'nice_reg_owner_rrn.regex' => __('vehicle.toast.rrn_format'),
            // 🛒 **바이어를 지우려다 막힌 사람에게 무엇을 해야 하는지 알려준다** (jin 2026-09-17).
            //    아래 판매 필수 3종 블록에 이미 친절 문구가 있는데, 그건 `$this->validate()` **뒤**라
            //    일반 규칙 메시지(「판매 바이어은(는) 필수 입력 항목입니다」)가 **먼저 떠서 가려졌다**.
            //    바이어가 산다는 걸 취소해 「바이어 미정」으로 되돌리려는 경우가 실제로 있다
            //    (실사고 ssancarerp 42너5507) — 그때 판매가를 같이 비워야 한다는 걸 화면이 말해야 한다(§8 #60).
            'buyer_id_str.required' => __('vehicle.valmsg.sale_buyer_required'),
        ];

        $this->validate($rules, $messages, $attributes);

        // 판매 필수 3종 — chk_sale_required(DB CHECK: 판매가>0 → 판매일·바이어·환율>0) 선제.
        //   신규·편집 모두. DB 위반 raw 500(SQLSTATE 노출)을 "무엇을·어느 탭에서" 친절 메시지로 대체.
        //   근거: 환율 0/빈값이면 정산 판매금원화=0 → 마이너스 정산(jin 2026-07-08 실측). KRW는 saving 훅이 1 normalize.
        $salePriceNum = (float) str_replace(',', '', $this->sale_price_str ?: '0');
        $rateNum = (float) str_replace(',', '', $this->exchange_rate_str ?: '0');
        if ($salePriceNum > 0) {
            if ($this->sale_date === '') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'sale_date' => __('vehicle.valmsg.sale_date_required'),
                ]);
            }
            if ($this->buyer_id_str === '') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'buyer_id_str' => __('vehicle.valmsg.sale_buyer_required'),
                ]);
            }
            if ($this->currency !== 'KRW' && $rateNum <= 0) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'exchange_rate_str' => __('vehicle.valmsg.exchange_rate_required'),
                ]);
            }
        }

        // 차량 첨부 총 건수 가드 — 유지될 기존(existingPhotos) + 신규(photoFiles) ≤ MAX_PHOTOS.
        if (count($this->existingPhotos) + count($this->photoFiles) > self::MAX_PHOTOS) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'photoFiles' => __('vehicle.toast.max_photos', ['max' => self::MAX_PHOTOS]),
            ]);
        }
        // 선박 사진(선적 탭)도 별도 갤러리라 자체 30건 한도.
        if (count($this->existingShipPhotos) + count($this->shipPhotoFiles) > self::MAX_SHIP_PHOTOS) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'shipPhotoFiles' => __('vehicle.toast.max_photos', ['max' => self::MAX_SHIP_PHOTOS]),
            ]);
        }
    }

    /**
     * UX #3 (2026-05-20) — 영업 저장 확인 모달 트리거.
     *
     * 영업 role: 모달 열기 → 매입+판매 필수 항목 미리보기 → [확인] 시 confirmAndSave() 호출 → save() 실행.
     * 다른 role (admin/재무/관리/통관): 모달 없이 즉시 save() (빠른 처리).
     */
    public function requestSave(string $tab = 'purchase'): void
    {
        // 회의확장씬 (2026-05-22) — 영업·관리 모달 노출. 4 탭(매입/판매/수출/B·L) 만 모달.
        // 🔀 2026-10-20 — 선적·수출통관 두 탭이 「수출」 하나로 합쳐졌다(구: 선적 탭은 모달 없이 즉시 저장).
        // 그 외(basic/dhl/docs) 즉시 save.
        // admin/super/재무/수출통관: 즉시 save (빠른 처리).
        $user = auth()->user();
        $modalTabs = ['purchase', 'sale', 'export', 'bl'];
        if ($user && in_array($user->role, ['영업', '관리'], true) && in_array($tab, $modalTabs, true)) {
            $this->activeTabForSave = $tab;
            $this->showSaveConfirmModal = true;

            return;
        }

        $this->save();
    }

    // "저장하고 계속" — 일반 저장과 동일 가드(서류불일치 확정 모달 포함) 통과.
    // keepPanelOpen 플래그를 세운 뒤 requestSave 로 위임 → 확정 모달을 거쳐도 플래그 유지 → save() 종료 시 close 대신 재로드.
    public function saveAndContinue(string $tab = 'purchase'): void
    {
        $this->keepPanelOpen = true;
        $this->requestSave($tab);
    }

    public function confirmAndSave(): void
    {
        $this->showSaveConfirmModal = false;
        $this->save();
    }

    public function closeSaveConfirmModal(): void
    {
        $this->showSaveConfirmModal = false;
        // 사용자가 모달을 취소하면 "저장하고 계속" 플래그도 해제 (다음 일반 저장에 잔존 방지).
        $this->keepPanelOpen = false;
    }

    public function save(): void
    {
        // "저장하고 계속" 플래그 캡처 후 즉시 해제 (조기 return·예외 경로에서도 잔존 안 하도록).
        $keepOpen = $this->keepPanelOpen;
        $this->keepPanelOpen = false;

        // 🪟 다른 창이 먼저 저장한 뒤 배너가 떠 있으면 여기서 막는다 — 아래 지문 가드까지 가면 입력이 통째로 사라진다.
        if ($this->remoteChanged) {
            $this->dispatch('notify', message: __('vehicle.remote.save_blocked'), type: 'error');

            return;
        }

        // C7-b 회의확장씬 (2026-05-22) — 신규 등록 권한: 영업·관리 role 또는 admin/super.
        // 사용자 헤더 명세 "[관리]가 차량등록부터 거래완료까지 모든 씬 진행" 완전 충족.
        // 수출통관·재무 role 은 신규 등록 차단 (admin/관리 가 만든 차량의 자기 영역만 편집).
        $user = auth()->user();
        if ($this->editingId === null && ! $user->isAdmin()
            && ! in_array($user->role, ['영업', '관리'], true)) {
            abort(403, __('vehicle.toast.create_perm'));
        }

        // Review.md #4 (2026-06-09) — 편집 분기 스코프 재인가.
        // openEdit 가 가드돼 있어도 editingId 를 클라이언트가 직접 주입할 수 있으므로
        // save() 에서 본인/팀 차량인지 다시 확인 (타 담당 차량 변조 IDOR 차단).
        if ($this->editingId) {
            $editingVehicle = \App\Models\Vehicle::find($this->editingId);
            abort_unless($editingVehicle && $user->canScopeVehicle($editingVehicle), 403, __('vehicle.toast.edit_own_only'));
            // 동시 편집 잠금 — 타인이 잠근 차량이면 저장 차단(읽기전용 UI 우회 방지).
            $this->assertEditable();
        }

        // 큐 14-4-4 후속 — 신규 등록 시 누락된 핵심 메타 자동 채움.
        // A) 영업 role이 본인 담당자 미지정으로 등록 → 자동으로 본인 salesman 적용.
        //    (영업 외 role/admin은 명시적 선택 필요 — 다른 영업 대신 등록할 수 있어 자동 set X)
        // B) 매입가/판매가가 입력됐는데 해당 날짜가 비면 오늘로 채움 (신규 저장 한정, jin 2026-07-07).
        //    - "해당 가격 있을 때만" — 매입가>0 → 매입일, 판매가>0 → 판매일. 가격 없으면 날짜 안 채움.
        //    - 편집·import 는 isNew 가드로 제외 → 과거행 날짜 오염·dateType 필터 왜곡 방지.
        //    - 판매일은 chk_sale_required(판매가>0 시 판매일 required) 검증 前에 채워야 통과.
        if ($this->editingId === null) {
            if ($this->salesman_id_str === '' && $user->role === '영업' && $user->salesman) {
                $this->salesman_id_str = (string) $user->salesman->id;
            }
            $purchasePrice = (float) str_replace(',', '', $this->purchase_price_str ?: '0');
            $salePrice = (float) str_replace(',', '', $this->sale_price_str ?: '0');
            if ($this->purchase_date === '' && $purchasePrice > 0) {
                $this->purchase_date = now()->format('Y-m-d');
            }
            if ($this->sale_date === '' && $salePrice > 0) {
                $this->sale_date = now()->format('Y-m-d');
            }
        }

        // ① 신규 등록 시 영업담당자·바이어 필수 (미수 게이트 전제 + 당사자 정본).
        //   import(ImportVehicles)·board(PurchaseSyncController)는 Vehicle::create 직접 호출 = save() 미경유라 자동 면제.
        //   기존(레거시) 무바이어 차량 편집은 editingId 있어 미적용 — 편집이 막히지 않음.
        //   안내: 담당자=기본정보 탭 / 바이어=판매 탭 — 어느 탭에서 지정하는지 토스트(어느 탭이든 보임)+인라인 에러.
        //   ⚠️ 예외 = 「바이어 미정(투기 매입)」 명시 체크 (jin 2026-08-09). 바이어가 정해지기 전에 사 두는
        //      경우가 실제로 있고(재고관리 「일반재고」의 정의 — SKILLS §14), 그동안 등록 자체가 막혀 있었다.
        //      🚫 바이어를 빈 채로 두는 것만으로 통과시키지 않는다 — 그러면 "실수로 빠뜨린 것"과 구분이 안 돼
        //         이 가드의 원래 목적(빠뜨림 방지)이 사라진다. 사람이 명시적으로 켜야 한다.
        //      미수 통제는 안 뚫린다 — 나중에 바이어를 넣는 순간 shouldCheckPurchaseGate 가 '교체'로 보고 발동.
        $buyerMissing = $this->buyer_id_str === '' && ! $this->buyer_undecided;
        if ($this->editingId === null && ($this->salesman_id_str === '' || $buyerMissing)) {
            $this->dispatch('notify', message: __('vehicle.valmsg.party_required'), type: 'warning');
            if ($this->salesman_id_str === '') {
                $this->addError('salesman_id_str', __('vehicle.valmsg.salesman_required'));
            }
            if ($buyerMissing) {
                $this->addError('buyer_id_str', __('vehicle.valmsg.buyer_required'));
            }

            return;
        }

        // ② 미수 매입 게이트 — 신규 등록(또는 편집 중 바이어 교체) 시 바이어 총미수율 > 임계면 차단.
        //   관리/admin 이 모달에서 사유 입력·승인하면 이 저장 1회 통과((가) — 다음 차는 또 발동). 지속 토큰 없음.
        //   🔒 락 관제 — 매입 등록 락 OFF(super 토글) 시 게이트 skip.
        if (! $this->purchaseGateApproved && \App\Models\Setting::lockEnabled('purchase_registration') && $this->shouldCheckPurchaseGate()) {
            $buyer = \App\Models\Buyer::find($this->purchaseGateBuyerId());
            $gauge = $buyer?->receivableGauge();

            // 무담보 한도 (jin 2026-08-10 확정) — 보증금을 다 쓴 뒤 쓰는 **마지막 방어선**.
            //   보증금(입금액×비율) → 무담보 순으로 차감되고, 무담보까지 0이면 **진짜 매입 락**이다.
            //   판매잔금이 들어오면 보증금이 되살아나 무담보도 원복된다.
            //
            //   ⚠️ 무담보를 설정한 바이어는 **미수율이 아니라 금액**으로 판정한다. 그래서 설정 전엔
            //      미수율로 통과하던 바이어가 설정 후 막힐 수 있다 — 보증금을 이미 초과 사용한 경우다.
            //      (실측 OSAKA MOTORS: 보증금 5,473만인데 매입 지급 7,786만.) 그게 의도다 —
            //      무담보 설정 = "이 바이어는 금액 기준으로 관리한다"는 선언이다.
            //   🔗 판정식은 `PurchaseRegistrationGate` **한 곳**에만 있다 — board 읽기 API 가 같은
            //      함수를 타야 "board 는 된다는데 ERP 는 막는다"가 안 생긴다(SKILLS §8 #44).
            $useUnsecured = $buyer?->hasUnsecuredLimit() ?? false;
            // 바이어별 락 (jin 2026-08-21) — 재정의가 있으면 그 %, 없으면 전역.
            $verdict = \App\Services\PurchaseRegistrationGate::decide(
                $gauge,
                $useUnsecured,
                \App\Services\LockThresholdResolver::threshold($buyer, 'purchase_registration'),
            );

            if ($verdict['locked']) {
                $this->purchaseGateInfo = [
                    'buyer' => $buyer->name,
                    'ratio' => round($gauge['ratio'] * 100, 1),
                    'unpaid' => $gauge['unpaid_krw'],
                    'count' => $gauge['vehicle_count'],
                    // 락 문구용 — 게이트 기준은 '선적 전 총액 × 임계'다.
                    //   ⚠️ gauge['limit_krw'] 는 2026-07-29 부터 '입금액 × 50%'(매입 가능 금액)로 의미가 바뀌었으므로
                    //   여기서 쓰면 안 된다. 락 기준선은 total 로 직접 계산한다.
                    'deposit_pct' => $gauge['deposit_pct'],
                    'limit' => (int) ($gauge['total_krw'] * $verdict['threshold']),
                    'total' => $gauge['total_krw'],
                    // 무담보 한도 모드 — 모달이 다른 문구·숫자를 보여준다.
                    'unsecured_mode' => $useUnsecured,
                    'unsecured_limit' => $gauge['unsecured_limit_krw'],
                    'unsecured_used' => $gauge['unsecured_used_krw'],
                    'base_limit' => $gauge['base_limit_krw'],
                    'total_limit' => $gauge['limit_krw'],
                    'used' => $gauge['used_krw'],
                ];
                $this->purchaseGateReason = '';
                $this->showPurchaseGate = true;

                return;   // 저장 중단 — 차단/승인 모달 표시
            }
        }

        // C7-a — 회계 민감 컬럼 (매입가·판매가·환율·면장금액·비용9개) 변경 권한.
        // 정산/통관/관리 role이 변경 시도하면 silent restore + 토스트 안내.
        if ($this->editingId && ! $user->canEditVehicleFinancialFields()) {
            $this->restoreFinancialFieldsFromOriginal();
        }

        // H4 — paid 정산이 있는 차량의 회계 민감 컬럼 변경 차단 (retroactive drift 잠금).
        // admin도 변경 불가. 회계 마감된 정산의 표시값 보호.
        if ($this->editingId) {
            $this->guardFinancialDriftAfterPaid();
        }

        $this->validateVehicleForm();

        // 당사자 축소 (jin 2026-07-09) — 저장 시 authoritative 이어받기.
        //   바이어: 판매 → 선적·통관 / 컨사이니: 선적 → 통관. 방향1로 export_buyer_id 는 게이트 트리거 아님.
        $this->inheritParties();

        // C4·C5 — UI 저장 시점에 단계 의존성 검증 (시드/raw create는 우회).
        // 임시 Vehicle 인스턴스에 현재 form 값을 채워 guardStageOrderForExport 호출.
        $previewVehicle = $this->editingId
            ? \App\Models\Vehicle::find($this->editingId)?->replicate() ?? new \App\Models\Vehicle
            : new \App\Models\Vehicle;
        $previewVehicle->sales_channel = $this->sales_channel;
        $previewVehicle->is_deregistered = $this->is_deregistered;
        $previewVehicle->deregistration_document = $this->deregistration_document_path ?: ($this->deregistrationDocFile ? 'pending' : null);
        $previewVehicle->sale_price = (float) str_replace(',', '', $this->sale_price_str ?: '0');
        // 통화·환율도 form 값으로 (jin 11-18 ssancarerp 214나4709 — 환율 0 인 차에 판매가·환율을 한 번에 넣으면
        //   게이트가 DB 의 옛 환율 0 을 봐서 「환율 미입력 외화」로 막았다. 실제 저장은 form 값이 들어간다.)
        $previewVehicle->currency = $this->currency ?: $previewVehicle->currency;
        $previewVehicle->exchange_rate = (float) str_replace(',', '', $this->exchange_rate_str ?: '0');
        $previewVehicle->export_buyer_id = $this->export_buyer_id_str !== '' ? (int) $this->export_buyer_id_str : null;
        $previewVehicle->shipping_date = $this->shipping_date ?: null;
        $previewVehicle->export_declaration_document = $this->export_declaration_document_path ?: ($this->exportDeclarationDocFile ? 'pending' : null);
        $previewVehicle->bl_loading_location = $this->bl_loading_location ?: null;
        // 당사자 축소 (jin 2026-07-09) — 선적 컨사이니 가드가 form 입력값을 보도록 반영
        //   (미반영 시 replicate()의 DB 옛값/신규 null 로 판정돼 방금 입력한 선적 컨사이니가 무시됨).
        $previewVehicle->bl_consignee_id = $this->bl_consignee_id_str !== '' ? (int) $this->bl_consignee_id_str : null;
        $previewVehicle->bl_document = $this->bl_document_path ?: ($this->blDocFile ? 'pending' : null);
        $previewVehicle->dhl_request = $this->dhl_request;
        $previewVehicle->is_export_cleared = $this->is_export_cleared;
        // sale_unpaid_amount accessor는 finalPayments/receivableHistories를 보지만, save 단계에선
        // 현재 form의 deposit/잔금 입력값으로 임시 계산. 단순화 — 미입금 잔존은 DB 저장 후 정확.
        // 여기선 ID 있는 차량의 기존 sale_unpaid 캐시를 활용해 1차 검증만.
        if ($this->editingId) {
            // replicate()는 exists=false·id=null로 만들어주는데,
            // 이 상태에서 hasUnpaidOverride() 쿼리가 빈 결과를 반환해 admin이 발급한
            // 미입금 우회 승인이 무시되던 버그. 원본 차량 식별자를 복원해서 관계 쿼리 가능하게.
            $previewVehicle->id = $this->editingId;
            $previewVehicle->exists = true;

            $existing = \App\Models\Vehicle::find($this->editingId);
            if ($existing && $existing->sale_unpaid_amount_krw_cache !== null) {
                // 기존 차량의 미입금 캐시로 C5 평가
                $previewVehicle->setRawAttributes(array_merge(
                    $previewVehicle->getAttributes(),
                    ['sale_unpaid_amount_krw_cache' => $existing->sale_unpaid_amount_krw_cache]
                ));
            }
        }
        $previewVehicle->guardStageOrderForExport();
        $previewVehicle->guardAttachmentDeps();
        // 🔀 내수 원화 전용 저장 차단은 2026-09-16 에 걷어냈다 (jin) — 먼저 내수로 묶고 통화는
        //    나중에 정리하는 게 실제 작업 순서다. 숫자는 정산 박제(`isDomesticSettlement`)가 지키고,
        //    그 사이 상태는 목록 뱃지와 아래 판매 탭 안내가 말한다. 🚫 여기에 다시 막지 말 것.

        // H10 — 말소 처리(is_deregistered=true) 시 RRN 필수.
        // 말소신청서·등록증재발급·양도증명서 PDF가 RRN 필드 사용. 빈칸 발급 차단.
        if ($this->is_deregistered && empty($this->nice_reg_owner_rrn)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'nice_reg_owner_rrn' => __('vehicle.toast.rrn_required'),
            ]);
        }

        // 큐 21 후속 — 말소·수출통관 체크↔서류 mismatch 모달 (사용자 결정 2026-05-18).
        // 모든 validation 통과 후 마지막 단계 — 한쪽만 있으면 단계 진입 안 되므로 사용자 인지 강제.
        if (! $this->userConfirmedDocCheckMismatch) {
            $mismatches = $this->detectDocCheckMismatches();
            if (! empty($mismatches)) {
                $this->docCheckMismatches = $mismatches;
                $this->showDocCheckModal = true;

                return;   // save 보류 — 모달 후 confirmSaveWithDocMismatch에서 재호출
            }
        }

        // 미래 날짜 확인 (jin 2026-07-21) — 매입일/판매일이 오늘보다 미래면 확인 모달.
        //   매입/판매 시점에 따라 금액(미수·미지급·정산) 적용 시점이 달라져 오입력(연도 오타 등) 방지.
        if (! $this->userConfirmedFutureDates) {
            $today = now()->startOfDay();
            $future = [];
            foreach (['purchase_date' => __('vehicle.field.purchase_date'), 'sale_date' => __('vehicle.field.sale_date')] as $field => $label) {
                $val = trim((string) $this->{$field});
                if ($val === '') {
                    continue;
                }
                if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $val, $m)) {
                    $val = "{$m[1]}-{$m[2]}-{$m[3]}";
                }
                try {
                    $d = \Illuminate\Support\Carbon::parse($val)->startOfDay();
                } catch (\Throwable $e) {
                    continue;   // 파싱 실패는 날짜 validation 이 처리
                }
                if ($d->gt($today)) {
                    $future[] = ['label' => $label, 'date' => $d->format('Y-m-d')];
                }
            }
            if (! empty($future)) {
                $this->futureDates = $future;
                $this->showFutureDateModal = true;

                return;   // save 보류 — 확인 모달 후 confirmSaveWithFutureDates 에서 재호출
            }
        }

        $toInt = fn(?string $v): int => (int) str_replace(',', '', $v ?? '');
        $toFloat = fn(?string $v): float => (float) str_replace(',', '', $v ?? '');
        // 8자리 숫자(YYYYMMDD)는 Y-m-d 로 정규화 — flatpickr 미포맷 raw 입력 방어(jin 2026-07-20).
        //   순수 숫자를 그대로 두면 Eloquent date 캐스트가 Unix 타임스탬프로 오인 → 1970 저장.
        $toDate = function (string $v): ?string {
            $v = trim($v);
            if ($v === '') {
                return null;
            }
            if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $v, $m)) {
                return "{$m[1]}-{$m[2]}-{$m[3]}";
            }

            return $v;
        };
        $toId = fn(string $v): ?int => $v !== '' ? (int)$v : null;

        // 보증금 매입 마커 (jin 2026-07-30) — 재무 권한(canConfirmFinance)만 변경 가능.
        //   권한 없는 사용자가 UI 우회로 값을 보내면 무시하고 DB 현재값을 그대로 쓴다
        //   (체크박스 disabled 는 편의일 뿐 — 이 알림톡은 바이어 독촉 실무 지시라 오조작 비용이 크다).
        $depositMarker = $user->canConfirmFinance()
            ? $this->is_deposit_purchase
            : (bool) (($editingVehicle ?? null)?->is_deposit_purchase ?? false);

        // 무담보 지급 표시 (jin 2026-08-10) — 매입 락 기준선을 움직이므로 [관리] 이상만.
        //   화면 disabled 는 편의일 뿐이라 저장 시점에 다시 인가한다(SKILLS §8 #26).
        $unsecuredDown = $user->canApprove()
            ? $this->is_unsecured_down
            : (bool) (($editingVehicle ?? null)?->is_unsecured_down ?? false);

        // 저당 표시 (jin 2026-08-21) — 딜러 알림톡 칸을 보는 권한과 동일(말소 담당·재무).
        //   화면 노출은 편의일 뿐이라 저장 시점에 다시 인가한다(SKILLS §8 #26).
        $hasMortgage = ($user->canHandleDeregistration() || $user->canConfirmFinance())
            ? $this->has_mortgage
            : (bool) (($editingVehicle ?? null)?->has_mortgage ?? false);

        // 🚨 해제 가드 (jin 2026-08-10 제보) — **회사 돈이 아직 나가 있는데 체크를 끄면
        //   한도만 돌아온다**. 계약금 기록은 그대로인데 무담보가 복구되니 락을 그냥 우회할 수 있다.
        //   그래서 확정 계약금이 있고 아직 선적 진입 전이면 해제를 거부한다.
        //   푸는 방법은 하나 — 판매대금을 받아 선적 진입 조건을 넘기는 것(그때 자동으로 풀린다).
        $unsecuredWasOn = (bool) (($editingVehicle ?? null)?->is_unsecured_down ?? false);
        if ($unsecuredWasOn && ! $unsecuredDown && $editingVehicle) {
            $stillOut = $editingVehicle->confirmed_down_payment > 0 && ! $editingVehicle->isShippingEntryMet();
            if ($stillOut) {
                $unsecuredDown = true;   // 해제 거부 — 값은 켜진 채로 저장
                $this->dispatch('notify', message: __('vehicle.toast.unsecured_lock_kept'), type: 'error');
            }
        }

        // 🔒 무담보 체크 **강제** (jin 2026-08-21) — 잠긴 문 옆의 뚫린 창문을 닫는다.
        //
        //   무담보 한도를 설정하면 그 바이어는 미수율 판정에서 빠져 **금액 판정**으로 넘어간다
        //   (`PurchaseRegistrationGate` MODE_UNSECURED). 그런데 그 금액은 이 체크가 켜진 차의
        //   계약금만큼만 줄어들기 때문에, **아무도 안 켜면 잔액이 영영 안 줄어 락이 통째로 사라진다.**
        //   해제 가드(위)는 「켰다가 끄는 것」만 막았지 「처음부터 안 켜는 것」은 아무도 안 막았다.
        //   실측(heymanerp 2026-08-21): 무담보 설정 2명 · 체크된 차량은 전체 1대.
        //   그중 R.S.H 는 거래완료 60건짜리 최대 거래처라 사실상 매입 락이 없는 상태였다.
        //
        //   ⚠️ 강제해도 거짓 기록이 아니다 — 계약금·매입잔금은 **원화로 딜러에게** 나가고 바이어는
        //      외화로 판매대금을 보낸다(축이 다르다). 미수율이 임계를 넘은 상태에서 나가는 계약금은
        //      회사 돈이 확실하다. 「돈의 출처를 모르면 자동 판정하지 말 것」(SKILLS §49) 이 여기선 안 걸린다.
        //
        //   ⚠️ board 수신(purchase-sync)은 이 지점을 안 탄다. 탈 필요도 없다 — 그때는 계약금이 0이라
        //      켜봐야 차감액이 0 이고, 계약금은 **반드시 이 화면을 거쳐** 들어오기 때문이다.
        //   🔀 **2026-08-26 (jin 제보) — 두 조건을 더했다. 무관한 저장까지 막고 있었다.**
        //      248가4049: 계약금 2,000만이 **2026-06-19 에 이미 확정 지급**됐고 매입 완납·선적완료인데,
        //      **판매 잔금**을 고치려고 저장할 때마다 이 가드가 떴다. 계약금 칸에 옛 값이 실려 있으니
        //      `> 0` 이 항상 참이었기 때문이다(SKILLS 「게이트 재평가」 — save() 가 매번 전 게이트를 다시 본다).
        //
        //      ① **이번 저장에서 계약금이 실제로 늘어날 때만.** 이 가드의 근거는 위 주석의
        //         *"미수율이 임계를 넘은 상태에서 **나가는** 계약금은 회사 돈이 확실하다"* 인데,
        //         두 달 전에 나간 돈은 이번 저장이 내보낸 게 아니다. 켜라고 강요하면 **거짓 기록**이 된다.
        //      ② **선적 진입 조건을 이미 넘긴 차는 제외.** 무담보 사용액은
        //         `Buyer::computeReceivableGauge` 가 `! isShippingEntryMet()` 인 차의 계약금만 더한다
        //         (`app/Models/Buyer.php:195`) — 넘긴 차는 **켜도 한도가 1원도 안 줄어든다.**
        //         효과가 0인데 저장만 막고 있었다. 바로 위 해제 가드는 같은 `isShippingEntryMet()` 을
        //         이미 보고 있었다 — **같은 불변식인데 한쪽만 안 본 것**이다.
        $downForUnsecured = (int) preg_replace('/[^0-9]/', '', $this->down_payment_str);
        $downAlreadyOut = (int) round((float) ($editingVehicle?->confirmed_down_payment ?? 0));
        $downGrowing = $downForUnsecured > $downAlreadyOut;            // ① 이번에 새로 나가는 몫이 있나
        $moneyStillOut = ! ($editingVehicle?->isShippingEntryMet() ?? false);   // ② 아직 안 회수됐나
        if ($downForUnsecured > 0 && ! $unsecuredDown && $downGrowing && $moneyStillOut) {
            $lockBuyer = \App\Models\Buyer::find($this->purchaseGateBuyerId());
            if ($lockBuyer && $lockBuyer->hasUnsecuredLimit()) {
                $lockGauge = $lockBuyer->receivableGauge();
                $lockRatio = (float) ($lockGauge['ratio'] ?? 0);
                // "무담보가 없었다면 락이었을 상황" 에서만 강제한다. 미수가 기준 안이면 평소대로 자유.
                if ($lockRatio > \App\Services\LockThresholdResolver::threshold($lockBuyer, 'purchase_registration')) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'down_payment_str' => __('vehicle.lock.unsecured_check_required', [
                            'buyer' => $lockBuyer->name,
                            'ratio' => number_format($lockRatio * 100, 1),
                        ]),
                    ]);
                }
            }
        }

        // 💳 적립금 사용 — 「이번에 쓸 금액」을 누적(savings_used)에 더한다 (jin 2026-10-15). 잔액을 넘으면 저장 거부
        //    (채권관리 receivables/index:510~ · 바이어 드로어 useSavingsForVehicle 과 같은 규칙 — 판매탭만 빠져 있던 구멍).
        //    H6 훅이 delta 로 USED 행·회수이력 미러를 만들므로 여기선 숫자만 맞추면 된다.
        $savingsBase = (float) (\App\Models\Vehicle::find($this->editingId)?->savings_used ?? 0);
        $savingsUseNow = (float) str_replace(',', '', $this->savings_used_str !== '' ? $this->savings_used_str : '0');
        if ($savingsUseNow < 0) {
            $this->addError('savings_used_str', __('vehicle.valmsg.savings_negative'));
            $this->dispatch('notify', message: __('vehicle.valmsg.savings_negative'), type: 'warning');

            return;
        }
        if ($savingsUseNow > 0) {
            $savingsBuyerId = $this->buyer_id_str !== '' ? (int) $this->buyer_id_str : null;
            $savingsBalance = $savingsBuyerId
                ? (float) (\App\Models\SavingsStatus::where('buyer_id', $savingsBuyerId)->where('currency', $this->currency)->orderByDesc('id')->value('balance') ?? 0)
                : 0.0;
            if ($savingsUseNow > $savingsBalance + 0.009) {
                $msg = __('vehicle.valmsg.savings_over', ['balance' => number_format($savingsBalance, 2), 'use' => number_format($savingsUseNow, 2), 'currency' => $this->currency]);
                $this->addError('savings_used_str', $msg);
                $this->dispatch('notify', message: $msg, type: 'warning');

                return;
            }
        }

        $data = [
            'vehicle_number' => $this->vehicle_number,
            'sales_channel'  => $this->sales_channel,
            'brand'      => $this->brand      ?: null,
            'model_type' => $this->model_type ?: null,
            'year'       => $this->year_str      !== '' ? (int)$this->year_str      : null,
            'cc'         => $this->cc_str        !== '' ? (int)$this->cc_str        : null,
            'weight_kg'  => $this->weight_kg_str !== '' ? (int)$this->weight_kg_str : null,
            'mileage'    => $this->mileage_str   !== '' ? (int)$this->mileage_str   : null,
            'color'      => $this->color ?: null,
            // NICE 등록
            'nice_reg_vin'          => $this->nice_reg_vin          ?: null,
            'nice_reg_engine_no'    => $this->nice_reg_engine_no    ?: null,
            'nice_reg_fuel_type'    => $this->nice_reg_fuel_type    ?: null,
            'nice_reg_use_type'     => $this->nice_reg_use_type     ?: null,
            'nice_reg_vehicle_form' => $this->nice_reg_vehicle_form ?: null,
            'nice_reg_first_date'   => $toDate($this->nice_reg_first_date),
            'nice_reg_date'         => $toDate($this->nice_reg_date),
            'nice_reg_owner_name'   => $this->nice_reg_owner_name   ?: null,
            'nice_reg_owner_addr'   => $this->nice_reg_owner_addr   ?: null,
            'nice_reg_owner_rrn'    => $this->nice_reg_owner_rrn    ?: null,
            'nice_reg_max_load'     => $this->nice_reg_max_load_str   !== '' ? (int)$this->nice_reg_max_load_str   : null,
            'nice_reg_passengers'   => $this->nice_reg_passengers_str !== '' ? (int)$this->nice_reg_passengers_str : null,
            // NICE 제원
            'nice_spec_maker'           => $this->nice_spec_maker           ?: null,
            'nice_spec_model'           => $this->nice_spec_model           ?: null,
            'nice_spec_year'            => $this->nice_spec_year            ?: null,
            'nice_spec_displacement'    => $this->nice_spec_displacement_str !== '' ? (int)$this->nice_spec_displacement_str : null,
            'nice_spec_length'          => $this->nice_spec_length_str      !== '' ? (int)$this->nice_spec_length_str      : null,
            'nice_spec_width'           => $this->nice_spec_width_str       !== '' ? (int)$this->nice_spec_width_str       : null,
            'nice_spec_height'          => $this->nice_spec_height_str      !== '' ? (int)$this->nice_spec_height_str      : null,
            'nice_spec_curb_weight'     => $this->nice_spec_curb_weight_str !== '' ? (int)$this->nice_spec_curb_weight_str : null,
            'nice_spec_fuel_efficiency' => $this->nice_spec_fuel_efficiency ?: null,
            'nice_spec_control_no'      => $this->nice_spec_control_no      ?: null,
            'nice_spec_form_name'       => $this->nice_spec_form_name       ?: null,
            'nice_spec_max_power'       => $this->nice_spec_max_power       ?: null,
            'nice_spec_cylinders'       => $this->nice_spec_cylinders_str   !== '' ? (int)$this->nice_spec_cylinders_str   : null,
            'nice_inspection_start'     => $toDate($this->nice_inspection_start),
            'nice_inspection_end'       => $toDate($this->nice_inspection_end),
            // 매입
            'purchase_date'    => $toDate($this->purchase_date),
            'salesman_id'      => $toId($this->salesman_id_str),
            'remitter_name'    => trim($this->remitter_name) ?: null,   // 2026-11 ②
            'remitter_id'      => trim($this->remitter_id) ?: null,
            'purchase_from'    => $this->purchase_from ?: null,
            'purchase_registration_type' => $this->purchase_registration_type ?: null,
            'purchase_evidence_subtype'  => $this->purchase_evidence_subtype  ?: null,
            'is_dealer_purchase' => $this->is_dealer_purchase,
            'is_deposit_purchase' => $depositMarker,   // 도장 시각(deposit_purchase_at)은 Vehicle::saving 이 찍는다
            'is_unsecured_down' => $unsecuredDown,
            'has_mortgage' => $hasMortgage,
            // 큐 20-A/C — 매입처 계좌 4컬럼
            'purchase_seller_bank'    => $this->purchase_seller_bank    ?: null,
            'purchase_seller_account' => $this->purchase_seller_account ?: null,
            'purchase_seller_holder'  => $this->purchase_seller_holder  ?: null,
            'purchase_bank_memo'      => $this->purchase_bank_memo      ?: null,
            'purchase_fee_bank'       => $this->purchase_fee_bank       ?: null,
            'purchase_fee_account'    => $this->purchase_fee_account    ?: null,
            'purchase_fee_holder'     => $this->purchase_fee_holder     ?: null,
            'purchase_price'   => $toInt($this->purchase_price_str),
            'selling_fee'      => $toInt($this->selling_fee_str),
            'cost_deregistration' => $toInt($this->cost_deregistration_str),
            'cost_license'     => $toInt($this->cost_license_str),
            'cost_towing'      => $toInt($this->cost_towing_str),
            'cost_carry'       => $toInt($this->cost_carry_str),
            'cost_shoring'     => $toInt($this->cost_shoring_str),
            'cost_insurance'   => $toInt($this->cost_insurance_str),
            'cost_transfer'    => $toInt($this->cost_transfer_str),
            'cost_parking'     => $toInt($this->cost_parking_str),
            'cost_extra1'      => $toInt($this->cost_extra1_str),
            'cost_extra2'      => $toInt($this->cost_extra2_str),
            'cost_inspection'  => $toInt($this->cost_inspection_str),
            'cost_performance' => $toInt($this->cost_performance_str),
            'cost_repair'      => $toInt($this->cost_repair_str),
            'cost_advertising' => $toInt($this->cost_advertising_str),
            'parts_amount'     => $this->parts_amount_str !== '' ? $toInt($this->parts_amount_str) : null,   // karaba 기록만
            'purchase_vat_amount' => $this->purchase_vat_amount_str !== '' ? $toInt($this->purchase_vat_amount_str) : null,   // karaba VAT (null=미입력→정산 가드)
            // 큐 22-C-E (2026-05-20) — down_payment / selling_fee_payment DROP.
            // _str ↔ PBP type='down'/'selling_fee' confirmed row 동기화는 vehicle save 이후 별도 처리.
            'purchase_remittance_memo' => $this->purchase_remittance_memo ?: null,
            'registration_number' => $this->registration_number ?: null,
            'reg_cert_number' => $this->reg_cert_number ?: null,
            'is_deregistered'  => $this->is_deregistered,
            'deregistration_notice_phone' => \App\Support\PhoneFormat::format($this->deregistrationBuyerPhone),
            'deregistration_date' => $toDate($this->deregistration_date),
            // 판매
            'sale_date'    => $toDate($this->sale_date),
            'currency'     => $this->currency,
            'exchange_rate' => $toFloat($this->exchange_rate_str),
            'buyer_id'     => $toId($this->buyer_id_str),
            'buyer_undecided' => $this->buyer_undecided,
            // 🏷️ DP/FD — 관리 이상만 바꾼다(jin 11-01). 권한 밖이면 키 자체를 안 실어 기존 값이 지워지지 않는다.
            ...((auth()->user()?->canApprove() && \App\Models\Setting::b2bPartnersEnabled()) ? ['deal_type' => array_key_exists($this->deal_type, \App\Models\Vehicle::DEAL_TYPES) ? $this->deal_type : null] : []),
            'consignee_id' => $toId($this->consignee_id_str),
            'sale_price'       => $toFloat($this->sale_price_str),
            'tax_dc'           => $toFloat($this->tax_dc_str),
            'commission'       => $toFloat($this->commission_str),
            'transport_fee'    => $toFloat($this->transport_fee_str),
            // 운임비 USD — 기록 전용. 총판매가·미수·정산 어디에도 안 들어간다(jin 2026-08-05).
            'transport_fee_usd' => $this->transport_fee_usd_str !== '' ? $toInt($this->transport_fee_usd_str) : null,
            'auto_loading'     => $toFloat($this->auto_loading_str),
            'sale_other_costs' => $toFloat($this->sale_other_costs_str),
            // 큐 22-A-3 — 4컬럼 save 라인 제거. final_payments rows 로 통합.
            'savings_used'     => $savingsBase + $savingsUseNow,   // 💳 누적 + 이번 사용(1회성, 위 가드)
            // 수출통관
            'export_buyer_id'       => $toId($this->export_buyer_id_str),
            'export_consignee_id'   => $toId($this->export_consignee_id_str),
            'forwarding_company_id' => $toId($this->forwarding_company_id_str),
            'export_declaration_amount' => $this->export_declaration_amount_str !== '' ? $toFloat($this->export_declaration_amount_str) : null,
            'export_declaration_number' => $this->export_declaration_number ?: null,
            'shipping_date'    => $toDate($this->shipping_date),
            'eta_date'         => $toDate($this->eta_date),
            'shipping_method'  => $this->shipping_method  ?: null,
            'port_of_loading'  => $this->port_of_loading  ?: null,
            'incoterms'        => $this->incoterms ?: null,
            'discharge_port_id' => $this->discharge_port_id_str !== '' ? (int) $this->discharge_port_id_str : null,
            'is_export_cleared' => $this->is_export_cleared,
            // 선적
            'bl_buyer_id'     => $toId($this->bl_buyer_id_str),
            'bl_consignee_id' => $toId($this->bl_consignee_id_str),
            'bl_number'           => $this->bl_number           ?: null,
            'container_number'    => $this->container_number    ?: null,
            'bl_loading_location' => $this->bl_loading_location ?: null,
            'vessel_name'         => $this->vessel_name         ?: null,
            'bl_type'             => $this->bl_type             ?: null,
            'bl_issue_date'       => $toDate($this->bl_issue_date),
            'document_deadline_date' => $toDate($this->document_deadline_date),
            // DHL
            'dhl_recipient_name'    => $this->dhl_recipient_name    ?: null,
            'dhl_recipient_address' => $this->dhl_recipient_address ?: null,
            'dhl_recipient_phone'   => $this->dhl_recipient_phone   ?: null,
            'dhl_sender_name'       => $this->dhl_sender_name       ?: null,
            'dhl_sender_address'    => $this->dhl_sender_address    ?: null,
            'dhl_weight'     => $this->dhl_weight_str !== '' ? $toFloat($this->dhl_weight_str) : null,
            'dhl_dimensions' => $this->dhl_dimensions ?: null,
            'dhl_request'    => $this->dhl_request,
            'memo' => $this->memo ?: null,
            // 탭별 메모 5칸 — Vehicle::TAB_MEMOS 를 돌아 채운다(열거 복제 금지).
            ...collect(\App\Models\Vehicle::TAB_MEMOS)
                ->mapWithKeys(fn ($col, $tabKey) => [$col => trim((string) ($this->tabMemos[$tabKey] ?? '')) ?: null])
                ->all(),
            // 카풀/헤이맨 계산서 (channel != carpul/heyman 이어도 컬럼은 nullable이라 OK)
            // 큐 16 — tax_invoice_*·agency_fee persist 제거.
        ];

        // NICE 조회 원본 보존 — 이번에 조회한 경우에만 기입(편집 시 빈 niceRaw 가 기존 값을 덮어쓰지 않도록 조건부).
        //   🛡️ 원본 차대번호가 이 차 차대번호와 다르면 저장하지 않는다(2026-11-05) — 다른 차 원본이 섞여 들어오는 길을 한 번 더 막는다.
        $rawVin = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) ($this->niceRaw['resVehicleIdNo'] ?? '')));   // 영문·숫자만(특수 공백 무시)
        $ownVin = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $this->nice_reg_vin));
        if (! empty($this->niceRaw) && ($rawVin === '' || $ownVin === '' || $rawVin === $ownVin)) {
            $data['nice_raw'] = $this->niceRaw;
        }

        // 파일 정리 추적용 (트랜잭션 성공·실패 분기)
        $newlyStoredPaths = [];   // 트랜잭션 실패 시 디스크에서 제거
        $pathsToDelete    = [];   // 트랜잭션 성공 시 디스크에서 제거 (옛 파일 / 사용자가 삭제 클릭)

        $fileFields = [
            ['col' => 'deregistration_document',     'fileProp' => 'deregistrationDocFile',    'clearProp' => 'clearDeregistrationDoc'],
            ['col' => 'export_declaration_document', 'fileProp' => 'exportDeclarationDocFile', 'clearProp' => 'clearExportDeclarationDoc'],
            ['col' => 'bl_document',                 'fileProp' => 'blDocFile',                'clearProp' => 'clearBlDoc'],
            ['col' => 'checkbill_document',          'fileProp' => 'checkbillFile',            'clearProp' => 'clearCheckbill'],
        ];

        $wasCreating = $this->editingId === null;
        $vehicle = null;
        // 22-C-light 후속 fix (2026-05-20) — Vehicle save 전에 PBP existing id 캡처.
        // Vehicle::saved 훅이 자동 PBP Draft 생성하는데, 그 후 sync 에서 existing - submitted = 자동 Draft 가 delete 대상에 포함되어 사라지는 버그.
        // 캡처 시점을 Vehicle 저장 전으로 옮기면 자동 PBP 보호.
        // 🔁 같은 폼 안에 똑같은 새 잔금 행이 둘 (jin 2026-10-02) — 실사고 ssancarerp 매입잔금 2건(신규 등록 1요청에 같은 행 2개).
        //   금액·날짜·메모가 완전히 같은 **새 행**(id 없음)이 둘이면 저장을 거부한다. 기존 행끼리는 안 본다(정당한 과거 기록).
        foreach (['finalPayments' => 'duplicate_final_payment_row', 'purchaseBalancePayments' => 'duplicate_purchase_payment_row'] as $prop => $msgKey) {
            $seen = [];
            foreach ($this->{$prop} as $row) {
                if (! empty($row['id']) || (($row['amount'] ?? '') === '' && ($row['payment_date'] ?? '') === '')) {
                    continue;
                }
                $key = str_replace(',', '', (string) ($row['amount'] ?? '')).'|'.$toDate((string) ($row['payment_date'] ?? '')).'|'.trim((string) ($row['note'] ?? ''));
                if (isset($seen[$key])) {
                    $this->addError($prop, __('vehicle.valmsg.'.$msgKey));
                    $this->dispatch('notify', message: __('vehicle.valmsg.'.$msgKey), type: 'error');

                    return;
                }
                $seen[$key] = true;
            }
        }

        // 📮 발송 접수일이 날짜가 아니면 저장하지 않는다(2026-11-14) — 구: normalizeDate 가 null 을 돌려 **조용히 빈 날짜로** 저장됐다.
        //    접수일 칸은 [＋발송 추가] 때 오늘이 미리 들어가 있어, 그 뒤에 이어 치면 「2026-11-1420261114」가 된다(가이드 씬에서 실측).
        foreach ($this->shipments as $sIdx => $row) {
            $rawDate = trim((string) ($row['sent_date'] ?? ''));
            if ($rawDate !== '' && \App\Services\BulkVehicleShipmentService::normalizeDate($rawDate) === null) {
                $msg = __('vehicle.shipment_bad_date', ['value' => $rawDate]);
                $this->addError("shipments.{$sIdx}.sent_date", $msg);
                $this->dispatch('notify', message: $msg, type: 'error');

                return;
            }
        }

        // 🔒 2차 마감 차의 확정 지급 줄 — 회계 재조정 뒤에만 (jin 2026-11-20). 저장을 시작하기 전에 막는다(아무것도 안 쓴다).
        if ($blocked = $this->closedVehiclePaymentRowBlock($toDate)) {
            $this->addError('purchase_price_str', $blocked);
            $this->dispatch('notify', message: $blocked, type: 'error');

            return;
        }
        // 🔓 이 저장이 「회계 재조정 저장」인가 — 시작할 때 한 번 정한다(Vehicle::$readjustSaveVehicleId 주석).
        //    저장이 성공하면 아래에서 토큰을 한 번 지운다 → 한 번의 재조정 = 한 번의 저장. 실패하면 토큰은 남는다(다시 저장할 수 있게).
        $readjustSave = $this->editingId
            && \Illuminate\Support\Facades\Cache::has(Vehicle::ledgerUnlockCacheKey((int) $this->editingId));
        Vehicle::$readjustSaveVehicleId = $readjustSave ? (int) $this->editingId : null;

        $existingPurchaseIdsBefore = $this->editingId
            ? PurchaseBalancePayment::where('vehicle_id', $this->editingId)->pluck('id')->toArray()
            : [];
        // 🧾 저장 전 미수 — 이번 저장이 입금을 지우거나 줄여 미수를 되살렸는지 보려고(2026-10-23, 67머3910).
        $unpaidBefore = $this->editingId ? (float) (\App\Models\Vehicle::find($this->editingId)?->sale_unpaid_amount ?? 0) : 0.0;
        try {
            \DB::transaction(function () use ($data, $toInt, $toFloat, $toDate, $fileFields, $existingPurchaseIdsBefore, &$newlyStoredPaths, &$pathsToDelete, &$vehicle) {
                if ($this->editingId) {
                    // 🔒 옛 폼 저장 거부 (jin 2026-10-02) — 행을 잠근 뒤 지문을 다시 계산해 패널 열 때와 대조한다.
                    //   잠금 없이 비교하면 겹친 두 요청이 둘 다 「같다」를 보고 둘 다 쓴다(실사고 58저0778 — 1초 차 요청 2개).
                    //   SQLite 는 lockForUpdate 를 무시하지만 테스트는 순차라 무관, 운영 MySQL 이 진짜 가드다.
                    $vehicle = Vehicle::lockForUpdate()->findOrFail($this->editingId);
                    if ($this->formFingerprint !== '' && $vehicle->editFingerprint() !== $this->formFingerprint) {
                        throw new \App\Exceptions\StaleFormException(__('vehicle.toast.stale_form'));
                    }
                    $vehicle->update($data);
                    // 🧾 클레임 사용 — 이 차에 쓴 합계를 맞춘다(같으면 아무 일도 안 한다). 잔액·미수 초과는 ClaimUsageException(DomainException)
                    //    → 트랜잭션이 되돌아가고 아래 catch 가 토스트로 알린다. 마감된 차도 미수가 있으면 쓴다(차량 칸이 아니라 회수 줄이다).
                    \App\Services\ClaimUsage::setForVehicle($vehicle, $toFloat($this->claim_used_str), auth()->id());
                } else {
                    $vehicle = Vehicle::create($data);
                }
                // 💳 적립금 사용 칸은 쓰고 나면 비운다(1회성).
                $this->savings_used_str = '';
                unset($this->panelNonCashRecoveries);

                // 파일: 업로드 / 삭제 / 교체 통합 처리
                $fileUpdates = [];
                foreach ($fileFields as $f) {
                    $oldPath = $vehicle->{$f['col']};
                    if ($this->{$f['fileProp']}) {
                        $newPath = $this->{$f['fileProp']}->store("vehicles/{$vehicle->id}", config('filesystems.vehicle_docs_disk'));
                        // 🚨 store() 는 실패해도 예외가 아니라 **false** 를 리턴한다(디스크 'throw' => false).
                        //   옛 코드는 그 false 를 그대로 컬럼에 넣고, 심지어 `$oldPath !== $newPath` 가 참이라
                        //   **멀쩡하던 옛 서류를 삭제 목록에 넣었다** — 새 파일도 없고 옛 파일도 사라진다.
                        //   (2026-08-10 연동 B 첨부 사고와 같은 부류. 그쪽은 사진 행만 남았지만 여긴 손실이다.)
                        // ⚠️ 반환값만으로는 부족하다 — **Livewire 임시파일의 storeAs() 는 내부 put/move 의
                        //   반환값을 버리고 경로를 무조건 돌려준다**(SKILLS §8 #47-B). 화면 업로드는 전부
                        //   그 경로라 `! $path` 가 영영 안 걸린다 ⇒ 실제로 올라갔는지 exists() 로 확인한다.
                        if (! $newPath || ! Storage::disk(config('filesystems.vehicle_docs_disk'))->exists($newPath)) {
                            throw new \App\Exceptions\FileStoreFailedException($f['col']);
                        }
                        $newlyStoredPaths[] = $newPath;
                        $fileUpdates[$f['col']] = $newPath;
                        if ($oldPath && $oldPath !== $newPath) {
                            $pathsToDelete[] = $oldPath;
                        }
                    } elseif ($this->{$f['clearProp']} && $oldPath) {
                        $fileUpdates[$f['col']] = null;
                        $pathsToDelete[] = $oldPath;
                    }
                }
                if ($fileUpdates) {
                    $vehicle->update($fileUpdates);
                }

                // 차량 사진 — 개별 삭제(staged) + 신규 업로드. 디스크는 vehicle_docs_disk(로컬 public / 운영 s3).
                // orphan 정리: 삭제 path → $pathsToDelete(tx 성공 시), 신규 path → $newlyStoredPaths(tx 실패 시).
                if ($this->deletePhotoIds) {
                    $delPhotos = \App\Models\VehiclePhoto::where('vehicle_id', $vehicle->id)
                        ->whereIn('id', $this->deletePhotoIds)->get();
                    foreach ($delPhotos as $photo) {
                        $pathsToDelete[] = $photo->path;
                    }
                    \App\Models\VehiclePhoto::whereIn('id', $delPhotos->pluck('id'))->delete();
                }
                if ($this->photoFiles) {
                    $nextOrder = (int) \App\Models\VehiclePhoto::where('vehicle_id', $vehicle->id)->max('sort_order');
                    foreach ($this->photoFiles as $photo) {
                        $photoPath = $photo->store("vehicles/{$vehicle->id}/photos", config('filesystems.vehicle_docs_disk'));
                        // 실패 시 false → path='' 인 깨진 사진 행이 남는다. 끊어서 롤백시킨다.
                        // exists() 까지 보는 이유 = SKILLS §8 #47-B (Livewire 는 실패해도 경로를 돌려준다).
                        if (! $photoPath || ! Storage::disk(config('filesystems.vehicle_docs_disk'))->exists($photoPath)) {
                            throw new \App\Exceptions\FileStoreFailedException('vehicle_photo');
                        }
                        $newlyStoredPaths[] = $photoPath;
                        \App\Models\VehiclePhoto::create([
                            'vehicle_id' => $vehicle->id,
                            'path' => $photoPath,
                            'sort_order' => ++$nextOrder,
                        ]);
                    }
                }

                // 선적 탭 선박 사진 (category='shipping') — 기본정보 사진과 동일 흐름, 별도 갤러리.
                if ($this->deleteShipPhotoIds) {
                    $delShip = \App\Models\VehiclePhoto::where('vehicle_id', $vehicle->id)
                        ->where('category', 'shipping')
                        ->whereIn('id', $this->deleteShipPhotoIds)->get();
                    foreach ($delShip as $photo) {
                        $pathsToDelete[] = $photo->path;
                    }
                    \App\Models\VehiclePhoto::whereIn('id', $delShip->pluck('id'))->delete();
                }
                if ($this->shipPhotoFiles) {
                    $nextShipOrder = (int) \App\Models\VehiclePhoto::where('vehicle_id', $vehicle->id)
                        ->where('category', 'shipping')->max('sort_order');
                    foreach ($this->shipPhotoFiles as $photo) {
                        $photoPath = $photo->store("vehicles/{$vehicle->id}/ship-photos", config('filesystems.vehicle_docs_disk'));
                        // exists() 까지 보는 이유 = SKILLS §8 #47-B.
                        if (! $photoPath || ! Storage::disk(config('filesystems.vehicle_docs_disk'))->exists($photoPath)) {
                            throw new \App\Exceptions\FileStoreFailedException('ship_photo');
                        }
                        $newlyStoredPaths[] = $photoPath;
                        \App\Models\VehiclePhoto::create([
                            'vehicle_id' => $vehicle->id,
                            'path' => $photoPath,
                            'category' => 'shipping',
                            'sort_order' => ++$nextShipOrder,
                        ]);
                    }
                }

            // 판매 잔금 동기화 (id-diff)
            // 채권 화면에서 생성된 잔금(locked)은 이 패널에서 수정/삭제 불가 — 채권관리가 원천
            $lockedFinalIds = \App\Models\ReceivableHistory::where('vehicle_id', $vehicle->id)
                ->whereNotNull('final_payment_id')->pluck('final_payment_id')->toArray();
            // 큐 19-C — 자금 이체(보증금 적용)로 생성된 잔금은 append-only. openEdit 과 동일 계산.
            //   ⚠️ 2026-07-28 fix: 여기가 빠져 있어 openEdit(:2585~2590)은 잠그는데 save 는 안 잠그는
            //      비대칭이었음 → 아래 bulk delete/update 가 모델 이벤트를 안 태워 transfer_id 절대차단을
            //      우회, 이체 링크 잔금이 소멸(이체 원장 desync + void 영구 불가 + 감사 로그 0).
            //      읽기(openEdit)와 쓰기(save)의 잠금 목록은 반드시 같이 유지할 것.
            $lockedFinalIds = array_values(array_unique(array_merge(
                $lockedFinalIds,
                FinalPayment::where('vehicle_id', $vehicle->id)
                    ->whereNotNull('transfer_id')->pluck('id')->toArray(),
            )));
            $existingFinalIds = $vehicle->finalPayments->pluck('id')->toArray();
            $submittedFinalIds = collect($this->finalPayments)->pluck('id')->filter()->toArray();
            $toDeleteIds = array_diff($existingFinalIds, $submittedFinalIds);
            // 🧾 bulk delete 는 모델 훅을 안 탄다 — 지우기 전에 줄마다 감사 기록(PaymentAudit, 2026-10-23).
            \App\Support\PaymentAudit::deletingMany(FinalPayment::whereIn('id', array_diff($toDeleteIds, $lockedFinalIds))->with('vehicle')->get());
            FinalPayment::whereIn('id', array_diff($toDeleteIds, $lockedFinalIds))->delete();

            // 회의확장씬 #6 (2026-05-22) — canConfirmFinance(재무·관리·admin) 직접 추가 시 즉시 확정.
            // 사용자 명세: "[관리]가 직접 할 경우 요청씬 없이 추가되고 즉시 승인 가능"
            // 영업 추가 → Draft (confirmed_at=NULL) → 재무가 transfers 에서 별도 확정
            // 신규 row 만 자동 확정 — 기존 Draft 수정은 transfers 흐름 유지 (의도)
            $authUser = auth()->user();
            $autoConfirmFields = $authUser?->canConfirmFinance() ? [
                'confirmed_at' => now(),
                'confirmed_by_user_id' => $authUser->id,
            ] : [];

            // 💱 판매잔금 환율 자동 기록(jin 2026-11-17, 기능설정 시작일부터) — 화면 칸은 숨고 **서버가 정한다**(폼 값은 안 믿는다).
            //    새 행 · 미확정 행의 입금일이 바뀐 때 · 미확정인데 환율이 빈 행만 「입금일 전날 마감」으로 적고,
            //    그 밖(확정 행·시작 전에 사람이 적은 행)은 DB 값을 그대로 둔다 — 지우거나 덮지 않는다(마감 잠금도 안 건드림).
            $rateAuto = \App\Models\Setting::paymentRateAutoActive() && $this->currency !== 'KRW';
            foreach ($this->finalPayments as $idx => $row) {
                if (!empty($row['locked'])) continue;
                if ($row['amount'] === '' && $row['payment_date'] === '') continue;
                $amt = $toFloat($row['amount'] ?? '');
                $dt  = $toDate($row['payment_date'] ?? '');
                // 회의확장씬 #7 (2026-05-22) — 잔금 row 별 환율 저장.
                $rateVal = ($row['exchange_rate'] ?? '') !== '' ? (float) str_replace(',', '', $row['exchange_rate']) : null;
                if (isset($row['id']) && $row['id']) {
                    if (in_array($row['id'], $lockedFinalIds)) continue;
                    $dbFp = FinalPayment::find($row['id']);
                    $rateFields = ['exchange_rate' => $rateVal];
                    if ($rateAuto && $dbFp) {
                        $dateChanged = optional($dbFp->payment_date)->toDateString() !== ($dt ? substr((string) $dt, 0, 10) : null);
                        $rateFields = ($dbFp->confirmed_at === null && ($dateChanged || $dbFp->exchange_rate === null))
                            ? \App\Models\FinalPayment::autoRateFieldsOrBlank($this->currency, $dt ? (string) $dt : null)
                            : ['exchange_rate' => $dbFp->exchange_rate];
                    }
                    $rateForKrw = $rateFields['exchange_rate'] !== null ? (float) $rateFields['exchange_rate'] : null;
                    $fpNew = array_merge([
                        'amount' => $amt,
                        'payment_date' => $dt,
                        'note' => $row['note'] ?? null,
                        // bulk update 는 saving 훅(amount_krw 계산)을 안 탄다 — 원화 환산을 같이 맞춘다(엑셀 내보내기가 이 값을 읽는다, 2026-11-17).
                        'amount_krw' => ($rateForKrw !== null && (float) $amt > 0) ? round((float) $amt * $rateForKrw, 2) : null,
                    ], $rateFields);
                    \App\Support\PaymentAudit::updatingRow($dbFp, $fpNew);   // bulk update — 훅 대신
                    FinalPayment::where('id', $row['id'])->update($fpNew);
                } else {
                    $newFp = $vehicle->finalPayments()->create(array_merge([
                        'amount' => $amt,
                        'exchange_rate' => $rateVal,
                        'payment_date' => $dt,
                        'note' => $row['note'] ?? null,
                    ], $rateAuto ? (\App\Models\FinalPayment::autoRateFields($this->currency, $dt ? (string) $dt : null) ?: ['exchange_rate' => null]) : [],
                    $autoConfirmFields));
                    $this->finalPayments[$idx]['id'] = $newFp->id;   // 아래 전시문 패스가 새 id 를 찾도록
                }
            }

            // 전시문(전신환 송금증) sync — locked 포함 모든 저장된 잔금 (proof_path 는 회계 잠금과 무관, jin 2026-07-20).
            //   query-builder update 라 모델 잠금 이벤트도 안 탐. 위 루프에서 신규행은 id 를 채워둠.
            foreach ($this->finalPayments as $idx => $row) {
                $fpId = $this->finalPayments[$idx]['id'] ?? ($row['id'] ?? null);
                if ($fpId) {
                    $this->syncFinalPaymentProof((int) $fpId, $idx, $row['proof_path'] ?? null, $vehicle->id, $newlyStoredPaths, $pathsToDelete);
                }
            }

            // 서류 발송(EMS·DHL) 이력 sync — id-diff (SKILLS §4).
            //   ⚠️ 값이 그대로면 save() 를 부르지 않는다. 부르면 마감 차량 가드가 떠서
            //      **발송을 건드리지도 않은 저장이 통째로 막힌다**(SKILLS §8 #65 「이번 저장이 만든 변화인가」).
            $keepShipmentIds = [];
            foreach ($this->shipments as $sIdx => $row) {
                $carrier = \App\Models\VehicleShipment::normalizeCarrier($row['carrier'] ?? 'ems');
                $trackingNo = \App\Models\VehicleShipment::normalizeTrackingNo($row['tracking_no'] ?? null);
                $fee = (int) round((float) str_replace(',', '', (string) ($row['fee'] ?? '')));
                $sentDate = \App\Services\BulkVehicleShipmentService::normalizeDate($row['sent_date'] ?? null);

                // 번호도 금액도 없는 빈 행은 저장하지 않는다([＋발송] 만 누르고 만 경우).
                if ($trackingNo === null && $fee === 0) {
                    continue;
                }

                $existingShip = ! empty($row['id']) ? $vehicle->shipments()->find($row['id']) : null;
                // 🔒 2차 정산 마감 차량 = 금액 고정(번호·날짜는 고친다, jin 2026-11-04) — 기존 줄은 그 금액, 새 줄은 0.
                if ($vehicle->hasClosedSecondarySettlement() && ! \Illuminate\Support\Facades\Cache::has(\App\Models\Vehicle::ledgerUnlockCacheKey($vehicle->id))) {   // [🔓 회계 재조정] 토큰이 있으면 금액도 고친다
                    $fee = $existingShip ? (int) $existingShip->fee : 0;
                }
                $attrs = ['carrier' => $carrier, 'tracking_no' => $trackingNo, 'fee' => $fee, 'sent_date' => $sentDate];

                if ($existingShip && ($model = $existingShip)) {
                    $model->fill($attrs);
                    if ($model->isDirty()) {
                        $model->save();
                    }
                    $keepShipmentIds[] = $model->id;
                } else {
                    $created = $vehicle->shipments()->create($attrs);
                    $this->shipments[$sIdx]['id'] = $created->id;
                    $keepShipmentIds[] = $created->id;
                }
            }
            // 폼에서 지운 행 — 모델 delete 로(캐시 갱신·마감 가드가 걸리도록). bulk delete 는 둘 다 건너뛴다.
            $vehicle->shipments()
                ->when($keepShipmentIds !== [], fn ($q) => $q->whereNotIn('id', $keepShipmentIds))
                ->get()->each->delete();

            // 22-A-3a 사용자 정정 (2026-05-20) — 4 항목 (계약금/중도금/선수금) FP type별 sync.
            // 재무·관리자 입력 — 각 _str 값과 type별 confirmed 합산 비교 후 변경분만 row 재생성.
            // confirmed_at SET row 잠금 우회 ($allowConfirmedMutation flag) — 4 항목은 분류 메타데이터.
            if (auth()->user()?->canManagePaymentBreakdown()) {
                $typeStrMap = [
                    'deposit_down' => $this->deposit_down_payment_str,
                    'interim' => $this->interim_payment_str,
                    'advance_1' => $this->advance_payment1_str,
                    'fee' => $this->fee_str,
                ];
                $breakdownLocked = false;   // 마감 차량에서 한 건이라도 막혔나 (아래 안내용)
                foreach ($typeStrMap as $type => $str) {
                    // 🔒 SKILLS §8 #65 ① 「이번 저장이 만든 변화인가」 (2026-09-11).
                    //    사람이 이 칸을 안 건드렸으면 **아무것도 하지 않는다**. 이게 없으면
                    //    패널을 열어둔 사이 채권관리에서 지운 행이 폼의 옛 값으로 되살아나고
                    //    (jin 실사고: 23로0319 수수료), 읽기 전용인 계약금·중도금·선수금1 도
                    //    무관한 탭 저장 한 번에 재작성된다.
                    if (array_key_exists($type, $this->loadedPaymentBreakdown)
                        && $this->loadedPaymentBreakdown[$type] === $str) {
                        continue;
                    }
                    // 콤마 제거 후 파싱 — 매입 2항목(down/selling_fee)과 동일. '4,000,000' → 4 절단 방지.
                    $newAmount = $str === '' ? 0.0 : (float) str_replace(',', '', $str);
                    // ⚠️ 2026-07-28 — whereNull('transfer_id') 필수. 보증금 적용은 기본 유형이
                    //    deposit_down(계약금)이라 이체 링크 잔금이 이 sync 범위에 들어오는데,
                    //    아래 delete 가 bulk(이벤트 미발화)라 그대로 지워지고 transfer_id 없는 행으로
                    //    재생성 → 이체 원장 링크 절단(void 불가). 링크 행은 sync 대상에서 통째 제외하고
                    //    박스(_str)는 "수기 입력분"만 뜻하게 한다 (openEdit sumByType 도 동일 필터).
                    $existingSum = (float) $vehicle->finalPayments()
                        ->where('type', $type)
                        ->whereNotNull('confirmed_at')
                        ->whereNull('transfer_id')
                        ->sum('amount');
                    if (abs($newAmount - $existingSum) < 0.01) {
                        continue;   // 변경 없음
                    }
                    // 🔒 2차 정산 마감 차량은 여기서 막는다 (2026-09-11).
                    //    아래 delete 는 **bulk** 라 `FinalPayment::deleting` 의 마감 가드가 발화하지
                    //    않고, 게다가 `$allowConfirmedMutation` 로 확정 잠금까지 연다 — 마감된 회계가
                    //    예외도 감사기록도 없이 다시 쓰인다. 정정이 정말 필요하면 잔금 행처럼
                    //    잠금 해제(관리 승인)를 거쳐야 한다. 조용히 통과시키지 말 것.
                    if ($vehicle->hasClosedSecondarySettlement()) {
                        $breakdownLocked = true;

                        continue;
                    }
                    // 💵 바이어 현금 원장 (2026-09-09 `fee` 합류) — **원장 밖에서 확정된 옛 행은
                    //    원장 밖에 둔다.** 이 sync 는 「지우고 다시 만들기」라 금액 정정도 **항상 신규
                    //    행**이 된다 → `assertAvailable` 의 «줄이는 정정은 통과» 예외(그건
                    //    `$payment->exists` 를 본다)가 **발동하지 않는다**. 그대로 두면 토글 전에
                    //    확정된 수수료를 **감액**하는데도 전액을 현금에서 요구해 죽는다
                    //    (09-07 잔금에서 겪은 그 형태의 다른 문 — SKILLS §8 #66).
                    //    판정은 배분 행 유무. 🚨 **삭제 전에** 봐야 한다 — 아래 delete 는 bulk 라
                    //    모델 이벤트가 안 뜨지만 DB cascade 로 배분이 사라진다.
                    $oldPaymentIds = $vehicle->finalPayments()
                        ->where('type', $type)
                        ->whereNotNull('confirmed_at')
                        ->whereNull('transfer_id')
                        ->pluck('id');
                    $outsideLedger = $oldPaymentIds->isNotEmpty()
                        && ! \App\Models\BuyerCashAllocation::whereIn('final_payment_id', $oldPaymentIds)->exists();
                    FinalPayment::$allowConfirmedMutation = true;
                    try {
                        // 🔗 미러(회수이력)를 **먼저** 지운다 (jin 2026-09-11 «B로 진행»).
                        //    `ReceivableHistory::deleted` 가 짝인 판매잔금까지 데려간다 —
                        //    채권관리에서 지울 때와 **같은 통로**라 규칙이 한 벌로 유지된다.
                        //    예전엔 여기가 bulk delete 라 잔금만 사라지고 회수이력은
                        //    `final_payment_id = NULL` 로 남았다(FK nullOnDelete) → 채권관리에
                        //    짝 잃은 「입금」 줄이 쌓였고, 지워도 아무 일이 안 일어났다.
                        //    실측 heymanerp 4건(7월 2 · 8월 1 · 9월 1) — 한 달에 한 건 꼴.
                        \App\Models\ReceivableHistory::whereIn('final_payment_id', $oldPaymentIds)
                            ->get()->each->delete();
                        // 미러가 없던 행(옛 데이터·미러 생성을 건너뛴 경로)은 직접 지운다.
                        //   ⚠️ bulk delete 로 되돌리지 말 것 — 모델 이벤트가 안 떠서
                        //     캐시 갱신·현금 배분 회수가 통째로 빠진다.
                        FinalPayment::whereIn('id', $oldPaymentIds)->get()->each->delete();
                    } finally {
                        FinalPayment::$allowConfirmedMutation = false;
                    }
                    if ($newAmount > 0) {
                        // 2026-05-28 fix — 4항목 row 의 exchange_rate snapshot.
                        // FinalPayment::saving 훅이 amount × exchange_rate = amount_krw 자동 계산.
                        // 미설정 시 amount_krw=null → buyerFees / 채권관리 KRW 합산에서 누락.
                        FinalPayment::$skipCashGate = $outsideLedger;
                        try {
                            $vehicle->finalPayments()->create([
                                'amount' => $newAmount,
                                'type' => $type,
                                'payment_date' => today(),
                                'exchange_rate' => $vehicle->exchange_rate,
                                'confirmed_at' => now(),
                                'confirmed_by_user_id' => auth()->id(),
                                'note' => match ($type) {
                                    'deposit_down' => '계약금',
                                    'interim' => '중도금',
                                    'advance_1' => '선수금1',
                                    'fee' => '송금 수수료',
                                },
                            ]);
                        } finally {
                            FinalPayment::$skipCashGate = false;
                        }
                    }
                    // 반영됐으니 스냅샷도 따라간다 — 안 하면 「저장하고 계속」 뒤 같은 값이 또 변경으로 읽힌다.
                    $this->loadedPaymentBreakdown[$type] = $str;
                }
                if ($breakdownLocked) {
                    $this->dispatch('notify', message: __('vehicle.breakdown.settlement_closed'), type: 'error');
                }
            }

            // 회의확장씬 #12 (2026-05-22) — canConfirmFinance 입력 시 SavingsStatus EARNED 거래 추가.
            // 한 번 입력 → 거래 추가 → 입력란 reset. 누적은 SavingsStatus 단일 출처 (buyerSavingsBalance 자동 반영).
            // 영업·통관 입력은 disabled — 만약 ui 우회로 값 들어와도 canConfirmFinance 가드로 차단.
            if (auth()->user()?->canConfirmFinance()) {
                $depositAmt = $this->savings_deposit_str === ''
                    ? 0.0
                    : (float) str_replace(',', '', $this->savings_deposit_str);
                if ($depositAmt > 0 && $vehicle->buyer_id) {
                    // 💳 현금 원장을 쓰는 회사의 외화 바이어 — 적립은 **남은 현금에서** 나온다(jin 2026-10-01).
                    //    안 그러면 적립금은 적립금대로 생기고 현금은 미배분으로 남아 양쪽에 다 적립된 것처럼 보인다
                    //    (실측 EASY DRIVE 158 EUR). 모자라면 저장은 됐지만 적립은 안 되고 부족액을 알린다.
                    if (\App\Services\BuyerCashService::routesSavingsThroughCash($vehicle->currency)) {
                        try {
                            app(\App\Services\BuyerCashService::class)->transferToSavings(
                                (int) $vehicle->buyer_id, $vehicle->currency, $depositAmt, $vehicle,
                                __('vehicle.panel.savings_from_cash_note', ['plate' => $vehicle->vehicle_number]),
                            );
                            $this->savings_deposit_str = '';
                        } catch (\DomainException $e) {
                            $this->dispatch('notify', message: __('vehicle.panel.savings_cash_short', ['msg' => $e->getMessage()]), type: 'error');
                        }
                    } else {
                        $vehicle->syncSavingsDeposit($depositAmt);
                        $this->savings_deposit_str = '';
                    }
                    unset($this->buyerSavingsBalance);   // computed 캐시 무효화 → 즉시 반영
                }
            }

            // 22-C-E 사용자 정정 (2026-05-20) — 2 항목 (계약금/매도비) PBP type별 sync.
            // 재무·admin 입력 (canConfirmFinance) — 각 _str 값과 type별 confirmed 합산 비교 후 변경분만 row 재생성.
            // confirmed_at SET row 잠금 우회 ($allowConfirmedMutation flag) — 2 항목은 분류 메타데이터.
            if (auth()->user()?->canConfirmFinance()) {
                $pbpTypeStrMap = [
                    'down' => $this->down_payment_str,
                    'selling_fee' => $this->selling_fee_payment_str,
                ];
                foreach ($pbpTypeStrMap as $type => $str) {
                    $newAmount = $str === '' ? 0.0 : (float) str_replace(',', '', $str);
                    // 2026-07-28 — 판매 4항목과 동일하게 이체 링크 행 제외 (현재 매입 선지급은
                    //   type='balance' 라 이 경로에 안 걸리지만, 유형이 바뀌어도 안전하도록 대칭 유지).
                    $existingSum = (float) $vehicle->purchaseBalancePayments()
                        ->where('type', $type)
                        ->whereNotNull('confirmed_at')
                        ->whereNull('transfer_id')
                        ->sum('amount');
                    if (abs($newAmount - $existingSum) < 0.01) {
                        continue;
                    }
                    PurchaseBalancePayment::$allowConfirmedMutation = true;
                    try {
                        \App\Support\PaymentAudit::deletingMany($vehicle->purchaseBalancePayments()
                            ->where('type', $type)->whereNotNull('confirmed_at')->whereNull('transfer_id')->get());
                        $vehicle->purchaseBalancePayments()
                            ->where('type', $type)
                            ->whereNotNull('confirmed_at')
                            ->whereNull('transfer_id')
                            ->delete();
                    } finally {
                        PurchaseBalancePayment::$allowConfirmedMutation = false;
                    }
                    if ($newAmount > 0) {
                        $vehicle->purchaseBalancePayments()->create([
                            'amount' => $newAmount,
                            'type' => $type,
                            'payment_date' => today(),
                            'confirmed_at' => now(),
                            'confirmed_by_user_id' => auth()->id(),
                            'note' => match ($type) {
                                'down' => '계약금',
                                'selling_fee' => '매도비',
                            },
                        ]);
                    }
                }
            }

            // 매입 잔금 동기화 (type='balance' default)
            // 22-C-light 후속 fix — Vehicle save 전 캡처한 $existingPurchaseIdsBefore 사용.
            // Vehicle::saved 자동 PBP Draft 는 existing 에 없으므로 삭제 대상 X (보호).
            $submittedPurchaseIds = collect($this->purchaseBalancePayments)->pluck('id')->filter()->toArray();
            // 2026-07-28 — 매입 선지급(이체)으로 생성된 매입 잔금은 append-only (판매 잔금 대칭).
            //   PBP 도 아래가 bulk 라 모델 가드를 안 태우므로 여기서 목록으로 제외해야 한다.
            $lockedPurchaseIds = PurchaseBalancePayment::where('vehicle_id', $vehicle->id)
                ->whereNotNull('transfer_id')->pluck('id')->toArray();
            \App\Support\PaymentAudit::deletingMany(PurchaseBalancePayment::whereIn('id', array_diff($existingPurchaseIdsBefore, $submittedPurchaseIds, $lockedPurchaseIds))->get());
            PurchaseBalancePayment::whereIn('id', array_diff($existingPurchaseIdsBefore, $submittedPurchaseIds, $lockedPurchaseIds))->delete();
            foreach ($this->purchaseBalancePayments as $row) {
                if (($row['amount'] ?? '') === '' && ($row['payment_date'] ?? '') === '') continue;
                $amt = $toInt($row['amount'] ?? '');
                $dt  = $toDate($row['payment_date'] ?? '');
                if (isset($row['id']) && $row['id']) {
                    if (in_array($row['id'], $lockedPurchaseIds)) continue;
                    $pbpNew = ['amount' => $amt, 'payment_date' => $dt, 'note' => $row['note'] ?? null];
                    \App\Support\PaymentAudit::updatingRow(PurchaseBalancePayment::find($row['id']), $pbpNew);   // bulk update — 훅 대신
                    PurchaseBalancePayment::where('id', $row['id'])->update($pbpNew);
                } else {
                    // 회의확장씬 #6 (2026-05-22) — canConfirmFinance 직접 추가 시 즉시 확정 (판매 잔금과 동일 정책).
                    $vehicle->purchaseBalancePayments()->create(array_merge([
                        'amount' => $amt,
                        'payment_date' => $dt,
                        'note' => $row['note'] ?? null,
                    ], $autoConfirmFields));
                }
            }

            // 매입 자동 PBP Draft 재조정 (2026-06-01) — 확정 입금과 중복되는 phantom 제거.
            // Vehicle::saved 훅은 $vehicle->update/create 시점(폼 동기화 前)에 전액 자동 Draft 를 만든다.
            // 같은 저장에서 계약금/잔금 확정 행이 추가되면 자동 Draft(전액, 대기)가 중복으로 남아
            // 재무처리 대기에 잔존(이중 계상 위험). 폼 동기화가 끝난 이 시점에 확정 합과 대조한다.
            //   - 확정 입금이 매입합계(매입가+매도비)를 전액 커버 → 자동 Draft 삭제
            //   - 일부만 커버 → 남은 미지급으로 축소 (confirmed_at=NULL 유지 = 대기)
            // 확정 입금이 0이면(순수 Draft) 손대지 않음 — 매입가 변경 시 영업이 수동 정정하는 현행 유지.
            $autoDraft = $vehicle->purchaseBalancePayments()
                ->whereNull('confirmed_at')
                ->where('note', PurchaseBalancePayment::AUTO_DRAFT_NOTE)
                ->first();
            if ($autoDraft) {
                // 확정 합산 필터는 미지급 accessor(getPurchaseUnpaidAmountAttribute, SKILLS §13 단일 출처)와 정합.
                // payment_date <= now() (NULL 자동 제외) → 미래일자 확정 입금은 미지급 정의와 동일하게 미반영.
                $confirmedOthers = (int) $vehicle->purchaseBalancePayments()
                    ->whereNotNull('confirmed_at')
                    ->where('payment_date', '<=', now())
                    ->sum('amount');
                if ($confirmedOthers > 0) {
                    $remaining = (int) ($vehicle->purchase_price + $vehicle->selling_fee) - $confirmedOthers;
                    if ($remaining <= 0) {
                        $autoDraft->delete();
                    } elseif ((int) $autoDraft->amount !== $remaining) {
                        $autoDraft->amount = $remaining;
                        $autoDraft->save();
                    }
                }
            }

            // ② 미수 매입 게이트 관리 승인 감사 기록 — 어떤 바이어·미수율 몇 %에 누가 왜 승인했는지 영구 보존.
            if ($this->purchaseGateApproved) {
                \App\Models\AuditLog::create([
                    'user_id' => auth()->id(),
                    'auditable_type' => Vehicle::class,
                    'auditable_id' => $vehicle->id,
                    'action' => 'purchase_gate_override',
                    'column_name' => 'buyer:'.($this->purchaseGateInfo['buyer'] ?? ''),
                    'old_value' => '미수율 '.($this->purchaseGateInfo['ratio'] ?? '').'% / 미수 ₩'.number_format((int) ($this->purchaseGateInfo['unpaid'] ?? 0)).' / '.($this->purchaseGateInfo['count'] ?? 0).'대',
                    'new_value' => $this->purchaseGateReason,
                    'ip_address' => request()->ip(),
                ]);
            }

            // 잔금 bulk delete/update는 모델 이벤트가 안 뜸 → 명시적으로 캐시 갱신
            $vehicle->refreshCaches();
            });
            if ($readjustSave) {   // 🔓 재조정 저장 끝 — 토큰을 여기서 한 번 지운다
                \Illuminate\Support\Facades\Cache::forget(Vehicle::ledgerUnlockCacheKey((int) $this->editingId));
            }
            Vehicle::$readjustSaveVehicleId = null;
        } catch (\App\Exceptions\StaleFormException $e) {
            // 옛 폼 (jin 2026-10-02) — 롤백됐고 아무것도 안 썼다. 안내한 뒤 패널을 **다시 열어** 남이 저장한 값을 보여준다
            //   (안 열면 같은 옛 폼으로 또 저장을 누른다). 사용자 입력은 사라진다 — 그게 중복보다 싸다.
            foreach ($newlyStoredPaths as $p) {
                Storage::disk(config('filesystems.vehicle_docs_disk'))->delete($p);
            }
            $this->dispatch('notify', message: $e->getMessage(), type: 'error');
            $this->openEdit($this->editingId);

            return;
        } catch (\DomainException $e) {
            // #1 (2026-05-20) — paid Settlement·SoD·회계 무결성 등 비즈니스 룰 위반.
            // 화이트스크린 대신 토스트로 사용자에게 사유 노출. 트랜잭션은 이미 rollback됨.
            foreach ($newlyStoredPaths as $p) {
                Storage::disk(config('filesystems.vehicle_docs_disk'))->delete($p);
            }
            $this->dispatch('notify', message: $e->getMessage(), type: 'error');

            return;
        } catch (\Illuminate\Database\QueryException $e) {
            // 안전망 (2026-07-08) — chk_sale_required 등 DB 제약 위반이 앞단 검증을 뚫고 온 경우.
            //   SQLSTATE/SQL 이 그대로 노출되는 500 Ignition 대신 친절 토스트 + 실제 원인은 로그.
            foreach ($newlyStoredPaths as $p) {
                Storage::disk(config('filesystems.vehicle_docs_disk'))->delete($p);
            }
            \Log::warning('Vehicle save QueryException', ['vehicle_id' => $this->editingId, 'sqlstate' => $e->getCode(), 'msg' => $e->getMessage()]);
            $this->dispatch('notify', message: __('vehicle.toast.db_constraint'), type: 'error');

            return;
        } catch (\Throwable $e) {
            // 트랜잭션 실패: 새로 저장된 파일 정리 후 재예외
            foreach ($newlyStoredPaths as $p) {
                Storage::disk(config('filesystems.vehicle_docs_disk'))->delete($p);
            }
            // 파일 저장 실패는 재시도로 풀리는 부류라 500 대신 안내한다(2026-08-10).
            //   ⚠️ 여기까지 왔다는 건 트랜잭션이 롤백됐다는 뜻 — **옛 파일은 그대로 남아 있다**.
            //      옛 파일 삭제는 아래 성공 경로에서만 실행되기 때문이다.
            if ($e instanceof \App\Exceptions\FileStoreFailedException) {
                \Log::warning('Vehicle save 파일 저장 실패', ['vehicle_id' => $this->editingId, 'target' => $e->target]);
                $this->dispatch('notify', message: __('vehicle.toast.file_store_failed'), type: 'error');

                return;
            }
            throw $e;
        }

        // 트랜잭션 성공: 옛 파일(교체·삭제 대상) 디스크에서 제거
        foreach ($pathsToDelete as $p) {
            Storage::disk(config('filesystems.vehicle_docs_disk'))->delete($p);
        }

        // 🧾 미수가 되살아났으면 확정 전 정산 정리 — 재무처리·채권관리와 같은 단일 출처.
        if ($this->editingId && $unpaidBefore <= 0 && $vehicle) {
            $r = $vehicle->reconcileSettlementsAfterUnpaidRevived();
            if ($r['removed'] > 0) {
                $this->dispatch('notify', message: __('transfer.msg.settlement_pending_removed', ['count' => $r['removed']]), type: 'warning');
            }
            if ($r['locked'] && (float) $vehicle->fresh()->sale_unpaid_amount > 0) {
                $this->dispatch('notify', message: __('transfer.msg.settlement_locked_warning'), type: 'warning');
            }
        }

        $this->clearDeregistrationDoc = false;
        $this->clearExportDeclarationDoc = false;
        $this->clearBlDoc = false;
        $this->clearCheckbill = false;

        // ② 미수 게이트 승인 플래그·정보 리셋 (다음 저장 시 재평가).
        $this->purchaseGateApproved = false;
        $this->purchaseGateReason = '';
        $this->purchaseGateInfo = [];

        // 큐 21 후속 — mismatch confirm flag 리셋 (다음 save 진입 시 재검사)
        $this->userConfirmedDocCheckMismatch = false;
        // 미래 날짜 확인 flag 리셋 (다음 save 진입 시 재검사, jin 2026-07-21)
        $this->userConfirmedFutureDates = false;
        $this->futureDates = [];

        $this->unsetComputedProperties();

        // 🪟 자기 저장 표식 — 이 저장과 겹쳐 나간 30초 점검이 「남이 먼저 저장」으로 오인하지 않게(syncWithRemote 주석).
        if ($vehicle && ! $wasCreating) {
            \Illuminate\Support\Facades\Cache::put($this->selfSaveKey(), [
                'vehicle' => $vehicle->id, 'fp' => $vehicle->editFingerprint(), 'keep' => (bool) $keepOpen,
            ], 120);
        }

        // 큐 6 H14 — 신규 차량 등록 시 다음 단계로 동선 안내.
        // 패널을 닫지 않고 방금 만든 차량을 다시 로드(openEdit)한 뒤,
        // 흐름도에서 첫 warn/pending/progress 노드의 탭으로 자동 전환 + 토스트로 사유 안내.
        // 수정 저장은 기존 close() 흐름 유지 (탭 자동 전환은 편집 중 사용자 흐름을 끊음).
        $nextStep = $wasCreating && $vehicle ? $this->resolveNextStep($vehicle->id) : null;

        if ($wasCreating && $nextStep) {
            $newId = $vehicle->id;
            // 큐 14-4-4 — openEdit() 진입 시 justCreatedId가 일치하면 보존되도록 먼저 set.
            $this->justCreatedId = $newId;
            $this->openEdit($newId);
            $this->dispatch('switch-tab', tab: $nextStep['tab']);
            $this->dispatch(
                'notify',
                message: __('vehicle.toast.created_next', ['label' => $nextStep['label'], 'reason' => $nextStep['reason']]),
                type: 'success',
            );
            return;
        }

        // "저장하고 계속" — 창을 닫지 않고 방금 저장한 차량을 재로드.
        //   openEdit 가 폼·스냅샷(총판매가·남은잔금·미납률 등)을 DB 최신값으로 다시 채우고, 내 편집잠금을 재획득한다.
        //   Alpine 탭 상태는 클라이언트 측이라 재로드에도 현재 탭 유지 (switch-tab 미발행).
        if ($keepOpen && $vehicle) {
            $this->openEdit($vehicle->id);
            $this->dispatch(
                'notify',
                message: $wasCreating ? __('vehicle.toast.created') : __('vehicle.toast.updated'),
                type: 'success',
            );

            return;
        }

        $this->close();
        session()->flash('success', $wasCreating ? __('vehicle.toast.created') : __('vehicle.toast.updated'));
    }

    /**
     * 큐 6 H14 — 신규 차량 등록 후 다음 단계 노드 산정.
     * progressFlow 순서대로 첫 번째 warn/pending/progress 노드 반환. disabled/done은 스킵.
     * 모든 비-done 노드가 disabled면 (헤이맨/카풀 채널 + 매입·말소·판매·입금 모두 done 등) null 반환.
     */
    private function resolveNextStep(int $vehicleId): ?array
    {
        $savedEditingId = $this->editingId;
        $this->editingId = $vehicleId;
        unset($this->progressFlow);
        $flow = $this->progressFlow;
        $this->editingId = $savedEditingId;
        unset($this->progressFlow);

        if (! $flow) {
            return null;
        }
        foreach ($flow as $node) {
            if (in_array($node['status'], ['warn', 'pending', 'progress'], true)) {
                return $node;
            }
        }
        return null;
    }

    // ── 삭제 사유 모달 (2026-07-08 jin) — 회계 연관 차량 삭제 시 사유 입력·AuditLog 강제 ──
    public bool $showDeleteGate = false;

    public ?int $deleteTargetId = null;

    public array $deleteTargetInfo = [];   // ['number','reason_ctx']

    public string $deleteReason = '';

    public function delete(int $id): void
    {
        $vehicle = Vehicle::findOrFail($id);

        // Review.md #4 (2026-06-09) — openEdit 와 동일 스코프 재인가.
        // 변경 액션은 읽기 진입과 별개로 매번 검사해야 IDOR(타 담당 차량 삭제) 차단.
        abort_unless(auth()->user()->canScopeVehicle($vehicle), 403, __('vehicle.toast.edit_own_only'));
        $this->assertEditable($id); // 동시 편집 잠금 — 누군가 편집 중인 차량은 삭제 차단

        // 회계 연관 차량(확정 잔금·정산) → 사유 모달. 권한을 모달 前에 검사(헛수고 방지).
        if ($vehicle->requiresDeleteReason()) {
            if ($vehicle->hasConfirmedPaymentLock() && ! auth()->user()->canAccessAdmin()) {
                $this->dispatch('notify', message: __('vehicle.delete_gate.admin_only'), type: 'error');

                return;
            }
            $this->deleteTargetId = $id;
            $this->deleteTargetInfo = [
                'number' => $vehicle->vehicle_number,
                'ctx' => $vehicle->hasConfirmedPaymentLock() ? __('vehicle.delete_gate.ctx_locked') : __('vehicle.delete_gate.ctx_settlement'),
            ];
            $this->deleteReason = '';
            $this->resetErrorBag(['deleteReason']);
            $this->showDeleteGate = true;

            return;
        }

        // 일반 차량 — 즉시 삭제 (사유 불필요).
        $this->performVehicleDelete($vehicle, null);
    }

    /** 회계 연관 차량 삭제 확정 — 사유 필수 + AuditLog. */
    public function confirmDeleteWithReason(): void
    {
        if (! $this->deleteTargetId) {
            return;
        }
        $this->validate(['deleteReason' => ['required', 'string', 'min:5', 'max:500']], [], [
            'deleteReason' => __('vehicle.delete_gate.reason'),
        ]);
        $vehicle = Vehicle::findOrFail($this->deleteTargetId);
        abort_unless(auth()->user()->canScopeVehicle($vehicle), 403, __('vehicle.toast.edit_own_only'));
        $this->assertEditable($this->deleteTargetId);

        $this->performVehicleDelete($vehicle, $this->deleteReason);
    }

    public function cancelDeleteGate(): void
    {
        $this->showDeleteGate = false;
        $this->deleteTargetId = null;
        $this->deleteReason = '';
        $this->deleteTargetInfo = [];
        $this->resetErrorBag(['deleteReason']);
    }

    private function performVehicleDelete(Vehicle $vehicle, ?string $reason): void
    {
        $vehicleId = $vehicle->id;
        $vehicleNumber = $vehicle->vehicle_number;
        try {
            $vehicle->delete();
        } catch (\DomainException $e) {
            // [관리] 등 권한 부족(재무확정 잔금 있는 차량은 admin/super만 삭제) → 500 Ignition 대신 토스트.
            $this->dispatch('notify', message: $e->getMessage(), type: 'error');

            return;
        }

        // 회계 연관 삭제는 사유·행위자 영구 기록.
        if ($reason !== null) {
            \App\Models\AuditLog::create([
                'user_id' => auth()->id(),
                'auditable_type' => Vehicle::class,
                'auditable_id' => $vehicleId,
                'action' => 'vehicle_deleted_with_reason',
                'column_name' => $vehicleNumber,
                'new_value' => $reason,
                'ip_address' => request()->ip(),
            ]);
        }

        $this->showDeleteGate = false;
        $this->deleteTargetId = null;
        $this->deleteReason = '';
        $this->deleteTargetInfo = [];
        $this->unsetComputedProperties();
        session()->flash('success', __('vehicle.deleted'));
    }

    // 2026-07-09 — 옛 G2 승인요청 모달/메서드 제거(ERP 죽은 락). 미수 바이어 신규거래는 미수 매입 게이트(②)가 담당.

    // 큐 19-C — 차량 간 자금 이체 요청 ────────────────────────────────

    /**
     * 자금 이체 요청 모달 열기. editingId 차량을 source로 가정.
     */
    public function openTransferRequestModal(): void
    {
        if ($this->editingId === null) {
            $this->dispatch('notify', message: __('vehicle.toast.save_first_transfer'), type: 'warning');

            return;
        }
        $ctx = $this->transferContext;
        if (! empty($ctx['pending'])) {
            $this->dispatch('notify', message: __('vehicle.toast.pending_transfer_exists'), type: 'warning');

            return;
        }
        if (! $ctx['eligible']) {
            $this->dispatch('notify', message: $ctx['reason'], type: 'warning');

            return;
        }
        $this->transferTargetVehicleId = '';
        $this->transferAmountStr = '';
        $this->transferReason = '';
        $this->transferNotes = '';
        $this->resetErrorBag(['transferTargetVehicleId', 'transferAmountStr', 'transferReason']);
        $this->showTransferRequestModal = true;
    }

    public function closeTransferRequestModal(): void
    {
        $this->resetTransferRequestForm();
    }

    /**
     * 자금 이체 요청 제출 → InterVehicleTransferService::request() 호출.
     * 안전 가드 5종 (동일 바이어·동일 currency·ratio≤0.5·금액 한도·paid Settlement 없음)은
     * service 내부에서 재검증. UI는 사용자 입력만 검증.
     */
    public function submitTransferRequest(InterVehicleTransferService $service): void
    {
        if ($this->editingId === null) {
            return;
        }
        $this->validate([
            'transferTargetVehicleId' => ['required', 'integer'],
            'transferAmountStr' => ['required', 'string'],
            'transferReason' => ['required', 'string', 'min:5'],
        ], [
            'transferTargetVehicleId.required' => __('vehicle.valmsg.transfer_target_required'),
            'transferAmountStr.required' => __('vehicle.valmsg.transfer_amount_required'),
            'transferReason.required' => __('vehicle.valmsg.approval_reason_required'),
            'transferReason.min' => __('vehicle.valmsg.reason_min5'),
        ]);

        $source = Vehicle::find($this->editingId);
        $target = Vehicle::find((int) $this->transferTargetVehicleId);
        $amount = (float) str_replace(',', '', $this->transferAmountStr);

        if (! $source || ! $target) {
            $this->dispatch('notify', message: __('vehicle.toast.transfer_vehicle_not_found'), type: 'warning');

            return;
        }

        try {
            $service->request(
                source: $source,
                target: $target,
                amount: $amount,
                requester: auth()->user(),
                reason: trim($this->transferReason),
                notes: trim($this->transferNotes) ?: null,
            );
        } catch (\DomainException $e) {
            $this->addError('transferAmountStr', $e->getMessage());

            return;
        }

        $this->dispatch('notify', message: __('vehicle.toast.transfer_sent'), type: 'success');
        $this->resetTransferRequestForm();
    }

    // 큐 19-E — 이체 취소(void) 요청 ────────────────────────────────

    public function openTransferVoidModal(int $transferId): void
    {
        $transfer = InterVehicleTransfer::find($transferId);
        if (! $transfer || $transfer->status !== InterVehicleTransfer::STATUS_EXECUTED) {
            $this->dispatch('notify', message: __('vehicle.toast.void_only_executed'), type: 'warning');

            return;
        }
        $this->voidTransferId = $transferId;
        $this->voidReason = '';
        $this->resetErrorBag('voidReason');
        $this->showTransferVoidModal = true;
    }

    public function closeTransferVoidModal(): void
    {
        $this->resetTransferVoidForm();
    }

    public function submitTransferVoidRequest(InterVehicleTransferService $service): void
    {
        if ($this->voidTransferId === null) {
            return;
        }
        $this->validate([
            'voidReason' => ['required', 'string', 'min:5'],
        ], [
            'voidReason.required' => __('vehicle.valmsg.void_reason_required'),
            'voidReason.min' => __('vehicle.valmsg.reason_min5'),
        ]);

        $transfer = InterVehicleTransfer::find($this->voidTransferId);
        if (! $transfer) {
            $this->dispatch('notify', message: __('vehicle.toast.transfer_not_found'), type: 'warning');

            return;
        }

        $submittedTransferId = $this->voidTransferId;

        try {
            $service->voidRequest($transfer, auth()->user(), trim($this->voidReason));
        } catch (\DomainException $e) {
            $this->addError('voidReason', $e->getMessage());

            return;
        }

        // 잔금 row의 transfer 메타를 즉시 갱신 (DB 재쿼리 없이 메모리에서)
        // → 모달 닫힘과 동시에 amber 박스 + "취소 요청 중" 시각화
        foreach ($this->finalPayments as $idx => $row) {
            if (! empty($row['transfer']) && (int) ($row['transfer']['id'] ?? 0) === $submittedTransferId) {
                $this->finalPayments[$idx]['transfer']['pending_void'] = true;
                $this->finalPayments[$idx]['transfer']['can_void'] = false;
            }
        }

        $this->dispatch('notify', message: __('vehicle.toast.void_sent'), type: 'success');
        $this->resetTransferVoidForm();
    }

    /**
     * 자금 이체 가능성·한도·후보 차량 산출.
     * eligible 조건:
     *   - editingId 있음 + source 차량 존재
     *   - source.unpaid_ratio ≤ 0.5 (50% 이상 받음)
     *   - source.buyer_id 있음
     *   - source/target에 paid Settlement 없음
     *   - 후보 차량 ≥ 1 (동일 buyer + 동일 currency + 자신 제외 + paid Settlement 없음)
     *
     * 추가 메타 (큐 19-C 보강 — 2026-05-15):
     *   - pending: pending인 InterVehicleTransfer 1건 정보 (있으면 amber 박스 + 버튼 비활성)
     *   - lastDecided: 가장 최근 결정된 ApprovalRequest 1건 (status=approved/rejected/cancelled),
     *     pending이 있으면 노출 안 함. 사용자가 마지막 처리 결과를 한눈에 확인 가능.
     */
    #[Computed]
    public function transferContext(): array
    {
        $base = ['eligible' => false, 'reason' => '', 'received' => 0.0, 'limit' => 0.0, 'candidates' => collect(),
            'pending' => null, 'lastDecided' => null];
        if ($this->editingId === null) {
            $base['reason'] = '차량 저장 후 이용 가능합니다.';

            return $base;
        }
        $source = Vehicle::find($this->editingId);
        if (! $source) {
            return $base;
        }

        // 최근 ApprovalRequest 조회 (이 차량이 source인 transfer 관련)
        $recentRequests = ApprovalRequest::where('action_type', ApprovalRequest::TYPE_INTER_VEHICLE_TRANSFER)
            ->where('target_type', Vehicle::class)
            ->where('target_id', $source->id)
            ->orderByDesc('created_at')
            ->take(5)
            ->get();

        // 큐 19-G — InterVehicleTransfer 기준 미처리 상태 차단 (회의록 부록 A Step 4 발견 버그).
        // pending / approved_awaiting_finance / voided_awaiting_finance 중 연결된 ApprovalRequest가
        // 활성(pending/approved)인 것만 차단. rejected/cancelled는 stale 처리.
        $inProgressTransfer = InterVehicleTransfer::where('source_vehicle_id', $source->id)
            ->whereIn('status', [
                InterVehicleTransfer::STATUS_PENDING,
                InterVehicleTransfer::STATUS_APPROVED_AWAITING_FINANCE,
                InterVehicleTransfer::STATUS_VOIDED_AWAITING_FINANCE,
            ])
            ->whereHas('approvalRequest', fn ($q) => $q->whereIn('status', [
                ApprovalRequest::STATUS_PENDING,
                ApprovalRequest::STATUS_APPROVED,
            ]))
            ->latest('id')
            ->first();

        $pendingReq = $recentRequests->firstWhere('status', ApprovalRequest::STATUS_PENDING);
        if ($pendingReq) {
            $p = $pendingReq->payload ?? [];
            $base['pending'] = [
                'approval_request_id' => $pendingReq->id,
                'target_vehicle_number' => $p['target_vehicle_number'] ?? '#'.($p['target_vehicle_id'] ?? '?'),
                'amount' => (float) ($p['amount'] ?? 0),
                'currency' => $p['currency'] ?? $source->currency,
                'created_at' => $pendingReq->created_at,
                'reason' => $pendingReq->reason,
            ];
        }

        // 큐 19-I — transfer + void 결정 중 가장 최근(decided_at) 1건만 lastDecided 로 표시.
        // 19-C 보강 #2 "혼란 없이 최신 상태" 일관성 — 사용자 결정 2026-05-16.
        // type 필드로 view 분기 ('transfer' 5상태 / 'void' rejected·cancelled).
        if (! $pendingReq) {
            $transferDecided = $recentRequests->first(fn ($r) => in_array($r->status, [
                ApprovalRequest::STATUS_APPROVED,
                ApprovalRequest::STATUS_REJECTED,
                ApprovalRequest::STATUS_CANCELLED,
            ], true));

            $transferIds = InterVehicleTransfer::where('source_vehicle_id', $source->id)->pluck('id');
            $voidDecided = $transferIds->isNotEmpty()
                ? ApprovalRequest::where('action_type', ApprovalRequest::TYPE_INTER_VEHICLE_TRANSFER_VOID)
                    ->where('target_type', InterVehicleTransfer::class)
                    ->whereIn('target_id', $transferIds)
                    ->whereIn('status', [
                        ApprovalRequest::STATUS_APPROVED,
                        ApprovalRequest::STATUS_REJECTED,
                        ApprovalRequest::STATUS_CANCELLED,
                    ])
                    ->orderByDesc('decided_at')
                    ->first()
                : null;

            // decided_at 가장 늦은 1건 선택
            $mostRecent = collect([$transferDecided, $voidDecided])
                ->filter()
                ->sortByDesc(fn ($r) => $r->decided_at?->timestamp ?? 0)
                ->first();

            // 큐 19-J — void approved 인 경우 transferDecided 로 fallback.
            // transfer.status 가 voided / voided_awaiting_finance 로 변하므로
            // transferDecided 의 'approved:voided*' 5상태 분기로 표시하는 것이 정확.
            // (void approved 메타를 별도로 보여줄 필요 없음 — transfer 5상태가 이미 의미 포함)
            //
            // 큐 19-L — 단 void approved + transfer.void_finance_rejected_at IS NOT NULL 인 경우
            // "재무가 취소 거부" 케이스. transfer.status 는 executed 로 복귀했지만 void 시도가
            // 거부됐다는 정보가 의미 있음 → fallback 우회, voidDecided 그대로 'void:finance_rejected' 분기.
            if ($mostRecent
                && $mostRecent->action_type === ApprovalRequest::TYPE_INTER_VEHICLE_TRANSFER_VOID
                && $mostRecent->status === ApprovalRequest::STATUS_APPROVED
                && $transferDecided) {
                $voidTransfer = InterVehicleTransfer::find($mostRecent->target_id);
                if (! $voidTransfer || $voidTransfer->void_finance_rejected_at === null) {
                    $mostRecent = $transferDecided;
                }
            }

            if ($mostRecent && $mostRecent->action_type === ApprovalRequest::TYPE_INTER_VEHICLE_TRANSFER) {
                $p = $mostRecent->payload ?? [];
                $relatedTransfer = InterVehicleTransfer::where('approval_request_id', $mostRecent->id)
                    ->with(['financeConfirmer', 'financeRejecter'])->first();
                $base['lastDecided'] = [
                    'type' => 'transfer',
                    'approval_request_id' => $mostRecent->id,
                    'status' => $mostRecent->status,
                    'target_vehicle_number' => $p['target_vehicle_number'] ?? '#'.($p['target_vehicle_id'] ?? '?'),
                    'amount' => (float) ($p['amount'] ?? 0),
                    'currency' => $p['currency'] ?? $source->currency,
                    'decision_note' => $mostRecent->decision_note,
                    'decided_at' => $mostRecent->decided_at,
                    'approver_name' => $mostRecent->approver?->name,
                    // 큐 19-F — transfer 5상태 분기를 위한 메타 부착
                    'transfer_status' => $relatedTransfer?->status,
                    'finance_confirmer_name' => $relatedTransfer?->financeConfirmer?->name,
                    'confirmed_at' => $relatedTransfer?->confirmed_at,
                    'finance_note' => $relatedTransfer?->finance_note,
                    // 큐 19-K — finance_rejected 분기 메타
                    'finance_rejecter_name' => $relatedTransfer?->financeRejecter?->name,
                    'finance_rejected_at' => $relatedTransfer?->finance_rejected_at,
                    'finance_reject_reason' => $relatedTransfer?->finance_reject_reason,
                ];
            } elseif ($mostRecent && $mostRecent->action_type === ApprovalRequest::TYPE_INTER_VEHICLE_TRANSFER_VOID) {
                $p = $mostRecent->payload ?? [];
                $voidTransfer = InterVehicleTransfer::with('financeVoidRejecter')
                    ->find($p['transfer_id'] ?? $mostRecent->target_id);
                $base['lastDecided'] = [
                    'type' => 'void',
                    'approval_request_id' => $mostRecent->id,
                    'status' => $mostRecent->status,
                    'transfer_id' => $p['transfer_id'] ?? $mostRecent->target_id,
                    'target_vehicle_number' => $p['target_vehicle_number'] ?? '#'.($p['target_vehicle_id'] ?? '?'),
                    'amount' => (float) ($p['amount'] ?? 0),
                    'currency' => $p['currency'] ?? $source->currency,
                    'decision_note' => $mostRecent->decision_note,
                    'reason' => $mostRecent->reason,
                    'decided_at' => $mostRecent->decided_at,
                    'approver_name' => $mostRecent->approver?->name,
                    // 큐 19-L — void 재무 거부 메타
                    'void_finance_rejecter_name' => $voidTransfer?->financeVoidRejecter?->name,
                    'void_finance_rejected_at' => $voidTransfer?->void_finance_rejected_at,
                    'void_finance_reject_reason' => $voidTransfer?->void_finance_reject_reason,
                ];
            }
        }

        if ($source->buyer_id === null) {
            $base['reason'] = '바이어가 지정된 차량만 자금 이체 가능합니다.';

            return $base;
        }

        // 큐 19-G — 미처리 transfer 있으면 신규 요청 차단 (한도 이중 부과 방지).
        // lastDecided 박스가 이미 상태 표시하지만, 일반 이체 박스도 reason으로 한 번 더 안내.
        if ($inProgressTransfer) {
            $label = InterVehicleTransfer::STATUSES[$inProgressTransfer->status] ?? $inProgressTransfer->status;
            $base['reason'] = "미처리 자금 이체가 있습니다 ({$label}). 처리 완료/거부 후 재시도하세요.";

            return $base;
        }

        $ratio = $source->unpaid_ratio;
        if ($ratio === null || $ratio > 0.5) {
            $pct = $ratio === null ? '—' : round($ratio * 100, 1).'%';
            $base['reason'] = "출처 차량에 50% 이상 입금되어야 합니다 (현재 미수율 {$pct}).";

            return $base;
        }
        if ($source->settlements()->where('settlement_status', 'paid')->exists()) {
            $base['reason'] = '출처 차량에 paid 정산이 있어 이체할 수 없습니다.';

            return $base;
        }
        $received = (float) $source->sale_total_amount - (float) $source->sale_unpaid_amount;
        $limit = round(max(0.0, $received) * 0.5, 2);

        // 후보 차량 — 동일 buyer, 동일 currency, paid Settlement 없음, 자신 제외
        $candidates = Vehicle::where('buyer_id', $source->buyer_id)
            ->where('currency', $source->currency)
            ->where('id', '!=', $source->id)
            ->whereNull('deleted_at')
            ->whereDoesntHave('settlements', fn ($q) => $q->where('settlement_status', 'paid'))
            ->orderBy('vehicle_number')
            ->get(['id', 'vehicle_number', 'sale_price', 'sale_unpaid_amount_krw_cache']);

        if ($candidates->isEmpty()) {
            $base['reason'] = '동일 바이어 + 동일 통화의 다른 차량이 없습니다.';
            $base['received'] = $received;
            $base['limit'] = $limit;

            return $base;
        }

        $base['eligible'] = true;
        $base['received'] = $received;
        $base['limit'] = $limit;
        $base['candidates'] = $candidates;

        return $base;
    }

    // 2026-07-09 — 옛 G2 배너 computed(sameBuyerOverlap) 제거. 미수 바이어 신규거래는 미수 매입 게이트(②)가 담당.

    public function lookupNiceApi(): void
    {
        // NICE 1단계가 소유자명 필수 — 차량번호만 있고 소유자명 비면 안내 후 중단.
        if (empty(trim($this->vehicle_number))) {
            return;
        }
        if (empty(trim($this->nice_reg_owner_name))) {
            $this->dispatch('notify', message: __('vehicle.toast.nice_need_owner'), type: 'warning');

            return;
        }

        $result = NiceApiService::fromConfig()->lookupVehicle(
            trim($this->vehicle_number),
            trim($this->nice_reg_owner_name),
        );

        // null = 엔드포인트 미설정(수동 입력 모드) / success=false = 조회 실패(미들웨어 원문 메시지 노출)
        if ($result === null) {
            $this->dispatch('notify', message: __('vehicle.toast.nice_not_configured'), type: 'warning');

            return;
        }
        if (($result['success'] ?? false) !== true) {
            // 미들웨어 실제 사유 노출 (예: "소유주명이 일치하지 않습니다 E901") — 실패를 명확히 인지.
            $this->dispatch('notify', message: $result['message'] ?? __('vehicle.toast.nice_failed'), type: 'error');

            return;
        }

        foreach ($result['registration'] ?? [] as $key => $value) {
            $prop = $key.'_str';
            if (property_exists($this, $prop)) {
                $this->$prop = (string) $value;
            } elseif (property_exists($this, $key)) {
                $this->$key = (string) $value;
            }
        }
        foreach ($result['spec'] ?? [] as $key => $value) {
            $prop = $key.'_str';
            if (property_exists($this, $prop)) {
                $this->$prop = (string) $value;
            } elseif (property_exists($this, $key)) {
                $this->$key = (string) $value;
            }
        }

        // 응답 원본 보존 — 저장 시 nice_raw 로 기입 (미매핑 필드 재조회 없이 활용).
        $this->niceRaw = $result['raw'] ?? [];

        // 성공 토스트 — 조회 성공/실패를 사용자가 명확히 인지하도록(저장 전 단계라 헷갈리기 쉬움).
        $count = count($result['registration'] ?? []) + count($result['spec'] ?? []);
        $this->dispatch('notify', message: __('vehicle.toast.nice_success', ['count' => $count]), type: 'success');
    }

    /**
     * 바이어 현금 잔액 (jin 2026-09-04) — 기획 docs/design/buyer-cash-ledger.md
     *
     * 판매잔금이 이 금액 안에서만 들어가므로 **저장을 누르기 전에** 보여준다.
     * 🚫 조건 판정을 여기 옮겨 적지 말 것 — BuyerCashService::gated 단일 출처를 그대로 쓴다
     *    (갈리면 「안내는 없는데 저장이 막히는」 형태가 된다).
     * 반환 null = 이 차량은 게이트 대상이 아님(토글 OFF · KRW · 바이어 없음 등) → 아무것도 안 그린다.
     */
    #[Computed]
    public function buyerCashStatus(): ?array
    {
        if (! $this->editingId) {
            return null;
        }
        $vehicle = \App\Models\Vehicle::find($this->editingId);
        if (! $vehicle) {
            return null;
        }

        $service = app(\App\Services\BuyerCashService::class);
        // 실제 잔금 행이 아니라 "이 차량에 지금 잔금을 넣는다면" 을 물어보는 것이라
        //   판정용 임시 인스턴스를 만들어 같은 gated() 를 통과시킨다.
        $probe = new \App\Models\FinalPayment(['vehicle_id' => $vehicle->id, 'type' => 'balance', 'amount' => 0]);
        $probe->setRelation('vehicle', $vehicle);
        if (! $service->gated($probe)) {
            return null;
        }

        return [
            'buyer' => $vehicle->buyer?->name ?? '-',
            'currency' => $vehicle->currency,
            'available' => $service->availableFor($vehicle),
        ];
    }

    public function addFinalPayment(): void
    {
        // 회의확장씬 #7 (2026-05-22) — 잔금 추가 시 차량 currency 의 실시간 환율 자동 기입.
        // KRW: 1.0 / 외화: ExchangeRateService::getRate (실패 시 빈 값 → 수동 입력 fallback).
        // payment_date 도 today 자동 (입금 날짜 = 추가 시점 자연).
        $autoRate = '';
        if ($this->currency === 'KRW') {
            $autoRate = '1';
        } elseif (\App\Models\Setting::paymentRateAutoActive()) {
            // 💱 2026-11-17 — 자동 기록 기간엔 입금일 전날 마감(저장 때 서버가 다시 정한다 — 여기 값은 미리보기).
            $autoRate = (string) (\App\Models\FinalPayment::autoRateFields($this->currency, today()->toDateString())['exchange_rate'] ?? '');
        } else {
            $rate = app(\App\Services\ExchangeRateService::class)->getRate($this->currency);
            if ($rate !== null) {
                $autoRate = (string) $rate;
            }
        }

        $this->finalPayments[] = [
            'id' => null,
            'amount' => '',
            'exchange_rate' => $autoRate,
            'payment_date' => today()->toDateString(),
            'note' => '',
        ];
    }
    public function removeFinalPayment(int $idx): void
    {
        unset($this->finalPayments[$idx]);
        $this->finalPayments = array_values($this->finalPayments);
        // 전시문 staged 버퍼도 같은 idx 축으로 재정렬 (행 삭제 후 idx 어긋남 방지, jin 2026-07-20).
        unset($this->finalPaymentProofFiles[$idx], $this->clearFinalPaymentProofs[$idx]);
        $this->finalPaymentProofFiles = array_values($this->finalPaymentProofFiles);
        $this->clearFinalPaymentProofs = array_values($this->clearFinalPaymentProofs);
    }

    /** 발송 행 추가 — 구분(ems/dhl)은 눌린 섹션이 정한다. 접수일은 오늘로 두면 대개 맞다. */
    public function addShipment(string $carrier): void
    {
        $this->shipments[] = [
            'id' => null,
            'carrier' => \App\Models\VehicleShipment::normalizeCarrier($carrier),
            'tracking_no' => '',
            'fee' => '',
            'sent_date' => today()->toDateString(),
        ];
    }

    public function removeShipment(int $idx): void
    {
        unset($this->shipments[$idx]);
        $this->shipments = array_values($this->shipments);
    }

    /** 전시문 업로드 검증 (선택 즉시) — 이미지·PDF·문서, 최대 10MB. */
    public function updatedFinalPaymentProofFiles(): void
    {
        $this->validate([
            'finalPaymentProofFiles.*' => ['file', 'mimes:jpeg,jpg,png,gif,webp,bmp,pdf,xlsx,xls,csv,docx,doc,hwp,hwpx,txt', 'max:10240'],
        ]);
    }

    /** 기존 전시문 삭제 staged (save 시 실제 삭제). */
    public function removeFinalPaymentProof(int $idx): void
    {
        $this->clearFinalPaymentProofs[$idx] = true;
        unset($this->finalPaymentProofFiles[$idx]);
    }

    /** 잔금 row 전시문 sync — save 트랜잭션 내부 호출. proof_path 는 회계 잠금 대상 아님. */
    private function syncFinalPaymentProof(int $fpId, int $idx, ?string $existingPath, int $vehicleId, array &$newlyStoredPaths, array &$pathsToDelete): void
    {
        if (! empty($this->clearFinalPaymentProofs[$idx])) {
            if ($existingPath) {
                $pathsToDelete[] = $existingPath;
                if ($fpRow = FinalPayment::find($fpId)) {
                    \App\Models\AuditLog::recordChange($fpRow, 'proof_path', $existingPath, null);
                }   // bulk update — 훅 대신(2026-10-23)
                FinalPayment::where('id', $fpId)->update(['proof_path' => null]);
            }

            return;
        }
        $file = $this->finalPaymentProofFiles[$idx] ?? null;
        if ($file) {
            // 원본 파일명 보존(사용자가 무엇을 올렸는지 목록에서 바로 보이도록). fpId 폴더로 격리.
            $safeName = preg_replace('/[^\p{L}\p{N}._-]+/u', '_', basename($file->getClientOriginalName())) ?: 'proof';
            $path = $file->storeAs("vehicles/{$vehicleId}/payment-proofs/{$fpId}", $safeName, config('filesystems.vehicle_docs_disk'));
            // 🚨 실패하면 false 다. 그대로 두면 proof_path 에 빈 값이 들어가고, 아래 `!==` 가 참이라
            //   **멀쩡하던 옛 증빙까지 삭제 목록**에 올라간다. 끊어서 트랜잭션을 되돌린다.
            // exists() 까지 보는 이유 = SKILLS §8 #47-B.
            if (! $path || ! Storage::disk(config('filesystems.vehicle_docs_disk'))->exists($path)) {
                throw new \App\Exceptions\FileStoreFailedException('payment_proof');
            }
            $newlyStoredPaths[] = $path;
            if ($existingPath && $existingPath !== $path) {
                $pathsToDelete[] = $existingPath;   // 교체(이름 다름) 시 옛 파일 정리. 같은 이름=덮어씀이라 삭제 안 함.
            }
            if ($existingPath !== $path) {
                if ($fpRow = FinalPayment::find($fpId)) {
                    \App\Models\AuditLog::recordChange($fpRow, 'proof_path', $existingPath, $path);
                }   // bulk update — 훅 대신(2026-10-23)
            }
            FinalPayment::where('id', $fpId)->update(['proof_path' => $path]);
        }
    }

    /**
     * 잔금 날짜 변경 시 그 날짜의 마감환율 자동 기입 (2026-07-13).
     *   - 미확정(confirmed_at 없음) 행 + 외화만. 확정 잔금은 소급 방지로 자동채움 안 함.
     *   - 오늘/미래 = 실시간 네이버(이력 미보유), 과거 = daily_exchange_rates 마감환율(주말=직전영업일).
     *   - 조회 실패/미보유(4월 이전·미보유 통화) = 기존값 유지(수기입력).
     */
    public function updatedFinalPayments($value, $key): void
    {
        if ($this->currency === 'KRW' || ! str_ends_with((string) $key, '.payment_date')) {
            return;
        }
        $idx = (int) explode('.', (string) $key)[0];
        $row = $this->finalPayments[$idx] ?? null;
        if (! $row || ! empty($row['confirmed_at'])) {
            return;   // 확정 잔금은 자동채움 X (2차 정산 소급 방지)
        }
        $date = trim((string) $value);
        if ($date === '') {
            return;
        }

        $service = app(\App\Services\ExchangeRateService::class);
        $rate = \App\Models\Setting::paymentRateAutoActive()
            ? (\App\Models\FinalPayment::autoRateFields($this->currency, $date)['exchange_rate'] ?? null)   // 💱 자동 기록 기간 = 전날 마감(2026-11-17)
            : ($date >= today()->toDateString()
                ? $service->getRate($this->currency)                         // 오늘/미래 = 실시간
                : $service->getRateForDate($this->currency, $date));         // 과거 = 마감환율 이력
        if ($rate !== null) {
            $this->finalPayments[$idx]['exchange_rate'] = (string) $rate;
        }
    }

    public function addPurchasePayment(): void
    {
        $this->purchaseBalancePayments[] = ['id' => null, 'amount' => '', 'payment_date' => '', 'note' => ''];
    }
    public function removePurchasePayment(int $idx): void
    {
        unset($this->purchaseBalancePayments[$idx]);
        $this->purchaseBalancePayments = array_values($this->purchaseBalancePayments);
    }

    private function resetForm(): void
    {
        $defaults = [
            'vehicle_number','brand','model_type','color','year_str','cc_str','weight_kg_str','mileage_str',
            'nice_reg_vin','nice_reg_engine_no','nice_reg_fuel_type','nice_reg_use_type','nice_reg_vehicle_form',
            'nice_reg_first_date','nice_reg_date','nice_reg_owner_name','nice_reg_owner_addr','nice_reg_owner_rrn',
            'nice_reg_max_load_str','nice_reg_passengers_str',
            'remitter_name','remitter_id',
            'nice_spec_maker','nice_spec_model','nice_spec_year','nice_spec_displacement_str',
            'nice_spec_length_str','nice_spec_width_str',
            'nice_spec_height_str','nice_spec_curb_weight_str','nice_spec_fuel_efficiency',
            'nice_spec_control_no','nice_spec_form_name','nice_spec_max_power','nice_spec_cylinders_str','nice_inspection_start','nice_inspection_end',
            'purchase_date','salesman_id_str','purchase_from','purchase_registration_type','purchase_evidence_subtype','is_dealer_purchase','is_deposit_purchase','is_unsecured_down','buyer_undecided','deal_type','has_mortgage',
            'purchase_seller_bank','purchase_seller_account','purchase_seller_holder','purchase_bank_memo',
            'purchase_fee_bank','purchase_fee_account','purchase_fee_holder',
            'purchase_price_str','selling_fee_str',
            'cost_deregistration_str','cost_license_str','cost_towing_str','cost_carry_str',
            'cost_shoring_str','cost_insurance_str','cost_transfer_str','cost_parking_str','cost_extra1_str','cost_extra2_str',
            'cost_inspection_str','cost_performance_str','cost_repair_str','cost_advertising_str','parts_amount_str','purchase_vat_amount_str',
            'down_payment_str','selling_fee_payment_str','purchase_remittance_memo','registration_number','reg_cert_number','deregistration_date','deregistrationBuyerPhone',
            'sale_date','exchange_rate_str','buyer_id_str','consignee_id_str',
            'sale_price_str','tax_dc_str','commission_str','transport_fee_str','transport_fee_usd_str','auto_loading_str',
            'sale_other_costs_str','savings_used_str','claim_used_str','savings_deposit_str',
            'deposit_down_payment_str','interim_payment_str','advance_payment1_str','fee_str',
            'export_buyer_id_str','export_consignee_id_str','forwarding_company_id_str',
            'export_declaration_amount_str','export_declaration_number','shipping_date','eta_date','shipping_method','port_of_loading',
            'incoterms','discharge_port_id_str',
            'bl_buyer_id_str','bl_consignee_id_str','bl_number','container_number',
            'bl_loading_location','vessel_name','bl_issue_date','document_deadline_date',
            'dhl_recipient_name','dhl_recipient_address','dhl_recipient_phone',
            'dhl_sender_name','dhl_sender_address','dhl_weight_str','dhl_dimensions','memo',
        ];
        foreach ($defaults as $prop) $this->$prop = '';

        // 저장 후 표시용 요약 스냅샷(수정 불가 박스) — openEdit 에서만 채워지므로 신규 등록 전 초기화 필수.
        // 누락 시 직전 편집 차량의 총매입액·총판매가·미지급이 신규 등록 화면에 잔존(jin 2026-07-14).
        // openEdit 은 매번 panel* 전부 재대입하므로 편집 표시엔 영향 없음.
        $this->panelUnpaidRatio = $this->panelSaleTotal = $this->panelSaleUnpaid = null;
        $this->panelPurchaseTotal = $this->panelPurchasePaid = $this->panelPurchaseUnpaid = null;
        $this->panelPurchasePriceTotal = $this->panelPurchasePricePaid = null;
        $this->panelSellingFeeTotal = $this->panelSellingFeePaid = null;

        $this->niceRaw = [];
        // 2026-07-28 — 이체 유입 보조표시는 openEdit 에서만 채워짐. 신규 등록 화면에 직전 차량분 잔존 방지.
        $this->transferAppliedByType = [];
        // 신규 등록은 불러온 값이 없다 — 비워야 「사람이 입력한 값」으로 정상 판정된다(2026-09-11).
        $this->loadedPaymentBreakdown = [];
        $this->sales_channel = 'export';
        $this->currency = 'USD';
        $this->is_deregistered = $this->is_export_cleared = false;
        $this->deposit_purchase_state = null;   // 신규 등록 패널에 이전 편집 차의 보증금 마커 잔상 방지 (2026-07-23)
        $this->cancelStatus = 'none';
        $this->cancelShortfallKrw = 0;
        $this->cancelStatusLabel = '';
        $this->dhl_request = false;
        $this->shipments = [];
        $this->finalPayments = $this->purchaseBalancePayments = [];
        $this->deregistrationDocFile = $this->exportDeclarationDocFile = $this->blDocFile = $this->checkbillFile = null;
        $this->deregistration_document_path = $this->export_declaration_document_path = $this->bl_document_path = $this->checkbill_document_path = '';
        $this->clearDeregistrationDoc = $this->clearExportDeclarationDoc = $this->clearBlDoc = $this->clearCheckbill = false;
        $this->photoFiles = $this->photoUpload = $this->existingPhotos = $this->deletePhotoIds = [];
        $this->shipPhotoFiles = $this->shipPhotoUpload = $this->existingShipPhotos = $this->deleteShipPhotoIds = [];
    }

    private function unsetComputedProperties(): void
    {
        unset($this->vehicles);
    }
}; ?>

{{-- UX #6 (2026-05-20) — wire:poll.30s — 사이드바 뱃지 + 페이지 데이터 30초 자동 갱신.
     🚨 2026-09-12 — 폴링은 **이 한 곳뿐**이고 `tick()` 이 편집 중이면 하트비트까지 겸한다.
     예전엔 패널 안에 `wire:poll.30s="heartbeat"` 가 **따로** 있었는데, 같은 컴포넌트라
     **둘 다 전체를 다시 그렸다**(패널 열어두면 30초마다 11,500줄 렌더 ×2).
     🚫 속성을 `@if` 로 갈아끼우지 말 것 — 갈리는 자리는 `tick()` 이다(그 메서드 주석 참조). --}}
<div wire:poll.30s="tick">
{{-- ── 플래시 메시지 ────────────────────────────────────────────── --}}
@if(session('success'))
    <div x-data="{ show: true }" x-show="show" x-init="setTimeout(() => show = false, 3000)"
         class="fixed top-4 right-4 z-50 rounded-lg bg-green-600 px-4 py-3 text-sm text-white shadow-lg">
        {{ session('success') }}
    </div>
@endif
@if(session('notice'))
    <div x-data="{ show: true }" x-show="show" x-init="setTimeout(() => show = false, 4000)"
         class="fixed top-4 right-4 z-50 rounded-lg bg-amber-500 px-4 py-3 text-sm text-white shadow-lg">
        {{ session('notice') }}
    </div>
@endif

{{-- 토스트 리스너는 layouts/app/sidebar.blade.php 에 글로벌 추출됨 --}}

<div class="flex h-full flex-col gap-4 p-3 md:p-6">

{{-- ── 페이지 헤더 ─────────────────────────────────────────────── --}}
<div class="flex items-center justify-between">
    <div>
        <h1 class="text-xl font-bold text-gray-800">{{ __('vehicle.title') }}</h1>
        @php $itemCnt = $this->itemCount; @endphp
        <p class="mt-0.5 text-xs text-gray-500" data-vehicle-count>{{ $itemCnt > 0 ? __('item.count', ['cars' => number_format($this->vehicles->total() - $itemCnt), 'items' => number_format($itemCnt)]) : __('vehicle.total', ['count' => $this->vehicles->total()]) }}</p>
    </div>
    <div class="flex items-center gap-2">
        <select wire:model.live="perPage" class="input-filter">
            <option value="10">{{ __('vehicle.per_page', ['count' => 10]) }}</option>
            <option value="30">{{ __('vehicle.per_page', ['count' => 30]) }}</option>
            <option value="50">{{ __('vehicle.per_page', ['count' => 50]) }}</option>
            <option value="100">{{ __('vehicle.per_page', ['count' => 100]) }}</option>
            <option value="0">{{ __('vehicle.per_page_count_only') }}</option>
        </select>
        <button type="button" x-on:click="$dispatch('open-item-panel')" class="rounded-md border border-red-300 bg-white px-3 py-1.5 text-xs font-bold text-red-600 hover:bg-red-50" data-item-create>＋ {{ __('item.create_btn') }}</button>
        <button wire:click="openCreate" class="btn-primary">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
            {{ __('vehicle.create_btn') }}
        </button>
    </div>
</div>

{{-- 필터 결과 요약 (item 6, jin 2026-07-18) — 한 카드에 3지표 나란히. 검색·필터·정렬 결과 기준 --}}
@php
    $ft = $this->freightTotals;
    $ftc = collect($this->freightTotalsByCurrency);
    $freightCurs = $ftc->filter(fn ($c) => $c['freight'] !== 0)->values();
    $saleCurs = $ftc->filter(fn ($c) => $c['sale_total'] !== 0)->values();
    $unpaidCurs = $ftc->filter(fn ($c) => $c['unpaid'] !== 0)->values();
    // 💵 입금금액 · 🎟️ 적립금 사용 (재무 요청, jin 2026-11-24) — 미수금처럼 통화별로 나란히(통화가 다른 돈은 더하지 않는다).
    $receivedCurs = $ftc->filter(fn ($c) => ($c['received'] ?? 0) !== 0)->values();
    $savingsCurs = $ftc->filter(fn ($c) => ($c['savings'] ?? 0) !== 0)->values();
@endphp
{{-- 🔀 2026-11-24 순서 (jin) — 총 차량 | 판매총액 · 입금금액 · 미수금 · 적립금 사용(돈 받는 쪽) | 운임비 · 운임비 USD | 매입 미지급 · 발송비.
     값이 없는 칸(적립금 사용 · 운임비 USD · 미지급 · 발송비)은 종전처럼 통째로 안 보인다. --}}
<div class="card-tight inline-flex flex-wrap items-start gap-x-5 gap-y-2">
    <div class="flex items-baseline gap-1.5">
        <span class="text-sm">🚗</span>
        <span class="text-[11px] text-gray-500">{{ __('vehicle.stat.count') }}</span>
        <span class="text-sm font-bold text-gray-800">{{ number_format($this->vehicles->total() - $this->itemCount) }}<span class="ml-0.5 text-xs font-normal text-gray-400">{{ __('vehicle.stat.unit') }}</span></span>
    </div>
    <span class="h-4 w-px bg-gray-200"></span>
    {{-- 판매총액합 — 통화별 (jin 2026-07-20) --}}
    <div class="flex flex-col gap-0.5">
        <div class="flex items-baseline gap-1.5">
            <span class="text-sm">💰</span>
            <span class="text-[11px] text-gray-500">{{ __('vehicle.stat.sale_total') }}</span>
            <span class="text-sm font-bold text-gray-800">
                @if($saleCurs->count() === 1)
                    {{ $saleCurs->first()['currency'] }} {{ number_format($saleCurs->first()['sale_total']) }}
                @else
                    {{ number_format($ft['sale_total_sum']) }}
                @endif
            </span>
        </div>
        @if($saleCurs->count() > 1)
        <div class="pl-6 text-[10px] text-gray-400">
            {{ $saleCurs->map(fn ($c) => $c['currency'].' '.number_format($c['sale_total']))->implode(' · ') }}
        </div>
        @endif
    </div>
    <span class="h-4 w-px bg-gray-200"></span>
    {{-- 💵 입금금액 합 (재무 요청, jin 2026-11-24) — 차마다 판매총액 − 미수(캐시). 과입금은 받은 만큼 들어가고, 적립금으로 받은 몫도 포함. --}}
    <div class="flex flex-wrap items-baseline gap-x-1.5 gap-y-0.5" data-stat-received title="{{ __('vehicle.stat.received_title') }}">
        <span class="text-sm">💵</span>
        <span class="text-[11px] text-gray-500">{{ __('vehicle.stat.received') }}</span>
        @forelse($receivedCurs as $c)
            <span class="text-sm font-bold text-emerald-700 whitespace-nowrap">{{ $c['currency'] }} {{ number_format($c['received']) }}</span>
            @if(! $loop->last)<span class="text-xs text-gray-300">·</span>@endif
        @empty
            <span class="text-sm font-bold text-gray-800">0</span>
        @endforelse
    </div>
    <span class="h-4 w-px bg-gray-200"></span>
    {{-- 📉 미수금 합 — 통화별 (jin 2026-10-21) — 받은 돈을 뺀 남은 미수만(과입금 제외).
         통화별 금액을 본 줄에 같은 크기로 나란히 — 통화가 다른 돈은 더하지 않는다(jin «아래 금액이 너무 작아»). --}}
    <div class="flex flex-wrap items-baseline gap-x-1.5 gap-y-0.5" data-stat-unpaid title="{{ __('vehicle.stat.unpaid_title') }}">
        <span class="text-sm">📉</span>
        <span class="text-[11px] text-gray-500">{{ __('vehicle.stat.unpaid') }}</span>
        @forelse($unpaidCurs as $c)
            <span class="text-sm font-bold text-red-600 whitespace-nowrap">{{ $c['currency'] }} {{ number_format($c['unpaid']) }}</span>
            @if(! $loop->last)<span class="text-xs text-gray-300">·</span>@endif
        @empty
            <span class="text-sm font-bold text-gray-800">0</span>
        @endforelse
    </div>
    {{-- 🎟️ 적립금 사용 합 (재무 요청, jin 2026-11-24 «사용한 게 있다면») — 0 이면 안 보인다(운임비 USD 와 같은 규칙). --}}
    @if($savingsCurs->isNotEmpty())
    <span class="h-4 w-px bg-gray-200"></span>
    <div class="flex flex-wrap items-baseline gap-x-1.5 gap-y-0.5" data-stat-savings title="{{ __('vehicle.stat.savings_title') }}">
        <span class="text-sm">🎟️</span>
        <span class="text-[11px] text-gray-500">{{ __('vehicle.stat.savings') }}</span>
        @foreach($savingsCurs as $c)
            <span class="text-sm font-bold text-gray-800 whitespace-nowrap">{{ $c['currency'] }} {{ number_format($c['savings']) }}</span>
            @if(! $loop->last)<span class="text-xs text-gray-300">·</span>@endif
        @endforeach
    </div>
    @endif
    {{-- ── 운임 묶음 ── 진한 구분선으로 돈 받는 쪽과 가른다(새 클래스 없이 — 빌드된 유틸만) --}}
    <span class="h-4 w-px bg-gray-300"></span>
    {{-- 운임비합 — 단일 통화면 통화 prefix, 다중 통화면 합계 + 통화별 소계 (jin 2026-07-20) --}}
    <div class="flex flex-col gap-0.5">
        <div class="flex items-baseline gap-1.5">
            <span class="text-sm">🚢</span>
            <span class="text-[11px] text-gray-500">{{ __('vehicle.stat.freight') }}</span>
            <span class="text-sm font-bold text-gray-800">
                @if($freightCurs->count() === 1)
                    {{ $freightCurs->first()['currency'] }} {{ number_format($freightCurs->first()['freight']) }}
                @else
                    {{ number_format($ft['sum']) }}
                @endif
            </span>
        </div>
        @if($freightCurs->count() > 1)
        <div class="pl-6 text-[10px] text-gray-400">
            {{ $freightCurs->map(fn ($c) => $c['currency'].' '.number_format($c['freight']))->implode(' · ') }}
        </div>
        @endif
    </div>
    {{-- 🧾 운임비 USD 기록용 합 (jin 2026-10-21) — 판매탭 「운임비 USD」 칸(계산 미포함 메모)의 합. 늘 USD.
         🅿️ 0 이면 안 보인다 — 그 칸을 안 쓰는 회사의 헤더를 어지럽히지 않게(발송비합과 같은 규칙). --}}
    @if($ft['freight_usd_sum'] > 0)
    <span class="h-4 w-px bg-gray-200"></span>
    <div class="flex items-baseline gap-1.5" data-stat-freight-usd>
        <span class="text-sm">🧾</span>
        <span class="text-[11px] text-gray-500">{{ __('vehicle.stat.freight_usd') }}</span>
        <span class="text-sm font-bold text-gray-800">USD {{ number_format($ft['freight_usd_sum']) }}</span>
    </div>
    @endif
    {{-- 💸 미지급 총액 (jin 2026-09-10) — 「지금 지급해야 할 돈」. 매입은 원화 단일이라 통화별로 안 쪼갠다.
         🔑 **숫자를 누르면 그 숫자를 만든 차만** 남는다(action=purchase_unpaid_all 토글) — 진행상태
            「매입중」 pill 로는 미지급 차의 87%가 안 잡히기 때문이다(실측 30대 중 매입중 4대).
         🅿️ 0 이면 통째로 안 보인다 — 발송비합과 같은 규칙. «셀 게 없다»는 뜻이라 값이 생기면 나타난다.
         ⚠️ 필터가 켜져 있으면 합이 0 이어도 보여야 한다 — 안 그러면 끌 버튼이 사라진다. --}}
    @php $pu = $this->purchaseUnpaidTotals; $puOn = $this->action === 'purchase_unpaid_all'; @endphp
    @if($pu['total'] > 0 || $puOn)
    <span class="h-4 w-px bg-gray-200"></span>
    <div class="flex flex-col gap-0.5">
        <button type="button" wire:click="toggleUnpaidFilter"
                class="flex items-baseline gap-1.5 rounded px-1 -mx-1 transition hover:bg-amber-50 {{ $puOn ? 'bg-amber-50' : '' }}"
                title="{{ __('vehicle.stat.purchase_unpaid_title') }}">
            <span class="text-sm">💸</span>
            <span class="text-[11px] {{ $puOn ? 'font-semibold text-amber-800' : 'text-gray-500' }}">{{ __('vehicle.stat.purchase_unpaid') }}</span>
            <span class="text-sm font-bold {{ $puOn ? 'text-amber-900' : 'text-gray-800' }}">{{ number_format($pu['total']) }}</span>
            <span class="text-[10px] text-gray-400">{{ $pu['cnt'] }}{{ __('vehicle.stat.unit') }}</span>
            @if($puOn)<span class="text-[10px] font-medium text-amber-700">{{ __('vehicle.stat.purchase_unpaid_off') }}</span>@endif
        </button>
        {{-- 매입취소분 꼬리 (jin 2026-09-10 «화면 그대로 + 꼬리표시») — 화면에 보이면 합산하되 그 사실을
             밝힌다. 09-09 에 재고·자금 계산에서는 뺀 차들이라, 안 밝히면 「자금현황과 왜 다르지」가 된다. --}}
        @if($pu['cancelled_cnt'] > 0)
        <div class="pl-6 text-[10px] text-gray-400">
            {{ __('vehicle.stat.purchase_unpaid_cancelled', ['count' => $pu['cancelled_cnt'], 'amount' => number_format($pu['cancelled_total'])]) }}
        </div>
        @endif
    </div>
    @endif
    {{-- 발송비합 (jin 2026-09-01) — EMS/DHL 로 필터했을 때 그 합을 바로 본다.
         🅿️ 합이 0 이면 통째로 안 보인다 — 발송을 안 쓰는 회사(heymanerp·karaba)의 헤더를 어지럽히지 않으려고.
            숨기는 게 아니라 «셀 게 없다» 는 뜻이라, 값이 생기면 스스로 나타난다. --}}
    @php $st = $this->shipmentTotals; @endphp
    @if($st['ems'] + $st['dhl'] > 0)
    <span class="h-4 w-px bg-gray-200"></span>
    <div class="flex flex-col gap-0.5">
        <div class="flex items-baseline gap-1.5">
            <span class="text-sm">📮</span>
            <span class="text-[11px] text-gray-500">{{ __('vehicle.stat.shipping_fee') }}</span>
            <span class="text-sm font-bold text-gray-800">{{ number_format($st['ems'] + $st['dhl']) }}</span>
        </div>
        <div class="pl-6 text-[10px] text-gray-400">
            {{ __('vehicle.stat.ems_fee') }} {{ number_format($st['ems']) }} ·
            {{ __('vehicle.stat.dhl_fee') }} {{ number_format($st['dhl']) }}
        </div>
    </div>
    @endif
</div>

{{-- ?ids= 활성(선적요청 배치 딥링크 · 누적검색 2026-10-21) — 그 차량만 조회 중임을 안내 + 전체 복귀 --}}
@if($ids !== '')
<div class="flex items-center justify-between rounded-lg border border-teal-200 bg-teal-50 px-3 py-2 text-sm">
    <span class="font-semibold text-teal-800">{{ __('vehicle.batch_filter', ['count' => count(array_filter(explode(',', $ids)))]) }}</span>
    <a href="{{ route('erp.vehicles.index') }}" wire:navigate class="rounded-md border border-teal-300 bg-white px-2.5 py-1 text-xs font-semibold text-teal-700 hover:bg-teal-100">
        {{ __('vehicle.batch_filter_clear') }}
    </a>
</div>
@endif

{{-- ── 필터 바 ─────────────────────────────────────────────────── --}}
<div class="space-y-2">
    {{-- 검색 + 날짜 + 조회 --}}
    <div class="flex flex-wrap items-center gap-2 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2">
        {{-- placeholder 는 대표만, 전체 목록은 호버(title) 로 (jin 2026-09-04) — 칸을 넓히면 필터바가 줄바꿈된다. --}}
        <input wire:model="search" wire:keydown.enter="applyFilters" type="text" placeholder="{{ __('vehicle.search_placeholder') }}"
               title="{{ __('vehicle.search_title') }}"
               class="input-filter w-52" />
        <select wire:model="dateType" class="input-filter">
            <option value="purchase">{{ __('vehicle.date_type.purchase') }}</option>
            <option value="deregistration">{{ __('vehicle.date_type.deregistration') }}</option>
            <option value="sale">{{ __('vehicle.date_type.sale') }}</option>
            <option value="shipping">{{ __('vehicle.date_type.shipping') }}</option>
            <option value="bl">{{ __('vehicle.date_type.bl') }}</option>
            <option value="balance">{{ __('vehicle.date_type.balance') }}</option>
            <option value="all">{{ __('vehicle.date_type.all') }}</option>
        </select>
        <input wire:model="dateFrom" type="text" data-date class="input-filter" />
        <span class="text-gray-400 text-sm">~</span>
        <input wire:model="dateTo" type="text" data-date class="input-filter" />
        {{-- 🔽 담당자도 콤보(치면서 찾기, jin 2026-11-22). 바로 아래 바이어 콤보와 같이 고르는 즉시 걸린다(이 화면의 종전 동작). 비우기(×) = 담당자 전체. --}}
        <x-erp.combobox wire:key="veh-salesman-{{ $salesmanId }}" model="salesmanId" :options="$this->salesmen"
            :selected="$salesmanId" placeholder="{{ __('vehicle.all_salesmen') }}" class="w-36" />
        {{-- 회의확장씬 #3 Phase 2-4 (2026-05-23) — 바이어 필터.
             2026-08-26 (jin) select → combobox: 바이어가 많아 스크롤로는 못 찾는다. 재고관리와 같은 컴포넌트.
             ⚠️ wire:key 를 현재 값에 묶어야 «초기화»·URL 진입 등 서버발 변경 때 Alpine 이 재init 된다
                (안 묶으면 입력칸에 옛 이름이 남는다). 비우기 = 입력칸 오른쪽 × = 「바이어 전체」. --}}
        <x-erp.combobox wire:key="veh-buyer-{{ $buyerId }}" model="buyerId" :options="$this->buyersForFilter"
            :selected="$buyerId" placeholder="{{ __('vehicle.all_buyers') }}" class="w-44" />
        {{-- 🧩 구분(차량 / 품목) — 값이 글자인 목록이라 options 는 비우고 extra 로 준다(list-screen-commons). --}}
        <x-erp.combobox wire:key="veh-kind-{{ $kindFilter }}" model="kindFilter" :options="[]" :extra="['car' => __('item.kind_car'), 'item' => __('item.kind_item')]"
            :selected="$kindFilter" placeholder="{{ __('item.kind_all') }}" class="w-28" />
        {{-- 매입취소 필터 (jin 2026-07-18) — 취소/취소완료 구분 솔팅 --}}
        <select wire:model.live="cancelFilter" class="input-filter">
            <option value="">{{ __('vehicle.cancel_filter.all') }}</option>
            <option value="active">{{ __('vehicle.cancel_filter.active') }}</option>
            <option value="done">{{ __('vehicle.cancel_filter.done') }}</option>
            <option value="closed">{{ __('vehicle.cancel_filter.closed') }}</option>
            <option value="normal">{{ __('vehicle.cancel_filter.normal') }}</option>
        </select>
        {{-- 운임비 정확검색 (item 6, jin 2026-07-18) — 메인 검색과 분리(차번호 숫자 충돌 방지) --}}
        <input wire:model="freightExact" wire:keydown.enter="applyFilters" type="text" data-money
               placeholder="{{ __('vehicle.freight_ph') }}" title="{{ __('vehicle.freight_ph') }}"
               class="input-filter w-32" />
        {{-- 차대번호(VIN) 검색 (item 3, jin 2026-07-24) — 메인 검색과 분리(숫자/코드 충돌 방지) --}}
        <input wire:model="vinSearch" wire:keydown.enter="applyFilters" type="text"
               placeholder="{{ __('vehicle.vin_ph') }}" title="{{ __('vehicle.vin_ph') }}"
               class="input-filter w-32" />
        <button wire:click="applyFilters" class="btn-search">{{ __('vehicle.search_btn') }}</button>
        <button type="button" wire:click="resetFilters"
                class="rounded border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-600 hover:bg-gray-50"
                title="{{ __('vehicle.reset_hint') }}">{{ __('vehicle.reset_btn') }}</button>
    </div>
    {{-- 빠른 탭 필터 — 큐 16: 채널 pill 제거 (단일 채널) --}}
    <div class="flex flex-wrap items-center gap-x-4 gap-y-1.5">
        <div class="flex flex-wrap gap-1">
            {{-- 안건 1 v4 (2026-05-21) — 워크플로우 순서: 선적(반입) → 통관 → B/L → 거래완료. v3 호환 키는 매핑에서 같은 라벨로 흡수 --}}
            @foreach(['', '매입중', '매입완료', '말소완료', '판매중', '판매완료', '선적중', '선적완료', '통관중', '통관완료', '거래완료'] as $val)
            @php
                if ($val === '') {
                    $isInclude = $progressFilter === '' && count($excludeStatuses) === 0;
                    $isExclude = false;
                } else {
                    $isInclude = $progressFilter === $val;
                    $isExclude = in_array($val, $excludeStatuses, true);
                }
            @endphp
            <button wire:click="cycleProgress('{{ $val }}')"
                    @if($val === '매입중') title="{{ __('vehicle.progress_pill.maeipjung_hint') }}" @endif
                    @if($val === '말소완료') title="{{ __('vehicle.progress_pill.malso_hint') }}" @endif
                    {{-- 단계 뜻 호버 (jin 2026-10-20) — 매입중·말소완료는 위 넓은 필터 설명이 우선 --}}
                    @if($val !== '' && $val !== '매입중' && $val !== '말소완료') title="{{ __('domain.progress_hint.'.$val) }}" @endif
                    class="rounded-full px-2.5 py-0.5 text-xs font-medium transition
                           @if($isInclude) bg-violet-600 text-white @elseif($isExclude) bg-red-500 text-white line-through @else bg-gray-100 text-gray-600 hover:bg-gray-200 @endif">
                {{ $val === '' ? __('vehicle.filter_all') : __('domain.progress.'.$val) }}
            </button>
            @endforeach
        </div>

        {{-- 운항 필터 (jin 2026-08-09) — 진행상태와 직교하는 축. 선적일(출항일)+ETA 로만 판정하므로
             선적중·선적완료·통관중·거래완료에 걸쳐 있다. 진행상태 pill 과 동시 선택 가능.
             ⚠️ 색 클래스는 **빌드된 app.css 에 이미 있는 것만** 쓴다 — 새 색을 넣으면 npm run build
                전까지 배경이 안 깔려 흰 글씨만 남는다(jin 제보로 실제 발생: bg-sky-600/bg-teal-600).
             미선택도 연한 색조를 줘서 진행상태 pill(회색)과 다른 축임이 한눈에 보이게 한다. --}}
        <div class="flex flex-wrap items-center gap-1 border-l border-gray-200 pl-3">
            @foreach([
                ['phase' => 'in_transit', 'icon' => '🚢', 'label' => __('domain.sailing.'.\App\Models\Vehicle::SAILING_IN_TRANSIT),
                 'on' => 'bg-blue-600 text-white shadow-sm', 'off' => 'bg-blue-100 text-blue-700 hover:bg-blue-200'],
                ['phase' => 'arrived',    'icon' => '⚓', 'label' => __('domain.sailing.'.\App\Models\Vehicle::SAILING_ARRIVED),
                 'on' => 'bg-emerald-600 text-white shadow-sm', 'off' => 'bg-emerald-100 text-emerald-700 hover:bg-emerald-200'],
            ] as $s)
            @php $isOn = $sailingFilter === $s['phase']; @endphp
            <button type="button" wire:click="toggleSailing('{{ $s['phase'] }}')"
                    title="{{ __('domain.sailing_hint') }}{{ $isOn ? __('domain.sailing_hint_on') : '' }}"
                    class="rounded-full px-2.5 py-0.5 text-xs transition
                           {{ $isOn ? $s['on'].' font-semibold' : $s['off'].' font-medium' }}">
                {{ $isOn ? '✓ ' : '' }}{{ $s['icon'] }} {{ $s['label'] }} ({{ number_format($this->sailingCounts[$s['phase']]) }})
            </button>
            @endforeach
        </div>

        {{-- 🏷️ 거래 유형 DP/FD 토글 (B2B 파트너스, jin 2026-11-01 «드롭박스보단 뱃지 필터») — 운항 토글과 같은 모양·직교 축.
             색은 뱃지와 같은 보라/파랑(빌드 CSS 에 있음, §8 #50). 숫자 = 현재 필터(이 토글 제외) 기준 대수. --}}
        @if(\App\Models\Setting::b2bPartnersEnabled())
        <div class="flex flex-wrap items-center gap-1 border-l border-gray-200 pl-3" data-deal-pills>
            @foreach([
                ['val' => 'DP', 'label' => 'DP', 'title' => \App\Models\Vehicle::DEAL_TYPES['DP']['title'], 'on' => 'bg-purple-600 text-white shadow-sm', 'off' => 'bg-purple-100 text-purple-700 hover:bg-purple-200'],
                ['val' => 'FD', 'label' => 'FD', 'title' => \App\Models\Vehicle::DEAL_TYPES['FD']['title'], 'on' => 'bg-blue-600 text-white shadow-sm', 'off' => 'bg-blue-100 text-blue-700 hover:bg-blue-200'],
            ] as $d)
            @php $isOn = $dealFilter === $d['val']; @endphp
            <button type="button" wire:click="toggleDeal('{{ $d['val'] }}')" title="{{ $d['title'] }}{{ $isOn ? __('domain.sailing_hint_on') : '' }}"
                    class="rounded-full px-2.5 py-0.5 text-xs transition {{ $isOn ? $d['on'].' font-semibold' : $d['off'].' font-medium' }}">
                {{ $isOn ? '✓ ' : '' }}{{ $d['label'] }} ({{ number_format($this->dealCounts[$d['val']] ?? 0) }})
            </button>
            @endforeach
        </div>
        @endif

        {{-- 🗑️ 말소 필요 (jin 2026-09-14) — 매입 완납 + 말소 미처리 + 완납 후 N일 경과.
             진행상태와 **다른 축**이다: 판매중·선적중이어도 말소가 안 됐으면 여기 뜬다.
             ⚠️ 색은 **빌드된 app.css 에 있는 것만** — rose 계열은 기존 pill 이 쓰고 있어 안전하다(§8 #50). --}}
        <div class="flex flex-wrap items-center gap-1 border-l border-gray-200 pl-3">
            @php $deregOn = $taskFilter === 'deregistration'; @endphp
            <button type="button" wire:click="toggleTask('deregistration')"
                    title="{{ __('vehicle.filter_dereg_hint', ['days' => \App\Models\Vehicle::deregistrationDueDays()]) }}"
                    class="rounded-full px-2.5 py-0.5 text-xs transition
                           {{ $deregOn ? 'bg-rose-600 text-white shadow-sm font-semibold' : 'bg-rose-100 text-rose-700 hover:bg-rose-200 font-medium' }}">
                {{ $deregOn ? '✓ ' : '' }}🗑️ {{ __('vehicle.filter_dereg') }}
            </button>
            {{-- 🚦 선적·통관·B/L 필요 (jin 2026-10-19) — 그 단계 완료 조건이 빈 차. 말소 필요와 같은 토글(하나만 켜짐). --}}
            @foreach(\App\Models\Vehicle::STAGE_GAPS as $gap)
                @php $gapOn = $taskFilter === $gap; @endphp
                <button type="button" wire:click="toggleTask('{{ $gap }}')"
                        title="{{ __('vehicle.stage_gap.'.$gap.'_hint') }}"
                        class="rounded-full px-2.5 py-0.5 text-xs transition
                               {{ $gapOn ? 'bg-rose-600 text-white shadow-sm font-semibold' : 'bg-rose-100 text-rose-700 hover:bg-rose-200 font-medium' }}">
                    {{ $gapOn ? '✓ ' : '' }}{{ __('vehicle.stage_gap.'.$gap) }}
                </button>
            @endforeach
            {{-- 💰 미수금 (jin 2026-10-22) — B/L 필요 오른쪽. 같은 토글 묶음(하나만 켜짐). 채권관리 미수와 같은 기준. --}}
            @php $recvOn = $taskFilter === 'receivable'; @endphp
            <button type="button" wire:click="toggleTask('receivable')" data-filter-receivable
                    title="{{ __('vehicle.filter_receivable_hint') }}"
                    class="rounded-full px-2.5 py-0.5 text-xs transition
                           {{ $recvOn ? 'bg-rose-600 text-white shadow-sm font-semibold' : 'bg-rose-100 text-rose-700 hover:bg-rose-200 font-medium' }}">
                {{ $recvOn ? '✓ ' : '' }}💰 {{ __('vehicle.filter_receivable') }}
            </button>
        </div>

        {{-- 서류 발송(EMS·DHL) 필터 (jin 2026-08-31) — 진행상태·운항과 또 다른 축.
             ⚠️ 색은 **빌드된 app.css 에 있는 것만** 쓴다 — bg-teal-600 은 없어서(실측) indigo/amber 로 골랐다.
                없는 색을 쓰면 눌러도 회색이라 「클릭됐는지 모르겠다」가 된다(SKILLS §8 #50). --}}
        <div class="flex flex-wrap items-center gap-1 border-l border-gray-200 pl-3" title="{{ __('vehicle.filter_ship_hint') }}">
            @foreach([
                ['key' => 'ems',  'label' => __('vehicle.filter_ship_ems'),
                 'on' => 'bg-indigo-600 text-white shadow-sm', 'off' => 'bg-indigo-100 text-indigo-700 hover:bg-indigo-200'],
                ['key' => 'dhl',  'label' => __('vehicle.filter_ship_dhl'),
                 'on' => 'bg-amber-600 text-white shadow-sm',  'off' => 'bg-amber-100 text-amber-700 hover:bg-amber-200'],
                ['key' => 'none', 'label' => __('vehicle.filter_ship_none'),
                 'on' => 'bg-gray-600 text-white shadow-sm',   'off' => 'bg-gray-100 text-gray-600 hover:bg-gray-200'],
            ] as $sf)
            @php $isOn = $shipmentFilter === $sf['key']; @endphp
            <button type="button" wire:click="toggleShipmentFilter('{{ $sf['key'] }}')"
                    class="rounded-full px-2.5 py-0.5 text-xs transition {{ $isOn ? $sf['on'].' font-semibold' : $sf['off'].' font-medium' }}">
                {{ $isOn ? '✓ ' : '' }}📮 {{ $sf['label'] }}
            </button>
            @endforeach
            {{-- 🅿️ `type="month"` 를 안 쓴다 — 브라우저 네이티브 위젯이 「2026 TAB 08」 식 입력을 강요해서
                 `202607` 이라고 못 친다(jin 2026-09-01). 텍스트로 받고 서버에서 정규화한다. --}}
            {{-- 🔎 **치는 동안 조회하지 않는다** (jin 2026-09-08) — 이건 목록 필터라 글자마다 왕복하면
                 `202607` 하나에 요청이 6번 간다. Enter 나 위쪽 [검색] 버튼으로 적용한다.
                 값 정규화(`202607` → `2026-07`)는 `updatedShipmentMonth` 가 그 왕복 때 처리한다. --}}
            <input wire:model="shipmentMonth" wire:keydown.enter="applyFilters" type="text" inputmode="numeric" maxlength="7"
                   class="ml-1 w-24 rounded border border-gray-200 px-1.5 py-0.5 text-xs"
                   placeholder="{{ __('vehicle.filter_ship_month_ph') }}"
                   title="{{ __('vehicle.filter_ship_month') }}" />
        </div>

        {{-- board 요청 뱃지 필터 (jin 2026-08-12) — 진행상태·운항과 직교하는 세 번째 축.
             ⚠️ **요청이 있는 종류만** 뜬다(카운트가 곧 목록이다). 그래서 평소엔 0~2개만 보이고,
                신호가 다 정리되면 이 줄이 통째로 사라진다.
             ⚠️ type 을 여기서 열거하지 말 것 — 카운트 키를 돌면 새 신호가 자동으로 따라온다
                (뱃지 렌더와 같은 원칙: 열거하면 type 이 늘 때 **에러 없이 pill 만 안 뜬다**).
             ⚠️ 색은 뱃지와 같은 계열로 맞춘다. bg-blue-600·bg-purple-600 은 빌드된 app.css 에
                있는 것을 확인하고 골랐다(없는 색을 쓰면 눌러도 회색이다 — SKILLS §8 #50). --}}
        @php
            $brqCounts = $this->boardRequestCounts;
            // 🏷️ 바이어 미정 (jin 2026-11-05 «있다가 없어지기도 하는 토글이라» 계약금·매입잔금 줄로) — 미정 차가 있을 때만(켜져 있으면 계속).
            $undecidedOn = $taskFilter === 'buyer_undecided';
            $undecidedCount = $this->buyerUndecidedCount;
            // 🆕 최근 바이어 지정됨 (jin 2026-11-18) — 미정에서 빠진 차가 조용히 사라지지 않게. 있을 때만(켜져 있으면 계속).
            $assignedOn = $taskFilter === 'buyer_assigned';
            $assignedCount = $this->buyerAssignedCount;
        @endphp
        @if($brqCounts !== [] || $undecidedCount > 0 || $undecidedOn || $assignedCount > 0 || $assignedOn)
        <div class="flex flex-wrap items-center gap-1 border-l border-gray-200 pl-3">
            {{-- 색 = 목록 뱃지와 같은 slate(jin «뱃지 색과 동일시»). ⚠️ slate-200·600 은 이 버튼이 처음 써서 빌드가 있어야 먹는다(§8 #50 — 배포는 npm run build).
                 켜고 끄는 건 「말소 필요」·「미수금」과 같은 작업 필터(taskFilter, 하나만 켜짐) — 자리만 이 줄이다. --}}
            @if($undecidedCount > 0 || $undecidedOn)
            <button type="button" wire:click="toggleTask('buyer_undecided')" data-filter-buyer-undecided
                    title="{{ __('vehicle.buyer_undecided_title') }}"
                    class="rounded-full px-2.5 py-0.5 text-xs transition
                           {{ $undecidedOn ? 'bg-slate-600 text-white shadow-sm font-semibold' : 'bg-slate-100 text-slate-600 hover:bg-slate-200 font-medium' }}">
                {{ $undecidedOn ? '✓ ' : '' }}🏷️ {{ __('vehicle.buyer_undecided_badge') }} ({{ number_format($undecidedCount) }})
            </button>
            @endif
            @if($assignedCount > 0 || $assignedOn)
            <button type="button" wire:click="toggleTask('buyer_assigned')" data-filter-buyer-assigned
                    title="{{ __('vehicle.buyer_assigned_title', ['days' => \App\Models\Vehicle::BUYER_ASSIGNED_RECENT_DAYS]) }}"
                    class="rounded-full px-2.5 py-0.5 text-xs font-medium transition
                           {{ $assignedOn ? 'bg-emerald-600 text-white shadow-sm font-semibold' : 'bg-emerald-100 text-emerald-700' }}">
                {{ $assignedOn ? '✓ ' : '' }}🆕 {{ __('vehicle.buyer_assigned_badge', ['days' => \App\Models\Vehicle::BUYER_ASSIGNED_RECENT_DAYS]) }} ({{ number_format($assignedCount) }})
            </button>
            @endif
            @foreach(\App\Models\BoardRequest::TYPE_META as $brqType => $brqMeta)
                @continue(($brqCounts[$brqType] ?? 0) < 1)
                @php
                    $isOn = in_array($brqType, $boardFilters, true);
                    $isPurple = ($brqMeta['color'] ?? 'blue') === 'purple';
                    $onCls = $isPurple ? 'bg-purple-600 text-white shadow-sm' : 'bg-blue-600 text-white shadow-sm';
                    $offCls = $isPurple ? 'bg-purple-100 text-purple-700 hover:bg-purple-200' : 'bg-blue-100 text-blue-700 hover:bg-blue-200';
                @endphp
                <button type="button" wire:click="toggleBoardRequest('{{ $brqType }}')"
                        title="{{ __($brqMeta['title']) }}{{ $isOn ? __('domain.sailing_hint_on') : '' }}"
                        class="rounded-full px-2.5 py-0.5 text-xs transition
                               {{ $isOn ? $onCls.' font-semibold' : $offCls.' font-medium' }}">
                    {{ $isOn ? '✓ ' : '' }}📩 {{ __($brqMeta['badge']) }} ({{ number_format($brqCounts[$brqType]) }})
                </button>
            @endforeach
        </div>
        @endif
    </div>
</div>

{{-- ── 누적검색 — 차량번호로 하나씩 검색해 선적 묶음 셋에 누적 (jin 2026-07-08, board 지연 대비 ERP 자체 묶음) ── --}}
<div class="mb-2">
    <button type="button" wire:click="toggleAccumSearch"
            class="flex w-full items-center justify-between rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 text-sm font-semibold text-indigo-800 hover:bg-indigo-100">
        <span class="flex items-center gap-2">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z"/></svg>
            {{ __('vehicle.accum.title') }}
            @if($this->accumVehicles->isNotEmpty())
                <span class="pill-count">{{ __('vehicle.accum.pill', ['count' => $this->accumVehicles->count()]) }}</span>
            @endif
            @if(count($shipDocIds) > 0)
                <span class="pill-count">{{ count($shipDocIds) }}</span>
            @endif
        </span>
        <svg class="h-4 w-4 transition-transform {{ $accumSearchOpen ? 'rotate-180' : '' }}" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
    </button>

    @if($accumSearchOpen)
    <div class="mt-1 space-y-3 rounded-lg border border-indigo-200 bg-white p-3">
        <p class="text-xs text-gray-500">{{ __('vehicle.accum.hint') }}</p>
        <div class="flex flex-wrap items-center gap-2">
            <input wire:model="accumSearchTerm" wire:keydown.enter.prevent="searchAccum" type="text"
                   placeholder="{{ __('vehicle.accum.placeholder') }}" class="input-filter w-52" />
            <button type="button" wire:click="searchAccum" class="btn-search">{{ __('vehicle.accum.search_btn') }}</button>
            @if($this->accumVehicles->isNotEmpty())
                <button type="button" wire:click="clearAccum" class="text-xs text-gray-500 hover:underline">{{ __('vehicle.accum.clear') }}</button>
            @endif
        </div>
        {{-- 쌓인 차 (jin 2026-10-21) — 목록이 곧 이 차들이다. × = 목록에서 빼기(체크 선택과는 별개). --}}
        @if($this->accumVehicles->isNotEmpty())
        <div data-accum-list>
            <p class="mb-1 text-xs font-semibold text-indigo-800">
                {{ __('vehicle.accum.list', ['count' => $this->accumVehicles->count()]) }}
                @if($this->vehicles->total() < $this->accumVehicles->count())
                    <span class="font-normal text-amber-700">· {{ __('vehicle.accum.hidden', ['count' => $this->accumVehicles->count() - $this->vehicles->total()]) }}</span>
                @endif
            </p>
            <div class="flex flex-wrap gap-1.5">
                @foreach($this->accumVehicles as $av)
                    <span class="inline-flex items-center gap-1 rounded-full border border-indigo-200 bg-white px-2 py-0.5 text-xs font-medium text-indigo-800">
                        {{ $av->vehicle_number }}
                        <button type="button" wire:click="removeAccumVehicle({{ $av->id }})" class="leading-none text-indigo-400 hover:text-indigo-900" title="{{ __('vehicle.accum.remove') }}">&times;</button>
                    </span>
                @endforeach
            </div>
        </div>
        @endif
    </div>
    @endif
</div>

{{-- (a)안 (jin 2026-07-09) — 목록은 검색결과, 선택은 아래 액션바의 칩(태그)으로 별도 누적. --}}

{{-- #3 다중차량 선적 서류 — 체크박스 선택(export 차량) 시 노출. 선택 N대를 1서류에 자동 기입(최대 30대). --}}
@if(count($shipDocIds) > 0)
@php
    $shipIds = implode(',', $shipDocIds);
    $shipCnt = count($shipDocIds);
    $shipDocs = ['container_invoice_packing', 'container_contract', 'roro_invoice_packing', 'roro_contract'];
@endphp
<div class="card-tight mb-3 border-amber-300 bg-amber-50">
    {{-- 선택 칩 (jin 2026-07-09 (a)안) — 검색·페이지 바꿔도 유지되는 누적 선택. X로 개별 제거. --}}
    <div class="mb-2 flex flex-wrap gap-1.5">
        @foreach($this->selectedShipVehicles as $sv)
            <span class="inline-flex items-center gap-1 rounded-full bg-indigo-100 px-2 py-0.5 text-xs font-medium text-indigo-800">
                {{ $sv->vehicle_number }}
                <button type="button" wire:click="removeFromAccumulation({{ $sv->id }})" class="leading-none text-indigo-500 hover:text-indigo-900">&times;</button>
            </span>
        @endforeach
    </div>
    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
    <div class="flex items-center gap-2 text-sm">
        <span class="font-semibold text-amber-800">{{ __('vehicle.selected', ['count' => $shipCnt]) }}</span>
        @if($shipCnt > 30)
            <span class="text-xs text-red-600">{{ __('vehicle.max30') }}</span>
        @endif
        <button type="button" wire:click="clearShipDocSelection" class="text-xs text-gray-500 hover:underline">{{ __('vehicle.clear_selection') }}</button>
    </div>
    <div class="flex flex-wrap gap-2">
        {{-- ⓪ 선적요청으로 묶기 — 선택 N대를 새 batch 로 선적요청 생성(관리·통관). board 발과 동일 파이프라인. --}}
        @if(auth()->user()?->canAccessClearance())
            <button type="button" wire:click="bundleToShipping" wire:confirm="{{ __('vehicle.accum.bundle_confirm') }}"
                    class="rounded border border-indigo-300 bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700">
                → {{ __('vehicle.accum.bundle_btn') }}
            </button>
        @endif
        {{-- ① 서류 일괄 업로드 (jin 2026-09-04) — 공유형(신고서·체크빌)은 파일 1개가 선택 전체에.
             권한 있는 서류가 하나도 없으면 버튼 자체가 안 뜬다(단건 화면과 같은 권한). --}}
        @if(\App\Services\BulkVehicleDocumentService::allowedFor(auth()->user()) !== [])
            <button type="button" wire:click="openBulkDoc"
                    class="rounded border border-emerald-300 bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700">
                ↑ {{ __('vehicle.bulk_doc.btn') }}
            </button>
        @endif
        {{-- 🏦 은행 서류 일괄 (jin 2026-11-24) — 송금 한 건이 여러 대 값: 전신문 1장 + 은행용 Proforma 1장(같은 바이어·통화). --}}
        @if(\App\Services\BankRemittanceService::canUse(auth()->user()))
            <button type="button" x-on:click="$dispatch('open-bank-remittance', { ids: @js(array_values(array_map('intval', $shipDocIds))) })"
                    class="rounded border border-amber-300 bg-amber-500 px-3 py-1.5 text-xs font-semibold text-white hover:bg-amber-600" data-bank-bulk>
                🏦 {{ __('vehicle.bank.bulk_btn') }}
            </button>
        @endif
        {{-- ①-B 번호 일괄 기입 (jin 2026-09-08) — 선적요청 묶음 화면에만 있던 것을 「선택 N대」로.
             묶음이 아직 없거나 묶음 경계를 넘나드는 선택에서도 신고번호·컨테이너번호를 한 번에 찍는다. --}}
        @if(auth()->user()?->canAccessClearance())
            <button type="button" wire:click="openBulkNumber"
                    class="rounded border border-green-300 bg-green-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-green-700">
                # {{ __('vehicle.bulk_num.btn') }}
            </button>
            {{-- ①-B2 통관 체크 일괄 (jin 2026-11-16 A안) — 신고서 업로드 → 체크빌 → 체크 순서의 마지막 단계. 파일 없음. --}}
            <button type="button" wire:click="openBulkClear"
                    class="rounded border border-teal-300 bg-teal-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-500">
                ✓ {{ __('vehicle.bulk_clear.btn') }}
            </button>
        @endif
        {{-- 🧩 묶기(홀딩) — 품목을 체크했을 때만 뜬다(jin 2026-12-05: 새 줄을 만들지 말고 이 줄의 통관 체크 일괄과 선적일 사이에).
             체크한 차량 1대에 체크한 품목들을 묶는다. 수출통관 권한과 무관하게 보여야 해서 위아래 조건을 끊었다. --}}
        @if($holdItemIds !== [])
            <button type="button" wire:click="holdSelected" title="{{ __('item.hold_pick_bar', ['count' => count($holdItemIds)]) }}"
                    class="rounded border border-indigo-300 bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-500" data-hold-apply>
                🔗 {{ __('item.hold_pick_btn') }} ({{ count($holdItemIds) }})
            </button>
        @endif
        @if(auth()->user()?->canAccessClearance())
            {{-- ①-C 선적일·ETA·VSL·반입지 일괄 (jin 2026-10-30) — 상단 버튼은 「필터 전체」, 여기는 「체크한 선택」만.
                 같은 모달·같은 충돌 경고(선박명·반입지)를 쓰고 대상만 다르다. 성공해도 선택은 비우지 않는다(이어서 묶기). --}}
            <button type="button" wire:click="openBulkDate('selected')"
                    class="rounded border border-blue-300 bg-blue-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-blue-700">
                📅 {{ __('vehicle.bulk_date.btn_selected') }}
            </button>
        @endif
        {{-- ② 면허비 n/1 딥링크 — 선택 차량이 한 묶음일 때만(완전묶음). 선적 묶음 화면 2차 비용 탭 자동 오픈. --}}
        @if(auth()->user()?->canCorrectSecondaryCosts() && $this->selectedBundle)   {{-- 재무 이상(jin 2026-11-14) --}}
            <a href="{{ route('erp.shipping-requests.index', ['focus' => $this->selectedBundle]) }}" wire:navigate
               class="rounded border border-violet-300 bg-violet-50 px-3 py-1.5 text-xs font-medium text-violet-700 hover:bg-violet-100">
                → {{ __('vehicle.shipdoc_license_link') }}
            </a>
        @endif
        @foreach($shipDocs as $type)
            <a href="{{ $shipCnt <= 30 ? route('erp.vehicles.documents.multi', ['type' => $type, 'ids' => $shipIds]) : '#' }}"
               target="_blank"
               class="rounded border border-amber-300 bg-white px-3 py-1.5 text-xs font-medium text-amber-700 hover:bg-amber-100 {{ $shipCnt > 30 ? 'pointer-events-none opacity-50' : '' }}">
                ↓ {{ __('vehicle.shipdoc.'.$type) }}
            </a>
        @endforeach
        {{-- 판매계약서 (다중차량) — 동일 바이어·통화일 때만 활성(컨트롤러 가드와 동일). --}}
        @php
            $scRows = \App\Models\Vehicle::whereIn('id', $shipDocIds)->get(['buyer_id', 'currency']);
            $scOk = $scRows->isNotEmpty()
                && $scRows->pluck('buyer_id')->unique()->count() === 1
                && $scRows->pluck('currency')->unique()->count() === 1;
        @endphp
        <a href="{{ ($scOk && $shipCnt <= 30) ? route('erp.vehicles.documents.multi', ['type' => 'sales_contract', 'ids' => $shipIds]) : '#' }}"
           target="_blank"
           title="{{ $scOk ? '' : __('vehicle.sales_contract_homogeneous_hint') }}"
           class="rounded border border-purple-300 bg-white px-3 py-1.5 text-xs font-medium text-purple-700 hover:bg-purple-100 {{ (! $scOk || $shipCnt > 30) ? 'pointer-events-none opacity-50' : '' }}">
            ↓ {{ __('vehicle.shipdoc.sales_contract') }}
        </a>
        {{-- Proforma Invoice (다중차량, jin 2026-07-31) — 판매계약서와 동일하게 1바이어·단일통화 조건($scOk). --}}
        <a href="{{ ($scOk && $shipCnt <= 30) ? route('erp.vehicles.documents.multi', ['type' => 'invoice', 'ids' => $shipIds]) : '#' }}"
           target="_blank"
           title="{{ $scOk ? '' : __('vehicle.sales_contract_homogeneous_hint') }}"
           class="rounded border border-purple-300 bg-white px-3 py-1.5 text-xs font-medium text-purple-700 hover:bg-purple-100 {{ (! $scOk || $shipCnt > 30) ? 'pointer-events-none opacity-50' : '' }}">
            ↓ {{ __('vehicle.shipdoc.invoice') }}
        </a>
        {{-- 전자서명 요청 — 판매계약서와 동일 조건(동일 바이어·통화·export). 발급 후 링크 모달. --}}
        <button type="button" wire:click="requestSignature"
                title="{{ $scOk ? '' : __('vehicle.sales_contract_homogeneous_hint') }}"
                @disabled(! $scOk || $shipCnt > 30)
                class="rounded border border-purple-400 bg-purple-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-purple-700 {{ (! $scOk || $shipCnt > 30) ? 'opacity-50 cursor-not-allowed' : '' }}">
            ✍ {{ __('signed_contract.request_btn') }}
        </button>
    </div>
    </div>
</div>
@endif

{{-- 📱 화면 폭을 서버에 **한 번** 알려준다 (jin 2026-09-21 「100개 화면이 느리다」).
     이게 없으면 서버가 데스크탑 표와 모바일 카드를 **둘 다** 그려 CSS 로 한쪽을 가린다
     — 100행이면 같은 목록이 두 벌이다(실측 672KB 중 모바일 카드 약 197KB).
     🔑 서버가 이미 같은 값을 알고 있으면 왕복조차 하지 않는다. --}}
<div class="hidden" x-data="vehicleViewportSync({{ $this->isMobileViewport === null ? 'null' : ($this->isMobileViewport ? 'true' : 'false') }})"></div>

{{-- ── 데스크탑 테이블 (회의확장씬 #10 컬럼 토글 + 정렬) ───────
     🚫 `@if` 로 감싸지 말 것 — Livewire 가 조건마다 `<!--[if BLOCK]-->` 주석을 넣어
        100행이면 오히려 커진다(§8 #79 에서 실측: 908 → 1,084KB). --}}
@php if ($this->renderDesktopList()): @endphp
<div class="hidden sm:block"
     x-data="vehicleColumnsToggle(@js($this->columnToggleOptions()), @js($this->visibleColumns))"
     x-init="init()">

    {{-- 컬럼 토글 드롭다운 --}}
    <div class="mb-2 flex justify-end items-center gap-2 relative">
        {{-- 🔢 겹친 정렬 (jin 2026-10-19) — 헤더 클릭이 기본으로 이어 붙는다. 정렬이 걸려 있으면 해제 링크. --}}
        @if(! ($sortColumn === 'created_at' && $sortDirection === 'desc' && $sortExtra === []))
            @if($sortExtra !== [])
                <span class="text-[11px] text-gray-500" data-sort-stack-summary>{{ __('vehicle.sort.stack_count', ['n' => count($sortExtra) + 1]) }}</span>
            @endif
            <button type="button" wire:click="resetSort" title="{{ __('vehicle.sort.shift_hint') }}" class="text-[11px] text-violet-600 hover:underline">{{ __('vehicle.sort.stack_clear') }}</button>
        @endif
        <button type="button" @click="open = !open"
                class="rounded border border-gray-300 bg-white px-3 py-1 text-xs text-gray-700 hover:bg-gray-50">
            {{ __('vehicle.columns') }} <span x-text="open ? '▲' : '▼'"></span>
        </button>
        <div x-show="open" x-cloak @click.outside="open = false"
             class="absolute right-0 top-8 z-10 w-56 rounded-lg border border-gray-200 bg-white py-2 shadow-lg">
            <div class="px-3 pb-1 text-[10px] font-semibold uppercase text-gray-400">{{ __('vehicle.show_columns') }}</div>
            <template x-for="col in togglableColumns" :key="col.key">
                <label class="flex items-center gap-2 px-3 py-1.5 text-xs text-gray-700 hover:bg-gray-50 cursor-pointer">
                    <input type="checkbox" :checked="visible[col.key]" @change="toggle(col.key)" class="rounded" />
                    <span x-text="col.label"></span>
                </label>
            </template>
            <div class="border-t border-gray-100 mt-1 px-3 py-1">
                <button @click="resetDefaults()" class="text-[11px] text-violet-600 hover:underline">{{ __('vehicle.reset_defaults') }}</button>
            </div>
        </div>
    </div>

    <div class="overflow-x-auto">
        <table class="w-full text-sm border-separate border-spacing-0">
        <thead>
            @php
                // 🔢 겹친 정렬이 있으면 순번을 붙인다(1▲ 담당자 · 2▲ 수출신고번호). 헤더 클릭 = 기본으로 이어 붙이기.
                $sortKeys = array_merge([['col' => $this->sortColumn, 'dir' => $this->sortDirection]], $this->sortExtra);
                $sortBtn = function ($col, $label, $align = 'left') use ($sortKeys) {
                    $pos = null;
                    foreach ($sortKeys as $i => $k) {
                        if (($k['col'] ?? null) === $col) {
                            $pos = $i;
                            break;
                        }
                    }
                    $indicator = $pos !== null ? ((($sortKeys[$pos]['dir'] ?? 'asc') === 'asc') ? '▲' : '▼') : '';
                    if ($pos !== null && count($sortKeys) > 1) {
                        $indicator = ($pos + 1).$indicator;
                    }
                    $alignCls = $align === 'right' ? 'justify-end ml-auto' : '';

                    return '<button type="button" wire:click="clickSort(\''.$col.'\')" title="'.e(__('vehicle.sort.shift_hint')).'" class="flex items-center gap-1 hover:text-gray-700 '.$alignCls.'">'
                        .htmlspecialchars($label).' <span class="whitespace-nowrap text-[10px]">'.$indicator.'</span></button>';
                };
            @endphp
            <tr class="border-b border-gray-200 text-left text-xs text-gray-500">
                {{-- 전체선택 — 이 페이지의 export 차량만(행 체크박스와 같은 기준). jin 2026-08-05 --}}
                @php
                    $pageExportIds = $this->pageExportVehicleIds();
                    $allPageSelected = $pageExportIds !== []
                        && array_diff($pageExportIds, array_map('intval', $shipDocIds)) === [];
                @endphp
                <th class="w-6 pb-2 pr-2 font-medium">
                    @if($pageExportIds !== [])
                        {{-- wire:key 에 상태를 넣어 morph 가 엘리먼트를 교체하게 한다 —
                             checked 는 DOM property 라 attribute 만 바뀌면 화면에 반영되지 않는다
                             ("해제됐는데 다시 누르면 전체선택으로 동작", jin 2026-08-05). --}}
                        <input type="checkbox" wire:click="toggleAllShipDocs" @checked($allPageSelected)
                               wire:key="shipcb-all-{{ $allPageSelected ? 'on' : 'off' }}"
                               class="rounded border-gray-300" title="{{ __('vehicle.shipdoc_select_all') }}" />
                    @endif
                </th>
                <th class="pb-2 pr-2 font-medium whitespace-nowrap">{{ __('item.kind_col') }}</th>
                <th class="pb-2 pr-4 font-medium">{!! $sortBtn('vehicle_number', __('vehicle.col.number')) !!}</th>
                @php if ($this->colOn('brand_model')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['brand_model']">{!! $sortBtn('brand', __('vehicle.col.brand_model')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('vin')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['vin']">{!! $sortBtn('nice_reg_vin', __('vehicle.col.vin')) !!}</th>@php endif; @endphp
                <th class="pb-2 pr-4 font-medium">{!! $sortBtn('progress_status_cache', __('vehicle.col.status')) !!}</th>
                @php if ($this->colOn('purchase_date')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['purchase_date']">{!! $sortBtn('purchase_date', __('vehicle.col.purchase_date')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('sale_date')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['sale_date']">{!! $sortBtn('sale_date', __('vehicle.col.sale_date')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('shipping_date')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['shipping_date']">{!! $sortBtn('shipping_date', __('vehicle.col.shipping_date')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('eta_date')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['eta_date']">{!! $sortBtn('eta_date', __('vehicle.col.eta_date')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('bl_issue_date')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['bl_issue_date']">{!! $sortBtn('bl_issue_date', __('vehicle.col.bl_issue_date')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('deregistration_date')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['deregistration_date']">{!! $sortBtn('deregistration_date', __('vehicle.col.deregistration_date')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('export_declaration_number')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['export_declaration_number']">{!! $sortBtn('export_declaration_number', __('vehicle.col.export_declaration_number')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('vessel_name')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['vessel_name']">{!! $sortBtn('vessel_name', __('vehicle.col.vessel_name')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('container_number')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['container_number']">{!! $sortBtn('container_number', __('vehicle.col.container_number')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('bl_number')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['bl_number']">{!! $sortBtn('bl_number', __('vehicle.col.bl_number')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('ems_tracking')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['ems_tracking']">{!! $sortBtn('ems_tracking_no_cache', __('vehicle.col.ems_tracking')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('dhl_tracking')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['dhl_tracking']">{!! $sortBtn('dhl_tracking_no_cache', __('vehicle.col.dhl_tracking')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('shipping_sent_date')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['shipping_sent_date']">{!! $sortBtn('shipping_sent_date_cache', __('vehicle.col.shipping_sent_date')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('ems_fee')): @endphp<th class="pb-2 pr-4 font-medium text-right" x-show="visible['ems_fee']">{!! $sortBtn('ems_fee_total_cache', __('vehicle.col.ems_fee'), 'right') !!}</th>@php endif; @endphp
                @php if ($this->colOn('dhl_fee')): @endphp<th class="pb-2 pr-4 font-medium text-right" x-show="visible['dhl_fee']">{!! $sortBtn('dhl_fee_total_cache', __('vehicle.col.dhl_fee'), 'right') !!}</th>@php endif; @endphp
                @php if ($this->colOn('shipping_fee')): @endphp<th class="pb-2 pr-4 font-medium text-right" x-show="visible['shipping_fee']">{!! $sortBtn('shipping_fee_total_cache', __('vehicle.col.shipping_fee'), 'right') !!}</th>@php endif; @endphp
                <th class="pb-2 pr-4 font-medium">{!! $sortBtn('salesman_id', __('vehicle.col.salesman')) !!}</th>
                @php if ($this->colOn('purchase_from')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['purchase_from']">{!! $sortBtn('purchase_from', __('vehicle.col.purchase_from')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('buyer')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['buyer']">{!! $sortBtn('buyer_id', __('vehicle.col.buyer')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('consignee')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['consignee']">{!! $sortBtn('consignee_id', __('vehicle.col.consignee')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('sales_channel')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['sales_channel']">{!! $sortBtn('sales_channel', __('vehicle.col.channel')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('currency_rate')): @endphp<th class="pb-2 pr-4 font-medium text-right" x-show="visible['currency_rate']">{!! $sortBtn('currency', __('vehicle.col.currency_rate'), 'right') !!}</th>@php endif; @endphp
                @php if ($this->colOn('purchase_price')): @endphp<th class="pb-2 pr-4 font-medium text-right" x-show="visible['purchase_price']">{!! $sortBtn('purchase_price', __('vehicle.col.purchase_price'), 'right') !!}</th>@php endif; @endphp
                @php if ($this->colOn('purchase_total')): @endphp<th class="pb-2 pr-4 font-medium text-right" x-show="visible['purchase_total']">{!! $sortBtn('purchase_total', __('vehicle.col.purchase_total'), 'right') !!}</th>@php endif; @endphp
                @php if ($this->colOn('sale_price')): @endphp<th class="pb-2 pr-4 font-medium text-right" x-show="visible['sale_price']">{!! $sortBtn('sale_price', __('vehicle.col.sale_price'), 'right') !!}</th>@php endif; @endphp
                @php if ($this->colOn('sale_total')): @endphp<th class="pb-2 pr-4 font-medium text-right" x-show="visible['sale_total']">{!! $sortBtn('sale_total', __('vehicle.col.sale_total'), 'right') !!}</th>@php endif; @endphp
                @php if ($this->colOn('settlement_stage')): @endphp<th class="pb-2 pr-4 font-medium" x-show="visible['settlement_stage']">{!! $sortBtn('settlement_stage', __('vehicle.col.settlement_stage')) !!}</th>@php endif; @endphp
                @php if ($this->colOn('transport_fee')): @endphp<th class="pb-2 pr-4 font-medium text-right" x-show="visible['transport_fee']">{!! $sortBtn('transport_fee', __('vehicle.col.transport_fee'), 'right') !!}</th>@php endif; @endphp
                @php if ($this->colOn('transport_fee_usd')): @endphp<th class="pb-2 pr-4 font-medium text-right" x-show="visible['transport_fee_usd']">{!! $sortBtn('transport_fee_usd', __('vehicle.col.transport_fee_usd'), 'right') !!}</th>@php endif; @endphp
                @php if ($this->colOn('unpaid_amount')): @endphp<th class="pb-2 pr-4 font-medium text-right" x-show="visible['unpaid_amount']">{!! $sortBtn('sale_unpaid_amount_krw_cache', __('vehicle.col.unpaid_amount'), 'right') !!}</th>@php endif; @endphp
                @php if ($this->colOn('unpaid_ratio')): @endphp<th class="pb-2 pr-4 font-medium text-right" x-show="visible['unpaid_ratio']">{!! $sortBtn('unpaid_ratio', __('vehicle.col.unpaid_ratio'), 'right') !!}</th>@php endif; @endphp
                <th class="pb-2 font-medium"></th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-100">
            @forelse($this->vehicles as $v)
            @php
                $status = $v->progress_status;
                $badgeClass = match(true) {
                    in_array($status, ['매입중','매입완료','말소완료']) => 'badge-blue',
                    in_array($status, ['판매중','판매완료'])           => 'badge-purple',
                    in_array($status, ['선적중','선적완료'])            => 'badge-amber',
                    in_array($status, ['통관중','통관완료'])             => 'badge-green',
                    in_array($status, ['수출통관중','수출통관완료'])     => 'badge-amber',
                    $status === '거래완료'                             => 'badge-gray',
                    default                                            => 'badge-gray',
                };
            @endphp
            @php
                $unpaidRatio = $v->unpaid_ratio;
                $unpaidAmount = $v->sale_unpaid_amount;
            @endphp
            {{-- wire:key 필수 (jin 2026-08-05) — 없으면 morph 가 행을 순서로만 매칭해서
                 체크박스 checked 가 엉뚱한 행에 남는다("선택해제했는데 체크가 그대로"). --}}
            <tr wire:key="vrow-{{ $v->id }}"
                class="cursor-pointer transition {{ $unpaidRatio === null ? 'hover:bg-gray-50' : '' }}"
                wire:click="openEdit({{ $v->id }})"
                @if($unpaidRatio !== null)
                    data-ratio="{{ number_format($unpaidRatio, 6, '.', '') }}"
                    data-unpaid="{{ (int) round($v->sale_unpaid_amount) }}"
                    data-total="{{ (int) round($v->sale_total_amount) }}"
                    data-currency="{{ $v->currency }}"
                @endif
            >
                <td class="py-3 pr-2" @click.stop>
                    @if($v->isItem())
                        {{-- 🧩 품목은 서류 선택(shipDocIds)에 넣지 않는다 — 홀딩용으로 따로 고른다. --}}
                        <input type="checkbox" wire:model.live="holdItemIds" value="{{ $v->id }}" class="rounded border-blue-300 text-blue-600" title="{{ __('item.hold_pick_title') }}" data-hold-pick />
                    @elseif($v->sales_channel === 'export')
                        <input type="checkbox" wire:model.live="shipDocIds" value="{{ $v->id }}" class="rounded border-gray-300" title="{{ __('vehicle.shipdoc_select_title') }}" />
                    @endif
                </td>
                <td class="py-3 pr-2 whitespace-nowrap text-xs" data-kind="{{ $v->isItem() ? 'item' : 'car' }}">
                    @if($v->isItem())<span class="badge-blue rounded-full px-1.5 py-0.5 text-[10px] font-bold">{{ __('item.kind_item') }}</span>@else<span class="text-gray-500">{{ __('item.kind_car') }}</span>@endif
                </td>
                <td class="py-3 pr-4 font-mono font-medium text-gray-800">
                    @if($v->isItem())
                        {{-- 🧩 품목 — 차량번호 자리에 품목명, 번호는 작게. 묶여 있으면 어느 차인지. --}}
                        <span class="font-sans">{{ $v->hold_vehicle_id ? '└ ' : '' }}{{ $v->item_name }}</span>
                        <span class="block text-[10px] font-normal text-gray-500">{{ $v->vehicle_number }}@if($v->holdVehicle) · {{ __('item.held_child', ['plate' => $v->holdVehicle->vehicle_number]) }}@endif</span>
                    @else
                    {{ $v->vehicle_number }}
                    @if(($v->held_items_count ?? 0) > 0)
                        <span class="ml-1 whitespace-nowrap rounded-full bg-red-100 px-1.5 py-0.5 text-[10px] font-bold text-red-700" data-held-badge>{{ __('item.held_badge', ['count' => $v->held_items_count]) }}</span>
                    @endif
                    @endif
                    {{-- karaba(2026-07-12): 매매상 잔금 10일 임박 배지 (거래처구분 매매상 + 계약금 + 미납) --}}
                    @php $balDays = $v->purchase_balance_due_days; @endphp
                    @if($balDays !== null)
                        <span class="ml-1 whitespace-nowrap rounded-full bg-red-100 px-1.5 py-0.5 text-[10px] font-bold text-red-700" title="{{ __('vehicle.field.is_dealer_purchase') }}">
                            {{ $balDays >= 0 ? __('vehicle.balance_badge', ['d' => $balDays]) : __('vehicle.balance_badge_overdue') }}
                        </span>
                    @endif
                    {{-- 보증금 매입 마커 (2026-07-23) — 판매완료(완납)=초록 / 미완납=주황. 표시 전용 --}}
                    @php $depState = $v->deposit_purchase_state; @endphp
                    @if($depState !== null)
                        <span class="ml-1 whitespace-nowrap rounded-full px-1.5 py-0.5 text-[10px] font-bold {{ $depState === 'paid' ? 'bg-green-100 text-green-700' : 'bg-amber-100 text-amber-700' }}"
                              title="{{ $depState === 'paid' ? __('vehicle.deposit_purchase_paid') : __('vehicle.deposit_purchase_waiting') }}">
                            {{ $depState === 'paid' ? __('vehicle.deposit_badge_paid') : __('vehicle.deposit_badge_waiting') }}
                        </span>
                    @endif
                    {{-- 바이어 미정 매입 (2026-08-09) — 투기 매입. 바이어 지정 시 자동 해제된다. --}}
                    @if($v->buyer_undecided)
                        <span class="ml-1 whitespace-nowrap rounded-full bg-slate-100 px-1.5 py-0.5 text-[10px] font-bold text-slate-600"
                              title="{{ __('vehicle.buyer_undecided_title') }}">{{ __('vehicle.buyer_undecided_badge') }}</span>
                    @endif
                    {{-- 내수(국내 판매) — 판매 바이어에 내수가 켜져 있으면 붙는다 (jin 2026-09-08).
                         ⚠️ buyer 는 위에서 eager load 한다 — 행마다 조회하면 N+1. --}}
                    @if($v->isDomesticSale())
                        {{-- ⚠️ 색은 **빌드된 CSS 에 이미 있는 것**만 쓴다 — 없으면 배경이 안 깔려
                             회색으로만 보인다(SKILLS §8 #50). teal 은 board 뱃지(blue·purple)와도 구분된다.
                             🏠 통화가 아직 원화가 아니면 **다른 색 + 다른 말**로 구분한다 — 같은 뱃지로
                                두면 「내수로 정산된다」로 읽히는데 실제로는 수출 공식으로 나간다. --}}
                        @php $domesticPending = $v->isDomesticAwaitingKrw(); @endphp
                        <span class="ml-1 whitespace-nowrap rounded-full px-1.5 py-0.5 text-[10px] font-bold {{ $domesticPending ? 'bg-amber-100 text-amber-700' : 'bg-teal-100 text-teal-700' }}"
                              title="{{ $domesticPending ? __('vehicle.domestic.awaiting_krw', ['currency' => $v->currency]) : __('buyer.field.domestic') }}">{{ $domesticPending ? __('vehicle.domestic.badge_pending') : __('vehicle.domestic.badge') }}</span>
                    @endif
                    {{-- board 요청·확인 신호 (2026-08-09) — 영업이 board 에서 보낸 신호를 여기서 바로 본다.
                         ⚠️ 위 뱃지들과 나란히 서므로 라벨은 4자 고정. 여러 개면 아래로 흐르게 flex-wrap.
                         type 을 여기서 열거하지 말 것 — TYPE_META 를 돌면 새 신호가 자동으로 뜬다
                         (열거하면 type 이 늘 때 **에러 없이 뱃지만 안 뜬다**). --}}
                    @php $brqTypes = $v->open_board_request_types; @endphp
                    @if($brqTypes !== [])
                        <span class="inline-flex flex-wrap gap-1 align-middle">
                            @foreach(\App\Models\BoardRequest::TYPE_META as $brqType => $brqMeta)
                                @if(in_array($brqType, $brqTypes, true))
                                    <span class="ml-1 whitespace-nowrap rounded-full px-1.5 py-0.5 text-[10px] font-bold {{ match ($brqMeta['color']) {
                                              'purple' => 'bg-purple-100 text-purple-700',
                                              'amber' => 'bg-amber-100 text-amber-700',
                                              default => 'bg-blue-100 text-blue-700',
                                          } }}"
                                          title="{{ __($brqMeta['title']) }}">{{ __($brqMeta['badge']) }}</span>
                                @endif
                            @endforeach
                        </span>
                    @endif
                    {{-- 🏷️ DP/FD — 바이어 컬럼이 꺼져 있을 때만 여기(차량번호 옆)에 그린다(그 컬럼은 끌 수 있다). 켜져 있으면 바이어 옆 하나만(jin 11-01). --}}
                    <span x-show="!visible['buyer']" x-cloak><x-erp.deal-badge :type="$v->deal_type" /></span>
                </td>
                @php if ($this->colOn('brand_model')): @endphp<td class="py-3 pr-4 text-gray-700" x-show="visible['brand_model']">
                    {{ $v->brand }} {{ $v->model_type }}
                    @if($v->year)<span class="text-xs text-gray-400">({{ $v->year }})</span>@endif
                </td>@php endif; @endphp
                @php if ($this->colOn('vin')): @endphp<td class="py-3 pr-4 font-mono text-xs text-gray-600" x-show="visible['vin']">{{ $v->nice_reg_vin ?: '-' }}</td>@php endif; @endphp
                <td class="py-3 pr-4">
                    @if($v->isItem())<span class="badge {{ $status === '거래완료' ? 'badge-green' : 'badge-amber' }}">{{ $status === '거래완료' ? __('item.status_done') : __('item.status_receiving') }}</span>@else<span class="badge {{ $badgeClass }}" title="{{ __('domain.progress_hint.'.$status) }}">{{ __('domain.progress.'.$status) }}</span>@endif
                    {{-- 운항 뱃지 (jin 2026-08-09) — 진행상태와 별개 축이라 나란히 붙인다. 도착은 ETA 경과 = 추정. --}}
                    @if($v->sailing_status === \App\Models\Vehicle::SAILING_IN_TRANSIT)
                        <span class="badge badge-blue" title="{{ __('vehicle.tooltip.sailing', ['ship' => $v->shipping_date?->format('Y-m-d'), 'eta' => $v->eta_date?->format('Y-m-d')]) }}">🚢</span>
                    @elseif($v->sailing_status === \App\Models\Vehicle::SAILING_ARRIVED)
                        <span class="badge badge-teal" title="{{ __('vehicle.tooltip.arrived', ['eta' => $v->eta_date?->format('Y-m-d')]) }}">⚓</span>
                    @endif
                    @if($v->isPurchaseCancelled())<span class="badge {{ in_array($v->cancel_status_label, ['미수마감', '취소완료'], true) ? 'badge-gray' : 'badge-red' }}" data-cancel-badge>{{ $v->cancel_status_label }}</span>@endif
                    {{-- 💸 매입 미지급 병기 (jin 2026-09-10) — 진행상태가 「판매중」이어도 매입 잔금이 남았으면
                         그 사실이 목록에서 보여야 한다. 실측 heymanerp: 미지급 30대 중 26대(87%)가
                         판매중·선적완료·거래완료라 진행상태만 보면 매입이 끝난 것처럼 보였다.
                         ⚠️ 「매입중」일 때는 안 붙인다 — 같은 말이 두 번 되어 뜻이 흐려진다.
                         N+1 없음: purchaseBalancePayments 가 목록에서 이미 eager load 된다(:2109). --}}
                    @if($status !== '매입중' && $v->purchase_price > 0 && ($pUnpaid = $v->purchase_unpaid_amount) > 0)
                        {{-- 🖱️ 누르면 진행상태 pill 「매입중」이 켜진다 — **pill 과 같은 동작**이어야 한다.
                             한때 별도 필터(미지급 전용)를 걸었는데, 같은 낱말이 두 결과를 내면 더 헷갈린다.
                             ⚠️ `.stop` 필수 — 행 전체가 openEdit 이라 안 막으면 편집 패널이 열린다. --}}
                        <button type="button" wire:click.stop="cycleProgress('매입중')"
                                class="badge badge-blue cursor-pointer hover:brightness-95"
                                title="{{ __('vehicle.purchase_unpaid_badge_title', ['amount' => number_format($pUnpaid)]) }}">{{ __('domain.progress.매입중') }}</button>
                    @endif
                </td>
                @php if ($this->colOn('purchase_date')): @endphp<td class="py-3 pr-4 text-gray-500" x-show="visible['purchase_date']">{{ $v->purchase_date?->format('Y-m-d') ?? '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('sale_date')): @endphp<td class="py-3 pr-4 text-gray-500" x-show="visible['sale_date']">{{ $v->sale_date?->format('Y-m-d') ?? '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('shipping_date')): @endphp<td class="py-3 pr-4 text-gray-500" x-show="visible['shipping_date']">{{ $v->shipping_date?->format('Y-m-d') ?? '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('eta_date')): @endphp<td class="py-3 pr-4 text-gray-500" x-show="visible['eta_date']">{{ $v->eta_date?->format('Y-m-d') ?? '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('bl_issue_date')): @endphp<td class="py-3 pr-4 text-gray-500" x-show="visible['bl_issue_date']">{{ $v->bl_issue_date?->format('Y-m-d') ?? '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('deregistration_date')): @endphp<td class="py-3 pr-4 text-gray-500" x-show="visible['deregistration_date']">{{ $v->deregistration_date?->format('Y-m-d') ?? '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('export_declaration_number')): @endphp<td class="py-3 pr-4 font-mono text-xs text-gray-600" x-show="visible['export_declaration_number']">{{ $v->export_declaration_number ?: '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('vessel_name')): @endphp<td class="py-3 pr-4 text-xs text-gray-600" x-show="visible['vessel_name']">{{ $v->vessel_name ?: '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('container_number')): @endphp<td class="py-3 pr-4 font-mono text-xs text-gray-600" x-show="visible['container_number']">{{ $v->container_number ?: '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('bl_number')): @endphp<td class="py-3 pr-4 font-mono text-xs text-gray-600" x-show="visible['bl_number']">{{ $v->bl_number ?: '-' }}</td>@php endif; @endphp
                {{-- 발송 4칸 — 캐시 컬럼이라 join 없이 뜬다(원본은 vehicle_shipments 행). --}}
                @php if ($this->colOn('ems_tracking')): @endphp<td class="py-3 pr-4 font-mono text-xs text-gray-600" x-show="visible['ems_tracking']">{{ $v->ems_tracking_no_cache ?: '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('dhl_tracking')): @endphp<td class="py-3 pr-4 font-mono text-xs text-gray-600" x-show="visible['dhl_tracking']">{{ $v->dhl_tracking_no_cache ?: '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('shipping_sent_date')): @endphp<td class="py-3 pr-4 text-gray-500" x-show="visible['shipping_sent_date']">{{ $v->shipping_sent_date_cache?->format('Y-m-d') ?? '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('ems_fee')): @endphp<td class="py-3 pr-4 text-right text-gray-600" x-show="visible['ems_fee']">{{ $v->ems_fee_total_cache ? number_format($v->ems_fee_total_cache) : '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('dhl_fee')): @endphp<td class="py-3 pr-4 text-right text-gray-600" x-show="visible['dhl_fee']">{{ $v->dhl_fee_total_cache ? number_format($v->dhl_fee_total_cache) : '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('shipping_fee')): @endphp<td class="py-3 pr-4 text-right text-gray-600" x-show="visible['shipping_fee']">{{ $v->shipping_fee_total_cache ? number_format($v->shipping_fee_total_cache) : '-' }}</td>@php endif; @endphp
                <td class="py-3 pr-4 text-gray-500">{{ $v->salesman?->name ?? '-' }}</td>
                @php if ($this->colOn('purchase_from')): @endphp<td class="py-3 pr-4 text-gray-500" x-show="visible['purchase_from']">{{ $v->purchase_from ?: '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('buyer')): @endphp<td class="py-3 pr-4 text-gray-500" x-show="visible['buyer']">{{ $v->buyer?->name ?? '-' }}{{-- 🏷️ DP/FD = 그 바이어와의 거래 표시라 바이어 옆(jin 11-01) --}}<x-erp.deal-badge :type="$v->deal_type" /></td>@php endif; @endphp
                @php if ($this->colOn('consignee')): @endphp<td class="py-3 pr-4 text-gray-500" x-show="visible['consignee']">{{ $v->effective_consignee?->name ?? '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('sales_channel')): @endphp<td class="py-3 pr-4 text-gray-500" x-show="visible['sales_channel']">{{ $v->sales_channel ? __('domain.channel.'.$v->sales_channel) : '-' }}</td>@php endif; @endphp
                @php if ($this->colOn('currency_rate')): @endphp<td class="py-3 pr-4 text-right text-gray-500 text-xs" x-show="visible['currency_rate']">
                    {{ $v->currency }}
                    @if($v->exchange_rate && $v->exchange_rate != 1)
                        <br><span class="text-[10px]">{{ number_format($v->exchange_rate, 2) }}</span>
                    @endif
                </td>@php endif; @endphp
                @php if ($this->colOn('purchase_price')): @endphp<td class="py-3 pr-4 text-right text-gray-600" x-show="visible['purchase_price']">
                    @if($v->purchase_price > 0)₩{{ number_format($v->purchase_price) }}@else -@endif
                </td>@php endif; @endphp
                {{-- 매입총액 = 매입가 + 매도비 (jin 2026-10-14). 단일 출처 = Vehicle::purchase_total_amount (§13 총매입액). --}}
                @php if ($this->colOn('purchase_total')): @endphp<td class="py-3 pr-4 text-right font-medium text-gray-700" x-show="visible['purchase_total']">
                    @if($v->purchase_price > 0)₩{{ number_format($v->purchase_total_amount) }}@else -@endif
                </td>@php endif; @endphp
                @php if ($this->colOn('sale_price')): @endphp<td class="py-3 pr-4 text-right font-medium text-gray-800" x-show="visible['sale_price']">
                    @if($v->sale_price > 0)
                        {{ number_format($v->sale_price) }} <span class="text-xs text-gray-400">{{ $v->currency }}</span>
                    @else -
                    @endif
                </td>@php endif; @endphp
                @php if ($this->colOn('sale_total')): @endphp<td class="py-3 pr-4 text-right font-medium text-gray-700" x-show="visible['sale_total']">
                    @if($v->sale_price > 0)
                        {{ number_format($v->sale_total_amount) }} <span class="text-xs text-gray-400">{{ $v->currency }}</span>
                    @else -
                    @endif
                </td>@php endif; @endphp
                {{-- 정산 단계 (jin 2026-09-07) — 판정은 Vehicle::settlementStage() 단일 출처.
                     🚫 인코텀즈·운임비를 여기서 다시 평가하지 말 것(게이트 = isFreightConfirmedForSettlement). --}}
                @php if ($this->colOn('settlement_stage')): @endphp<td class="py-3 pr-4" x-show="visible['settlement_stage']">
                    @php $stage = $v->settlementStage(); @endphp
                    @if($stage === \App\Models\Vehicle::SETTLEMENT_STAGE_DONE)
                        <span class="badge badge-gray">{{ __('vehicle.settlement_badge.done') }}</span>
                    @elseif($stage === \App\Models\Vehicle::SETTLEMENT_STAGE_WAITING)
                        <span class="badge badge-blue">{{ __('vehicle.settlement_badge.waiting') }}</span>
                    @elseif($stage === \App\Models\Vehicle::SETTLEMENT_STAGE_FREIGHT)
                        <span class="badge badge-amber">{{ __('vehicle.settlement_badge.freight') }}</span>
                    @else -
                    @endif
                </td>@php endif; @endphp
                @php if ($this->colOn('transport_fee')): @endphp<td class="py-3 pr-4 text-right text-gray-600" x-show="visible['transport_fee']">
                    @if($v->transport_fee > 0){{ number_format($v->transport_fee) }} <span class="text-xs text-gray-400">{{ $v->currency }}</span>@else -@endif
                </td>@php endif; @endphp
                {{-- 운임비(USD) — 기록칸(계산 미포함). 판매통화 운임비와 헷갈리지 않게 USD 를 붙여 찍는다. --}}
                @php if ($this->colOn('transport_fee_usd')): @endphp<td class="py-3 pr-4 text-right text-gray-600" x-show="visible['transport_fee_usd']">
                    @if($v->transport_fee_usd > 0){{ number_format($v->transport_fee_usd) }} <span class="text-xs text-gray-400">USD</span>@else -@endif
                </td>@php endif; @endphp
                @php if ($this->colOn('unpaid_amount')): @endphp<td class="py-3 pr-4 text-right text-gray-600" x-show="visible['unpaid_amount']">
                    {{-- 미수금은 **판매통화 단위**다(sale_unpaid_amount). 원화 기호를 리터럴로 박으면
                         EUR·USD 차가 원화로 위장된다(jin 2026-09-11). 옆 운임비 칸·호버 툴팁과 같은 표기.
                         가드 = VehicleListCurrencyLabelTest --}}
                    @if($unpaidAmount > 0){{ number_format($unpaidAmount) }} <span class="text-xs text-gray-400">{{ $v->currency }}</span>@else -@endif
                </td>@php endif; @endphp
                @php if ($this->colOn('unpaid_ratio')): @endphp<td class="py-3 pr-4 text-right text-xs" x-show="visible['unpaid_ratio']">
                    @if($unpaidRatio === null)<span class="text-gray-300">-</span>
                    @elseif($unpaidRatio <= 0)<span class="text-green-600 font-medium">{{ __('vehicle.fully_paid') }}</span>
                    @else <span class="text-amber-600">{{ number_format((1 - $unpaidRatio) * 100, 0) }}%</span>
                    @endif
                </td>@php endif; @endphp
                <td class="py-3 text-right">
                    <button wire:click.stop="delete({{ $v->id }})"
                            wire:confirm="{{ __('vehicle.delete_confirm', ['number' => $v->vehicle_number]) }}"
                            class="text-xs text-red-400 hover:text-red-600">{{ __('vehicle.delete') }}</button>
                </td>
            </tr>
            @empty
            <tr><td colspan="33" class="py-12 text-center text-sm text-gray-400">
                @if ($this->perPage === 0)
                    {{ __('vehicle.count_only_hint', ['count' => $this->vehicles->total()]) }}
                @else
                    {{ __('vehicle.empty') }}
                @endif
            </td></tr>
            @endforelse
        </tbody>
        </table>
    </div>
</div>
@php endif; @endphp

{{-- 회의확장씬 #10 Phase 2-3 (2026-05-23) — 컬럼 토글 Alpine 컴포넌트 (localStorage 캐시). --}}
<script>
/**
 * 📱 화면 폭을 서버에 알려준다. `known` = 서버가 이미 아는 값(null = 모름).
 *
 * 🚨 도장(_done)은 **성공한 뒤에** 찍는다 — 먼저 찍으면 $wire 가 아직 없을 때
 *    그 페이지 수명 동안 재시도가 없다(§8 #91-C 의 「2번 새로고침해야 컬럼이 나온다」가 그것).
 * 🔑 서버가 이미 같은 값을 알면 **왕복하지 않는다** — 매 페이지 로드마다 왕복이 붙으면
 *    고치려던 것(큰 응답)이 두 번 오간다.
 */
function vehicleViewportSync(known) {
    const MQ = window.matchMedia('(max-width: 639.98px)');   // Tailwind `sm` = 640px
    return {
        _sent: null,          // 서버에 보낸 값(= 서버가 아는 값)
        report() {
            const isMobile = MQ.matches;
            const acked = this._sent === null ? known : this._sent;
            if (acked === isMobile) { return; }              // 서버가 이미 안다 — 왕복 안 함
            if (!this.$wire) {
                // Alpine 이 Livewire 보다 먼저 살아난 경우 — 깨어날 신호를 한 번 단다.
                //   🚨 여기서 _sent 를 찍으면 안 된다(§8 #91-C) — 못 보냈는데 보냈다고 남으면 재시도가 없다.
                document.addEventListener('livewire:initialized', () => this.report(), { once: true });
                return;
            }
            this.$wire.syncViewport(isMobile);
            this._sent = isMobile;
        },
        init() {
            this.report();
            // 🚨 **창 크기가 바뀌면 다시 알려야 한다.** 안 하면 데스크탑으로 기억된 화면을
            //    640px 아래로 줄였을 때 표는 CSS 가 숨기고 카드는 서버가 안 그려 **화면이 빈다.**
            //    (반대 방향도 같다 — 폰 가로모드·태블릿 회전·브라우저 확대.)
            MQ.addEventListener('change', () => this.report());
        },
    };
}

function vehicleColumnsToggle(columns, serverKnows) {
    const STORAGE_KEY = 'car_erp_vehicles_columns_v3';   // v3: 기본=브랜드/차종·매입일·말소일·판매총액 (jin 2026-07-07)
    const defaultVisible = {
        brand_model: true, purchase_date: true, deregistration_date: true, sale_total: true,
        transport_fee: true, transport_fee_usd: false, purchase_from: false,
        vin: false, sale_price: false,
        sale_date: false, shipping_date: false, eta_date: false, bl_issue_date: false,
        export_declaration_number: false, vessel_name: false, container_number: false, bl_number: false,
        ems_tracking: false, dhl_tracking: false, shipping_sent_date: false,
        ems_fee: false, dhl_fee: false, shipping_fee: false,
        currency_rate: false, purchase_price: false, purchase_total: false,
        unpaid_amount: false, unpaid_ratio: false,
        buyer: false, consignee: false, sales_channel: false,
        settlement_stage: false,
    };
    return {
        open: false,
        visible: {},
        // 🚨 라벨은 **밖에서 받는다** — 이 <script> 는 0열이라 Livewire 4 가 통째로 뽑아
        //    별도 JS 모듈로 서빙하고, **그때 Blade 를 컴파일하지 않는다**
        //    (`SingleFileParser::extractScriptPortion`, 「column 0 = root-level」 규칙).
        //    여기에 Blade 지시어(json·중괄호 보간)를 쓰면 브라우저가 그 글자를 그대로 받아
        //    SyntaxError 로 죽고, 모듈 전체가 실행되지 않는다.
        togglableColumns: columns,
        init() {
            if (this._inited) {
                return;   // x-data 의 자동 init() 과 x-init="init()" 이 둘 다 부른다 — 한 번만.
            }
            this._inited = true;
            const saved = localStorage.getItem(STORAGE_KEY);
            const parsed = saved ? JSON.parse(saved) : {};
            for (const key in defaultVisible) {
                this.visible[key] = parsed[key] !== undefined ? parsed[key] : defaultVisible[key];
            }
            this.pushToServer();
            // $wire 가 아직 없어 못 보냈으면 Livewire 가 준비된 뒤 한 번 더 시도한다.
            //   이게 없으면 그 페이지에서는 영영 안 보내져 「새로고침 두 번」이 된다.
            if (this._pushed === null) {
                document.addEventListener('livewire:initialized', () => this.pushToServer(), { once: true });
                queueMicrotask(() => this.pushToServer());
            }
        },
        _inited: false,
        toggle(key) {
            this.visible[key] = !this.visible[key];
            localStorage.setItem(STORAGE_KEY, JSON.stringify(this.visible));
            this.pushToServer();
        },
        resetDefaults() {
            this.visible = { ...defaultVisible };
            localStorage.setItem(STORAGE_KEY, JSON.stringify(this.visible));
            this.pushToServer();
        },
        /**
         * 표시 컬럼을 서버에 알린다 — 그래야 **안 보이는 칸을 애초에 안 그린다**.
         * 실측(4,288대): 100행 HTML 908KB → 안 보이는 22칸을 빼면 절반 이하.
         *
         * ⚠️ 값이 서버와 같으면 보내지 않는다. 안 그러면 화면을 열 때마다 쓸데없는 왕복이 는다.
         * ⚠️ 서버가 아직 모르는 동안에도 화면은 정확하다 — x-show 가 그대로 남아 가리기 때문.
         */
        pushToServer() {
            const on = Object.keys(this.visible).filter((k) => this.visible[k]).sort();
            const now = JSON.stringify(on);
            if (now === this._pushed) {
                return;
            }
            // 🚨 2026-09-11 (jin «새로고침 2번 해야 컬럼이 나온다») — 예전엔 여기서 도장(_pushed)을
            //    **먼저** 찍고 그다음에 $wire 를 확인했다. Alpine 이 Livewire 보다 먼저 살아나면
            //    그 한 번이 조용히 유실되고, 도장은 이미 찍혀 있어 **그 페이지 수명 동안 재시도가 없다.**
            //    그래서 첫 새로고침은 낡은 세션으로 그려지고 두 번째부터 맞았다.
            //    ⇒ 보낸 뒤에 찍는다. 못 보냈으면 도장을 안 남겨 다음 기회에 다시 시도한다.
            if (!this.$wire) {
                return;
            }
            this.$wire.syncVisibleColumns(on);
            this._pushed = now;
        },
        // 🔑 **서버가 이미 아는 값으로 도장을 미리 찍는다** (jin 2026-09-21).
        //    쿠키 덕에 서버가 첫 렌더부터 컬럼을 아는 경우가 대부분인데, 예전엔 그래도
        //    매 페이지 로드마다 `syncVisibleColumns` 왕복이 한 번씩 더 나갔다
        //    (100행이면 그 응답이 500KB 대다). 같으면 아예 안 보낸다.
        //    ⚠️ 다르면 종전대로 보낸다 — 「안 보내고 끝」이 아니다.
        _pushed: Array.isArray(serverKnows) && serverKnows.length
            ? JSON.stringify([...serverKnows].sort())
            : null,
    };
}
</script>

{{-- ── 모바일 카드 리스트 ─────────────────────────────────────────
     🚫 여기도 `@if` 금지 — 위와 같은 이유. --}}
@php if ($this->renderMobileList()): @endphp
<div class="block sm:hidden space-y-2">
    @forelse($this->vehicles as $v)
    @php
        $status = $v->progress_status;
        $badgeClass = match(true) {
            in_array($status, ['매입중','매입완료','말소완료']) => 'badge-blue',
            in_array($status, ['판매중','판매완료'])           => 'badge-purple',
            in_array($status, ['선적중','선적완료'])            => 'badge-amber',
            in_array($status, ['통관중','통관완료'])             => 'badge-green',
            in_array($status, ['수출통관중','수출통관완료'])     => 'badge-amber',
            $status === '거래완료'                             => 'badge-gray',
            default                                            => 'badge-gray',
        };
    @endphp
    <div wire:key="vcard-{{ $v->id }}" class="card-tight flex items-center justify-between cursor-pointer" wire:click="openEdit({{ $v->id }})">
        <div class="flex items-center gap-2">
            @if($v->sales_channel === 'export' && ! $v->isItem())
                <input type="checkbox" wire:model.live="shipDocIds" value="{{ $v->id }}" @click.stop
                       class="rounded border-gray-300" title="{{ __('vehicle.shipdoc_select_title') }}" />
            @endif
        <div class="space-y-0.5">
            <div class="font-mono font-semibold text-gray-800">
                @if($v->isItem())<span class="badge-blue mr-1 rounded-full px-1.5 py-0.5 text-[10px] font-bold">{{ __('item.kind_item') }}</span><span class="font-sans">{{ $v->item_name }}</span> <span class="text-[10px] font-normal text-gray-500">{{ $v->vehicle_number }}</span>@else{{ $v->vehicle_number }}@endif
                @if(! $v->isItem() && ($v->held_items_count ?? 0) > 0)<span class="ml-1 whitespace-nowrap rounded-full bg-red-100 px-1.5 py-0.5 text-[10px] font-bold text-red-700">{{ __('item.held_badge', ['count' => $v->held_items_count]) }}</span>@endif
                @php $balDaysM = $v->purchase_balance_due_days; @endphp
                @if($balDaysM !== null)
                    <span class="ml-1 whitespace-nowrap rounded-full bg-red-100 px-1.5 py-0.5 text-[10px] font-bold text-red-700">
                        {{ $balDaysM >= 0 ? __('vehicle.balance_badge', ['d' => $balDaysM]) : __('vehicle.balance_badge_overdue') }}
                    </span>
                @endif
            </div>
            <div class="text-xs text-gray-500">{{ $v->brand }} {{ $v->model_type }}<x-erp.deal-badge :type="$v->deal_type" /></div>
            <div class="flex items-center gap-1.5">
                @if($v->isItem())<span class="badge {{ $status === '거래완료' ? 'badge-green' : 'badge-amber' }}">{{ $status === '거래완료' ? __('item.status_done') : __('item.status_receiving') }}</span>@else<span class="badge {{ $badgeClass }}" title="{{ __('domain.progress_hint.'.$status) }}">{{ __('domain.progress.'.$status) }}</span>@endif
                @if($v->sailing_status === \App\Models\Vehicle::SAILING_IN_TRANSIT)
                    <span class="badge badge-blue">🚢</span>
                @elseif($v->sailing_status === \App\Models\Vehicle::SAILING_ARRIVED)
                    <span class="badge badge-teal">⚓</span>
                @endif
                @if($v->isPurchaseCancelled())<span class="badge {{ in_array($v->cancel_status_label, ['미수마감', '취소완료'], true) ? 'badge-gray' : 'badge-red' }}" data-cancel-badge>{{ $v->cancel_status_label }}</span>@endif
                @if($v->sale_price > 0)
                    <span class="text-xs font-medium text-gray-700">{{ number_format($v->sale_price) }} {{ $v->currency }}</span>
                @endif
            </div>
        </div>
        </div>
        <div class="text-xs text-gray-400 text-right">
            <div>{{ $v->salesman?->name ?? '-' }}</div>
            <div>{{ $v->purchase_date?->format('m/d') ?? '' }}</div>
        </div>
    </div>
    @empty
    <div class="py-12 text-center text-sm text-gray-400">
        @if ($this->perPage === 0)
            {{ __('vehicle.count_only_hint', ['count' => $this->vehicles->total()]) }}
        @else
            {{ __('vehicle.empty') }}
        @endif
    </div>
    @endforelse
</div>
@php endif; @endphp

{{-- ── 데이터 도구 (내려받기·일괄기입) ─────────────────────────────────
     ⚠️ 페이지네이션을 이 flex 행 안에 두지 말 것 — `justify-between` 이 오른쪽 끝으로 밀어
        우하단 [통관서류 알람] 카드와 겹친다. 공용 뷰의 가운데 정렬도 그 안에선 안 먹는다.
        재고·채권 화면처럼 **아래 독립 블록**으로 둔다(jin 2026-08-27). --}}
<div class="flex flex-col gap-3 sm:flex-row sm:items-center">
    {{-- flex-wrap + 버튼마다 whitespace-nowrap(컨테이너에 두면 안의 내려받기 팝오버까지 상속된다) — 폰에서 버튼 5개가 한 줄에 눌려 「적/재/양/식」처럼 글자가 세로로 쪼개졌다(2026-10-13). --}}
    <div class="flex flex-wrap items-center gap-2">
        @if(auth()->user()->canAccessAdmin())
        {{-- 차량 일괄적재 빈 양식 다운로드 (super/admin 마이그레이션 도구). 데이터 없는 빈 양식이라 PII·회계 0. --}}
        <a href="{{ route('erp.vehicles.import-template') }}"
           class="inline-flex items-center gap-1 whitespace-nowrap rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-600 hover:bg-gray-50">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M7 10l5 5 5-5M12 15V3"/></svg>
            {{ __('vehicle.import_template_btn') }}
        </a>
        @endif
        @if(auth()->user()->canAccessClearance())
        {{-- 선적일·ETA 일괄 지정 (jin 2026-07-28) — 한 선박에 실린 차량을 필터로 추린 뒤 날짜를 한 번에. --}}
        <button type="button" wire:click="openBulkDate"
                class="inline-flex items-center gap-1 whitespace-nowrap rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-600 hover:bg-gray-50">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
            {{ __('vehicle.bulk_date.btn') }}
        </button>
        @endif
        {{-- 데이터 내려받기 팝오버 (전 ERP role — canScopeVehicle 스코핑). 범위(현재필터/전체) + 컬럼 선택.
             정산 그룹은 정산 접근 role(재무·관리·admin·super)에게만 노출·허용. 선택 컬럼은 서버 화이트리스트 교집합. --}}
        @php $allowSettlement = auth()->user()->canSeeSettlementScreen();
             $exportCols = (new \App\Services\VehicleExportService)->columnsForUi($allowSettlement);
             $exportAllKeys = array_merge(...array_map('array_keys', array_values($exportCols))); @endphp
        <div class="relative" x-data="{
                open: false, scope: 'current', showCols: false,
                cols: Object.fromEntries(@js($exportAllKeys).map(k => [k, true])),
                {{-- 식별 열(차량번호·차대번호)은 못 끈다 — 서버도 되돌리므로 화면만 꺼두면 거짓말이 된다. --}}
                pinned: @js(\App\Services\VehicleExportService::IDENTITY_COLUMNS),
                allChecked(keys) { return keys.every(k => this.cols[k]); },
                setGroup(keys, v) { keys.forEach(k => { if (v || !this.pinned.includes(k)) this.cols[k] = v; }); },
                download() {
                    const sel = Object.keys(this.cols).filter(k => this.cols[k]);
                    if (!sel.length) { alert(@js(__('vehicle.export_pick_col'))); return; }
                    const p = new URLSearchParams({ scope: this.scope, cols: sel.join(',') });
                    if (this.scope === 'current') {
                        if ($wire.search) p.set('q', $wire.search);
                        if ($wire.progressFilter) p.set('progress', $wire.progressFilter);
                        if ($wire.excludeStatuses && $wire.excludeStatuses.length) p.set('exclude', $wire.excludeStatuses.join(','));
                        if ($wire.sailingFilter) p.set('sailing', $wire.sailingFilter);
                        if ($wire.dealFilter) p.set('deal', $wire.dealFilter);
                        if ($wire.shipmentFilter) p.set('ship', $wire.shipmentFilter);
                        if ($wire.shipmentMonth) p.set('shipmonth', $wire.shipmentMonth);
                        if ($wire.kindFilter) p.set('kind', $wire.kindFilter);   // 🧩 구분(차량 / 품목)
                        {{-- board 요청 뱃지 필터 — 안 넘기면 화면은 6대인데 엑셀은 전체가 나온다. --}}
                        if ($wire.boardFilters && $wire.boardFilters.length) p.set('brq', $wire.boardFilters.join(','));
                        p.set('dateType', $wire.dateType || 'purchase');
                        if ($wire.dateFrom) p.set('dateFrom', $wire.dateFrom);
                        if ($wire.dateTo) p.set('dateTo', $wire.dateTo);
                        if ($wire.salesmanId) p.set('salesmanId', $wire.salesmanId);
                        {{-- 누적검색·선적요청 딥링크(?ids=) — 안 넘기면 화면은 3대인데 엑셀은 전체가 나온다. --}}
                        if ($wire.ids) p.set('ids', $wire.ids);
                    }
                    window.location.href = '{{ route('erp.vehicles.export') }}?' + p.toString();
                    this.open = false;
                }
             }">
            <button type="button" @click="open = !open"
                    class="inline-flex items-center gap-1 whitespace-nowrap rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-600 hover:bg-gray-50">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4M17 8l-5-5-5 5M12 3v12"/></svg>
                {{ __('vehicle.export_btn') }}
                <svg class="h-3 w-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
            </button>
            <div x-show="open" x-cloak @click.outside="open = false"
                 class="absolute bottom-full left-0 z-30 mb-1 w-72 rounded-lg border border-gray-200 bg-white p-3 text-sm shadow-lg">
                {{-- 범위 --}}
                <div class="mb-1 flex items-center gap-3">
                    <span class="text-xs font-semibold text-gray-500">{{ __('vehicle.export_scope') }}</span>
                    <label class="flex items-center gap-1"><input type="radio" value="current" x-model="scope"> {{ __('vehicle.export_scope_current') }}</label>
                    <label class="flex items-center gap-1"><input type="radio" value="all" x-model="scope"> {{ __('vehicle.export_scope_all') }}</label>
                </div>
                <p class="mb-2 text-[11px] leading-snug text-gray-400">{{ __('vehicle.export_scope_hint') }}</p>
                <p class="mb-2 text-[11px] leading-snug text-gray-400">{{ __('vehicle.export_pinned_hint') }}</p>
                <hr class="my-2 border-gray-100">
                {{-- 그룹 + 개별 컬럼 --}}
                <div class="max-h-64 space-y-1 overflow-y-auto">
                    @foreach($exportCols as $groupLabel => $colmap)
                        @php $keys = array_keys($colmap); @endphp
                        <label class="flex items-center gap-2 font-medium text-gray-700">
                            <input type="checkbox" :checked="allChecked(@js($keys))"
                                   @change="setGroup(@js($keys), $event.target.checked)">
                            {{ $groupLabel }}
                            <span class="text-xs font-normal text-gray-400">({{ count($colmap) }})</span>
                        </label>
                        <div x-show="showCols" class="ml-5 space-y-0.5">
                            @foreach($colmap as $key => $label)
                                @php $isPinned = in_array($key, \App\Services\VehicleExportService::IDENTITY_COLUMNS, true); @endphp
                                <label class="flex items-center gap-2 text-xs {{ $isPinned ? 'text-gray-400' : 'text-gray-600' }}">
                                    <input type="checkbox" x-model="cols['{{ $key }}']" @if($isPinned) disabled @endif> {{ $label }}
                                    @if($isPinned)<span class="text-[10px] text-gray-400">({{ __('vehicle.export_col_pinned') }})</span>@endif
                                </label>
                            @endforeach
                        </div>
                    @endforeach
                </div>
                <button type="button" @click="showCols = !showCols" class="mt-1 text-xs text-primary-text hover:underline"
                        x-text="showCols ? '{{ __('vehicle.export_cols_collapse') }}' : '{{ __('vehicle.export_cols_expand') }}'"></button>
                <hr class="my-2 border-gray-100">
                <button type="button" @click="download()" class="btn-primary w-full justify-center">{{ __('vehicle.export_do') }}</button>
            </div>
        </div>
        {{-- 탁송비 명세서 일괄 기입 (건바이건 비용, 전체 차량). 면허비는 묶음화면.
             🔀 2026-11-14 (jin) 재무 이상으로 — 2차 정산 비용 기입이 재무 일이다. EMS/DHL 은 종전대로 관리 이상. --}}
        @if(auth()->user()?->canCorrectSecondaryCosts())
        <button type="button" wire:click="openCostImport"
                class="inline-flex items-center gap-1 whitespace-nowrap rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-600 hover:bg-gray-50">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
            {{ __('vehicle.cost_import.btn') }}
        </button>
        @endif
        {{-- 🏦 은행 서류 모아 보내기 (jin 2026-11-26) — 아직 안 보낸 건을 메일 한 통으로. 숫자 = 안 보낸 건수. --}}
        @if(\App\Services\BankRemittanceService::canUse(auth()->user()))
        @php $bankPendingCount = \App\Services\BankRemittanceService::pending(auth()->user())->count(); @endphp
        <button type="button" x-on:click="$dispatch('open-bank-batch')"
                class="inline-flex items-center gap-1 whitespace-nowrap rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-600 hover:bg-gray-50" data-bank-batch-open>
            🏦 {{ __('vehicle.bank.batch_btn') }}
            @if($bankPendingCount > 0)<span class="rounded-full bg-amber-500 px-1.5 text-xs font-semibold text-white" data-bank-batch-badge>{{ $bankPendingCount }}</span>@endif
        </button>
        @endif
        {{-- EMS/DHL 발송 일괄 기입 (jin 2026-08-31) — 「명세서 기입」과 같은 자리. 권한은 관리 이상 그대로. --}}
        @if(auth()->user()?->canApprove())
        <button type="button" wire:click="openShipmentBulk"
                class="inline-flex items-center gap-1 whitespace-nowrap rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-600 hover:bg-gray-50">
            <span class="text-base leading-none">📮</span>
            {{ __('vehicle.ship_import.btn') }}
        </button>
        @endif
    </div>
</div>

<div class="mt-2">{{ $this->vehicles->links() }}</div>

</div>{{-- /flex col --}}

{{-- 🏝️ 편집 패널 섬 — 패널 안 액션은 이 섬만 다시 그린다(클래스 상단 「편집 패널 = 섬」 주석). 
     패널이 여는 모달은 전부 이 섬 안에 둘 것. --}}
@island(name: 'panel', always: true)
{{-- ══════════════════════════════════════════════════════════════ --}}
{{-- 슬라이드 패널                                                  --}}
{{-- ══════════════════════════════════════════════════════════════ --}}
@if($showPanel)
{{-- 큐 18: close confirm — 기존 tab/switch-tab Alpine과 dirty 추적 병합 --}}
<div x-data="{
    tab: 'basic',
    dirty: false,
    confirmOpen: false,
    holdAsk: null,   // 🧩 묶음 풀기 확인 — { id, item, no, unpaid }
    lightbox: { open: false, url: '', name: '', kind: '', items: [], index: 0 },
    // 같은 사진 칸(data-lightbox-group)의 미리보기들을 모아 좌우로 넘긴다 — jin 2026-10-22
    openLightbox(url, name, kind, el) {
        const group = el ? el.closest('[data-lightbox-group]') : null;
        const items = group ? [...group.querySelectorAll('[data-lb-url]')].map(n => ({ url: n.dataset.lbUrl, name: n.dataset.lbName, kind: n.dataset.lbKind })) : [];
        const index = Math.max(0, items.findIndex(i => i.url === url));
        this.lbZoomReset();
        this.lightbox = { open: true, url: url, name: name, kind: kind, items: items, index: index };
    },
    closeLightbox() { this.lightbox.open = false; this.lbZoomReset(); },
    stepLightbox(d) {
        const n = this.lightbox.items.length;
        if (! this.lightbox.open || n < 2) return;
        const i = (this.lightbox.index + d + n) % n;
        this.lbZoomReset();
        this.lightbox = { ...this.lightbox, ...this.lightbox.items[i], index: i };
    },
    // 🔍 Ctrl+휠 = 사진만 확대(브라우저 전체 확대를 가로챈다) · 확대 중 끌기 = 이동 · 더블클릭 = 원래 크기 — jin 2026-11-19
    lbZoom: 1, lbPanX: 0, lbPanY: 0, lbDrag: null,
    lbZoomReset() { this.lbZoom = 1; this.lbPanX = 0; this.lbPanY = 0; this.lbDrag = null; },
    lbWheel(e) {
        if (! e.ctrlKey || ! this.lightbox.open || this.lightbox.kind !== 'image') return;
        e.preventDefault();
        const img = e.currentTarget.querySelector('img[data-lb-img]');
        if (! img) return;
        const z = this.lbZoom;
        const nz = Math.min(5, Math.max(1, z * (e.deltaY < 0 ? 1.2 : 1 / 1.2)));
        if (nz === 1) { this.lbZoomReset(); return; }
        // 마우스가 가리키는 지점이 그 자리에 남게 이동량을 보정한다(확대 기준점 = 사진 중심)
        const r = img.getBoundingClientRect();
        const k = 1 - nz / z;
        this.lbPanX += (e.clientX - (r.left + r.width / 2)) * k;
        this.lbPanY += (e.clientY - (r.top + r.height / 2)) * k;
        this.lbZoom = nz;
    },
    lbDragStart(e) {
        if (this.lbZoom <= 1) return;
        e.preventDefault();
        this.lbDrag = { x: e.clientX - this.lbPanX, y: e.clientY - this.lbPanY };
    },
    lbDragMove(e) {
        if (! this.lbDrag) return;
        this.lbPanX = e.clientX - this.lbDrag.x;
        this.lbPanY = e.clientY - this.lbDrag.y;
    },
    lbDragEnd() { this.lbDrag = null; },
    lbTouchX: null, lbTouchY: null,
    lbTouchStart(e) { this.lbTouchX = e.changedTouches[0].clientX; this.lbTouchY = e.changedTouches[0].clientY; },
    lbTouchEnd(e) {
        if (this.lbTouchX === null) return;
        const dx = e.changedTouches[0].clientX - this.lbTouchX, dy = e.changedTouches[0].clientY - this.lbTouchY;
        this.lbTouchX = null;
        if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy)) this.stepLightbox(dx < 0 ? 1 : -1);
    },
    attemptClose() {
        if ($wire.showPurchaseGate) { $wire.cancelPurchaseGate(); return; }   // 미수 게이트 모달이 최상위(z-110)
        if ($wire.quickAddOpen) { $wire.cancelQuickAdd(); return; }     // 바이어/컨사이니 quick-add 모달이 최상위 — ESC는 그것부터 닫음
        if ($wire.showMailModal) { $wire.closeMailModal(); return; }   // 메일 모달이 최상위 — ESC는 그것부터 닫음
        if (this.lightbox.open) { this.closeLightbox(); return; }
        if (this.confirmOpen) { this.confirmOpen = false; return; }
        if (this.dirty) { this.confirmOpen = true; } else { $wire.close(); }
    },
    confirmDiscard() { this.confirmOpen = false; $wire.close(); },
}" x-on:switch-tab.window="tab = $event.detail.tab" @panel-mark-dirty.window="dirty = true" @keyup.escape.window="attemptClose()" @keydown.arrow-left.window="stepLightbox(-1)" @keydown.arrow-right.window="stepLightbox(1)">
{{-- Backdrop --}}
<div class="fixed inset-0 z-40 bg-black/40" @click="attemptClose()"></div>

{{-- Panel --}}
<div class="fixed inset-y-0 right-0 z-50 flex w-full flex-col bg-white shadow-2xl sm:w-[700px] lg:w-[820px]"
     @input="dirty = true" @change="dirty = true">

    {{-- Panel Header — 큐 14-4-4: 신규 등록 직후엔 "✓ 등록 완료" 배지로 시각 강화 --}}
    @php $justCreated = $justCreatedId !== null && $justCreatedId === $editingId; @endphp
    <div class="flex items-center justify-between border-b {{ $justCreated ? 'border-emerald-300 bg-emerald-50' : 'border-gray-200' }} px-5 py-4">
        <div class="flex items-center gap-2">
            @if($justCreated)
            <span class="inline-flex items-center gap-1 rounded-full bg-emerald-600 px-2.5 py-1 text-xs font-semibold text-white">
                <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/></svg>
                {{ __('vehicle.panel.created_badge') }}
            </span>
            @endif
            <div>
                <h2 class="text-base font-bold {{ $justCreated ? 'text-emerald-800' : 'text-gray-800' }}">
                    @if($justCreated)
                        {{ __('vehicle.panel.edit_next') }}
                    @else
                        {{ $editingId ? __('vehicle.panel.edit_title') : __('vehicle.panel.create_title') }}
                    @endif
                    {{-- 🗂️ 이 차의 변경 기록으로 바로 (jin 2026-11-22) — 감사로그를 차번호로 걸러 새 창에. 볼 수 있는 사람(관리 이상)에게만. --}}
                    @if($editingId !== null && $vehicle_number && auth()->user()?->canViewOperationLogs())
                    <a href="{{ route('admin.audit-logs.index', ['search' => $vehicle_number]) }}" target="_blank" rel="noopener" data-vehicle-history-link
                       class="ml-2 align-middle text-[11px] font-medium text-violet-600 hover:underline">{{ __('log.vehicle_history_link') }} ↗</a>
                    @endif
                </h2>
                @if($vehicle_number)
                {{-- 차량번호 · 차대번호 나란히 (jin 2026-10-29 — 연한 회색이라 안 보여서 굵고 진하게). 차대번호 없으면 「차대번호 없음」 --}}
                <p class="mt-0.5 flex flex-wrap items-center gap-x-2 font-mono text-sm font-bold {{ $justCreated ? 'text-emerald-800' : 'text-gray-900' }}">
                    <span>{{ $vehicle_number }}</span>
                    @if(trim($nice_reg_vin) !== '')
                        <span class="tracking-wide">{{ strtoupper(trim($nice_reg_vin)) }}</span>
                    @else
                        <span class="font-sans text-xs font-semibold text-gray-500">{{ __('vehicle.panel.vin_none') }}</span>
                    @endif
                    {{-- 🔋 연료 = 하이브리드·전기만 차대번호 옆에 (jin 2026-11-18). 경유·휘발유는 늘 띄우면 묻힌다. 값은 NICE 원문 그대로. --}}
                    @php $fuelTag = trim($nice_reg_fuel_type); @endphp
                    @if($fuelTag !== '' && (str_contains($fuelTag, '하이브리드') || $fuelTag === '전기'))
                        <span data-fuel-badge class="ml-1 whitespace-nowrap rounded-full px-1.5 py-0.5 font-sans text-[10px] font-bold {{ $fuelTag === '전기' ? 'bg-blue-100 text-blue-700' : 'bg-green-100 text-green-700' }}">{{ $fuelTag }}</span>
                    @endif
                    {{-- 보증금 매입 마커 (2026-07-23) — 판매완료=초록 / 미완납=주황. 신규 등록(editingId=null)엔 비노출 --}}
                    @if($editingId !== null && $deposit_purchase_state !== null)
                        <span class="ml-1 whitespace-nowrap rounded-full px-1.5 py-0.5 text-[10px] font-bold {{ $deposit_purchase_state === 'paid' ? 'bg-green-100 text-green-700' : 'bg-amber-100 text-amber-700' }}"
                              title="{{ $deposit_purchase_state === 'paid' ? __('vehicle.deposit_purchase_paid') : __('vehicle.deposit_purchase_waiting') }}">
                            {{ $deposit_purchase_state === 'paid' ? __('vehicle.deposit_badge_paid') : __('vehicle.deposit_badge_waiting') }}
                        </span>
                    @endif
                    @if($editingId !== null && $buyer_undecided)
                        <span class="ml-1 whitespace-nowrap rounded-full bg-slate-100 px-1.5 py-0.5 text-[10px] font-bold text-slate-600"
                              title="{{ __('vehicle.buyer_undecided_title') }}">{{ __('vehicle.buyer_undecided_badge') }}</span>
                    @endif
                </p>
                @endif

                {{-- board 요청·확인 신호 (2026-08-09, 금액 2026-08-11) — 드로어에서 바로 보고 여기서 회신한다.
                     💰 금액은 **표시 전용**이다 — 여기 숫자를 보고 매입 탭에 사람이 직접 기입한다.
                     구 [입금요청]만 버튼이 없다(매입 탭에 지급을 기입하면 자동으로 사라진다). --}}
                @if($editingId !== null && $this->boardRequestsForPanel->isNotEmpty())
                <div class="mt-1.5 flex flex-col gap-1">
                    @foreach($this->boardRequestsForPanel as $brq)
                    @php
                        $brqMeta = \App\Models\BoardRequest::meta($brq->type);
                        $isPurple = ($brqMeta['color'] ?? 'blue') === 'purple';
                    @endphp
                    <div wire:key="panel-brq-{{ $brq->id }}"
                         class="flex items-center justify-between gap-2 rounded-md border px-2 py-1 {{ $isPurple ? 'border-purple-200 bg-purple-50' : 'border-blue-200 bg-blue-50' }}">
                        <span class="min-w-0 text-[11px] {{ $isPurple ? 'text-purple-800' : 'text-blue-800' }}">
                            <span class="font-bold">{{ isset($brqMeta['badge']) ? __($brqMeta['badge']) : $brq->type }}</span>
                            @if($brq->amount_krw !== null)
                                <span class="ml-1 font-bold tabular-nums">{{ number_format($brq->amount_krw) }}{{ __('vehicle.board_amount_unit') }}</span>
                            @endif
                            <span class="ml-1 opacity-75">
                                {{ __('vehicle.board_requested_by', ['email' => $brq->requested_by_email, 'date' => $brq->requested_at?->format('m-d')]) }}
                            </span>
                            {{-- 🔁 재전송 (jin 2026-10-27) — 영업이 재촉한 횟수·마지막 시각. 사람이 보는 「재전송 항목」. --}}
                            @if((int) $brq->resent_count > 0)
                                <span class="badge badge-amber ml-1 text-[10px]">{{ __('vehicle.board_resent', ['n' => $brq->resent_count, 'time' => $brq->last_resent_at?->format('m-d H:i')]) }}</span>
                            @endif
                            {{-- 💬 영업 메모 (jin 2026-11-16) — 알림톡에만 실리던 요청 note 를 확인하는 사람도 보게. --}}
                            @if(($brqNote = trim((string) $brq->note)) !== '')
                                <span class="mt-0.5 block whitespace-pre-line break-words text-gray-700" data-board-request-note>💬 {{ $brqNote }}</span>
                            @endif
                        </span>
                        @if(($brqMeta['manual_confirm'] ?? false) && auth()->user()?->canConfirmFinance())
                            <span class="flex shrink-0 items-center gap-1">
                                <button type="button" wire:click="confirmBoardRequest({{ $brq->id }})"
                                        class="rounded px-2 py-1 text-[11px] font-medium text-white {{ $isPurple ? 'bg-purple-600 hover:bg-purple-700' : 'bg-blue-600 hover:bg-blue-700' }}">
                                    {{ __('vehicle.board_confirm_btn') }}
                                </button>
                                {{-- 거절 (jin 2026-10-12) — 사유를 적어 board 영업에게 돌려보낸다(예: 바이어 돈이 안 들어와 잔금을 못 보낼 때) --}}
                                <button type="button" wire:click="openBoardRejectModal({{ $brq->id }})"
                                        class="rounded border border-red-300 bg-white px-2 py-1 text-[11px] font-medium text-red-700 hover:bg-red-50">
                                    {{ __('vehicle.board_reject_btn') }}
                                </button>
                            </span>
                        @endif
                    </div>
                    @endforeach
                </div>
                @endif
            </div>
        </div>
        <x-erp.modal-close @click="attemptClose()" />
    </div>

    {{-- 동시 편집 잠금 — 하트비트는 **루트 wire:poll** 이 겸한다(2026-09-12). 여기선 읽기전용 배너만. --}}
    @if($editLockedByOther)
    <div class="flex items-center gap-2 border-b border-amber-300 bg-amber-50 px-5 py-2.5 text-sm text-amber-800">
        <span class="text-base">🔒</span>
        <span>{{ __('vehicle.lock.banner', ['name' => $editLockOwnerName]) }}</span>
    </div>
    @endif

    {{-- 🪟 다른 창이 먼저 저장 — 입력 중이라 조용히 못 덮어 배너로(jin 2026-10-08). 섬 안에 둔다(VehiclePanelIslandTest). --}}
    @if($remoteChanged)
    <div class="flex items-center justify-between gap-2 border-b border-blue-300 bg-blue-50 px-5 py-2.5 text-sm text-blue-800" data-remote-changed>
        <span>🔄 {{ __('vehicle.remote.banner') }}</span>
        <button type="button" wire:click="reloadFromRemote" class="btn-primary shrink-0 text-xs">{{ __('vehicle.remote.reload') }}</button>
    </div>
    @endif

    {{-- 큐 2번 — 1대 흐름도 스트립 (편집 모드에서만). 큐 6 H13 — warn/pending/progress에 reason tooltip. --}}
    @if($this->progressFlow)
    <div class="border-b border-gray-100 bg-gray-50/50 px-5 py-3">
        <div class="overflow-x-auto">
            <div class="flex min-w-max items-center gap-1">
                @foreach($this->progressFlow as $i => $node)
                @php
                    $statusBadge = match($node['status']) {
                        'done'     => ['icon' => '✓', 'cls' => 'bg-green-100 text-green-700 border-green-300'],
                        'warn'     => ['icon' => '!', 'cls' => 'bg-amber-100 text-amber-700 border-amber-300'],
                        'progress' => ['icon' => '⋯', 'cls' => 'bg-blue-100 text-blue-700 border-blue-300'],
                        'pending'  => ['icon' => '-', 'cls' => 'bg-gray-100 text-gray-500 border-gray-200'],
                        'disabled' => ['icon' => '×', 'cls' => 'bg-gray-50 text-gray-300 border-gray-100'],
                    };
                @endphp
                {{-- tooltip은 native title만 사용 — 부모 overflow-x-auto가 absolute 자식 y-axis 클리핑 발동 --}}
                <button type="button" @click="tab = '{{ $node['tab'] }}'@if(!empty($node['anchor'])); $nextTick(() => document.getElementById('{{ $node['anchor'] }}')?.scrollIntoView({ block: 'start', behavior: 'smooth' }))@endif"
                    @if(!empty($node['reason'])) title="{{ $node['reason'] }}" @endif
                    class="flex flex-shrink-0 items-center gap-1.5 rounded-md border px-2.5 py-1 text-xs transition hover:brightness-95 {{ $statusBadge['cls'] }}">
                    <span class="font-bold">{{ $statusBadge['icon'] }}</span>
                    <span class="font-medium">{{ $node['label'] }}</span>
                </button>
                @if($i < count($this->progressFlow) - 1)
                <span class="flex-shrink-0 text-gray-300" aria-hidden="true">›</span>
                @endif
                @endforeach
            </div>
        </div>
    </div>
    @endif

    {{-- 큐 21 — Ledger 잠금 배너 (회의록 2026-05-18). 회계 영향 컬럼 21개(매입가/판매가/환율/면장금액/비용9개/관련 5컬럼/바이어/담당자) 잠금 표시. --}}
    @if($isLedgerLocked)
    {{-- 접기/펼치기 (기본 접힘) — 🔒/🔓 상태는 헤더에 항상 노출, 설명·잠금해제 버튼은 쓸 때만 펼침.
         색상은 미입금 우회 승인 섹션과 동일한 앰버로 통일 (잠긴 회색은 사용자 눈에 안 띔 — jin 2026-07-01). --}}
    <div x-data="{ open: false }" class="border-b border-amber-200 bg-amber-50 px-5 py-2">
        <button type="button" @click="open = ! open" class="flex w-full items-center gap-2 text-left">
            <span class="text-base leading-none">{{ $hasLedgerUnlockToken ? '🔓' : '🔒' }}</span>
            <span class="flex-1 text-xs font-semibold text-amber-800">
                {{ $hasLedgerUnlockToken ? __('vehicle.panel.ledger.unlocked_title') : __('vehicle.panel.ledger.locked_title') }}
            </span>
            <svg class="h-4 w-4 flex-shrink-0 text-amber-500 transition-transform" :class="open && 'rotate-180'" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
        </button>
        <div x-show="open" x-cloak class="mt-2 flex flex-wrap items-center justify-between gap-2 pl-6">
            <p class="text-xs text-amber-700">
                {{ $hasLedgerUnlockToken ? __('vehicle.panel.ledger.unlocked_desc') : __('vehicle.panel.ledger.locked_desc') }}
            </p>
            {{-- 정산 락 개편 (jin 2026-07-24) — 잠금 해제는 정산 화면(회계 재조정)에서 시작.
                 정산에서 토큰 발급 → 이 패널로 딥링크 이동 → hasLedgerUnlockToken 상태로 편집. 여기선 안내만. --}}
            @unless($hasLedgerUnlockToken)
            <span class="flex-shrink-0 text-xs font-medium text-amber-700">{{ __('vehicle.panel.ledger.readjust_hint') }}</span>
            @endunless
        </div>
    </div>
    @endif

    {{-- Validation 에러 박스 (guard 메서드 throw + Livewire validate 모두 표시) --}}
    @if($errors->any())
    <div class="border-b border-red-200 bg-red-50 px-5 py-3">
        <div class="flex items-start gap-2">
            <svg class="mt-0.5 h-4 w-4 flex-shrink-0 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <div class="flex-1">
                <p class="text-xs font-semibold text-red-700">{{ __('vehicle.panel.validation_title') }}</p>
                <ul class="mt-1 space-y-0.5 text-xs text-red-600">
                    @foreach($errors->all() as $msg)
                    <li>· {{ $msg }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    </div>
    @endif

    {{-- Tab Nav --}}
    {{-- 회의확장씬 #1 v4 (2026-05-21) — 워크플로우 순서 swap: 선적 → 수출통관 --}}
    <div class="flex overflow-x-auto border-b border-gray-200 px-5">
        @foreach(['basic', 'purchase', 'sale', 'export', 'bl', 'dhl', 'docs'] as $key)
        <button @click="tab = '{{ $key }}'"
                :class="tab === '{{ $key }}' ? 'border-b-2 border-violet-600 text-violet-600' : 'text-gray-500 hover:text-gray-700'"
                class="flex-shrink-0 px-4 py-3 text-sm font-medium transition">
            {{ __('vehicle.panel.tab.'.$key) }}
        </button>
        @endforeach
    </div>

    {{-- Tab Content --}}
    {{-- data-panel-scroll = 스크롤 위치 보존 대상 표식 (jin 2026-09-11 «잔금 행 추가하면 맨 위로 간다»).
         서버와 한 번 통신할 때마다 이 컨테이너가 morph 되어 scrollTop 이 0 으로 돌아간다.
         값에 편집 중인 차량 id 를 담아, **다른 차량으로 바뀌면 복원하지 않는다**(그땐 맨 위가 맞다).
         app.js 의 commit 훅이 이 표식을 읽는다 — 이름을 바꾸면 그쪽도 같이 고칠 것. --}}
    <div class="flex-1 overflow-y-auto px-5 py-5" data-panel-scroll="{{ $editingId ?? 'new' }}">
        <div>
        {{-- 🧩 홀딩 — 이 차에 묶인 품목(jin 2026-12-03). 미수가 남으면 B/L 을 못 붙인다(Vehicle::blHoldBlocker). 자동으로는 풀지 않는다. --}}
        @php $held = $editingId ? $this->heldOfEditing : ['items' => collect(), 'all_paid' => false]; @endphp
        @if($held['items']->isNotEmpty())
            <div class="mb-4 rounded-md border px-3 py-2 text-xs {{ $held['all_paid'] ? 'border-green-300 bg-green-50 text-green-800' : 'border-red-300 bg-red-50 text-red-800' }}" data-hold-banner="{{ $held['all_paid'] ? 'done' : 'unpaid' }}">
                <div class="font-bold">🔗 {{ $held['all_paid'] ? __('item.hold_banner_done', ['count' => $held['items']->count()]) : __('item.hold_banner_unpaid', ['count' => $held['items']->count()]) }}</div>
                <ul class="mt-1 space-y-1">
                    @foreach($held['items'] as $hi)
                        <li class="flex flex-wrap items-center gap-2" wire:key="held-{{ $hi->id }}">
                            <span>{{ $hi->item_name }} <span class="font-mono text-[10px] opacity-70">{{ $hi->vehicle_number }}</span></span>
                            @if($hi->sale_unpaid_amount > 0)
                                <span class="font-bold">{{ __('item.hold_row_unpaid', ['amount' => $hi->currency.' '.number_format((float) $hi->sale_unpaid_amount, $hi->currency === 'KRW' ? 0 : 2)]) }}</span>
                            @else
                                <span>{{ __('item.status_done') }}</span>
                            @endif
                            <button type="button" data-hold-release
                                    @click="holdAsk = { id: {{ $hi->id }}, item: {{ \Illuminate\Support\Js::from((string) $hi->item_name) }}, no: {{ \Illuminate\Support\Js::from((string) $hi->vehicle_number) }}, unpaid: {{ \Illuminate\Support\Js::from($hi->sale_unpaid_amount > 0 ? $hi->currency.' '.number_format((float) $hi->sale_unpaid_amount, $hi->currency === 'KRW' ? 0 : 2) : '') }} }"
                                    class="ml-auto inline-flex items-center gap-1 rounded-md px-3 py-1.5 text-xs font-bold text-white shadow-sm {{ $held['all_paid'] ? 'bg-green-600 hover:bg-green-700' : 'bg-red-600 hover:bg-red-700' }}">
                                🔓 {{ __('item.hold_release') }}
                            </button>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- ─── 기본정보 탭 ─────────────────────────────── --}}
        <div x-show="tab === 'basic'" x-cloak>
            <div class="section-header">
                <span class="section-dot bg-violet-500"></span>
                <span class="section-title">{{ __('vehicle.panel.sec.basic') }}</span>
            </div>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                <div class="col-span-2 sm:col-span-1">
                    <label class="label-base">
                        {{ __('vehicle.field.vehicle_number') }} <span class="text-red-500">*</span>
                        @if($editingId)
                        <span class="ml-1 text-[10px] font-normal text-gray-400">{{ __('vehicle.panel.readonly_note') }}</span>
                        @endif
                    </label>
                    <div class="flex gap-1">
                        @if($editingId)
                            {{-- 편집 모드: 차량번호 readonly. 식별의 핵심이라 변경 차단(차량번호 변경 필요 시 별도 액션). --}}
                            <input wire:model="vehicle_number" type="text"
                                   class="input-base flex-1 bg-gray-100 text-gray-600 cursor-not-allowed"
                                   placeholder="12가3456" readonly />
                        @else
                            {{-- NICE 조회는 버튼 클릭으로만 (blur 자동조회 제거 — 의도 안 한 건당 과금 방지, jin 2026-06-24) --}}
                            <input wire:model="vehicle_number" type="text" class="input-base flex-1" placeholder="12가3456" />
                            <button type="button" wire:click="lookupNiceApi"
                                    wire:loading.attr="disabled" wire:target="lookupNiceApi"
                                    class="rounded-lg border border-gray-300 px-2 py-2 text-xs text-gray-600 hover:bg-gray-50 whitespace-nowrap disabled:opacity-50">
                                <span wire:loading.remove wire:target="lookupNiceApi">{{ __('vehicle.panel.lookup') }}</span>
                                <span wire:loading wire:target="lookupNiceApi">{{ __('vehicle.panel.lookup_ing') }}</span>
                            </button>
                        @endif
                    </div>
                    @unless($editingId)
                        {{-- NICE 1단계가 소유자명 필수 → 차량번호와 함께 입력. nice_reg_owner_name 에 바인딩(아래 등록정보 소유자명과 동기화). --}}
                        <input wire:model="nice_reg_owner_name" type="text" class="input-base mt-1 w-full" autocomplete="off"
                               data-1p-ignore data-lpignore="true"
                               placeholder="{{ __('vehicle.panel.owner_name_ph') }}" />
                    @endunless
                    @error('vehicle_number')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                    {{-- 원부조회 — 차량번호로 등록원부(압류/저당/구조+제원) 실시간 조회. 결과는 모달, 저장 안 함. --}}
                    <button type="button" wire:click="openWonbuLookup"
                            wire:loading.attr="disabled" wire:target="openWonbuLookup"
                            class="mt-1.5 inline-flex items-center gap-1 rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1.5 text-xs font-medium text-indigo-700 hover:bg-indigo-100 disabled:opacity-50">
                        <span wire:loading.remove wire:target="openWonbuLookup">🔎 {{ __('vehicle.wonbu.button') }}</span>
                        <span wire:loading wire:target="openWonbuLookup">{{ __('vehicle.wonbu.loading') }}</span>
                    </button>
                </div>
                {{-- 큐 16 — 판매채널 select 제거. sales_channel은 hidden 'export' 고정. --}}
                <input type="hidden" wire:model="sales_channel" />
                {{-- 큐 17 — 폐기 체크박스 제거 (운영상 폐기 없음). --}}
                {{-- 2026-10-02 (jin) — 브랜드·차종·연식·주행거리는 NICE 등록정보 섹션으로, 중량은 제원정보 섹션으로 옮겼다
                     (조회가 채우는 칸은 조회 섹션에 모아 둔다). 배기량 입력칸(제원과 100% 같은 값)·색상(채움 0%)은 제거, 컬럼·자동기입은 보존. --}}
                {{-- 영업담당자 — 등록 시 지정 누락 방지 위해 매입 탭에서 기본정보로 이동 (2026-06-04).
                     옵션은 $this->salesmen (관리 role 은 본인 팀 영업만 노출). --}}
                <div>
                    <label class="label-base">{{ __('vehicle.field.salesman') }}</label>
                    <select wire:model="salesman_id_str" class="input-base">
                        <option value="">{{ __('vehicle.panel.select_placeholder') }}</option>
                        @foreach($this->salesmen as $sm)
                        <option value="{{ $sm->id }}">{{ $sm->name }}</option>
                        @endforeach
                    </select>
                    @error('salesman_id_str')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                </div>
            </div>
            {{-- 송금인 2칸은 영업담당자 **아랫줄**에 나란히 (jin 10-29) — 위 그리드(2/3열)에 섞이면 담당자 옆으로 붙는다. --}}
            {{-- 같은 열 수(2/3열)라 칸 너비 = 차량번호 칸 너비 (jin 10-29 «input 크기가 너무 커»). --}}
            <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3">
                {{-- 2026-11 ② (jin 10-28) — 송금인 Name·ID. board 가 적어 보내는 값(차량 단위, 바이어 passport 와 다른 사람일 수 있다).
                     ERP 용도는 검색뿐 — 이름만 LIKE, ID 는 암호화. 판매 탭이 아니라 여기인 이유 = 매입예정 단계에 바이어 없이도 들어온다. --}}
                <div>
                    <label class="label-base">{{ __('vehicle.field.remitter_name') }}</label>
                    <input wire:model="remitter_name" type="text" class="input-base" maxlength="100" autocomplete="off" />
                    @error('remitter_name')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label class="label-base">{{ __('vehicle.field.remitter_id') }}</label>
                    <input wire:model="remitter_id" type="text" class="input-base" maxlength="64" autocomplete="off" data-1p-ignore data-lpignore="true"
                           placeholder="{{ __('vehicle.ph.remitter_id') }}" />
                    @error('remitter_id')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                </div>
            </div>

            <hr class="section-divider">
            <div class="section-header">
                <span class="section-dot bg-blue-400"></span>
                <span class="section-title">{{ __('vehicle.panel.sec.nice_reg') }}</span>
            </div>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                {{-- 조회 1단계(등록원부)가 채우는 기본 식별 4칸 — 2026-10-02 상단 일반 영역에서 이동 --}}
                <div><label class="label-base">{{ __('vehicle.field.brand') }}</label><input wire:model="brand" type="text" class="input-base" placeholder="{{ __('vehicle.ph.brand') }}" /></div>
                <div><label class="label-base">{{ __('vehicle.field.model_type') }}</label><input wire:model="model_type" type="text" class="input-base" placeholder="{{ __('vehicle.ph.model_type') }}" /></div>
                <div><label class="label-base">{{ __('vehicle.field.year') }}</label><input wire:model="year_str" type="number" class="input-base" placeholder="2020" /></div>
                <div><label class="label-base">{{ __('vehicle.field.mileage') }}</label><input wire:model="mileage_str" type="number" class="input-base" placeholder="85000" /></div>
                <div><label class="label-base">{{ __('vehicle.field.vin') }}</label><input wire:model="nice_reg_vin" type="text" class="input-base" /></div>
                <div><label class="label-base">{{ __('vehicle.field.engine_no') }}</label><input wire:model="nice_reg_engine_no" type="text" class="input-base" /></div>
                <div><label class="label-base">{{ __('vehicle.field.fuel_type') }}</label><input wire:model="nice_reg_fuel_type" type="text" class="input-base" placeholder="{{ __('vehicle.ph.fuel_type') }}" /></div>
                <div><label class="label-base">{{ __('vehicle.field.use_type') }}</label><input wire:model="nice_reg_use_type" type="text" class="input-base" placeholder="{{ __('vehicle.ph.use_type') }}" /></div>
                <div><label class="label-base">{{ __('vehicle.field.vehicle_form') }}</label><input wire:model="nice_reg_vehicle_form" type="text" class="input-base" /></div>
                {{-- 배치(jin 2026-10-13): [최초등록일 · 검사시작일 · 검사종료일] / [승차인원 · 소유자명 · 등록일] / [최대적재량 · 소유자 주민(법인)번호 · 소유자주소] — sm 이상 3열 기준 --}}
                <div><label class="label-base">{{ __('vehicle.field.first_date') }}</label><input wire:model="nice_reg_first_date" type="text" data-date class="input-base" /></div>
                {{-- 검사 유효기간 — NICE resValidPeriod 를 조회 때 둘로 나눠 넣는다(통관 SET I10·I11). 2026-10-02 --}}
                <div><label class="label-base">{{ __('vehicle.field.inspection_start') }}</label><input wire:model="nice_inspection_start" type="text" data-date class="input-base" /></div>
                <div><label class="label-base">{{ __('vehicle.field.inspection_end') }}</label><input wire:model="nice_inspection_end" type="text" data-date class="input-base" /></div>
                <div><label class="label-base">{{ __('vehicle.field.passengers') }}</label><input wire:model="nice_reg_passengers_str" type="number" class="input-base" /></div>
                <div>
                    <label class="label-base">{{ __('vehicle.field.owner_name') }}</label>
                    <input wire:model="nice_reg_owner_name" type="text" class="input-base" autocomplete="off" data-1p-ignore data-lpignore="true" />
                    {{-- 편집 모드 NICE 재조회 — 신규등록 모드의 조회 버튼이 편집엔 없어 import/기존 차량은 제원을 못 채웠음(2026-06-11).
                         lookupNiceApi 는 차량번호+소유자명(둘 다 편집모드에서 채워짐)으로 동작 → 채움 후 저장해야 반영. --}}
                    @if($editingId)
                        <button type="button" wire:click="lookupNiceApi"
                                wire:loading.attr="disabled" wire:target="lookupNiceApi"
                                class="mt-1 w-full rounded-lg border border-blue-300 bg-blue-50 px-2 py-1.5 text-xs font-medium text-blue-700 hover:bg-blue-100 disabled:opacity-50">
                            <span wire:loading.remove wire:target="lookupNiceApi">{{ __('vehicle.panel.lookup_nice') }}</span>
                            <span wire:loading wire:target="lookupNiceApi">{{ __('vehicle.panel.lookup_ing') }}</span>
                        </button>
                        <p class="mt-1 text-[11px] leading-tight text-gray-400">{{ __('vehicle.panel.lookup_edit_hint') }}</p>
                    @endif
                </div>
                <div><label class="label-base">{{ __('vehicle.field.reg_date') }}</label><input wire:model="nice_reg_date" type="text" data-date class="input-base" /></div>
                <div><label class="label-base">{{ __('vehicle.field.max_load') }}</label><input wire:model="nice_reg_max_load_str" type="number" class="input-base" /></div>
                <div x-data="{ show: false }">
                    <label class="label-base">{{ __('vehicle.field.owner_rrn') }}</label>
                    <div class="relative">
                        {{-- UX #4 (2026-05-20) — Alpine x-on:input + $store.rrnMask 로 자동 mask. wire:model.blur 로 blur 시점 sync. --}}
                        {{-- 🔒 autocomplete="new-password" 필수 (jin 2026-09-02 제보).
                             이 칸이 type="password" 라 Chrome 이 [소유자명][RRN] 을 로그인 폼으로 보고
                             저장된 구글 자격증명을 통째로 채워 넣었다. `off` 는 Chrome 이 비밀번호
                             자동완성에 대해 **의도적으로 무시**하므로 소용없다 — `new-password` 여야
                             「기존 자격증명 채우기」 대상에서 빠진다. 🚫 off 로 되돌리지 말 것. --}}
                        <input wire:model.blur="nice_reg_owner_rrn" :type="show ? 'text' : 'password'"
                               x-on:input="$el.value = $store.rrnMask.apply($el.value)"
                               class="input-base pr-10 font-mono" placeholder="000000-0000000"
                               autocomplete="new-password" data-1p-ignore data-lpignore="true" maxlength="14" />
                        <button type="button" @click="show = !show"
                                class="absolute inset-y-0 right-0 flex w-9 items-center justify-center text-gray-400 hover:text-gray-600"
                                :title="show ? '{{ __('vehicle.panel.hide') }}' : '{{ __('vehicle.panel.show') }}'"
                            <svg x-show="!show" class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                            <svg x-show="show" class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.542-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.542 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"/></svg>
                        </button>
                    </div>
                </div>
                <div class="col-span-2 sm:col-span-1"><label class="label-base">{{ __('vehicle.field.owner_addr') }}</label><input wire:model="nice_reg_owner_addr" type="text" class="input-base" /></div>
            </div>

            <hr class="section-divider">
            <div class="section-header">
                <span class="section-dot bg-sky-400"></span>
                <span class="section-title">{{ __('vehicle.panel.sec.nice_spec') }}</span>
            </div>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                <div><label class="label-base">{{ __('vehicle.field.spec_maker') }}</label><input wire:model="nice_spec_maker" type="text" class="input-base" /></div>
                <div><label class="label-base">{{ __('vehicle.field.spec_model') }}</label><input wire:model="nice_spec_model" type="text" class="input-base" /></div>
                <div><label class="label-base">{{ __('vehicle.field.spec_year') }}</label><input wire:model="nice_spec_year" type="text" class="input-base" /></div>
                <div><label class="label-base">{{ __('vehicle.field.spec_displacement') }}</label><input wire:model="nice_spec_displacement_str" type="number" class="input-base" /></div>
                <div><label class="label-base">{{ __('vehicle.field.spec_length') }}</label><input wire:model="nice_spec_length_str" type="number" class="input-base" /></div>
                <div><label class="label-base">{{ __('vehicle.field.spec_width') }}</label><input wire:model="nice_spec_width_str" type="number" class="input-base" /></div>
                <div><label class="label-base">{{ __('vehicle.field.spec_height') }}</label><input wire:model="nice_spec_height_str" type="number" class="input-base" /></div>
                <div><label class="label-base">{{ __('vehicle.field.spec_curb_weight') }}</label><input wire:model="nice_spec_curb_weight_str" type="number" class="input-base" /></div>
                {{-- 중량(weight_kg) — 조회 2단계가 차량총중량과 같은 값으로 채운다. 2026-10-02 상단에서 이동(통합은 미결 — 서류 매핑 동반). --}}
                <div><label class="label-base">{{ __('vehicle.field.weight_kg') }}</label><input wire:model="weight_kg_str" type="number" class="input-base" placeholder="1470" /></div>
                <div><label class="label-base">{{ __('vehicle.field.spec_fuel_efficiency') }}</label><input wire:model="nice_spec_fuel_efficiency" type="text" class="input-base" /></div>
                {{-- 2026-10-02 (jin) — 서류(통관 SET·말소증)가 찍는데 nice_raw 에만 있던 값. 조회 시 자동, 수정 가능. 비면 서류는 raw 를 폴백으로 쓴다(DocValue). --}}
                <div><label class="label-base">{{ __('vehicle.field.spec_cylinders') }}</label><input wire:model="nice_spec_cylinders_str" type="number" class="input-base" /></div>
                <div><label class="label-base">{{ __('vehicle.field.spec_max_power') }}</label><input wire:model="nice_spec_max_power" type="text" class="input-base" placeholder="152/5500" /></div>
                <div><label class="label-base">{{ __('vehicle.field.spec_form_name') }}</label><input wire:model="nice_spec_form_name" type="text" class="input-base" /></div>
                <div><label class="label-base">{{ __('vehicle.field.spec_control_no') }}</label><input wire:model="nice_spec_control_no" type="text" class="input-base" /></div>
            </div>

            {{-- 차량등록증 자동차등록번호 ↔ 차량 첨부 — 나란히(2열) 배치로 세로 공간 절약 --}}
            <hr class="section-divider">
            <div>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    {{-- 차량등록증 자동차등록번호 — 통관SET 구매리스트 G3(한글/영문등록증). 매입 등록번호와 별개. --}}
                    <div>
                        <label class="label-base">{{ __('vehicle.field.reg_cert_number') }}</label>
                        <input type="text" wire:model="reg_cert_number" class="input-base" placeholder="{{ __('vehicle.field.reg_cert_number_ph') }}" maxlength="50" />
                        <p class="mt-1 text-xs text-gray-400">{{ __('vehicle.field.reg_cert_number_hint') }}</p>
                    </div>
                    {{-- 차량 첨부 (사진·PDF·Excel·Word·HWP 등 — vehicle_photos, 운영 시 S3). 한도=VehiclePhoto::MAX_BASIC. --}}
                    <div>
                        <label class="label-base">{{ __('vehicle.panel.sec.photos', ['max' => \App\Models\VehiclePhoto::MAX_BASIC]) }}</label>
                        <x-erp.file-drop model="photoUpload" multiple
                            accept=".jpg,.jpeg,.png,.gif,.webp,.bmp,.pdf,.xlsx,.xls,.csv,.docx,.doc,.hwp,.hwpx,.pptx,.ppt,.txt,.zip"
                            label="{{ __('vehicle.tooltip.photos_drop') }}" />
                        <p class="mt-1 text-xs text-gray-400">{{ __('vehicle.panel.photo_multi_hint', ['pick' => \App\Models\VehiclePhoto::PER_PICK_HINT]) }}</p>
                        <div wire:loading wire:target="photoUpload" class="mt-1 text-xs text-gray-400">{{ __('vehicle.panel.uploading') }}</div>
                        @error('photoUpload')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                        @error('photoUpload.*')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                    </div>
                </div>

                @if(count($existingPhotos) || count($photoFiles))
                <div class="mt-3 grid grid-cols-3 gap-2 sm:grid-cols-5" data-lightbox-group>
                        @foreach($existingPhotos as $p)
                        <div class="relative aspect-square overflow-hidden rounded border border-gray-200">
                            @if($p['is_image'])
                                <img src="{{ $p['url'] }}" class="h-full w-full cursor-zoom-in object-cover"
                                     alt="{{ $p['filename'] }}"
                                     data-lb-url="{{ $p['url'] }}" data-lb-name="{{ $p['filename'] }}" data-lb-kind="image"
                                     @click="openLightbox({{ \Illuminate\Support\Js::from($p['url']) }}, {{ \Illuminate\Support\Js::from($p['filename']) }}, 'image', $el)" />
                            @elseif($p['ext'] === 'pdf')
                                <button type="button"
                                        data-lb-url="{{ $p['url'] }}" data-lb-name="{{ $p['filename'] }}" data-lb-kind="pdf"
                                     @click="openLightbox({{ \Illuminate\Support\Js::from($p['url']) }}, {{ \Illuminate\Support\Js::from($p['filename']) }}, 'pdf', $el)"
                                        class="flex h-full w-full cursor-zoom-in flex-col items-center justify-center gap-1 bg-gray-50 p-2 text-center hover:bg-gray-100">
                                    <span class="rounded bg-gray-200 px-2 py-1 text-[10px] font-bold text-gray-700">PDF</span>
                                    <span class="line-clamp-2 break-all text-[10px] text-gray-700">{{ $p['filename'] }}</span>
                                </button>
                            @else
                                <a href="{{ $p['url'] }}" target="_blank" rel="noopener"
                                   class="flex h-full w-full flex-col items-center justify-center gap-1 bg-gray-50 p-2 text-center hover:bg-gray-100">
                                    <span class="rounded bg-gray-200 px-2 py-1 text-[10px] font-bold text-gray-700">{{ strtoupper($p['ext']) ?: 'FILE' }}</span>
                                    <span class="line-clamp-2 break-all text-[10px] text-gray-700">{{ $p['filename'] }}</span>
                                </a>
                            @endif
                            <button type="button" wire:click="removeExistingPhoto({{ $p['id'] }})"
                                    class="absolute right-1 top-1 rounded-full bg-black/60 px-1.5 text-xs leading-none text-white hover:bg-red-600">×</button>
                        </div>
                        @endforeach
                        @foreach($photoFiles as $idx => $photo)
                        @php
                            $_ext = strtolower($photo->getClientOriginalExtension());
                            $_isImg = in_array($_ext, \App\Models\VehiclePhoto::IMAGE_EXTENSIONS, true);
                        @endphp
                        <div class="relative aspect-square overflow-hidden rounded border border-violet-300">
                            @if($_isImg)
                                <img src="{{ $photo->temporaryUrl() }}" class="h-full w-full cursor-zoom-in object-cover"
                                     alt="{{ __('vehicle.panel.new') }}"
                                     data-lb-url="{{ $photo->temporaryUrl() }}" data-lb-name="{{ $photo->getClientOriginalName() }}" data-lb-kind="image"
                                     @click="openLightbox({{ \Illuminate\Support\Js::from($photo->temporaryUrl()) }}, {{ \Illuminate\Support\Js::from($photo->getClientOriginalName()) }}, 'image', $el)" />
                            @else
                                <div class="flex h-full w-full flex-col items-center justify-center gap-1 bg-violet-50 p-2 text-center">
                                    <span class="rounded bg-violet-200 px-2 py-1 text-[10px] font-bold text-violet-800">{{ strtoupper($_ext) ?: 'FILE' }}</span>
                                    <span class="line-clamp-2 break-all text-[10px] text-gray-700">{{ $photo->getClientOriginalName() }}</span>
                                </div>
                            @endif
                            <span class="absolute left-1 top-1 rounded bg-violet-600 px-1 text-[10px] text-white">{{ __('vehicle.panel.new') }}</span>
                            <button type="button" wire:click="removeNewPhoto({{ $idx }})"
                                    class="absolute right-1 top-1 rounded-full bg-black/60 px-1.5 text-xs leading-none text-white hover:bg-red-600">×</button>
                        </div>
                        @endforeach
                </div>
                @endif
                <p class="mt-1 text-xs text-gray-400">{{ __('vehicle.panel.photo_count', ['count' => count($existingPhotos) + count($photoFiles)]) }}</p>
            </div>
        </div>

        {{-- ─── 매입 탭 ──────────────────────────────────── --}}
        <div x-show="tab === 'purchase'" x-cloak>
            @php $isKaraba = \App\Models\Setting::isKaraba(); @endphp
            <div id="purchase-top" class="section-header" style="scroll-margin-top: 12px">
                <span class="section-dot bg-blue-500"></span>
                <span class="section-title">{{ __('vehicle.panel.sec.purchase_basic') }}</span>
            </div>
            {{-- UX #1 (2026-05-20) — 매입 필수 입력란 노랑 배경. 영업이 입력 누락 방지. --}}
            {{-- karaba(2026-07-12): 구입처 자유텍스트 → 거래처구분 드롭박스로 대체 + 매입증빙(자유입력). 매도비 옆 배치. --}}
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                <div><label class="label-base">{{ __('vehicle.field.purchase_date') }} </label><input wire:model="purchase_date" type="text" data-date class="input-base input-required" /></div>
                {{-- 영업담당자 select 는 기본정보 탭(색상 옆)으로 이동 (2026-06-04). --}}
                @unless($isKaraba)
                <div class="col-span-2 sm:col-span-1">
                    <label class="label-base">{{ __('vehicle.field.purchase_from') }} </label>
                    <input wire:model="purchase_from" type="text" class="input-base input-required" placeholder="{{ __('vehicle.ph.purchase_from') }}" />
                </div>
                @endunless
                <div><label class="label-base">{{ __('vehicle.field.purchase_price') }} </label><input wire:model="purchase_price_str" type="text" data-money class="input-base input-required" placeholder="0" /></div>
                <div><label class="label-base">{{ __('vehicle.field.selling_fee') }} </label><input wire:model="selling_fee_str" type="text" data-money class="input-base input-required" placeholder="0" /></div>
                @if($isKaraba)
                {{-- karaba 매입세액VAT (Phase 3): 정산 영업이익 계산용. 미입력 시 정산 확정 차단(가드). --}}
                <div>
                    <label class="label-base">{{ __('vehicle.field.purchase_vat_amount') }}</label>
                    <input wire:model="purchase_vat_amount_str" type="text" data-money class="input-base" placeholder="0" />
                </div>
                {{-- karaba 2단 캐스케이드 (Phase 1, 2026-07-22): 매입등록(1단) → 증빙유형(2단, wire:model.live 서버 필터) + 매매상 체크 --}}
                <div>
                    <label class="label-base">{{ __('vehicle.field.purchase_registration_type') }}</label>
                    <select wire:model.live="purchase_registration_type" class="input-base">
                        <option value="">{{ __('vehicle.panel.select_placeholder') }}</option>
                        @foreach(\App\Models\Vehicle::KARABA_REGISTRATION_TYPES as $rt)
                        <option value="{{ $rt }}">{{ $rt }}</option>
                        @endforeach
                    </select>
                </div>
                @php $subOpts = \App\Models\Vehicle::KARABA_EVIDENCE_CASCADE[$purchase_registration_type] ?? []; @endphp
                {{-- 증빙유형은 항상 표시(jin 2026-07-22): 구매대행·선적대행은 선택지가 없어 비활성으로 남겨둠. --}}
                <div>
                    <label class="label-base">{{ __('vehicle.field.purchase_evidence_subtype') }}</label>
                    <select wire:model="purchase_evidence_subtype" class="input-base" @disabled(count($subOpts) === 0)>
                        <option value="">{{ __('vehicle.panel.select_placeholder') }}</option>
                        @foreach($subOpts as $opt)
                        <option value="{{ $opt }}">{{ $opt }}</option>
                        @endforeach
                    </select>
                </div>
                {{-- 매매상 체크박스 제거 (jin 2026-08-26). is_dealer_purchase 는 운영 0건이었다.
                     ⚠️ 이 체크박스가 「매매상 잔금 10일 알림」(TaskAlarm/알림톡 purchase_balance_due)의
                        유일한 입력 지점이었다 — 이제 그 알림은 켜질 방법이 없다. karaba 알림톡을
                        heymanerp 와 같게 전면 교체할 예정이라 의도된 것(jin). 컬럼·읽는 코드는 존치. --}}
                @endif
            </div>

            {{-- 매입취소 (jin 2026-07-18) — 위약금은 판매 탭 판매가로 입력, 여기선 상태 마커만. 저장된 차량만. --}}
            @if($editingId)
            <div class="mt-4 rounded-md border border-rose-200 bg-rose-50/40 px-3 py-2.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <span class="section-dot bg-rose-500"></span>
                        <span class="text-sm font-semibold text-gray-700">{{ __('vehicle.cancel.section_title') }}</span>
                        @if($cancelStatus !== 'none' && $cancelStatusLabel)
                            <span class="badge {{ ($cancelStatus === 'cancelled_closed' || $cancelStatusLabel === '취소완료') ? 'badge-gray' : 'badge-red' }}">{{ $cancelStatusLabel }}</span>
                        @endif
                    </div>
                    <div class="flex items-center gap-2">
                        @if($cancelStatus === 'none')
                            <button type="button" wire:click="markPurchaseCancelled"
                                    class="rounded border border-rose-300 bg-white px-3 py-1 text-xs font-medium text-rose-600 hover:bg-rose-50">
                                {{ __('vehicle.cancel.mark_btn') }}
                            </button>
                        @elseif($cancelStatus === 'cancelled_closed')
                            {{-- 마감 뒤 돈이 다 들어온 차만 되돌린다(jin 2026-10-16, 60두1818 — 마감 87초 뒤 잔금 입력). 손실이 이미 배치에 반영됐으면 서버가 막는다. --}}
                            @if($cancelFullyPaid && auth()->user()?->canConfirmFinance())
                            <button type="button" wire:click="reopenPurchaseCancelClosed"
                                    wire:confirm="{{ __('vehicle.cancel.reopen_confirm') }}"
                                    class="rounded border border-gray-300 bg-white px-3 py-1 text-xs text-gray-600 hover:bg-gray-50">
                                {{ __('vehicle.cancel.reopen_btn') }}
                            </button>
                            @endif
                        @elseif($cancelStatus === 'cancelled')
                            {{-- 완납(취소완료)이면 마감할 미수가 없다 — 버튼을 아예 안 그린다(서버 가드 close_no_unpaid 는 그대로). --}}
                            @if(! $cancelFullyPaid && auth()->user()?->canConfirmFinance())
                            <button type="button" wire:click="closePurchaseCancelUnpaid"
                                    wire:confirm="{{ __('vehicle.cancel.close_confirm') }}"
                                    class="rounded border border-rose-400 bg-rose-500 px-3 py-1 text-xs font-medium text-white hover:bg-rose-600">
                                {{ __('vehicle.cancel.close_btn') }}
                            </button>
                            @endif
                            <button type="button" wire:click="unmarkPurchaseCancelled"
                                    class="rounded border border-gray-300 bg-white px-3 py-1 text-xs text-gray-500 hover:bg-gray-50">
                                {{ __('vehicle.cancel.unmark_btn') }}
                            </button>
                        @endif
                    </div>
                </div>
                @if($cancelStatus === 'cancelled_closed')
                    <p class="mt-1.5 text-[11px] text-rose-600">
                        {{ __('vehicle.cancel.closed_loss', ['amount' => number_format($cancelShortfallKrw)]) }}
                    </p>
                @elseif($cancelStatus !== 'none')
                    <p class="mt-1.5 text-[11px] text-gray-500">{{ __('vehicle.cancel.hint') }}</p>
                @endif
            </div>
            @endif

            {{-- karaba(2026-07-12): 계좌란(예금주/은행/계좌번호 + 계좌메모) 전체 숨김 — 입금계좌 사진 첨부로 대체. --}}
            @unless($isKaraba)
            {{-- 큐 20-A/C — 매입처 계좌 4컬럼 (계좌번호 자동 암호화 + AuditLog 마스킹) --}}
            {{-- UX #5 (2026-05-20) — 은행명 datalist 자동완성 (13개) + 계좌번호 동적 mask ($store.koreanBanks) --}}
            <hr class="section-divider">
            <div class="section-header">
                <span class="section-dot bg-blue-400"></span>
                <span class="section-title">{{ __('vehicle.panel.sec.purchase_account') }}</span>
            </div>
            <div x-data class="grid grid-cols-2 gap-3 sm:grid-cols-2">
                <div>
                    <label class="label-base">{{ __('vehicle.field.bank_name') }} </label>
                    <input x-ref="bankInput" wire:model.blur="purchase_seller_bank" type="text" list="korean-banks-list"
                           class="input-base input-required" placeholder="{{ __('vehicle.ph.bank_name') }}" maxlength="100" autocomplete="off"
                           x-on:input="$refs.accountInput.value = $store.koreanBanks.applyMask($el.value, $refs.accountInput.value)" />
                    <datalist id="korean-banks-list">
                        <template x-for="bank in $store.koreanBanks.names()" :key="bank">
                            <option :value="bank"></option>
                        </template>
                    </datalist>
                </div>
                <div>
                    <label class="label-base">{{ __('vehicle.field.account_holder') }} </label>
                    <input wire:model="purchase_seller_holder" type="text" class="input-base input-required" placeholder="{{ __('vehicle.ph.account_holder') }}" maxlength="100" />
                </div>
                <div class="col-span-2">
                    <label class="label-base flex items-center gap-1">
                        {{ __('vehicle.field.account_no') }} <span class="text-[10px] font-normal text-violet-600">{{ __('vehicle.panel.encrypted_note') }}</span>
                        <span class="text-[10px] font-normal text-gray-400">{{ __('vehicle.panel.auto_hyphen') }}</span>
                    </label>
                    <input x-ref="accountInput" wire:model.blur="purchase_seller_account" type="text"
                           class="input-base input-required font-mono" placeholder="123-456-789012" autocomplete="off"
                           x-on:input="$el.value = $store.koreanBanks.applyMask($refs.bankInput.value, $el.value)" />
                </div>
                <div class="col-span-2">
                    <label class="label-base">{{ __('vehicle.field.account_memo') }}</label>
                    <textarea wire:model="purchase_bank_memo" class="input-base" rows="2" placeholder="{{ __('vehicle.ph.account_memo') }}"></textarea>
                </div>
            </div>

            {{-- 매도비 계좌 (매입가 계좌와 별도 주체, 2026-07-03) — 기존 매입처 계좌 UX 미러 --}}
            <hr class="section-divider">
            <div class="section-header">
                <span class="section-dot bg-blue-400"></span>
                <span class="section-title">{{ __('vehicle.panel.sec.fee_account') }}</span>
            </div>
            <div class="mb-2 text-[11px] text-gray-400">{{ __('vehicle.panel.fee_account_hint') }}</div>
            <div x-data class="grid grid-cols-2 gap-3 sm:grid-cols-2">
                <div>
                    <label class="label-base">{{ __('vehicle.field.bank_name') }}</label>
                    <input x-ref="feeBankInput" wire:model.blur="purchase_fee_bank" type="text" list="korean-banks-list"
                           class="input-base" placeholder="{{ __('vehicle.ph.bank_name') }}" maxlength="100" autocomplete="off"
                           x-on:input="$refs.feeAccountInput.value = $store.koreanBanks.applyMask($el.value, $refs.feeAccountInput.value)" />
                </div>
                <div>
                    <label class="label-base">{{ __('vehicle.field.account_holder') }}</label>
                    <input wire:model="purchase_fee_holder" type="text" class="input-base" placeholder="{{ __('vehicle.ph.account_holder') }}" maxlength="100" />
                </div>
                <div class="col-span-2">
                    <label class="label-base flex items-center gap-1">
                        {{ __('vehicle.field.account_no') }} <span class="text-[10px] font-normal text-violet-600">{{ __('vehicle.panel.encrypted_note') }}</span>
                        <span class="text-[10px] font-normal text-gray-400">{{ __('vehicle.panel.auto_hyphen') }}</span>
                    </label>
                    <input x-ref="feeAccountInput" wire:model.blur="purchase_fee_account" type="text"
                           class="input-base font-mono" placeholder="123-456-789012" autocomplete="off"
                           x-on:input="$el.value = $store.koreanBanks.applyMask($refs.feeBankInput.value, $el.value)" />
                </div>
            </div>
            @endunless

            <hr class="section-divider">
            <div class="section-header">
                <span class="section-dot bg-blue-300"></span>
                <span class="section-title">{{ __('vehicle.panel.sec.costs', ['n' => count(\App\Models\Vehicle::DISPLAY_COST_FIELDS)]) }}</span>
            </div>

            {{-- 회의확장씬 #9 보강 안내 (2026-05-23) — 2차 정산 대기 동안 실측 정정 가이드 --}}
            @php
                $hasSecondaryPending = $editingId && \App\Models\Settlement::where('vehicle_id', $editingId)
                    ->where('settlement_status', 'paid')
                    ->where('secondary_status', 'pending')
                    ->exists();
                $canEditCostNow = (bool) auth()->user()?->canCorrectSecondaryCosts();
            @endphp
            @if($hasSecondaryPending && $canEditCostNow)
            <div class="mb-2 rounded border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                <div class="font-semibold">{{ __('vehicle.panel.secondary_pending_title') }}</div>
                <div class="mt-0.5 text-amber-700">
                    {{ __('vehicle.panel.secondary_pending_desc') }}
                </div>
            </div>
            @endif

            {{-- 비용 9칸 — 3사 공통 (jin 2026-08-26). karaba 12칸(2026-07-22 Phase 2)은 폐기:
                 점검·성능·정비·광고 중 실제로 쓰인 건 점검비뿐이고 그 금액은 기타비1로 합쳐졌다
                 (마이그레이션 2026_08_26_000001). 라벨은 Vehicle::costLabel 이 회사별로 고른다
                 — karaba 는 기타비1=점검비 / 기타비2=기타비. --}}
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                @foreach(\App\Models\Vehicle::DISPLAY_COST_FIELDS as $costCol)
                <div wire:key="cost-{{ $costCol }}">
                    <label class="label-base">{{ \App\Models\Vehicle::costLabel($costCol) }}</label>
                    <input wire:model="{{ $costCol }}_str" type="text" data-money class="input-base" placeholder="0" />
                </div>
                @endforeach
            </div>

            <hr class="section-divider">
            <div class="section-header">
                <span class="section-dot bg-indigo-400"></span>
                <span class="section-title">{{ __('vehicle.panel.sec.purchase_payment') }}</span>
            </div>
            {{-- 매입 가능 금액 (jin 2026-07-29) — 매입비를 더 써도 되는지 판단하는 자리가 여기다.
                 바이어 화면과 같은 단일출처(Buyer::receivableGauge). 표시 전용이라 저장을 막지 않는다. --}}
            @php $room = $this->purchasingRoom; @endphp
            {{-- 무담보 한도 현황 (jin 2026-08-10) — 계약금을 넣기 전에 "이 계약금이 무담보에서 나가는지"를
                 그 자리에서 보여준다. 누르는 스위치가 아니라 표시다 — 보증금이 남아 있으면 거기서 먼저 나가고,
                 없으면 무담보에서 나가는 순서가 자동으로 정해지기 때문이다.
                 ⚠️ 위 「매입 가능 금액」 박스는 `paid_krw > 0` 조건이라, 무담보의 타깃 상황
                    (국내 차 0대 = 입금액 0)에서는 아예 안 뜬다. 그래서 별도 블록이 필요하다. --}}
            @if($room && ($room['unsecured_limit_krw'] ?? 0) > 0)
            @php
                $uAvail = $room['unsecured_available_krw'];
                $canFlagUnsecured = auth()->user()?->canApprove() ?? false;
            @endphp
            <div class="mb-2 rounded-md border {{ $uAvail > 0 ? 'border-indigo-200 bg-indigo-50' : 'border-red-200 bg-red-50' }} px-3 py-2">
                {{-- 무담보로 지급한 계약금 표시 (jin 2026-08-10).
                     계약금 행만으로는 그 돈이 바이어 것인지 회사가 대신 낸 것인지 알 수 없다.
                     무담보는 회사가 대신 내준 몫을 담는 주머니라, 체크한 차만 한도를 소모한다. --}}
                @php $uLocked = $this->unsecuredLockHeld; @endphp
                <label class="flex items-start gap-2 {{ $canFlagUnsecured && ! $uLocked ? 'cursor-pointer' : '' }}">
                    <input type="checkbox" wire:model.live="is_unsecured_down"
                           class="mt-0.5 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                           @if(! $canFlagUnsecured || $uLocked) disabled @endif />
                    <span class="text-xs {{ $canFlagUnsecured ? 'font-medium text-indigo-900' : 'text-gray-500' }}">
                        {{ __('vehicle.field.is_unsecured_down') }}
                        <span class="mt-0.5 block text-[11px] font-normal {{ $canFlagUnsecured ? 'text-indigo-600' : 'text-gray-400' }}">
                            @if($uLocked)
                                🔒 {{ __('vehicle.field.is_unsecured_down_locked') }}
                            @else
                                {{ __('vehicle.field.is_unsecured_down_hint') }}
                            @endif
                        </span>
                    </span>
                </label>

                <div class="mt-2 flex items-center justify-between border-t {{ $uAvail > 0 ? 'border-indigo-200' : 'border-red-200' }} pt-1.5 text-[11px] {{ $uAvail > 0 ? 'text-indigo-700' : 'text-red-700' }}">
                    <span>💳 {{ __('buyer.field.unsecured_available') }}</span>
                    <span class="font-mono text-sm font-bold {{ $uAvail > 0 ? 'text-indigo-700' : 'text-red-600' }}">₩{{ number_format($uAvail) }}</span>
                </div>
                <div class="mt-1 text-[11px] {{ $uAvail > 0 ? 'text-indigo-500' : 'font-medium text-red-600' }}">
                    @if($room['unsecured_used_krw'] > 0)
                        {{ __('vehicle.field.unsecured_in_use', ['amount' => number_format($room['unsecured_used_krw'])]) }}
                    @else
                        {{ __('vehicle.field.unsecured_idle') }}
                    @endif
                </div>
            </div>
            @endif

            @if($room && ($room['limit_krw'] ?? 0) >= 0 && ($room['paid_krw'] ?? 0) > 0)
            @php $roomAvail = $room['available_krw']; @endphp
            <div class="mb-2 rounded-md border {{ $roomAvail > 0 ? 'border-violet-200 bg-violet-50' : 'border-red-200 bg-red-50' }} px-3 py-2">
                <div class="space-y-1 text-[11px]">
                    <div class="flex items-center justify-between {{ $roomAvail > 0 ? 'text-violet-700' : 'text-red-700' }}">
                        <span>{{ __('buyer.receivable.room_received', ['pct' => $room['deposit_pct']]) }}</span>
                        <span class="font-mono">₩{{ number_format($room['limit_krw']) }}</span>
                    </div>
                    <div class="flex items-center justify-between {{ $roomAvail > 0 ? 'text-violet-700' : 'text-red-700' }}">
                        <span>{{ __('buyer.receivable.room_spent') }}</span>
                        <span class="font-mono">− ₩{{ number_format($room['used_krw']) }}</span>
                    </div>
                    <div class="flex items-center justify-between border-t {{ $roomAvail > 0 ? 'border-violet-200' : 'border-red-200' }} pt-1">
                        <span class="text-xs font-semibold {{ $roomAvail > 0 ? 'text-violet-800' : 'text-red-700' }}">
                            {{ __('buyer.receivable.deposit_title') }}
                        </span>
                        <span class="font-mono text-sm font-bold {{ $roomAvail > 0 ? 'text-violet-900' : 'text-red-600' }}">₩{{ number_format($roomAvail) }}</span>
                    </div>
                </div>
                <div class="mt-1.5 text-[11px] {{ $roomAvail > 0 ? 'text-violet-500' : 'font-medium text-red-600' }}">
                    {{ $roomAvail > 0
                        ? __('buyer.receivable.room_basis', ['paid' => number_format($room['paid_krw']), 'count' => $room['vehicle_count']])
                        : __('buyer.receivable.deposit_note_full') }}
                </div>
            </div>
            @endif
            {{-- 큐 22-C 핵심 (2026-05-20) — 자금 영역 권한 분기. 영업은 read-only, 재무·admin 만 입력. SoD 회의록 정합. --}}
            @php $canConfirmFinance = auth()->user()?->canConfirmFinance() ?? false; @endphp
            @unless($canConfirmFinance)
            <div class="mb-2 rounded border border-blue-200 bg-blue-50 px-3 py-2 text-[11px] text-blue-800">
                {{ __('vehicle.panel.finance_area_desc') }}
            </div>
            @endunless
            {{-- 보증금 매입 체크 (jin 2026-07-30) — "이 차 매입대금을 바이어 보증금으로 냈다".
                 켜면 바이어 입금 독촉 알림톡 타이머 시작(D+5 영업·관리 / D+10 대표), 바이어가 기준
                 입금률을 넘기면 자동으로 멈춘다. 구 트리거(재무 매입 선지급 확정)가 제거돼 이게 유일한 진입점.
                 여력 차감은 별도 기계가 아니라 위 「매입 가능 금액」이 확정 매입 지급으로 자동 반영한다. --}}
            <div class="mb-3 rounded-md border border-amber-200 bg-amber-50/60 px-3 py-2.5">
                <label class="flex items-center gap-2 text-xs font-medium {{ $canConfirmFinance ? 'text-amber-900' : 'text-gray-500' }}">
                    <input type="checkbox" wire:model="is_deposit_purchase"
                           class="rounded border-gray-300 text-amber-600 focus:ring-amber-500"
                           @if(!$canConfirmFinance) disabled @endif />
                    {{ __('vehicle.field.is_deposit_purchase') }}
                </label>
                <div class="mt-1 pl-6 text-[11px] {{ $canConfirmFinance ? 'text-amber-700' : 'text-gray-400' }}">
                    {{ __('vehicle.field.is_deposit_purchase_hint') }}
                </div>
            </div>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                <div>
                    <label class="label-base">{{ __('vehicle.field.down_payment') }}</label>
                    {{-- 🔀 2026-11-24 — 「계약금 입금완료」 딜러알림은 아래 잔금 목록의 계약금 줄로 옮겼다(jin «잔금 행처럼»). --}}
                    <input wire:model="down_payment_str" type="text" data-money
                           class="input-base {{ $canConfirmFinance ? '' : 'bg-gray-100 text-gray-500' }}"
                           placeholder="0" @if(!$canConfirmFinance) disabled @endif />
                </div>
                <div>
                    <label class="label-base">{{ __('vehicle.field.selling_fee_payment') }}</label>
                    <input wire:model="selling_fee_payment_str" type="text" data-money
                           class="input-base {{ $canConfirmFinance ? '' : 'bg-gray-100 text-gray-500' }}"
                           placeholder="0" @if(!$canConfirmFinance) disabled @endif />
                </div>
                {{-- 저당 표시 (jin 2026-08-21) — 계약금·매입잔금 송금 알림톡에 「저당 해지를 부탁드립니다」 를
                     실을지 가른다. 그래서 **송금 칸 옆**에 둔다(딜러 알림톡 번호칸이 아니라).
                     ⚠️ **해제가 수동이다.** 딜러가 저당을 풀어도 안 꺼지므로 발송 확인창에서 매번 포함 여부를 보여준다.
                     ⚠️ 다른 칸과 같이 **저장을 눌러야 반영**된다 — 토글만 하고 발송하면 액션이 막고 안내한다. --}}
                @if(auth()->user()->canHandleDeregistration() || $canConfirmFinance)
                <div>
                    <label class="label-base">{{ __('vehicle.field.has_mortgage') }}</label>
                    <button type="button" wire:click="$toggle('has_mortgage')"
                            title="{{ __('vehicle.field.has_mortgage_hint') }}"
                            class="w-full rounded-md px-2.5 py-2 text-xs font-semibold transition-colors {{ $has_mortgage ? 'bg-emerald-500 text-white hover:bg-emerald-600' : 'bg-gray-200 text-gray-600' }}">
                        {{ $has_mortgage ? __('vehicle.field.has_mortgage_on') : __('vehicle.field.has_mortgage_off') }}
                    </button>
                </div>
                @endif
            </div>
            {{-- 잔금 N건 --}}
            <div class="mt-3 space-y-2">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-medium text-gray-500">{{ __('vehicle.field.balance') }}</span>
                    @if($canConfirmFinance)
                    <button type="button" wire:click="addPurchasePayment" class="text-xs text-violet-600 hover:underline">{{ __('vehicle.panel.add') }}</button>
                    @else
                    <span class="text-[10px] text-gray-400">{{ __('vehicle.panel.finance_only_add') }}</span>
                    @endif
                </div>
                @foreach($purchaseBalancePayments as $idx => $row)
                @php
                    // 큐 20-C — confirmed_at 유무로 분자 A안 ledger 반영 상태 시각화
                    $isPbpConfirmed = !empty($row['confirmed_at']);
                    $pbpRowBg = $isPbpConfirmed ? 'bg-emerald-50/40 border-emerald-200' : (!empty($row['id']) ? 'bg-amber-50/40 border-amber-200' : 'border-transparent');
                @endphp
                @if(!empty($row['transfer_locked']))
                {{-- 2026-07-28 — 매입 선지급(보증금)으로 생성된 잔금: append-only 라 읽기전용. 판매 잔금 이체행과 동일 취급. --}}
                {{-- 📱 `flex-wrap` — 칸 너비가 **데스크탑 패널(700px) 기준 픽셀**로 박혀 있어
                     390px 폰에서는 다 못 들어간다. 줄바꿈이 없으면 넘치는 대신 **비고칸이 0px 로
                     찌그러지고**, 부모가 `overflow-y-auto` 라 `overflow-x` 도 auto 가 되어
                     **탭이 통째로 옆으로 밀린다**(jin 2026-09-14 제보).
                     데스크탑은 폭이 남아 줄이 안 바뀐다 — 렌더 무변화. --}}
                <div class="flex flex-wrap gap-2 items-center rounded bg-gray-50 px-2 py-1.5 border border-gray-200">
                    <span class="text-xs text-gray-400">🔒</span>
                    <span class="w-24 text-sm text-gray-600">{{ number_format((float)$row['amount']) }}</span>
                    <span class="w-28 text-sm text-gray-600">{{ $row['payment_date'] ?: '-' }}</span>
                    <span class="grow basis-full sm:basis-0 min-w-0 text-xs text-gray-400 truncate" title="{{ $row['note'] ?: '' }}">{{ $row['note'] ?: '' }}</span>
                    <span class="text-[10px] font-semibold text-indigo-600 whitespace-nowrap">{{ __('vehicle.panel.transfer_locked_pbp') }}</span>
                </div>
                @else
                {{-- 📱 `flex-wrap` — 칸 너비가 **데스크탑 패널(700px) 기준 픽셀**로 박혀 있어
                     390px 폰에서는 다 못 들어간다. 줄바꿈이 없으면 넘치는 대신 **비고칸이 0px 로
                     찌그러지고**, 부모가 `overflow-y-auto` 라 `overflow-x` 도 auto 가 되어
                     **탭이 통째로 옆으로 밀린다**(jin 2026-09-14 제보).
                     데스크탑은 폭이 남아 줄이 안 바뀐다 — 렌더 무변화. --}}
                <div class="flex flex-wrap gap-2 items-center rounded border px-2 py-1 {{ $pbpRowBg }}">
                    <input wire:model="purchaseBalancePayments.{{ $idx }}.amount" type="text" data-money
                           class="input-base {{ $canConfirmFinance ? '' : 'bg-gray-100 text-gray-500' }}"
                           style="width: 96px; flex: none;"
                           placeholder="{{ __('vehicle.ph.amount_won') }}" @if(!$canConfirmFinance) disabled @endif />
                    <input wire:model="purchaseBalancePayments.{{ $idx }}.payment_date" type="text" data-date
                           class="input-base {{ $canConfirmFinance ? '' : 'bg-gray-100 text-gray-500' }}"
                           style="width: 112px; flex: none;"
                           @if(!$canConfirmFinance) disabled @endif />
                    <input wire:model="purchaseBalancePayments.{{ $idx }}.note" type="text"
                           class="input-base grow basis-full sm:basis-0 {{ $canConfirmFinance ? '' : 'bg-gray-100 text-gray-500' }}"
                           style="min-width: 0;"
                           placeholder="{{ __('vehicle.ph.note') }}" @if(!$canConfirmFinance) disabled @endif />
                    @if(!empty($row['id']))
                        @if($isPbpConfirmed)
                        <span class="text-[10px] font-semibold text-emerald-700 whitespace-nowrap"
                              title="{{ __('vehicle.panel.confirmed_title', ['at' => $row['confirmed_at'], 'by' => $row['finance_confirmer'] ?? '?']) }}">
                            {{ __('vehicle.panel.confirmed') }}
                        </span>
                        {{-- 딜러에게 「입금완료」 통지 — **행마다** 붙는다 (jin 2026-08-12 잔금 → 2026-11-24 계약금·매도비 줄도).
                             ⚠️ 합계 버튼 하나로 만들면 안 된다: 운영 239대 중 24대가 잔금을 2~3회로
                                나눠 지급하는데, 두 번째 알림에 누계를 실으면 받는 분이 "추가로 그만큼
                                더 들어왔다"로 읽는다. 이 줄의 금액을 이 줄이 보낸다.
                             🔀 2026-11-24 jin «계약금도 매도비도 지급 칸 옆 말고 잔금 행처럼» — 지급 칸 옆 버튼은 뺐다(같은 돈에 버튼 둘 금지). --}}
                        @php $pbpKind = $row['type'] ?? 'balance'; @endphp
                        @if($this->paidNoticeEnabled && in_array($pbpKind, ['down', 'selling_fee', 'balance'], true))
                        <button type="button" wire:click="openPaidNotice('{{ $pbpKind }}', {{ $row['id'] }})"
                                title="{{ __('vehicle.paidnotice.btn_title') }}"
                                class="shrink-0 whitespace-nowrap rounded-md bg-amber-500 px-2 py-1 text-[11px] font-semibold text-white shadow-sm hover:bg-amber-600">
                            {{ __('vehicle.paidnotice.btn') }}
                        </button>
                        @endif
                        @else
                        <span class="text-[10px] font-semibold text-amber-700 whitespace-nowrap"
                              title="{{ __('vehicle.panel.pending_title') }}">
                            {{ __('vehicle.panel.pending') }}
                        </span>
                        @endif
                    @endif
                    @if($canConfirmFinance)
                    <button type="button" wire:click="removePurchasePayment({{ $idx }})" class="text-red-400 hover:text-red-600">×</button>
                    @endif
                </div>
                @endif
                @endforeach
            </div>

            {{-- 매입 미지급 요약 (판매탭 미러링, 저장 후 반영 스냅샷) — 매입가·매도비 입금 시 차감 --}}
            <div class="mt-3 rounded-lg border border-indigo-100 bg-indigo-50/40 p-3">
                <div class="mb-1.5 flex items-center gap-2">
                    <span class="text-xs font-semibold text-indigo-700">{{ __('vehicle.panel.purchase_unpaid_summary') }}</span>
                    <span class="text-[10px] text-gray-400">{{ __('vehicle.panel.after_save_note') }}</span>
                </div>
                @if($panelPurchaseTotal === null)
                    <div class="text-sm text-gray-400">—</div>
                @else
                    <div class="space-y-1 text-sm">
                        @if($isKaraba)
                        {{-- karaba(2026-07-12): 항목별 완납 표시 — 구입금액·매도비 각각 owed vs paid. --}}
                        @foreach([
                            ['label' => __('vehicle.panel.item_purchase_price'), 'owed' => $panelPurchasePriceTotal, 'paid' => $panelPurchasePricePaid],
                            ['label' => __('vehicle.panel.item_selling_fee'),    'owed' => $panelSellingFeeTotal,    'paid' => $panelSellingFeePaid],
                        ] as $item)
                        <div class="flex justify-between">
                            <span class="text-gray-600">{{ $item['label'] }}
                                <span class="text-[10px] text-gray-400">₩{{ number_format($item['owed']) }} · {{ __('vehicle.panel.item_paid') }} ₩{{ number_format($item['paid']) }}</span>
                            </span>
                            @if($item['paid'] >= $item['owed'])
                            <span class="font-medium text-emerald-700">{{ __('vehicle.panel.fully_paid') }}</span>
                            @else
                            <span class="font-medium text-amber-800">{{ __('vehicle.panel.item_unpaid') }} ₩{{ number_format($item['owed'] - $item['paid']) }}</span>
                            @endif
                        </div>
                        @endforeach
                        @else
                        <div class="flex justify-between text-gray-600">
                            <span>{{ __('vehicle.panel.purchase_total') }} <span class="text-[10px] text-gray-400">{{ __('vehicle.panel.purchase_total_sub') }}</span></span>
                            <span>₩{{ number_format($panelPurchaseTotal) }}</span>
                        </div>
                        <div class="flex justify-between text-gray-600">
                            <span>{{ __('vehicle.panel.purchase_paid') }} <span class="text-[10px] text-gray-400">{{ __('vehicle.panel.purchase_paid_sub') }}</span></span>
                            <span>₩{{ number_format($panelPurchasePaid) }}</span>
                        </div>
                        @endif
                        <hr class="border-indigo-100" />
                        <div class="flex justify-between font-semibold">
                            <span class="text-gray-700">{{ __('vehicle.panel.purchase_unpaid') }}</span>
                            @if($panelPurchaseUnpaid > 0)
                            <span class="text-amber-800">₩{{ number_format($panelPurchaseUnpaid) }}</span>
                            @elseif($panelPurchaseUnpaid < 0)
                            <span class="text-red-600">+₩{{ number_format(abs($panelPurchaseUnpaid)) }} · {{ __('vehicle.panel.overpaid') }}</span>
                            @else
                            <span class="text-emerald-700">₩0 · {{ __('vehicle.panel.fully_paid') }}</span>
                            @endif
                        </div>
                        {{-- 매입 과입금 인라인 정정 (오기입 정정 — 재무 권한 · 사유 필수). jin 2026-07-10. 판매와 달리 적립금 아님. --}}
                        @if($panelPurchaseUnpaid !== null && $panelPurchaseUnpaid < 0 && auth()->user()?->canConfirmFinance())
                        <div class="mt-2 rounded border border-red-200 bg-red-50 p-2">
                            <div class="mb-1 text-[11px] text-red-700">{{ __('vehicle.panel.overpay_correct_hint') }}</div>
                            <div class="flex gap-2">
                                <input type="text" wire:model="purchaseOverpayReason" class="input-base flex-1 text-xs" placeholder="{{ __('vehicle.panel.overpay_reason_ph') }}" />
                                <button type="button" wire:click="correctPurchaseOverpay"
                                        class="whitespace-nowrap rounded bg-red-600 px-2 py-1 text-xs font-medium text-white hover:bg-red-700">
                                    {{ __('vehicle.panel.overpay_correct') }}
                                </button>
                            </div>
                        </div>
                        @endif
                    </div>
                @endif
            </div>

            <hr class="section-divider">
            <div id="purchase-dereg" class="grid grid-cols-2 gap-3" style="scroll-margin-top: 12px">
                {{-- 2026-05-19 풀회의 안건 C — 말소 [everyone]. 재무 role 제외 (canHandleDeregistration). --}}
                @if(auth()->user()->canHandleDeregistration())
                <div>
                    <label class="label-base">{{ __('vehicle.field.deregistered') }}</label>
                    <label class="flex items-center gap-2 text-sm cursor-pointer mt-1">
                        <input wire:model="is_deregistered" type="checkbox" class="rounded" /> {{ __('vehicle.field.deregistered') }}
                    </label>
                </div>
                <div>
                    <label class="label-base">{{ __('vehicle.field.derg_doc') }}</label>
                    <x-erp.file-drop model="deregistrationDocFile"
                        accept=".jpg,.jpeg,.png,.gif,.webp,.bmp,.pdf,.xlsx,.xls,.csv,.docx,.doc,.hwp,.hwpx,.pptx,.ppt,.txt,.zip">
                    @if($deregistrationDocFile)
                    <p class="mt-1 break-all text-xs text-gray-700">📄 {{ $deregistrationDocFile->getClientOriginalName() }} <span class="text-gray-400">{{ __('vehicle.panel.before_save') }}</span></p>
                    @elseif($deregistration_document_path)
                    <div class="mt-1 flex items-center gap-3">
                        <a href="{{ \App\Support\VehicleDocUrl::for($deregistration_document_path) }}" target="_blank"
                           class="break-all text-xs text-violet-600 hover:underline">📄 {{ basename($deregistration_document_path) }}</a>
                        <button type="button" wire:click="removeDeregistrationDoc"
                                class="text-xs text-red-500 hover:underline">{{ __('vehicle.delete') }}</button>
                    </div>
                    @endif
                    </x-erp.file-drop>
                </div>
                @endif

                {{-- 국내 딜러 알림톡 — **번호칸은 두 기능이 공유**한다(말소등록증 전달 · 매입대금 입금완료).
                     ⚠️ 2026-08-12: 이 블록을 `canHandleDeregistration` 밖으로 뺐다. 그 권한에 **재무가 없어서**,
                        입금완료 📨 버튼(canConfirmFinance)은 보이는데 **번호 넣을 칸이 안 보이는** 상태였다.
                        발송 버튼만 각자의 권한으로 가른다 — 칸은 둘 다 본다.
                     차량등록 화면에도 노출(번호 미리 입력, jin 2026-07-14). 말소 발송은 저장 후에만 동작. --}}
                @if(auth()->user()->canHandleDeregistration() || $canConfirmFinance || $this->taxInvoiceNoticeEnabled)
                <div class="col-span-2">
                    <div class="rounded-md border border-yellow-100 bg-yellow-50 px-3 py-2.5">
                        <div class="text-xs font-semibold text-yellow-800">{{ __('vehicle.deregnotice.label') }}</div>
                        <p class="mt-0.5 text-[11px] text-yellow-700">
                            {{ __('vehicle.deregnotice.hint') }}
                            {{-- 켜졌을 때만 — 안 보이는 버튼을 설명하면 "어디 있냐"가 된다. --}}
                            @if($this->paidNoticeEnabled) {{ __('vehicle.deregnotice.hint_paid') }} @endif
                        </p>
                        <div class="mt-2 flex gap-2">
                            {{-- 🚨 Livewire 4: wire:model.blur 는 서버로 안 간다(브라우저 값만 맞춤) — updatedDeregistrationBuyerPhone(하이픈 정리·번호 형식 경고)이 칸을 벗어날 때 돌려면 .live.blur (2026-11-16 씬 점검이 찾음) --}}
                            <input wire:model.live.blur="deregistrationBuyerPhone" data-phone type="tel" class="input-base text-sm" placeholder="010-0000-0000" autocomplete="off" />
                            <button type="button" wire:click="sendDeregistrationAlimtalk" class="btn-primary shrink-0 whitespace-nowrap">{{ __('vehicle.deregnotice.send_btn') }}</button>
                            {{-- 세금계산서 발행 요청 (jin 2026-09-11) — 사업자등록증을 링크로 함께 보낸다.
                                 🚦 BizM 승인(tmplId)이 있어야 뜬다. 권한 = 재무·수출통관·관리 이상(영업 제외). --}}
                            @if($this->taxInvoiceNoticeEnabled)
                            <button type="button" wire:click="sendTaxInvoiceAlimtalk"
                                    wire:confirm="{{ __('vehicle.taxinvoice.confirm') }}"
                                    class="btn-primary shrink-0 whitespace-nowrap">{{ __('vehicle.taxinvoice.send_btn') }}</button>
                            @endif
                        </div>
                        @error('deregistrationBuyerPhone')<p class="mt-1 text-xs font-semibold text-red-600">{{ $message }}</p>@enderror
                    </div>
                </div>
                @endif
                {{-- karaba(2026-07-12): 메모 3→1 — 계좌메모·송금메모 숨김. 맨 아래 '메모(공통·내부메모)'만 남김. --}}
                @unless($isKaraba)
                <div class="col-span-2">
                    <label class="label-base">{{ __('vehicle.field.remittance_memo') }}</label>
                    <textarea wire:model="purchase_remittance_memo" class="input-base" rows="2"></textarea>
                </div>
                @endunless
                <div>
                    <label class="label-base">{{ __('vehicle.field.registration_number') }}</label>
                    <input type="text" wire:model="registration_number" class="input-base" placeholder="{{ __('vehicle.field.registration_number_ph') }}" />
                    <p class="mt-1 text-xs text-gray-400">{{ __('vehicle.field.registration_number_hint') }}</p>
                </div>
                <div>
                    <label class="label-base">{{ __('vehicle.field.deregistration_date') }}</label>
                    <input type="text" data-date wire:model="deregistration_date" class="input-base" />
                    <p class="mt-1 text-xs text-gray-400">{{ __('vehicle.field.deregistration_date_hint') }}</p>
                </div>
            </div>

            {{-- 탭 메모 (2026-08-11) — 이 탭에서만 쓰는 메모. 하단 「메모(공통)」와 별개다. --}}
            <hr class="section-divider">
            <div class="section-header">
                <span class="section-dot bg-blue-500"></span>
                <span class="section-title">{{ __('vehicle.tab_memo.title') }}</span>
            </div>
            <textarea wire:model="tabMemos.purchase" rows="3" class="input-base w-full"
                      placeholder="{{ __('vehicle.tab_memo.placeholder.purchase') }}"></textarea>
        </div>

        {{-- ─── 판매 탭 ──────────────────────────────────── --}}
        <div x-show="tab === 'sale'" x-cloak>
            <div id="sale-top" class="section-header" style="scroll-margin-top: 12px">
                <span class="section-dot bg-purple-500"></span>
                <span class="section-title">{{ __('vehicle.panel.sec.sale_basic') }}</span>
            </div>

            {{-- 2026-07-09 — 옛 G2 미수 잔존 안내 배너 제거(ERP 죽은 락). 미수 매입 게이트(②)가 담당. --}}

            {{-- UX #1 (2026-05-20) — 판매 필수 입력란 노랑 배경 (KRW 환율은 자동 1 normalize 라 강조 X). --}}
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                <div><label class="label-base">{{ __('vehicle.field.sale_date') }} </label><input wire:model="sale_date" type="text" data-date class="input-base input-required" />@error('sale_date')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror</div>
                <div>
                    <label class="label-base">{{ __('vehicle.field.currency') }} </label>
                    <select wire:model.live="currency" class="input-base input-required">
                        @foreach(['USD','JPY','EUR','GBP','CNY','KRW'] as $cur)
                        <option value="{{ $cur }}">{{ $cur }}</option>
                        @endforeach
                    </select>
                </div>
                <div><div class="flex items-baseline justify-between gap-2"><label class="label-base">{{ __('vehicle.field.exchange_rate') }}</label>@if($usd_rate_memo !== '')<span class="truncate text-[11px] text-gray-400" data-usd-rate-memo title="{{ __('vehicle.field.usd_rate_memo', ['rate' => $usd_rate_memo]) }}">{{ __('vehicle.field.usd_rate_memo', ['rate' => $usd_rate_memo]) }}</span>@endif</div><input wire:model="exchange_rate_str" type="text" class="input-base {{ $currency !== 'KRW' ? 'input-required' : '' }}" placeholder="1350" />@error('exchange_rate_str')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror</div>
                <div>
                    <div class="flex items-center justify-between">
                        <label class="label-base">{{ __('vehicle.field.buyer') }} </label>
                        <button type="button" wire:click="openQuickAdd('buyer','sale')"
                                class="mb-1 text-[11px] text-primary-text hover:underline">{{ __('vehicle.panel.add_new') }}</button>
                    </div>
                    <x-erp.combobox model="buyer_id_str" :options="$this->buyers" :selected="$buyer_id_str"
                        :required="true" placeholder="{{ __('vehicle.panel.select_placeholder') }}"
                        wire:key="cbx-buyer-sale-{{ $buyer_id_str }}" />
                    @error('buyer_id_str')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                    {{-- 🏠 내수 바이어인데 통화가 원화가 아니다 — 저장은 되지만 정산은 수출 공식으로 간다.
                         막지 않기로 한 만큼(jin 2026-09-16) 화면이 그 사실을 말해야 한다(SKILLS §8 #60). --}}
                    @if($this->domesticAwaitingKrw)
                    <p class="mt-1 rounded border border-amber-200 bg-amber-50 px-2 py-1 text-[11px] leading-relaxed text-amber-800">
                        {{ __('vehicle.domestic.awaiting_krw', ['currency' => $currency]) }}
                    </p>
                    @endif

                    {{-- 바이어 미정 매입 (jin 2026-08-09) — 바이어가 정해지기 전에 사는 투기 매입.
                         명시 체크여야 신규 등록이 통과한다(빈 값만으로는 안 된다 — 실수와 구분).
                         바이어를 지정하면 Vehicle::saving 이 자동으로 내린다. --}}
                    @if($buyer_id_str === '')
                    <label class="mt-1.5 flex cursor-pointer items-start gap-1.5 text-[11px] text-gray-600">
                        <input type="checkbox" wire:model.live="buyer_undecided" class="mt-0.5 rounded border-gray-300" />
                        <span>
                            <span class="font-medium">{{ __('vehicle.field.buyer_undecided') }}</span>
                            <span class="mt-0.5 block text-[10.5px] leading-snug text-gray-400">{{ __('vehicle.field.buyer_undecided_hint') }}</span>
                        </span>
                    </label>
                    @endif
                </div>
                {{-- 🏷️ 거래 유형 DP/FD (B2B 파트너스, jin 2026-11-01) — 거래(차량)별 지정. 관리 이상만 바꾸고 그 외는 읽기. 바이어가 바뀌면 자동 해제. --}}
                @if(\App\Models\Setting::b2bPartnersEnabled())
                <div data-deal-type>
                    <label class="label-base">{{ __('vehicle.field.deal_type') }}</label>
                    @if(auth()->user()?->canApprove())
                    <select wire:model="deal_type" class="input-base">
                        <option value="">{{ __('vehicle.deal_type.none') }}</option>
                        @foreach(\App\Models\Vehicle::DEAL_TYPES as $dk => $dm)<option value="{{ $dk }}">{{ __('vehicle.deal_type.'.$dk) }}</option>@endforeach
                    </select>
                    <p class="mt-1 text-[10.5px] leading-snug text-gray-400">{{ __('vehicle.deal_type.hint') }}</p>
                    @else
                    <div class="input-base bg-gray-50 text-gray-600">{{ $deal_type !== '' ? __('vehicle.deal_type.'.$deal_type) : __('vehicle.deal_type.none') }}</div>
                    <p class="mt-1 text-[10.5px] text-gray-400">{{ __('vehicle.deal_type.readonly') }}</p>
                    @endif
                    @error('deal_type')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                    {{-- 🏷️ 바이어 지정과 어긋나면 알린다(jin 11-17 «해당 바이어도 DP·FD 진행 중인지 확인은 되어야») — 막지는 않는다 --}}
                    @php $dealBuyer = ($deal_type !== '' && $buyer_id_str !== '') ? \App\Models\Buyer::find((int) $buyer_id_str, ['id', 'is_dp', 'is_fd']) : null; @endphp
                    @if($dealBuyer && ! ($deal_type === 'DP' ? $dealBuyer->is_dp : $dealBuyer->is_fd))
                        <p class="mt-1 text-[11px] font-medium text-amber-700" data-deal-buyer-mismatch>⚠ {{ __('vehicle.deal_type.buyer_not_flagged', ['type' => $deal_type]) }}</p>
                    @endif
                </div>
                @endif
                {{-- 당사자 축소 (jin 2026-07-09) — 판매=바이어만. 컨사이니는 선적 탭에서 입력. --}}
                <div><label class="label-base">{{ __('vehicle.field.sale_price') }} </label><input wire:model="sale_price_str" type="text" data-money class="input-base input-required" placeholder="0" /></div>
                <div><label class="label-base">TAX D/C</label><input wire:model="tax_dc_str" type="text" data-money class="input-base" placeholder="0" /></div>
                <div><label class="label-base">Commission</label><input wire:model="commission_str" type="text" data-money class="input-base" placeholder="0" /></div>
                <div><label class="label-base">{{ __('vehicle.field.transport_fee') }}</label><input wire:model="transport_fee_str" type="text" data-money class="input-base" placeholder="0" /></div>
                <div><label class="label-base">{{ __('vehicle.field.auto_loading') }}</label><input wire:model="auto_loading_str" type="text" data-money class="input-base" placeholder="0" /></div>
                <div><label class="label-base">{{ __('vehicle.field.sale_other_costs') }}</label><input wire:model="sale_other_costs_str" type="text" data-money class="input-base" placeholder="0" /></div>
                @if($isKaraba)
                {{-- karaba 부품 (Phase 2, 2026-07-22): 기록만 — 미수·정산·매출 계산 전부 제외 --}}
                <div><label class="label-base">{{ __('vehicle.field.parts_amount') }}</label><input wire:model="parts_amount_str" type="text" data-money class="input-base" placeholder="0" /></div>
                @endif
                <div>
                    <label class="label-base">{{ __('vehicle.field.sale_total_display') }} <span class="text-[10px] text-gray-400">{{ __('vehicle.panel.after_save_note') }}</span></label>
                    @if($panelSaleTotal === null)
                        <div class="input-base bg-gray-50 text-gray-400">—</div>
                    @else
                        <div class="input-base bg-purple-50 font-medium text-purple-800">{{ $currency }} {{ number_format($panelSaleTotal) }}</div>
                    @endif
                </div>
                {{-- 운임비(USD) — 순수 기록칸. 총판매가·미수·정산 어디에도 미포함(jin 2026-08-05).
                     판매통화 기준 운임비는 위 '운임비'(transport_fee) 로 별개. --}}
                <div>
                    <label class="label-base">{{ __('vehicle.field.transport_fee_usd') }}
                        <span class="text-[10px] text-gray-400">{{ __('vehicle.field.transport_fee_usd_hint') }}</span>
                    </label>
                    <input wire:model="transport_fee_usd_str" type="text" data-money class="input-base" placeholder="0" />
                </div>
            </div>

            <hr class="section-divider">
            <div id="sale-payment" class="section-header" style="scroll-margin-top: 12px">
                <span class="section-dot bg-purple-300"></span>
                <span class="section-title">{{ __('vehicle.panel.sec.payment_status') }}</span>
            </div>
            {{-- 22-A-3a 사용자 정정 (2026-05-20) — 4 항목 (계약금/중도금/선수금) 입력 권한: 재무·관리·admin. 영업·수출통관은 disabled. --}}
            @php $canManagePayBreakdown = auth()->user()?->canManagePaymentBreakdown() ?? false; @endphp
            <div class="mb-2 rounded border border-blue-200 bg-blue-50 px-3 py-2 text-[11px] text-blue-800">
                {{ __('vehicle.panel.breakdown_banner') }}
            </div>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                {{-- 계약금·중도금·선수금1 = 판매탭 신규입력 중단 (jin 2026-07-06 확정 — 잔금으로 일원화). --}}
                {{-- 레거시(과거 입력) 값만 read-only 표시. 미수계산은 §13 타입무관 그대로 반영. props 불변이라 저장 시 no-op. --}}
                @php
                    // 2026-09-11 — (int) 였다. 외화 계약금의 cents 가 표시에서 사라져 은행 명세와
                    //   대조가 안 됐다(ssancarerp 실측 125건이 소수를 들고 있다). 저장값과 같은
                    //   정밀도로 보여주되, 소수가 없으면 종전처럼 정수로만 찍는다.
                    $legacyPay = array_filter([
                        __('vehicle.field.deposit_down') => (float) str_replace(',', '', (string) ($deposit_down_payment_str ?: '0')),
                        __('vehicle.field.interim') => (float) str_replace(',', '', (string) ($interim_payment_str ?: '0')),
                        __('vehicle.field.advance1') => (float) str_replace(',', '', (string) ($advance_payment1_str ?: '0')),
                    ], fn ($v) => $v > 0);
                    // 2026-07-28 — 위 합계는 이제 "수기 입력분"만이다(이체 링크 행 제외, openEdit sumByType).
                    //   빠진 이체 유입분을 여기서 명시하지 않으면 사용자가 은행 명세와 맞추다 총액을 되쓰게 되고,
                    //   그 편집이 정확히 이체 링크를 파괴하던 경로 → 이 표시는 안전장치의 일부(코스메틱 아님).
                    $transferPayLabels = [
                        'deposit_down' => __('vehicle.field.deposit_down'),
                        'interim' => __('vehicle.field.interim'),
                        'advance_1' => __('vehicle.field.advance1'),
                        'fee' => __('vehicle.field.fee'),
                        'balance' => __('vehicle.field.balance'),
                    ];
                @endphp
                @if(!empty($legacyPay))
                <div class="col-span-2 rounded border border-gray-200 bg-gray-50 px-3 py-2 sm:col-span-3">
                    <div class="mb-1 text-[10px] font-semibold uppercase text-gray-400">{{ __('vehicle.panel.legacy_breakdown') }}</div>
                    <div class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-600">
                        @foreach($legacyPay as $label => $amt)
                            <span>{{ $label }} <b class="text-gray-800">{{ number_format($amt, fmod($amt, 1) == 0.0 ? 0 : 2) }}</b></span>
                        @endforeach
                    </div>
                </div>
                @endif
                @if(!empty($transferAppliedByType))
                <div class="col-span-2 rounded border border-indigo-200 bg-indigo-50/50 px-3 py-2 sm:col-span-3">
                    <div class="mb-1 text-[10px] font-semibold uppercase text-indigo-500">{{ __('vehicle.panel.transfer_applied') }}</div>
                    <div class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-indigo-800">
                        @foreach($transferAppliedByType as $tType => $tAmt)
                            <span>{{ $transferPayLabels[$tType] ?? $tType }}
                                <b>{{ $currency }} {{ number_format($tAmt) }}</b></span>
                        @endforeach
                    </div>
                    <div class="mt-1 text-[10px] text-indigo-500">{{ __('vehicle.panel.transfer_applied_note') }}</div>
                </div>
                @endif
                <div>
                    <label class="label-base">{{ __('vehicle.field.fee') }} <span class="text-xs text-gray-400">{{ __('vehicle.panel.fee_note') }}</span></label>
                    <input wire:model="fee_str" type="text" data-money
                           class="input-base {{ $canManagePayBreakdown ? '' : 'bg-gray-100 text-gray-500' }}"
                           placeholder="0" @if(!$canManagePayBreakdown) disabled @endif />
                </div>
                {{-- 🧾 칸 순서 (jin 2026-11-20 «화면을 맞추자») — 윗줄 = 보는 값: 송금수수료 · 누적 적립금 · 클레임 누적금 /
                     아랫줄 = 넣는 값: 적립금 적립 · 적립금 사용 · 클레임 사용. 클레임 칸이 없을 때도 줄이 안 밀리게 빈 칸으로 자리를 잡는다.
                     「클레임 사용」은 이 차에 쓴 합계다(적립금 칸처럼 더하는 칸이 아니다). 저장하면 채권관리에 상계 줄이 생긴다. --}}
                @php
                    $claimBuyerId = $buyer_id_str !== '' ? (int) $buyer_id_str : null;
                    $claimBalance = $editingId ? \App\Services\ClaimUsage::balance($claimBuyerId, $currency) : 0.0;
                    $claimUsedNow = $editingId ? \App\Services\ClaimUsage::usedOn($editingId) : 0.0;
                    $showClaim = $claimBalance > 0 || $claimUsedNow > 0;
                @endphp
                <div>
                    <label class="label-base">{{ __('vehicle.field.savings_balance') }} <span class="text-[10px] text-gray-400">{{ __('vehicle.panel.savings_balance_note') }}</span></label>
                    <div class="input-base bg-gray-50 text-gray-700">
                        @if($this->buyerSavingsBalance === null)
                            —
                        @else
                            {{ $currency }} {{ number_format($this->buyerSavingsBalance) }}
                        @endif
                    </div>
                </div>
                @if($showClaim)
                <div data-claim-balance>
                    <label class="label-base whitespace-nowrap" title="{{ __('vehicle.panel.claim_balance_title') }}">{{ __('vehicle.field.claim_balance') }} <span class="text-[10px] text-gray-400">{{ __('vehicle.panel.claim_balance_note') }}</span></label>
                    <div class="input-base bg-gray-100 text-gray-600">{{ $currency }} {{ number_format($claimBalance, 2) }}</div>
                </div>
                @else
                    <div class="hidden sm:block"></div>
                @endif
                {{-- 회의확장씬 #12 (2026-05-22) — 적립금 적립 입력 + 누적 표시 --}}
                @php $canConfirmFinanceLocal = auth()->user()?->canConfirmFinance() ?? false; @endphp
                <div>
                    <label class="label-base">{{ __('vehicle.field.savings_deposit') }} <span class="text-[10px] text-gray-400">{{ __('vehicle.panel.savings_deposit_note') }}</span></label>
                    <input wire:model="savings_deposit_str" type="text" data-money
                           class="input-base {{ $canConfirmFinanceLocal ? '' : 'bg-gray-100 text-gray-500' }}"
                           placeholder="0" @if(!$canConfirmFinanceLocal) disabled @endif />
                </div>
                {{-- 💳 적립금 사용 = 「이번에 쓸 금액」 1회성 (jin 2026-10-15). 잔액 초과는 저장이 막는다. 이력·합계는 여기 안 둔다(«굳이 여기서 볼 필요 없다» — 바이어 적립금 탭·「입금 외 정리」 줄). --}}
                <div data-savings-use>
                    <label class="label-base">{{ __('vehicle.field.savings_used') }} <span class="text-[10px] text-gray-400">{{ __('vehicle.panel.savings_used_note') }}</span></label>
                    <input wire:model="savings_used_str" type="text" data-money class="input-base" placeholder="0" />
                    @error('savings_used_str') <p class="mt-1 text-xs text-red-500">{{ $message }}</p> @enderror
                </div>
                @if($showClaim)
                <div data-claim-use>
                    <label class="label-base whitespace-nowrap" title="{{ __('vehicle.panel.claim_used_title') }}">{{ __('vehicle.field.claim_used') }} <span class="text-[10px] text-gray-400">{{ __('vehicle.panel.claim_used_note') }}</span></label>
                    <input wire:model="claim_used_str" type="text" data-money class="input-base" placeholder="0" />
                    @error('claim_used_str') <p class="mt-1 text-xs text-red-500">{{ $message }}</p> @enderror
                </div>
                @endif
            </div>

            {{-- 판매 미입금 요약 (매입 미지급 요약과 동일 스타일, 저장 후 반영 스냅샷) — 미입금률·잔여잔금 통합 --}}
            <div class="mt-3 rounded-lg border border-purple-100 bg-purple-50/40 p-3">
                <div class="mb-1.5 flex items-center gap-2">
                    <span class="text-xs font-semibold text-purple-700">{{ __('vehicle.panel.sale_unpaid_summary') }}</span>
                    <span class="text-[10px] text-gray-400">{{ __('vehicle.panel.after_save_note') }}</span>
                </div>
                @if($panelSaleTotal === null)
                    <div class="text-sm text-gray-400">—</div>
                @else
                @php
                    $salePaid = (float) $panelSaleTotal - (float) $panelSaleUnpaid;
                    // 🚨 소수 보존 (jin 2026-09-11) — `number_format($x)` 는 **반올림**한다.
                    //    외화 미수 125.83 이 126 으로 보였다. 바이어가 보낸 금액과 대조할 때
                    //    어긋나는 자리다. 소수가 없으면 종전처럼 정수로만 찍는다.
                    $money = fn ($x) => number_format((float) $x, fmod((float) $x, 1) == 0.0 ? 0 : 2);
                @endphp
                    <div class="space-y-1 text-sm">
                        <div class="flex justify-between text-gray-600">
                            <span>{{ __('vehicle.panel.sale_total') }} <span class="text-[10px] text-gray-400">{{ __('vehicle.panel.sale_total_sub') }}</span></span>
                            <span>{{ $currency }} {{ $money($panelSaleTotal) }}</span>
                        </div>
                        <div class="flex justify-between text-gray-600">
                            <span>{{ __('vehicle.panel.sale_paid') }} <span class="text-[10px] text-gray-400">{{ __('vehicle.panel.sale_paid_sub') }}</span></span>
                            <span>{{ $currency }} {{ $money($salePaid) }}</span>
                        </div>
                        <hr class="border-purple-100" />
                        <div class="flex justify-between font-semibold">
                            <span class="text-gray-700">{{ __('vehicle.panel.sale_unpaid') }}
                                @if($panelUnpaidRatio !== null && $panelUnpaidRatio > 0)
                                <span class="text-[10px] font-normal text-gray-400">({{ number_format($panelUnpaidRatio * 100, 1) }}%)</span>
                                @endif
                            </span>
                            @if($panelSaleUnpaid > 0)
                            <span class="text-amber-800">{{ $currency }} {{ $money($panelSaleUnpaid) }}</span>
                            @elseif($panelSaleUnpaid <= -1)
                            {{-- 음수 epsilon 대칭: 외화 반올림 잔차(-1<x<0)는 완납으로, ≤-1 만 과입금 플래그(거짓 과입금 방지). --}}
                            <span class="text-red-600">+{{ $currency }} {{ $money(abs($panelSaleUnpaid)) }} · {{ __('vehicle.panel.overpaid') }}</span>
                            @else
                            <span class="text-emerald-700">{{ $currency }} 0 · {{ __('vehicle.panel.fully_paid') }}</span>
                            @endif
                        </div>
                        {{-- 판매 과입금 = 플래그만. 정정은 채권관리 「적립금 전환」(convertOverpayToSavings). jin 2026-07-10. --}}
                        @if($panelSaleUnpaid !== null && $panelSaleUnpaid <= -1)
                        <div class="mt-1 text-right text-[10px] text-gray-400">{{ __('vehicle.panel.sale_overpay_hint') }}</div>
                        @endif
                    </div>
                @endif
            </div>
            {{-- 잔금 N건 --}}
            <div class="mt-3 space-y-2">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-medium text-gray-500">{{ __('vehicle.field.balance') }}</span>
                    <button type="button" wire:click="addFinalPayment" class="text-xs text-violet-600 hover:underline">{{ __('vehicle.panel.add') }}</button>
                </div>
                {{-- 💳 입금 외 정리 (jin 2026-10-15) — 채권관리에서 돈 없이 턴 것 + 적립금 사용. 읽기 전용, 잔금 행에 안 섞는다(실입금·정산환율 기준 보호). --}}
                @if($editingId && $this->panelNonCashRecoveries['total'] > 0)
                @php $ncr = $this->panelNonCashRecoveries; $ncMoney = fn ($x) => number_format((float) $x, fmod((float) $x, 1) == 0.0 ? 0 : 2); @endphp
                {{-- 한 줄 고정(jin «색상 구분만 보게 한 줄에») — 안내문은 title 로, 좁으면 가로 스크롤 --}}
                <div class="flex items-center gap-1.5 overflow-x-auto whitespace-nowrap rounded-md border border-dashed border-gray-200 bg-gray-50 px-2.5 py-1.5 text-[11px] text-gray-600" title="{{ __('vehicle.panel.non_cash_hint') }}" data-non-cash-recoveries>
                    <span class="font-medium text-gray-700">{{ __('vehicle.panel.non_cash_title') }}</span>
                    {{-- 🎨 항목별 색 (jin 2026-10-15 «색 구분해서 눈에 띄게») — 적립금 보라 · 현금 청록 · 상계 파랑 · 기타 노랑 · 손실 빨강 · 합계 회색 굵게. 빌드 CSS 에 있는 badge 색만 쓴다(§8 #50). --}}
                    @php $ncBadge = ['cash' => 'badge-teal', 'offset' => 'badge-blue', 'other' => 'badge-amber', 'write_off' => 'badge-red']; @endphp
                    @if($ncr['savings'] > 0)<span class="badge badge-purple ml-1">{{ __('receivable.method.savings') }} {{ $currency }} {{ $ncMoney($ncr['savings']) }}</span>@endif
                    @foreach($ncr['others'] as $method => $sum)
                    <span class="badge {{ $ncBadge[$method] ?? 'badge-gray' }} ml-1">{{ __('receivable.method.'.$method) }} {{ $currency }} {{ $ncMoney($sum) }}</span>
                    @endforeach
                    <span class="badge badge-green ml-1 font-semibold">= {{ $currency }} {{ $ncMoney($ncr['total']) }}</span>
                    <a href="{{ route('erp.receivables.index') }}?search={{ urlencode($vehicle_number) }}" wire:navigate class="ml-2 text-violet-600 hover:underline">{{ __('vehicle.panel.non_cash_link') }}</a>
                </div>
                @endif
                {{-- 바이어 현금 잔액 (jin 2026-09-04) — 기획 docs/design/buyer-cash-ledger.md
                     막히고 나서 알려주는 것보다 **막히기 전에 보이는 게** 낫다. 토글 ON + 게이트
                     대상(외화·바이어 있음)일 때만 뜬다. 0 이면 붉게 — 저장이 막힐 상태라는 뜻. --}}
                @if($this->buyerCashStatus)
                @php $bcs = $this->buyerCashStatus; @endphp
                <div class="rounded-md border px-2.5 py-1.5 text-[11px] {{ $bcs['available'] > 0.005 ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-red-200 bg-red-50 text-red-700' }}">
                    {{ __('vehicle.panel.buyer_cash_available', [
                        'buyer' => $bcs['buyer'],
                        'amount' => number_format($bcs['available'], 2).' '.$bcs['currency'],
                    ]) }}
                    @if($bcs['available'] <= 0.005)
                    <span class="block">{{ __('vehicle.panel.buyer_cash_empty') }}</span>
                    @endif
                </div>
                @endif
                @foreach($finalPayments as $idx => $row)
                @if(!empty($row['transfer']))
                {{-- 큐 19-C — 차량 간 자금 이체로 자동 생성된 잔금 (append-only). --}}
                @php
                    $tStatus = $row['transfer']['status'] ?? null;
                    $isVoided = $tStatus === \App\Models\InterVehicleTransfer::STATUS_VOIDED;
                    $pendingVoid = !empty($row['transfer']['pending_void']);
                    // 박스 배경: voided 회색 / pending_void amber / 일반 violet
                    $boxClass = $isVoided
                        ? 'bg-gray-100 border-gray-300'
                        : ($pendingVoid ? 'bg-amber-50 border-amber-300' : 'bg-violet-50 border-violet-200');
                    $textMutedClass = $isVoided ? 'text-gray-500' : ($pendingVoid ? 'text-amber-800' : 'text-violet-800');
                    $textMetaClass = $isVoided ? 'text-gray-400' : ($pendingVoid ? 'text-amber-600' : 'text-violet-600');
                @endphp
                {{-- 📱 `flex-wrap` — 칸 너비가 **데스크탑 패널(700px) 기준 픽셀**로 박혀 있어
                     390px 폰에서는 다 못 들어간다. 줄바꿈이 없으면 넘치는 대신 **비고칸이 0px 로
                     찌그러지고**, 부모가 `overflow-y-auto` 라 `overflow-x` 도 auto 가 되어
                     **탭이 통째로 옆으로 밀린다**(jin 2026-09-14 제보).
                     데스크탑은 폭이 남아 줄이 안 바뀐다 — 렌더 무변화. --}}
                <div wire:key="fp-{{ $row['id'] ?? 'n'.$idx }}" class="flex flex-wrap gap-2 items-center rounded {{ $boxClass }} px-2 py-1.5 border">
                    <span class="text-xs">{{ $isVoided ? '⊘' : ($pendingVoid ? '⏳' : '🔁') }}</span>
                    <span class="w-24 text-sm font-semibold {{ $isVoided ? 'text-gray-500 line-through' : ($row['transfer']['direction'] === 'outgoing' ? 'text-red-600' : 'text-emerald-700') }}">
                        @php $tAmt = (float) $row['amount']; @endphp
                        {{ number_format($tAmt, fmod($tAmt, 1) == 0.0 ? 0 : 2) }} {{ $row['transfer']['currency'] }}
                    </span>
                    <span class="grow basis-full sm:basis-0 text-xs {{ $textMutedClass }}">
                        @php $cpNum = $row['transfer']['counterpart_number'] ?? '#'.$row['transfer']['counterpart_id']; @endphp
                        @if($row['transfer']['direction'] === 'outgoing')
                            {!! __('vehicle.panel.transfer_out', ['number' => '<span class="font-mono">'.e($cpNum).'</span>']) !!}
                        @else
                            {!! __('vehicle.panel.transfer_in', ['number' => '<span class="font-mono">'.e($cpNum).'</span>']) !!}
                        @endif
                        @if($isVoided)
                            <span class="ml-1 text-[10px] text-gray-500">{{ __('vehicle.panel.transfer_voided') }}</span>
                        @elseif($pendingVoid)
                            <span class="ml-1 text-[10px] font-semibold text-amber-700">{{ __('vehicle.panel.transfer_pending_void') }}</span>
                        @endif
                    </span>
                    <span class="text-xs {{ $textMetaClass }} whitespace-nowrap">
                        {{ $row['payment_date'] ?: '-' }}
                        · {{ __('vehicle.tooltip.approval_no', ['no' => $row['transfer']['approval_request_id']]) }}
                    </span>
                    @if($pendingVoid)
                    <span class="text-[11px] text-amber-600 whitespace-nowrap">{{ __('vehicle.panel.void_requesting') }}</span>
                    @elseif(!$isVoided && !empty($row['transfer']['can_void']))
                    <button type="button" wire:click="openTransferVoidModal({{ $row['transfer']['id'] }})"
                            class="text-[11px] text-red-500 hover:underline whitespace-nowrap">
                        {{ __('vehicle.panel.void_request_btn') }}
                    </button>
                    @endif
                </div>
                @elseif(!empty($row['locked']))
                {{-- 📱 `flex-wrap` — 칸 너비가 **데스크탑 패널(700px) 기준 픽셀**로 박혀 있어
                     390px 폰에서는 다 못 들어간다. 줄바꿈이 없으면 넘치는 대신 **비고칸이 0px 로
                     찌그러지고**, 부모가 `overflow-y-auto` 라 `overflow-x` 도 auto 가 되어
                     **탭이 통째로 옆으로 밀린다**(jin 2026-09-14 제보).
                     데스크탑은 폭이 남아 줄이 안 바뀐다 — 렌더 무변화. --}}
                <div wire:key="fp-{{ $row['id'] ?? 'n'.$idx }}" class="flex flex-wrap gap-2 items-center rounded bg-gray-50 px-2 py-1.5 border border-gray-200">
                @php
                    $lockedAmt = (float) str_replace(',', '', $row['amount'] ?? '0');
                    $lockedRate = (float) str_replace(',', '', $row['exchange_rate'] ?? '');
                @endphp
                    <span class="text-xs text-gray-400">🔒</span>
                    <span class="w-28 text-sm text-gray-600">{{ $row['payment_date'] ?: '-' }}</span>
                    {{-- 환율·원화 환산 (외화만) — 이 행은 채권관리에서 만들어져 여기선 못 고치지만,
                         **얼마의 환율로 들어왔는지는 보여야 한다**(jin 2026-08-07). 안 보이던 탓에
                         환율 1 로 굳은 잔금(52머6628·63루6484)을 아무도 못 봤다. --}}
                    @if($currency !== 'KRW')
                    <span class="w-16 text-sm text-gray-600" title="{{ __('vehicle.panel.rate_at_payment') }}">
                        {{ $lockedRate > 0 ? number_format($lockedRate, 2) : '—' }}
                    </span>
                    @endif
                    {{-- 🚨 소수 보존 (jin 2026-09-11 제보) — `number_format($x)` 는 **반올림**한다.
                         외화 잔금 10,434.54 가 10,435 로, 수수료 6.46 이 6 으로 보였다.
                         DB·입력칸은 멀쩡한데 **잠긴 행의 표시만** 깎여서 「또 절삭됐나」로 읽힌다.
                         소수가 없으면 종전처럼 정수로만 찍는다. --}}
                    <span class="w-24 text-sm text-gray-600">{{ number_format($lockedAmt, fmod($lockedAmt, 1) == 0.0 ? 0 : 2) }}</span>
                    @if($currency !== 'KRW')
                    <span class="w-28 text-sm text-gray-600" title="{{ __('vehicle.panel.krw_converted') }}">
                        {{ $lockedRate > 0 && $lockedAmt > 0 ? '₩'.number_format($lockedAmt * $lockedRate) : '' }}
                    </span>
                    @endif
                    <span class="grow basis-full sm:basis-0 min-w-0 text-xs text-gray-400 truncate" title="{{ $row['note'] ?: '' }}">{{ $row['note'] ?: '' }}</span>
                    <a href="{{ route('erp.receivables.index', ['openVehicle' => $this->editingId]) }}" wire:navigate
                       class="text-xs text-violet-500 hover:underline whitespace-nowrap">{{ __('vehicle.panel.edit_in_receivables') }}</a>
                </div>
                @else
                @php
                    // 큐 20-C — confirmed_at 유무로 분자 A안 ledger 반영 상태 시각화
                    $isConfirmed = !empty($row['confirmed_at']);
                    $rowBg = $isConfirmed ? 'bg-emerald-50/40 border-emerald-200' : ($row['id'] ? 'bg-amber-50/40 border-amber-200' : 'border-transparent');
                @endphp
                {{-- data-fp-row = KRW 환산칸 즉시 갱신용 (app.js 문서 위임). 금액·환율이 wire:model(deferred)
                     이라 서버 왕복을 기다리면 blur 전까지 환산액이 안 변한다 — 그게 "느리다"로 보였다. --}}
                {{-- wire:key 필수 — removeFinalPayment 가 array_values() 로 재인덱싱하므로(§4) 키가 없으면
                     morph 가 행을 위치로만 맞춘다. KRW 환산칸은 wire:model 이 없는 순수 DOM 값이라
                     되돌려줄 근거가 없어, 중간 행을 지우면 환산액이 한 칸 밀려 남는다. --}}
                {{-- 📱 `flex-wrap` — 칸 너비가 **데스크탑 패널(700px) 기준 픽셀**로 박혀 있어
                     390px 폰에서는 다 못 들어간다. 줄바꿈이 없으면 넘치는 대신 **비고칸이 0px 로
                     찌그러지고**, 부모가 `overflow-y-auto` 라 `overflow-x` 도 auto 가 되어
                     **탭이 통째로 옆으로 밀린다**(jin 2026-09-14 제보).
                     데스크탑은 폭이 남아 줄이 안 바뀐다 — 렌더 무변화. --}}
                <div wire:key="fp-{{ $row['id'] ?? 'n'.$idx }}" data-fp-row class="flex flex-wrap gap-2 items-center rounded border px-2 py-1 {{ $rowBg }}">
                    {{-- 순서: 날짜 / 환율 / 금액 / 환율변환금액 / 비고 (jin 2026-07-13). --}}
                    {{-- 날짜 = wire:model.live → 그 날짜 마감환율 자동기입(updatedFinalPayments, 미확정·외화만). --}}
                    <input wire:model.live="finalPayments.{{ $idx }}.payment_date" type="text" data-date class="input-base"
                           style="width: 112px; flex: none;" />
                    {{-- 환율 (외화만, 자동 기입 + 수정 가능) --}}
                    @if($currency !== 'KRW')
                    @if(\App\Models\Setting::paymentRateAutoActive())
                    {{-- 💱 2026-11-17 jin — 자동 기록 기간: 칸을 숨기고 저장 때 서버가 「입금일 전날 마감」을 적는다. 숨은 칸은 원화 환산 계산(app.js)용. --}}
                    <input wire:model="finalPayments.{{ $idx }}.exchange_rate" type="hidden" data-fp-rate />
                    <span class="whitespace-nowrap text-[11px] text-gray-400" style="flex: none;" title="{{ __('vehicle.panel.rate_auto_hint') }}" data-fp-rate-auto>
                        {{ ($row['exchange_rate'] ?? '') !== '' ? number_format((float) str_replace(',', '', $row['exchange_rate']), 2) : '—' }} <span class="text-[10px]">{{ __('vehicle.panel.rate_auto') }}</span>
                    </span>
                    @else
                    <input wire:model="finalPayments.{{ $idx }}.exchange_rate" type="text" data-fp-rate class="input-base"
                           style="width: 80px; flex: none;" placeholder="{{ __('vehicle.ph.rate') }}" title="{{ __('vehicle.panel.rate_at_payment') }}" />
                    @endif
                    @endif
                    {{-- 금액 --}}
                    <input wire:model="finalPayments.{{ $idx }}.amount" type="text" data-money data-fp-amount class="input-base"
                           style="width: 96px; flex: none;" placeholder="{{ __('vehicle.ph.amount') }}" />
                    {{-- 환율변환금액 (외화만, readonly — FinalPayment::saving 훅이 DB amount_krw 저장).
                         서버값은 초기 표시용이고, 타이핑 중 갱신은 app.js 가 클라이언트에서 한다. --}}
                    @if($currency !== 'KRW')
                    @php
                        $rowAmt = (float) str_replace(',', '', $row['amount'] ?? '0');
                        $rowRate = (float) str_replace(',', '', $row['exchange_rate'] ?? '0');
                        $rowKrw = $rowAmt * $rowRate;
                    @endphp
                    <input type="text" data-fp-krw class="input-base text-right"
                           style="width: 130px; flex: none; background-color: #f9fafb; color: #4b5563;"
                           readonly tabindex="-1"
                           value="{{ $rowAmt > 0 && $rowRate > 0 ? '₩'.number_format($rowKrw) : '' }}"
                           placeholder="₩0" title="{{ __('vehicle.panel.krw_converted') }}" />
                    @endif
                    {{-- 비고 --}}
                    <input wire:model="finalPayments.{{ $idx }}.note" type="text" class="input-base grow basis-full sm:basis-0"
                           style="min-width: 0;" placeholder="{{ __('vehicle.ph.note') }}" />
                    @if($row['id'])
                        @if($isConfirmed)
                        <span class="text-[10px] font-semibold text-emerald-700 whitespace-nowrap"
                              title="{{ __('vehicle.panel.confirmed_title', ['at' => $row['confirmed_at'], 'by' => $row['finance_confirmer'] ?? '?']) }}">
                            {{ __('vehicle.panel.confirmed') }}
                        </span>
                        @else
                        <span class="text-[10px] font-semibold text-amber-700 whitespace-nowrap"
                              title="{{ __('vehicle.panel.pending_title') }}">
                            {{ __('vehicle.panel.pending') }}
                        </span>
                        @endif
                    @endif
                    <button type="button" wire:click="removeFinalPayment({{ $idx }})" class="text-red-400 hover:text-red-600">×</button>
                </div>
                @endif

                {{-- 바이어 현금에서 차감된 잔금 — 읽기 전용 역방향 추적 (jin 2026-09-05).
                     🚫 비고 칸을 자동으로 채우지 않는다. 그건 실무자 본인 칸이라 덮으면 안 된다. --}}
                @if(!empty($row['cash']))
                @php
                    $cashTitle = collect($row['cash'])
                        ->map(fn ($c) => number_format($c['amount'], 2).' ← '.$c['date'].' '
                            .__('vehicle.panel.cash_receipt_word').' '.number_format($c['receipt_total'], 2).' '.$c['currency']
                            .($c['note'] !== '' ? ' ('.$c['note'].')' : ''))
                        ->implode(' / ');
                @endphp
                <div class="ml-6 -mt-0.5 mb-1 flex items-start gap-1.5 text-[11px] text-emerald-700" title="{{ $cashTitle }}">
                    <span class="shrink-0">💰</span>
                    <div class="min-w-0">
                        <span class="font-medium">{{ __('vehicle.panel.cash_drawn') }}</span>
                        {{-- 🔗 입금이 둘 이상이면 **합계를 먼저** 보여준다 (jin 2026-09-14).
                             FIFO 가 오래된 입금부터 쓰므로 한 잔금이 여러 입금에 걸치는 건 정상인데,
                             조각만 나열하면 바이어 정산현황의 조각 숫자와 대조하다 「두 번 찍혔다」로 읽는다. --}}
                        @if(count($row['cash']) > 1)
                        <span class="ml-1 rounded bg-emerald-100 px-1 font-semibold text-emerald-800">{{ __('vehicle.panel.cash_drawn_sum', [
                            'sum' => number_format(collect($row['cash'])->sum('amount'), 2),
                            'count' => count($row['cash']),
                        ]) }}</span>
                        @endif
                        @foreach($row['cash'] as $c)
                        <span class="ml-1 text-emerald-600">
                            {{ __('vehicle.panel.cash_drawn_line', [
                                'amount' => number_format($c['amount'], 2),
                                'date' => $c['date'],
                                'total' => number_format($c['receipt_total'], 2).' '.$c['currency'],
                            ]) }}@if($c['note'] !== '')<span class="text-emerald-500/80"> ({{ $c['note'] }})</span>@endif
                            @if($c['is_backfill'])<span class="ml-0.5 rounded bg-sky-100 px-1 text-[9px] font-medium text-sky-700"
                                  title="{{ __('buyer.cash.backfill_hint') }}">{{ __('buyer.cash.backfill_badge') }}</span>@endif
                        </span>
                        @endforeach
                    </div>
                </div>
                @endif

                {{-- 전시문(전신환 송금증) 줄 — 이체행 제외 모든 잔금 아래 공통(저장돼 locked 여도 보이게). jin 2026-07-20 --}}
                @if(empty($row['transfer']))
                @php
                    $proofCleared = !empty($clearFinalPaymentProofs[$idx]);
                    $stagedFile = $finalPaymentProofFiles[$idx] ?? null;
                    $stagedName = $stagedFile ? $stagedFile->getClientOriginalName() : null;
                @endphp
                <div class="ml-6 -mt-0.5 mb-1 flex items-center gap-2 text-xs">
                    <span class="text-gray-400">{{ __('vehicle.panel.proof') }}</span>
                    @if($stagedName)
                        {{-- 업로드 대기(저장 전) --}}
                        <span class="inline-flex items-center gap-1 rounded bg-emerald-50 px-2 py-0.5 font-medium text-emerald-700" wire:loading.class="opacity-40" wire:target="finalPaymentProofFiles.{{ $idx }}">
                            📎 {{ $stagedName }} <span class="text-[10px] text-emerald-500">{{ __('vehicle.panel.proof_pending_save') }}</span>
                        </span>
                        <button type="button" wire:click="removeFinalPaymentProof({{ $idx }})" class="text-red-500 hover:underline">{{ __('vehicle.panel.proof_cancel') }}</button>
                    @elseif(!empty($row['proof_url']) && !$proofCleared)
                        {{-- 저장된 전시문 — 파일명 + 다운로드 --}}
                        <a href="{{ $row['proof_url'] }}" target="_blank"
                           class="inline-flex items-center gap-1 rounded border border-violet-200 bg-primary-light px-2 py-0.5 font-medium text-primary-text hover:opacity-90">
                            📄 {{ $row['proof_name'] }}
                            <span class="text-[10px] text-primary-text/70">↓</span>
                        </a>
                        <button type="button" wire:click="removeFinalPaymentProof({{ $idx }})" class="text-red-500 hover:underline">{{ __('vehicle.panel.proof_remove') }}</button>
                    @else
                        {{-- 미첨부 — 업로드 버튼. 🎯 2026-11-24 jin «전신문은 해당 안 되나» — 끌어다 놓기도 받는다(x-erp.file-drop 과 같은 동작:
                             파일을 끌고 화면에 들어오면 버튼이 커지고, 그 위에 놓으면 첨부. 칸 밖 낙하는 업로드 부품이 막는다). --}}
                        <label data-filedrop
                               x-data="{ over: false, dragging: false, hasFiles(e) { return Array.from((e.dataTransfer && e.dataTransfer.types) || []).includes('Files') } }"
                               x-on:dragenter.window="if (hasFiles($event)) dragging = true"
                               x-on:dragleave.window="if (! $event.relatedTarget) { dragging = false; over = false }"
                               x-on:dragend.window="dragging = false; over = false"
                               x-on:drop.window="dragging = false; over = false"
                               x-on:dragover.prevent="over = true"
                               x-on:drop.prevent="if ($event.dataTransfer && $event.dataTransfer.files.length) { $refs.pf.files = $event.dataTransfer.files; $refs.pf.dispatchEvent(new Event('change', { bubbles: true })); }"
                               class="inline-flex cursor-pointer items-center gap-1 rounded border-dashed hover:border-primary hover:text-primary-text"
                               :class="over ? 'border-2 border-primary bg-primary-light px-4 py-2 font-semibold text-primary-text'
                                   : (dragging ? 'border-2 border-primary bg-white px-4 py-2 font-semibold text-primary-text' : 'border border-gray-300 px-2 py-0.5 text-gray-500')"
                               wire:loading.class="opacity-40" wire:target="finalPaymentProofFiles.{{ $idx }}">
                            📎 {{ __('vehicle.panel.proof_attach') }}
                            <input x-ref="pf" type="file" wire:model="finalPaymentProofFiles.{{ $idx }}" class="hidden">
                        </label>
                        @if($proofCleared && !empty($row['proof_name']))
                            <span class="text-[10px] text-gray-400">{{ __('vehicle.panel.proof_will_remove') }}</span>
                        @endif
                    @endif
                </div>
                @endif
                @endforeach
            </div>

            {{-- 큐 16 — 카풀/헤이맨 계산서 섹션 제거 (5컬럼 drop과 동기). --}}

            {{-- 큐 19-C — 차량 간 자금 이체 (회의록 v5 §13) ──────────────── --}}
            @php $transferCtx = $this->transferContext; @endphp
            @if($editingId !== null)
            <div class="mt-5">
                <div class="section-header">
                    <span class="section-dot bg-violet-500"></span>
                    <span class="section-title">{{ __('vehicle.transfer.section') }}</span>
                </div>

                {{-- pending 자금 이체 요청 — amber 박스 (관리 승인 대기 중) --}}
                @if(!empty($transferCtx['pending']))
                <div class="rounded-md border border-amber-300 bg-amber-50 p-3 text-xs text-amber-900">
                    <div class="flex items-center gap-2">
                        <span>⏳</span>
                        <strong>{{ __('vehicle.transfer.pending_title') }}</strong>
                    </div>
                    <div class="mt-1 space-y-0.5 text-amber-800">
                        <div>
                            {{ __('vehicle.transfer.target_vehicle') }} <span class="font-mono">{{ $transferCtx['pending']['target_vehicle_number'] }}</span>
                            · {{ __('vehicle.transfer.amount') }} <strong>{{ number_format($transferCtx['pending']['amount']) }}</strong> {{ $transferCtx['pending']['currency'] }}
                        </div>
                        <div class="text-[11px] text-amber-700">
                            {{ __('vehicle.transfer.req_date') }} {{ $transferCtx['pending']['created_at']?->format('Y-m-d H:i') }}
                            · {{ __('vehicle.transfer.req_no') }} #{{ $transferCtx['pending']['approval_request_id'] }}
                        </div>
                        @if($transferCtx['pending']['reason'])
                        <div class="text-[11px] text-amber-700">{{ __('vehicle.transfer.reason') }}: "{{ $transferCtx['pending']['reason'] }}"</div>
                        @endif
                    </div>
                </div>
                @else
                    {{-- 최근 결정 상태 표시 (pending 없을 때만) — 큐 19-F 5상태 분기.
                         status=approved 인 경우 transfer.status 에 따라 박스 색·라벨 달라짐:
                           approved_awaiting_finance → 파랑 (관리 승인 — 재무 처리 대기)
                           executed                  → 에메랄드 (이체 완료, 재무 확정)
                           voided_awaiting_finance   → 앰버 (취소 승인 — 재무 처리 대기)
                           voided                    → 회색 (이체 취소됨) --}}
                    @if(!empty($transferCtx['lastDecided']))
                    @php
                        $ld = $transferCtx['lastDecided'];
                        $isVoid = ($ld['type'] ?? 'transfer') === 'void';
                        if ($isVoid) {
                            $ldKey = 'void:'.$ld['status'];
                            // 큐 19-L — void approved + finance 거부 케이스
                            if ($ld['status'] === 'approved' && ! empty($ld['void_finance_rejected_at'])) {
                                $ldKey = 'void:finance_rejected';
                            }
                        } else {
                            $ldKey = $ld['status'];
                            if ($ld['status'] === 'approved' && ! empty($ld['transfer_status'])) {
                                $ldKey = 'approved:'.$ld['transfer_status'];
                            }
                        }
                        $ts = fn (string $k) => __('vehicle.transfer.s.'.$k);
                        $tm = fn (string $k) => __('vehicle.transfer.memo.'.$k);
                        $ldClass = match($ldKey) {
                            'approved:approved_awaiting_finance' => ['border-blue-200', 'bg-blue-50', 'text-blue-900', 'text-blue-800', 'text-blue-700', 'border-blue-100', '⏳', $ts('approved_awaiting_finance'), $tm('approval')],
                            'approved:executed' => ['border-emerald-200', 'bg-emerald-50', 'text-emerald-900', 'text-emerald-800', 'text-emerald-700', 'border-emerald-100', '✓', $ts('executed'), $tm('approval')],
                            'approved:voided_awaiting_finance' => ['border-amber-200', 'bg-amber-50', 'text-amber-900', 'text-amber-800', 'text-amber-700', 'border-amber-100', '⏳', $ts('voided_awaiting_finance'), $tm('approval')],
                            'approved:voided' => ['border-gray-300', 'bg-gray-50', 'text-gray-700', 'text-gray-600', 'text-gray-500', 'border-gray-200', '⊘', $ts('voided'), $tm('approval')],
                            // 큐 19-K — 재무 정방향 거부 (관리는 승인했지만 재무가 송금 불가 사유로 거부)
                            'approved:finance_rejected' => ['border-red-200', 'bg-red-50', 'text-red-900', 'text-red-800', 'text-red-700', 'border-red-100', '❌', $ts('finance_rejected'), $tm('approval')],
                            'approved' => ['border-emerald-200', 'bg-emerald-50', 'text-emerald-900', 'text-emerald-800', 'text-emerald-700', 'border-emerald-100', '✓', $ts('approved'), $tm('approval')],
                            'rejected'  => ['border-red-200', 'bg-red-50', 'text-red-900', 'text-red-800', 'text-red-700', 'border-red-100', '❌', $ts('rejected'), $tm('reject')],
                            'cancelled' => ['border-gray-300', 'bg-gray-50', 'text-gray-700', 'text-gray-600', 'text-gray-500', 'border-gray-200', '⊘', $ts('cancelled'), $tm('note')],
                            'void:rejected'  => ['border-red-200', 'bg-red-50', 'text-red-900', 'text-red-800', 'text-red-700', 'border-red-100', '❌', $ts('void_rejected'), $tm('reject')],
                            'void:cancelled' => ['border-gray-300', 'bg-gray-50', 'text-gray-700', 'text-gray-600', 'text-gray-500', 'border-gray-200', '⊘', $ts('void_cancelled'), $tm('note')],
                            // 큐 19-L — void 재무 거부: 관리는 승인했지만 재무가 환불 불가로 거부 → transfer 살아있음
                            'void:finance_rejected' => ['border-red-200', 'bg-red-50', 'text-red-900', 'text-red-800', 'text-red-700', 'border-red-100', '❌', $ts('void_finance_rejected'), $tm('approval')],
                            default     => ['border-gray-300', 'bg-gray-50', 'text-gray-700', 'text-gray-600', 'text-gray-500', 'border-gray-200', 'ℹ', $ts('default'), $tm('note')],
                        };
                    @endphp
                    <div class="rounded-md border {{ $ldClass[0] }} {{ $ldClass[1] }} p-3 text-xs {{ $ldClass[2] }} mb-2">
                        <div class="flex items-center gap-2">
                            <span>{{ $ldClass[6] }}</span>
                            <strong>{{ $ldClass[7] }}</strong>
                        </div>
                        <div class="mt-1 space-y-0.5 {{ $ldClass[3] }}">
                            @if($isVoid)
                                <div>
                                    {{ __('vehicle.transfer.transfer_no') }} #{{ $ld['transfer_id'] }}
                                    · {{ number_format($ld['amount']) }} {{ $ld['currency'] }}
                                    · {{ $ld['approver_name'] ?? __('vehicle.transfer.admin_fallback') }}
                                    ({{ $ld['decided_at']?->format('Y-m-d H:i') }})
                                </div>
                                @if($ld['reason'] ?? null)
                                <div class="rounded bg-white/60 px-2 py-1 text-[11px] {{ $ldClass[4] }} border {{ $ldClass[5] }}">
                                    <span class="font-semibold">{{ __('vehicle.transfer.void_reason_label') }}:</span> {{ $ld['reason'] }}
                                </div>
                                @endif
                            @else
                                <div>
                                    {{ __('vehicle.transfer.target') }} <span class="font-mono">{{ $ld['target_vehicle_number'] }}</span>
                                    · {{ number_format($ld['amount']) }} {{ $ld['currency'] }}
                                    · {{ $ld['approver_name'] ?? __('vehicle.transfer.admin_fallback') }}
                                    ({{ $ld['decided_at']?->format('Y-m-d H:i') }})
                                </div>
                            @endif
                            <div class="rounded bg-white/60 px-2 py-1 text-[11px] {{ $ldClass[4] }} border {{ $ldClass[5] }}">
                                <span class="font-semibold">{{ $ldClass[8] }}:</span> {{ $ld['decision_note'] ?: __('vehicle.transfer.no_memo') }}
                            </div>
                            @if(! $isVoid && in_array($ldKey, ['approved:executed', 'approved:voided'], true) && ! empty($ld['finance_confirmer_name']))
                            <div class="rounded bg-white/60 px-2 py-1 text-[11px] {{ $ldClass[4] }} border {{ $ldClass[5] }}">
                                <span class="font-semibold">{{ __('vehicle.transfer.finance_confirmed_label') }}:</span>
                                {{ $ld['finance_confirmer_name'] }}
                                ({{ $ld['confirmed_at']?->format('Y-m-d H:i') }})
                                @if($ld['finance_note'])
                                · {{ $ld['finance_note'] }}
                                @endif
                            </div>
                            @endif
                            {{-- 큐 19-K — 재무 거부 사유 표시 (approved:finance_rejected 한정) --}}
                            @if(! $isVoid && $ldKey === 'approved:finance_rejected' && ! empty($ld['finance_rejecter_name']))
                            <div class="rounded bg-white/60 px-2 py-1 text-[11px] {{ $ldClass[4] }} border {{ $ldClass[5] }}">
                                <span class="font-semibold">{{ __('vehicle.transfer.finance_rejected_label') }}:</span>
                                {{ $ld['finance_rejecter_name'] }}
                                ({{ $ld['finance_rejected_at']?->format('Y-m-d H:i') }})
                            </div>
                            @if(! empty($ld['finance_reject_reason']))
                            <div class="rounded bg-white/60 px-2 py-1 text-[11px] {{ $ldClass[4] }} border {{ $ldClass[5] }}">
                                <span class="font-semibold">{{ __('vehicle.transfer.reject_reason_label') }}:</span> {{ $ld['finance_reject_reason'] }}
                            </div>
                            @endif
                            @endif
                            {{-- 큐 19-L — void 재무 거부 사유 표시 (void:finance_rejected 한정) --}}
                            @if($isVoid && $ldKey === 'void:finance_rejected' && ! empty($ld['void_finance_rejecter_name']))
                            <div class="rounded bg-white/60 px-2 py-1 text-[11px] {{ $ldClass[4] }} border {{ $ldClass[5] }}">
                                <span class="font-semibold">{{ __('vehicle.transfer.void_finance_rejected_label') }}:</span>
                                {{ $ld['void_finance_rejecter_name'] }}
                                ({{ $ld['void_finance_rejected_at']?->format('Y-m-d H:i') }})
                            </div>
                            @if(! empty($ld['void_finance_reject_reason']))
                            <div class="rounded bg-white/60 px-2 py-1 text-[11px] {{ $ldClass[4] }} border {{ $ldClass[5] }}">
                                <span class="font-semibold">{{ __('vehicle.transfer.reject_reason_label') }}:</span> {{ $ld['void_finance_reject_reason'] }}
                            </div>
                            @endif
                            @endif
                        </div>
                    </div>
                    @endif

                    {{-- 일반 자금 이체 박스 --}}
                    @if($transferCtx['eligible'])
                    @php
                        // 마지막 결정이 rejected이거나 큐 19-K 재무 거부면 "다시 요청"
                        $ldStatus = $transferCtx['lastDecided']['status'] ?? null;
                        $ldTransferStatus = $transferCtx['lastDecided']['transfer_status'] ?? null;
                        $isRetryCase = $ldStatus === 'rejected'
                            || ($ldStatus === 'approved' && $ldTransferStatus === 'finance_rejected');
                        $btnLabel = $isRetryCase ? __('vehicle.transfer.retry') : __('vehicle.transfer.request_btn');
                    @endphp
                    <div class="rounded-md border border-violet-200 bg-violet-50 p-3 text-xs text-violet-900">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="space-y-0.5">
                                <div>{{ __('vehicle.transfer.received') }} <strong>{{ number_format($transferCtx['received']) }}</strong> {{ $currency ?: 'KRW' }}</div>
                                <div>{{ __('vehicle.transfer.limit') }} <strong class="text-violet-700">{{ number_format($transferCtx['limit']) }}</strong> {{ $currency ?: 'KRW' }} <span class="text-violet-500">{{ __('vehicle.transfer.limit_note') }}</span></div>
                                <div class="text-violet-700">{{ __('vehicle.transfer.candidates', ['count' => $transferCtx['candidates']->count()]) }}</div>
                            </div>
                            <button type="button" wire:click="openTransferRequestModal"
                                    class="rounded-md bg-violet-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-violet-700">
                                {{ $btnLabel }}
                            </button>
                        </div>
                    </div>
                    @else
                    <div class="rounded-md border border-gray-200 bg-gray-50 p-3 text-xs text-gray-500">
                        {{ $transferCtx['reason'] ?: __('vehicle.transfer.not_eligible') }}
                    </div>
                    @endif

                @endif
            </div>
            @endif

            {{-- 탭 메모 (2026-08-11) — 이 탭에서만 쓰는 메모. 하단 「메모(공통)」와 별개다. --}}
            <hr class="section-divider">
            <div class="section-header">
                <span class="section-dot bg-purple-500"></span>
                <span class="section-title">{{ __('vehicle.tab_memo.title') }}</span>
            </div>
            <textarea wire:model="tabMemos.sale" rows="3" class="input-base w-full"
                      placeholder="{{ __('vehicle.tab_memo.placeholder.sale') }}"></textarea>
        </div>

        {{-- ─── 수출 탭 (jin 2026-10-20) — 구 「선적」 + 「수출통관」 두 탭 합본. 화면 모양은 원래 탭 그대로(섹션 머리 + 칸 그리드)이고
             칸 순서만 실무 입력 순서: 바이어·컨사이니 → 반입지·포워딩사·서류마감·선적방법·선적항·인코텀즈·도착항 → 수출신고번호·면장금액·신고서
             → 선적일·VSL·컨테이너 → ETA → 통관 체크. 칸·wire:model·검증·게이트는 그대로 — 위치만 옮겼다(jin «쓸데없는 UX 빼 달라»).
             컨사이니 = bl_consignee (통관 컨사이니는 save 때 이어받음). --}}
        <div x-show="tab === 'export'" x-cloak>
            <div id="export-top" class="section-header" style="scroll-margin-top: 12px">
                <span class="section-dot bg-amber-500"></span>
                <span class="section-title">{{ __('vehicle.panel.sec.export') }}</span>
            </div>

            {{-- 미입금 진입 게이트(C5 50%) 안내 — 수출 탭 1회 (구: 선적·통관 탭에 하나씩, 2026-10-20 합본) --}}
            @php $gate = $this->exportGateStatus; @endphp
            @if($gate && ! $gate['has_bl'])
            <div class="mb-3 rounded-md border px-3 py-2 text-xs
                {{ $gate['ratio'] === null ? 'border-amber-200 bg-amber-50 text-amber-800'
                    : ($gate['blocked']
                        ? ($gate['entry_override'] ? 'border-blue-200 bg-blue-50 text-blue-800' : 'border-red-200 bg-red-50 text-red-800')
                        : 'border-emerald-200 bg-emerald-50 text-emerald-800') }}">
                @if($gate['ratio'] === null)
                    {{ __('vehicle.panel.c5.rate_missing') }}
                @elseif($gate['blocked'])
                    {{ $gate['entry_override'] ? __('vehicle.panel.c5.override', ['paid' => $gate['paid_pct']]) : __('vehicle.panel.c5.blocked', ['paid' => $gate['paid_pct'], 'need' => $gate['need_pct']]) }}
                @else
                    {{ __('vehicle.panel.c5.ok', ['paid' => $gate['paid_pct'], 'need' => $gate['need_pct']]) }}
                @endif
                <span class="mt-0.5 block text-[11px] opacity-80">{{ __('vehicle.panel.c5.bl_note') }}</span>
            </div>
            @endif

            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                <div>
                    <label class="label-base">{{ __('vehicle.field.buyer') }} <span class="text-[10px] text-gray-400">{{ __('vehicle.panel.inherit_from_sale') }}</span></label>
                    @php $exBuyerName = $this->buyers->firstWhere('id', (int) ($buyer_id_str ?: 0))?->name; @endphp
                    <div class="input-base bg-gray-50 text-gray-600">{{ $exBuyerName ?: '—' }}</div>
                </div>
                <div>
                    <div class="flex items-center justify-between">
                        <label class="label-base">{{ __('vehicle.field.consignee') }}</label>
                        <button type="button" wire:click="openQuickAdd('consignee','bl')"
                                @if($bl_buyer_id_str === '') disabled @endif
                                class="mb-1 text-[11px] text-primary-text hover:underline disabled:cursor-not-allowed disabled:text-gray-300 disabled:no-underline">{{ __('vehicle.panel.add_new') }}</button>
                    </div>
                    <x-erp.combobox model="bl_consignee_id_str" :options="$this->consigneesForBl" :selected="$bl_consignee_id_str"
                        :disabled="$bl_buyer_id_str === ''"
                        placeholder="{{ $bl_buyer_id_str ? __('vehicle.panel.select_placeholder') : __('vehicle.panel.buyer_first') }}"
                        wire:key="cbx-cons-bl-{{ $bl_buyer_id_str }}-{{ $bl_consignee_id_str }}" />
                </div>
                {{-- 2026-05-21 CIPL 이식 — 반입지 드롭다운 --}}
                <div>
                    <label class="label-base flex items-center gap-1">{{ __('vehicle.field.loading_location') }} <span class="text-[10px] font-normal text-amber-600">⚠ {{ __('vehicle.field.gate_hint') }}</span></label>
                    <select wire:model="bl_loading_location" class="input-base input-gated">
                        <option value="">{{ __('vehicle.panel.select_placeholder') }}</option>
                        @foreach($this->unloadingPorts as $p)
                        <option value="{{ $p->name }}">{{ $p->display_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="label-base">{{ __('vehicle.field.forwarder') }}</label>
                    <select wire:model="forwarding_company_id_str" class="input-base">
                        <option value="">{{ __('vehicle.panel.select_placeholder') }}</option>
                        @foreach($this->forwardingCompanies as $f)
                        <option value="{{ $f->id }}">{{ $f->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div><label class="label-base">{{ __('vehicle.field.document_deadline') }}</label><input wire:model="document_deadline_date" type="text" data-date class="input-base" /><p class="mt-1 text-xs text-gray-400">{{ __('vehicle.field.document_deadline_hint') }}</p></div>
                <div>
                    <label class="label-base">{{ __('vehicle.field.shipping_method') }}</label>
                    <select wire:model="shipping_method" class="input-base">
                        <option value="">{{ __('vehicle.panel.select_placeholder') }}</option>
                        <option value="RORO">RORO</option>
                        <option value="CONTAINER">CONTAINER</option>
                    </select>
                </div>
                {{-- 2026-05-21 CIPL 이식 — 선적항(Port of Loading) 드롭다운 --}}
                <div>
                    <label class="label-base">{{ __('vehicle.field.port_loading') }}</label>
                    <select wire:model="port_of_loading" class="input-base">
                        <option value="">{{ __('vehicle.panel.select_placeholder') }}</option>
                        @foreach($this->loadingPorts as $p)
                        <option value="{{ $p->name }}">{{ $p->display_name }}</option>
                        @endforeach
                    </select>
                </div>
                {{-- 2026-05-21 — 인코텀즈 (FOB/CFR) — CIPL C32/C37 셀에 사용 --}}
                <div>
                    <label class="label-base">{{ __('vehicle.field.incoterms') }}</label>
                    <select wire:model="incoterms" class="input-base">
                        <option value="">{{ __('vehicle.panel.select_placeholder') }}</option>
                        <option value="FOB">FOB</option>
                        <option value="CFR">CFR</option>
                    </select>
                </div>
                {{-- 2026-05-21 — Discharge Port (도착항) FK — CIPL E16/F16 셀 --}}
                <div>
                    <label class="label-base">{{ __('vehicle.field.discharge_port') }}</label>
                    <select wire:model="discharge_port_id_str" class="input-base">
                        <option value="">{{ __('vehicle.panel.discharge_auto') }}</option>
                        @foreach($this->dischargePorts as $p)
                        <option value="{{ $p->id }}">{{ $p->display_name }}</option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-[11px] text-gray-400">{{ __('vehicle.panel.discharge_note') }}</p>
                </div>
                <div><label class="label-base">{{ __('vehicle.field.export_decl_number') }}</label><input wire:model="export_declaration_number" type="text" class="input-base" placeholder="123-12-123456" /></div>
                {{-- 2026-05-21 — 면장금액 미입력 시 sale_price 자동 복사 (Vehicle::saving 훅). 인코텀즈 차이 등 명시 입력 시 그 값 우선 --}}
                <div>
                    <label class="label-base">{{ __('vehicle.field.export_decl_amount') }}</label>
                    <input wire:model="export_declaration_amount_str" type="text" data-money class="input-base" placeholder="{{ __('vehicle.ph.export_decl_amount') }}" />
                    <p class="mt-1 text-[11px] text-gray-400">{{ __('vehicle.panel.export_decl_amount_note') }}</p>
                </div>
                <div id="export-decl" class="col-span-2 sm:col-span-3" style="scroll-margin-top: 12px">
                    <label class="label-base">{{ __('vehicle.field.export_decl_doc') }} <span class="text-[10px] font-normal text-amber-600">⚠ {{ __('vehicle.panel.upload_enables_loaded') }}</span></label>
                    <x-erp.file-drop model="exportDeclarationDocFile"
                        accept=".jpg,.jpeg,.png,.gif,.webp,.bmp,.pdf,.xlsx,.xls,.csv,.docx,.doc,.hwp,.hwpx,.pptx,.ppt,.txt,.zip">
                    @if($exportDeclarationDocFile)
                    <p class="mt-1 break-all text-xs text-gray-700">📄 {{ $exportDeclarationDocFile->getClientOriginalName() }} <span class="text-gray-400">{{ __('vehicle.panel.before_save') }}</span></p>
                    @elseif($export_declaration_document_path)
                    <div class="mt-1 flex items-center gap-3">
                        <a href="{{ \App\Support\VehicleDocUrl::for($export_declaration_document_path) }}" target="_blank"
                           class="break-all text-xs text-violet-600 hover:underline">📄 {{ basename($export_declaration_document_path) }}</a>
                        <button type="button" wire:click="removeExportDeclarationDoc"
                                class="text-xs text-red-500 hover:underline">{{ __('vehicle.delete') }}</button>
                    </div>
                    @endif
                    </x-erp.file-drop>
                    {{-- 📄 필증 확인 (jin 2026-11-24) — 파일을 고른 순간 읽은 결과. 신고번호는 위 칸에 이미 들어갔고, 면장금액은 비교만. --}}
                    @if($declCheck !== [])
                        @php
                            $dc = $declCheck;
                            $dcFmt = fn ($v) => $v === null ? '—' : number_format((float) $v, 2);
                            $dcBox = match ($dc['status']) {
                                'match' => 'border-emerald-200 bg-emerald-50 text-emerald-700',
                                'mismatch' => 'border-amber-200 bg-amber-50 text-amber-800',
                                'other_vehicle' => 'border-red-200 bg-red-50 text-red-700',
                                default => 'border-gray-200 bg-gray-50 text-gray-600',
                            };
                        @endphp
                        <div class="mt-2 rounded border px-3 py-2 text-xs {{ $dcBox }}" data-decl-check="{{ $dc['status'] }}">
                            <p class="font-semibold">📄 {{ __('vehicle.decl_check.title') }}</p>
                            @if($dc['status'] === 'other_vehicle')
                                <p class="mt-0.5">{{ __('vehicle.decl_check.other_vehicle', ['vin' => $dc['vin_tail']]) }}</p>
                            @else
                                @if($dc['number_note'])<p class="mt-0.5">{{ $dc['number_note'] }}</p>@endif
                                @if($dc['status'] === 'match')
                                    <p class="mt-0.5">✅ {{ __('vehicle.decl_check.match', ['currency' => $dc['pdf_currency'] ?? $dc['erp_currency'], 'amount' => $dcFmt($dc['pdf_amount'])]) }}</p>
                                @elseif($dc['status'] === 'mismatch')
                                    <p class="mt-0.5">⚠ {{ __('vehicle.decl_check.mismatch', ['erp' => $dcFmt($dc['erp_amount']), 'pdf' => $dcFmt($dc['pdf_amount']), 'currency' => $dc['pdf_currency'] ?? $dc['erp_currency']]) }}</p>
                                @elseif($dc['reason'])
                                    <p class="mt-0.5">{{ __('vehicle.decl_check.unknown.'.$dc['reason'], ['pdf' => $dcFmt($dc['pdf_amount']), 'currency' => $dc['pdf_currency'] ?? '', 'erp_currency' => $dc['erp_currency'] ?? '']) }}</p>
                                @endif
                                @if(($dc['erp_auto'] ?? false) && in_array($dc['status'], ['match', 'mismatch'], true))
                                    <p class="mt-0.5 text-[11px] opacity-80">{{ __('vehicle.decl_check.erp_auto') }}</p>
                                @endif
                            @endif
                        </div>
                    @endif
                </div>
                <div><label class="label-base flex items-center gap-1">{{ __('vehicle.field.shipping_date') }} <span class="text-[10px] font-normal text-amber-600">⚠ {{ __('vehicle.field.gate_hint') }}</span></label><input wire:model="shipping_date" type="text" data-date class="input-base input-gated" /></div>
                <div>
                    <label class="label-base">{{ __('vehicle.field.vessel') }}</label>
                    <input wire:model="vessel_name" type="text" class="input-base" />
                    {{-- 포워딩사 화물추적 — 링크만 연다(우리 서버는 상대 사이트를 호출하지 않는다).
                         판정 단일 출처 = Vehicle::tracking_url. 조건을 여기 옮겨 적지 말 것. --}}
                    @if($this->trackingLink['url'] ?? null)
                        <a href="{{ $this->trackingLink['url'] }}" target="_blank" rel="noopener noreferrer"
                           class="mt-1 inline-flex items-center gap-1 text-xs text-primary-text hover:underline">
                            🚢 {{ __('vehicle.panel.tracking_open', ['company' => $this->trackingLink['company']]) }}
                        </a>
                    @elseif($this->trackingLink['reason'] ?? null)
                        <p class="mt-1 inline-flex items-center gap-1 text-xs text-gray-400">
                            🚢 {{ __('vehicle.panel.tracking_blocked.'.$this->trackingLink['reason']) }}
                        </p>
                    @endif
                </div>
                <div><label class="label-base">{{ __('vehicle.field.container_number') }}</label><input wire:model="container_number" type="text" class="input-base" /></div>
                <div><label class="label-base">ETA</label><input wire:model="eta_date" type="text" data-date class="input-base" /></div>
                <div class="col-span-2 flex items-end sm:col-span-1">{{-- 폰: 169px 칸에선 「통관 완/료」로 쪼개진다(11-12 B12) --}}
                    <label class="flex items-center gap-2 text-sm cursor-pointer">
                        <input wire:model="is_export_cleared" type="checkbox" class="rounded" /> {{ __('vehicle.field.export_cleared') }} <span class="text-[10px] font-normal text-amber-600">⚠ {{ __('vehicle.field.gate_hint') }}</span>
                    </label>
                </div>
            </div>

            {{-- 선박 사진/첨부 (category='shipping' — vehicle_photos, 운영 시 S3). 한도=VehiclePhoto::MAX_SHIPPING. --}}
            <div class="mt-4">
                <label class="label-base">{{ __('vehicle.panel.sec.ship_photos', ['max' => \App\Models\VehiclePhoto::MAX_SHIPPING]) }}</label>
                <x-erp.file-drop model="shipPhotoUpload" multiple
                    accept=".jpg,.jpeg,.png,.gif,.webp,.bmp,.pdf,.xlsx,.xls,.csv,.docx,.doc,.hwp,.hwpx,.pptx,.ppt,.txt,.zip"
                    label="{{ __('vehicle.tooltip.ship_photos_drop') }}" />
                <p class="mt-1 text-xs text-gray-400">{{ __('vehicle.panel.photo_multi_hint', ['pick' => \App\Models\VehiclePhoto::PER_PICK_HINT]) }}</p>
                <div wire:loading wire:target="shipPhotoUpload" class="mt-1 text-xs text-gray-400">{{ __('vehicle.panel.uploading') }}</div>
                @error('shipPhotoUpload')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                @error('shipPhotoUpload.*')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror

                @if(count($existingShipPhotos) || count($shipPhotoFiles))
                <div class="mt-3 grid grid-cols-3 gap-2 sm:grid-cols-5" data-lightbox-group>
                        @foreach($existingShipPhotos as $p)
                        <div class="relative aspect-square overflow-hidden rounded border border-gray-200">
                            @if($p['is_image'])
                                <img src="{{ $p['url'] }}" class="h-full w-full cursor-zoom-in object-cover"
                                     alt="{{ $p['filename'] }}"
                                     data-lb-url="{{ $p['url'] }}" data-lb-name="{{ $p['filename'] }}" data-lb-kind="image"
                                     @click="openLightbox({{ \Illuminate\Support\Js::from($p['url']) }}, {{ \Illuminate\Support\Js::from($p['filename']) }}, 'image', $el)" />
                            @elseif($p['ext'] === 'pdf')
                                <button type="button"
                                        data-lb-url="{{ $p['url'] }}" data-lb-name="{{ $p['filename'] }}" data-lb-kind="pdf"
                                     @click="openLightbox({{ \Illuminate\Support\Js::from($p['url']) }}, {{ \Illuminate\Support\Js::from($p['filename']) }}, 'pdf', $el)"
                                        class="flex h-full w-full cursor-zoom-in flex-col items-center justify-center gap-1 bg-gray-50 p-2 text-center hover:bg-gray-100">
                                    <span class="rounded bg-gray-200 px-2 py-1 text-[10px] font-bold text-gray-700">PDF</span>
                                    <span class="line-clamp-2 break-all text-[10px] text-gray-700">{{ $p['filename'] }}</span>
                                </button>
                            @else
                                <a href="{{ $p['url'] }}" target="_blank" rel="noopener"
                                   class="flex h-full w-full flex-col items-center justify-center gap-1 bg-gray-50 p-2 text-center hover:bg-gray-100">
                                    <span class="rounded bg-gray-200 px-2 py-1 text-[10px] font-bold text-gray-700">{{ strtoupper($p['ext']) ?: 'FILE' }}</span>
                                    <span class="line-clamp-2 break-all text-[10px] text-gray-700">{{ $p['filename'] }}</span>
                                </a>
                            @endif
                            <button type="button" wire:click="removeExistingShipPhoto({{ $p['id'] }})"
                                    class="absolute right-1 top-1 rounded-full bg-black/60 px-1.5 text-xs leading-none text-white hover:bg-red-600">×</button>
                        </div>
                        @endforeach
                        @foreach($shipPhotoFiles as $idx => $photo)
                        @php
                            $_ext = strtolower($photo->getClientOriginalExtension());
                            $_isImg = in_array($_ext, \App\Models\VehiclePhoto::IMAGE_EXTENSIONS, true);
                        @endphp
                        <div class="relative aspect-square overflow-hidden rounded border border-violet-300">
                            @if($_isImg)
                                <img src="{{ $photo->temporaryUrl() }}" class="h-full w-full cursor-zoom-in object-cover"
                                     alt="{{ __('vehicle.panel.new') }}"
                                     data-lb-url="{{ $photo->temporaryUrl() }}" data-lb-name="{{ $photo->getClientOriginalName() }}" data-lb-kind="image"
                                     @click="openLightbox({{ \Illuminate\Support\Js::from($photo->temporaryUrl()) }}, {{ \Illuminate\Support\Js::from($photo->getClientOriginalName()) }}, 'image', $el)" />
                            @else
                                <div class="flex h-full w-full flex-col items-center justify-center gap-1 bg-violet-50 p-2 text-center">
                                    <span class="rounded bg-violet-200 px-2 py-1 text-[10px] font-bold text-violet-800">{{ strtoupper($_ext) ?: 'FILE' }}</span>
                                    <span class="line-clamp-2 break-all text-[10px] text-gray-700">{{ $photo->getClientOriginalName() }}</span>
                                </div>
                            @endif
                            <span class="absolute left-1 top-1 rounded bg-violet-600 px-1 text-[10px] text-white">{{ __('vehicle.panel.new') }}</span>
                            <button type="button" wire:click="removeNewShipPhoto({{ $idx }})"
                                    class="absolute right-1 top-1 rounded-full bg-black/60 px-1.5 text-xs leading-none text-white hover:bg-red-600">×</button>
                        </div>
                        @endforeach
                </div>
                @endif
            </div>

            {{-- 탭 메모 (2026-08-11) — 구 선적·수출통관 탭 메모 두 칸(DB 칸이 따로라 합치지 않는다). 하단 「메모(공통)」와 별개다. --}}
            <hr class="section-divider">
            <div class="section-header">
                <span class="section-dot bg-amber-500"></span>
                <span class="section-title">{{ __('vehicle.tab_memo.title') }}</span>
            </div>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div>
                    <label class="label-base">{{ __('vehicle.panel.export_memo.shipping') }}</label>
                    <textarea wire:model="tabMemos.shipping" rows="3" class="input-base w-full"
                              placeholder="{{ __('vehicle.tab_memo.placeholder.shipping') }}"></textarea>
                </div>
                <div>
                    <label class="label-base">{{ __('vehicle.panel.export_memo.clearance') }}</label>
                    <textarea wire:model="tabMemos.clearance" rows="3" class="input-base w-full"
                              placeholder="{{ __('vehicle.tab_memo.placeholder.clearance') }}"></textarea>
                </div>
            </div>
        </div>

        {{-- ─── B/L 탭 (발급) — 수출통관 다음, 실제 업무 최종 단계 (2026-07-04) --}}
        <div x-show="tab === 'bl'" x-cloak>
            <div id="bl-top" class="section-header" style="scroll-margin-top: 12px">
                <span class="section-dot bg-emerald-500"></span>
                <span class="section-title">{{ __('vehicle.panel.sec.bl') }}</span>
            </div>

            {{-- G1 100% B/L 게이트 상태 표시 (2026-05-26 회의). 기존 bl_document가 없는 차량만 검사 (grandfather). --}}
            @if($editingId)
            @php
                $g1Vehicle = \App\Models\Vehicle::with('unpaidExportOverrides')->find($editingId);
                $g1Ratio = $g1Vehicle?->unpaid_ratio;
                $g1HasExistingBl = $g1Vehicle && ! empty($g1Vehicle->bl_document);
                $g1HasShippingOverride = $g1Vehicle?->hasUnpaidOverride('bl') ?? false;   // B/L 발행 우회는 'bl' 단계
            @endphp
            @if(! $g1HasExistingBl)
            <div class="mb-3 rounded-md border px-3 py-2 text-xs
                {{ $g1Ratio === null
                    ? 'border-amber-200 bg-amber-50 text-amber-800'
                    : ($g1Ratio > 0
                        ? ($g1HasShippingOverride ? 'border-blue-200 bg-blue-50 text-blue-800' : 'border-red-200 bg-red-50 text-red-800')
                        : 'border-emerald-200 bg-emerald-50 text-emerald-800') }}">
                @if($g1Ratio === null)
                    {{ __('vehicle.panel.g1.no_price') }}
                @elseif($g1Ratio > 0)
                    @if($g1HasShippingOverride)
                        {{ __('vehicle.panel.g1.override', ['ratio' => number_format($g1Ratio * 100, 1)]) }}
                    @else
                        {{ __('vehicle.panel.g1.locked', ['ratio' => number_format($g1Ratio * 100, 1)]) }}
                    @endif
                @else
                    {{ __('vehicle.panel.g1.ok') }}
                @endif
            </div>
            @endif
            @endif

            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                <div><label class="label-base">{{ __('vehicle.field.bl_number') }}</label><input wire:model="bl_number" type="text" class="input-base" /></div>
                <div><label class="label-base">{{ __('vehicle.field.bl_issue_date') }}</label><input wire:model="bl_issue_date" type="text" data-date class="input-base" /></div>
                {{-- B/L 방식(오리지널/써랜더) + 이중가드 — 영업 요청(shipping_requests.bl_type) vs 관리 확인(vehicles.bl_type) --}}
                @php
                    $reqBlType = $editingId
                        ? \App\Models\ShippingRequest::where('vehicle_id', $editingId)
                            ->where('status', '!=', 'cancelled')->whereNotNull('bl_type')
                            ->orderByDesc('id')->value('bl_type')
                        : null;
                @endphp
                <div>
                    <label class="label-base">{{ __('shipping.bl.field_type') }}
                        @if($reqBlType) <span class="text-[10px] text-gray-400">({{ __('shipping.bl.requested_hint') }}: {{ __('shipping.bl.type.'.$reqBlType) }})</span> @endif
                    </label>
                    <select wire:model.live="bl_type" class="input-base">
                        <option value="">{{ __('vehicle.panel.select_placeholder') }}</option>
                        <option value="original">{{ __('shipping.bl.type.original') }}</option>
                        <option value="surrender">{{ __('shipping.bl.type.surrender') }}</option>
                        <option value="seawaybill">{{ __('shipping.bl.type.seawaybill') }}</option>
                    </select>
                </div>
                @if($reqBlType && $bl_type && $reqBlType !== $bl_type)
                <div class="col-span-2 sm:col-span-3 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs font-semibold text-red-700">
                    {{ __('shipping.bl.guard_mismatch', ['req' => __('shipping.bl.type.'.$reqBlType), 'cur' => __('shipping.bl.type.'.$bl_type)]) }}
                </div>
                @endif
                {{-- 체크빌 (B/L 발급 전 확인용 draft, jin 2026-07-18) — 최종 bl_document 와 별개 --}}
                <div class="col-span-2 sm:col-span-3">
                    <label class="label-base">{{ __('vehicle.field.checkbill_doc') }} <span class="text-xs text-gray-400">{{ __('vehicle.field.checkbill_note') }}</span></label>
                    <x-erp.file-drop model="checkbillFile"
                        accept=".jpg,.jpeg,.png,.gif,.webp,.bmp,.pdf,.xlsx,.xls,.csv,.docx,.doc,.hwp,.hwpx,.pptx,.ppt,.txt,.zip">
                    @if($checkbillFile)
                    <p class="mt-1 break-all text-xs text-gray-700">📄 {{ $checkbillFile->getClientOriginalName() }} <span class="text-gray-400">{{ __('vehicle.panel.before_save') }}</span></p>
                    @elseif($checkbill_document_path)
                    <div class="mt-1 flex items-center gap-3">
                        <a href="{{ \App\Support\VehicleDocUrl::for($checkbill_document_path) }}" target="_blank"
                           class="break-all text-xs text-violet-600 hover:underline">📄 {{ basename($checkbill_document_path) }}</a>
                        <button type="button" wire:click="removeCheckbill"
                                class="text-xs text-red-500 hover:underline">{{ __('vehicle.delete') }}</button>
                    </div>
                    @endif
                    </x-erp.file-drop>
                </div>
                <div class="col-span-2 sm:col-span-3">
                    <label class="label-base">{{ __('vehicle.field.bl_doc') }} <span class="text-[10px] font-normal text-amber-600">⚠ {{ __('vehicle.panel.upload_completes_deal') }}</span></label>
                    <x-erp.file-drop model="blDocFile"
                        accept=".jpg,.jpeg,.png,.gif,.webp,.bmp,.pdf,.xlsx,.xls,.csv,.docx,.doc,.hwp,.hwpx,.pptx,.ppt,.txt,.zip">
                    @if($blDocFile)
                    <p class="mt-1 break-all text-xs text-gray-700">📄 {{ $blDocFile->getClientOriginalName() }} <span class="text-gray-400">{{ __('vehicle.panel.before_save') }}</span></p>
                    @if($blCheck !== [])
                        @php
                            $blc = $blCheck;
                            $blcBox = match ($blc['note']) {
                                'filled', 'same' => 'border-emerald-200 bg-emerald-50 text-emerald-700',
                                'other_vehicle' => 'border-red-200 bg-red-50 text-red-700',
                                default => 'border-amber-200 bg-amber-50 text-amber-800',
                            };
                        @endphp
                        <div class="mt-2 rounded border px-3 py-2 text-xs {{ $blcBox }}" data-bl-check="{{ $blc['note'] }}">
                            <p class="font-semibold">🚢 {{ __('vehicle.bl_check.title') }}</p>
                            <p class="mt-0.5">{{ __('vehicle.bl_check.'.$blc['note'], ['number' => $blc['number'] ?? '', 'have' => $blc['have'] ?? '', 'vin' => $blc['vin_tail']]) }}</p>
                            @if($blc['status'] === 'no_vin' && $blc['note'] !== 'many')
                                <p class="mt-0.5 text-[11px] opacity-80">{{ __('vehicle.bl_check.no_vin') }}</p>
                            @endif
                        </div>
                    @endif
                    @elseif($bl_document_path)
                    <div class="mt-1 flex items-center gap-3">
                        <a href="{{ \App\Support\VehicleDocUrl::for($bl_document_path) }}" target="_blank"
                           class="break-all text-xs text-violet-600 hover:underline">📄 {{ basename($bl_document_path) }}</a>
                        <button type="button" wire:click="removeBlDoc"
                                class="text-xs text-red-500 hover:underline">{{ __('vehicle.delete') }}</button>
                    </div>
                    @endif
                    </x-erp.file-drop>
                </div>
            </div>

            {{-- 탭 메모 (2026-08-11) — 이 탭에서만 쓰는 메모. 하단 「메모(공통)」와 별개다. --}}
            <hr class="section-divider">
            <div class="section-header">
                <span class="section-dot bg-emerald-500"></span>
                <span class="section-title">{{ __('vehicle.tab_memo.title') }}</span>
            </div>
            <textarea wire:model="tabMemos.bl" rows="3" class="input-base w-full"
                      placeholder="{{ __('vehicle.tab_memo.placeholder.bl') }}"></textarea>
        </div>

        {{-- ─── EMS / DHL 탭 ──────────────────────────────── --}}
        {{-- 🅿️ 탭 **키**는 'dhl' 그대로 둔다 — 딥링크·Alpine 상태가 그 문자열을 쓴다(라벨만 바뀐다).
             레거시 수취인/발송인/중량/크기 입력칸은 걷어냈다(운영 3사 전부 0건 실측). 컬럼은 남아 있다. --}}
        <div x-show="tab === 'dhl'" x-cloak>
            @php
                $shipmentSections = [
                    'ems' => ['dot' => 'bg-teal-500', 'sec' => __('vehicle.panel.sec.ems'),
                              'no' => __('vehicle.field.ems_tracking_no'), 'fee' => __('vehicle.field.ems_fee')],
                    'dhl' => ['dot' => 'bg-amber-500', 'sec' => __('vehicle.panel.sec.dhl'),
                              'no' => __('vehicle.field.dhl_tracking_no'), 'fee' => __('vehicle.field.dhl_fee')],
                ];
                $shipmentTotal = collect($shipments)
                    ->sum(fn ($r) => (int) round((float) str_replace(',', '', (string) ($r['fee'] ?? 0))));
                // 🔒 2차 정산 마감 차량 = 금액만 잠금(번호·날짜는 고친다, jin 2026-11-04). 저장도 금액을 그대로 둔다.
                $shipFeeLocked = $editingId && \App\Models\Vehicle::find($editingId)?->hasClosedSecondarySettlement();
            @endphp
            @if($shipFeeLocked)
            <p class="mb-2 rounded border border-sky-200 bg-sky-50 px-2 py-1 text-[11px] text-sky-800" data-ship-fee-locked>{{ __('vehicle.panel.shipment_fee_locked') }}</p>
            @endif

            @foreach($shipmentSections as $shipCarrier => $shipMeta)
            <div class="section-header">
                <span class="section-dot {{ $shipMeta['dot'] }}"></span>
                <span class="section-title">{{ $shipMeta['sec'] }}</span>
                <button type="button" wire:click="addShipment('{{ $shipCarrier }}')"
                        class="ml-auto text-xs text-violet-600 hover:underline">{{ __('vehicle.panel.shipment_add') }}</button>
            </div>

            @if(collect($shipments)->every(fn ($r) => ($r['carrier'] ?? '') !== $shipCarrier))
                <p class="mb-2 text-xs text-gray-400">{{ __('vehicle.panel.shipment_empty') }}</p>
            @endif

            @foreach($shipments as $shipIdx => $shipRow)
                @continue(($shipRow['carrier'] ?? '') !== $shipCarrier)
                {{-- wire:key 필수 — removeShipment 가 array_values() 로 재인덱싱한다(§4).
                     없으면 morph 가 입력값을 엉뚱한 행에 붙인다. --}}
                <div wire:key="ship-{{ $shipCarrier }}-{{ $shipIdx }}" class="mb-2 grid grid-cols-12 items-end gap-2">
                    <div class="col-span-5">
                        <label class="label-base">{{ $shipMeta['no'] }}</label>
                        <input wire:model="shipments.{{ $shipIdx }}.tracking_no" type="text" class="input-base" />
                    </div>
                    <div class="col-span-3">
                        <label class="label-base">{{ $shipMeta['fee'] }}</label>
                        <input wire:model="shipments.{{ $shipIdx }}.fee" type="text" data-money class="input-base text-right {{ $shipFeeLocked ? 'bg-gray-100 text-gray-500' : '' }}" @readonly($shipFeeLocked) />
                    </div>
                    <div class="col-span-3">
                        <label class="label-base">{{ __('vehicle.field.shipment_sent_date') }}</label>
                        <input wire:model="shipments.{{ $shipIdx }}.sent_date" type="text" data-date class="input-base" placeholder="2026-08-01" />
                    </div>
                    <div class="col-span-1 pb-2 text-center">
                        <button type="button" wire:click="removeShipment({{ $shipIdx }})"
                                class="text-red-400 hover:text-red-600">×</button>
                    </div>
                </div>
            @endforeach
            <hr class="section-divider">
            @endforeach

            <div class="total-summary">
                <div class="row total">
                    <span>{{ __('vehicle.panel.shipment_total') }}</span>
                    {{-- 정확한 원 단위(2026-11-14) — @krw 는 만 단위 반올림이라 55,000 이 「6만」으로 보였다. 대시보드 KPI 용 축약이다. --}}
                    <span class="amount">{{ number_format((int) $shipmentTotal) }}원</span>
                </div>
            </div>
            <p class="mt-1 text-[11px] text-gray-500">{{ __('vehicle.panel.shipment_hint') }}</p>

            <hr class="section-divider">
            <div class="flex items-center gap-2">
                <label class="flex cursor-pointer items-center gap-2 text-sm">
                    <input wire:model="dhl_request" type="checkbox" class="rounded" /> {{ __('vehicle.field.dhl_request_done') }}
                    <span class="text-[10px] font-normal text-amber-600">⚠ {{ __('vehicle.field.gate_hint') }}</span>
                </label>
            </div>
        </div>

        {{-- ─── 서류 탭 ───────────────────────────────────── --}}
        <div x-show="tab === 'docs'" x-cloak>
            @php
                // 큐 16 — sales_channel 단일화로 isExport 분기 제거 (영문 서류 항상 노출).
                $hasId = $editingId !== null;
                $url = fn (string $type) => $hasId
                    ? route('erp.vehicles.documents.show', ['id' => $editingId, 'type' => $type])
                    : '#';
                // PDF·인쇄 모달용 서류 목록 (엑셀 카드와 동일 세트). export 단일 채널이라 전 서류 노출.
                $pdfDocs = [
                    ['type' => 'deregistration_set', 'label' => __('vehicle.docs.deregistration_set')],
                    ['type' => 'poa', 'label' => __('vehicle.docs.poa')],
                    ['type' => 'deregistration_certificate', 'label' => __('vehicle.docs.deregistration_certificate')],
                    ['type' => 'transfer_certificate', 'label' => __('vehicle.docs.transfer_certificate')],
                    ['type' => 'invoice', 'label' => __('vehicle.docs.invoice')],
                    ['type' => 'sales_contract', 'label' => __('vehicle.docs.sales_contract')],
                    ['type' => 'container_invoice_packing', 'label' => __('vehicle.docs.container_invoice_packing')],
                    ['type' => 'container_contract', 'label' => __('vehicle.docs.container_contract')],
                    ['type' => 'roro_invoice_packing', 'label' => __('vehicle.docs.roro_invoice_packing')],
                    ['type' => 'roro_contract', 'label' => __('vehicle.docs.roro_contract')],
                    ['type' => 'clearance', 'label' => __('vehicle.docs.clearance_set')],
                    ['type' => 'clearance_v2', 'label' => __('vehicle.docs.clearance_set_v2')],
                ];
                $pdfDocsJs = $hasId
                    ? collect($pdfDocs)->map(fn ($d) => ['label' => $d['label'], 'url' => $url($d['type'])])->values()->all()
                    : [];
            @endphp

            @unless ($hasId)
                <div class="card-tight mb-4 border-amber-200 bg-amber-50 text-sm text-amber-800">
                    {{ __('vehicle.docs.save_first') }}
                </div>
            @endunless

            {{-- 📄 PDF · 🖨 인쇄 — 서류 선택 모달. 엑셀은 아래 카드에서 다운로드(현행). 인쇄=숨은 iframe→인쇄창. --}}
            @if ($hasId)
            <div class="mb-4" x-data="docOutput(@js($pdfDocsJs))">
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" @click="openModal('pdf')"
                            class="inline-flex items-center gap-1.5 rounded-md border border-rose-200 bg-rose-50 px-3 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-100">
                        📄 {{ __('vehicle.docs.output_pdf') }}
                    </button>
                    <button type="button" @click="openModal('print')"
                            class="inline-flex items-center gap-1.5 rounded-md border border-sky-200 bg-sky-50 px-3 py-1.5 text-xs font-semibold text-sky-700 hover:bg-sky-100">
                        🖨 {{ __('vehicle.docs.output_print') }}
                    </button>
                    <span class="text-[11px] text-gray-400">{{ __('vehicle.docs.output_hint') }}</span>
                </div>

                {{-- 서류 선택 모달 --}}
                <div x-show="show" x-cloak @keydown.escape.window="closeModal()"
                     class="fixed inset-0 z-[100] flex items-center justify-center bg-black/50 p-3" @click.self="closeModal()">
                    <div class="card w-full max-w-sm mx-4 shadow-2xl max-h-[90vh] overflow-y-auto" @click.stop>
                        <h3 class="text-sm font-semibold text-gray-900">
                            <span x-show="mode==='pdf'">{{ __('vehicle.docs.output_modal_pdf') }}</span>
                            <span x-show="mode==='print'" x-cloak>{{ __('vehicle.docs.output_modal_print') }}</span>
                        </h3>
                        <div class="mt-3 max-h-[55vh] space-y-1 overflow-y-auto">
                            <template x-for="d in docs" :key="d.url">
                                <button type="button" @click="pick(d)" :disabled="busy"
                                        class="flex w-full items-center justify-between rounded-md border border-gray-100 px-3 py-2 text-left text-sm text-gray-700 hover:border-primary hover:bg-primary-light disabled:cursor-not-allowed disabled:opacity-50">
                                    <span x-text="d.label"></span>
                                    <span class="text-xs text-gray-400" x-text="mode==='print' ? '🖨' : '↓'"></span>
                                </button>
                            </template>
                        </div>
                        <p x-show="busy" x-cloak class="mt-3 rounded-md bg-sky-50 px-3 py-2 text-xs text-sky-700">{{ __('vehicle.docs.output_generating') }}</p>
                        <div class="mt-4 flex justify-end">
                            <button type="button" @click="closeModal()" :disabled="busy"
                                    class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs text-gray-600 hover:bg-gray-50 disabled:opacity-50">{{ __('common.close') }}</button>
                        </div>
                    </div>
                </div>
            </div>
            @endif

            {{-- 매입 서류 (전 채널) — system xlsx 자동기입 (노란칸만 채우고 노란 제거) --}}
            <div class="section-header">
                <span class="section-dot bg-blue-500"></span>
                <span class="section-title">{{ __('vehicle.docs.sec_purchase') }}</span>
            </div>
            {{-- 양도증명서 합류로 4장이 됐다(2026-09-12) — 3열이면 마지막 1장이 홀로 남는다. --}}
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                {{-- item 8 (2026-07-18) — 말소신청서+계약서 1파일 2시트 병합본 (구 2버튼 통합) --}}
                <a href="{{ $url('deregistration_set') }}"
                   class="card-tight flex items-center justify-between hover:border-violet-400 hover:bg-violet-50 transition {{ $hasId ? '' : 'pointer-events-none opacity-50' }}">
                    <div>
                        <div class="text-sm font-semibold text-gray-800">{{ __('vehicle.docs.deregistration_set') }}</div>
                        <div class="text-xs text-gray-500">{{ __('vehicle.docs.deregistration_set_sub') }}</div>
                    </div>
                    <span class="text-xs text-violet-600">↓</span>
                </a>
                <a href="{{ $url('poa') }}"
                   class="card-tight flex items-center justify-between hover:border-violet-400 hover:bg-violet-50 transition {{ $hasId ? '' : 'pointer-events-none opacity-50' }}">
                    <div>
                        <div class="text-sm font-semibold text-gray-800">{{ __('vehicle.docs.poa') }}</div>
                        <div class="text-xs text-gray-500">{{ __('vehicle.docs.sub_purchase') }}</div>
                    </div>
                    <span class="text-xs text-violet-600">↓</span>
                </a>
                {{-- 말소증 한글·영문 (jin 2026-09-03) — 통관 SET 의 말소증 시트와 별개 서식. 위임장 옆. --}}
                <a href="{{ $url('deregistration_certificate') }}"
                   class="card-tight flex items-center justify-between hover:border-violet-400 hover:bg-violet-50 transition {{ $hasId ? '' : 'pointer-events-none opacity-50' }}">
                    <div>
                        <div class="text-sm font-semibold text-gray-800">{{ __('vehicle.docs.deregistration_certificate') }}</div>
                        <div class="text-xs text-gray-500">{{ __('vehicle.docs.deregistration_certificate_sub') }}</div>
                    </div>
                    <span class="text-xs text-violet-600">↓</span>
                </a>
                {{-- 양도증명서 (jin 2026-09-11) — 별지 제16호서식. 회사가 **양수인**(매입) 방향으로 채운다. --}}
                <a href="{{ $url('transfer_certificate') }}"
                   class="card-tight flex items-center justify-between hover:border-violet-400 hover:bg-violet-50 transition {{ $hasId ? '' : 'pointer-events-none opacity-50' }}">
                    <div>
                        <div class="text-sm font-semibold text-gray-800">{{ __('vehicle.docs.transfer_certificate') }}</div>
                        <div class="text-xs text-gray-500">{{ __('vehicle.docs.transfer_certificate_sub') }}</div>
                    </div>
                    <span class="text-xs text-violet-600">↓</span>
                </a>
            </div>

            {{-- 영문 서류 (수출 단일 채널) ─────────────────── --}}
            <hr class="section-divider mt-5">
            <div class="section-header">
                <span class="section-dot bg-emerald-500"></span>
                <span class="section-title">{{ __('vehicle.docs.sec_sale') }}</span>
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <a href="{{ $url('invoice') }}"
                   class="card-tight flex items-center justify-between hover:border-emerald-400 hover:bg-emerald-50 transition {{ $hasId ? '' : 'pointer-events-none opacity-50' }}">
                    <div>
                        <div class="text-sm font-semibold text-gray-800">{{ __('vehicle.docs.invoice') }}</div>
                        <div class="text-xs text-gray-500">{{ __('vehicle.docs.sub_sale') }}</div>
                    </div>
                    <span class="text-xs text-emerald-600">↓</span>
                </a>
                {{-- 판매계약서 — Proforma Invoice 옆. 이 버튼은 이 차량 1대. 여러 대 → 1서류는 차량목록 체크박스. --}}
                <a href="{{ $url('sales_contract') }}"
                   class="card-tight flex items-center justify-between hover:border-emerald-400 hover:bg-emerald-50 transition {{ $hasId ? '' : 'pointer-events-none opacity-50' }}">
                    <div>
                        <div class="text-sm font-semibold text-gray-800">{{ __('vehicle.docs.sales_contract') }}</div>
                        <div class="text-xs text-gray-500">{{ __('vehicle.docs.sub_sale') }}</div>
                    </div>
                    <span class="text-xs text-emerald-600">↓</span>
                </a>
                {{-- 전자서명 — 이 차량 1대 계약 서명 상태/요청 (묶음은 선적요청 화면) --}}
                @if($hasId)
                    <div class="mt-1 flex items-center gap-2 px-1">
                        <span class="text-[11px] font-semibold text-gray-400">{{ __('signed_contract.esign_label') }}</span>
                        <x-erp.esign-chip
                            :status="$this->editingSign['status']"
                            :contract-id="$this->editingSign['id'] ?? null"
                            request-click="requestSignatureForVehicle"
                            link-click="showSignLink({{ $this->editingSign['id'] ?? 0 }})"
                            revoke-click="revokeSignature({{ $this->editingSign['id'] ?? 0 }})" />
                    </div>
                @endif
            </div>

            {{-- 선적 서류 (컨테이너/RORO × Invoice&Packing·Contract). 이 버튼은 이 차량 1대. 여러 대 → 1서류는 차량목록 체크박스. --}}
            <div class="section-header mt-5">
                <span class="section-dot bg-amber-500"></span>
                <span class="section-title">{{ __('vehicle.docs.sec_shipping') }}</span>
            </div>
            <p class="mb-2 text-[11px] text-gray-500">{{ __('vehicle.docs.multi_hint') }}</p>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <a href="{{ $url('container_invoice_packing') }}"
                   class="card-tight flex items-center justify-between hover:border-amber-400 hover:bg-amber-50 transition {{ $hasId ? '' : 'pointer-events-none opacity-50' }}">
                    <div>
                        <div class="text-sm font-semibold text-gray-800">{{ __('vehicle.docs.container_invoice_packing') }}</div>
                        <div class="text-xs text-gray-500">{{ __('vehicle.docs.sub_container') }}</div>
                    </div>
                    <span class="text-xs text-amber-600">↓</span>
                </a>
                <a href="{{ $url('container_contract') }}"
                   class="card-tight flex items-center justify-between hover:border-amber-400 hover:bg-amber-50 transition {{ $hasId ? '' : 'pointer-events-none opacity-50' }}">
                    <div>
                        <div class="text-sm font-semibold text-gray-800">{{ __('vehicle.docs.container_contract') }}</div>
                        <div class="text-xs text-gray-500">{{ __('vehicle.docs.sub_container') }}</div>
                    </div>
                    <span class="text-xs text-amber-600">↓</span>
                </a>
                <a href="{{ $url('roro_invoice_packing') }}"
                   class="card-tight flex items-center justify-between hover:border-amber-400 hover:bg-amber-50 transition {{ $hasId ? '' : 'pointer-events-none opacity-50' }}">
                    <div>
                        <div class="text-sm font-semibold text-gray-800">{{ __('vehicle.docs.roro_invoice_packing') }}</div>
                        <div class="text-xs text-gray-500">{{ __('vehicle.docs.sub_roro') }}</div>
                    </div>
                    <span class="text-xs text-amber-600">↓</span>
                </a>
                <a href="{{ $url('roro_contract') }}"
                   class="card-tight flex items-center justify-between hover:border-amber-400 hover:bg-amber-50 transition {{ $hasId ? '' : 'pointer-events-none opacity-50' }}">
                    <div>
                        <div class="text-sm font-semibold text-gray-800">{{ __('vehicle.docs.roro_contract') }}</div>
                        <div class="text-xs text-gray-500">{{ __('vehicle.docs.sub_roro') }}</div>
                    </div>
                    <span class="text-xs text-amber-600">↓</span>
                </a>
            </div>

            {{-- 통관 서류 (통관 SET — 구매리스트 1장 → 8시트 자동연동) --}}
            <div class="section-header mt-5">
                <span class="section-dot bg-green-500"></span>
                <span class="section-title">{{ __('vehicle.docs.sec_clearance') }}</span>
            </div>
            {{-- Ver.1(8시트) 과 Ver.2(6시트 — 차량인보이스 없음·팩킹 상단 간소화, jin 2026-10-15) 를 나란히. 어느 쪽을 쓸지는 실무자가 고른다. --}}
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <a href="{{ $url('clearance') }}"
                   class="card-tight flex items-center justify-between hover:border-green-400 hover:bg-green-50 transition {{ $hasId ? '' : 'pointer-events-none opacity-50' }}">
                    <div>
                        <div class="text-sm font-semibold text-gray-800">{{ __('vehicle.docs.clearance_set') }}</div>
                        <div class="text-xs text-gray-500">{{ __('vehicle.docs.clearance_set_sub') }}</div>
                    </div>
                    <span class="text-xs text-green-600">↓</span>
                </a>
                <a href="{{ $url('clearance_v2') }}" data-doc-clearance-v2
                   class="card-tight flex items-center justify-between hover:border-green-400 hover:bg-green-50 transition {{ $hasId ? '' : 'pointer-events-none opacity-50' }}">
                    <div>
                        <div class="text-sm font-semibold text-gray-800">{{ __('vehicle.docs.clearance_set_v2') }}</div>
                        <div class="text-xs text-gray-500">{{ __('vehicle.docs.clearance_set_v2_sub') }}</div>
                    </div>
                    <span class="text-xs text-green-600">↓</span>
                </a>
            </div>

            <div class="mt-5 text-xs text-gray-500 leading-relaxed">
                {{ __('vehicle.docs.note_pdf') }}<br>
                {{ __('vehicle.docs.note_empty') }}
            </div>

            {{-- 메일 발송 — 업로드 문서를 바이어에게 전달 --}}
            <hr class="section-divider mt-5">
            <div class="section-header">
                <span class="section-dot bg-sky-500"></span>
                <span class="section-title">{{ __('vehicle.mail.section') }}</span>
            </div>
            <p class="mb-2 text-[11px] text-gray-500">{{ __('vehicle.mail.section_hint') }}</p>
            <button type="button" wire:click="openMailModal"
                    class="btn-primary {{ $hasId ? '' : 'pointer-events-none opacity-50' }}"
                    @disabled(! $hasId)>
                {{ __('vehicle.mail.open_btn') }}
            </button>

            {{-- 🏦 은행 — 전신문 · 은행용 Proforma · 신한 메일 (jin 2026-11-24). 모달은 별도 컴포넌트(erp.vehicles.bank-remittance). --}}
            @if($hasId && \App\Services\BankRemittanceService::canUse(auth()->user()))
            @php $bankRows = \App\Models\Vehicle::find($editingId)?->bankRemittances()->get() ?? collect(); @endphp
            <hr class="section-divider mt-5">
            <div class="section-header">
                <span class="section-dot bg-amber-500"></span>
                <span class="section-title">{{ __('vehicle.bank.section') }}</span>
            </div>
            <p class="mb-2 text-[11px] text-gray-500">{{ __('vehicle.bank.section_hint') }}</p>
            <button type="button" x-on:click="$dispatch('open-bank-remittance', { ids: [{{ (int) $editingId }}] })"
                    class="inline-flex items-center gap-1.5 rounded-md border border-amber-300 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-800 hover:bg-amber-100" data-bank-open>
                🏦 {{ __('vehicle.bank.open_btn') }}
            </button>
            <div class="mt-3 space-y-2" data-bank-area>
                @forelse($bankRows as $br)
                    <div class="card-tight text-xs" wire:key="bank-{{ $br->id }}">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-semibold text-gray-800">{{ $br->remitter_name }}</span>
                            <span class="flex items-center gap-2">
                                <span class="text-gray-400">{{ $br->created_at?->format('Y-m-d H:i') }}</span>
                                @unless($editLockedByOther)
                                    <button type="button" wire:click="removeBankRemittance({{ $br->id }})"
                                            wire:confirm="{{ __('vehicle.bank.remove_confirm', ['name' => $br->remitter_name]) }}"
                                            class="px-1 text-lg leading-none text-gray-400 hover:text-rose-600" title="{{ __('vehicle.bank.remove') }}" data-bank-remove>&times;</button>
                                @endunless
                            </span>
                        </div>
                        <div class="mt-2 flex flex-wrap items-center gap-2">
                            {{-- 파일은 버튼으로 — 작은 밑줄 글씨는 「눌러서 받는 것」인지 안 보였다(jin 11-24) --}}
                            <a href="{{ route('erp.bank-remittances.file', [$br->id, 'remittance']) }}" class="inline-flex items-center gap-1.5 rounded-md border border-gray-300 bg-white px-2.5 py-1.5 font-medium text-gray-700 shadow-sm hover:bg-gray-50" data-bank-file>
                                📄 {{ __('vehicle.bank.remittance') }} <span class="text-primary-text">⬇ {{ __('vehicle.bank.download') }}</span>
                            </a>
                            @if($br->invoice_path)
                                <a href="{{ route('erp.bank-remittances.file', [$br->id, 'invoice']) }}" class="inline-flex items-center gap-1.5 rounded-md border border-gray-300 bg-white px-2.5 py-1.5 font-medium text-gray-700 shadow-sm hover:bg-gray-50" data-bank-file>
                                    📄 {{ __('vehicle.bank.invoice') }} <span class="text-primary-text">⬇ {{ __('vehicle.bank.download') }}</span>
                                </a>
                            @endif
                            @if($br->sent_bundle_path)
                                {{-- 📎 은행에 보낸 합친 PDF (jin 2026-11-27) — 같이 보낸 건들이 같은 파일을 가리킨다 --}}
                                <a href="{{ route('erp.bank-remittances.file', [$br->id, 'bundle']) }}" class="inline-flex items-center gap-1.5 rounded-md border border-gray-300 bg-white px-2.5 py-1.5 font-medium text-gray-700 shadow-sm hover:bg-gray-50" data-bank-bundle>
                                    📎 {{ __('vehicle.bank.bundle') }} <span class="text-primary-text">⬇ {{ __('vehicle.bank.download') }}</span>
                                </a>
                            @endif
                            {{-- ✏️ 수정본 올리기 (jin 2026-11-26) — 엑셀로 받아 고친 파일로 바꿔 넣는다. 모달은 은행 서류 컴포넌트가 띄운다. --}}
                            @unless($editLockedByOther)
                                <button type="button" x-on:click="$dispatch('open-bank-replace', { id: {{ (int) $br->id }} })"
                                        class="inline-flex items-center gap-1.5 rounded-md border border-amber-300 bg-amber-50 px-2.5 py-1.5 font-semibold text-amber-800 hover:bg-amber-100" data-bank-replace-open>
                                    ✏️ {{ __('vehicle.bank.replace_btn') }}
                                </button>
                            @endunless
                            @if($br->invoice_revised_at)
                                <span class="rounded-full bg-emerald-100 px-2 py-0.5 font-medium text-emerald-800" data-bank-revised>{{ __('vehicle.bank.revised', ['at' => $br->invoice_revised_at->format('m-d H:i')]) }}</span>
                            @endif
                            <span class="{{ $br->mailed_at ? 'text-green-700' : 'text-gray-400' }}">
                                {{ $br->mailed_at ? __('vehicle.bank.mailed', ['to' => \App\Services\BankRemittanceService::recipientLabel((string) $br->mailed_to), 'at' => $br->mailed_at->format('Y-m-d H:i')]) : __('vehicle.bank.not_mailed') }}
                            </span>
                        </div>
                        {{-- 수정본 파일 이름 — 버튼 줄 아래 작은 한 줄로 고정(jin 11-26 «중구난방» — 이름 길이에 따라 옆·아래로 오가던 것) --}}
                        @if($br->invoice_revised_at)
                            <p class="mt-1 break-all text-[11px] text-gray-500" data-bank-revised-name>{{ $br->invoice_name }}</p>
                        @endif
                    </div>
                @empty
                    <p class="text-xs text-gray-400">{{ __('vehicle.bank.empty') }}</p>
                @endforelse
            </div>
            @endif
        </div>

        {{-- ─── 메모 (공통) ──────────────────────────────── --}}
        <div class="mt-5">
            {{-- ⚠️ 이 칸은 탭 컨테이너 **밖**이라 어느 탭에서도 같은 내용이 보인다. 그게 의도다
                 (차량 전체에 대한 한마디). 라벨에 「공통」을 박아 탭 메모와 헷갈리지 않게 한다. --}}
            <label class="label-base">{{ __('vehicle.field.memo_common') }}</label>
            <textarea wire:model="memo" class="input-base" rows="2" placeholder="{{ __('vehicle.ph.memo') }}"></textarea>
        </div>

        </div>
    </div>

    {{-- 큐 2.6 — admin 미입금 우회 승인 (편집 모드 + 권한자 + 수출 채널) --}}
    @if($editingId && auth()->user()?->canApproveUnpaidExport())
    @php
        $editingVehicle = \App\Models\Vehicle::with('unpaidExportOverrides')->find($editingId);
        $existingOverrides = $editingVehicle?->unpaidExportOverrides ?? collect();
        $unpaidKrw = $editingVehicle?->sale_unpaid_amount_krw_cache;
    @endphp
    {{-- 접기/펼치기 (기본 접힘) — 모바일 공간 절약. 헤더는 항상 노출, 폼은 쓸 때만 펼침. --}}
    <div x-data="{ open: false }" class="border-t border-amber-200 bg-amber-50 px-5 py-2">
        <button type="button" @click="open = ! open" class="flex w-full items-center gap-2 text-left">
            <svg class="h-4 w-4 flex-shrink-0 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M5 19h14a2 2 0 001.84-2.75L13.74 4a2 2 0 00-3.48 0l-7.1 12.25A2 2 0 005 19z"/></svg>
            <span class="flex-1 text-xs font-semibold text-amber-800">{{ __('vehicle.override.title') }}</span>
            @if($existingOverrides->count() > 0)
            <span class="rounded-full bg-amber-200 px-1.5 py-0.5 text-[10px] font-medium text-amber-800">{{ __('vehicle.override.existing_badge', ['count' => $existingOverrides->count()]) }}</span>
            @endif
            <svg class="h-4 w-4 flex-shrink-0 text-amber-500 transition-transform" :class="open && 'rotate-180'" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
        </button>
        <div x-show="open" x-cloak class="mt-2 pl-6">
            <p class="text-[11px] text-amber-700">
                {{ __('vehicle.override.unpaid_left') }} {{ $unpaidKrw !== null ? number_format($unpaidKrw).' '.__('vehicle.override.won') : __('vehicle.override.none') }}
                @if($existingOverrides->count() > 0)
                · {{ __('vehicle.override.existing', ['count' => $existingOverrides->count()]) }} {{ $existingOverrides->pluck('stage')->map(fn ($st) => $st === 'bl' ? __('vehicle.override.stage_bl') : __('vehicle.override.stage_entry_short'))->unique()->implode(' / ') }}
                @endif
            </p>
            <div class="mt-2 flex flex-wrap items-end gap-2">
                <div>
                    <label class="block text-[10px] text-amber-700">{{ __('vehicle.override.stage_label') }}</label>
                    <select wire:model="overrideStage" class="input-filter">
                        <option value="">{{ __('vehicle.override.stage_select') }}</option>
                        <option value="shipping">{{ __('vehicle.override.stage_entry', ['pct' => \App\Services\LockThresholdResolver::requiredPaidPct(\App\Models\Buyer::find((int) ($buyer_id_str ?: 0)), 'shipping_entry')]) }}</option>
                        <option value="bl">{{ __('vehicle.override.stage_bl') }}</option>
                    </select>
                </div>
                <div class="flex-1 min-w-[200px]">
                    <label class="block text-[10px] text-amber-700">{{ __('vehicle.override.reason_label') }}</label>
                    <input wire:model="overrideReason" type="text" class="input-filter w-full"
                           placeholder="{{ __('vehicle.override.reason_ph') }}" />
                </div>
                <button wire:click="approveUnpaidOverride" type="button"
                        class="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-amber-700">
                    {{ __('vehicle.override.approve_btn') }}
                </button>
            </div>
        </div>
    </div>
    @endif

    {{-- Panel Footer --}}
    <div class="flex items-center justify-end gap-2 border-t border-gray-200 px-5 py-4">
        {{-- 🗑️ 폰 전용 삭제 (jin 2026-09-14) — 목록 카드가 아니라 **패널 푸터**에 둔다.
             카드 자체가 「누르면 편집 열림」이라 거기 삭제를 붙이면 오탭이 곧 사고가 된다.
             여기는 차를 이미 연 상태라 의도가 분명하다.
             ⚠️ 회계 연관 차량은 `delete()` 가 사유 모달(삭제 게이트)로 넘긴다 — 그 흐름 그대로다.
             ⚠️ 남이 편집 중이면 막는다(저장 버튼과 같은 잠금).
             데스크탑은 표에 삭제가 있으므로 `sm:hidden` — 렌더가 안 바뀐다. --}}
        @if($editingId)
        <button wire:click="delete({{ $editingId }})" type="button"
                wire:confirm="{{ __('vehicle.delete_confirm_simple') }}"
                @disabled($editLockedByOther)
                class="mr-auto rounded-lg border border-red-300 px-3 py-2 text-sm text-red-600 hover:bg-red-50 disabled:opacity-40 sm:hidden">
            {{ __('vehicle.delete') }}
        </button>
        @endif
        <button @click="attemptClose()" type="button"
                class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">
            {{ __('vehicle.footer.cancel') }}
        </button>
        {{-- 회의확장씬 (2026-05-22) — 영업·관리 + 4 탭(매입/판매/선적/통관) 시 모달. 현재 활성 탭을 인자로 전달 --}}
        {{-- 저장하고 계속 — 창을 닫지 않고 저장(스냅샷 총판매가·남은잔금·미납률 즉시 갱신). 편집 모드만 노출. --}}
        @if($editingId)
        <button x-on:click="$wire.saveAndContinue(tab)" type="button"
                class="rounded-lg border border-primary px-4 py-2 text-sm font-medium text-primary-text hover:bg-primary-light disabled:cursor-not-allowed disabled:opacity-50"
                wire:loading.attr="disabled" wire:target="saveAndContinue,save,confirmAndSave" @disabled($editLockedByOther)>
            <span wire:loading.remove wire:target="saveAndContinue,save,confirmAndSave">{{ __('vehicle.footer.save_continue') }}</span>
            <span wire:loading wire:target="saveAndContinue,save,confirmAndSave">{{ __('vehicle.footer.saving') }}</span>
        </button>
        @endif
        <button x-on:click="$wire.requestSave(tab)" type="button" class="btn-primary disabled:cursor-not-allowed disabled:opacity-50" wire:loading.attr="disabled" wire:target="save,requestSave,confirmAndSave" @disabled($editLockedByOther)>
            <span wire:loading.remove wire:target="save,requestSave,confirmAndSave">{{ $editingId ? __('vehicle.footer.save_edit') : __('vehicle.footer.save_create') }}</span>
            <span wire:loading wire:target="save,requestSave,confirmAndSave">{{ __('vehicle.footer.saving') }}</span>
        </button>
    </div>

</div>{{-- /panel --}}

{{-- 🧩 묶음 풀기 확인 (jin 2026-12-05 «묶음 풀기? 이게 뭐야 — 차량 · 품목명이 나오고 묶음을 푸시겠습니까 해야지») --}}
<div x-show="holdAsk" x-cloak x-transition.opacity class="fixed inset-0 z-[70] flex items-center justify-center bg-black/50 p-3" @click.self="holdAsk = null" data-hold-confirm>
    <div class="card mx-4 max-h-[90vh] w-full max-w-md overflow-y-auto shadow-2xl">
        <h3 class="text-base font-semibold text-gray-900">{{ __('item.hold_release_title') }}</h3>
        <dl class="mt-3 space-y-1.5 rounded-md bg-gray-50 px-3 py-2 text-sm">
            <div class="flex gap-2"><dt class="w-12 shrink-0 text-gray-500">{{ __('item.kind_car') }}</dt><dd class="font-mono font-semibold text-gray-900">{{ $vehicle_number }}</dd></div>
            <div class="flex gap-2"><dt class="w-12 shrink-0 text-gray-500">{{ __('item.kind_item') }}</dt><dd class="text-gray-900"><span class="font-semibold" x-text="holdAsk?.item"></span> <span class="font-mono text-xs text-gray-500" x-text="holdAsk?.no"></span></dd></div>
        </dl>
        <p class="mt-3 text-sm text-red-700" x-show="holdAsk?.unpaid">{{ __('item.hold_release_unpaid_a') }} <b x-text="holdAsk?.unpaid"></b>{{ __('item.hold_release_unpaid_b') }}</p>
        <p class="mt-3 text-sm text-gray-600" x-show="holdAsk && ! holdAsk.unpaid">{{ __('item.hold_release_paid') }}</p>
        <p class="mt-1 text-xs text-gray-500">{{ __('item.hold_release_note') }}</p>
        <div class="mt-5 flex justify-end gap-2">
            <button type="button" @click="holdAsk = null" class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50" data-hold-confirm-cancel>{{ __('vehicle.modal.cancel') }}</button>
            <button type="button" @click="$wire.releaseHold(holdAsk.id); holdAsk = null" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700" data-hold-confirm-ok>{{ __('item.hold_release') }}</button>
        </div>
    </div>
</div>

{{-- 차량 첨부 미리보기 라이트박스 (이미지·PDF) --}}
<div x-show="lightbox.open" x-cloak x-transition.opacity
     class="fixed inset-0 z-[100] flex flex-col bg-black/80"
     @wheel="lbWheel($event)" @mousemove.window="lbDragMove($event)" @mouseup.window="lbDragEnd()"
     @click.self="closeLightbox()">
    <div class="flex items-center justify-between px-4 py-3 text-white">
        <span class="truncate text-sm"><span x-show="lightbox.items.length > 1" class="mr-2 text-white/60" x-text="(lightbox.index + 1) + ' / ' + lightbox.items.length"></span><span x-text="lightbox.name"></span></span>
        <div class="flex items-center gap-3">
            <a :href="lightbox.url" target="_blank" rel="noopener"
               class="rounded border border-white/40 px-3 py-1 text-xs hover:bg-white/10">{{ __('vehicle.panel.open_new_tab') }}</a>
            <button type="button" @click="closeLightbox()"
                    class="rounded-full bg-white/20 px-2.5 py-0.5 text-lg leading-none hover:bg-white/30">×</button>
        </div>
    </div>
    <div class="relative flex flex-1 items-center justify-center overflow-hidden p-4" @click.self="closeLightbox()"
         @touchstart.passive="lbTouchStart($event)" @touchend="lbTouchEnd($event)">
        <button type="button" x-show="lightbox.items.length > 1" @click="stepLightbox(-1)" aria-label="prev"
                class="absolute left-2 top-1/2 z-10 h-11 w-11 -translate-y-1/2 rounded-full bg-white/20 text-2xl leading-none text-white hover:bg-white/35">&lsaquo;</button>
        <button type="button" x-show="lightbox.items.length > 1" @click="stepLightbox(1)" aria-label="next"
                class="absolute right-2 top-1/2 z-10 h-11 w-11 -translate-y-1/2 rounded-full bg-white/20 text-2xl leading-none text-white hover:bg-white/35">&rsaquo;</button>
        <template x-if="lightbox.kind === 'image'">
            <img :src="lightbox.url" :alt="lightbox.name" class="max-h-full max-w-full select-none object-contain" data-lb-img draggable="false"
                 @mousedown="lbDragStart($event)" @dblclick="lbZoomReset()"
                 :style="'transform: translate(' + lbPanX + 'px,' + lbPanY + 'px) scale(' + lbZoom + '); cursor: ' + (lbZoom > 1 ? (lbDrag ? 'grabbing' : 'grab') : 'auto')" />
        </template>
        <template x-if="lightbox.kind === 'pdf'">
            <iframe :src="lightbox.url" class="h-full w-full rounded bg-white sm:w-[800px]"></iframe>
        </template>
    </div>
</div>

{{-- 큐 18: close confirm 모달 (.card) --}}
<div x-show="confirmOpen" x-cloak x-transition.opacity
     class="fixed inset-0 z-[60] flex items-center justify-center bg-black/50 p-3"
     @click.self="confirmOpen = false">
    <div class="card max-w-sm mx-4 shadow-2xl max-h-[90vh] overflow-y-auto">
        <h3 class="text-base font-semibold text-gray-900">{{ __('vehicle.modal.close_title') }}</h3>
        <p class="mt-2 text-sm text-gray-600">{{ __('vehicle.modal.close_body') }}</p>
        <div class="mt-5 flex justify-end gap-2">
            <button @click="confirmOpen = false" class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('vehicle.modal.cancel') }}</button>
            <button @click="confirmDiscard()" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700">{{ __('vehicle.modal.close_discard') }}</button>
        </div>
    </div>
</div>


</div>{{-- /x-data --}}
@endif

{{-- 메일 발송 모달 (서류 탭) — 바이어에게 업로드 문서 전달.
     ⚠️ 슬라이드 패널 stacking context 밖에 배치 (@if($showPanel) 래퍼 안에 두면 패널 뒤로 감). --}}
@if ($showMailModal)
<div class="fixed inset-0 z-[110] flex items-center justify-center bg-black/50 p-4" wire:key="mail-modal" wire:click.self="closeMailModal">
    <div class="card w-full max-w-lg max-h-[90vh] overflow-y-auto">
        <div class="mb-3 flex items-center justify-between">
            <h3 class="text-base font-bold text-gray-800">{{ __('vehicle.mail.modal_title') }}</h3>
            <x-erp.modal-close wire:click="closeMailModal" />
        </div>

        @if ($mailNotice)
            <div class="mb-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">{{ $mailNotice }}</div>
        @endif

        <label class="label-base">{{ __('vehicle.mail.to_label') }}</label>
        <input wire:model="mailTo" type="email" class="input-base w-full" placeholder="buyer@example.com" autocomplete="off" />
        @error('mailTo') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror

        <label class="label-base mt-3">{{ __('vehicle.mail.subject_label') }}</label>
        <input wire:model="mailSubject" type="text" maxlength="150" class="input-base w-full" />

        <label class="label-base mt-3">{{ __('vehicle.mail.body_label') }}</label>
        <textarea wire:model="mailBody" rows="5" class="input-base w-full" placeholder="{{ __('vehicle.mail.body_ph') }}"></textarea>

        <label class="label-base mt-3">{{ __('vehicle.mail.docs_label') }}</label>
        {{-- 그룹별 개별 접기 (jin 2026-07-06): 자동생성=펼침 / 단계파일·기본정보사진·선박사진=접힘 --}}
        @php $mailGroups = [
            ['label' => __('vehicle.mail.group_generated'), 'items' => $mailDocsGen,    'open' => true],
            ['label' => __('vehicle.mail.group_file'),      'items' => $mailDocsFile,   'open' => false],
            ['label' => __('vehicle.mail.group_upload'),    'items' => $mailDocsUpload, 'open' => false],
            ['label' => __('vehicle.mail.group_ship'),      'items' => $mailDocsShip,   'open' => false],
        ]; @endphp
        @if (count($mailDocsGen) + count($mailDocsFile) + count($mailDocsUpload) + count($mailDocsShip) > 0)
            <div class="mt-1 space-y-2">
                @foreach ($mailGroups as $grp)
                    @if (count($grp['items']))
                        <div class="rounded-md border border-gray-100" x-data="{ open: {{ $grp['open'] ? 'true' : 'false' }} }">
                            <button type="button" @click="open = !open"
                                    class="flex w-full items-center justify-between gap-1.5 px-2 py-1.5 text-[11px] font-semibold text-gray-500 hover:bg-gray-50">
                                <span class="flex items-center gap-1.5">
                                    <span class="text-[10px]" x-text="open ? '▼' : '▶'"></span>
                                    {{ $grp['label'] }}
                                </span>
                                <span class="rounded-full bg-gray-100 px-1.5 text-[10px] font-normal text-gray-500">{{ count($grp['items']) }}</span>
                            </button>
                            <div x-show="open" x-cloak class="space-y-1 px-2 pb-2">
                                @foreach ($grp['items'] as $doc)
                                    <label class="flex items-center gap-2 text-sm text-gray-700">
                                        <input type="checkbox" wire:model="mailDocIds" value="{{ $doc['key'] }}" class="rounded border-gray-300" />
                                        <span class="truncate" title="{{ $doc['name'] }}">{{ $doc['name'] }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    @endif
                @endforeach
            </div>
            <p class="mt-1 text-[11px] text-gray-400">{{ __('vehicle.mail.gen_hint') }}</p>
        @else
            <p class="mt-1 text-xs text-gray-400">{{ __('vehicle.mail.no_docs') }}</p>
        @endif

        <div class="mt-4 flex items-center justify-end gap-2">
            <button type="button" wire:click="closeMailModal" class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('vehicle.footer.cancel') }}</button>
            <button type="button" wire:click="sendVehicleMail" class="btn-primary" wire:loading.attr="disabled" wire:target="sendVehicleMail">
                <span wire:loading.remove wire:target="sendVehicleMail">{{ __('vehicle.mail.send_btn') }}</span>
                <span wire:loading wire:target="sendVehicleMail">{{ __('vehicle.mail.sending') }}</span>
            </button>
        </div>
    </div>
</div>
@endif

{{-- 원부조회 결과 모달 — 등록원부(제원 + 압류/저당/구조). on-demand, 저장 안 함.
     슬라이드 패널 stacking context 밖에 배치. --}}
@if ($showWonbuModal)
<div class="fixed inset-0 z-[110] flex items-center justify-center bg-black/50 p-4" wire:key="wonbu-modal" wire:click.self="closeWonbuModal">
    <div class="card w-full max-w-2xl max-h-[90vh] overflow-y-auto">
        <div class="mb-3 flex items-center justify-between">
            <h3 class="text-base font-bold text-gray-800">🔎 {{ __('vehicle.wonbu.modal_title') }}</h3>
            <x-erp.modal-close wire:click="closeWonbuModal" />
        </div>

        @if ($wonbuError)
            <div class="rounded-md border border-rose-200 bg-rose-50 px-3 py-3 text-sm text-rose-700">{{ $wonbuError }}</div>
        @elseif ($wonbuResult)
            {{-- 요약 뱃지 --}}
            <div class="flex flex-wrap items-center gap-2">
                {{-- 🚨 `?? 0` 으로 뭉개지 말 것 — null 은 「없다」가 아니라 **「못 읽었다」**다
                     (CarmodooService::parseHtml, jin 2026-09-11). 0 으로 그리면 carmodoo 가
                     페이지를 바꾼 날부터 모든 차가 「깨끗」으로 보이고 아무도 모른다. --}}
                @foreach (['압류' => 'seizure', '저당' => 'mortgage', '구조' => 'structure'] as $k => $_)
                    @php $cnt = $wonbuResult['summary'][$k] ?? null; @endphp
                    @if ($cnt === null)
                        <span class="badge badge-amber">{{ __('vehicle.wonbu.'.$_) }} {{ __('vehicle.wonbu.unknown') }}</span>
                    @else
                        <span class="badge {{ $cnt > 0 ? 'badge-red' : 'badge-gray' }}">{{ __('vehicle.wonbu.'.$_) }} {{ $cnt }}</span>
                    @endif
                @endforeach
                @php $wonbuUnknown = collect(['압류', '저당', '구조'])->contains(fn ($k) => ($wonbuResult['summary'][$k] ?? null) === null); @endphp
                @if ($wonbuUnknown)
                    <div class="mt-2 w-full rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        {{ __('vehicle.wonbu.unknown_note') }}
                    </div>
                @endif
            </div>

            @if (! empty($wonbuResult['note']))
                <div class="mt-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">{{ $wonbuResult['note'] }}</div>
            @endif

            {{-- 저당/압류/구조 상세 (있을 때만) --}}
            @if (! empty($wonbuResult['liens']))
                <div class="mt-3">
                    <div class="section-header"><span class="section-dot bg-rose-500"></span><span class="section-title">{{ __('vehicle.wonbu.liens') }}</span></div>
                    <div class="mt-1 overflow-x-auto">
                        <table class="w-full text-xs">
                            <thead>
                                <tr class="border-b border-gray-200 text-left text-gray-500">
                                    <th class="pb-1 pr-3 font-medium">{{ __('vehicle.wonbu.lien_type') }}</th>
                                    <th class="pb-1 pr-3 font-medium">{{ __('vehicle.wonbu.lien_date') }}</th>
                                    <th class="pb-1 font-medium">{{ __('vehicle.wonbu.lien_info') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach ($wonbuResult['liens'] as $lien)
                                <tr>
                                    <td class="py-1.5 pr-3 whitespace-nowrap font-medium text-rose-600">{{ $lien['type'] }}</td>
                                    <td class="py-1.5 pr-3 whitespace-nowrap text-gray-600">{{ $lien['date'] }}</td>
                                    <td class="py-1.5 text-gray-700 break-all">{{ $lien['info'] }}</td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif

            {{-- 제원 상세 --}}
            <div class="mt-3">
                <div class="section-header"><span class="section-dot bg-indigo-500"></span><span class="section-title">{{ __('vehicle.wonbu.detail') }}</span></div>
                <dl class="mt-1 grid grid-cols-1 gap-x-4 gap-y-1 sm:grid-cols-2">
                    @foreach ($wonbuResult['detail'] as $label => $value)
                        <div class="flex justify-between gap-2 border-b border-gray-50 py-1 text-xs">
                            <dt class="shrink-0 text-gray-500">{{ trim($label, ': ') }}</dt>
                            <dd class="text-right font-medium text-gray-800">{{ $value !== '' ? $value : '-' }}</dd>
                        </div>
                    @endforeach
                </dl>
            </div>
            <p class="mt-3 text-[11px] text-gray-400">{{ __('vehicle.wonbu.disclaimer') }}</p>
        @endif

        <div class="mt-4 flex items-center justify-end">
            <button type="button" wire:click="closeWonbuModal" class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('vehicle.footer.close') }}</button>
        </div>
    </div>
</div>
@endif

{{-- 큐 21 후속 — 말소·수출통관 체크↔서류 mismatch 확인 모달 (사용자 결정 2026-05-18).
     운영 흐름상 체크/서류 순서가 비순차적이라 강제 차단 대신 모달로 인지 강제.
     슬라이드 패널 stacking context 밖에 배치. close()/save() 끝에서 정리됨. --}}
@if($showDocCheckModal && ! empty($docCheckMismatches))
<div class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 p-3"
     wire:key="doc-check-mismatch-modal">
    <div class="card max-w-lg mx-4 shadow-2xl max-h-[90vh] overflow-y-auto" @click.stop>
        <h3 class="text-base font-semibold text-gray-900">{{ __('vehicle.modal.doc_title') }}</h3>
        <p class="mt-1 text-xs text-gray-500">{{ __('vehicle.modal.doc_desc') }}</p>

        <div class="mt-3 space-y-2">
            @foreach($docCheckMismatches as $m)
            <div class="rounded-md border border-amber-200 bg-amber-50 p-3 text-xs">
                <div class="font-semibold text-amber-800">{{ $m['label'] }}</div>
                <div class="mt-1 grid grid-cols-2 gap-1 text-amber-700">
                    <div>{{ $m['checked'] ? __('vehicle.modal.doc_checked') : __('vehicle.modal.doc_unchecked') }}</div>
                    <div>{{ $m['has_doc'] ? __('vehicle.modal.doc_uploaded') : __('vehicle.modal.doc_not_uploaded') }}</div>
                </div>
                <div class="mt-1.5 text-[11px] text-amber-600">
                    @if($m['stage'] === 'export_clearance')
                        {{-- 2026-10-20 — 통관완료는 체크 단독이라 단계는 넘어간다. 빠진 것은 신고서 파일이다. --}}
                        {{ __('vehicle.modal.doc_export_checked_no_doc') }}
                    @elseif($m['checked'] && ! $m['has_doc'])
                        {{ __('vehicle.modal.doc_checked_no_doc', ['label' => $m['label']]) }}
                    @elseif(! $m['checked'] && $m['has_doc'])
                        {{ __('vehicle.modal.doc_doc_no_check', ['label' => $m['label']]) }}
                    @endif
                </div>
                <button type="button" wire:click="dismissDocCheckModal('{{ $m['tab'] }}')"
                        class="mt-2 text-[11px] text-amber-700 hover:underline">{{ __('vehicle.modal.doc_goto', ['label' => $m['tab_label'] ?? $m['label']]) }}</button>
            </div>
            @endforeach
        </div>

        <div class="mt-3 rounded-md bg-gray-50 border border-gray-200 p-2.5 text-[11px] text-gray-600">
            {{ __('vehicle.modal.doc_note') }}
        </div>

        <div class="mt-4 flex justify-end gap-2">
            <button wire:click="dismissDocCheckModal" type="button"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('vehicle.modal.doc_cancel') }}</button>
            <button wire:click="confirmSaveWithDocMismatch" type="button"
                    class="rounded-lg bg-amber-600 px-4 py-2 text-sm font-medium text-white hover:bg-amber-700">
                {{ __('vehicle.modal.doc_save_anyway') }}
            </button>
        </div>
    </div>
</div>
@endif

{{-- 미래 날짜 확인 모달 (jin 2026-07-21) — 매입일/판매일이 오늘보다 미래일 때 --}}
@if($showFutureDateModal && ! empty($futureDates))
<div class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 p-3"
     wire:key="future-date-modal">
    <div class="card max-w-md mx-4 shadow-2xl max-h-[90vh] overflow-y-auto" @click.stop>
        <h3 class="text-base font-semibold text-gray-900">{{ __('vehicle.modal.future_date_title') }}</h3>
        <p class="mt-1 text-xs text-gray-500">{{ __('vehicle.modal.future_date_today', ['today' => now()->format('Y-m-d')]) }}</p>

        <div class="mt-3 space-y-1.5">
            @foreach($futureDates as $f)
            <div class="flex items-center justify-between rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm">
                <span class="font-semibold text-amber-800">{{ $f['label'] }}</span>
                <span class="font-mono text-amber-700">{{ $f['date'] }}</span>
            </div>
            @endforeach
        </div>

        <div class="mt-3 rounded-md bg-gray-50 border border-gray-200 p-2.5 text-[11px] text-gray-600">
            {{ __('vehicle.modal.future_date_note') }}
        </div>

        <div class="mt-4 flex justify-end gap-2">
            <button wire:click="dismissFutureDateModal" type="button"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('vehicle.modal.future_date_fix') }}</button>
            <button wire:click="confirmSaveWithFutureDates" type="button"
                    class="rounded-lg bg-amber-600 px-4 py-2 text-sm font-medium text-white hover:bg-amber-700">
                {{ __('vehicle.modal.future_date_confirm') }}
            </button>
        </div>
    </div>
</div>
@endif

{{-- 정산 락 개편 (jin 2026-07-24) — Ledger 잠금 해제 모달은 정산 화면(settlements/index 회계 재조정)으로 이동.
     차량 패널 발급 모달 제거. 딥링크로 온 토큰이 있으면 잠금 배너가 🔓 로 뜨고 그대로 편집됨. --}}

{{-- 2026-07-09 — 옛 G2 승인요청 모달 제거(ERP 죽은 락). 미수 매입 게이트(②)가 담당. --}}

{{-- UX #3 (2026-05-20) — 영업 저장 확인 모달.
     매입+판매 필수 항목 미리보기 → [확인] 시 save() 실행. 영업이 입력 누락 마지막 검증. --}}
@if($showSaveConfirmModal)
<div class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 p-3"
     wire:click.self="closeSaveConfirmModal"
     wire:key="save-confirm-modal">
    <div class="card max-w-2xl mx-4 shadow-2xl max-h-[90vh] overflow-y-auto" @click.stop>
        @php
            $tabLabel = in_array($activeTabForSave, ['purchase','sale','export','bl'], true)
                ? __('vehicle.panel.tab.'.$activeTabForSave)
                : __('vehicle.save.tab_default');
        @endphp
        <h3 class="text-base font-semibold text-gray-900">{{ __('vehicle.save.title', ['tab' => $tabLabel]) }}</h3>
        <p class="mt-1 text-xs text-gray-500">{{ __('vehicle.save.desc') }}</p>

        <div class="mt-4">
            {{-- 회의확장씬 (2026-05-22) — 4 탭별 미리보기 분기 --}}
            @if($activeTabForSave === 'purchase')
            <div class="rounded-lg border border-blue-200 bg-blue-50/40 p-3">
                <h4 class="mb-2 text-xs font-semibold text-blue-900">{{ __('vehicle.save.preview_purchase') }}</h4>
                <dl class="space-y-1 text-xs text-gray-700">
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.purchase_date') }}</dt><dd class="font-medium">{{ $purchase_date ?: __('vehicle.save.val_empty') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.purchase_from') }}</dt><dd class="font-medium">{{ $purchase_from ?: __('vehicle.save.val_empty') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.purchase_price') }}</dt><dd class="font-medium">{{ $purchase_price_str ? number_format((float) str_replace(',', '', $purchase_price_str)) : __('vehicle.save.val_empty') }} {{ __('vehicle.save.won') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.selling_fee') }}</dt><dd class="font-medium">{{ $selling_fee_str ? number_format((float) str_replace(',', '', $selling_fee_str)) : '0' }} {{ __('vehicle.save.won') }}</dd></div>
                    <hr class="border-blue-200 my-1">
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.bank') }}</dt><dd class="font-medium">{{ $purchase_seller_bank ?: __('vehicle.save.val_empty') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.holder') }}</dt><dd class="font-medium">{{ $purchase_seller_holder ?: __('vehicle.save.val_empty') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.account') }}</dt><dd class="font-mono font-medium">{{ $purchase_seller_account ?: __('vehicle.save.val_empty') }}</dd></div>
                    @if($purchase_fee_bank || $purchase_fee_holder || $purchase_fee_account)
                    <hr class="border-blue-200 my-1">
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.panel.sec.fee_account') }}</dt><dd></dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.bank') }}</dt><dd class="font-medium">{{ $purchase_fee_bank ?: __('vehicle.save.val_empty') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.holder') }}</dt><dd class="font-medium">{{ $purchase_fee_holder ?: __('vehicle.save.val_empty') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.account') }}</dt><dd class="font-mono font-medium">{{ $purchase_fee_account ?: __('vehicle.save.val_empty') }}</dd></div>
                    @endif
                </dl>
            </div>
            @elseif($activeTabForSave === 'sale')
            <div class="rounded-lg border border-purple-200 bg-purple-50/40 p-3">
                <h4 class="mb-2 text-xs font-semibold text-purple-900">{{ __('vehicle.save.preview_sale') }}</h4>
                <dl class="space-y-1 text-xs text-gray-700">
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.sale_date') }}</dt><dd class="font-medium">{{ $sale_date ?: __('vehicle.save.val_empty') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.currency') }}</dt><dd class="font-medium">{{ $currency }}</dd></div>
                    @if($currency !== 'KRW')
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.rate') }}</dt><dd class="font-medium">{{ $exchange_rate_str ?: __('vehicle.save.val_empty') }}</dd></div>
                    @endif
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.sale_price') }}</dt><dd class="font-medium">{{ $sale_price_str ? number_format((float) str_replace(',', '', $sale_price_str)) : __('vehicle.save.val_empty') }} {{ $currency }}</dd></div>
                    <hr class="border-purple-200 my-1">
                    <div class="flex justify-between">
                        <dt class="text-gray-500">{{ __('vehicle.save.f.buyer') }}</dt>
                        <dd class="font-medium">
                            @php $selectedBuyer = $this->buyers->firstWhere('id', (int) $buyer_id_str); @endphp
                            {{ $selectedBuyer?->name ?: __('vehicle.save.val_unselected') }}
                        </dd>
                    </div>
                    {{-- 컨사이니는 판매탭에서 제거됨(당사자 축소: 판매=바이어, 선적=컨사이니). 판매 프리뷰에서 제외. --}}
                </dl>
            </div>
            @elseif($activeTabForSave === 'export')
            {{-- 수출 탭(2026-10-20 합본) — 화면 순서 그대로: 당사자 → ① 반입 → ② 수출신고 → ③ 선적 → ④ 운항 → ⑤ 통관.
                 바이어는 화면과 같은 값(판매 바이어 — save 때 통관·B/L 바이어로 이어받는다). 구 미리보기는 저장 전 통관 바이어를 읽어
                 옛 차에서 「미선택」으로 보였다. --}}
            <div class="rounded-lg border border-amber-200 bg-amber-50/40 p-3">
                <h4 class="mb-2 text-xs font-semibold text-amber-900">{{ __('vehicle.save.preview_export') }}</h4>
                <dl class="space-y-1 text-xs text-gray-700">
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.buyer') }}</dt>
                        <dd class="font-medium">{{ $this->buyers->firstWhere('id', (int) ($buyer_id_str ?: 0))?->name ?: __('vehicle.save.val_unselected') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.consignee') }}</dt>
                        <dd class="font-medium">{{ ($this->consigneesForBl ?? collect())->firstWhere('id', (int) ($bl_consignee_id_str ?: 0))?->name ?: __('vehicle.save.val_unselected') }}</dd></div>
                    <hr class="border-amber-200 my-1">
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.loading') }}</dt><dd class="font-medium">{{ $bl_loading_location ?: __('vehicle.save.val_empty') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.forwarder') }}</dt>
                        <dd class="font-medium">{{ ($this->forwardingCompanies ?? collect())->firstWhere('id', (int) ($forwarding_company_id_str ?: 0))?->name ?: __('vehicle.save.val_unselected') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.decl_number') }}</dt><dd class="font-medium">{{ $export_declaration_number ?: __('vehicle.save.val_empty') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.decl_amount') }}</dt><dd class="font-medium">{{ ($export_declaration_amount_str ?? '') !== '' ? number_format((float) str_replace(',', '', $export_declaration_amount_str)).' '.$currency : __('vehicle.save.val_empty') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.decl_doc') }}</dt><dd class="font-medium">{{ $exportDeclarationDocFile || ($export_declaration_document_path && ! $clearExportDeclarationDoc) ? __('vehicle.save.val_attached') : __('vehicle.save.val_not_attached') }}</dd></div>
                    <hr class="border-amber-200 my-1">
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.ship_date') }}</dt><dd class="font-medium">{{ $shipping_date ?: __('vehicle.save.val_empty') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.vsl') }}</dt><dd class="font-medium">{{ $vessel_name ?: __('vehicle.save.val_empty') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.container') }}</dt><dd class="font-medium">{{ $container_number ?: __('vehicle.save.val_empty') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">ETA</dt><dd class="font-medium">{{ $eta_date ?: __('vehicle.save.val_empty') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.cleared_check') }}</dt><dd class="font-medium">{{ $is_export_cleared ? __('vehicle.save.val_checked') : __('vehicle.save.val_unchecked') }}</dd></div>
                </dl>
            </div>
            @elseif($activeTabForSave === 'bl')
            {{-- B/L 탭 칸만 (2026-10-20 수정 — 구 미리보기는 옛 「선적(B/L)」 탭 시절 칸(반입지·컨테이너·VSL·컨사이니)을 보여주고
                 정작 B/L 탭에서 넣는 발행일·종류·체크빌은 안 보였다). --}}
            <div class="rounded-lg border border-gray-200 bg-gray-50/60 p-3">
                <h4 class="mb-2 text-xs font-semibold text-gray-800">{{ __('vehicle.save.preview_bl') }}</h4>
                <dl class="space-y-1 text-xs text-gray-700">
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.bl_number') }}</dt><dd class="font-medium">{{ $bl_number ?: __('vehicle.save.val_empty') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.bl_issue_date') }}</dt><dd class="font-medium">{{ $bl_issue_date ?: __('vehicle.save.val_empty') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.bl_type') }}</dt><dd class="font-medium">{{ $bl_type !== '' ? __('shipping.bl.type.'.$bl_type) : __('vehicle.save.val_unselected') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.checkbill') }}</dt><dd class="font-medium">{{ $checkbillFile || ($checkbill_document_path && ! $clearCheckbill) ? __('vehicle.save.val_attached') : __('vehicle.save.val_not_attached') }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('vehicle.save.f.bl_doc') }}</dt><dd class="font-medium">{{ $blDocFile || ($bl_document_path && ! $clearBlDoc) ? __('vehicle.save.val_attached') : __('vehicle.save.val_not_attached') }}</dd></div>
                </dl>
            </div>
            @endif
        </div>

        <div class="mt-3 rounded border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] text-amber-800">
             {{ __('vehicle.save.note') }}
        </div>

        <div class="mt-5 flex justify-end gap-2">
            <button wire:click="closeSaveConfirmModal" type="button"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">
                {{ __('vehicle.save.back') }}
            </button>
            <button wire:click="confirmAndSave" wire:loading.attr="disabled" wire:target="confirmAndSave,save"
                    class="rounded-lg bg-violet-600 px-4 py-2 text-sm font-medium text-white hover:bg-violet-700">
                <span wire:loading.remove wire:target="confirmAndSave,save">{{ __('vehicle.save.confirm') }}</span>
                <span wire:loading wire:target="confirmAndSave,save">{{ __('vehicle.footer.saving') }}</span>
            </button>
        </div>
    </div>
</div>
@endif

{{-- 큐 19-C — 차량 간 자금 이체 요청 모달 (회의록 v5 §13).
     슬라이드 패널 stacking context 밖에 배치 (overlap 모달과 동일 패턴). --}}
@if($showTransferRequestModal)
@php $transferCtx = $this->transferContext; @endphp
<div class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 p-3"
     wire:click.self="closeTransferRequestModal"
     wire:key="transfer-request-modal">
    <div class="card max-w-md mx-4 shadow-2xl max-h-[90vh] overflow-y-auto" @click.stop>
        <h3 class="text-base font-semibold text-gray-900">{{ __('vehicle.modal.transfer_req_title') }}</h3>
        <p class="mt-1 text-xs text-gray-500">{{ __('vehicle.modal.transfer_req_desc') }}</p>

        <div class="mt-3 rounded-md bg-violet-50 border border-violet-200 p-2.5 text-xs text-violet-900 space-y-0.5">
            <div>{{ __('vehicle.transfer.received') }} <strong>{{ number_format($transferCtx['received']) }}</strong> {{ $currency ?: 'KRW' }}</div>
            <div>{{ __('vehicle.transfer.limit') }} <strong class="text-violet-700">{{ number_format($transferCtx['limit']) }}</strong> {{ $currency ?: 'KRW' }} {{ __('vehicle.transfer.limit_note') }}</div>
        </div>

        <div class="mt-3 space-y-2">
            <div>
                <label class="label-base">{{ __('vehicle.tooltip.transfer_target') }} <span class="text-red-500">*</span></label>
                <select wire:model="transferTargetVehicleId" class="input-base">
                    <option value="">{{ __('vehicle.panel.select_placeholder') }}</option>
                    @foreach($transferCtx['candidates'] as $cand)
                    <option value="{{ $cand->id }}">{{ $cand->vehicle_number }} ({{ __('vehicle.modal.sell_price_label') }} {{ number_format($cand->sale_price) }})</option>
                    @endforeach
                </select>
                @error('transferTargetVehicleId')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="label-base">{{ __('vehicle.modal.transfer_amount_label') }} <span class="text-red-500">*</span></label>
                <input wire:model="transferAmountStr" type="text" class="input-base"
                       placeholder="{{ __('vehicle.modal.transfer_amount_ph', ['max' => number_format($transferCtx['limit']), 'currency' => $currency ?: 'KRW']) }}" />
                @error('transferAmountStr')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="label-base">{{ __('vehicle.modal.overlap_reason_label') }} <span class="text-red-500">*</span></label>
                <textarea wire:model="transferReason" rows="3" class="input-base"
                          placeholder="{{ __('vehicle.modal.transfer_reason_ph') }}"></textarea>
                @error('transferReason')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="label-base">{{ __('vehicle.modal.memo_optional') }} <span class="text-[10px] text-gray-400">{{ __('vehicle.modal.optional') }}</span></label>
                <input wire:model="transferNotes" type="text" class="input-base" placeholder="{{ __('vehicle.modal.transfer_notes_ph') }}" />
            </div>
        </div>

        <div class="mt-5 flex justify-end gap-2">
            <button type="button" wire:click="closeTransferRequestModal"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('vehicle.modal.cancel') }}</button>
            <button type="button" wire:click="submitTransferRequest"
                    wire:loading.attr="disabled"
                    class="rounded-lg bg-violet-600 px-4 py-2 text-sm font-medium text-white hover:bg-violet-700 disabled:opacity-50">
                {{ __('vehicle.modal.overlap_send') }}
            </button>
        </div>
    </div>
</div>
@endif

{{-- 큐 19-E — 이체 취소(void) 요청 모달. --}}
@if($showTransferVoidModal && $voidTransferId)
@php
    $voidTarget = \App\Models\InterVehicleTransfer::with('sourceVehicle:id,vehicle_number', 'targetVehicle:id,vehicle_number')->find($voidTransferId);
@endphp
<div class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 p-3"
     wire:click.self="closeTransferVoidModal"
     wire:key="transfer-void-modal">
    <div class="card max-w-md mx-4 shadow-2xl max-h-[90vh] overflow-y-auto" @click.stop>
        <h3 class="text-base font-semibold text-red-700">{{ __('vehicle.modal.void_title') }}</h3>
        <p class="mt-1 text-xs text-gray-500">{{ __('vehicle.modal.void_desc') }}</p>

        @if($voidTarget)
        <div class="mt-3 rounded-md bg-red-50 border border-red-200 p-2.5 text-xs text-red-900 space-y-0.5">
            <div>{{ __('vehicle.modal.source') }} <span class="font-mono">{{ $voidTarget->sourceVehicle?->vehicle_number ?? '#'.$voidTarget->source_vehicle_id }}</span>
                 → {{ __('vehicle.modal.target') }} <span class="font-mono">{{ $voidTarget->targetVehicle?->vehicle_number ?? '#'.$voidTarget->target_vehicle_id }}</span></div>
            <div>{{ __('vehicle.modal.amount') }} <strong>{{ number_format((float)$voidTarget->amount) }}</strong> {{ $voidTarget->currency }}</div>
        </div>
        @endif

        <div class="mt-3">
            <label class="label-base">{{ __('vehicle.modal.void_reason_label') }} <span class="text-red-500">*</span></label>
            <textarea wire:model="voidReason" rows="3" class="input-base"
                      placeholder="{{ __('vehicle.modal.void_reason_ph') }}"></textarea>
            @error('voidReason')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
        </div>

        <div class="mt-5 flex justify-end gap-2">
            <button type="button" wire:click="closeTransferVoidModal"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('vehicle.modal.cancel') }}</button>
            <button type="button" wire:click="submitTransferVoidRequest"
                    wire:loading.attr="disabled"
                    class="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700 disabled:opacity-50">
                {{ __('vehicle.modal.void_send') }}
            </button>
        </div>
    </div>
</div>
@endif

{{-- board 요청 거절 모달 (jin 2026-10-12) — 섬 안(패널 액션이 연다, §8 #109). 사유 필수. --}}
@if($showBoardRejectModal && $boardRejectId)
@php
    $rejectTarget = \App\Models\BoardRequest::find($boardRejectId);
    $rejectMeta = $rejectTarget ? \App\Models\BoardRequest::meta($rejectTarget->type) : [];
@endphp
<div class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 p-3"
     wire:click.self="closeBoardRejectModal"
     wire:key="board-reject-modal">
    <div class="card max-w-md mx-4 shadow-2xl max-h-[90vh] overflow-y-auto" @click.stop>
        <h3 class="text-base font-semibold text-red-700">{{ __('vehicle.board_reject_title') }}</h3>
        <p class="mt-1 text-xs text-gray-500">{{ __('vehicle.board_reject_desc') }}</p>

        @if($rejectTarget)
        <div class="mt-3 rounded-md border border-red-200 bg-red-50 p-2.5 text-xs text-red-900 space-y-0.5">
            <div><span class="font-bold">{{ isset($rejectMeta['badge']) ? __($rejectMeta['badge']) : $rejectTarget->type }}</span>
                @if($rejectTarget->amount_krw !== null) <span class="font-bold tabular-nums">{{ number_format($rejectTarget->amount_krw) }}{{ __('vehicle.board_amount_unit') }}</span>@endif</div>
            <div>{{ __('vehicle.board_requested_by', ['email' => $rejectTarget->requested_by_email, 'date' => $rejectTarget->requested_at?->format('m-d')]) }}</div>
        </div>
        @endif

        <div class="mt-3">
            <label class="label-base">{{ __('vehicle.board_reject_reason_label') }} <span class="text-red-500">*</span></label>
            <textarea wire:model="boardRejectReason" rows="3" maxlength="{{ \App\Models\BoardRequest::REJECT_REASON_MAX }}" class="input-base"
                      placeholder="{{ __('vehicle.board_reject_reason_ph') }}"></textarea>
            @error('boardRejectReason')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
        </div>

        <div class="mt-5 flex justify-end gap-2">
            <button type="button" wire:click="closeBoardRejectModal"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('vehicle.modal.cancel') }}</button>
            <button type="button" wire:click="submitBoardReject"
                    wire:loading.attr="disabled"
                    class="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700 disabled:opacity-50">
                {{ __('vehicle.board_reject_send') }}
            </button>
        </div>
    </div>
</div>
@endif

{{-- 작업2 (2026-05-27) — 차량 등록/수정 중 바이어·컨사이니 인라인 quick-add.
     패널 안 닫고 즉석 등록 → 자동 선택. 슬라이드 패널 stacking context 밖(z-100)에 배치. --}}
@if($bulkDocOpen)
{{-- 서류 일괄 업로드 모달 (jin 2026-09-04) — 대상 = 체크박스 누적 선택.
     공유형은 **파일 1개**가 대상 각각에 저장된다(차량마다 다른 경로). --}}
@php
    $bdPrev = $this->bulkDocPreview;
    $bdTypes = \App\Services\BulkVehicleDocumentService::allowedFor(auth()->user());
    $bdMixed = \App\Services\BulkVehicleDocumentService::distinctGroupCount($bdPrev['breakdown']) > 1;
    $bdHasFile = collect($bdPrev['targets'])->where('has_file', true)->count();
    $bdCfg = $bulkDocType !== '' && isset(\App\Services\BulkVehicleDocumentService::DOCUMENTS[$bulkDocType])
        ? \App\Services\BulkVehicleDocumentService::DOCUMENTS[$bulkDocType] : null;
    $bdIndividual = $bdCfg && $bdCfg['mode'] === \App\Services\BulkVehicleDocumentService::MODE_INDIVIDUAL;
    $bdMax = \App\Services\BulkVehicleDocumentService::INDIVIDUAL_MAX;
    $bdOver = $bdIndividual && count($bdPrev['targets']) > $bdMax;
    $bdPicked = $bdIndividual ? collect($bulkDocFiles)->filter()->count() : 0;
    $bdBlocked = collect($bdPrev['targets'])->whereNotNull('blocked')->count();
    // 🚨 B/L 은 붙는 순간 거래완료 → 출고일 자동생성 → 재고 이탈까지 연쇄한다. 미리 말한다.
    $bdCompletes = ($bdCfg['completes_deal'] ?? false)
        ? collect($bdPrev['targets'])->whereNull('blocked')->where('has_file', false)->count()
            + ($bulkDocIncludeOutside ? collect($bdPrev['outside'])->whereNull('blocked')->where('has_file', false)->count() : 0)
        : 0;
    $bdCount = $bdIndividual
        ? count($bdPrev['targets'])
        : count($bdPrev['targets']) + ($bulkDocIncludeOutside ? count($bdPrev['outside']) : 0);
    // ✅ 짝 체크박스가 있는 서류(말소증·수출신고서) — 지금 꺼진 대상 수. 켜진 차는 덮어도 무영향이라 안 센다.
    $bdFlag = $bdCfg['flag'] ?? null;
    $bdFlagOff = $bdFlag
        ? collect($bdPrev['targets'])->where('flag_off', true)->count()
            + ((! $bdIndividual && $bulkDocIncludeOutside) ? collect($bdPrev['outside'])->where('flag_off', true)->count() : 0)
        : 0;
    // 체크빌 — 수출신고서가 없어 체크는 안 켜지는 차(파일은 올라간다). 통관 체크 일괄과 같은 규칙.
    $bdFlagBlocked = $bdFlag ? collect($bdPrev['targets'])->where('flag_blocked', true)->count() : 0;
@endphp
<div class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 p-3" wire:key="bulk-doc-modal">
    <div class="card mx-4 w-full max-w-lg shadow-2xl max-h-[90vh] overflow-y-auto">
        <h3 class="text-base font-semibold text-gray-900">{{ __('vehicle.bulk_doc.title') }}</h3>

        {{-- 서류 종류 — 모달 전체에 1종. 행별로 다르게 고르지 않는다(오조작 방지). --}}
        <label class="mt-3 block text-xs font-medium text-gray-600">{{ __('vehicle.bulk_doc.type') }}</label>
        <select wire:model.live="bulkDocType" class="input-base mt-1 w-full">
            @foreach($bdTypes as $t)
                <option value="{{ $t }}">{{ __('vehicle.bulk_doc.type_'.$t) }}</option>
            @endforeach
        </select>

        <p class="mt-3 text-xs font-medium text-primary-text">
            {{ __('vehicle.bulk_doc.target', ['count' => number_format($bdCount)]) }}
        </p>
        @if($bdCompletes > 0)
            <p class="mt-1 rounded border border-violet-200 bg-violet-50 px-2 py-1 text-[11px] font-semibold text-violet-700">
                {{ __('vehicle.bulk_doc.completes_deal', ['count' => $bdCompletes]) }}
            </p>
        @endif
        @if($bdBlocked > 0)
            <p class="mt-1 text-[11px] text-red-600">{{ __('vehicle.bulk_doc.blocked_count', ['count' => $bdBlocked]) }}</p>
        @endif

        @if($bdIndividual)
            {{-- 개별형(말소증) — 차량 1대 = 1장이라 **행마다** 파일을 받는다.
                 드롭존이 행마다 하나씩이라 업로드 게이지도 행별로 뜬다(file-drop 이 존별 스코프). --}}
            @if($bdOver)
                <p class="mt-2 rounded border border-red-200 bg-red-50 p-2 text-xs text-red-700">
                    {{ __('vehicle.bulk_doc.over_max', ['count' => count($bdPrev['targets']), 'max' => $bdMax]) }}
                </p>
            @else
                <p class="mt-2 text-[11px] text-gray-500">{{ __('vehicle.bulk_doc.picked', ['count' => $bdPicked]) }}</p>
                <div class="mt-1 max-h-64 space-y-1.5 overflow-y-auto rounded border border-gray-200 bg-gray-50 p-2">
                    @forelse($bdPrev['targets'] as $t)
                        <div wire:key="bdrow-{{ $t['id'] }}" class="rounded bg-white p-1.5">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-medium {{ $t['has_file'] ? 'text-gray-400 line-through' : 'text-gray-800' }}">{{ $t['number'] }}</span>
                                @if($t['has_file'] && ! $bulkDocReplace)
                                    <span class="text-[10px] text-gray-400">{{ __('vehicle.bulk_doc.row_has_file') }}</span>
                                @elseif(($bulkDocFiles[$t['id']] ?? null))
                                    <span class="max-w-[55%] truncate text-[10px] text-primary-text" title="{{ $bulkDocFiles[$t['id']]->getClientOriginalName() }}">📄 {{ $bulkDocFiles[$t['id']]->getClientOriginalName() }}</span>
                                @endif
                            </div>
                            @if(! $t['has_file'] || $bulkDocReplace)
                                <div class="mt-1">
                                    <x-erp.file-drop :model="'bulkDocFiles.'.$t['id']"
                                        accept=".jpg,.jpeg,.png,.gif,.webp,.bmp,.pdf,.xlsx,.xls,.csv,.docx,.doc,.hwp,.hwpx,.pptx,.ppt,.txt,.zip" />
                                </div>
                            @endif
                        </div>
                    @empty
                        <span class="text-xs text-gray-400">{{ __('vehicle.bulk_doc.no_target') }}</span>
                    @endforelse
                </div>
            @endif
        @else
            {{-- 대상 차량 — 이미 파일이 있는 차는 회색(교체 체크를 켜야 덮인다). --}}
            <div class="mt-2 max-h-28 overflow-y-auto rounded border border-gray-200 bg-gray-50 p-2">
                @forelse($bdPrev['targets'] as $t)
                    <span title="{{ $t['blocked'] ? __('vehicle.bulk_doc.blocked_'.$t['blocked']) : '' }}"
                          class="mr-1 inline-block rounded px-1.5 py-0.5 text-[11px] {{ $t['blocked'] ? 'bg-red-100 text-red-500 line-through' : ($t['has_file'] ? 'bg-gray-200 text-gray-400 line-through' : 'bg-white text-gray-700') }}">{{ $t['number'] }}</span>
                @empty
                    <span class="text-xs text-gray-400">{{ __('vehicle.bulk_doc.no_target') }}</span>
                @endforelse
            </div>
        @endif

        @if($bdPrev['no_scope'] !== [])
            <p class="mt-1 text-[11px] text-gray-500">{{ __('vehicle.bulk_doc.no_scope', ['count' => count($bdPrev['no_scope'])]) }}</p>
        @endif

        {{-- 🚦 섞임 — 번호가 2종 이상이면 사람이 명시로 확인해야 진행한다.
             면장은 신고번호마다 다르다 — 한 장을 여러 번호에 붙이면 틀린 세관 서류가 나간다. --}}
        @if($bdMixed)
            <div class="mt-3 rounded border border-red-200 bg-red-50 p-2">
                <p class="text-xs font-semibold text-red-700">{{ __('vehicle.bulk_doc.mixed_title') }}</p>
                <div class="mt-1 max-h-24 overflow-y-auto text-[11px] text-red-700">
                    @foreach($bdPrev['breakdown'] as $g => $c)
                        <div>{{ $g !== '' ? $g : __('vehicle.bulk_doc.no_number') }} — {{ $c }}{{ __('vehicle.bulk_doc.unit') }}</div>
                    @endforeach
                </div>
                <label class="mt-2 flex items-center gap-1.5 text-[11px] font-medium text-red-700">
                    <input type="checkbox" wire:model.live="bulkDocMixedAck" class="rounded border-red-300">
                    {{ __('vehicle.bulk_doc.mixed_ack') }}
                </label>
            </div>
        @endif

        {{-- 🚦 빠짐 — 같은 번호인데 선택 밖인 차. 묶음이 반쪽으로 남지 않게 기본으로 포함한다. --}}
        @if($bdPrev['outside'] !== [])
            <div class="mt-3 rounded border border-amber-200 bg-amber-50 p-2">
                <label class="flex items-center gap-1.5 text-[11px] font-medium text-amber-800">
                    <input type="checkbox" wire:model.live="bulkDocIncludeOutside" class="rounded border-amber-300">
                    {{ __('vehicle.bulk_doc.outside', ['count' => count($bdPrev['outside'])]) }}
                </label>
                <div class="mt-1 max-h-20 overflow-y-auto text-[11px] text-amber-800">
                    @foreach($bdPrev['outside'] as $o)
                        <span class="mr-1 inline-block">{{ $o['number'] }}</span>
                    @endforeach
                </div>
            </div>
        @endif

        @if($bdHasFile > 0)
            <label class="mt-3 flex items-center gap-1.5 text-xs font-medium text-gray-700">
                <input type="checkbox" wire:model.live="bulkDocReplace" class="rounded border-gray-300">
                {{ __('vehicle.bulk_doc.replace', ['count' => $bdHasFile]) }}
            </label>
        @endif
        {{-- ✅ 짝 체크박스도 함께 켬 (jin 2026-10-15) — 파일만 올리면 말소완료·통관중 단계로 못 가고 말소 재촉 알림톡이 계속 나간다 --}}
        @if($bdFlag)
            <label class="mt-3 flex items-start gap-1.5 text-xs font-medium text-gray-700" data-bulk-doc-flag>
                <input type="checkbox" wire:model.live="bulkDocSetFlag" class="mt-0.5 rounded border-gray-300">
                <span>{{ __('vehicle.bulk_doc.set_flag_'.$bulkDocType, ['count' => $bdFlagOff]) }}
                    <span class="mt-0.5 block text-[10px] font-normal text-gray-500">{{ __('vehicle.bulk_doc.set_flag_hint_'.$bulkDocType) }}</span>
                    @if($bulkDocSetFlag && $bdFlagBlocked > 0)
                        <span class="mt-0.5 block text-[10px] font-normal text-red-600" data-bulk-doc-flag-blocked>{{ __('vehicle.bulk_doc.set_flag_blocked', ['count' => $bdFlagBlocked]) }}</span>
                    @endif
                </span>
            </label>
        @endif

        @unless($bdIndividual)
        <label class="mt-3 block text-xs font-medium text-gray-600">{{ __('vehicle.bulk_doc.file') }}</label>
        <div class="mt-1">
            <x-erp.file-drop model="bulkDocFile" accept=".jpg,.jpeg,.png,.gif,.webp,.bmp,.pdf,.xlsx,.xls,.csv,.docx,.doc,.hwp,.hwpx,.pptx,.ppt,.txt,.zip">
                @if($bulkDocFile)
                    <p class="mt-1 break-all text-xs text-gray-700">📄 {{ $bulkDocFile->getClientOriginalName() }}</p>
                @endif
            </x-erp.file-drop>
        </div>
        @error('bulkDocFile')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
        {{-- 📄 필증 대조 (jin 2026-11-24) — 저장 전. 다름·필증에 없음이 있으면 노란/빨간 상자, 전부 맞으면 초록. --}}
        @if($bulkDeclCheck !== [])
            @php
                $bc = $bulkDeclCheck['counts'];
                $bcBox = $bc['other_vehicle'] > 0 ? 'border-red-200 bg-red-50 text-red-700'
                    : ($bc['mismatch'] > 0 ? 'border-amber-200 bg-amber-50 text-amber-800' : 'border-emerald-200 bg-emerald-50 text-emerald-700');
            @endphp
            <div class="mt-2 max-h-48 overflow-y-auto rounded border px-3 py-2 text-xs {{ $bcBox }}" data-bulk-decl-check>
                <p class="font-semibold">📄 {{ __('vehicle.decl_check.bulk_title', ['number' => $bulkDeclCheck['number']]) }}</p>
                <p class="mt-0.5">{{ __('vehicle.decl_check.bulk_summary', ['match' => $bc['match'], 'mismatch' => $bc['mismatch'], 'other' => $bc['other_vehicle'], 'unknown' => $bc['amount_unknown']]) }}</p>
                {{-- ✏️ 안 맞는 차는 여기서 고치거나 뺀다(jin 2026-11-24) — 일치한 차에만 파일이 붙는다. --}}
                @foreach($bulkDeclCheck['rows'] as $r)
                    <div class="mt-1 flex flex-wrap items-center gap-2" data-bulk-decl-row="{{ $r['status'] }}">
                        <span>{{ match ($r['status']) {
                            'other_vehicle' => '⛔ '.__('vehicle.decl_check.bulk_row_other', ['number' => $r['number']]),
                            'mismatch' => '⚠ '.__('vehicle.decl_check.bulk_row_mismatch', ['number' => $r['number'], 'erp' => number_format((float) $r['erp'], 2), 'pdf' => number_format((float) $r['pdf'], 2)]),
                            default => '… '.$r['number'].' — '.__('vehicle.decl_check.unknown.'.($r['reason'] ?? 'no_amount'), ['pdf' => number_format((float) $r['pdf'], 2), 'currency' => $r['currency'] ?? '', 'erp_currency' => '']),
                        } }}</span>
                        @if($r['status'] === 'mismatch')
                            @if($bulkDeclCheck['can_fix_amount'] ?? false)
                                <button type="button" wire:click="fixBulkDeclAmount({{ $r['id'] }})" wire:loading.attr="disabled"
                                        class="rounded border border-amber-200 bg-white px-2 py-0.5 font-semibold hover:bg-amber-50">{{ __('vehicle.decl_check.fix_btn') }}</button>
                            @else
                                <span class="text-[11px] opacity-80">{{ __('vehicle.decl_check.fix_no_permission') }}</span>
                            @endif
                        @endif
                        <button type="button" wire:click="excludeFromBulkDoc({{ $r['id'] }})"
                                class="rounded border border-gray-200 bg-white px-2 py-0.5 text-gray-600 hover:bg-gray-50">{{ __('vehicle.decl_check.exclude_btn') }}</button>
                    </div>
                @endforeach
                <p class="mt-1 text-[11px] opacity-80">{{ __('vehicle.decl_check.bulk_fill_note') }}</p>
            </div>
        @endif
        {{-- 🚢 B/L 번호 확인 (jin 2026-11-30) — 저장 전. 번호는 「B/L 에 이 차가 있고 번호 칸이 빈 차」에만 들어간다. --}}
        @if($bulkBlCheck !== [])
            @php
                $bb = $bulkBlCheck['counts'];
                $bbBox = $bb['other_vehicle'] > 0 ? 'border-red-200 bg-red-50 text-red-700'
                    : (($bb['different'] + $bb['no_vin']) > 0 || $bulkBlCheck['number'] === null ? 'border-amber-200 bg-amber-50 text-amber-800' : 'border-emerald-200 bg-emerald-50 text-emerald-700');
            @endphp
            <div class="mt-2 max-h-48 overflow-y-auto rounded border px-3 py-2 text-xs {{ $bbBox }}" data-bulk-bl-check>
                @if($bulkBlCheck['number'] === null)
                    <p class="font-semibold">🚢 {{ __('vehicle.bl_check.bulk_many', ['numbers' => implode(', ', $bulkBlCheck['numbers'])]) }}</p>
                @else
                    <p class="font-semibold">🚢 {{ __('vehicle.bl_check.bulk_title', ['number' => $bulkBlCheck['number']]) }}</p>
                    <p class="mt-0.5">{{ __('vehicle.bl_check.bulk_summary', ['fill' => $bb['fill'], 'same' => $bb['same'], 'other' => $bb['other_vehicle'], 'different' => $bb['different'], 'no_vin' => $bb['no_vin']]) }}</p>
                @endif
                @foreach($bulkBlCheck['rows'] as $r)
                    <div class="mt-1 flex flex-wrap items-center gap-2" data-bulk-bl-row="{{ $r['status'] }}">
                        <span>{{ ($r['status'] === 'other_vehicle' ? '⛔ ' : '⚠ ').__('vehicle.bl_check.bulk_row.'.$r['status'], ['number' => $r['number'], 'have' => $r['have']]) }}</span>
                        <button type="button" wire:click="excludeFromBulkDoc({{ $r['id'] }})"
                                class="rounded border border-gray-200 bg-white px-2 py-0.5 text-gray-600 hover:bg-gray-50">{{ __('vehicle.decl_check.exclude_btn') }}</button>
                    </div>
                @endforeach
                <p class="mt-1 text-[11px] opacity-80">{{ __('vehicle.bl_check.bulk_note') }}</p>
            </div>
        @endif
        @endunless
        @error('bulkDocFiles.*')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror

        <label class="mt-3 block text-xs font-medium text-gray-600">{{ __('vehicle.bulk_doc.reason') }}</label>
        <input wire:model="bulkDocReason" type="text" class="input-base mt-1 w-full"
               placeholder="{{ __('vehicle.bulk_doc.reason_ph') }}" />

        <div class="mt-4 flex justify-end gap-2">
            <button type="button" wire:click="closeBulkDoc" class="rounded border border-gray-300 px-3 py-1.5 text-sm text-gray-600 hover:bg-gray-50">
                {{ __('common.cancel') }}
            </button>
            <button type="button" wire:click="applyBulkDoc" wire:loading.attr="disabled" wire:target="applyBulkDoc,bulkDocFile"
                    @disabled($bdCount === 0 || $bdOver || ($bdIndividual && $bdPicked === 0) || (! $bdIndividual && $bdMixed && ! $bulkDocMixedAck))
                    class="btn-primary disabled:opacity-50">
                <span wire:loading.remove wire:target="applyBulkDoc">{{ __('vehicle.bulk_doc.apply') }}</span>
                <span wire:loading wire:target="applyBulkDoc">{{ __('vehicle.panel.uploading') }}</span>
            </button>
        </div>
    </div>
</div>
@endif

@if($bulkClearOpen)
{{-- 통관 체크 일괄 모달 (jin 2026-11-16 A안) — 대상 = 체크박스 누적 선택.
     수출신고서 없는 차는 제외 · 체크빌 없는 차는 경고만 · 이미 체크된 차는 그대로. --}}
@php
    $bcPrev = $this->bulkClearPreview;
    $bcNoCb = collect($bcPrev['targets'])->where('no_checkbill', true);
@endphp
<div class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 p-3" wire:key="bulk-clear-modal">
    <div class="card mx-4 w-full max-w-lg shadow-2xl max-h-[90vh] overflow-y-auto">
        <h3 class="text-base font-semibold text-gray-900">{{ __('vehicle.bulk_clear.title') }}</h3>
        <p class="mt-1 text-[11px] text-gray-500">{{ __('vehicle.bulk_clear.hint') }}</p>

        <p class="mt-3 text-xs font-medium text-primary-text" data-bulk-clear-target>
            {{ __('vehicle.bulk_clear.target', ['count' => count($bcPrev['targets'])]) }}
        </p>
        <div class="mt-2 max-h-28 overflow-y-auto rounded border border-gray-200 bg-gray-50 p-2">
            @forelse($bcPrev['targets'] as $t)
                <span class="mr-1 inline-block rounded px-1.5 py-0.5 text-[11px] {{ $t['no_checkbill'] ? 'bg-amber-100 text-amber-800' : 'bg-white text-gray-700' }}">{{ $t['number'] }}</span>
            @empty
                <span class="text-xs text-gray-400">{{ __('vehicle.bulk_clear.no_target') }}</span>
            @endforelse
        </div>

        @if($bcNoCb->isNotEmpty())
            <p class="mt-2 rounded border border-amber-200 bg-amber-50 px-2 py-1 text-[11px] font-medium text-amber-800" data-bulk-clear-no-checkbill>
                {{ __('vehicle.bulk_clear.no_checkbill', ['count' => $bcNoCb->count()]) }}
            </p>
        @endif
        @if($bcPrev['no_doc'] !== [])
            <p class="mt-2 text-[11px] text-red-600" data-bulk-clear-no-doc>
                {{ __('vehicle.bulk_clear.no_doc', ['count' => count($bcPrev['no_doc'])]) }}: {{ implode(', ', $bcPrev['no_doc']) }}
            </p>
        @endif
        @if($bcPrev['already'] !== [])
            <p class="mt-1 text-[11px] text-gray-500">{{ __('vehicle.bulk_clear.already', ['count' => count($bcPrev['already'])]) }}</p>
        @endif
        @if($bcPrev['no_scope'] !== [])
            <p class="mt-1 text-[11px] text-gray-500">{{ __('vehicle.bulk_doc.no_scope', ['count' => count($bcPrev['no_scope'])]) }}</p>
        @endif

        <label class="mt-3 block text-xs font-medium text-gray-600">{{ __('vehicle.bulk_doc.reason') }}</label>
        <input wire:model="bulkClearReason" type="text" class="input-base mt-1 w-full"
               placeholder="{{ __('vehicle.bulk_clear.reason_default') }}" />

        <div class="mt-4 flex justify-end gap-2">
            <button type="button" wire:click="closeBulkClear" class="rounded border border-gray-300 px-3 py-1.5 text-sm text-gray-600 hover:bg-gray-50">
                {{ __('common.cancel') }}
            </button>
            <button type="button" wire:click="applyBulkClear" wire:loading.attr="disabled" wire:target="applyBulkClear"
                    @disabled($bcPrev['targets'] === [])
                    class="btn-primary disabled:opacity-50">
                {{ __('vehicle.bulk_clear.apply', ['count' => count($bcPrev['targets'])]) }}
            </button>
        </div>
    </div>
</div>
@endif

@if($bulkNumOpen)
{{-- 수출신고번호·컨테이너번호 일괄 기입 모달 (jin 2026-09-08) — 대상 = 체크박스 누적 선택.
     선적요청 묶음 폼과 같은 규칙: **빈 칸은 안 건드림**(한쪽만 채워도 됨), 값을 비울 수는 없음.
     ⚠️ live 바인딩 없음 — 값을 치는 동안 목록을 다시 조회하지 않는다. --}}
@php
    $bnPrev = $this->bulkNumPreview;
    $bnConflict = $this->bulkNumberConflicts();
    $bnLabels = [
        'export_declaration_number' => __('vehicle.bulk_num.decl'),
        'container_number' => __('vehicle.bulk_num.container'),
        'bl_number' => __('vehicle.bulk_num.bl'),
    ];
@endphp
<div class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 p-3" wire:key="bulk-num-modal">
    <div class="card mx-4 w-full max-w-lg shadow-2xl max-h-[90vh] overflow-y-auto">
        <h3 class="text-base font-semibold text-gray-900">{{ __('vehicle.bulk_num.title') }}</h3>
        <p class="mt-1 text-xs font-medium text-primary-text">
            {{ __('vehicle.bulk_num.target', ['count' => number_format($bnPrev['count'])]) }}
        </p>
        @if($bnPrev['no_scope'] > 0)
            <p class="mt-1 text-[11px] text-gray-500">{{ __('vehicle.bulk_num.no_scope', ['count' => $bnPrev['no_scope']]) }}</p>
        @endif
        <p class="mt-1 text-[11px] text-gray-500">{{ __('vehicle.bulk_num.keep_hint') }}</p>

        <label class="mt-3 block text-xs font-medium text-gray-600">{{ __('vehicle.bulk_num.decl') }}</label>
        <input wire:model="bulkNumDecl" type="text" class="input-base mt-1 w-full"
               placeholder="{{ __('vehicle.bulk_num.decl_ph') }}" />

        <label class="mt-3 block text-xs font-medium text-gray-600">{{ __('vehicle.bulk_num.container') }}</label>
        <input wire:model="bulkNumContainer" type="text" class="input-base mt-1 w-full"
               placeholder="{{ __('vehicle.bulk_num.container_ph') }}" />

        {{-- B/L 번호 (jin 2026-09-17) — 선적요청 묶음에만 있던 칸. 🚫 B/L **파일**은 여기서 못 올린다
             (G1 100% 완납 게이트가 걸린 자리라 차량별로만 — 선적요청 묶음 폼도 같은 이유로 제외). --}}
        <label class="mt-3 block text-xs font-medium text-gray-600">{{ __('vehicle.bulk_num.bl') }}</label>
        <input wire:model="bulkNumBl" type="text" class="input-base mt-1 w-full"
               placeholder="{{ __('vehicle.bulk_num.bl_ph') }}" />

        {{-- 🚦 현재 값이 여러 종류 — 채우면 하나로 덮인다. 선박명 일괄과 같은 규칙(빈 값은 「다름」으로 안 셈).
             ⚠️ 칸을 채우기 전에도 보여준다(live 바인딩을 안 쓰므로). 실제 차단은 **채운 칸이 섞였을 때만**. --}}
        @foreach($bnLabels as $bnCol => $bnLabel)
            @php $bnDist = \App\Services\BulkVehicleShippingDateService::distinctCount($bnPrev[$bnCol] ?? []); @endphp
            @if($bnDist > 1)
                <div class="mt-3 rounded border border-amber-200 bg-amber-50 p-2">
                    <p class="text-xs font-semibold text-amber-800">
                        {{ __('vehicle.bulk_num.mixed_title', ['field' => $bnLabel, 'kinds' => $bnDist]) }}
                    </p>
                    <div class="mt-1 max-h-24 overflow-y-auto text-[11px] text-amber-800">
                        @foreach($bnPrev[$bnCol] as $bnVal => $bnCnt)
                            <div>{{ $bnVal !== '' ? $bnVal : __('vehicle.bulk_num.no_number') }} — {{ $bnCnt }}{{ __('vehicle.bulk_num.unit') }}</div>
                        @endforeach
                    </div>
                </div>
            @endif
        @endforeach
        @if($bnConflict !== [])
            <label class="mt-2 flex items-center gap-1.5 text-[11px] font-medium text-red-700">
                <input type="checkbox" wire:model="bulkNumAck" class="rounded border-red-300">
                {{ __('vehicle.bulk_num.mixed_ack') }}
            </label>
        @endif

        <label class="mt-3 block text-xs font-medium text-gray-600">{{ __('vehicle.bulk_num.reason') }}</label>
        <input wire:model="bulkNumReason" type="text" class="input-base mt-1 w-full"
               placeholder="{{ __('vehicle.bulk_num.reason_ph') }}" />

        <div class="mt-4 flex justify-end gap-2">
            <button type="button" wire:click="closeBulkNumber"
                    class="rounded border border-gray-300 px-3 py-1.5 text-sm text-gray-600 hover:bg-gray-50">
                {{ __('common.cancel') }}
            </button>
            <button type="button" wire:click="applyBulkNumber" wire:loading.attr="disabled" wire:target="applyBulkNumber"
                    @disabled($bnPrev['count'] === 0)
                    class="btn-primary disabled:opacity-50">
                {{ __('vehicle.bulk_num.apply') }}
            </button>
        </div>
    </div>
</div>
@endif

@if($bulkDateOpen)
{{-- 선적일·ETA 일괄 지정 확인 모달 (jin 2026-07-28) — 대상 건수를 보여주고 1단계 확인 후 적용. --}}
<div class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 p-3" wire:key="bulk-date-modal">
    <div class="card w-full max-w-md mx-4 shadow-2xl max-h-[90vh] overflow-y-auto">
        <h3 class="text-base font-semibold text-gray-900">{{ __('vehicle.bulk_date.title') }}</h3>
        <p class="mt-1 text-xs font-medium text-primary-text">
            {{ __($bulkDateScope === 'selected' ? 'vehicle.bulk_date.target_selected' : 'vehicle.bulk_date.target', ['count' => number_format($this->bulkDateTargetCount)]) }}
        </p>

        @if($bulkVesselConflict !== [])
            {{-- 🚢 선박명 충돌 경고 (jin 2026-08-12) — 무엇이 무엇으로 덮이는지 보여주고 한 번 더 확인받는다.
                 여기서 [그래도 덮기] 를 누르면 conflict 를 비운 채 같은 액션을 다시 타 그대로 적용된다. --}}
            <div class="mt-4 rounded-md border border-amber-200 bg-amber-50 p-3">
                <p class="text-sm font-semibold text-amber-800">{{ __('vehicle.bulk_date.vsl_conflict') }}</p>
                <ul class="mt-2 space-y-1">
                    @foreach($bulkVesselConflict as $vslName => $vslCount)
                        <li class="flex items-baseline justify-between gap-3 text-xs">
                            <span class="{{ $vslName === '' ? 'text-gray-400' : 'font-medium text-gray-700' }}">
                                {{ $vslName === '' ? __('vehicle.bulk_date.vsl_empty') : $vslName }}
                            </span>
                            <span class="shrink-0 tabular-nums text-gray-500">{{ number_format($vslCount) }}{{ __('vehicle.bulk_date.unit') }}</span>
                        </li>
                    @endforeach
                </ul>
                <p class="mt-3 text-xs text-amber-800">
                    {{ __('vehicle.bulk_date.vsl_overwrite', [
                        'count' => number_format($this->vehicles->total()),
                        'vsl' => $bulkVessel,
                    ]) }}
                </p>
            </div>

            <div class="mt-5 flex justify-end gap-2">
                <button type="button" wire:click="$set('bulkVesselConflict', [])"
                        class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-600 hover:bg-gray-50">
                    {{ __('common.cancel') }}
                </button>
                <button type="button" wire:click="applyBulkDate" wire:loading.attr="disabled"
                        class="rounded-md bg-amber-600 px-3 py-2 text-sm font-medium text-white hover:bg-amber-700">
                    {{ __('vehicle.bulk_date.vsl_force') }}
                </button>
            </div>
        @elseif($bulkLoadingConflict !== [])
            {{-- 🏗️ 반입지 충돌 경고 (jin 2026-10-27) — 선박명 경고와 같은 장치. 다른 항구에 세운 차를 모르고 덮지 않게. --}}
            <div class="mt-4 rounded-md border border-amber-200 bg-amber-50 p-3">
                <p class="text-sm font-semibold text-amber-800">{{ __('vehicle.bulk_date.loading_conflict') }}</p>
                <ul class="mt-2 space-y-1">
                    @foreach($bulkLoadingConflict as $locName => $locCount)
                        <li class="flex items-baseline justify-between gap-3 text-xs">
                            <span class="{{ $locName === '' ? 'text-gray-400' : 'font-medium text-gray-700' }}">{{ $locName === '' ? __('vehicle.bulk_date.vsl_empty') : $locName }}</span>
                            <span class="shrink-0 tabular-nums text-gray-500">{{ number_format($locCount) }}{{ __('vehicle.bulk_date.unit') }}</span>
                        </li>
                    @endforeach
                </ul>
                <p class="mt-3 text-xs text-amber-800">{{ __('vehicle.bulk_date.loading_overwrite', ['count' => number_format($this->vehicles->total()), 'loc' => $bulkLoadingLocation]) }}</p>
            </div>
            <div class="mt-5 flex justify-end gap-2">
                <button type="button" wire:click="$set('bulkLoadingConflict', [])" class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-600 hover:bg-gray-50">{{ __('common.cancel') }}</button>
                <button type="button" wire:click="applyBulkDate" wire:loading.attr="disabled" class="rounded-md bg-amber-600 px-3 py-2 text-sm font-medium text-white hover:bg-amber-700">{{ __('vehicle.bulk_date.vsl_force') }}</button>
            </div>
        @else
        <div class="mt-4 space-y-3">
            {{-- 날짜칸은 프로젝트 표준 data-date(flatpickr) — 20260728 8자리 타이핑·달력 둘 다 됨(SKILLS §14). --}}
            <div>
                <label class="label-base">{{ __('vehicle.bulk_date.ship') }}</label>
                <input wire:model="bulkShipDate" type="text" data-date placeholder="YYYY-MM-DD" class="input-base" />
            </div>
            <div>
                <label class="label-base">{{ __('vehicle.bulk_date.eta') }}</label>
                <input wire:model="bulkEtaDate" type="text" data-date placeholder="YYYY-MM-DD" class="input-base" />
            </div>
            <div>
                <label class="label-base">{{ __('vehicle.bulk_date.vsl') }}</label>
                <input wire:model="bulkVessel" type="text" class="input-base"
                       placeholder="{{ __('vehicle.bulk_date.vsl_ph') }}" />
            </div>
            {{-- 반입지 일괄 (jin 2026-10-27) — 수출 탭 반입지와 같은 목록(unloadingPorts). 게이트(말소·컨사이니·입금률)에 걸린 차는 사유와 함께 제외된다. --}}
            <div>
                <label class="label-base">{{ __('vehicle.bulk_date.loading') }}</label>
                <select wire:model="bulkLoadingLocation" class="input-base">
                    <option value="">{{ __('vehicle.bulk_date.loading_keep') }}</option>
                    @foreach($this->unloadingPorts as $p)
                    <option value="{{ $p->name }}">{{ $p->display_name }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-[11px] text-gray-500">{{ __('vehicle.bulk_date.loading_hint') }}</p>
            </div>
            {{-- 🚢 수출 정보 묶음 (jin 2026-11-18) — 빈칸만 채움 · 대상이 한 바이어일 때만. 알바니아 RORO 실측 98.9% 가 한 조합. --}}
            <div class="rounded-md border border-gray-200 p-2" data-bulk-route>
                <label class="flex items-center gap-2 text-sm font-medium text-gray-700">
                    <input type="checkbox" wire:model.live="bulkRouteOn" class="rounded border-gray-300" />
                    {{ __('vehicle.bulk_date.route_toggle') }}
                </label>
                <p class="mt-1 text-[11px] text-gray-500">{{ __('vehicle.bulk_date.route_hint') }}</p>
                @if($bulkRouteOn)
                    @php $ri = $this->bulkRouteInfo; @endphp
                    @if(! $ri['buyer_id'])
                        <p class="mt-2 rounded bg-amber-50 px-2 py-1.5 text-xs text-amber-800" data-bulk-route-blocked>
                            {{ __('vehicle.bulk_date.route_need_one_buyer', ['buyers' => $ri['buyers'], 'none' => $ri['no_buyer']]) }}
                        </p>
                    @else
                        @php $re = $ri['preview']['empty']; @endphp
                        <p class="mt-2 text-xs font-medium text-primary-text">{{ __('vehicle.bulk_date.route_buyer', ['name' => $ri['buyer_name']]) }}</p>
                        <p class="text-[11px] text-gray-500">{{ __('vehicle.bulk_date.route_defaults_note') }}</p>
                        <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
                            @foreach([
                                ['bl_loading_location', __('vehicle.field.loading_location'), $this->unloadingPorts->map(fn ($p) => [$p->name, $p->display_name])],
                                ['forwarding_company_id', __('vehicle.field.forwarder'), $this->forwardingCompanies->map(fn ($f) => [(string) $f->id, $f->name])],
                                ['port_of_loading', __('vehicle.field.port_loading'), $this->loadingPorts->map(fn ($p) => [$p->name, $p->display_name])],
                                ['shipping_method', __('vehicle.field.shipping_method'), collect([['RORO', 'RORO'], ['CONTAINER', 'CONTAINER']])],
                                ['incoterms', __('vehicle.field.incoterms'), collect([['FOB', 'FOB'], ['CFR', 'CFR']])],
                                ['discharge_port_id', __('vehicle.field.discharge_port'), $this->dischargePorts->map(fn ($p) => [(string) $p->id, $p->display_name])],
                            ] as [$rk, $rl, $ropts])
                            <div>
                                <label class="label-base">{{ $rl }} <span class="text-[10px] font-normal text-gray-400">· {{ __('vehicle.bulk_date.route_empty_count', ['count' => $re[$rk] ?? 0]) }}</span></label>
                                <select wire:model="bulkRoute.{{ $rk }}" class="input-base">
                                    <option value="">{{ __('vehicle.bulk_date.loading_keep') }}</option>
                                    @foreach($ropts as [$ov, $ol])
                                    <option value="{{ $ov }}">{{ $ol }}</option>
                                    @endforeach
                                </select>
                            </div>
                            @endforeach
                        </div>
                        <div class="mt-2">
                            <label class="label-base">{{ __('vehicle.bulk_date.route_consignee') }} <span class="text-[10px] font-normal text-gray-400">· {{ __('vehicle.bulk_date.route_empty_count', ['count' => $re['bl_consignee_id'] ?? 0]) }}</span></label>
                            <select wire:model="bulkRoute.bl_consignee_id" class="input-base" data-bulk-route-consignee>
                                <option value="">{{ __('vehicle.bulk_date.route_consignee_pick') }}</option>
                                @foreach($ri['consignees'] as $c)
                                <option value="{{ $c->id }}">{{ $c->name }}</option>
                                @endforeach
                            </select>
                            <div class="mt-1 rounded bg-gray-50 px-2 py-1.5 text-xs" data-bulk-route-consignee-now>
                                <p class="text-gray-500">{{ __('vehicle.bulk_date.route_consignee_now') }}</p>
                                @foreach($ri['preview']['consignees'] as $cn => $cc)
                                <p class="flex justify-between gap-2"><span class="{{ $cn === '' ? 'text-gray-400' : 'text-gray-700' }}">{{ $cn === '' ? __('vehicle.bulk_date.route_consignee_empty') : $cn }}</span><span class="tabular-nums text-gray-500">{{ number_format($cc) }}{{ __('vehicle.bulk_date.unit') }}</span></p>
                                @endforeach
                            </div>
                            <p class="mt-1 text-[11px] text-gray-500">{{ __('vehicle.bulk_date.route_consignee_hint') }}</p>
                        </div>
                    @endif
                @endif
            </div>
            {{-- 컨테이너 접두어 교체 (jin 2026-09-01) — 선적이 밀려 한 배가 다음 배로 넘어갈 때.
                 앞 토큰만 갈아끼우고 뒤 화물 자리(`RORO 12-33_5`)는 그대로 둔다.
                 ISO 번호(EISU8533921)·옛 표기(`RORO 4-19`)는 접두어로 시작하지 않아 자동으로 안 걸린다. --}}
            @php $ctPrefixes = $this->bulkContainerPrefixes; @endphp
            {{-- 🚪 대상에 접두어형 번호가 없어도 **칸은 보여준다** — 숨기면 「왜 안 뜨지」가 되고,
                 보이되 스스로 «이 조건엔 없다» 고 말하면 사람이 필터를 고칠 수 있다(SKILLS §8 #60). --}}
            <div class="rounded-md border border-gray-200 p-2">
                <label class="label-base">{{ __('vehicle.bulk_date.ct_prefix') }}</label>
                <div class="flex items-center gap-2">
                    <select wire:model.live="bulkContainerFrom" class="input-base flex-1" @disabled($ctPrefixes === [])>
                        <option value="">{{ __('vehicle.bulk_date.ct_keep') }}</option>
                        @foreach($ctPrefixes as $ctP => $ctC)
                        <option value="{{ $ctP }}">{{ $ctP }} ({{ number_format($ctC) }}{{ __('vehicle.bulk_date.unit') }})</option>
                        @endforeach
                    </select>
                    <span class="shrink-0 text-gray-400">→</span>
                    <input wire:model="bulkContainerTo" type="text" class="input-base flex-1 font-mono"
                           placeholder="{{ __('vehicle.bulk_date.ct_to_ph') }}" @disabled($ctPrefixes === []) />
                </div>
                @if($ctPrefixes === [])
                <p class="mt-1 text-xs text-gray-500">{{ __('vehicle.bulk_date.ct_none') }}</p>
                @endif
                @if($bulkContainerFrom !== '')
                <p class="mt-1 text-xs text-primary-text">
                    {{ __('vehicle.bulk_date.ct_preview', [
                        'count' => number_format($ctPrefixes[$bulkContainerFrom] ?? 0),
                        'from' => $bulkContainerFrom,
                        'to' => $bulkContainerTo !== '' ? $bulkContainerTo : '…',
                    ]) }}
                </p>
                @endif
                <p class="mt-1 text-[11px] text-gray-500">{{ __('vehicle.bulk_date.ct_hint') }}</p>
            </div>
            <div>
                <label class="label-base">{{ __('vehicle.bulk_date.reason') }}</label>
                <input wire:model="bulkDateReason" type="text" class="input-base"
                       placeholder="{{ __('vehicle.bulk_date.reason_ph') }}" />
            </div>
            <p class="text-xs text-gray-500">{{ __('vehicle.bulk_date.hint') }}</p>
        </div>

        <div class="mt-5 flex justify-end gap-2">
            <button type="button" wire:click="$set('bulkDateOpen', false)"
                    class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-600 hover:bg-gray-50">
                {{ __('common.cancel') }}
            </button>
            <button type="button" wire:click="applyBulkDate" wire:loading.attr="disabled" class="btn-primary">
                {{ __('vehicle.bulk_date.apply', ['count' => number_format($this->bulkDateTargetCount)]) }}
            </button>
        </div>
        @endif
    </div>
</div>
@endif

@if($quickAddOpen)
<div class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 p-3" wire:key="quick-add-modal">
    {{-- @click.stop 제거 (jin 2026-07-21): 카드가 클릭 전파를 막으면 내부 country-picker 의 @click.outside 가
         document 까지 못 가서 나라 드롭다운이 안 닫힘. 이 모달은 배경 클릭 닫기가 없어 @click.stop 불필요. --}}
    <div class="card w-full max-w-md mx-4 shadow-2xl max-h-[90vh] overflow-y-auto">
        <h3 class="text-base font-semibold text-gray-900">
            {{ $quickAddType === 'buyer' ? __('vehicle.modal.qa_buyer_title') : __('vehicle.modal.qa_consignee_title') }}
            <span class="ml-1 text-xs font-normal text-gray-400">
                ({{ ['sale' => __('vehicle.modal.qa_ctx_sale'), 'export' => __('vehicle.modal.qa_ctx_export'), 'bl' => __('vehicle.modal.qa_ctx_bl')][$quickAddContext] ?? '' }})
            </span>
        </h3>
        @if($quickAddType === 'consignee')
        <p class="mt-1 text-xs text-gray-500">{!! __('vehicle.modal.qa_consignee_note', ['buyer' => '<span class="font-medium text-gray-700">'.e($quickAddBuyerName).'</span>']) !!}</p>
        @endif

        <div class="mt-4 space-y-3">
            <div>
                <label class="label-base">{{ $quickAddType === 'buyer' ? __('vehicle.modal.qa_buyer_name') : __('vehicle.modal.qa_consignee_name') }} <span class="text-red-500">*</span></label>
                <input wire:model="qaName" type="text" class="input-base" autofocus />
                @error('qaName')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="label-base">{{ __('vehicle.modal.qa_country') }}</label>
                {{-- 바이어탭과 동일 — 드롭다운 + 자동완성 타이핑 겸용 (2026-07-08). --}}
                <x-country-picker name="qaCountryId" :value="$qaCountryId" wire:key="qa-country-{{ $quickAddType }}-{{ $quickAddContext }}" />
            </div>
            @if($quickAddType === 'buyer')
            <div>
                <label class="label-base">{{ __('vehicle.field.salesman') }}</label>
                <select wire:model="qaSalesmanId" class="input-base">
                    <option value="">{{ __('vehicle.panel.select_placeholder') }}</option>
                    @foreach($this->salesmen as $s)
                    <option value="{{ $s->id }}">{{ $s->name }}</option>
                    @endforeach
                </select>
            </div>
            @endif
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="label-base">{{ __('vehicle.modal.qa_contact') }}</label>
                    <input wire:model="qaContactName" type="text" class="input-base" />
                </div>
                <div>
                    <label class="label-base">{{ __('vehicle.modal.qa_phone') }}</label>
                    <input wire:model="qaContactPhone" type="text" class="input-base" />
                </div>
            </div>
            <p class="text-[11px] text-gray-400">{{ __('vehicle.modal.qa_more') }}</p>
        </div>

        <div class="mt-5 flex justify-end gap-2">
            <button type="button" wire:click="cancelQuickAdd"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('vehicle.modal.cancel') }}</button>
            <button type="button" wire:click="saveQuickAdd" wire:loading.attr="disabled"
                    class="btn-primary px-4 py-2 text-sm">{{ __('vehicle.modal.qa_save') }}</button>
        </div>
    </div>
</div>
@endif

{{-- ══ 미수 매입 게이트 모달 (2026-07-08) — 바이어 미수율 초과 시 신규 등록 차단/승인 ══
     z-[110] + 패널(z-50) 바깥에 렌더 — 새 stacking context에 안 갇히게(뒤로 감 방지, a3cdc30 교훈). --}}
@if($showPurchaseGate)
@php $pg = $this->purchaseGateInfo; $canApprovePg = auth()->user()?->canApproveUnpaidExport(); @endphp
<div class="fixed inset-0 z-[110] flex items-center justify-center bg-black/60 p-4" wire:key="purchase-gate-modal">
    <div class="w-full max-w-md rounded-xl bg-white shadow-2xl max-h-[90vh] overflow-y-auto" @click.stop>
        <div class="flex items-start gap-3 border-b border-gray-100 px-5 py-4">
            <span class="mt-0.5 text-2xl">🚫</span>
            <div>
                @php $pgUnsecured = $this->purchaseGateInfo['unsecured_mode'] ?? false; @endphp
                <h3 class="text-base font-bold text-gray-900">{{ __($pgUnsecured ? 'vehicle.purchase_gate.unsecured_title' : 'vehicle.purchase_gate.title') }}</h3>
                <p class="mt-0.5 text-xs text-gray-500">{{ __($pgUnsecured ? 'vehicle.purchase_gate.unsecured_subtitle' : 'vehicle.purchase_gate.subtitle') }}</p>
            </div>
        </div>

        <div class="px-5 py-4">
            {{-- 미수 현황 요약 (드로어/목록 게이지와 동일 수치) --}}
            <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm">
                <div class="font-semibold text-red-800">{{ $pg['buyer'] ?? '' }}</div>

                @if($pg['unsecured_mode'] ?? false)
                    {{-- 무담보 한도 모드 (jin 2026-08-10) — 미수율이 아니라 **한도 소진**으로 막힌 것이라
                         숫자를 그대로 보여줘야 한다. 미수율만 보여주면 "미수 0인데 왜 막히지?"가 된다. --}}
                    <div class="mt-1 font-bold text-red-700">{{ __('vehicle.purchase_gate.unsecured_exhausted') }}</div>
                    <div class="mt-2 space-y-1 border-t border-red-200 pt-2 text-xs text-red-700">
                        <div class="flex justify-between"><span>{{ __('vehicle.purchase_gate.base_limit', ['pct' => $pg['deposit_pct'] ?? 50]) }}</span><span>₩{{ number_format((int) ($pg['base_limit'] ?? 0)) }}</span></div>
                        <div class="flex justify-between"><span>{{ __('vehicle.purchase_gate.unsecured_limit') }}</span><span>₩{{ number_format((int) ($pg['unsecured_limit'] ?? 0)) }}</span></div>
                        <div class="flex justify-between border-t border-red-200 pt-1 font-semibold"><span>{{ __('vehicle.purchase_gate.total_limit') }}</span><span>₩{{ number_format((int) ($pg['total_limit'] ?? 0)) }}</span></div>
                        <div class="flex justify-between"><span>{{ __('vehicle.purchase_gate.used') }}</span><span>₩{{ number_format((int) ($pg['used'] ?? 0)) }}</span></div>
                    </div>
                @else
                    <div class="mt-1 flex items-center justify-between text-red-700">
                        <span>{{ __('vehicle.purchase_gate.unpaid', ['amount' => number_format((int) ($pg['unpaid'] ?? 0)), 'count' => $pg['count'] ?? 0]) }}</span>
                        <span class="font-bold">{{ __('vehicle.purchase_gate.ratio', ['pct' => $pg['ratio'] ?? 0]) }}</span>
                    </div>
                    {{-- 보증금 여력 (jin 2026-07-20) — 한도 대비 미수가 초과라 차단됨 --}}
                    <div class="mt-1.5 border-t border-red-200 pt-1.5 text-xs text-red-600">
                        {{ __('vehicle.purchase_gate.deposit', ['pct' => $pg['deposit_pct'] ?? 50, 'limit' => number_format((int) ($pg['limit'] ?? 0)), 'total' => number_format((int) ($pg['total'] ?? 0))]) }}
                    </div>
                @endif
            </div>

            @if($canApprovePg)
            <div class="mt-4">
                <label class="label-base">{{ __('vehicle.purchase_gate.reason') }} <span class="text-red-500">*</span></label>
                <textarea wire:model="purchaseGateReason" rows="2" class="input-base"
                          placeholder="{{ __('vehicle.purchase_gate.reason_ph') }}"></textarea>
                @error('purchaseGateReason')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
            </div>
            @else
            <p class="mt-4 text-xs text-gray-500">{{ __('vehicle.purchase_gate.need_manager') }}</p>
            @endif
        </div>

        <div class="flex justify-end gap-2 border-t border-gray-100 px-5 py-4">
            <button type="button" wire:click="cancelPurchaseGate"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('vehicle.modal.cancel') }}</button>
            @if($canApprovePg)
            <button type="button" wire:click="approvePurchaseGate" wire:loading.attr="disabled"
                    class="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700">{{ __('vehicle.purchase_gate.approve_btn') }}</button>
            @endif
        </div>
    </div>
</div>
@endif

{{-- ══ 삭제 사유 모달 (2026-07-08) — 회계 연관 차량(확정 잔금·정산) 삭제 시 사유+로그 ══
     리스트 행에서 뜨므로 패널 attemptClose 밖 = 자체 ESC/backdrop 닫기. --}}
@if($showDeleteGate)
<div class="fixed inset-0 z-[110] flex items-center justify-center bg-black/60 p-4" wire:key="delete-gate-modal"
     x-data @keyup.escape.window="$wire.cancelDeleteGate()">
    <div class="fixed inset-0" @click="$wire.cancelDeleteGate()"></div>
    <div class="relative w-full max-w-md rounded-xl bg-white shadow-2xl max-h-[90vh] overflow-y-auto">
        <div class="flex items-start gap-3 border-b border-gray-100 px-5 py-4">
            <span class="mt-0.5 text-2xl">🗑️</span>
            <div>
                <h3 class="text-base font-bold text-gray-900">{{ __('vehicle.delete_gate.title') }}</h3>
                <p class="mt-0.5 text-xs text-gray-500">{{ $deleteTargetInfo['ctx'] ?? '' }}</p>
            </div>
        </div>
        <div class="px-5 py-4">
            <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm font-medium text-amber-800">
                {{ __('vehicle.delete_gate.target', ['number' => $deleteTargetInfo['number'] ?? '']) }}
            </div>
            <div class="mt-4">
                <label class="label-base">{{ __('vehicle.delete_gate.reason') }} <span class="text-red-500">*</span></label>
                <textarea wire:model="deleteReason" rows="2" class="input-base"
                          placeholder="{{ __('vehicle.delete_gate.reason_ph') }}"></textarea>
                @error('deleteReason')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
            </div>
        </div>
        <div class="flex justify-end gap-2 border-t border-gray-100 px-5 py-4">
            <button type="button" wire:click="cancelDeleteGate"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('vehicle.modal.cancel') }}</button>
            <button type="button" wire:click="confirmDeleteWithReason" wire:loading.attr="disabled"
                    class="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700">{{ __('vehicle.delete_gate.confirm_btn') }}</button>
        </div>
    </div>
</div>
@endif

{{-- ══ EMS · DHL 발송 내역 일괄 기입 모달 (jin 2026-08-31) ══ --}}
{{-- 🔑 미리보기와 실제 기입이 BulkVehicleShipmentService::plan() 하나를 공유한다 —
     갈리면 「목록엔 기입된다고 떴는데 안 들어가는」 행이 남는다(SKILLS §8 #67). --}}
@if($showShipBulk)
<div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" wire:key="ship-bulk-modal">
    <div class="max-h-[90vh] w-full max-w-3xl overflow-y-auto rounded-lg bg-white p-5 shadow-xl">
        <div class="mb-3 flex items-center justify-between">
            <h3 class="text-base font-bold text-gray-800">📮 {{ __('vehicle.ship_import.title') }}</h3>
            <x-erp.modal-close wire:click="closeShipmentBulk" />
        </div>

        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div>
                <label class="label-base">{{ __('vehicle.ship_import.carrier') }}</label>
                <select wire:model.live="shipBulkCarrier" class="input-base">
                    <option value="ems">{{ __('vehicle.panel.sec.ems') }}</option>
                    <option value="dhl">{{ __('vehicle.panel.sec.dhl') }}</option>
                </select>
            </div>
            <div>
                <label class="label-base">{{ __('vehicle.ship_import.tracking_no') }}</label>
                <input wire:model="shipBulkTrackingNo" type="text" class="input-base font-mono" />
            </div>
            <div>
                <label class="label-base">{{ __('vehicle.ship_import.sent_date') }}</label>
                <input wire:model="shipBulkDate" type="text" data-date class="input-base" placeholder="2026-08-01" />
            </div>
            <div>
                <label class="label-base">{{ __('vehicle.ship_import.total') }}</label>
                <input wire:model="shipBulkTotal" type="text" data-money class="input-base text-right" />
            </div>
        </div>
        <p class="mt-1 text-[11px] text-gray-500">{{ __('vehicle.ship_import.total_hint') }}</p>

        <div class="mt-3">
            <div class="flex items-center justify-between">
                <label class="label-base">{{ __('vehicle.ship_import.targets') }}</label>
                @if($shipBulkFromSelection > 0)
                {{-- 체크한 차량이 자동으로 들어왔다는 사실을 적는다 — 안 적으면 어디서 온 목록인지 모른다. --}}
                <span class="text-xs text-primary-text">{{ __('vehicle.ship_import.from_selection', ['count' => $shipBulkFromSelection]) }}</span>
                @endif
            </div>
            <textarea wire:model="shipBulkRaw" rows="4" class="input-base w-full font-mono text-xs"
                      placeholder="WAUZZZ8R2DA096294 WDC0G0FB0GF03673"></textarea>
            <p class="mt-1 text-[11px] text-gray-500">{{ __('vehicle.ship_import.targets_hint') }}</p>
        </div>

        <div class="mt-3 flex gap-2">
            <button type="button" wire:click="previewShipmentBulk"
                    class="rounded-md border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">
                {{ __('vehicle.ship_import.preview') }}
            </button>
            <button type="button" wire:click="applyShipmentBulk"
                    @disabled(($shipBulkPlan['targets'] ?? []) === [])
                    class="btn-primary disabled:cursor-not-allowed disabled:opacity-40">
                {{ __('vehicle.ship_import.apply') }}
            </button>
        </div>

        @if($shipBulkPlan === [])
            <p class="mt-3 text-xs text-gray-400">{{ __('vehicle.ship_import.empty_plan') }}</p>
        @else
        @php
            $planTargets = $shipBulkPlan['targets'] ?? [];
            $planWrite = collect($planTargets)->where('state', '!=', 'unchanged');
            $planSame = collect($planTargets)->where('state', 'unchanged');
        @endphp
        <div class="mt-3 space-y-2 text-xs">
            <div class="flex flex-wrap gap-2">
                <span class="badge badge-green">{{ __('vehicle.ship_import.will_write', ['count' => $planWrite->count()]) }}</span>
                @if($planSame->count())<span class="badge badge-gray">{{ __('vehicle.ship_import.unchanged', ['count' => $planSame->count()]) }}</span>@endif
                @if(count($shipBulkPlan['removed'] ?? []))<span class="badge badge-amber">{{ __('vehicle.ship_import.removed', ['count' => count($shipBulkPlan['removed'])]) }}</span>@endif
                @if(count($shipBulkPlan['skipped'] ?? []))<span class="badge badge-red">{{ __('vehicle.ship_import.skipped', ['count' => count($shipBulkPlan['skipped'])]) }}</span>@endif
                @if(($shipBulkPlan['per_unit'] ?? 0) > 0)
                <span class="text-gray-600">{{ __('vehicle.ship_import.per_unit') }} {{ number_format($shipBulkPlan['per_unit']) }}</span>
                @endif
            </div>

            {{-- 2차 정산 마감 차량 = 번호·날짜만, 금액은 나머지 차량에 n/1 (jin 2026-11-04) --}}
            @if(($shipBulkPlan['text_only'] ?? 0) > 0)
            <div class="rounded border border-sky-200 bg-sky-50 p-2 text-sky-800" data-ship-text-only>{{ __('vehicle.ship_import.text_only', ['count' => $shipBulkPlan['text_only']]) }}</div>
            @endif
            @if(! empty($shipBulkPlan['no_fee_target']))
            <div class="rounded border border-red-300 bg-red-50 p-2 font-medium text-red-700" data-ship-no-fee-target>{{ __('vehicle.ship_import.no_fee_target') }}</div>
            @endif

            {{-- 🚨 숫자로 뭉치지 않는다 — 손봐야 할 건이 카운터에 묻힌다(SKILLS §8 #67). --}}
            @if(count($shipBulkPlan['skipped'] ?? []))
            <div class="rounded border border-red-200 bg-red-50 p-2">
                @foreach($shipBulkPlan['skipped'] as $row)
                <div class="text-red-700">{{ $row['number'] ?? ('#'.$row['id']) }} — {{ __('vehicle.ship_import.reason_'.$row['reason']) }}</div>
                @endforeach
            </div>
            @endif

            @if(count($shipBulkPlan['removed'] ?? []))
            <div class="rounded border border-amber-200 bg-amber-50 p-2">
                @foreach($shipBulkPlan['removed'] as $row)
                <div class="text-amber-800">{{ $row['number'] ?? ('#'.$row['id']) }} — −{{ number_format($row['fee']) }}</div>
                @endforeach
            </div>
            @endif

            @if($shipBulkUnmatched !== [])
            <div class="rounded border border-red-200 bg-red-50 p-2 font-mono text-red-700">
                {{ __('vehicle.ship_import.unmatched', ['count' => count($shipBulkUnmatched)]) }}:
                {{ implode(', ', $shipBulkUnmatched) }}
            </div>
            @endif

            @if($planTargets !== [])
            <div class="max-h-56 overflow-y-auto rounded border border-gray-200">
                <table class="w-full text-left">
                    <tbody class="divide-y divide-gray-100">
                    @foreach($planTargets as $row)
                    <tr class="{{ $row['state'] === 'unchanged' ? 'text-gray-400' : 'text-gray-700' }}">
                        <td class="px-2 py-1">{{ $row['number'] ?? ('#'.$row['id']) }}</td>
                        <td class="px-2 py-1 text-right">
                            @if($row['state'] === 'text_only')
                                <span class="text-sky-700">{{ __('vehicle.ship_import.text_only_row') }}</span>
                            @else
                            @if($row['current'] !== null && $row['state'] === 'changed')
                                <span class="text-gray-400 line-through">{{ number_format($row['current']) }}</span>
                            @endif
                            {{ number_format($row['fee']) }}
                            @endif
                        </td>
                    </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @endif
        </div>
        @endif
    </div>
</div>
@endif

{{-- ══ 탁송비 명세서 일괄 기입 모달 (건바이건 비용 — 차량번호 매칭) ══ --}}
@if($showCostImport)
<div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4" wire:key="cost-import-modal">
    <div class="mt-8 w-full max-w-3xl rounded-xl bg-white shadow-2xl">
        {{-- 헤더 --}}
        <div class="flex items-center justify-between border-b border-gray-200 px-5 py-4">
            <div>
                <h3 class="text-base font-bold text-gray-800">{{ __('vehicle.cost_import.title') }}</h3>
                <p class="mt-0.5 text-[11px] text-gray-500">{{ __('vehicle.cost_import.subtitle') }}</p>
            </div>
            <x-erp.modal-close wire:click="closeCostImport" />
        </div>

        <div class="max-h-[70vh] overflow-y-auto px-5 py-4">
            {{-- 대상 비용 컬럼 + 거래처(서식) --}}
            <div class="mb-3 flex flex-wrap items-end gap-3">
                <div>
                    <label class="label-base">{{ __('vehicle.cost_import.target_col') }}</label>
                    <select wire:model.live="costImportColumn" class="input-base">
                        @foreach(\App\Models\Vehicle::BULK_COST_UPLOAD_FIELDS as $col)
                        <option value="{{ $col }}">{{ __('vehicle.field.'.$col) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="label-base">{{ __('vehicle.cost_import.company_label') }}</label>
                    <select wire:model.live="costImportCompany" class="input-base">
                        @foreach(\App\Models\Vehicle::COST_IMPORT_COMPANIES[$costImportColumn] ?? [] as $co)
                        <option value="{{ $co }}">{{ __('vehicle.cost_import.company.'.$co) }}</option>
                        @endforeach
                    </select>
                </div>
                <p class="flex-1 text-[11px] text-gray-500">{{ $costImportColumn === 'cost_license' ? __('vehicle.cost_import.lic_col_hint') : ($costImportColumn === 'cost_insurance' ? __('vehicle.cost_import.ins_col_hint') : ($costImportColumn === 'cost_carry' ? __('vehicle.cost_import.carry_col_hint') : __('vehicle.cost_import.col_hint'))) }}</p>
            </div>

            @if($costImportColumn === 'cost_license' && $costImportCompany === 'seongji')
            {{-- 성지 면허비 = 서류 매핑 안 함(연 1~2회). 선적요청 「2차 비용」 탭에서 총액 n/1 로 진행. --}}
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-4">
                <p class="text-sm leading-relaxed text-amber-800">{{ __('vehicle.cost_import.seongji_notice') }}</p>
                <a href="{{ route('erp.shipping-requests.index', ['tab' => 'cost']) }}" wire:navigate
                   class="mt-3 inline-flex items-center gap-1.5 rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white hover:bg-primary-hover">
                    {{ __('vehicle.cost_import.seongji_goto') }}
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                </a>
            </div>
            @else
            {{-- ① 엑셀 파일 업로드 (권장) — 눈에 띄는 선택 버튼 + 파일명 --}}
            <label class="label-base">{{ $costImportColumn === 'cost_license' ? __('vehicle.cost_import.lic_file_label') : __('vehicle.cost_import.file_label') }}</label>
            <div class="flex flex-wrap items-center gap-2">
                <label x-data
                    x-on:dragover.prevent="$el.classList.add('brightness-95')"
                    x-on:dragleave.prevent="$el.classList.remove('brightness-95')"
                    x-on:drop.prevent="$el.classList.remove('brightness-95'); if ($event.dataTransfer?.files?.length) { $refs.ci.files = $event.dataTransfer.files; $refs.ci.dispatchEvent(new Event('change', { bubbles: true })); }"
                    class="inline-flex cursor-pointer items-center gap-2 rounded-lg border-2 border-dashed border-primary bg-primary-light px-4 py-2.5 text-sm font-semibold text-primary-text hover:brightness-95">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.9A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12"/></svg>
                    {{ __('vehicle.cost_import.file_choose') }}
                    <input x-ref="ci" type="file" wire:model="costImportFile" accept=".xlsx,.xls" class="hidden" />
                </label>
                @if($costImportFile)
                    <span class="inline-flex items-center gap-1 text-xs text-gray-700">
                        <span wire:loading.remove wire:target="costImportFile">📄 {{ $costImportFile->getClientOriginalName() }}</span>
                        <span wire:loading wire:target="costImportFile" class="text-gray-400">{{ __('vehicle.panel.uploading') }}</span>
                    </span>
                @endif
                <button type="button" wire:click="parseCostImportFile" wire:loading.attr="disabled" wire:target="parseCostImportFile,costImportFile"
                        @disabled(! $costImportFile)
                        class="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary-hover disabled:cursor-not-allowed disabled:opacity-50">
                    <span wire:loading.remove wire:target="parseCostImportFile,costImportFile">{{ __('vehicle.cost_import.file_btn') }}</span>
                    <span wire:loading wire:target="parseCostImportFile,costImportFile">{{ __('vehicle.panel.uploading') }}</span>
                </button>
            </div>
            @error('costImportFile')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror

            {{-- ② 또는 붙여넣기 (위카 탁송비만 — 좌표 파서 회사·면허비는 셀 위치 고정이라 파일 전용) --}}
            @if($costImportColumn === 'cost_towing' && $costImportCompany === 'wika')
            <div class="mt-3 border-t border-gray-100 pt-3">
                <label class="label-base">{{ __('vehicle.cost_import.paste_label') }}</label>
                <textarea wire:model="costImportRaw" rows="4" class="input-base font-mono text-xs"
                          placeholder="{{ __('vehicle.cost_import.paste_ph') }}"></textarea>
                <div class="mt-2 flex justify-end">
                    <button type="button" wire:click="parseCostImport" wire:loading.attr="disabled" wire:target="parseCostImport"
                            class="rounded-lg border border-primary px-3 py-1.5 text-xs font-medium text-primary-text hover:bg-primary-light">
                        {{ __('vehicle.cost_import.parse_btn') }}
                    </button>
                </div>
            </div>
            @endif
            @endif

            {{-- 미리보기 --}}
            @php $matched = $costImportParsed['matched'] ?? []; $unmatched = $costImportParsed['unmatched'] ?? []; @endphp
            @if(count($matched) > 0 || count($unmatched) > 0)
            @php
                $finalizedCnt = collect($matched)->where('finalized', true)->count();
                // 💰 합계 (jin 2026-12-02 «매칭 151대 옆에 매칭된 합계») — 명세서 총액과 눈으로 맞춰 보는 용도.
                //    매칭 합계 = 실제로 기입될 금액(정산 마감 차 제외, 칸에서 고친 값 반영). 탁송·면허·캐리·보험 공통.
                $costAmt = fn ($r) => (int) round((float) str_replace(',', '', (string) ($r['amount'] ?? 0)));
                $matchedSum = collect($matched)->where('finalized', false)->sum($costAmt);
                $finalizedSum = collect($matched)->where('finalized', true)->sum($costAmt);
                $unmatchedSum = collect($unmatched)->sum($costAmt);
            @endphp
            @if($this->costImportAccumulates())
            <div class="mb-2 rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-[11px] text-sky-800" data-cost-accumulate-hint>
                {{ __('vehicle.cost_import.accumulate_hint', ['count' => collect($matched)->where('finalized', false)->filter(fn ($r) => (int) $r['current'] > 0)->count()]) }}
                <label class="mt-1 flex items-center gap-1.5 text-gray-600"><input type="checkbox" wire:model="costImportForce" class="h-3.5 w-3.5 rounded border-gray-300"> {{ __('vehicle.cost_import.dup_force') }}</label>
            </div>
            @endif
            <hr class="my-3 border-gray-100">
            <div class="mb-2 flex flex-wrap items-center gap-3 text-xs">
                <span class="font-semibold text-emerald-700" data-cost-matched-sum>{{ __('vehicle.cost_import.matched', ['count' => count($matched) - $finalizedCnt]) }} · {{ __('vehicle.cost_import.sum', ['amount' => number_format($matchedSum)]) }}</span>
                @if($finalizedCnt > 0)
                <span class="font-semibold text-gray-500" data-cost-finalized-sum>{{ __('vehicle.cost_import.finalized', ['count' => $finalizedCnt]) }} · {{ __('vehicle.cost_import.sum', ['amount' => number_format($finalizedSum)]) }}</span>
                @endif
                @if(count($unmatched) > 0)
                <span class="font-semibold text-red-600" data-cost-unmatched-sum>{{ __('vehicle.cost_import.unmatched', ['count' => count($unmatched)]) }} · {{ __('vehicle.cost_import.sum', ['amount' => number_format($unmatchedSum)]) }}</span>
                @endif
                @if($finalizedCnt > 0 || count($unmatched) > 0)
                <span class="text-gray-500" data-cost-file-sum>{{ __('vehicle.cost_import.file_sum', ['amount' => number_format($matchedSum + $finalizedSum + $unmatchedSum)]) }}</span>
                @endif
            </div>

            {{-- 면허비: 수출신고번호별 묶음 요약 (수량 대조 + n/1 분배) --}}
            @if(($costImportParsed['mode'] ?? '') === 'license' && count($costImportParsed['groups'] ?? []) > 0)
            <div class="mb-3 overflow-hidden rounded-lg border border-gray-200">
                <table class="w-full text-xs">
                    <thead class="bg-gray-50 text-gray-500">
                        <tr>
                            <th class="px-3 py-2 text-left font-medium">{{ __('vehicle.cost_import.lic_decl') }}</th>
                            <th class="px-3 py-2 text-left font-medium">{{ __('vehicle.cost_import.lic_carname') }}</th>
                            <th class="px-3 py-2 text-right font-medium">{{ __('vehicle.cost_import.lic_qty') }}</th>
                            <th class="px-3 py-2 text-right font-medium">{{ __('vehicle.cost_import.lic_matched') }}</th>
                            <th class="px-3 py-2 text-right font-medium">{{ __('vehicle.cost_import.lic_total') }}</th>
                            <th class="px-3 py-2 text-right font-medium">{{ __('vehicle.cost_import.lic_per') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($costImportParsed['groups'] as $g)
                        <tr @class(['bg-amber-50/60' => $g['mismatch']])>
                            <td class="px-3 py-1.5 font-mono text-gray-800">{{ $g['decl'] }}</td>
                            <td class="px-3 py-1.5 text-gray-600">{{ $g['car_name'] }}</td>
                            <td class="px-3 py-1.5 text-right text-gray-500">{{ $g['qty'] }}</td>
                            <td class="px-3 py-1.5 text-right {{ $g['mismatch'] ? 'font-semibold text-amber-700' : 'text-gray-700' }}">
                                {{ $g['matched'] }}@if($g['mismatch']) ⚠@endif
                            </td>
                            <td class="px-3 py-1.5 text-right text-gray-700">{{ number_format($g['total']) }}</td>
                            <td class="px-3 py-1.5 text-right font-medium text-primary-text">{{ number_format($g['per']) }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if(collect($costImportParsed['groups'])->firstWhere('mismatch', true))
            <p class="mb-2 text-[11px] text-amber-700">{{ __('vehicle.cost_import.lic_mismatch_hint') }}</p>
            @endif
            @endif

            @if(count($matched) > 0)
            <div class="overflow-hidden rounded-lg border border-gray-200">
                <table class="w-full text-xs">
                    <thead class="bg-gray-50 text-gray-500">
                        <tr>
                            <th class="px-3 py-2 text-left font-medium">{{ __('vehicle.col.number') }}</th>
                            <th class="px-3 py-2 text-left font-medium">{{ __('vehicle.col.brand_model') }}</th>
                            <th class="px-3 py-2 text-right font-medium">{{ __('vehicle.cost_import.current') }}</th>
                            <th class="px-3 py-2 text-right font-medium">{{ $this->costImportAccumulates() ? __('vehicle.cost_import.add_amount') : __('vehicle.cost_import.new_amount') }}</th>
                            @if($this->costImportAccumulates())
                            <th class="px-3 py-2 text-right font-medium">{{ __('vehicle.cost_import.result') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($matched as $i => $row)
                        @php $isFinal = ! empty($row['finalized']); $rowAmt = (int) round((float) str_replace(',', '', (string) ($row['amount'] ?? 0))); @endphp
                        <tr @class(['bg-gray-50 text-gray-400' => $isFinal, 'bg-amber-50/50' => ! $isFinal && ($this->costImportAccumulates() ? (int) $row['current'] > 0 : (int) $row['current'] !== $rowAmt)])>
                            <td class="px-3 py-1.5 font-mono font-medium {{ $isFinal ? 'text-gray-400' : 'text-gray-800' }}">
                                {{ $row['number'] }}
                                @if($isFinal)<span class="ml-1 rounded bg-gray-200 px-1 py-0.5 text-[9px] text-gray-500">{{ __('vehicle.cost_import.finalized_badge') }}</span>@endif
                                @if(($row['note'] ?? null) === 'vin_only')<span class="ml-1 rounded bg-amber-100 px-1 py-0.5 text-[9px] font-sans text-amber-700">{{ __('vehicle.cost_import.note.vin_only', ['plate' => $row['file_number'] ?? '']) }}</span>@endif
                            </td>
                            <td class="px-3 py-1.5 {{ $isFinal ? 'text-gray-400' : 'text-gray-600' }}">{{ $row['model'] }}</td>
                            <td class="px-3 py-1.5 text-right text-gray-400">{{ number_format($row['current']) }}</td>
                            <td class="px-3 py-1.5 text-right">
                                @if($isFinal)
                                    <span class="text-[11px] text-gray-400">{{ __('vehicle.cost_import.protected') }}</span>
                                @else
                                    <input type="text" wire:model="costImportParsed.matched.{{ $i }}.amount"
                                           class="w-24 rounded border border-gray-300 px-2 py-0.5 text-right text-xs focus:border-primary focus:outline-none" />
                                @endif
                            </td>
                            @if($this->costImportAccumulates())
                            <td class="px-3 py-1.5 text-right font-medium {{ $isFinal ? 'text-gray-400' : 'text-primary-text' }}" data-cost-result>{{ $isFinal ? number_format($row['current']) : number_format((int) $row['current'] + $rowAmt) }}</td>
                            @endif
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @endif

            @if(count($unmatched) > 0)
            <div class="mt-3 rounded-lg border border-red-200 bg-red-50 p-3">
                <p class="mb-1 text-[11px] font-semibold text-red-700">{{ ($costImportParsed['mode'] ?? '') === 'license' ? __('vehicle.cost_import.lic_unmatched_title') : __('vehicle.cost_import.unmatched_title') }}</p>
                <div class="flex flex-wrap gap-1.5">
                    @foreach($unmatched as $u)
                    <span class="rounded bg-white px-2 py-0.5 font-mono text-[11px] text-red-600">{{ $u['number'] }} ({{ number_format($u['amount']) }})@if(! empty($u['reason'])) <span class="font-sans text-[10px] text-red-500">{{ __('vehicle.cost_import.reason.'.$u['reason']) }}</span>@endif</span>
                    @endforeach
                </div>
            </div>
            @endif
            @endif
        </div>

        {{-- 푸터 --}}
        <div class="flex items-center justify-end gap-2 border-t border-gray-200 px-5 py-4">
            <button type="button" wire:click="closeCostImport"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('vehicle.modal.cancel') }}</button>
            <button type="button" wire:click="applyCostImport" wire:loading.attr="disabled" wire:target="applyCostImport"
                    @disabled(count($costImportParsed['matched'] ?? []) === 0)
                    class="btn-primary px-4 py-2 text-sm disabled:cursor-not-allowed disabled:opacity-50">
                {{ __('vehicle.cost_import.apply_btn') }}
            </button>
        </div>
    </div>
</div>
@endif

{{-- 전자서명 링크 발급 모달 — 패널 서류탭(showSignLink)과 다중선택 바(requestSignature) 양쪽에서 연다.
     2026-09-22 섬 도입으로 root → 섬 안으로 이동(패널 액션은 root 를 안 그린다). --}}
{{-- 전자서명 링크 발급 모달 — 발급된 signed URL 복사(바이어에게 카톡/이메일로 전달). --}}
@if($showSignModal)
<div class="fixed inset-0 z-[120] flex items-center justify-center bg-black/40 p-4" wire:click.self="$set('showSignModal', false)">
    <div class="w-full max-w-lg rounded-xl bg-white p-5 shadow-xl max-h-[90vh] overflow-y-auto" x-data="{ copied: false }">
        <div class="mb-3 flex items-center justify-between">
            <h3 class="text-base font-bold text-gray-800">✍ {{ __('signed_contract.request_btn') }} · {{ $signContractNo }}</h3>
            <x-erp.modal-close wire:click="$set('showSignModal', false)" />
        </div>
        <p class="mb-2 text-sm text-gray-600">{{ __('signed_contract.modal.hint') }}</p>
        <div class="flex gap-2">
            <input type="text" readonly value="{{ $signUrl }}" x-ref="signUrl"
                   class="w-full rounded border border-gray-300 bg-gray-50 px-2 py-1.5 text-xs text-gray-700" />
            <button type="button"
                    @click="$refs.signUrl.select(); navigator.clipboard.writeText($refs.signUrl.value); copied = true; setTimeout(() => copied = false, 1500)"
                    class="shrink-0 rounded bg-purple-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-purple-700">
                <span x-show="!copied">{{ __('signed_contract.modal.copy') }}</span>
                <span x-show="copied" x-cloak>✓</span>
            </button>
        </div>
        <p class="mt-3 text-xs text-gray-400">{{ __('signed_contract.modal.expire') }}</p>
    </div>
</div>
@endif

{{-- 📨 딜러 입금완료 알림톡 — 이체확인증 붙이기 모달 (jin 2026-10-23). 패널 액션이 여는 모달이라 섬 안에 둔다(§8 #109).
     Win+Shift+S 로 찍고 이 창에서 Ctrl+V → 브라우저 paste 이벤트의 이미지를 Livewire 업로드로 넘긴다. --}}
@if($paidNotice)
@php
    $pn = $paidNotice;
    $pnKind = __('vehicle.paidnotice.kind_'.$pn['kind']);
    $pnV3 = $this->paidNoticeCode === 'erp_purchase_paid_v2' && \App\Support\AlimtalkConfig::active()->canSend('erp_purchase_paid_v3');
    $pnPreview = null;
    if ($paidProofUpload) {
        try { $pnPreview = $paidProofUpload->isPreviewable() ? $paidProofUpload->temporaryUrl() : null; } catch (\Throwable $e) { $pnPreview = null; }
    }
    $pnHasFile = $paidProofUpload || ! empty($pn['proof_url']);
@endphp
<div class="fixed inset-0 z-[110] flex items-center justify-center bg-black/50 p-3" data-paid-notice-modal
     x-data="{ pasting: false,
        handle(e) {
            const it = [...(e.clipboardData?.items || [])].find(i => i.kind === 'file');
            const f = it ? it.getAsFile() : null;
            if (! f) return;
            e.preventDefault();
            this.pasting = true;
            $wire.upload('paidProofUpload', f, () => { this.pasting = false }, () => { this.pasting = false });
        } }"
     @paste.window="handle($event)" @keydown.escape.window="$wire.cancelPaidNotice()">
    <div class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-xl bg-white p-5 shadow-xl">
        <p class="text-sm font-semibold text-gray-900">{{ __('vehicle.paidnotice.modal_title') }}</p>
        <p class="mt-1 text-sm text-gray-600">{{ __('vehicle.paidnotice.confirm', ['kind' => $pnKind, 'amount' => number_format($pn['amount'])]) }}{{ $this->paidNoticeConfirmSuffix }}</p>

        <div class="mt-3 rounded-lg border-2 border-dashed border-gray-300 bg-gray-50 p-3 text-center" data-paid-paste-zone>
            <div x-show="pasting" class="text-xs text-gray-500">{{ __('vehicle.paidnotice.proof_uploading') }}</div>
            @if($pnPreview)
                <img src="{{ $pnPreview }}" alt="" class="mx-auto max-h-56 rounded border border-gray-200 object-contain" />
                <p class="mt-1 text-[11px] text-gray-500">{{ __('vehicle.paidnotice.proof_new') }}
                    <button type="button" wire:click="clearPaidProofUpload" class="ml-1 text-red-500 hover:underline">{{ __('vehicle.panel.proof_cancel') }}</button></p>
            @elseif($paidProofUpload)
                <p class="text-xs text-emerald-700">📎 {{ $paidProofUpload->getClientOriginalName() }}
                    <button type="button" wire:click="clearPaidProofUpload" class="ml-1 text-red-500 hover:underline">{{ __('vehicle.panel.proof_cancel') }}</button></p>
            @elseif(! empty($pn['proof_url']))
                <p class="text-xs text-gray-700">{{ __('vehicle.paidnotice.proof_saved') }}
                    <a href="{{ $pn['proof_url'] }}" target="_blank" class="font-medium text-primary-text hover:underline">📄 {{ $pn['proof_name'] }}</a></p>
                <p class="mt-1 text-[11px] text-gray-400">{{ __('vehicle.paidnotice.proof_replace_hint') }}</p>
            @else
                <p class="text-sm font-medium text-gray-700">{{ __('vehicle.paidnotice.paste_hint') }}</p>
                <p class="mt-0.5 text-[11px] text-gray-400">{{ __('vehicle.paidnotice.paste_sub') }}</p>
            @endif
            <label class="mt-2 inline-flex cursor-pointer items-center gap-1 rounded border border-gray-300 bg-white px-2 py-1 text-xs text-gray-600 hover:border-primary hover:text-primary-text"
                   wire:loading.class="opacity-40" wire:target="paidProofUpload">
                📎 {{ __('vehicle.paidnotice.pick_file') }}
                <input type="file" wire:model="paidProofUpload" accept="image/*,.pdf" class="hidden">
            </label>
            @error('paidProofUpload')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
        </div>
        @unless($pnV3)
        <p class="mt-2 rounded bg-amber-50 px-2 py-1.5 text-[11px] text-amber-800">{{ __('vehicle.paidnotice.proof_v3_off') }}</p>
        @endunless

        <div class="mt-4 flex flex-wrap justify-end gap-2">
            <button type="button" wire:click="cancelPaidNotice" class="h-9 rounded-lg border border-gray-300 px-4 text-sm text-gray-700 hover:bg-gray-50">{{ __('cash.account.cancel') }}</button>
            <button type="button" wire:click="sendPaidNotice(false)" wire:loading.attr="disabled" class="h-9 rounded-lg border border-amber-500 px-4 text-sm font-medium text-amber-700 hover:bg-amber-50">{{ __('vehicle.paidnotice.send_without') }}</button>
            <button type="button" wire:click="sendPaidNotice(true)" wire:loading.attr="disabled" @disabled(! $pnHasFile)
                    class="h-9 rounded-lg bg-amber-500 px-4 text-sm font-semibold text-white hover:bg-amber-600 disabled:cursor-not-allowed disabled:opacity-40">{{ __('vehicle.paidnotice.send_with') }}</button>
        </div>
    </div>
</div>
@endif

@endisland

{{-- 🏦 은행 서류 모달 (jin 2026-11-24) — 패널 서류탭·목록 선택 두 입구가 같은 컴포넌트를 연다(섬 밖에 한 번만). --}}
<livewire:erp.vehicles.bank-remittance :key="'bank-remittance'" />
{{-- 🧩 품목 창 — 상태를 가진 자식이라 key 를 고정한다(SKILLS §8 #139). --}}
<livewire:erp.vehicles.item-panel :key="'item-panel'" />

</div>{{-- /root --}}
