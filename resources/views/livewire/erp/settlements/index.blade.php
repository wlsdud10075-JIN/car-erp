<?php

use App\Models\ApprovalRequest;
use App\Models\Salesman;
use App\Models\Settlement;
use App\Models\Vehicle;
use App\Services\SettlementGateOverrideService;
use App\Support\ListFilters;
use App\Support\ListSearch;
use App\Support\SearchTerm;
use Illuminate\Validation\ValidationException;
use App\Support\StackedHeaderSort;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new #[Layout('components.layouts.app')] class extends Component
{
    use WithPagination;

    // ── 목록 필터 ──────────────────────────────────────────────────
    use ListSearch;    // 🔎 검색공용 — 이 화면의 검색 규칙은 Settlement::scopeSearchTerm(차량번호·비고)이라 applySearch 를 덮어쓴다
    use ListFilters { chipClick as protected listChipClick; }   // 🏷️ 필터칩공용 — 행 뱃지 「내수」·「○월에서 이동」
    use StackedHeaderSort {   // 🔼🔽 헤더정렬공용 (jin 2026-11-22 «헤더가 있는 곳은 전체 적용»)
        clickSort as stackedClickSort;
    }

    /** 헤더 키 → 정렬 선언(`applySortSpec`). 입금률·총마진·마진율·정산액·실지급액은 **저장하지 않고 매번 계산하는 값**이라 뺐다(SQL 로 정렬할 수 없다 — 공식을 SQL 에 옮기면 두 벌이 된다). */
    private const SORTABLE = [
        'vehicle_no' => ['rel', 'vehicles', 'settlements.vehicle_id', 'vehicle_number'],
        'salesman' => ['rel', 'salesmen', 'settlements.salesman_id'],
        'progress' => ['order', '(SELECT progress_status_cache FROM vehicles WHERE vehicles.id = settlements.vehicle_id LIMIT 1)', self::PROGRESS_ORDER],   // 업무 순서(글자순 아님)
        'type' => ['text', 'settlement_type'],
        'purchase_price' => ['rel', 'vehicles', 'settlements.vehicle_id', 'purchase_price'],
        'exchange_diff' => ['col', 'exchange_difference_krw'],
        'status' => ['order', 'settlement_status', ['pending', 'calculating', 'confirmed', 'paid']],   // 대기 → 계산중 → 확정 → 지급
        'secondary' => ['order', 'secondary_status', ['pending', 'closed']],                           // 2차 대기 → 마감(2차 없는 줄은 뒤)
    ];

    /**
     * 🧮 **계산 칸 정렬** (jin 2026-11-22 «이건 정말 정렬하고 싶지» → (가)) — 입금률·총마진·마진율·정산액·실지급액은 저장하지 않고
     *    매번 계산하는 값이라 SQL 로 줄을 못 세운다. 그래서 **지금 조건에 걸린 정산을 전부 계산해 줄 세운 뒤 그 페이지만** 그린다.
     *    - 공식을 SQL 에 옮기지 않는다(두 벌이 되면 화면 숫자와 순서가 어긋난다) — 값은 화면이 찍는 그 accessor 다.
     *    - 상한 `COMPUTED_SORT_MAX` — ssancarerp 실측(11-22) 한 달 430~603건 · 1,000건 계산 0.98초. 넘으면 정렬하지 않고 안내한다
     *      (이 화면은 30초마다 다시 그려서 그 계산이 반복된다).
     *    - 계산 칸은 **한 칸만**(겹쳐 누르기 없음) — 누르면 다른 정렬은 풀린다. ▼(큰 것부터) → ▲ → 기본.
     */
    private const COMPUTED_SORT = ['paid_ratio', 'total_margin', 'margin_rate', 'settlement_amount', 'actual_payout'];

    public const COMPUTED_SORT_MAX = 1000;

    private function computedSortValue(Settlement $s, string $key): int|float|null
    {
        return match ($key) {
            'paid_ratio' => ($r = $s->vehicle?->unpaid_ratio) === null ? null : 1 - $r,
            'total_margin' => $s->display_margin,
            'margin_rate' => $s->margin_rate,
            'settlement_amount' => $s->settlement_amount,
            'actual_payout' => $s->actual_payout,
        };
    }

    protected function sortableKeys(): array
    {
        return array_merge(array_keys(self::SORTABLE), self::COMPUTED_SORT);
    }

    public function clickSort(string $col): void
    {
        $toComputed = in_array($col, self::COMPUTED_SORT, true);
        if (! $toComputed && ! in_array($this->sortColumn, self::COMPUTED_SORT, true)) {
            $this->stackedClickSort($col);

            return;
        }
        if (! $this->sortable($col)) {
            return;
        }
        // 🔽 금액·계산 칸은 **큰 것부터**(▼ → ▲ → 기본) — jin 2026-11-22 «두 번 눌러야 최고 금액이 맨 위로 온다». 글자 칸은 종전대로 ▲ 먼저.
        if ($this->sortColumn === $col) {
            if ($this->sortDirection === ($toComputed ? 'asc' : 'desc')) {
                $this->resetSort();
            } else {
                $this->setSort($col);   // 방향 뒤집기
            }

            return;
        }
        if ($toComputed && $this->sortColumn !== $col && ($n = $this->settlementsBaseQuery()->count()) > self::COMPUTED_SORT_MAX) {
            $this->dispatch('notify', message: __('settlement.computed_sort_too_many', ['count' => number_format($n), 'max' => number_format(self::COMPUTED_SORT_MAX)]), type: 'warning');

            return;
        }
        $this->setSort($col);   // 그 칸 하나만
        if ($toComputed) {
            $this->sortDirection = 'desc';
        }
    }

    protected function applySortKey($q, string $col, string $dir)
    {
        return $this->applySortSpec($q, self::SORTABLE[$col], $dir);
    }

    protected function descFirstKeys(): array
    {
        return ['purchase_price', 'exchange_diff'];   // 금액 칸 — 첫 클릭에 큰 것부터
    }

    protected function afterSortChanged(): void
    {
        unset($this->settlements);
        $this->resetPage();
    }


    protected function searchColumns(): array
    {
        return [];   // 선언 대신 스코프를 부른다(applySearch)
    }

    protected function applySearch(\Illuminate\Database\Eloquent\Builder $q): \Illuminate\Database\Eloquent\Builder
    {
        return SearchTerm::of($this->search) === '' ? $q : $q->searchTerm($this->search);
    }

    /** 🏷️ 행 뱃지와 같은 모양의 칩(jin 2026-11-22) — 내수 정산 · 보류가 풀려 마감된 달에서 옮겨진 정산. */
    protected function filterChips(): array
    {
        return [
            'domestic' => ['type' => 'bool', 'label' => __('vehicle.domestic.badge'), 'title' => __('settlement.domestic_hint'),
                'class' => 'whitespace-nowrap rounded-full bg-teal-100 px-1.5 py-0.5 text-[10px] font-bold text-teal-700', 'column' => 'is_domestic'],
            'reanchored' => ['type' => 'bool', 'label' => __('settlement.reanchored.chip'), 'class' => 'badge badge-blue',
                'apply' => fn ($q) => $q->whereNotNull('reanchored_from')],
        ];
    }

    /**
     * 🔗 **딥링크로도 걸 수 있다** (jin 2026-09-14) — 업무 대시보드 「정산 대기」 카드용.
     * 카드는 전 기간을 세는데 이 화면은 이번 귀속월로 열려서 **「10건이라더니 눌러보니 0건」**이 됐다.
     * ⚠️ 이 값이 실려 오면 **월 기본값을 걸지 않는다**(mount 참조) — 지급보류 딥링크와 같은 이유다.
     */
    #[Url(as: 'status')] public string $statusFilter = '';

    /**
     * 🔗 2차 정산 마감 대기 딥링크 (jin 2026-09-14) — 업무 대시보드 재무 카드용.
     * 이 화면엔 원래 **2차 상태로 거르는 수단이 없어서**, 카드를 눌러도 무엇을 봐야 할지 알 수 없었다.
     */
    #[Url(as: 'secondary')] public string $secondaryFilter = '';

    // 지급 게이트 (jin 2026-07-08) — 미수로 지급보류된 확정 정산만 보기(재무 대시보드 딥링크 ?held=1).
    //   URL 파라미터명 = 'held' (as 별칭). 재무 대시보드 '미수로 지급보류' 클릭 → ?held=1.
    #[Url(as: 'held')] public bool $heldOnly = false;
    // 게이트 예외 (jin 2026-09-12) — docs/design/settlement-gate-exception.md
    #[Url(as: 'ovr')] public bool $overrideOnly = false;
    public bool $showGateCandidates = false;
    public string $gateSearch = '';
    public int $gatePage = 1;
    public array $gateRows = [];
    public int $gateTotal = 0;
    public int $gatePages = 1;
    private const GATE_PER_PAGE = 20;
    public ?int $gateVehicleId = null;
    public ?int $gateSettlementId = null;
    public string $gateReason = '';

    public int $salesmanFilter = 0;

    public string $dateFrom = '';

    public string $dateTo = '';

    // 2026-06-24 — 정산 월(월급 귀속월) 솔팅. 기준 = created_at(정산 발생/거래완료월, jin 결정).
    // 'YYYY-MM' 형식. 빈 문자열 = 전체. 1일~말일 일한 정산 → 다음달 10일 지급 주기를 월 단위로 묶음.
    #[Url] public string $monthFilter = '';

    #[Url] public int $perPage = 10;

    /**
     * 담당자별 합계 펼침 — **기본 접힘**.
     *
     * 🚨 이게 성능의 핵심이다. 이 합계는 **필터에 걸린 정산 전부를 순회**하며 행마다
     *    총마진·정산액·실지급액 accessor 를 돈다. 실측(ssancarerp 3,815건) 7.9초다.
     *    게다가 이 화면은 `wire:poll.30s` 라 **30초마다 그 비용이 반복**된다.
     * 🔑 **Alpine 으로 숨기는 것으로는 안 줄어든다** — 서버가 HTML 을 다 만들어 보낸다.
     *    서버 계산까지 빼려면 접힘이 **서버 상태**여야 하고, 접혀 있으면 Blade 가
     *    `$this->salesmanSummaries` 를 아예 안 부른다(그러면 `#[Computed]` 도 안 돈다).
     */
    #[Url(as: 'sum')]
    public bool $showSummaries = false;

    // 🔗 관리자 대시보드 「인원별 회사기여」 이름 클릭 → 그 담당자 카드가 펼쳐진 채 열린다 (월정산 v3, jin 2026-10-08)
    #[Url(as: 'focus')]
    public int $focusSalesmanId = 0;

    // ── 슬라이드 패널 ─────────────────────────────────────────────
    public bool $showPanel = false;

    public ?int $editingId = null;

    // ── 폼 필드 ───────────────────────────────────────────────────
    public ?int $vehicle_id = null;

    public string $vehicleSearch = '';

    public ?int $salesman_id = null;

    public string $settlement_type = 'ratio';

    public ?float $settlement_ratio = null;

    public ?float $per_unit_amount = null;

    public float $other_deduction = 0;

    public string $settlement_status = 'pending';

    public string $note = '';

    // 정산 락 개편 (jin 2026-07-24) — 마감(closed) 정산 회계 재조정(잠금 해제) 모달.
    //   잠금 원인이 2차 정산 마감이므로 잠금 해제도 정산 화면에서 시작 → 차량 편집으로 이동해 수정.
    public bool $showReadjustModal = false;

    public string $readjustReason = '';

    public ?int $readjustVehicleId = null;


    public function updatedPerPage(): void
    {
        if (! in_array($this->perPage, [10, 30, 50, 100], true)) {
            $this->perPage = 10;
        }
        $this->resetPage();
    }

    public function updatedMonthFilter(): void
    {
        $this->resetPage();
    }

    // 2026-06-24 — 드롭다운에 노출할 정산 월 목록 (귀속월 기준, 최신순).
    // 귀속월 = payrollMonthOf(confirmed_at ?? created_at) — 재무확정일 앵커 + 10일 cutoff (jin 2026-07-02).
    //   앵커=confirmed_at: 거래완료 아니어도 완납되면 정산 진행하므로 '확정 시점'이 귀속월 결정 (jin).
    //   pending(confirmed_at=null)은 created_at 로 잠정 배치. import 백데이트분은 confirmed_at=created_at 로 정렬됨.
    // DATE_FORMAT 은 MySQL 전용 → 테스트 SQLite 호환 위해 PHP 에서 포맷 (project_db_tier_mismatch).
    // A-3 (2026-07-08) — 귀속월 = attributed_month(완납월, 달력 1일~말일) 우선. NULL(백필 전)은 payrollMonthOf fallback.
    #[Computed]
    public function availableMonths(): array
    {
        return Settlement::query()
            ->get(['attributed_month', 'confirmed_at', 'created_at'])
            ->map(fn ($s) => $s->attributed_month
                ? $s->attributed_month->format('Y-m')
                : \App\Support\SettlementCkBatch::payrollMonthOf($s->confirmed_at ?? $s->created_at))
            ->unique()
            ->sortDesc()
            ->values()
            ->toArray();
    }

    // monthFilter('YYYY-MM') → attributed_month 우선. NULL 은 기존 COALESCE 앵커[M/10,(M+1)/10) fallback (submitForMonth 와 동일).
    private function monthScope(): \Closure
    {
        if ($this->monthFilter === '') {
            return fn ($q) => $q;
        }
        $monthStart = $this->monthFilter.'-01';
        [$start, $end] = \App\Support\SettlementCkBatch::monthRange($this->monthFilter);
        $s = $start->format('Y-m-d H:i:s');
        $e = $end->format('Y-m-d H:i:s');

        return fn ($q) => $q->where(function ($q2) use ($monthStart, $s, $e) {
            // 성능(jin 2026-07-23): attributed_month 인덱스 유지 위해 whereDate(DATE())→시간경계 범위.
            //   ⚠ SQLite(테스트)는 date 를 'Y-m-d 00:00:00' 저장 → plain where 불일치. 명시 경계로 양쪽 DB 안전.
            //   (ssancar 504 교훈 패턴② / DB tier 불일치 대응)
            $q2->whereBetween('attributed_month', [$monthStart.' 00:00:00', $monthStart.' 23:59:59'])
                ->orWhere(function ($q3) use ($s, $e) {
                    $q3->whereNull('attributed_month')
                        ->whereRaw('COALESCE(confirmed_at, created_at) >= ?', [$s])
                        ->whereRaw('COALESCE(confirmed_at, created_at) < ?', [$e]);
                });
        });
    }

    public function mount(): void
    {
        // 🧮 볼 사람 지정(jin 2026-11-28) — 라우트(settlement 미들웨어)는 사내직원관리·재무 처리와 같이 쓰므로 이 화면만 여기서 다시 좁힌다.
        abort_unless((bool) auth()->user()?->canSeeSettlementScreen(), 403);

        // 🔗 대시보드 앵커 — 담당자별 합계를 펼친 채 들어온다(월은 URL 의 month 가 이긴다 — #[Url] 이 mount 전에 채운다).
        if ($this->focusSalesmanId > 0) {
            $this->showSummaries = true;
        }

        // 재무 대시보드 '미수로 지급보류' 딥링크(?held=1) 진입 시 = 전체담당자 + 지급보류만.
        //
        // ⚠️ 딥링크엔 **월 기본값을 걸지 않는다** — 지급보류는 달과 무관한 「잔액」이라
        //    이번 달로 좁히면 대시보드가 센 건수와 화면이 갈린다.
        if ($this->heldOnly) {
            $this->salesmanFilter = 0;

            return;
        }

        // 🔗 상태 딥링크도 같은 이유로 월 기본값을 안 건다 (jin 2026-09-14).
        //    「정산 대기」·「2차 마감 대기」는 **달과 무관한 잔량**이라, 이번 달로 좁히면
        //    대시보드가 센 건수와 화면이 갈린다 — 실제로 「10건이라더니 눌러보니 0건」이었다.
        if ($this->statusFilter !== '' || $this->secondaryFilter !== '') {
            return;
        }

        // 월 필터 기본값 = 이번 달 (jin 2026-08-28).
        //
        // 🚨 성능이 이유다. 담당자별 합계는 필터에 걸린 정산 **전부**를 PHP 로 순회하며
        //    행마다 총마진·정산액 accessor 를 돈다 — 전 기간(ssancarerp 3,815건)이면 8.1초다.
        //    월로 좁히면 ~1.3초. 목록 SQL 도 같이 좁아진다.
        // 🧭 「전 기간」은 없어지지 않았다 — 월 선택을 '전체'로 비우면 그대로 나온다(그때만 8.1초).
        // ⚠️ URL 에 month 가 실려 오면 그 값이 이긴다(#[Url] 이 mount 전에 채운다).
        // 🚨 `now()->format('Y-m')` 이 아니다 — 귀속월 경계가 **10일**이라(monthRange = [M/10, (M+1)/10))
        //    매월 1~9일에는 그 달 라벨의 범위가 아직 시작도 안 했다. 그대로 쓰면 그 9일 동안
        //    **오늘 만들어진 정산이 기본 화면에서 통째로 사라진다**(2026-09-01 실측으로 발견).
        //    역함수 단일 출처 = SettlementCkBatch::payrollMonthOf (백필 명령·집계가 쓰는 것과 같다).
        if ($this->monthFilter === '') {
            $this->monthFilter = \App\Support\SettlementCkBatch::payrollMonthOf(now());
        }
    }

    // ── 목록 ──────────────────────────────────────────────────────

    #[Computed]
    public function settlements()
    {
        $q = $this->settlementsBaseQuery()
            // 💡 `receivableHistories` 가 빠져 있었다 — 미수(→ 정산환율 → 마진·마진율)가 그것을 읽는다.
            //    이 화면은 `wire:poll.30s` 라 30초마다 행 수만큼 쿼리가 더 나갔다.
            ->with(['vehicle.finalPayments', 'vehicle.purchaseBalancePayments', 'vehicle.receivableHistories', 'salesman', 'latestPayApproval.approver']);

        if (in_array($this->sortColumn, self::COMPUTED_SORT, true)) {
            if (($page = $this->paginateByComputedSort($q)) !== null) {
                return $page;
            }
            [$this->sortColumn, $this->sortDirection, $this->sortExtra] = ['', 'asc', []];   // 조건이 넓어져 상한을 넘었다 — 기본 정렬로
        }

        return $q
            // 🔼🔽 헤더를 눌렀으면 그 순서, 아니면 종전 기본(최근 생성순).
            ->when(! $this->isDefaultSort(), fn ($q) => $this->applyStackedSort($q), fn ($q) => $q
                ->latest()
                // 동점 tie-break (jin 2026-09-11) — 정렬키가 같은 행의 순서는 DB 가 안 정해 준다.
                //   페이지네이션에서 같은 행이 두 페이지에 나오거나 통째로 빠질 수 있다(SKILLS §8 #92).
                ->orderByDesc('id'))
            ->paginate($this->perPage);
    }

    /** 계산 칸 정렬 — 걸린 정산을 200건씩 계산해 (id → 값)만 남기고, 줄 세운 뒤 이 페이지의 id 만 다시 읽는다. 상한을 넘으면 null. */
    private function paginateByComputedSort($q): ?\Illuminate\Pagination\LengthAwarePaginator
    {
        $total = (clone $q)->count();
        if ($total > self::COMPUTED_SORT_MAX) {
            return null;
        }
        $key = $this->sortColumn;
        $values = [];
        (clone $q)->chunkById(200, function ($rows) use (&$values, $key) {
            foreach ($rows as $s) {
                $values[$s->id] = $this->computedSortValue($s, $key);
            }
        });
        $desc = $this->sortDirection === 'desc';
        $ids = array_keys($values);
        usort($ids, function ($a, $b) use ($values, $desc) {
            [$va, $vb] = [$values[$a], $values[$b]];
            if ($va === null || $vb === null) {   // 값 없는 줄(환율 미입력·내수 마진율)은 방향과 무관하게 뒤
                return ($va === null) <=> ($vb === null) ?: $a <=> $b;
            }

            return ($desc ? $vb <=> $va : $va <=> $vb) ?: $a <=> $b;
        });
        $perPage = max(1, $this->perPage);
        $page = max(1, min((int) $this->getPage(), (int) ceil(max(1, $total) / $perPage)));
        $pageIds = array_slice($ids, ($page - 1) * $perPage, $perPage);
        $rows = (clone $q)->whereIn('settlements.id', $pageIds)->get()->sortBy(fn ($s) => array_search($s->id, $pageIds, true))->values();

        return new \Illuminate\Pagination\LengthAwarePaginator($rows, $total, $perPage, $page, ['path' => request()->url()]);
    }

    /** 목록 조건(검색·칩·상태·담당자·월·기간) — 목록·계산 칸 정렬·건수 확인이 같이 쓴다. */
    private function settlementsBaseQuery()
    {
        return Settlement::query()
            // 🚪 프리랜서 퇴사자의 미배치 정산은 「퇴사자 정산」 표 안에서만 확정·예외 처리한다(jin 2026-10-15) — 여기 섞이지 않는다.
            ->notReservedForLeaverBatch()
            // 🚪 퇴사 정산으로 이미 나간 건도 빼다(jin 2026-11-05) — 담당자를 고르면 다시 보인다(2차 마감용).
            ->when(! $this->salesmanFilter, fn ($q) => $q->notInLeaverBatch())
            ->tap(fn ($q) => $this->applySearch($q))
            ->tap(fn ($q) => $this->applyChipFilters($q))
            ->when($this->statusFilter, fn ($q) => $q->where('settlement_status', $this->statusFilter))
            ->when($this->heldOnly, fn ($q) => $q->payoutHeldByUnpaid())
            ->when($this->secondaryFilter, fn ($q) => $q->secondaryFilter($this->secondaryFilter))
            ->when($this->overrideOnly, fn ($q) => $q->whereNotNull('gate_override_at'))
            ->when($this->salesmanFilter, fn ($q) => $q->where('salesman_id', $this->salesmanFilter))
            ->when($this->monthFilter, $this->monthScope())
            ->when($this->dateFrom, fn ($q) => $q->whereHas('vehicle', fn ($q2) => $q2->where('purchase_date', '>=', $this->dateFrom)
            ))
            ->when($this->dateTo, fn ($q) => $q->whereHas('vehicle', fn ($q2) => $q2->where('purchase_date', '<=', $this->dateTo)
            ));
    }

    #[Computed]
    public function salesmen()
    {
        return Salesman::query()->sales()->orderBy('name')->get(['id', 'name']);   // sales() = 검차직원 제외(월정산 v3) — 급여는 PayrollEntry 로, 조정 줄 대상이 아니다
    }

    /** 지급보류(미수)만 보기 토글 — 재무 대시보드 딥링크와 동일 필터. */
    public function toggleHeld(): void
    {
        $this->heldOnly = ! $this->heldOnly;

        // 🚨 켤 때는 **월 필터를 푼다** — 지급보류는 달과 무관한 「잔액」이다(미수는 기간으로 안 자른다).
        //    월 기본값(mount)이 생긴 뒤로, 안 풀면 이번 달에 만든 정산만 보여 «보류가 없다»로 읽힌다.
        //    딥링크(?held=1)가 mount 에서 월을 안 거는 것과 같은 규칙이다.
        if ($this->heldOnly) {
            $this->monthFilter = '';
        }

        $this->resetPage();
    }

    // ── 게이트 예외 (jin 2026-09-12) ────────────────────────────────
    //    정본 = docs/design/settlement-gate-exception.md
    //    🚫 판정·생성·해제 조건을 여기 옮겨 적지 말 것 — 전부 SettlementGateOverrideService 다.

    /**
     * 「예외 대상」 목록을 연다.
     *
     * 🚨 **버튼으로만 계산한다.** 이 화면은 `wire:poll.30s` 라 상시 렌더에 올리면
     *    30초마다 후보 전량의 미수 accessor 가 돈다(§8 #67 의 그 자리).
     * 🚫 헤더에 건수 뱃지를 달지 말 것 — SQL 근사치는 조건 복제가 되고, 틀린 숫자는 없는 것보다 나쁘다.
     */
    public function openGateCandidates(): void
    {
        abort_unless(auth()->user()?->canConfirmFinance(), 403, __('settlement.gate.forbidden'));
        $this->gateVehicleId = null;
        $this->gateReason = '';
        $this->gateSettlementId = null;
        $this->gateSearch = '';
        $this->gatePage = 1;
        $this->showGateCandidates = true;
        $this->loadGateCandidates();
    }

    public function closeGateCandidates(): void
    {
        $this->showGateCandidates = false;
        $this->gateVehicleId = null;
        $this->gateReason = '';
        $this->gateSettlementId = null;
        $this->gateSearch = '';
        $this->gatePage = 1;
        $this->gateRows = [];
        $this->gateTotal = 0;
        $this->gatePages = 1;
    }

    /**
     * 「예외 대상」을 **한 번 계산해 그 페이지만 담아 둔다**.
     *
     * 🚨 **computed 를 화면에서 직접 쓰면 안 된다** — 이 화면은 `wire:poll.30s` 라 모달을 열어둔
     *    30초마다 후보 전량의 미수 accessor 가 다시 돈다(싼카 458대). 담아 두면 poll 은 공짜다.
     * 🧭 그래서 목록이 **저절로 갱신되지 않는다** — [새로고침] 버튼을 둔다. 예외를 걸고 나면
     *    이 함수가 다시 돌아 그 행이 빠진다.
     * 💾 담는 것은 **모델이 아니라 표시용 배열**이다. 모델을 담으면 Livewire 페이로드가 통째로 커진다.
     */
    public function loadGateCandidates(): void
    {
        $all = app(SettlementGateOverrideService::class)->candidates($this->gateSearch);

        $this->gateTotal = $all->count();
        $this->gatePages = max(1, (int) ceil($this->gateTotal / self::GATE_PER_PAGE));
        $this->gatePage = min(max(1, $this->gatePage), $this->gatePages);

        $this->gateRows = $all
            ->slice(($this->gatePage - 1) * self::GATE_PER_PAGE, self::GATE_PER_PAGE)
            ->map(function (Vehicle $v) {
                $unpaid = (float) $v->sale_unpaid_amount;
                $freight = (float) ($v->transport_fee ?? 0);

                return [
                    'id' => $v->id,
                    'plate' => $v->vehicle_number,
                    'salesman' => $v->salesman?->name ?? '-',
                    'currency' => $v->currency ?: 'KRW',
                    'unpaid' => $unpaid,
                    'freight' => $freight,
                    // 「미수가 운임비와 같다」 = 눌러도 되는 건이라는 **유일한 단서**다(§3-8).
                    //   판정이 아니라 표시다 — 입금이 항목별로 귀속되지 않아 우연히 맞을 수 있다.
                    'same_as_freight' => $freight > 0 && abs($unpaid - $freight) < 0.01,
                    // 서비스가 후보를 고르며 계산해 담아 둔 값(중복 계산 방지).
                    'blockers' => $v->gateBlockers ?? $v->settlementBlockers(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * 검색 실행 — **치는 동안이 아니라 누를 때** 조회한다(`SearchRequiresButtonTest`).
     *
     * 🚨 이 목록은 행마다 미수 accessor 를 타므로 한 글자마다 조회하면 그대로 비용이 곱해진다.
     * ⚠️ 이름을 `gateSearch()` 로 짓지 말 것 — 같은 이름의 프로퍼티가 있어 **버튼이 요청조차
     *    안 보내고 조용히 죽는다**(SKILLS §8 #32, 이 프로젝트에서 2번 발생).
     */
    public function searchGateNow(): void
    {
        $this->gatePage = 1;
        $this->loadGateCandidates();
    }

    public function gatePageMove(int $delta): void
    {
        $this->gatePage = max(1, $this->gatePage + $delta);
        $this->loadGateCandidates();
    }

    /** 사유 입력 단계로 — 제안 문구를 미리 채운다(판정 아님, 사람이 고쳐 쓴다). */
    public function startGateOverride(int $vehicleId): void
    {
        abort_unless(auth()->user()?->canConfirmFinance(), 403, __('settlement.gate.forbidden'));
        $vehicle = Vehicle::find($vehicleId);
        if (! $vehicle) {
            return;
        }
        $this->gateVehicleId = $vehicleId;
        $this->gateSettlementId = null;
        $this->gateReason = app(SettlementGateOverrideService::class)->suggestReason($vehicle);
    }

    /** 이미 있는 정산(지급보류)에 예외를 건다 — 부 통로. */
    public function startGateOverrideForSettlement(int $settlementId): void
    {
        abort_unless(auth()->user()?->canConfirmFinance(), 403, __('settlement.gate.forbidden'));
        $s = Settlement::with('vehicle')->find($settlementId);
        if (! $s) {
            return;
        }
        $this->gateSettlementId = $settlementId;
        $this->gateVehicleId = null;
        $this->gateReason = $s->vehicle
            ? app(SettlementGateOverrideService::class)->suggestReason($s->vehicle)
            : '';
    }

    public function cancelGateOverride(): void
    {
        $this->gateVehicleId = null;
        $this->gateSettlementId = null;
        $this->gateReason = '';
    }

    public function confirmGateOverride(): void
    {
        $user = auth()->user();
        abort_unless($user?->canConfirmFinance(), 403, __('settlement.gate.forbidden'));

        $svc = app(SettlementGateOverrideService::class);
        try {
            if ($this->gateSettlementId) {
                $svc->applyToExisting(Settlement::findOrFail($this->gateSettlementId), $user, $this->gateReason);
            } elseif ($this->gateVehicleId) {
                $svc->createWithOverride(Vehicle::findOrFail($this->gateVehicleId), $user, $this->gateReason);
            } else {
                return;
            }
        } catch (\DomainException $e) {
            $this->dispatch('notify', message: $e->getMessage(), type: 'error');

            return;
        }

        $this->gateVehicleId = null;
        $this->gateSettlementId = null;
        $this->gateReason = '';
        unset($this->settlements, $this->salesmanSummaries, $this->leaverRows, $this->leaverOpenCount);
        if ($this->showGateCandidates) {
            // 검색어를 지우고 전체 목록 첫 쪽으로 돌아간다 (jin 2026-12-02 — 검색한 채로 남으면
            //   방금 처리한 차가 빠진 「결과 없음」 화면이 되어 다음 차를 찾기 불편했다).
            $this->gateSearch = '';
            $this->gatePage = 1;
            $this->loadGateCandidates();   // 방금 만든 건은 목록에서 빠진다
        }
        session()->flash('success', __('settlement.gate.done'));
    }

    public function releaseGateOverride(int $id): void
    {
        $user = auth()->user();
        abort_unless($user?->canConfirmFinance(), 403, __('settlement.gate.forbidden'));

        try {
            app(SettlementGateOverrideService::class)->release(Settlement::findOrFail($id), $user);
        } catch (\DomainException $e) {
            $this->dispatch('notify', message: $e->getMessage(), type: 'error');

            return;
        }

        unset($this->settlements, $this->salesmanSummaries, $this->leaverRows, $this->leaverOpenCount);
        session()->flash('success', __('settlement.gate.released'));
    }

    /**
     * 🏷️ **2차 필터 축** (jin 2026-12-03 «비용대기, 2차가능, 게이트예외 필터축 및 필터줄 추가» · 12-05) — 칩 세 개.
     *
     * 겉모양은 필터칩공용(`<x-erp.filter-chips>`)이고, 상태는 **종전 프로퍼티 그대로**다(`secondaryFilter` · `overrideOnly`) —
     * 대시보드 딥링크(`?secondary=pending`) · 엑셀 내려받기 · 일괄 마감이 전부 그 값을 읽는다. 그래서 칩 클릭을 화면이 먼저 받고,
     * 이 두 축이 아니면 공용(`listChipClick`)으로 넘긴다.
     *   - 비용 대기 ↔ 2차 가능 = 하나만(다시 누르면 해제). 고르는 칸(2차 전체 · 2차 대기 · 최종 마무리)과 같은 값을 쓴다.
     *   - 게이트 예외 = 보기용(jin 12-03). 🔀 구 「예외 처리만」 버튼은 켤 때 월 필터를 풀었다 — 칩은 **풀지 않는다**
     *     (비용 대기 일괄 마감이 귀속월을 고른 상태에서만 되므로, 칩을 누르다 달이 풀리면 버튼이 사라진다).
     */
    public function chipClick(string $axis, string $value = '1'): void
    {
        if ($axis === 'secondary') {
            if (in_array($value, ['waiting', 'ready'], true)) {
                $this->secondaryFilter = $this->secondaryFilter === $value ? '' : $value;
                $this->resetPage();
            }

            return;
        }
        if ($axis === 'gate') {
            $this->overrideOnly = ! $this->overrideOnly;
            $this->resetPage();

            return;
        }
        $this->listChipClick($axis, $value);
    }

    /**
     * 2차 필터 축의 칩 모양 + 건수 — 지금 걸린 다른 필터(검색 · 상태 · 담당자 · 귀속월 · 칩) 안에서 센다.
     * ⚠️ 이 화면은 wire:poll.30s 다 — **순수 SQL count 세 번**이어야 한다(accessor 금지, secondaryPendingCount 와 같은 이유).
     *    비용 대기 · 2차 가능 건수는 게이트 예외 칩이 켜져 있으면 그 안에서, 게이트 예외 건수는 고른 2차 상태 안에서 센다
     *    (= 그 칩을 눌렀을 때 목록에 나올 건수).
     */
    #[Computed]
    public function secondaryChipAxes(): array
    {
        $base = fn () => Settlement::query()
            ->notReservedForLeaverBatch()
            ->when(! $this->salesmanFilter, fn ($q) => $q->notInLeaverBatch())
            ->tap(fn ($q) => $this->applySearch($q))
            ->tap(fn ($q) => $this->applyChipFilters($q))
            ->when($this->statusFilter, fn ($q) => $q->where('settlement_status', $this->statusFilter))
            ->when($this->heldOnly, fn ($q) => $q->payoutHeldByUnpaid())
            ->when($this->salesmanFilter, fn ($q) => $q->where('salesman_id', $this->salesmanFilter))
            ->when($this->monthFilter, $this->monthScope())
            ->when($this->dateFrom, fn ($q) => $q->whereHas('vehicle', fn ($q2) => $q2->where('purchase_date', '>=', $this->dateFrom)))
            ->when($this->dateTo, fn ($q) => $q->whereHas('vehicle', fn ($q2) => $q2->where('purchase_date', '<=', $this->dateTo)));
        $state = fn (string $which) => $base()->when($this->overrideOnly, fn ($q) => $q->whereNotNull('gate_override_at'))->secondaryFilter($which)->count();

        return [
            ['axis' => 'secondary', 'chips' => [
                ['value' => 'waiting', 'label' => __('settlement.secondary.waiting'), 'class' => 'badge badge-amber', 'count' => $state('waiting'),
                    'title' => __('settlement.secondary_chip.waiting_title'), 'on' => $this->secondaryFilter === 'waiting'],
                ['value' => 'ready', 'label' => __('settlement.secondary.ready'), 'class' => 'badge badge-green', 'count' => $state('ready'),
                    'title' => __('settlement.secondary_chip.ready_title'), 'on' => $this->secondaryFilter === 'ready'],
            ]],
            ['axis' => 'gate', 'chips' => [
                ['value' => '1', 'label' => __('settlement.gate.badge'), 'class' => 'badge badge-amber',
                    'count' => $base()->when($this->secondaryFilter, fn ($q) => $q->secondaryFilter($this->secondaryFilter))->whereNotNull('gate_override_at')->count(),
                    'title' => __('settlement.secondary_chip.gate_title'), 'on' => $this->overrideOnly],
            ]],
        ];
    }

    // 2026-05-20 #2 피드백 — 영업담당자별 합계 (인원별 솔팅 + 합계 KPI).
    // 현재 statusFilter / monthFilter / dateFrom / dateTo 동일 적용 (목록 SQL 과 일치).
    // computed accessor (total_margin / settlement_amount / actual_payout) 사용 → PHP 집계.
    #[Computed]
    public function salesmanSummaries(): array
    {
        $all = Settlement::query()
            // ⚠️ salesman 컬럼을 제한하지 말 것 — per_unit_tier_enabled 가 안 실리면
            //    차등정산(tier) 담당자의 정산액이 10만 고정으로 계산돼 합계가 통째로 틀린다(실측 20,430,000→100,000).
            // 🚨 **잔금·회수이력을 같이 싣는다.** 아래 `sum('actual_payout')` 는 행마다
            //    총마진 → 판매금원화 → 정산환율 → **미수** 를 타고, 미수가 그 둘을 읽는다.
            //    안 실으면 행마다 2쿼리가 붙는다 — 실측(ssancarerp 3,815건) 7,837쿼리 / 19.3초.
            //    싣고 나면 209쿼리 / 7.9초.
            ->with(['vehicle.finalPayments', 'vehicle.receivableHistories', 'salesman'])
            ->notReservedForLeaverBatch()   // 🚪 퇴사자 미배치분은 퇴사자 표에서(2026-10-15)
            ->when(! $this->salesmanFilter, fn ($q) => $q->notInLeaverBatch())   // 🚪 퇴사 정산으로 이미 나간 건도(2026-11-05)
            ->when($this->statusFilter, fn ($q) => $q->where('settlement_status', $this->statusFilter))
            ->when($this->heldOnly, fn ($q) => $q->payoutHeldByUnpaid())
            ->when($this->secondaryFilter, fn ($q) => $q->secondaryFilter($this->secondaryFilter))
            ->when($this->overrideOnly, fn ($q) => $q->whereNotNull('gate_override_at'))
            ->when($this->monthFilter, $this->monthScope())
            ->when($this->dateFrom, fn ($q) => $q->whereHas('vehicle', fn ($q2) => $q2->where('purchase_date', '>=', $this->dateFrom)
            ))
            ->when($this->dateTo, fn ($q) => $q->whereHas('vehicle', fn ($q2) => $q2->where('purchase_date', '<=', $this->dateTo)
            ))
            ->get();

        // 미반영 매입취소 손실 (jin 2026-08-06) — 실무자가 정산관리만 보다가 월정산 손실 요약을 놓쳐서 추가.
        //   ⚠️ 표시 전용. 실제 차감은 「월정산 지급」 조정 1곳에서만 — 여기 합계에 더하면 이중 청구.
        $cancelLoss = Vehicle::unsettledCancelLossBySalesman();

        // 🧾 월정산 v3 사람 카드(미리보기) — 필터 범위의 정산으로 환산·실지급·회사 기여를 미리 본다. 인센티브는 제출 때.
        $v3Month = $this->monthFilter !== '' ? $this->monthFilter : now()->format('Y-m');
        $v3 = collect(\App\Services\Payout\BatchPayoutBreakdown::forMonthPreview($v3Month, $all)['people'])->keyBy('salesman_id');

        return $all->groupBy('salesman_id')->map(function ($group, $salesmanId) use ($cancelLoss, $v3) {
            $first = $group->first();
            $loss = $cancelLoss[(int) $salesmanId] ?? null;

            return [
                'salesman_id' => $salesmanId,
                'salesman_name' => $first->salesman?->name ?? __('settlement.summary_unassigned'),
                'count' => $group->count(),
                'total_margin_sum' => (int) $group->sum('display_margin'),   // karaba=영업이익 / 그 외=총마진
                'settlement_amount_sum' => (int) $group->sum('settlement_amount'),
                'actual_payout_sum' => (int) $group->sum('actual_payout'),
                // 내수(국내 판매) 소계 — 「일반정산 아래 내수정산이 나와서 합산」 (jin 2026-09-08).
                //   ⚠️ 합계(actual_payout_sum)에는 **이미 포함**돼 있다. 여기 둘은 그 안에서 갈라 보여주는 것뿐.
                //      따로 더하면 이중 계상이다.
                'domestic_count' => $group->where('is_domestic', true)->count(),
                'domestic_payout_sum' => (int) $group->where('is_domestic', true)->sum('actual_payout'),
                'export_payout_sum' => (int) $group->where('is_domestic', false)->sum('actual_payout'),
                // 미청산 이월 — Salesman accessor(단일 출처). 필터 무관 현재 잔액. 재무 사각지대 보완.
                'unconsumed_carryover' => (int) ($first->salesman?->unconsumed_carryover ?? 0),
                // 💱 2차 대기 건의 이월 예상 합 (jin 2026-10-06) — 아직 마감 전이라 미청산에 안 잡힌 차액. 필터 범위 안.
                'pending_carry_preview' => (int) $group->where('secondary_status', 'pending')
                    ->sum(fn (Settlement $s) => (int) ($s->secondaryBreakdown()['total'] ?? 0)),
                // 미반영 매입취소 손실 — 필터 무관 현재 잔액. 합계에는 미포함(월정산에서 차감).
                'cancel_loss' => (int) ($loss['sum'] ?? 0),
                'cancel_loss_plates' => $loss['plates'] ?? [],
                'v3' => $v3->get((int) $salesmanId),
            ];
        })->sortByDesc('actual_payout_sum')->values()->toArray();
    }

    /**
     * **다른 달에 남은 확정 대기** 건수 (jin 2026-08-28, 월 기본값과 세트).
     *
     * 🚨 월 기본값을 넣자마자 「숫자는 보이는데 행이 없다」가 생길 자리가 하나 열렸다 —
     *    `erp_settlement_confirm_wait` 알림톡은 **월 스코프가 없어 전체 pending 을 센다**.
     *    재무가 「확정 대기 40건」 카톡을 받고 들어와 31건만 보면 그게 곧 혼란이다.
     *    실측(2026-08-28) heymanerp 2026-06 2건 · 2026-07 7건 — **실재한다**.
     * 🧭 그래서 숨기지 않고 **다른 달에 몇 건 남았는지 화면이 스스로 말하게** 한다.
     *    (채권관리에서 완납 차를 완납 탭으로 데려간 것과 같은 처방)
     * ⚠️ 월 필터가 걸려 있을 때만 센다. `count()` 하나라 `wire:poll.30s` 에도 부담 없다.
     */
    #[Computed]
    public function pendingOutsideMonth(): int
    {
        if ($this->monthFilter === '') {
            return 0;
        }

        // 🧭 `whereNot(closure)` 로 뒤집지 않는다 — monthScope 는 OR 두 갈래(attributed_month /
        //    COALESCE 앵커)라 부정형이 헷갈리고, 실제로 0 이 나왔다. 전체에서 이 달을 빼는 게 명확하다.
        $base = fn () => Settlement::query()->whereIn('settlement_status', ['pending', 'calculating']);

        return max(0, $base()->count() - $base()->where($this->monthScope())->count());
    }

    /** 「다른 달 N건」 안내를 눌렀을 때 — 전 기간으로 푼다. */
    public function clearMonthFilter(): void
    {
        $this->monthFilter = '';
        $this->resetPage();
    }

    /** 담당자별 합계 펼치기/접기 — 접으면 다음 렌더부터 그 계산을 건너뛴다. */
    public function toggleSummaries(): void
    {
        $this->showSummaries = ! $this->showSummaries;
    }

    public function setSalesmanFilter(int $id): void
    {
        $this->salesmanFilter = $this->salesmanFilter === $id ? 0 : $id;
        $this->resetPage();
    }

    // ── 패널 차량 검색 ────────────────────────────────────────────

    #[Computed]
    public function vehicleSearchResults()
    {
        if (strlen(SearchTerm::of($this->vehicleSearch)) < 2) {
            return collect();
        }

        return Vehicle::query()->cars()   // 품목은 정산을 만들지 않는다
            ->where('vehicle_number', 'like', SearchTerm::like($this->vehicleSearch))
            ->with('salesman:id,name')
            ->limit(8)
            ->get(['id', 'vehicle_number', 'salesman_id']);
    }

    #[Computed]
    public function selectedVehicle(): ?Vehicle
    {
        if (! $this->vehicle_id) {
            return null;
        }

        return Vehicle::find($this->vehicle_id);
    }

    // ── 패널 마진 실시간 계산 ────────────────────────────────────

    /**
     * 드로어 미리보기용 건당 정산 — 모델과 **같은 규칙**(`Settlement::effective_per_unit_amount`)으로.
     * 재무가 건당액을 넣었으면 그 값, 비면 자동(승계 5만 · tier · tier OFF). 승계 판정은 담당자를 봐야 하므로 `salesman_id` 를 싣는다.
     */
    private function perUnitPreview(Vehicle $v): Settlement
    {
        $preview = new Settlement(['settlement_type' => 'per_unit']);
        $preview->salesman_id = (int) ($this->salesman_id ?: $v->salesman_id);
        $preview->per_unit_amount = ($this->per_unit_amount ?? null) !== null && (int) $this->per_unit_amount > 0
            ? (int) $this->per_unit_amount : null;
        $preview->setRelation('vehicle', $v);
        $preview->setRelation('salesman', $v->salesman);

        return $preview;
    }

    #[Computed]
    public function marginData(): array
    {
        $v = $this->selectedVehicle;
        if (! $v) {
            return [];
        }

        // 2026-05-21 정산 공식 재구조 — 엑셀 v2 기준 (Settlement 모델 accessor 와 동일 공식).
        // 판매금원화 = (sale_price + commission + auto_loading - tax_dc) × 정산환율 (면장 미포함)
        // 2026-08-06 (jin) — 정산환율 = 실효 입금환율(완납 외화) / 판매환율(그 외).
        //   ⚠️ karaba 이익율 정산은 아래에서 판매환율($rate)을 그대로 쓴다 — tier 공식이라 무관.
        $saleBase = (float) ($v->sale_price ?? 0)
            + (float) ($v->commission ?? 0)
            + (float) ($v->auto_loading ?? 0)
            - (float) ($v->tax_dc ?? 0);
        $rate = (float) ($v->exchange_rate ?? 0);
        // 💱 정산 환율은 **모델에 묻는다**(Settlement::settlementRate — 2026-11-17 환차 제외). 정산이 아직 없으면 그 차가 들어갈 귀속월로 판정.
        //    옮겨 적으면 미리보기(실효)와 실제 정산(판매환율)이 갈린다.
        $rateHolder = $this->editingId ? Settlement::find($this->editingId) : null;
        if (! $rateHolder) {
            $rateHolder = new Settlement(['attributed_month' => $v->settlementAttributionMonth()]);
            $rateHolder->is_domestic = $v->currency === 'KRW' && $v->isDomesticSale();
        }
        $rateHolder->setRelation('vehicle', $v);
        $settleRate = $rateHolder->settlementRate();
        $fxExcluded = $rateHolder->fxExcluded();
        $salesAmountKrw = (int) ($saleBase * $settleRate);

        $settlementSalesKrw = $salesAmountKrw - (int) ($v->cost_total ?? 0);

        // 판매마진 = 정산판매금원화 - (purchase_price + selling_fee)  ← 매입합계
        $purchaseTotal = (int) ($v->purchase_price ?? 0) + (int) ($v->selling_fee ?? 0);
        $salesMargin = $settlementSalesKrw - $purchaseTotal;

        $vatMargin = (int) (($v->purchase_price ?? 0) * 0.09);
        $totalMargin = (int) (($salesMargin + $vatMargin) * 0.9);   // × 0.9 = 부가세 10% 차감

        // karaba 이익율 정산 (Phase 3) — Settlement::karaba_* accessor 와 동일 공식 (미리보기 정합).
        //   판매가 = 차대금(sale_price) × 환율 (운임·부품 제외) / 영업이익 = 판매가 − (구매가 + 부대비용 − 매입세액).
        $isKaraba = \App\Models\Setting::isKaraba();
        $karabaSalesKrw = (int) round((float) ($v->sale_price ?? 0) * $rate);
        $karabaCosts = (int) ($v->cost_total ?? 0);
        $karabaVat = (int) ($v->purchase_vat_amount ?? 0);
        $operatingProfit = $karabaSalesKrw - ($purchaseTotal + $karabaCosts - $karabaVat);
        $profitRate = $karabaSalesKrw > 0 ? round($operatingProfit / $karabaSalesKrw * 100, 1) : null;

        // 정산액 — karaba=이익율 tier / 그 외=type 별 자동 분기 + NULL fallback default
        $settlementAmount = 0;
        if ($isKaraba) {
            // 프리랜서 = 이익률 비율 정산 / 사내직원 = 건당 — 모델 getSettlementAmountAttribute 와 같은 분기.
            // ⚠️ tier 구간(6/5%)을 여기 옮겨 적지 말 것. 갈리면 «미리보기와 실제 정산액이 다른» 형태가 된다.
            if ($this->settlement_type === 'ratio') {
                if ($operatingProfit > 0) {
                    $pct = ($this->settlement_ratio ?? null) !== null && (float) $this->settlement_ratio > 0
                        ? (float) $this->settlement_ratio
                        : Settlement::karabaTierPercent($profitRate);
                    $settlementAmount = $pct > 0 ? (int) (floor($operatingProfit * $pct / 100 / 10) * 10) : 0;
                }
            } else {
                $settlementAmount = (int) $this->perUnitPreview($v)->settlement_amount;
            }
        } elseif ($this->settlement_type === 'ratio') {
            $ratio = ($this->settlement_ratio ?? null) !== null && (float) $this->settlement_ratio > 0
                ? (float) $this->settlement_ratio
                : \App\Models\Settlement::FREELANCE_RATIO_DEFAULT;
            $settlementAmount = (int) ($totalMargin * ($ratio / 100));
        } elseif ($this->settlement_type === 'per_unit') {
            // 🔑 건당액은 **모델에 묻는다** — 승계 5만 · tier(매입 1억↑ 25%, 총마진 100만↑ 20만) · tier OFF 10만을 여기 옮겨 적지 말 것(§8 #45).
            //    종전엔 「칸이 비면 10만」으로 그려서 승계 건이 목록 5만 ↔ 드로어 10만으로 갈렸다(jin 2026-10-30 heymanerp 59오5691).
            //    내수 블록(아래)이 이미 같은 방식이다.
            $settlementAmount = (int) $this->perUnitPreview($v)->settlement_amount;
        }

        // 🏠 내수(국내 판매) — 수출 마진 체인을 **통째로 갈아탄다** (jin 2026-09-08).
        //    기준액 = 총판매가 − (매입가 + 말소비 + 탁송비). 부가세마진도 ×0.9 도 없다.
        //    ⚠️ 이 블록이 없으면 화면이 수출 공식을 그대로 그려서 «비용 574,000 이 뭐랑 더해지는지
        //       알 수 없는» 명세가 된다(jin 제보 99내0003: 목록 −20만 ↔ 드로어 315,000).
        //    🚫 tier·최소지급선을 여기 옮겨 적지 말 것 — **모델에 물어본다**. 옮겨 적으면
        //       미리보기와 실제 정산액이 갈린다(이 파일이 이미 수출 공식으로 그러고 있다).
        $isDomestic = $this->editingId
            ? (bool) Settlement::find($this->editingId)?->is_domestic       // 박제된 값이 권위
            : ($v->currency === 'KRW' && $v->isDomesticSale());
        $domesticBase = 0;
        if ($isDomestic) {
            $domesticBase = (int) $v->domestic_margin;
            $totalMargin = $domesticBase;

            $preview = new Settlement(['settlement_type' => $this->settlement_type]);
            $preview->is_domestic = true;
            $preview->settlement_ratio = ($this->settlement_ratio ?? null) !== null && (float) $this->settlement_ratio > 0
                ? (float) $this->settlement_ratio : null;
            $preview->per_unit_amount = ($this->per_unit_amount ?? null) !== null && (int) $this->per_unit_amount > 0
                ? (int) $this->per_unit_amount : null;
            $preview->setRelation('vehicle', $v);
            $preview->setRelation('salesman', $v->salesman);
            $settlementAmount = (int) $preview->settlement_amount;
        }

        // 서류비 — 프리랜서(ratio)만 50,000 자동 차감
        $documentFee = $this->settlement_type === 'ratio'
            ? \App\Models\Settlement::FREELANCE_DOCUMENT_FEE
            : 0;

        // 서류 발송비(우체국 EMS + DHL) — 🔀 2026-11-01 (jin) **비율(프리랜서)만 실지급에서 뺀다.** 건당(사내직원)은 발송비를
        //   건당 판정 마진에서 보고(perUnitPreview → 모델) 실지급에선 안 뺀다 → 미리보기 「− 발송비」 줄도 비율일 때만.
        //   ⚠️ 여기 안 맞추면 **미리보기와 실제 지급액이 갈린다**. 단일 출처 = Settlement::shippingFeeDeducted().
        //   🔀 2026-11-03 (jin) — 발송비 회사:직원 5:5, 직원 몫만.
        $shippingFee = $this->settlement_type === 'ratio' ? \App\Models\Settlement::shippingFeeEmployeeShare((int) ($v->shipping_fee_total ?? 0)) : 0;

        $actualPayout = $settlementAmount - $documentFee - $shippingFee - (int) ($this->other_deduction ?? 0);

        // 2026-08-06 (jin) — 환차는 판매금원화의 환율로 **1차 정산에 이미 반영**된다.
        //   여기서 다시 더하면 이중계상. 아래 $exchangeDiff 는 실현 환차 총액 **표시 전용**이다.
        // Settlement::getActualPayoutAttribute 와 동일 정책 — 편집 패널 미리보기 정합.
        $exchangeDiff = 0;
        $carryoverIn = 0;
        $carryoverOut = 0;
        if ($this->editingId) {
            $settlement = Settlement::find($this->editingId);
            if ($settlement) {
                if ($settlement->secondary_status === 'closed'
                    && $settlement->exchange_difference_krw !== null) {
                    $exchangeDiff = (int) $settlement->exchange_difference_krw;
                }
                // 새회의 #8 보강 (2026-05-23) — 캐리오버 표시.
                if ($settlement->carryover_in_krw !== null) {
                    $carryoverIn = (int) $settlement->carryover_in_krw;
                    $actualPayout += $carryoverIn;
                }
                if ($settlement->carryover_out_krw !== null) {
                    $carryoverOut = (int) $settlement->carryover_out_krw;
                }
            }
        }

        return compact(
            'isDomestic', 'domesticBase',
            'salesAmountKrw', 'settlementSalesKrw', 'salesMargin',
            'vatMargin', 'totalMargin', 'settlementAmount',
            'documentFee', 'shippingFee', 'actualPayout', 'exchangeDiff',
            'carryoverIn', 'carryoverOut', 'fxExcluded',
            // karaba 이익율 정산 표시용 (Phase 3)
            'isKaraba', 'operatingProfit', 'profitRate', 'karabaSalesKrw', 'purchaseTotal', 'karabaCosts', 'karabaVat'
        );
    }

    /**
     * 회의확장씬 #6+7 보강 (2026-05-23) — 정산 KRW 명세 (1차/입금/2차/환차).
     *
     * 사용자 명세: "1차정산·2차정산·환차익 계산 로직 그대로 화면에 나와야".
     *
     * 흐름:
     *   - 판매환율 기준 판매금원화 = (sale_price + commission + auto_loading - tax_dc) × vehicle.exchange_rate
     *     ⚠️ 2026-08-06 (jin) 개편 후 이 값은 **환차 비교용 기준선**이다. 실제 1차 정산 판매금원화는
     *        정산환율(실효 입금환율)로 계산된다 — marginData['salesAmountKrw'] 를 볼 것.
     *   - 입금 시점 KRW 합 = Σ(잔금 row × row 환율) = sale_received_krw_accumulated accessor (단일 출처)
     *   - 2차 정산 시점 KRW 합:
     *       · closed → vehicle 입금 시점 + exchange_difference_krw 저장값 역산
     *       · pending/null → 외화 합 × 현재 환율 (참고용 미리보기)
     *   - 환차 = 2차 KRW - 입금 시점 KRW
     *   - KRW currency 차량 → 환차 없음 ({is_krw_vehicle: true})
     *   - 환율 조회 실패 → rate_unavailable: true
     */
    #[Computed]
    public function krwBreakdown(): array
    {
        $v = $this->selectedVehicle;
        if (! $v) {
            return [];
        }

        $saleBase = (float) ($v->sale_price ?? 0)
            + (float) ($v->commission ?? 0)
            + (float) ($v->auto_loading ?? 0)
            - (float) ($v->tax_dc ?? 0);
        $primaryKrw = (int) ($saleBase * (float) ($v->exchange_rate ?? 0));
        $receivedKrw = (int) $v->sale_received_krw_accumulated;
        $isKrwVehicle = ($v->currency ?? 'KRW') === 'KRW';

        $settlement = $this->editingId ? Settlement::find($this->editingId) : null;
        $secondaryStatus = $settlement?->secondary_status;

        $base = [
            'is_krw_vehicle' => $isKrwVehicle,
            'primary_krw' => $primaryKrw,
            'received_krw' => $receivedKrw,
            'status' => $secondaryStatus,
        ];

        if ($isKrwVehicle) {
            return $base;
        }

        // 2026-07-06 재피벗 — baseline = 외화 × 판매환율. close_rate 제거.
        // 🔀 2026-10-01 (jin B안) — 미완납이면 baseline 은 **받은 외화**(총판매가 − 미수) × 판매환율.
        //    환차 = 실입금KRW − baseline 이 미완납에서도 그대로 맞아떨어진다(이 패널의 존재 이유 = 세 줄이 닫힘).
        //    미수 외화는 따로 한 줄 보여준다(`unpaid_fx`) — 사람이 「받은 몫만 센 환차」임을 볼 수 있게.
        $saleRate = (float) ($v->exchange_rate ?? 0);
        if ($saleRate <= 0) {
            return array_merge($base, ['rate_unavailable' => true]);
        }
        $unpaidFx = max(0.0, (float) $v->sale_unpaid_amount);
        $receivedFx = (float) $v->sale_total_amount - $unpaidFx;
        $baselineKrw = (int) ($receivedFx * $saleRate);
        $base['unpaid_fx'] = $unpaidFx;
        $base['is_partial'] = $unpaidFx > 0;

        // closed: 저장된 환차 사용 (확정값). baseline 은 마감 시점 받은 외화 기준 — 그 뒤 들어온 돈은 record-only 라
        //   현재 받은 외화로 다시 계산한 baseline 과 어긋날 수 있다(저장값이 권위).
        if ($settlement && $secondaryStatus === 'closed' && $settlement->exchange_difference_krw !== null) {
            return array_merge($base, [
                'baseline_krw' => $baselineKrw,
                'exchange_diff' => (float) $settlement->exchange_difference_krw,
                'is_preview' => false,
            ]);
        }

        // pending / null: 실입금 − baseline 미리보기 (마감 시 확정될 값과 동일).
        //   🔑 식은 모델 단일 출처를 쓴다(2026-09-20). 정산행이 아직 없을 수도 있어 임시 인스턴스로 묻는다.
        $fxOwner = $settlement ?? tap(new Settlement, fn (Settlement $t) => $t->setRelation('vehicle', $v));

        return array_merge($base, [
            'baseline_krw' => $baselineKrw,
            'exchange_diff' => (float) $fxOwner->computeExchangeDifference(),
            'is_preview' => true,
        ]);
    }

    // ── 액션 ──────────────────────────────────────────────────────

    public function selectVehicle(int $vehicleId): void
    {
        $this->vehicle_id = $vehicleId;
        $vehicle = Vehicle::find($vehicleId);
        $this->salesman_id = $vehicle?->salesman_id;
        $this->vehicleSearch = '';
        unset($this->selectedVehicle, $this->vehicleSearchResults, $this->marginData, $this->panelBlockers);

        // 차량이 정해져야 이익률이 나온다 — 여기서 비율 자동값을 채운다(차가 바뀌면 다시).
        $this->fillKarabaRatio(force: true);
    }

    /**
     * karaba — 비율칸에 **이익률 자동값**을 채운다 (jin 2026-08-21).
     *
     * 「자동으로 기입되고, 고치면 고친 값으로 계산된다」가 요구사항이라 **읽기 전용이 아니다**.
     * ⚠️ 그래서 **비어 있을 때만** 채운다 — 사람이 넣은 값을 덮으면 조정이 매번 되돌아간다.
     * ⚠️ 차량을 바꾸면 이익률이 달라지므로 그때는 다시 계산해 넣는다(선택 직후라 사람 입력이 없다).
     */
    private function fillKarabaRatio(bool $force = false): void
    {
        if (! \App\Models\Setting::isKaraba() || $this->settlement_type !== 'ratio') {
            return;
        }
        if (! $force && ($this->settlement_ratio ?? null) !== null && (float) $this->settlement_ratio > 0) {
            return;
        }

        $rate = $this->marginData['profitRate'] ?? null;
        $pct = Settlement::karabaTierPercent($rate === null ? null : (float) $rate);
        if ($pct > 0) {
            $this->settlement_ratio = $pct;
        }
    }

    /**
     * 저장할 비율 — karaba 에서 **자동값 그대로면 `null` 로 남긴다** (jin 2026-08-21).
     *
     * 🚨 **자동값을 숫자로 굳히면 그 순간 tier 가 얼어붙는다.** karaba 의 2차 정산은
     *    **비용 보정**이 본업이라 영업이익이 자주 움직이는데, 굳은 숫자가 이기면 이익률이
     *    내려가도 옛 요율로 계산된다. 실측: 이익률 22.8%(20%) 상태에서 메모만 고치고 저장 →
     *    비용 보정으로 4.8%(10%) 가 됐는데도 **20% 로 남아 정산액이 2배**였다.
     *    화면을 열고 저장만 해도 그렇게 되므로 «사용자가 안 건드렸는데» 틀어진다.
     *
     * 그래서 **사람이 실제로 고친 값만** 저장한다 — 그래야 「손대지 않으면 tier 를 따라간다」가
     * 참이 된다. 고친 값은 그대로 저장돼 다음에 열어도 유지된다(fillKarabaRatio 가 안 덮는다).
     */
    private function resolvedRatioForSave(): ?float
    {
        $ratio = $this->settlement_ratio;
        if ($ratio === null || ! \App\Models\Setting::isKaraba()) {
            return $ratio;
        }

        $auto = Settlement::karabaTierPercent($this->marginData['profitRate'] ?? null);

        return $auto > 0 && (float) $ratio === (float) $auto ? null : $ratio;
    }

    /** 정산 방식을 바꾸면 karaba 비율 자동값을 다시 맞춘다(사내직원 → 프리랜서 전환 등). */
    public function updatedSettlementType(): void
    {
        unset($this->marginData);
        $this->fillKarabaRatio();
    }

    public function openCreate(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->editingId = null;
        $this->gateReason = '';
        $this->showPanel = true;
    }

    /**
     * 편집 패널에 띄울 「왜 못 만드나」 칩 — **막히고 나서가 아니라 막히기 전에 보여준다**(§8 #60).
     * 편집 모드에선 빈 배열(게이트가 생성 분기에만 걸리므로 칩도 거기서만 뜬다).
     */
    #[Computed]
    public function panelBlockers(): array
    {
        if ($this->editingId || ! $this->vehicle_id) {
            return [];
        }

        return Vehicle::find($this->vehicle_id)?->settlementBlockers() ?? [];
    }

    /** 사유 코드 → 사람 말. 🚫 화면에 코드를 그대로 노출하지 말 것(§8 #41). */
    public function gateBlockerLabels(array $blockers): string
    {
        return collect($blockers)
            ->map(fn (string $b) => __('settlement.gate.blocker.'.$b))
            ->implode(' · ');
    }

    public function openEdit(int $id): void
    {
        $s = Settlement::findOrFail($id);
        $this->editingId = $id;
        $this->vehicle_id = $s->vehicle_id;
        $this->salesman_id = $s->salesman_id;
        $this->settlement_type = $s->settlement_type;
        $this->settlement_ratio = $s->settlement_ratio;
        $this->per_unit_amount = $s->per_unit_amount;
        $this->other_deduction = (float) ($s->other_deduction ?? 0);
        $this->settlement_status = $s->settlement_status;
        $this->note = $s->note ?? '';
        $this->vehicleSearch = '';
        $this->showPanel = true;

        unset($this->selectedVehicle, $this->marginData, $this->krwBreakdown);

        // 옛 정산은 비율칸이 비어 있다(예전엔 안 쓰던 값) — 열 때 자동값을 채워 금액이 그대로 보이게 한다.
        $this->fillKarabaRatio();
    }

    /**
     * 귀속월 한 칸 이동 (jin 2026-10-06) — 드로어 [◀ 직전 달] / [다음 달 ▶]. 권한 = 정산 확정 범위.
     * 판정·기록은 Settlement::shiftAttributedMonth 단일 출처(막히면 DomainException → 토스트).
     */
    public function shiftAttributedMonth(int $delta): void
    {
        abort_unless(auth()->user()?->canConfirmFinance(), 403, __('settlement.gate.forbidden'));
        $s = Settlement::findOrFail($this->editingId);
        try {
            $ym = $s->shiftAttributedMonth($delta);
        } catch (\DomainException $e) {
            $this->dispatch('notify', message: $e->getMessage(), type: 'error');

            return;
        }
        unset($this->availableMonths);
        $pay = \Carbon\Carbon::parse($ym.'-01')->addMonthNoOverflow()->format('Y-m').'-10';
        $this->dispatch('notify', message: __('settlement.shift.done', ['month' => $ym, 'pay' => $pay]), type: 'success');
    }

    /** 드로어 「귀속월 선택」 드롭박스 값 ('Y-m'). 🚫 메서드와 이름을 겹치지 말 것(§8 #32) — 메서드는 moveAttributedMonth. */
    public string $shiftTargetYm = '';

    /**
     * 귀속월을 고른 달로 이동 (jin 2026-10-06 2차 「월을 선택할 수 있게 해주면 2달을 건너뛰든」).
     * 선택지·판정·기록은 Settlement::movableMonths / moveAttributedMonthTo 단일 출처. 한 칸 버튼은 이 셀렉트로 대체됐다.
     */
    public function moveAttributedMonth(): void
    {
        abort_unless(auth()->user()?->canConfirmFinance(), 403, __('settlement.gate.forbidden'));
        $s = Settlement::findOrFail($this->editingId);
        try {
            $ym = $s->moveAttributedMonthTo($this->shiftTargetYm);
        } catch (\DomainException|\InvalidArgumentException $e) {
            $this->dispatch('notify', message: $e->getMessage(), type: 'error');

            return;
        }
        $this->shiftTargetYm = '';
        unset($this->availableMonths);
        $pay = \Carbon\Carbon::parse($ym.'-01')->addMonthNoOverflow()->format('Y-m').'-10';
        $this->dispatch('notify', message: __('settlement.shift.done', ['month' => $ym, 'pay' => $pay]), type: 'success');
    }

    public function close(): void
    {
        $this->resetValidation();
        $this->showPanel = false;
        $this->editingId = null;
        $this->gateReason = '';
        unset($this->selectedVehicle, $this->vehicleSearchResults, $this->marginData);
    }

    public function save(): void
    {
        $rules = [
            'vehicle_id' => 'required|exists:vehicles,id',
            'settlement_type' => 'required|in:ratio,per_unit',
            'other_deduction' => 'nullable|numeric|min:0',
            'settlement_status' => 'required|in:pending,calculating,confirmed,paid',
        ];

        if ($this->settlement_type === 'ratio') {
            $rules['settlement_ratio'] = 'required|numeric|min:0|max:100';
        } else {
            $rules['per_unit_amount'] = 'required|numeric|min:0';
        }

        $this->validate($rules);

        $data = [
            'vehicle_id' => $this->vehicle_id,
            'salesman_id' => $this->salesman_id ?: null,
            'settlement_type' => $this->settlement_type,
            'settlement_ratio' => $this->settlement_type === 'ratio' ? $this->resolvedRatioForSave() : null,
            'per_unit_amount' => $this->settlement_type === 'per_unit' ? $this->per_unit_amount : null,
            'other_deduction' => (float) ($this->other_deduction ?? 0),
            'settlement_status' => $this->settlement_status,
            'note' => $this->note ?: null,
        ];

        $now = now();

        if ($this->editingId) {
            $existing = Settlement::findOrFail($this->editingId);
            // 🔒 2차 마감된 정산은 비고만 고친다 (jin 2026-11-20 «2차 마감 뒤 돈은 회계 재조정으로만»).
            //    드로어는 매번 전 칸을 보내므로 「실제로 바뀐 칸이 있나」로 가른다 — 비고만 고친 저장은 통과.
            //    (지급 뒤 상태 내리기는 Settlement::saving 이 막는다. closeOne 이 마감 뒤 건당액·이월을 쓰므로 금액 칸 잠금은 모델이 아니라 여기.)
            if ($existing->secondary_status === 'closed') {
                $same = fn ($a, $b) => (is_numeric($a) || is_numeric($b)) ? abs((float) $a - (float) $b) < 0.0001 : (string) ($a ?? '') === (string) ($b ?? '');
                foreach (['vehicle_id', 'salesman_id', 'settlement_type', 'settlement_ratio', 'per_unit_amount', 'other_deduction', 'settlement_status'] as $col) {
                    if (! $same($data[$col] ?? null, $existing->{$col})) {
                        $this->addError('settlement_status', __('settlement.guard.closed_readonly'));
                        $this->dispatch('notify', message: __('settlement.guard.closed_readonly'), type: 'error');

                        return;
                    }
                }
                $data = ['note' => $data['note']];
            }
            if ($this->settlement_status === 'confirmed' && ! $existing->confirmed_at) {
                $data['confirmed_at'] = $now;
            }
            if ($this->settlement_status === 'paid' && ! $existing->paid_at) {
                $data['paid_at'] = $now;
            }
            $existing->update($data);
        } else {
            // 🚪 **생성 분기에만** 상태 게이트를 건다 (jin 2026-09-12).
            //    수동 「신규 정산」은 형식 4줄 말고 차량 상태를 보는 조건이 **하나도 없었다** —
            //    미수 87 EUR 짜리 정산이 그렇게 만들어졌다(실사고 #5806). 자동 경로와 같은 술어를 물린다.
            //
            // 🚫 편집 분기(`editingId`)엔 걸지 말 것 — 폼에 실린 옛 vehicle_id 로도 참이 되어
            //    메모·기타공제 같은 무관한 수정이 통째로 막힌다(§8 #65 ①).
            // 🚫 `Settlement::creating` 에 걸지 말 것 — 적재·백필 4개 명령이 전부 걸린다.
            //
            // ⚠️ 여기서 넘길 수 있는 것도 unpaid·freight_unconfirmed 뿐이다. 담당자 없음·중복은
            //    입력 미비라 사유로 못 넘긴다(그 판정은 서비스 단일 출처).
            $gateVehicle = Vehicle::find($this->vehicle_id);
            $blockers = $gateVehicle?->settlementBlockers() ?? [];
            if ($blockers !== []) {
                $svc = app(SettlementGateOverrideService::class);
                if (! $svc->isOverridable($gateVehicle)) {
                    throw ValidationException::withMessages([
                        'vehicle_id' => __('settlement.gate.not_overridable', [
                            'reasons' => $this->gateBlockerLabels($blockers),
                        ]),
                    ]);
                }
                if (! auth()->user()?->canConfirmFinance()) {
                    throw ValidationException::withMessages([
                        'vehicle_id' => __('settlement.gate.forbidden'),
                    ]);
                }
                if (mb_strlen(trim($this->gateReason)) < SettlementGateOverrideService::MIN_REASON_LENGTH) {
                    throw ValidationException::withMessages([
                        'gateReason' => __('settlement.gate.reason_required', [
                            'reasons' => $this->gateBlockerLabels($blockers),
                            'min' => SettlementGateOverrideService::MIN_REASON_LENGTH,
                        ]),
                    ]);
                }
            }

            if ($this->settlement_status === 'confirmed') {
                $data['confirmed_at'] = $now;
            }
            if ($this->settlement_status === 'paid') {
                $data['paid_at'] = $now;
            }

            /*
             * 🗓️ **귀속월·내수를 자동 경로와 같은 규칙으로 채운다** (jin 2026-09-16).
             *
             * 이 폼은 둘 다 안 채우고 있었다. 그러면:
             *   · `attributed_month` 가 비어 **월정산에 영영 안 잡힌다** — 화면엔 있는데 지급 대상이 아니다.
             *     실측 ssancarerp 5건이 그 상태였다(전부 손으로 만든 것).
             *   · `is_domestic` 이 비어 **내수 건이 수출 공식으로 굳는다**. 이 값은 생성 시 박제라
             *     나중에 바이어를 고쳐도 안 바뀐다.
             * 예외도 로그도 없다 — 숫자는 나오고 화면도 정상이라 배치를 뽑아 봐야 안다.
             *
             * 🔑 **자동 생성과 같은 함수**를 쓴다(`Vehicle::createSettlementNow` 가 쓰는 그 둘).
             *    🚫 여기서 「이번 달」을 직접 넣지 말 것 — 완납월이 마감된 달이면 현재 열린 달로
             *       넘기는 규칙(jin 2026-07-18)이 그 함수 안에 있다. 옮겨 적으면 갈린다(§8 #45).
             * ⚠️ 편집 분기엔 안 넣는다 — 기존 정산의 귀속월이 저장할 때마다 조용히 움직이면
             *    이미 지급된 배치의 구성이 바뀐다(§8 #65 ①).
             */
            if ($gateVehicle) {
                $data['attributed_month'] = $gateVehicle->settlementAttributionMonth();
                $data['is_domestic'] = $gateVehicle->isDomesticSettlement();
            }

            $created = Settlement::create($data);

            if ($blockers !== [] && $gateVehicle) {
                app(SettlementGateOverrideService::class)
                    ->applyToExisting($created, auth()->user(), $this->gateReason);
            }
        }

        unset($this->settlements);
        $this->close();
        session()->flash('success', __('settlement.notify.saved'));
    }

    public function delete(int $id): void
    {
        // Review.md #1 (2026-06-09) — 모델 deleting 가드(confirmed/paid/closed 차단)가
        // 던지는 DomainException 을 토스트로 안내 (500 대신).
        try {
            Settlement::findOrFail($id)->delete();
        } catch (\DomainException $e) {
            $this->dispatch('notify', message: $e->getMessage(), type: 'error');

            return;
        }
        unset($this->settlements);
        session()->flash('success', __('settlement.notify.deleted'));
    }

    /**
     * 큐 14-4-2 — confirmed 정산을 paid로 전환 요청.
     * canApprove user는 직접 paid 변경 가능 (Settlement::saving 가드 통과).
     * 그 외 user는 이 메서드로 ApprovalRequest 생성 → /erp/approvals 큐로 진입.
     */
    // ── 🚪 퇴사자 정산 (jin 2026-10-15 「퇴사자 사용 씬」) ──────────────────────────────────────
    //   프리랜서 퇴사자(퇴사일 + freelance)의 미지급 정산을 10일을 기다리지 않고 그 사람 몫만 묶어 바로 결재에 올린다.
    //   사내직원·검차·직원 퇴사자는 여기 안 나온다 — 종전대로 월정산(마지막 달 급여 포함).
    //   이중 지급 방지 = 모델 두 겹(`leaverEligibleSettlementIds` + 월정산 `isReservedForLeaverBatch` 제외). 화면은 보여주기만.
    //   🐢 목록은 펼쳤을 때만 계산한다(wire:poll.30s, §8 #96-C) — 버튼의 숫자는 가벼운 count 하나.

    public bool $showLeavers = false;
    public bool $showLeaverModal = false;
    public int $leaverSalesmanId = 0;
    /** @var array<int, array{amount:int, reason:string, kind:string}> 퇴사 배치와 함께 만들 조정 — 예치금 반환(kind=deposit, 보유액 전액 선입력 · 지우거나 줄일 수 있다) + 수기·인센티브 */
    public array $leaverAdjustments = [];
    public string $newLeaverAdjAmount = '';
    public string $newLeaverAdjReason = '';
    public string $newLeaverAdjKind = 'manual';

    public function toggleLeavers(): void
    {
        $this->showLeavers = ! $this->showLeavers;
    }

    /**
     * 버튼 숫자 — 처리할 것이 남은 즉시 정산 퇴사자 수.
     *   = 미배치 정산(미확정·확정 포함)이 남은 사람 + (결재 중인 퇴사 배치가 없고) 이월·예치금이 남은 사람.
     * 🔀 2026-11-15 (jin «추천대로») — 구: 미배치 정산만 셌다 → 예치금만 남은 퇴사자(반환하려면 [퇴사 정산 제출]을 눌러야 함)가
     *    숫자에서 빠져 펼쳐야 보였다. 퇴사자는 몇 명뿐이라 PHP 로 센다(이월·예치금이 accessor).
     */
    #[Computed]
    public function leaverOpenCount(): int
    {
        $pendingLeaverIds = \App\Models\SettlementPayoutBatch::query()->leaver()
            ->where('status', \App\Models\SettlementPayoutBatch::STATUS_PENDING)->pluck('salesman_id')->map(fn ($id) => (int) $id)->all();

        return Salesman::query()->immediateLeavers()->where('payout_excluded', false)
            ->withExists(['settlements as has_open' => fn ($q) => $q->whereNull('payout_batch_id')->whereIn('settlement_status', ['pending', 'calculating', 'confirmed'])])
            ->get()
            ->filter(fn (Salesman $sm) => $sm->has_open
                || (! in_array((int) $sm->id, $pendingLeaverIds, true) && ((int) $sm->unconsumed_carryover !== 0 || (int) ($sm->deposit_krw ?? 0) > 0)))
            ->count();
    }

    /**
     * 퇴사자별 현황 한 줄 — 지급 가능(확정·미배치·미수 없음) / 미확정 / 미수 보류 / 결재 중 / 미청산 이월 / 예치금 / 마지막 퇴사 배치.
     * 「먼저 처리할 것」(미확정·미수 보류)을 숫자로 보여줘야 재무가 뭘 먼저 할지 안다.
     */
    #[Computed]
    public function leaverRows(): array
    {
        $pendingBatches = \App\Models\SettlementPayoutBatch::query()->where('status', \App\Models\SettlementPayoutBatch::STATUS_PENDING)->get(['id', 'kind', 'salesman_id']);
        $rows = [];
        foreach (Salesman::query()->immediateLeavers()->where('payout_excluded', false)->orderByDesc('left_at')->orderBy('name')->get() as $sm) {
            $open = Settlement::query()->where('salesman_id', $sm->id)
                ->where('settlement_status', '!=', 'paid')   // 지급된 건은 처리 대상이 아니다(jin «이미 지급된 건 빼고 실제로 받아야 할 것만»)
                ->where(fn ($q) => $q->whereNull('payout_batch_id')->orWhereIn('payout_batch_id', $pendingBatches->pluck('id')))
                ->with(['vehicle.finalPayments', 'vehicle.receivableHistories', 'salesman'])
                ->get();
            $eligibleIds = \App\Models\SettlementPayoutBatch::leaverEligibleSettlementIds($sm);
            $eligible = $open->whereIn('id', $eligibleIds);
            $inBatch = $open->whereNotNull('payout_batch_id');
            $blockers = \App\Models\SettlementPayoutBatch::leaverBlockers($sm);   // 제출 가드와 같은 함수
            // 그 사람의 처리 대상 정산 줄 = **미배치분만** — 이 표 안에서 [확정]·[예외 등록]을 한다(일반 목록엔 안 나온다).
            //   결재 중인 건은 줄로 안 그린다(«다 나오면 보기 어렵다») — 건수만 「결재 중 n」 뱃지로.
            $lines = $open->whereNull('payout_batch_id')->sortBy('id')->map(fn ($s) => [
                'id' => (int) $s->id,
                'plate' => $s->vehicle?->vehicle_number ?? '-',
                'month' => $s->attributed_month?->format('Y-m') ?? '-',
                'status' => (string) $s->settlement_status,
                'payout' => (int) $s->actual_payout,
                'unpaid' => (float) ($s->vehicle?->sale_unpaid_amount ?? 0),
                'currency' => $s->vehicle?->currency ?? '',
                'held' => $s->isPayoutHeldByUnpaid(),
                'override' => $s->hasGateOverride(),
                'batch_id' => $s->payout_batch_id ? (int) $s->payout_batch_id : null,
            ])->values()->all();
            $pendingLeaver = $pendingBatches->first(fn ($b) => $b->kind === \App\Models\SettlementPayoutBatch::KIND_LEAVER && (int) $b->salesman_id === (int) $sm->id);
            $last = \App\Models\SettlementPayoutBatch::query()->leaver()->where('salesman_id', $sm->id)
                ->where('status', \App\Models\SettlementPayoutBatch::STATUS_APPROVED)->orderByDesc('id')->first(['id', 'decided_at', 'total_payout']);
            $rows[] = [
                'salesman_id' => (int) $sm->id,
                'name' => (string) $sm->name,
                'left_at' => $sm->left_at->format('Y-m-d'),
                'eligible_count' => $eligible->count(),
                'eligible_sum' => (int) $eligible->sum(fn ($s) => $s->actual_payout),
                'unconfirmed' => $blockers['unconfirmed'],
                'held' => $blockers['held'],
                'blocked' => $blockers['unconfirmed'] > 0 || $blockers['held'] > 0,
                'in_batch' => $inBatch->count(),
                'in_batch_ids' => $inBatch->pluck('payout_batch_id')->unique()->values()->all(),
                'carryover' => (int) $sm->unconsumed_carryover,
                'deposit' => $sm->deposit_krw,
                'pending_leaver_batch_id' => $pendingLeaver?->id,
                'lines' => $lines,
                'last_batch' => $last ? ['id' => $last->id, 'date' => $last->decided_at?->format('Y-m-d'), 'total' => (int) $last->total_payout] : null,
            ];
        }

        return $rows;
    }

    public function openLeaverModal(int $salesmanId): void
    {
        if (! auth()->user()->canSubmitPayoutBatch()) {
            $this->dispatch('notify', message: __('settlement.batch.no_permission'), type: 'error');

            return;
        }
        $this->leaverSalesmanId = $salesmanId;
        // 💰 예치금이 있으면 반환 줄을 전액으로 미리 넣는다(jin 2026-10-15 «예치금까지 다 포함되어서 최종금액으로»).
        //    일부 반환·회사 귀속이면 사람이 지우거나 금액을 바꾼다. 최종 승인 때 보유액이 그만큼 줄고 감사로그가 남는다.
        $held = (int) (Salesman::find($salesmanId)?->deposit_krw ?? 0);
        $this->leaverAdjustments = $held > 0
            ? [['amount' => $held, 'reason' => __('settlement.batch.leaver_deposit_reason', ['held' => number_format($held)]), 'kind' => 'deposit']]
            : [];
        $this->newLeaverAdjAmount = '';
        $this->newLeaverAdjReason = '';
        $this->newLeaverAdjKind = 'manual';
        unset($this->leaverPreview);
        // 결재선 기본값은 월정산 제출과 같은 규칙(지난번 선택 → 그 직급 한 명뿐이면 그 사람).
        $last = \App\Models\SettlementPayoutBatch::lastStepsLine();
        $this->submitLine = [];
        foreach (\App\Models\SettlementPayoutBatch::approvalLineOptions() as $title => $users) {
            $pick = $last[$title] ?? ($users->count() === 1 ? (int) $users->first()->id : null);
            $this->submitLine[$title] = $pick ? (string) $pick : '';
        }
        $this->showLeaverModal = true;
    }

    public function closeLeaverModal(): void
    {
        $this->showLeaverModal = false;
        $this->leaverSalesmanId = 0;
    }

    /** 모달 미리보기 — 실제 제출(`submitForLeaver`)과 **같은 함수**(대상 id·이월 줄)로 뽑는다(§8 #44). */
    #[Computed]
    public function leaverPreview(): array
    {
        $sm = Salesman::find($this->leaverSalesmanId);
        if (! $sm) {
            return ['name' => '', 'rows' => [], 'payout_sum' => 0, 'carryovers' => [], 'held_releases' => [], 'adj_sum' => 0, 'deposit_held' => 0, 'deposit_return' => 0, 'final' => 0];
        }
        $ids = \App\Models\SettlementPayoutBatch::leaverEligibleSettlementIds($sm);
        $settlements = Settlement::whereIn('id', $ids)->with(['vehicle.finalPayments', 'vehicle.receivableHistories', 'salesman'])->get();
        $carry = \App\Models\SettlementPayoutBatch::carryoverLinesFor($settlements, $sm);
        $held = \App\Models\SettlementPayoutBatch::heldReleaseLinesFor($sm);   // ⏸ 그 사람의 지급보류분(월정산 추가 대기)
        $payoutSum = (int) $settlements->sum(fn ($s) => $s->actual_payout);
        $adjSum = (int) collect($this->leaverAdjustments)->sum('amount');
        $carrySum = (int) collect($carry)->sum('amount') + (int) collect($held)->sum('amount');

        return [
            'name' => (string) $sm->name,
            'rows' => $settlements->map(fn ($s) => ['plate' => $s->vehicle?->vehicle_number ?? '-', 'month' => $s->attributed_month?->format('Y-m') ?? '-', 'payout' => (int) $s->actual_payout])->values()->all(),
            'payout_sum' => $payoutSum,
            'carryovers' => $carry,
            'held_releases' => $held,
            'adj_sum' => $adjSum,
            // 💰 예치금 — 보유액과 이번에 돌려줄 금액(deposit 줄 합). 둘이 다르면 모달이 경고한다(일부 반환·회사 귀속은 의도일 수 있어 막지는 않는다).
            'deposit_held' => (int) ($sm->deposit_krw ?? 0),
            'deposit_return' => (int) collect($this->leaverAdjustments)->where('kind', 'deposit')->sum('amount'),
            'final' => max(0, $payoutSum + $carrySum + $adjSum),
        ];
    }

    public function addLeaverAdjustment(): void
    {
        $amount = (int) str_replace(',', '', $this->newLeaverAdjAmount);
        $reason = trim($this->newLeaverAdjReason);
        if ($amount === 0 || $reason === '') {
            $this->dispatch('notify', message: __('settlement.batch.adjust_invalid'), type: 'warning');

            return;
        }
        $this->leaverAdjustments[] = ['amount' => $amount, 'reason' => $reason, 'kind' => $this->newLeaverAdjKind === 'incentive' ? 'incentive' : 'manual'];
        $this->newLeaverAdjAmount = '';
        $this->newLeaverAdjReason = '';
        unset($this->leaverPreview);
    }

    public function removeLeaverAdjustment(int $idx): void
    {
        unset($this->leaverAdjustments[$idx]);
        $this->leaverAdjustments = array_values($this->leaverAdjustments);
        unset($this->leaverPreview);
    }

    public function submitLeaverBatch(): void
    {
        if (! auth()->user()->canSubmitPayoutBatch()) {
            $this->dispatch('notify', message: __('settlement.batch.no_permission'), type: 'error');

            return;
        }
        $sm = Salesman::find($this->leaverSalesmanId);
        if (! $sm) {
            return;
        }
        $line = array_map(fn ($v) => (int) $v, $this->submitLine);
        try {
            $batch = \App\Models\SettlementPayoutBatch::submitForLeaver(auth()->user(), $sm, $this->leaverAdjustments, $line);
        } catch (\DomainException $e) {
            $this->dispatch('notify', message: $e->getMessage(), type: 'warning');

            return;
        }

        $this->showLeaverModal = false;
        $this->leaverSalesmanId = 0;
        unset($this->settlements, $this->salesmanSummaries, $this->submitPreview, $this->submitTotals, $this->leaverRows, $this->leaverPreview, $this->leaverOpenCount);
        $this->dispatch('notify', message: __('settlement.batch.leaver_submitted', ['name' => $sm->name, 'count' => $batch->settlement_count]), type: 'success');
    }

    // ── 월정산 제출 확인 모달 (jin 2026-08-06) ────────────────────────────────
    //   조정을 **제출 전에** 확정한다. 구조상 조정은 배치에 종속(batch_id)이라 예전엔
    //   "제출 → 카톡 → 그제서야 조정" 순서였고, 승인자가 본 총액과 실제 지급액이 어긋났다.
    //   이제 여기서 차감을 정하고 넘기므로 카톡 총액이 정확하다. 월정산 화면엔 조정 입력이 없다.

    public bool $showSubmitModal = false;

    /** 차감할 매입취소 손실 담당자 — 체크박스 바인딩이라 **문자열** 배열이다(비교 시 캐스팅). */
    public array $submitLossChecked = [];

    /** 제출과 함께 만들 수동 조정 draft — [['salesman_id','amount','reason'], ...] */
    public array $submitAdjustments = [];

    public string $newAdjSalesmanId = '';

    public string $newAdjAmount = '';

    public string $newAdjReason = '';

    // 월정산 v3 — 조정 종류(수기/추가 인센티브) · 결재선(title => user_id 문자열)
    public string $newAdjKind = 'manual';

    public array $submitLine = [];

    public function openSubmitModal(): void
    {
        if (! auth()->user()->canSubmitPayoutBatch()) {
            $this->dispatch('notify', message: __('settlement.batch.no_permission'), type: 'error');

            return;
        }
        if ($this->monthFilter === '') {
            $this->dispatch('notify', message: __('settlement.batch.select_month'), type: 'warning');

            return;
        }

        unset($this->submitPreview);
        $preview = $this->submitPreview;
        if ($preview['count'] === 0) {
            $this->dispatch('notify', message: __('settlement.batch.none_eligible'), type: 'warning');

            return;
        }

        // 기본 = 차감 가능한 손실 전부 체크. 이번 달 지급이 없는 담당자는 뺄 곳이 없어 제외.
        $this->submitLossChecked = collect($preview['losses'])
            ->where('payable', true)
            ->pluck('salesman_id')
            ->map(fn ($id) => (string) $id)
            ->all();
        $this->submitAdjustments = [];
        $this->newAdjSalesmanId = '';
        $this->newAdjAmount = '';
        $this->newAdjReason = '';
        $this->newAdjKind = 'manual';
        // 🪜 결재선 기본값 = 지난번 선택, 없으면 그 직급에 한 명뿐이면 그 사람. 직급이 아무도 없으면 빈 배열(종전 사다리).
        $last = \App\Models\SettlementPayoutBatch::lastStepsLine();
        $this->submitLine = [];
        foreach (\App\Models\SettlementPayoutBatch::approvalLineOptions() as $title => $users) {
            $pick = $last[$title] ?? ($users->count() === 1 ? (int) $users->first()->id : null);
            $this->submitLine[$title] = $pick ? (string) $pick : '';
        }
        $this->showSubmitModal = true;
    }

    public function closeSubmitModal(): void
    {
        $this->showSubmitModal = false;
    }

    /**
     * 제출 미리보기 — 대상 정산·매입취소 손실·수동 조정·최종 총액.
     * 대상 정산은 SettlementPayoutBatch::eligibleSettlementIds 단일 출처(실제 제출과 동일 목록).
     */
    #[Computed]
    public function submitPreview(): array
    {
        if ($this->monthFilter === '') {
            return ['count' => 0, 'payout_sum' => 0, 'losses' => []];
        }

        $ids = \App\Models\SettlementPayoutBatch::eligibleSettlementIds($this->monthFilter);
        $settlements = Settlement::whereIn('id', $ids)->with(['vehicle', 'salesman'])->get();   // salesman 컬럼 제한 금지 (tier)
        $payoutBySalesman = $settlements->groupBy('salesman_id')
            ->map(fn ($g) => (int) $g->sum('actual_payout'));

        $names = Salesman::whereIn('id', array_keys(Vehicle::unsettledCancelLossBySalesman()))
            ->pluck('name', 'id');

        $losses = [];
        foreach (Vehicle::unsettledCancelLossBySalesman() as $sid => $row) {
            $payable = ($payoutBySalesman[$sid] ?? 0) > 0;
            $losses[] = [
                'salesman_id' => $sid,
                'name' => $names[$sid] ?? '#'.$sid,
                'sum' => $row['sum'],
                'plates' => $row['plates'],
                'vehicle_ids' => $row['vehicle_ids'],
                'payable' => $payable,   // 이번 배치에 그 담당자 지급이 있어야 차감 의미가 있다
            ];
        }

        return [
            'count' => $settlements->count(),
            'payout_sum' => (int) $settlements->sum('actual_payout'),
            'losses' => $losses,
            // 💸 미청산 이월 자동 줄 (jin 2026-10-06) — 제출이 부르는 **같은 함수**. 체크칸 없이 자동으로 들어간다.
            'carryovers' => \App\Models\SettlementPayoutBatch::carryoverLinesFor($settlements),
            // ⏸ 앞 달 지급보류분(「월정산 추가」한 것, jin 2026-11-06) — 제출이 부르는 같은 함수. 자동으로 들어간다.
            'held_releases' => \App\Models\SettlementPayoutBatch::heldReleaseLinesFor(),
            // 🧾 월정산 v3 — 급여 미입력 경고(제출은 막지 않는다, jin). 명부는 카드와 같은 BatchPayoutBreakdown 에서.
            'payroll_missing' => collect(\App\Services\Payout\BatchPayoutBreakdown::forMonthPreview($this->monthFilter, $settlements)['people'])
                ->filter(fn ($p) => $p['type'] !== 'freelance' && $p['payroll'] === null)->pluck('name')->values()->all(),
        ];
    }

    /** 모달 하단 합계 — 체크된 손실 + 수동 조정 반영. */
    #[Computed]
    public function submitTotals(): array
    {
        $preview = $this->submitPreview;
        $checked = array_map('intval', $this->submitLossChecked);
        $lossSum = collect($preview['losses'])
            ->whereIn('salesman_id', $checked)
            ->sum('sum');
        $adjSum = collect($this->submitAdjustments)->sum('amount');
        $carrySum = (int) collect($preview['carryovers'] ?? [])->sum('amount');
        $heldSum = (int) collect($preview['held_releases'] ?? [])->sum('amount');

        return [
            'loss_sum' => (int) $lossSum,
            'adj_sum' => (int) $adjSum,
            'carry_sum' => $carrySum,
            'held_sum' => $heldSum,
            'final' => max(0, $preview['payout_sum'] - (int) $lossSum + (int) $adjSum + $carrySum + $heldSum),
        ];
    }

    public function addSubmitAdjustment(): void
    {
        $amount = (int) preg_replace('/[^\-0-9]/', '', $this->newAdjAmount);
        if ($this->newAdjSalesmanId === '' || $amount === 0 || trim($this->newAdjReason) === '') {
            $this->dispatch('notify', message: __('settlement.batch.adjust_invalid'), type: 'warning');

            return;
        }
        $this->submitAdjustments[] = [
            'salesman_id' => (int) $this->newAdjSalesmanId,
            'amount' => $amount,
            'reason' => trim($this->newAdjReason),
            'kind' => $this->newAdjKind === 'incentive' ? 'incentive' : 'manual',
        ];
        $this->newAdjSalesmanId = '';
        $this->newAdjAmount = '';
        $this->newAdjReason = '';
        unset($this->submitTotals);
    }

    public function removeSubmitAdjustment(int $idx): void
    {
        unset($this->submitAdjustments[$idx]);
        $this->submitAdjustments = array_values($this->submitAdjustments);
        unset($this->submitTotals);
    }

    // Phase 2 (jin 2026-07-07) — 선택한 귀속월의 confirmed 정산을 월정산으로 제출 → 승인 사다리.
    //   [관리]/업무관리자만. 제출자보다 위 계단(업무관리자→대표) 순서대로 승인 → 대표 최종 시 일괄 paid.
    public function submitPayoutBatch(): void
    {
        if (! auth()->user()->canSubmitPayoutBatch()) {
            $this->dispatch('notify', message: __('settlement.batch.no_permission'), type: 'error');

            return;
        }
        if ($this->monthFilter === '') {
            $this->dispatch('notify', message: __('settlement.batch.select_month'), type: 'warning');

            return;
        }

        // 체크된 매입취소 손실 → 담당자별 −조정. 차량 id 를 함께 박아둬야 최종 승인 시 도장이 찍힌다.
        $checked = array_map('intval', $this->submitLossChecked);
        $adjustments = [];
        foreach ($this->submitPreview['losses'] as $loss) {
            if (! in_array($loss['salesman_id'], $checked, true) || ! $loss['payable']) {
                continue;
            }
            $adjustments[] = [
                'salesman_id' => $loss['salesman_id'],
                'amount' => -1 * (int) $loss['sum'],
                'reason' => __('settlement.batch.cancel_loss_reason', ['plates' => implode(', ', $loss['plates'])]),
                'cancel_vehicle_ids' => $loss['vehicle_ids'],
            ];
        }
        foreach ($this->submitAdjustments as $a) {
            $adjustments[] = [
                'salesman_id' => (int) $a['salesman_id'],
                'amount' => (int) $a['amount'],
                'reason' => (string) $a['reason'],
                'kind' => (string) ($a['kind'] ?? 'manual'),
            ];
        }
        $line = array_map(fn ($v) => (int) $v, $this->submitLine);

        try {
            $batch = \App\Models\SettlementPayoutBatch::submitForMonth(auth()->user(), $this->monthFilter, $adjustments, $line);
        } catch (\DomainException $e) {
            $this->dispatch('notify', message: $e->getMessage(), type: 'warning');

            return;
        }

        $this->showSubmitModal = false;
        unset($this->settlements, $this->salesmanSummaries, $this->submitPreview, $this->submitTotals);
        $this->dispatch('notify', message: __('settlement.batch.submitted', ['count' => $batch->settlement_count]), type: 'success');
    }

    public function requestPayApproval(int $id): void
    {
        $settlement = Settlement::findOrFail($id);
        if ($settlement->settlement_status !== 'confirmed') {
            $this->dispatch('notify', message: __('settlement.notify.pay_only_confirmed'), type: 'warning');

            return;
        }

        // 동일 정산에 대기중 요청 있으면 중복 차단
        $existing = ApprovalRequest::where('action_type', ApprovalRequest::TYPE_SETTLEMENT_PAY)
            ->where('target_type', Settlement::class)
            ->where('target_id', $settlement->id)
            ->where('status', ApprovalRequest::STATUS_PENDING)
            ->exists();
        if ($existing) {
            $this->dispatch('notify', message: __('settlement.notify.pay_duplicate'), type: 'warning');

            return;
        }

        ApprovalRequest::create([
            'requester_id' => auth()->id(),
            'action_type' => ApprovalRequest::TYPE_SETTLEMENT_PAY,
            'target_type' => Settlement::class,
            'target_id' => $settlement->id,
            'payload' => [
                'vehicle_number' => $settlement->vehicle?->vehicle_number,
                'actual_payout' => $settlement->actual_payout,
            ],
            'reason' => __('settlement.notify.pay_reason', ['id' => $settlement->id, 'vehicle' => $settlement->vehicle?->vehicle_number ?? '?']),
            'status' => ApprovalRequest::STATUS_PENDING,
        ]);

        $this->dispatch('notify', message: __('settlement.notify.pay_sent'), type: 'success');
    }

    /**
     * jin 2026-07-09 — 정산 행 인라인 확정 (pending/calculating → confirmed).
     *   기존엔 편집 모달을 열어 상태를 바꿔야 했음. 모델 save 로 confirmed_at·H3 가드 그대로 통과.
     *   권한 = canConfirmFinance (admin / 업무관리자 / 재무 / 관리). attributed_month(완납월 고정)라 월 안 밀림.
     */
    public function confirmSettlement(int $id): void
    {
        abort_unless(auth()->user()?->canConfirmFinance(), 403);

        $settlement = Settlement::findOrFail($id);
        if (! in_array($settlement->settlement_status, ['pending', 'calculating'], true)) {
            $this->dispatch('notify', message: __('settlement.notify.confirm_not_pending'), type: 'warning');

            return;
        }

        try {
            $this->confirmOne($settlement);
        } catch (\Throwable $e) {
            $this->dispatch('notify', message: $e->getMessage(), type: 'error');

            return;
        }

        unset($this->settlements, $this->salesmanSummaries, $this->leaverRows, $this->leaverOpenCount);
        $this->dispatch('notify', message: __('settlement.notify.confirmed'), type: 'success');
    }

    /**
     * pending/calculating → confirmed 단건 처리 (인라인·일괄 공용).
     * confirmed_at 세팅 전 attributed_month(귀속월) 가 비었으면 현재 버킷으로 고정 —
     * 백필 안 된 레거시 정산이 확정 시점(now) 앵커로 밀려 다른 월로 새는 것을 방지 (서버 데이터 상태 무관).
     */
    private function confirmOne(Settlement $s): void
    {
        if ($s->attributed_month === null) {
            $ym = \App\Support\SettlementCkBatch::payrollMonthOf($s->confirmed_at ?? $s->created_at);
            $s->attributed_month = $ym.'-01';
        }
        $s->settlement_status = 'confirmed';
        if (! $s->confirmed_at) {
            $s->confirmed_at = now();
        }
        $s->save();
    }

    /**
     * jin 2026-07-09 — 선택 귀속월의 미확정(pending/calculating) 정산 일괄 확정.
     *   "다 정확하면" 한 번에 confirmed 로. 각 행을 개별 save 로 처리 → confirmed_at·H3 정상.
     *   ⚠ bulk update(whereIn->update) 금지 — 모델 이벤트 안 떠서 confirmed_at 누락 (SKILLS §2).
     *   현재 화면 필터(status/salesman/held/month)와 동일 스코프 → 보이는 대기 정산만 확정.
     */
    public function confirmMonth(): void
    {
        abort_unless(auth()->user()?->canConfirmFinance(), 403);

        if ($this->monthFilter === '') {
            $this->dispatch('notify', message: __('settlement.batch.select_month'), type: 'warning');

            return;
        }

        $targets = Settlement::query()
            ->whereIn('settlement_status', ['pending', 'calculating'])
            // 🚪 프리랜서 퇴사자 건은 일괄에서 뺀다(jin 2026-10-15 «퇴사자건은 빼고») — 퇴사자 정산에서 따로 보고 하나씩 확정한다.
            ->whereDoesntHave('salesman', fn ($q) => $q->immediateLeavers())
            ->when($this->statusFilter, fn ($q) => $q->where('settlement_status', $this->statusFilter))
            ->when($this->heldOnly, fn ($q) => $q->payoutHeldByUnpaid())
            ->when($this->secondaryFilter, fn ($q) => $q->secondaryFilter($this->secondaryFilter))
            ->when($this->overrideOnly, fn ($q) => $q->whereNotNull('gate_override_at'))
            ->when($this->salesmanFilter, fn ($q) => $q->where('salesman_id', $this->salesmanFilter))
            ->when($this->monthFilter, $this->monthScope())
            ->get();

        if ($targets->isEmpty()) {
            $this->dispatch('notify', message: __('settlement.batch.confirm_none'), type: 'warning');

            return;
        }

        $ok = 0;
        $fail = 0;
        foreach ($targets as $s) {
            try {
                $this->confirmOne($s);
                $ok++;
            } catch (\Throwable $e) {
                $fail++;
            }
        }

        unset($this->settlements, $this->salesmanSummaries);
        if ($fail > 0) {
            $this->dispatch('notify', message: __('settlement.batch.confirm_partial', ['ok' => $ok, 'fail' => $fail]), type: 'warning');
        } else {
            $this->dispatch('notify', message: __('settlement.batch.confirmed', ['count' => $ok]), type: 'success');
        }
    }

    /**
     * 회의확장씬 #8 (2026-05-22) — 2차 정산 완료 (secondary_status='closed').
     * paid → secondary_pending (자동) 후 [관리]/[재무] 가 기타비용 수정 → 최종 마무리.
     * closed 이후 회계 잠금 (Vehicle 측 가드 Step B-2 에서 처리).
     *
     * 2026-07-06 재피벗 (실현손익) — close_rate 제거.
     *   환차(2차분) = 실입금KRW − baseline
     *     실입금KRW = sale_received_krw_accumulated (잔금 row환율 + 기타 판매환율)
     *     baseline  = sale_total_amount(총판매가 외화) × 판매환율(vehicle.exchange_rate)
     *   완납게이트(sale_unpaid_amount ≤ 0) 하에서 기타 term 상쇄 → 순수 실현환차 보장.
     *   KRW 차량 또는 판매환율 없음 → 0/null (환차 없음).
     *
     * 🚨 2026-08-06 (jin) — **이 값은 더 이상 지급액에 가산되지 않는다.**
     *   환차는 판매금원화의 환율(Vehicle::settlement_exchange_rate)로 1차 정산에 이미 들어갔다.
     *   여기 기록은 실현 환차 총액의 **감사·참고용**이다. 2차 마감이 이월(carryover)로 넘기는 것은
     *   명세서 기입(탁송비·면허비 등 비용 9개) 변동분이다.
     *   ⚠️ 두 숫자는 크기가 다르다 — 여기 환차는 총판매가(운임비 포함) 기준 총액이고,
     *      1차에 반영된 몫은 정산 base(운임비 제외) × 0.9 × 비율 만큼이다.
     */
    /**
     * 정산 락 개편 (jin 2026-07-24) — 마감(closed)된 정산의 회계 재조정 진입.
     * 잠금 원인이 2차 정산 마감이므로 잠금 해제도 정산 화면에서 시작한다.
     * 사유 입력 → 차량 잠금 토큰 발급 → 해당 차량 편집 패널로 이동해 실제 수정.
     */
    public function openReadjustModal(int $settlementId): void
    {
        $settlement = Settlement::with('vehicle')->findOrFail($settlementId);
        $vehicle = $settlement->vehicle;
        if (! $vehicle || ! auth()->user()?->canUnlockLedger($vehicle)) {
            $this->dispatch('notify', message: __('settlement.readjust.no_perm'), type: 'error');

            return;
        }
        $this->readjustVehicleId = $vehicle->id;
        $this->readjustReason = '';
        $this->showReadjustModal = true;
    }

    public function closeReadjustModal(): void
    {
        $this->showReadjustModal = false;
        $this->readjustReason = '';
        $this->readjustVehicleId = null;
    }

    public function submitReadjust()
    {
        $this->validate(
            ['readjustReason' => ['required', 'string', 'min:10']],
            ['readjustReason.required' => __('settlement.readjust.reason_required'),
                'readjustReason.min' => __('settlement.readjust.reason_min')]
        );

        $vehicle = Vehicle::find($this->readjustVehicleId);
        if (! $vehicle || ! auth()->user()?->canUnlockLedger($vehicle)) {
            $this->dispatch('notify', message: __('settlement.readjust.no_perm'), type: 'error');

            return;
        }

        try {
            app(\App\Services\VehicleLedgerUnlockService::class)->unlock(
                $vehicle, auth()->user(), $this->readjustReason
            );
        } catch (\Throwable $e) {
            $this->dispatch('notify', message: __('settlement.readjust.failed', ['error' => $e->getMessage()]), type: 'error');

            return;
        }

        // 토큰 발급됨 → 차량 편집 패널로 이동해 회계필드 수정.
        return redirect()->route('erp.vehicles.index', ['openVehicle' => $vehicle->id]);
    }

    /** 2차 마감 권한 — 인라인 단건·일괄이 같은 조건을 본다. */
    private function canCloseSecondary(): bool
    {
        $user = auth()->user();

        // 🔑 업무관리자도 2차 마감을 한다 (jin 2026-11-22 «업무관리자도 포함») — 명세서 기입 권한(canCorrectSecondaryCosts)과 같은 범위.
        return (bool) $user?->canCorrectSecondaryCosts();
    }

    /**
     * 2차 마감을 막는 사유 — 단건·일괄 미리보기·일괄 실행의 **단일 출처** (jin 2026-08-26).
     *   null = 마감 가능 / 문자열 = 번역 키.
     * ⚠️ 미리보기와 실행이 각자 조건을 들면 「목록엔 마감된다고 떴는데 안 닫히는」 행이 생긴다.
     *
     * - 🔀 **2026-10-06 (jin) — 완납 게이트 제거.** 구(2026-07-06 재피벗 #3)는 외화 원금 완납 후에만 마감이었다
     *   (미완납 마감 = 원금 미수가 환차손으로 둔갑). 10-01 B안 뒤로 환차 식이 **받은 몫만** 세므로 그 왜곡이 없어졌고,
     *   jin: *「미수 있어도 마감은 하자. 미수금액만 보여주고, 그건 받아야 하는 금액으로 남기기만 하면 돼」*.
     *   미수는 행·드로어에 그대로 남고, 마감 뒤 들어오는 돈은 `Vehicle::ledgerLockedForNewPayments()` 가
     *   미수 > 0 인 동안 열어 둬 기록할 수 있다(담당자 정산엔 반영 안 됨 — 마감 = 1회 확정).
     * - 환율: 판매환율이 0/null 이면 환차 계산 불가.
     */
    private function secondaryCloseBlocker(Settlement $settlement): ?string
    {
        // 🧩 단일 출처 = SecondaryCloseService (2026-12-03) — 콘솔 일괄 마감(settlements:close-secondary)과 같은 판정.
        return \App\Services\SecondaryCloseService::blocker($settlement);
    }

    public function closeSecondarySettlement(int $id): void
    {
        abort_unless($this->canCloseSecondary(), 403, __('settlement.forbidden_close'));

        $settlement = Settlement::findOrFail($id);
        $blocker = $this->secondaryCloseBlocker($settlement);
        if ($blocker !== null) {
            $type = $blocker === 'settlement.notify.close_not_pending' ? 'warning' : 'error';
            $this->dispatch('notify', message: __($blocker), type: $type);

            return;
        }

        [$exchangeDiff, $carryoverOut] = $this->closeOne($settlement);

        unset($this->settlements);
        $msg = __('settlement.notify.close_done');
        if ($exchangeDiff !== null && abs($exchangeDiff) > 0.01) {
            $sign = $exchangeDiff > 0 ? '+' : '';
            $msg .= __('settlement.notify.close_diff_suffix', ['sign' => $sign, 'amount' => number_format($exchangeDiff)]);
        }
        if ($carryoverOut !== 0) {
            $sign = $carryoverOut > 0 ? '+' : '';
            $msg .= __('settlement.notify.close_carry_suffix', ['sign' => $sign, 'amount' => number_format($carryoverOut)]);
        }
        $this->dispatch('notify', message: $msg, type: 'success');
    }

    /**
     * 2차 마감 단건 실행 (인라인·일괄 공용) — 가드는 **호출 전에** secondaryCloseBlocker 로 통과시킬 것.
     *
     * @return array{0: float|null, 1: int}  [환차 KRW, 이월 KRW]
     */
    private function closeOne(Settlement $settlement): array
    {
        // 🧩 계산은 SecondaryCloseService 한 곳(2026-12-03) — 화면과 콘솔 일괄 마감이 같은 식을 쓴다. 화면은 항상 이월을 붙인다.
        return \App\Services\SecondaryCloseService::closeOne($settlement);
    }

    // -- 2차 정산 완료 일괄 (jin 2026-08-26) ---------------------------------
    //   마감은 되돌릴 수 없다(secondary_status='closed' = 회계 락 단일 트리거, 해제는 차량별
    //   [잠금 해제] + 관리 승인). 그래서 wire:confirm 한 줄이 아니라 **무엇이 닫히고 무엇이
    //   왜 빠지는지** 보여주는 미리보기 모달을 거친다(월정산 제출 모달과 같은 형태).
    //   ⚠️ 건너뛴 건을 카운터에 뭉뚱그리지 말 것 — 정작 봐야 할 차(미완납·환율누락)가 숫자에 묻힌다.

    public bool $showCloseSecondaryModal = false;

    /**
     * 일괄 대상 -- 2차 대기 + **현재 화면 필터**. 목록에 보이는 것만 닫힌다.
     *
     * 🔀 2026-10-06 (jin) — 일괄은 **「2차 가능」(지급 뒤 비용 기입됨)만** 닫는다. 「비용 대기」는 미리보기에 건수로만 보이고
     *    단건 [2차 완료]로는 종전대로 닫을 수 있다(추가 비용이 원래 없는 차). `$which='waiting'` 은 그 건수용.
     */
    private function secondaryCloseTargets(string $which = 'ready', int $afterId = 0, ?int $limit = null)
    {
        return $this->secondaryCloseQuery($which)
            // ⚠️ salesman 컬럼 제한 금지 (tier) — actual_payout 이 통째로 틀어진다.
            ->with(['vehicle.finalPayments', 'vehicle.receivableHistories', 'salesman'])
            ->when($afterId > 0, fn ($q) => $q->where('settlements.id', '>', $afterId))
            ->orderBy('id')
            ->when($limit !== null, fn ($q) => $q->limit($limit))
            ->get();
    }

    /** 일괄 대상의 조건 한 곳 — 건수(버튼 · 미리보기 · 진행률)와 실제 대상이 같은 조회를 쓴다. */
    private function secondaryCloseQuery(string $which)
    {
        return Settlement::query()
            ->secondaryFilter($which === 'waiting' ? 'waiting' : 'ready')
            ->tap(fn ($q) => $this->applySearch($q))
            ->tap(fn ($q) => $this->applyChipFilters($q))
            ->when($this->statusFilter, fn ($q) => $q->where('settlement_status', $this->statusFilter))
            ->when($this->heldOnly, fn ($q) => $q->payoutHeldByUnpaid())
            ->when($this->secondaryFilter, fn ($q) => $q->secondaryFilter($this->secondaryFilter))
            ->when($this->overrideOnly, fn ($q) => $q->whereNotNull('gate_override_at'))
            ->when($this->salesmanFilter, fn ($q) => $q->where('salesman_id', $this->salesmanFilter))
            ->when($this->monthFilter, $this->monthScope());
    }

    /**
     * 이번 일괄이 닫는 쪽 — 「비용 대기」 칩이 켜져 있을 때만 비용 대기, 그 밖엔 종전대로 「2차 가능」
     * (jin 2026-12-03 «비용대기도 일괄처리 가능하도록. 필터축으로만 가능»).
     */
    private function bulkCloseWhich(): string
    {
        return $this->secondaryFilter === 'waiting' ? 'waiting' : 'ready';
    }

    /**
     * 이 달 2차 대기 건수 — **버튼 노출 판정용** (jin 2026-08-26).
     *   0 이면 버튼을 아예 안 띄운다. "이번 달에도 눌러야 하나" 하는 헷갈림을 없앤다.
     *
     * 🧭 jin 제안은 「일괄 확정을 1회라도 누른 이전 달에만」이었는데, **누른 기록이 없다**
     *   (confirmMonth 는 이벤트를 안 남기고, 한 건씩 인라인 확정해도 결과가 같다).
     *   그럴 필요도 없다 — secondary_status='pending' 은 **이미 지급(paid)된 정산**에만 붙으므로
     *   그 달이 확정·배치·승인을 이미 거쳤다는 뜻이다. 조건이 데이터에 이미 들어 있다.
     *   ⇒ 달력 규칙(귀속월/지급월 경계) 없이 건수만 보면 된다. 실측: 06월 27 · 07월 27 · 당월 0.
     *
     * ⚠️ 이 화면은 wire:poll.30s 라 매 30초 재평가된다 — accessor 를 도는 closeSecondaryPreview 를
     *   여기서 부르지 말 것(모달 안에서만 쓴다). 여긴 순수 count 여야 한다.
     */
    #[Computed]
    public function secondaryPendingCount(): int
    {
        if (! $this->canCloseSecondary() || $this->monthFilter === '') {
            return 0;
        }

        // 🔀 2026-11-14 (jin) — 「2차 가능」만 센다. 구: 2차 대기 전체(비용 대기 포함)라 버튼은 (2)인데
        //   창은 「마감할 정산 0건」 — 숫자만 보면 비용 대기까지 마감될 것처럼 보였다. 실제 대상(secondaryCloseTargets)과 같은 축.
        // 🔀 2026-12-05 — 「비용 대기」 칩이 켜져 있으면 비용 대기 건수(그때 버튼이 그쪽을 닫는다).
        return $this->secondaryCloseQuery($this->bulkCloseWhich())->count();
    }

    /** 미리보기 -- 닫을 것 / 건너뛸 것(사유 포함). 실행과 같은 secondaryCloseBlocker 를 쓴다. */
    #[Computed]
    public function closeSecondaryPreview(): array
    {
        $which = $this->bulkCloseWhich();
        $total = $this->secondaryCloseQuery($which)->count();
        $ready = [];
        $skipped = [];
        $carry = ['count' => 0, 'plus' => 0, 'minus' => 0];
        // 🐢 비용 대기는 한 달에 수백 건이다(ssancarerp 귀속 10월 430건) — 행마다 실지급액 accessor 를 도는 목록은 앞 N건만 그린다.
        foreach ($this->secondaryCloseTargets($which, 0, self::CLOSE_PREVIEW_MAX) as $s) {
            $row = [
                'id' => $s->id,
                'plate' => $s->vehicle?->vehicle_number ?? '-',
                'salesman' => $s->salesman?->name ?? '-',
                'payout' => (int) $s->actual_payout,
                // 🚪 예외 건은 **완납이 아닌데도** 「닫을 것」에 들어온다 — 표시가 없으면
                //    매달 「왜 이건 닫히지」가 된다(§8 #60). 미수를 함께 보여준다.
                'override' => $s->hasGateOverride(),
                'unpaid' => $s->vehicle
                    ? $s->vehicle->currency.' '.number_format((float) $s->vehicle->sale_unpaid_amount, 2)
                    : '',
            ];
            $blocker = $this->secondaryCloseBlocker($s);
            if ($blocker === null) {
                // 💸 마감하면 생길 이월 · 건당 재평가 — 실행과 같은 계산(2026-12-05, 구: 실행해야만 보였다).
                $pv = \App\Services\SecondaryCloseService::previewClose($s);
                $row += $pv;
                if ($pv['carry'] !== 0) {
                    $carry['count']++;
                    $carry[$pv['carry'] > 0 ? 'plus' : 'minus'] += $pv['carry'];
                }
                $ready[] = $row;
            } else {
                $row['reason'] = __($blocker);
                $skipped[] = $row;
            }
        }

        // 💴 「비용 대기」는 대상이 아니다 — 건수로만 보여 준다(§8 #67 건너뛴 것을 숨기지 않는다).
        return [
            'which' => $which, 'total' => $total, 'capped' => $total > self::CLOSE_PREVIEW_MAX,
            'ready' => $ready, 'skipped' => $skipped, 'carry' => $carry,
            'waiting' => $which === 'ready' ? $this->secondaryCloseQuery('waiting')->count() : 0,
        ];
    }

    public function openCloseSecondaryModal(): void
    {
        if (! $this->canCloseSecondary()) {
            $this->dispatch('notify', message: __('settlement.forbidden_close'), type: 'error');

            return;
        }
        if ($this->monthFilter === '') {
            $this->dispatch('notify', message: __('settlement.batch.select_month'), type: 'warning');

            return;
        }

        unset($this->closeSecondaryPreview);
        $preview = $this->closeSecondaryPreview;
        if (empty($preview['ready']) && empty($preview['skipped'])) {
            $this->dispatch('notify', message: __('settlement.batch.close_none'), type: 'warning');

            return;
        }

        $this->showCloseSecondaryModal = true;
    }

    public function closeCloseSecondaryModal(): void
    {
        $this->showCloseSecondaryModal = false;
    }

    /** 일괄 마감 진행 상태 — 한 요청에 CLOSE_CHUNK 건씩 닫고 브라우저가 다음 묶음을 부른다. */
    public array $closeRun = ['active' => false, 'which' => 'ready', 'cursor' => 0, 'ok' => 0, 'skip' => 0, 'fail' => 0, 'total' => 0];

    /** 미리보기 목록에 그리는 최대 건수 · 한 요청에 닫는 건수(운영 실측 12-03: 한 건 약 0.3초 — 30건 ≈ 9초). */
    public const CLOSE_PREVIEW_MAX = 150;

    public const CLOSE_CHUNK = 30;

    public function closeSecondaryMonth(): void
    {
        abort_unless($this->canCloseSecondary(), 403, __('settlement.forbidden_close'));

        $which = $this->bulkCloseWhich();
        $this->closeRun = ['active' => true, 'which' => $which, 'cursor' => 0, 'ok' => 0, 'skip' => 0, 'fail' => 0,
            'total' => $this->secondaryCloseQuery($which)->count()];
        $this->closeSecondaryChunk();
    }

    /**
     * 한 묶음 마감 (2026-12-05) — 비용 대기는 한 달에 수백 건이라 한 요청에 다 닫으면 시간 제한에 걸린다.
     * id 순으로 CLOSE_CHUNK 건을 닫고, 더 있으면 브라우저가 이 메서드를 다시 부른다. 중간에 창을 닫으면 거기서 멈춘다
     * (닫힌 건은 닫힌 채 · 남은 건은 2차 대기 그대로 — 다시 누르면 이어서 닫는다).
     */
    public function closeSecondaryChunk(): void
    {
        abort_unless($this->canCloseSecondary(), 403, __('settlement.forbidden_close'));
        if (! ($this->closeRun['active'] ?? false)) {
            return;
        }

        $which = ($this->closeRun['which'] ?? '') === 'waiting' ? 'waiting' : 'ready';
        $rows = $this->secondaryCloseTargets($which, (int) ($this->closeRun['cursor'] ?? 0), self::CLOSE_CHUNK);
        foreach ($rows as $s) {
            $this->closeRun['cursor'] = $s->id;
            if ($this->secondaryCloseBlocker($s) !== null) {
                $this->closeRun['skip']++;

                continue;
            }
            try {
                $this->closeOne($s);
                $this->closeRun['ok']++;
            } catch (\Throwable $e) {
                $this->closeRun['fail']++;
                report($e);
            }
        }
        unset($this->settlements, $this->salesmanSummaries, $this->closeSecondaryPreview, $this->secondaryChipAxes, $this->secondaryPendingCount);

        if ($rows->count() >= self::CLOSE_CHUNK) {
            $this->js('$wire.closeSecondaryChunk()');   // 다음 묶음

            return;
        }

        ['ok' => $ok, 'skip' => $skip, 'fail' => $fail] = $this->closeRun;
        $this->closeRun['active'] = false;
        $this->showCloseSecondaryModal = false;
        unset($this->settlements, $this->salesmanSummaries, $this->closeSecondaryPreview);

        if ($ok === 0) {
            $this->dispatch('notify', message: __('settlement.batch.close_none_done', ['skip' => $skip + $fail]), type: 'warning');

            return;
        }
        $this->dispatch(
            'notify',
            message: __('settlement.batch.close_done', ['ok' => $ok, 'skip' => $skip + $fail]),
            type: ($skip + $fail) > 0 ? 'warning' : 'success'
        );
    }

    private function resetForm(): void
    {
        $this->vehicle_id = null;
        $this->vehicleSearch = '';
        $this->salesman_id = null;
        $this->settlement_type = 'ratio';
        $this->settlement_ratio = null;
        $this->per_unit_amount = null;
        $this->other_deduction = 0;
        $this->settlement_status = 'pending';
        $this->note = '';
    }
}; ?>

<div wire:poll.30s>
{{-- 성공 토스트 --}}
@if(session('success'))
<div x-data="{show:true}" x-show="show" x-init="setTimeout(()=>show=false,3000)"
     class="fixed top-4 right-4 z-50 rounded-lg bg-green-600 px-4 py-3 text-sm text-white shadow-lg">
    {{ session('success') }}
</div>
@endif

<div class="flex h-full flex-col gap-4 p-3 md:p-6">

{{-- 헤더 --}}
{{-- flex-wrap — 폰에서 제목이 「정산 관/리」로 쪼개지고 [예외 대상]이 두 줄이 됐다(2026-10-13). 넓은 화면은 종전과 같다. --}}
<div class="flex flex-wrap items-center justify-between gap-2">
    <div>
        <h1 class="whitespace-nowrap text-xl font-bold text-gray-800">{{ __('settlement.title') }}</h1>
        <p class="mt-0.5 text-xs text-gray-500">{{ __('settlement.total', ['count' => $this->settlements->total()]) }}</p>
    </div>
    <div class="flex flex-wrap items-center gap-2 whitespace-nowrap">
        <select wire:model.live="perPage" class="input-filter">
            <option value="10">{{ __('common.per_page', ['count' => 10]) }}</option>
            <option value="30">{{ __('common.per_page', ['count' => 30]) }}</option>
            <option value="50">{{ __('common.per_page', ['count' => 50]) }}</option>
            <option value="100">{{ __('common.per_page', ['count' => 100]) }}</option>
        </select>
        {{-- 🚪 예외 대상 (jin 2026-09-12) — 정산이 아예 안 생긴 차를 사유만 쓰고 만든다.
             🚫 건수 뱃지를 달지 말 것 — 후보 판정은 미수 accessor 라 wire:poll.30s 에 올릴 수 없고,
                SQL 근사치는 조건 복제가 된다(§8 #44·#67). --}}
        @if(auth()->user()?->canConfirmFinance())
        <button wire:click="openGateCandidates"
                class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm font-medium text-amber-700 hover:bg-amber-100">
            {{ __('settlement.gate.candidates_btn') }}
        </button>
        @endif
        <button wire:click="openCreate" class="btn-primary">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
            {{ __('settlement.add') }}
        </button>
    </div>
</div>

{{-- 필터 바 --}}
<div class="flex flex-wrap items-center gap-2 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2">
    <x-erp.search-bar :placeholder="__('settlement.search_ph')" width="w-36">
    <select wire:model="statusFilter" class="input-filter">
        <option value="">{{ __('settlement.filter_all_status') }}</option>
        <option value="pending">{{ __('settlement.status.pending') }}</option>
        <option value="calculating">{{ __('settlement.status.calculating') }}</option>
        <option value="confirmed">{{ __('settlement.status.confirmed') }}</option>
        <option value="paid">{{ __('settlement.status.paid') }}</option>
    </select>
    {{-- 2차 정산 필터 (jin 2026-10-06) — 「2차 가능」(지급 뒤 비용 기입됨)만 솔팅해 일괄 마감하고, 「비용 대기」는 따로 뽑아 명세서 기입으로. --}}
    <select wire:model="secondaryFilter" class="input-filter" title="{{ __('settlement.filter_secondary_ready_title') }}" data-secondary-filter>
        <option value="">{{ __('settlement.filter_all_secondary') }}</option>
        <option value="ready">{{ __('settlement.secondary.ready') }}</option>
        <option value="waiting">{{ __('settlement.secondary.waiting') }}</option>
        <option value="pending">{{ __('settlement.secondary.pending') }}</option>
        <option value="closed">{{ __('settlement.secondary.closed') }}</option>
    </select>
    {{-- 지급 게이트 (jin 2026-07-08) — 미수로 지급보류된 확정 정산만 --}}
    <button type="button" wire:click="toggleHeld"
            class="rounded border px-2.5 py-1.5 text-sm font-medium {{ $heldOnly ? 'border-red-300 bg-red-50 text-red-700' : 'border-gray-300 bg-white text-gray-500 hover:bg-gray-50' }}">
        {{ __('settlement.held.filter') }}
    </button>
    {{-- 🔽 드롭박스콤보공용 (jin 2026-11-22 «지금 할 때 하는 게 낫지 않나») — 담당자도 치면서 찾는다. 비우면(×) 전체. --}}
    <x-erp.combobox wire:key="stl-sm-filter-{{ $salesmanFilter }}" model="salesmanFilter" :options="$this->salesmen"
        :selected="$salesmanFilter" empty-value="0" placeholder="{{ __('settlement.filter_all_salesman') }}" class="w-40" deferred />
    {{-- 정산 귀속월(attributed_month=완납월, 1일~말일) 솔팅 + 익월 10일 지급 라벨 (A-3 2026-07-08). --}}
    <select wire:model="monthFilter" class="input-filter" title="{{ __('settlement.filter_month_title') }}">
        <option value="">{{ __('settlement.filter_all_month') }}</option>
        @foreach($this->availableMonths as $ym)
        @php $payDate = \Carbon\Carbon::parse($ym.'-01')->addMonthNoOverflow()->format('Y-m').'-10'; @endphp
        <option value="{{ $ym }}">{{ $ym }} {{ __('settlement.filter_month_label') }} → {{ $payDate }} {{ __('settlement.filter_month_pay') }}</option>
        @endforeach
    </select>
    {{-- 다른 달에 남은 확정 대기 — 월 기본값이 가린 것을 화면이 스스로 말한다(위 computed 참조). --}}
    @if($this->pendingOutsideMonth > 0)
    <button type="button" wire:click="clearMonthFilter"
            class="badge badge-amber hover:underline"
            title="{{ __('settlement.pending_outside_month_title') }}">
        {{ __('settlement.pending_outside_month', ['count' => $this->pendingOutsideMonth]) }}
    </button>
    @endif
    <input wire:model="dateFrom" type="date" class="input-filter" />
    <span class="text-gray-400 text-sm">~</span>
    <input wire:model="dateTo" type="date" class="input-filter" />
    </x-erp.search-bar>
    {{-- 🏷️ 2차 필터 축 (jin 2026-12-03 · 12-05) — 비용 대기 · 2차 가능 · 게이트 예외 + 건수. 구 「예외 처리만」 버튼이 이리로 왔다.
         「비용 대기」를 켜고 귀속월을 고르면 일괄 마감 버튼이 비용 대기를 닫는다. --}}
    <x-erp.filter-chips :axes="$this->secondaryChipAxes" />
    <x-erp.filter-chips :axes="$this->chipAxes()" />
    {{-- 엑셀 내려받기 (jin 2026-08-03) — 화면 필터 그대로. 영업담당자별 시트로 나뉘고 첫 시트가 요약.
         "전체(필터 무시)" 범위는 일부러 안 만든다 — 화면에서 본 것과 다른 게 나오면 대조가 무의미(SKILLS §14). --}}
    <button type="button" title="{{ __('settlement.export_hint') }}"
            x-data
            @click="(() => {
                const p = new URLSearchParams();
                if ($wire.search) p.set('q', $wire.search);
                if ($wire.statusFilter) p.set('status', $wire.statusFilter);
                if ($wire.heldOnly) p.set('held', '1');
                if ($wire.secondaryFilter) p.set('secondary', $wire.secondaryFilter);
                if ($wire.salesmanFilter) p.set('salesmanId', $wire.salesmanFilter);
                if ($wire.monthFilter) p.set('month', $wire.monthFilter);
                if ($wire.dateFrom) p.set('dateFrom', $wire.dateFrom);
                if ($wire.dateTo) p.set('dateTo', $wire.dateTo);
                if ($wire.overrideOnly) p.set('ovr', '1');
                const chips = $wire.chipFilters || {};   // 🏷️ 필터칩도 화면 그대로(2026-11-22)
                if (chips.domestic) p.set('domestic', '1');
                if (chips.reanchored) p.set('reanchored', '1');
                window.location.href = '{{ route('erp.settlements.export') }}?' + p.toString();
            })()"
            class="inline-flex items-center gap-1 rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-600 hover:bg-gray-50">
        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4M17 8l-5-5-5 5M12 3v12"/></svg>
        {{ __('settlement.export_btn') }}
    </button>
    {{-- jin 2026-07-09 — 선택 월 미확정 정산 일괄 확정 (확정 → 이후 월정산 제출). --}}
    @if(auth()->user()->canConfirmFinance() && $monthFilter !== '')
    <button wire:click="confirmMonth" wire:confirm="{{ __('settlement.batch.confirm_month_prompt', ['month' => $monthFilter]) }}"
            class="rounded-md border border-emerald-500 px-3 py-1.5 text-xs font-medium text-emerald-700 hover:bg-emerald-50">
        {{ __('settlement.batch.confirm_month') }}</button>
    @endif
    {{-- jin 2026-08-26 — 2차 정산 완료 일괄. 마감은 되돌릴 수 없어 미리보기 모달을 반드시 거친다.
         대상(2차 대기)이 0건인 달엔 아예 안 뜬다 — 권한·월 판정까지 secondaryPendingCount 안에 있다. --}}
    @if($this->secondaryPendingCount > 0)
    <button wire:click="openCloseSecondaryModal"
            class="rounded-md border border-violet-500 px-3 py-1.5 text-xs font-medium text-violet-700 hover:bg-violet-50">
        {{ __($secondaryFilter === 'waiting' ? 'settlement.batch.close_secondary_waiting' : 'settlement.batch.close_secondary', ['count' => $this->secondaryPendingCount]) }}</button>
    @endif
    @if(auth()->user()->canSubmitPayoutBatch() && $monthFilter !== '')
    {{-- 승인큐 이동링크 제거 (2026-07-07 jin) — 사이드바 정산그룹 「승인큐」 메뉴로 접근. 여기선 헷갈림만 유발. --}}
    {{-- jin 2026-08-06 — wire:confirm 한 줄에서 확인 모달로. 조정(매입취소 손실 차감·수동)을
         제출 전에 확정해야 카톡 총액과 실제 지급액이 어긋나지 않는다. --}}
    <button wire:click="openSubmitModal" class="btn-primary text-xs">{{ __('settlement.batch.submit') }}</button>
    @endif
</div>

{{-- ── 🚪 퇴사자 정산 (jin 2026-10-15) ─────────────────────────────────────────
     프리랜서 퇴사자만. 펼쳐야 계산한다(wire:poll 과 겹치지 않게). 「먼저 처리할 것」(미확정·미수 보류)을 숫자로. --}}
<div class="mt-3" data-leavers>
    <button type="button" wire:click="toggleLeavers" class="flex items-center gap-2 text-xs text-gray-500 hover:text-violet-700">
        <span class="inline-block transition-transform {{ $showLeavers ? 'rotate-90' : '' }}">▸</span>
        <span>{{ __('settlement.batch.leavers_title') }}</span>
        @if($this->leaverOpenCount > 0)<span class="pill-count">{{ $this->leaverOpenCount }}</span>@endif
    </button>
    @if($showLeavers)
    <div class="card mt-2">
        <p class="text-[11px] text-gray-500">{{ __('settlement.batch.leavers_hint') }}</p>
        @if(empty($this->leaverRows))
        <p class="mt-2 text-sm text-gray-400">{{ __('settlement.batch.leavers_none') }}</p>
        @else
        <div class="mt-2 overflow-x-auto">
        <table class="w-full min-w-[640px] text-xs">
            <thead>
                <tr class="border-b border-gray-200 text-left text-gray-500">
                    <th class="pb-2 pr-3 font-medium">{{ __('settlement.batch.leaver_col.name') }}</th>
                    <th class="pb-2 pr-3 font-medium">{{ __('settlement.batch.leaver_col.left_at') }}</th>
                    <th class="pb-2 pr-3 text-right font-medium">{{ __('settlement.batch.leaver_col.eligible') }}</th>
                    <th class="pb-2 pr-3 text-right font-medium">{{ __('settlement.batch.leaver_col.todo') }}</th>
                    <th class="pb-2 pr-3 text-right font-medium">{{ __('settlement.batch.leaver_col.carryover') }}</th>
                    <th class="pb-2 pr-3 text-right font-medium">{{ __('settlement.batch.leaver_col.deposit') }}</th>
                    <th class="pb-2 pr-3 font-medium">{{ __('settlement.batch.leaver_col.last') }}</th>
                    <th class="pb-2 font-medium"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @foreach($this->leaverRows as $r)
                <tr wire:key="leaver-{{ $r['salesman_id'] }}" data-leaver-row="{{ $r['salesman_id'] }}">
                    <td class="py-2 pr-3 font-medium text-gray-800">{{ $r['name'] }}</td>
                    <td class="py-2 pr-3 text-gray-500">{{ $r['left_at'] }}</td>
                    <td class="py-2 pr-3 text-right font-mono">
                        @if($r['eligible_count'] > 0)
                            {{ $r['eligible_count'] }}건 · ₩{{ number_format($r['eligible_sum']) }}
                        @else
                            <span class="text-gray-400">-</span>
                        @endif
                        {{-- 💰 예치금이 있으면 그것까지 더한 최종 예상(지급 가능 + 이월 + 예치금) — 모달 선입력과 같은 식 --}}
                        @if(($r['deposit'] ?? 0) > 0 && !$r['blocked'] && !$r['pending_leaver_batch_id'])
                            <div class="text-[10px] text-violet-700" data-leaver-final-with-deposit>{{ __('settlement.batch.leaver_col.final_with_deposit', ['amount' => number_format(max(0, $r['eligible_sum'] + $r['carryover'] + (int) $r['deposit']))]) }}</div>
                        @endif
                    </td>
                    <td class="py-2 pr-3 text-right">
                        @if($r['unconfirmed'] > 0)<span class="badge badge-amber">{{ __('settlement.batch.leaver_col.unconfirmed', ['n' => $r['unconfirmed']]) }}</span>@endif
                        @if($r['held'] > 0)<span class="badge badge-red">{{ __('settlement.batch.leaver_col.held', ['n' => $r['held']]) }}</span>@endif
                        @if($r['in_batch'] > 0)<span class="badge badge-blue" title="#{{ implode(', #', $r['in_batch_ids']) }}">{{ __('settlement.batch.leaver_col.in_batch', ['n' => $r['in_batch']]) }}</span>@endif
                        @if($r['unconfirmed'] === 0 && $r['held'] === 0 && $r['in_batch'] === 0)<span class="text-gray-400">-</span>@endif
                    </td>
                    <td class="py-2 pr-3 text-right font-mono {{ $r['carryover'] < 0 ? 'text-rose-600' : ($r['carryover'] > 0 ? 'text-emerald-600' : 'text-gray-400') }}">
                        {{ $r['carryover'] === 0 ? '-' : (($r['carryover'] < 0 ? '−' : '+').number_format(abs($r['carryover']))) }}
                    </td>
                    <td class="py-2 pr-3 text-right font-mono text-gray-600">{{ $r['deposit'] === null ? '-' : '₩'.number_format($r['deposit']) }}</td>
                    <td class="py-2 pr-3 text-gray-500">
                        @if($r['last_batch'])#{{ $r['last_batch']['id'] }} · {{ $r['last_batch']['date'] }} · ₩{{ number_format($r['last_batch']['total']) }}@else - @endif
                    </td>
                    <td class="py-2 text-right">
                        @if($r['pending_leaver_batch_id'])
                            <span class="badge badge-amber">{{ __('settlement.batch.leaver_pending_badge', ['id' => $r['pending_leaver_batch_id']]) }}</span>
                        @elseif($r['blocked'])
                            {{-- 🚫 미확정·미수 보류가 남아 있으면 못 올린다(jin «전부 정리되어야 정산») — 미수 보류는 「예외 대상」으로 풀 수 있다 --}}
                            <span class="badge badge-gray" title="{{ __('settlement.batch.leaver_blocked', ['u' => $r['unconfirmed'], 'h' => $r['held']]) }}" data-leaver-blocked>{{ __('settlement.batch.leaver_blocked_short') }}</span>
                        @elseif(auth()->user()->canSubmitPayoutBatch() && ($r['eligible_count'] > 0 || $r['carryover'] !== 0 || ($r['deposit'] ?? 0) > 0))
                            <button type="button" wire:click="openLeaverModal({{ $r['salesman_id'] }})" class="btn-primary text-xs">{{ __('settlement.batch.leaver_submit') }}</button>
                        @endif
                    </td>
                </tr>
                {{-- 그 사람의 처리 대상 정산 — 여기서 [확정]·[예외 등록]·[예외 해제]. 일반 목록에는 안 나온다(jin 2026-10-15). --}}
                @if(!empty($r['lines']))
                <tr wire:key="leaver-lines-{{ $r['salesman_id'] }}" class="bg-gray-50/60">
                    <td colspan="8" class="px-3 py-2">
                        @php $canFin = auth()->user()->canConfirmFinance(); @endphp
                        <div class="space-y-1" data-leaver-lines="{{ $r['salesman_id'] }}">
                            {{-- 줄 수 = 처리 대상 전부(지급 가능 + 먼저 처리할 것). 「지급 가능 2건인데 줄은 4개」 혼동 방지(jin 2026-10-15) --}}
                            <div class="text-[10px] text-gray-500">{{ __('settlement.batch.leaver_lines_title', ['n' => count($r['lines']), 'ok' => $r['eligible_count'], 'u' => $r['unconfirmed'], 'h' => $r['held']]) }}</div>
                            @foreach($r['lines'] as $ln)
                            <div wire:key="leaver-line-{{ $ln['id'] }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px]">
                                <span class="font-medium text-gray-700">{{ $ln['plate'] }}</span>
                                <span class="text-gray-400">{{ $ln['month'] }}</span>
                                <span class="badge {{ ['pending' => 'badge-blue', 'calculating' => 'badge-amber', 'confirmed' => 'badge-green', 'paid' => 'badge-gray'][$ln['status']] ?? 'badge-gray' }}">{{ \Illuminate\Support\Facades\Lang::has('settlement.status.'.$ln['status']) ? __('settlement.status.'.$ln['status']) : $ln['status'] }}</span>
                                <span class="font-mono text-gray-700">₩{{ number_format($ln['payout']) }}</span>
                                @if($ln['batch_id'])
                                    {{-- 미배치만 그리므로 여기 올 일은 없다 — 안전망 --}}
                                    <span class="badge badge-blue">{{ __('settlement.batch.leaver_line_in_batch', ['id' => $ln['batch_id']]) }}</span>
                                @else
                                    @if($ln['held'])<span class="badge badge-red" title="{{ $ln['currency'] }} {{ number_format($ln['unpaid'], 2) }}">{{ __('settlement.batch.leaver_line_held') }}</span>@endif
                                    @if($ln['override'])<span class="badge badge-amber">{{ __('settlement.batch.leaver_line_override') }}</span>@endif
                                    @if($canFin)
                                        @if(in_array($ln['status'], ['pending', 'calculating'], true))
                                        <button type="button" wire:click="confirmSettlement({{ $ln['id'] }})" class="rounded border border-emerald-500 px-2 py-0.5 text-[11px] text-emerald-700 hover:bg-emerald-50" data-leaver-confirm="{{ $ln['id'] }}">{{ __('settlement.batch.leaver_line_confirm') }}</button>
                                        @endif
                                        @if($ln['held'])
                                        <button type="button" wire:click="startGateOverrideForSettlement({{ $ln['id'] }})" class="rounded border border-amber-500 px-2 py-0.5 text-[11px] text-amber-700 hover:bg-amber-50" data-leaver-exception="{{ $ln['id'] }}">{{ __('settlement.batch.leaver_line_exception') }}</button>
                                        @elseif($ln['override'])
                                        <button type="button" wire:click="releaseGateOverride({{ $ln['id'] }})" wire:confirm="{{ __('settlement.gate.confirm_release') }}" class="text-[11px] text-gray-400 hover:text-red-500">{{ __('settlement.batch.leaver_line_release') }}</button>
                                        @endif
                                    @endif
                                @endif
                            </div>
                            @endforeach
                        </div>
                    </td>
                </tr>
                @endif
                @endforeach
            </tbody>
        </table>
        </div>
        <p class="mt-2 text-[11px] text-gray-400">{{ __('settlement.batch.leaver_blockers_hint') }}</p>
        @endif
    </div>
    @endif
</div>

{{-- 🚪 퇴사 정산 제출 모달 — 월정산 모달의 축소판(대상 정산·이월·조정·결재선). 담당자는 그 사람으로 고정. --}}
@if($showLeaverModal)
@php $lp = $this->leaverPreview; @endphp
<div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-3" wire:key="leaver-modal">
    <div class="card max-h-[90vh] w-full max-w-2xl overflow-y-auto" data-leaver-modal>
        <div class="flex items-center justify-between">
            <h3 class="text-sm font-bold text-gray-800">{{ __('settlement.batch.leaver_modal_title', ['name' => $lp['name']]) }}</h3>
            <x-erp.modal-close wire:click="closeLeaverModal" />
        </div>

        <div class="mt-3 rounded-md bg-gray-50 px-3 py-2 text-xs">
            <div class="flex items-center justify-between">
                <span class="text-gray-600">{{ __('settlement.batch.modal_target', ['count' => count($lp['rows'])]) }}</span>
                <span class="font-mono font-semibold text-gray-800">₩{{ number_format($lp['payout_sum']) }}</span>
            </div>
            @foreach($lp['rows'] as $row)
            <div class="mt-1 flex items-center justify-between text-gray-500">
                <span>{{ $row['plate'] }} <span class="text-gray-400">· {{ $row['month'] }}</span></span>
                <span class="font-mono">₩{{ number_format($row['payout']) }}</span>
            </div>
            @endforeach
        </div>

        @php $lineOpts = \App\Models\SettlementPayoutBatch::approvalLineOptions(); @endphp
        @if(!empty($lineOpts))
        <div class="mt-3" data-approval-line>
            <div class="section-header"><span class="section-dot bg-sky-500"></span>
                <span class="section-title">{{ __('settlement.batch.line_title') }}</span></div>
            <div class="mt-1 grid gap-1.5 sm:grid-cols-3">
                @foreach($lineOpts as $title => $users)
                <div class="text-xs">
                    <label class="label-base">{{ $title }}</label>
                    <select wire:model="submitLine.{{ $title }}" class="input-base text-xs text-gray-800">
                        <option value="">{{ __('settlement.batch.line_none') }}</option>
                        @foreach($users as $u)
                        <option value="{{ $u->id }}">{{ $u->name }}@if(trim((string) $u->phone) === '') — {{ __('settlement.batch.line_no_phone') }}@endif</option>
                        @endforeach
                    </select>
                </div>
                @endforeach
            </div>
        </div>
        @endif

        @if(!empty($lp['carryovers']))
        <div class="mt-3" data-carryover-lines>
            <div class="section-header"><span class="section-dot bg-violet-500"></span>
                <span class="section-title">{{ __('settlement.batch.modal_carryover') }}</span></div>
            @foreach($lp['carryovers'] as $line)
            <div class="mt-1 flex items-start gap-2 rounded px-1.5 py-1 text-xs">
                <span class="flex-1 text-gray-400">{{ $line['reason'] }}</span>
                <span class="font-mono {{ $line['amount'] < 0 ? 'text-rose-600' : 'text-emerald-600' }}">{{ $line['amount'] < 0 ? '−' : '+' }}{{ number_format(abs($line['amount'])) }}</span>
            </div>
            @endforeach
        </div>
        @endif

        @if(!empty($lp['held_releases']))
        <div class="mt-3" data-held-lines>
            <div class="section-header"><span class="section-dot bg-slate-500"></span>
                <span class="section-title">{{ __('settlement.batch.modal_held') }}</span></div>
            @foreach($lp['held_releases'] as $line)
            <div class="mt-1 flex items-start gap-2 rounded px-1.5 py-1 text-xs">
                <span class="flex-1 text-gray-400">{{ $line['reason'] }}</span>
                <span class="font-mono {{ $line['amount'] < 0 ? 'text-rose-600' : 'text-emerald-600' }}">{{ $line['amount'] < 0 ? '−' : '+' }}{{ number_format(abs($line['amount'])) }}</span>
            </div>
            @endforeach
        </div>
        @endif

        <div class="mt-3">
            <div class="section-header"><span class="section-dot bg-indigo-500"></span>
                <span class="section-title">{{ __('settlement.batch.modal_adjust') }}</span></div>
            @foreach($leaverAdjustments as $i => $adj)
            <div wire:key="ladj-{{ $i }}" class="flex items-center gap-2 px-1.5 py-1 text-xs" @if($adj['kind'] === 'deposit') data-leaver-deposit-line @endif>
                <span class="badge {{ $adj['kind'] === 'incentive' ? 'badge-amber' : ($adj['kind'] === 'deposit' ? 'badge-purple' : 'badge-gray') }} text-[10px]">{{ $adj['kind'] === 'incentive' ? __('settlement.batch.adjust_kind_incentive') : ($adj['kind'] === 'deposit' ? __('settlement.batch.adjust_kind_deposit') : __('settlement.batch.adjust_kind_manual')) }}</span>
                <span class="flex-1 text-gray-400">{{ $adj['reason'] }}</span>
                <span class="font-mono {{ $adj['amount'] < 0 ? 'text-rose-600' : 'text-emerald-600' }}">{{ $adj['amount'] < 0 ? '−' : '+' }}{{ number_format(abs($adj['amount'])) }}</span>
                <button type="button" wire:click="removeLeaverAdjustment({{ $i }})" class="text-gray-400 hover:text-red-500">&times;</button>
            </div>
            @endforeach
            <div class="mt-1 flex flex-wrap items-center gap-1.5">
                <select wire:model="newLeaverAdjKind" class="input-base w-28 text-xs text-gray-800">
                    <option value="manual">{{ __('settlement.batch.adjust_kind_manual') }}</option>
                    <option value="incentive">{{ __('settlement.batch.adjust_kind_incentive') }}</option>
                </select>
                <input type="text" wire:model="newLeaverAdjAmount" data-money data-money-signed placeholder="{{ __('settlement.batch.adjust_amount') }}" class="input-base w-28 text-xs" />
                <input type="text" wire:model="newLeaverAdjReason" placeholder="{{ __('settlement.batch.adjust_reason') }}" class="input-base flex-1 text-xs" />
                <button type="button" wire:click="addLeaverAdjustment"
                        class="rounded bg-indigo-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-indigo-700">{{ __('settlement.batch.adjust_add') }}</button>
            </div>
            <p class="mt-1 text-[11px] text-amber-600">{{ __('settlement.batch.adjust_reason_visible') }}</p>
            {{-- 💰 예치금 — 보유액과 반환 줄이 다르면 알려 준다(지웠거나 줄였을 때). 막지는 않는다 — 일부 반환·회사 귀속이 실제로 있다. --}}
            @if($lp['deposit_held'] > 0 && $lp['deposit_return'] !== $lp['deposit_held'])
            <p class="mt-1 text-[11px] text-amber-700" data-leaver-deposit-warn>{{ __('settlement.batch.leaver_deposit_mismatch', ['held' => number_format($lp['deposit_held']), 'ret' => number_format($lp['deposit_return'])]) }}</p>
            @endif
        </div>

        <div class="mt-3 border-t border-gray-200 pt-2">
            <div class="flex items-center justify-between text-sm">
                <span class="font-semibold text-gray-700">{{ __('settlement.batch.modal_final') }}</span>
                <span class="font-mono text-base font-bold text-violet-700" data-leaver-final>₩{{ number_format($lp['final']) }}</span>
            </div>
            @if($lp['deposit_return'] > 0)
            <p class="mt-0.5 text-right text-[11px] text-gray-500">{{ __('settlement.batch.leaver_final_breakdown', ['pay' => number_format($lp['final'] - $lp['deposit_return']), 'dep' => number_format($lp['deposit_return'])]) }}</p>
            @endif
            <p class="mt-1 text-[11px] text-gray-400">{{ __('settlement.batch.leaver_modal_hint', ['name' => $lp['name']]) }}</p>
        </div>

        <div class="mt-3 flex items-center justify-end gap-2">
            <button type="button" wire:click="closeLeaverModal"
                    class="rounded border border-gray-300 px-3 py-1.5 text-xs text-gray-600 hover:bg-gray-50">{{ __('common.cancel') }}</button>
            <button type="button" wire:click="submitLeaverBatch" class="btn-primary text-xs">{{ __('settlement.batch.leaver_submit') }}</button>
        </div>
    </div>
</div>
@endif

{{-- ── 2차 정산 완료 일괄 확인 모달 (jin 2026-08-26) ──────────────────────
     닫힐 것과 건너뛸 것을 **사유까지** 보여준다. 카운터로 뭉뚱그리면 정작 손봐야 할
     차(미완납·환율누락)가 숫자에 묻힌다. --}}
@if($showCloseSecondaryModal)
@php $cp = $this->closeSecondaryPreview; @endphp
<div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-3" wire:key="close-secondary-modal">
    <div class="card max-h-[90vh] w-full max-w-2xl overflow-y-auto">
        <div class="flex items-center justify-between">
            <h3 class="text-sm font-bold text-gray-800" data-close-which="{{ $cp['which'] }}">{{ __($cp['which'] === 'waiting' ? 'settlement.batch.close_modal_title_waiting' : 'settlement.batch.close_modal_title', ['month' => $monthFilter]) }}</h3>
            <x-erp.modal-close wire:click="closeCloseSecondaryModal" />
        </div>

        <div class="mt-3 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-800">
            {{ __('settlement.batch.close_warning') }}
            @if($cp['which'] === 'waiting')
            <div class="mt-1 font-semibold">{{ __('settlement.batch.close_waiting_warning') }}</div>
            @endif
            @if($overrideOnly)
            <div class="mt-1">{{ __('settlement.batch.close_gate_only_note') }}</div>
            @endif
        </div>

        {{-- 닫을 것 --}}
        <div class="mt-3">
            <div class="section-header"><span class="section-dot bg-violet-500"></span>
                <span class="section-title">{{ __('settlement.batch.close_ready', ['count' => $cp['capped'] ? $cp['total'] : count($cp['ready'])]) }}</span></div>
            @if($cp['capped'])
            <div class="mt-1 px-1.5 text-[11px] text-gray-500" data-close-capped>{{ __('settlement.batch.close_capped', ['shown' => count($cp['ready']) + count($cp['skipped']), 'total' => $cp['total']]) }}</div>
            @endif
            {{-- 💸 마감하면 생길 이월 (2026-12-05) — 구: 실행해야만 보였다(12-03 사내직원 건당 재평가 −50,000 한 건). --}}
            @if(count($cp['ready']) > 0)
            <div class="mt-1 rounded-md bg-gray-50 px-2.5 py-1.5 text-[11px] text-gray-700" data-close-carry>
                @if($cp['carry']['count'] === 0)
                {{ __('settlement.batch.close_carry_none') }}
                @else
                {{ __('settlement.batch.close_carry_summary', ['count' => $cp['carry']['count'], 'plus' => number_format($cp['carry']['plus']), 'minus' => number_format(abs($cp['carry']['minus']))]) }}
                @endif
            </div>
            @endif
            @if(count($cp['ready']) === 0)
            <div class="mt-1 px-1.5 py-1 text-xs text-gray-500">{{ __('settlement.batch.close_ready_none') }}</div>
            @else
            <div class="mt-1 max-h-56 overflow-y-auto">
                <table class="w-full text-xs">
                    <tbody>
                    @foreach($cp['ready'] as $row)
                    <tr wire:key="cs-ready-{{ $row['id'] }}" class="border-b border-gray-100">
                        <td class="py-1 font-medium text-gray-800">{{ $row['plate'] }}
                            @if($row['override'])
                            <span class="badge badge-amber ml-1"
                                  title="{{ __('settlement.gate.preview_tooltip', ['unpaid' => $row['unpaid']]) }}">{{ __('settlement.gate.badge') }}</span>
                            @endif
                        </td>
                        <td class="py-1 text-gray-500">{{ $row['salesman'] }}</td>
                        <td class="py-1 text-right font-mono text-gray-700">&#8361;{{ number_format($row['payout']) }}</td>
                        <td class="whitespace-nowrap py-1 pl-2 text-right text-[11px]">
                            @if(($row['carry'] ?? 0) !== 0)
                            <span class="font-mono {{ $row['carry'] > 0 ? 'text-blue-700' : 'text-rose-600' }}">{{ __('settlement.batch.close_row_carry', ['amount' => ($row['carry'] > 0 ? '+' : '−').number_format(abs($row['carry']))]) }}</span>
                            @endif
                            @if(($row['per_unit_to'] ?? null) !== null)
                            <div class="text-gray-500">{{ __('settlement.batch.close_row_retier', ['from' => number_format($row['per_unit_from']), 'to' => number_format($row['per_unit_to'])]) }}</div>
                            @endif
                        </td>
                    </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @endif
        </div>

        {{-- 비용 대기 (jin 2026-10-06) — 일괄 대상이 아님을 숫자로 말한다. 0 이면 조용히. --}}
        @if(($cp['waiting'] ?? 0) > 0)
        <p class="mt-3 rounded-md border border-amber-200 bg-amber-50 px-2.5 py-2 text-[11px] text-amber-800" data-close-waiting>
            {{ __('settlement.batch.close_waiting', ['count' => $cp['waiting']]) }}
        </p>
        @endif

        {{-- 건너뛸 것 --}}
        @if(count($cp['skipped']) > 0)
        <div class="mt-3">
            <div class="section-header"><span class="section-dot bg-rose-500"></span>
                <span class="section-title">{{ __('settlement.batch.close_skipped', ['count' => count($cp['skipped'])]) }}</span></div>
            <div class="mt-1 max-h-56 overflow-y-auto">
                @foreach($cp['skipped'] as $row)
                <div wire:key="cs-skip-{{ $row['id'] }}" class="border-b border-gray-100 py-1 text-xs">
                    <div class="flex items-center justify-between">
                        <span class="font-medium text-gray-800">{{ $row['plate'] }}</span>
                        <span class="text-gray-500">{{ $row['salesman'] }}</span>
                    </div>
                    <div class="mt-0.5 text-rose-600">{{ $row['reason'] }}</div>
                </div>
                @endforeach
            </div>
        </div>
        @endif

        {{-- ⏳ 여러 묶음으로 나눠 닫는 동안 (2026-12-05) — 버튼을 잠그고 어디까지 왔는지 보여 준다. --}}
        @if($closeRun['active'])
        <div class="mt-4 rounded-md border border-violet-200 bg-violet-50 px-3 py-2 text-xs font-medium text-violet-800" data-close-running>
            {{ __('settlement.batch.close_running', ['done' => $closeRun['ok'] + $closeRun['skip'] + $closeRun['fail'], 'total' => $closeRun['total']]) }}
        </div>
        @else
        <div class="mt-4 flex justify-end gap-2">
            <button type="button" wire:click="closeCloseSecondaryModal"
                    class="rounded-md border border-gray-300 px-3 py-1.5 text-xs text-gray-600 hover:bg-gray-50">
                {{ __('settlement.batch.close_cancel') }}</button>
            <button type="button" wire:click="closeSecondaryMonth" wire:loading.attr="disabled" wire:target="closeSecondaryMonth" @disabled(count($cp['ready']) === 0)
                    class="rounded-md bg-violet-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-violet-700 disabled:opacity-40">
                {{ __('settlement.batch.close_apply', ['count' => $cp['capped'] ? $cp['total'] : count($cp['ready'])]) }}</button>
        </div>
        @endif
    </div>
</div>
@endif

{{-- ── 월정산 제출 확인 모달 (jin 2026-08-06) ─────────────────────────────── --}}
@if($showSubmitModal)
@php $pv = $this->submitPreview; $tt = $this->submitTotals; @endphp
<div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-3" wire:key="submit-modal">
    <div class="card max-h-[90vh] w-full max-w-2xl overflow-y-auto">
        <div class="flex items-center justify-between">
            <h3 class="text-sm font-bold text-gray-800">{{ __('settlement.batch.modal_title', ['month' => $monthFilter]) }}</h3>
            <x-erp.modal-close wire:click="closeSubmitModal" />
        </div>

        {{-- 대상 정산 --}}
        <div class="mt-3 flex items-center justify-between rounded-md bg-gray-50 px-3 py-2 text-xs">
            <span class="text-gray-600">{{ __('settlement.batch.modal_target', ['count' => $pv['count']]) }}</span>
            <span class="font-mono font-semibold text-gray-800">₩{{ number_format($pv['payout_sum']) }}</span>
        </div>

        {{-- 🪜 결재선 (월정산 v3) — 직급별 최고관리자. 직급이 아무도 없으면 이 절은 안 그려지고 종전 사다리로 돈다. --}}
        @php $lineOpts = \App\Models\SettlementPayoutBatch::approvalLineOptions(); @endphp
        @if(!empty($lineOpts))
        <div class="mt-3" data-approval-line>
            <div class="section-header"><span class="section-dot bg-sky-500"></span>
                <span class="section-title">{{ __('settlement.batch.line_title') }}</span></div>
            <div class="mt-1 grid gap-1.5 sm:grid-cols-3">
                @foreach($lineOpts as $title => $users)
                <div class="text-xs">
                    <label class="label-base">{{ $title }}</label>
                    <select wire:model="submitLine.{{ $title }}" class="input-base text-xs text-gray-800">
                        <option value="">{{ __('settlement.batch.line_none') }}</option>
                        @foreach($users as $u)
                        <option value="{{ $u->id }}">{{ $u->name }}@if(trim((string) $u->phone) === '') — {{ __('settlement.batch.line_no_phone') }}@endif</option>
                        @endforeach
                    </select>
                </div>
                @endforeach
            </div>
            <p class="mt-1 text-[11px] text-gray-400">{{ __('settlement.batch.line_hint') }}</p>
        </div>
        @endif

        {{-- 💴 급여 미입력 경고 — 모달로 경고만, 제출은 막지 않는다(jin 2026-10-08) --}}
        @if(!empty($pv['payroll_missing']))
        <div class="mt-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800" data-payroll-missing-warn>
            <div class="font-semibold">{{ __('settlement.batch.payroll_missing_title', ['count' => count($pv['payroll_missing'])]) }}</div>
            <div class="mt-0.5">{{ implode(' · ', $pv['payroll_missing']) }} — {{ __('settlement.batch.payroll_missing_hint', ['month' => $monthFilter]) }}</div>
        </div>
        @endif

        {{-- 매입취소 손실 차감 --}}
        @if(!empty($pv['losses']))
        <div class="mt-3">
            <div class="section-header"><span class="section-dot bg-rose-500"></span>
                <span class="section-title">{{ __('settlement.batch.modal_cancel_loss') }}</span></div>
            <div class="mt-1 space-y-1">
                @foreach($pv['losses'] as $loss)
                <label wire:key="loss-{{ $loss['salesman_id'] }}"
                       class="flex items-start gap-2 rounded px-1.5 py-1 text-xs {{ $loss['payable'] ? 'hover:bg-rose-50' : 'opacity-60' }}">
                    <input type="checkbox" wire:model.live="submitLossChecked" value="{{ $loss['salesman_id'] }}"
                           @disabled(! $loss['payable']) class="mt-0.5" />
                    <span class="flex-1">
                        <span class="font-medium text-gray-700">{{ $loss['name'] }}</span>
                        <span class="ml-1 text-gray-400">{{ implode(', ', $loss['plates']) }}</span>
                        @unless($loss['payable'])
                            <span class="ml-1 text-[10px] text-amber-600">{{ __('settlement.batch.modal_no_payout') }}</span>
                        @endunless
                    </span>
                    <span class="font-mono text-rose-600">−{{ number_format($loss['sum']) }}</span>
                </label>
                @endforeach
            </div>
        </div>
        @endif

        {{-- 💸 미청산 이월 자동 조정 (jin 2026-10-06) — 2차 마감 차액(환차+비용)이 담당자별 한 줄로 들어간다. 체크칸 없음(자동). --}}
        @if(!empty($pv['carryovers']))
        <div class="mt-3" data-carryover-lines>
            <div class="section-header"><span class="section-dot bg-violet-500"></span>
                <span class="section-title">{{ __('settlement.batch.modal_carryover') }}</span></div>
            <div class="mt-1 space-y-1">
                @foreach($pv['carryovers'] as $line)
                <div wire:key="carry-{{ $line['salesman_id'] }}" class="flex items-start gap-2 rounded px-1.5 py-1 text-xs">
                    <span class="flex-1">
                        <span class="font-medium text-gray-700">{{ $line['name'] }}</span>
                        <span class="ml-1 text-gray-400">{{ $line['reason'] }}</span>
                    </span>
                    <span class="font-mono {{ $line['amount'] < 0 ? 'text-rose-600' : 'text-emerald-600' }}">{{ $line['amount'] < 0 ? '−' : '+' }}{{ number_format(abs($line['amount'])) }}</span>
                </div>
                @endforeach
            </div>
            <p class="mt-1 text-[11px] text-gray-400">{{ __('settlement.batch.modal_carryover_hint') }}</p>
        </div>
        @endif

        {{-- ⏸ 앞 달 지급보류분 (jin 2026-11-06) — 사내직원관리에서 「월정산 추가」한 사람의 보류금(+/−)이 한 줄로. 자동. --}}
        @if(!empty($pv['held_releases']))
        <div class="mt-3" data-held-lines>
            <div class="section-header"><span class="section-dot bg-slate-500"></span>
                <span class="section-title">{{ __('settlement.batch.modal_held') }}</span></div>
            <div class="mt-1 space-y-1">
                @foreach($pv['held_releases'] as $line)
                <div wire:key="held-{{ $line['salesman_id'] }}" class="flex items-start gap-2 rounded px-1.5 py-1 text-xs">
                    <span class="flex-1">
                        <span class="font-medium text-gray-700">{{ $line['name'] }}</span>
                        <span class="ml-1 text-gray-400">{{ $line['reason'] }}</span>
                    </span>
                    <span class="font-mono {{ $line['amount'] < 0 ? 'text-rose-600' : 'text-emerald-600' }}">{{ $line['amount'] < 0 ? '−' : '+' }}{{ number_format(abs($line['amount'])) }}</span>
                </div>
                @endforeach
            </div>
            <p class="mt-1 text-[11px] text-gray-400">{{ __('settlement.batch.modal_held_hint') }}</p>
        </div>
        @endif

        {{-- 수동 조정 --}}
        <div class="mt-3">
            <div class="section-header"><span class="section-dot bg-indigo-500"></span>
                <span class="section-title">{{ __('settlement.batch.modal_adjust') }}</span></div>
            @foreach($submitAdjustments as $i => $adj)
            <div wire:key="adj-{{ $i }}" class="flex items-center gap-2 px-1.5 py-1 text-xs">
                <span class="font-medium text-gray-700">{{ $this->salesmen->firstWhere('id', $adj['salesman_id'])?->name }}</span>
                <span class="badge {{ ($adj['kind'] ?? 'manual') === 'incentive' ? 'badge-amber' : 'badge-gray' }} text-[10px]">{{ ($adj['kind'] ?? 'manual') === 'incentive' ? __('settlement.batch.adjust_kind_incentive') : __('settlement.batch.adjust_kind_manual') }}</span>
                <span class="flex-1 text-gray-400">{{ $adj['reason'] }}</span>
                <span class="font-mono {{ $adj['amount'] < 0 ? 'text-rose-600' : 'text-emerald-600' }}">
                    {{ $adj['amount'] < 0 ? '−' : '+' }}{{ number_format(abs($adj['amount'])) }}</span>
                <button type="button" wire:click="removeSubmitAdjustment({{ $i }})" class="text-gray-400 hover:text-red-500">&times;</button>
            </div>
            @endforeach
            <div class="mt-1 flex flex-wrap items-center gap-1.5">
                <select wire:model="newAdjSalesmanId" class="input-base w-32 text-xs">
                    <option value="">{{ __('settlement.batch.adjust_salesman') }}</option>
                    @foreach($this->salesmen as $sm)
                        <option value="{{ $sm->id }}">{{ $sm->name }}</option>
                    @endforeach
                </select>
                <select wire:model="newAdjKind" class="input-base w-28 text-xs text-gray-800" data-adj-kind>
                    <option value="manual">{{ __('settlement.batch.adjust_kind_manual') }}</option>
                    <option value="incentive">{{ __('settlement.batch.adjust_kind_incentive') }}</option>
                </select>
                <input type="text" wire:model="newAdjAmount" data-money data-money-signed placeholder="{{ __('settlement.batch.adjust_amount') }}" class="input-base w-28 text-xs" />
                <input type="text" wire:model="newAdjReason" placeholder="{{ __('settlement.batch.adjust_reason') }}" class="input-base flex-1 text-xs" />
                <button type="button" wire:click="addSubmitAdjustment"
                        class="rounded bg-indigo-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-indigo-700">{{ __('settlement.batch.adjust_add') }}</button>
            </div>
            {{-- 사유가 밖으로 나간다는 것을 쓰는 자리에서 알린다 (2026-08-31 board 월정산 미러).
                 위험한 건 API 가 아니라 「쓰는 사람이 외부 노출을 모르는 것」이다 — SKILLS §8 #60. --}}
            <p class="mt-1 text-[11px] text-amber-600">{{ __('settlement.batch.adjust_reason_visible') }}</p>
        </div>

        {{-- 최종 총액 --}}
        <div class="mt-3 border-t border-gray-200 pt-2">
            <div class="flex items-center justify-between text-sm">
                <span class="font-semibold text-gray-700">{{ __('settlement.batch.modal_final') }}</span>
                <span class="font-mono text-base font-bold text-violet-700">₩{{ number_format($tt['final']) }}</span>
            </div>
            <p class="mt-1 text-[11px] text-gray-400">{{ __('settlement.batch.modal_hint') }}</p>
        </div>

        <div class="mt-3 flex items-center justify-end gap-2">
            <button type="button" wire:click="closeSubmitModal"
                    class="rounded border border-gray-300 px-3 py-1.5 text-xs text-gray-600 hover:bg-gray-50">{{ __('common.cancel') }}</button>
            <button type="button" wire:click="submitPayoutBatch" class="btn-primary text-xs">{{ __('settlement.batch.submit') }}</button>
        </div>
    </div>
</div>
@endif

{{-- 2026-05-20 #2 피드백 — 영업담당자별 합계 카드 (인원별 솔팅 + 합계). --}}
{{-- 클릭 시 해당 담당자 필터 토글. statusFilter / dateFrom/To 와 동일 컨텍스트. --}}
{{-- 🚨 **기본 접힘**이고 접혀 있으면 `$this->salesmanSummaries` 를 안 부른다 —
     그 계산이 전 정산을 순회해서 3,815건이면 7.9초다(그리고 wire:poll.30s 가 반복한다). --}}
<div class="mt-3">
    <button type="button" wire:click="toggleSummaries"
            class="mb-2 flex items-center gap-2 text-xs text-gray-500 hover:text-violet-700">
        <span class="inline-block transition-transform {{ $showSummaries ? 'rotate-90' : '' }}">▸</span>
        <span>{{ __('settlement.summary_title') }}</span>
        {{-- 🧭 범위를 제목에 적는다 — 월 기본값이 생긴 뒤로 「이게 전 기간 합계」라는 오해가 가능해졌다. --}}
        <span class="pill-count">{{ $monthFilter !== '' ? $monthFilter : __('settlement.summary_scope_all') }}</span>
        <span class="text-gray-400">{{ $showSummaries ? __('settlement.summary_hint') : __('settlement.summary_collapsed_hint') }}</span>
    </button>

    @if($showSummaries)
        @php $isKaraba = \App\Models\Setting::isKaraba(); @endphp
        @if(!empty($this->salesmanSummaries))
        {{-- 폰은 1열(11-12 모바일 점검 B1 — 2열이면 이름이 14px 로 눌려 「[H…」) · sm 이상 종전 --}}
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-4">
            @foreach($this->salesmanSummaries as $summary)
            {{-- 접힌 카드 = 이름 + 실지급액. 자세히는 개별 펼치기(값은 이미 계산돼 있어 Alpine 으로 충분). --}}
            @php $focused = $focusSalesmanId > 0 && (int) $summary['salesman_id'] === $focusSalesmanId; @endphp
            <div x-data="{ open: {{ $focused ? 'true' : 'false' }} }" id="salesman-summary-{{ $summary['salesman_id'] }}" data-summary-card="{{ $summary['salesman_id'] }}"
                 @if($focused) x-init="$nextTick(() => $el.scrollIntoView({ block: 'center' }))" @endif
                 class="card {{ $salesmanFilter == $summary['salesman_id'] || $focused ? 'border-violet-400 bg-violet-50/40' : '' }}">
                <div class="flex items-center gap-2">
                    <button type="button" wire:click="setSalesmanFilter({{ $summary['salesman_id'] ?? 0 }})"
                            class="min-w-0 flex-1 truncate text-left text-xs font-medium text-gray-700 hover:text-violet-700">
                        {{ $summary['salesman_name'] }}
                    </button>
                    {{-- 월정산 v3 — 사내직원은 접힌 줄에도 이익배수(jin 2026-10-09 「몇배를 벌어왔는지」). 🔀 10-12 = 인센티브 전 회사이익 ÷ (급여+정산금), 카드와 같은 식 --}}
                    @php $v3r = $summary['v3']['profit_multiple'] ?? null; @endphp
                    @if(($summary['v3']['type'] ?? '') === 'employee' && $v3r !== null)
                    <span class="shrink-0 font-mono text-[11px] {{ $v3r < 0 ? 'text-red-600' : 'text-emerald-600' }}" title="{{ __('payout_card.profit_multiple') }}" data-summary-ratio>{{ $v3r < 0 ? '−' : '+' }}{{ number_format(abs($v3r), 1) }}{{ __('payout_card.times') }}</span>
                    @elseif(($summary['v3']['type'] ?? '') === 'freelance')
                    <span class="shrink-0 text-[10px] text-gray-400" title="{{ __('payout_card.freelance_note') }}">{{ __('salesman.type.freelance') }}</span>
                    @endif
                    <span class="shrink-0 font-mono text-xs font-semibold text-violet-700">{{ number_format($summary['actual_payout_sum']) }}</span>
                    <button type="button" @click="open = !open"
                            class="shrink-0 px-2 py-1 -my-1 text-[11px] text-gray-400 hover:text-violet-700 sm:px-0 sm:py-0 sm:my-0"
                            :aria-expanded="open" aria-label="{{ __('settlement.summary_detail_toggle') }}">
                        <span x-text="open ? '−' : '+'">+</span>
                    </button>
                </div>
                <div x-show="open" x-cloak class="mt-2 space-y-1 text-[11px]">
                    <div class="flex items-center justify-between text-gray-500">
                        <span>{{ __('settlement.summary_count_label') }}</span>
                        <span class="pill-count">{{ __('settlement.summary_count', ['count' => $summary['count']]) }}</span>
                    </div>
                    <div class="flex items-center justify-between text-gray-500">
                        <span>{{ $isKaraba ? __('settlement.label_operating_profit') : __('settlement.summary_total_margin') }}</span>
                        <span class="font-mono text-gray-700">{{ number_format($summary['total_margin_sum']) }}</span>
                    </div>
                    <div class="flex items-center justify-between text-gray-500">
                        <span>{{ __('settlement.summary_settlement_amount') }}</span>
                        <span class="font-mono text-gray-700">{{ number_format($summary['settlement_amount_sum']) }}</span>
                    </div>
                    {{-- 내수가 섞인 담당자만 갈라서 보여준다 (jin 2026-09-08).
                         ⚠️ 아래 합계에 **이미 포함**된 값이다 — 더하지 말 것. --}}
                    @if(($summary['domestic_count'] ?? 0) > 0)
                    <div class="flex items-center justify-between text-gray-500">
                        <span class="pl-2">{{ __('settlement.summary_export_payout') }}</span>
                        <span class="font-mono text-gray-700">{{ number_format($summary['export_payout_sum']) }}</span>
                    </div>
                    <div class="flex items-center justify-between text-teal-700">
                        <span class="pl-2">{{ __('settlement.summary_domestic_payout', ['count' => $summary['domestic_count']]) }}</span>
                        <span class="font-mono">{{ number_format($summary['domestic_payout_sum']) }}</span>
                    </div>
                    @endif
                    <div class="flex items-center justify-between border-t border-gray-100 pt-1">
                        <span class="text-violet-700">{{ __('settlement.summary_actual_payout') }}</span>
                        <span class="font-mono font-semibold text-violet-700">{{ number_format($summary['actual_payout_sum']) }}</span>
                    </div>
                    {{-- 🧾 월정산 v3 사람 카드(미리보기, jin 2026-10-08 「정산관리 담당자별 합계 카드에 계산 단계」) --}}
                    @if(!empty($summary['v3']))
                    <div class="mt-2" data-v3-preview><x-payout.person-card :person="$summary['v3']" mode="preview" :open="$focused" /></div>
                    @endif
                    @if(($summary['unconsumed_carryover'] ?? 0) != 0)
                    <div class="flex items-center justify-between border-t border-gray-100 pt-1">
                        <span class="{{ $summary['unconsumed_carryover'] > 0 ? 'text-emerald-600' : 'text-red-500' }}">{{ __('settlement.summary_carryover') }}</span>
                        <span class="font-mono font-semibold {{ $summary['unconsumed_carryover'] > 0 ? 'text-emerald-600' : 'text-red-500' }}">{{ $summary['unconsumed_carryover'] > 0 ? '+' : '−' }}{{ number_format(abs($summary['unconsumed_carryover'])) }}</span>
                    </div>
                    @endif
                    {{-- 💱 2차 대기 이월 예상 (jin 2026-10-06) — 마감 전 차액 합. 마감하면 위 「미청산 이월」로 넘어간다. --}}
                    @if(($summary['pending_carry_preview'] ?? 0) != 0)
                    <div class="flex items-center justify-between border-t border-gray-100 pt-1" data-pending-carry>
                        <span class="text-gray-500">{{ __('settlement.summary_pending_carry') }}</span>
                        <span class="font-mono {{ $summary['pending_carry_preview'] > 0 ? 'text-emerald-600' : 'text-red-500' }}">{{ $summary['pending_carry_preview'] > 0 ? '+' : '−' }}{{ number_format(abs($summary['pending_carry_preview'])) }}</span>
                    </div>
                    @endif
                    {{-- 미반영 매입취소 손실 (jin 2026-08-06) — 표시 전용. 실제 차감은 「월정산 지급」 조정에서. --}}
                    @if(($summary['cancel_loss'] ?? 0) > 0)
                    <div class="flex items-center justify-between border-t border-gray-100 pt-1"
                         title="{{ __('settlement.summary_cancel_loss_hint', ['plates' => implode(', ', $summary['cancel_loss_plates'] ?? [])]) }}">
                        <span class="text-rose-600">{{ __('settlement.summary_cancel_loss') }}</span>
                        <span class="font-mono font-semibold text-rose-600">−{{ number_format($summary['cancel_loss']) }}</span>
                    </div>
                    @endif
                </div>
            </div>
            @endforeach
        </div>
        @endif
    @endif
</div>

{{-- 테이블 (데스크탑) --}}
<div class="hidden sm:block overflow-x-auto">
    <table class="w-full text-sm">
        <thead>
            <tr class="border-b border-gray-200 text-left text-xs text-gray-500">
                <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('vehicle_no', __('settlement.col.vehicle_no')) }}</th>
                <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('salesman', __('settlement.col.salesman')) }}</th>
                <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('progress', __('settlement.col.progress')) }}</th>
                {{-- 2026-05-20 #2 피드백 — 입금률 게이지 (거래완료 미완납 시 정산 진행 차단 정보) --}}
                <th class="pb-2 pr-4 font-medium" style="min-width: 110px;">{{ $this->sortTh('paid_ratio', __('settlement.col.paid_ratio')) }}</th>
                <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('type', __('settlement.col.type')) }}</th>
                {{-- 매입가 — 사내직원 차등 tier 트리거(≥1억→총마진×25%). 방식↔총마진 사이 기준값. --}}
                <th class="pb-2 pr-4 font-medium text-right">{{ $this->sortTh('purchase_price', __('settlement.col.purchase_price'), 'right') }}</th>
                <th class="pb-2 pr-4 font-medium text-right">{{ $this->sortTh('total_margin', \App\Models\Setting::isKaraba() ? __('settlement.label_operating_profit') : __('settlement.col.total_margin'), 'right') }}</th>
                {{-- 📊 마진율 (jin 2026-09-18) — 총마진 ÷ 판매금원화. 내수는 「—」. --}}
                <th class="pb-2 pr-4 font-medium text-right">{{ $this->sortTh('margin_rate', __('settlement.col.margin_rate'), 'right') }}</th>
                <th class="pb-2 pr-4 font-medium text-right">{{ $this->sortTh('settlement_amount', __('settlement.col.settlement_amount'), 'right') }}</th>
                <th class="pb-2 pr-4 font-medium text-right">{{ $this->sortTh('actual_payout', __('settlement.col.actual_payout'), 'right') }}</th>
                {{-- 회의확장씬 #6+7 보강 (2026-05-23) — 환차익 컬럼 (closed 정산만 stored value 표시). --}}
                <th class="pb-2 pr-4 font-medium text-right">{{ $this->sortTh('exchange_diff', __('settlement.col.exchange_diff'), 'right') }}</th>
                {{-- 2026-10-06 jin 「상태 하나로 전부 나열되어 있으니 보기 어렵다」 — 상태(1차) / 2차 정산(뱃지+이월) / 작업(버튼) 세 칸. --}}
                <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('status', __('settlement.col.status')) }}</th>
                <th class="pb-2 pr-4 font-medium" data-th-secondary>{{ $this->sortTh('secondary', __('settlement.col.secondary')) }}</th>
                <th class="pb-2 font-medium text-right" data-th-actions>{{ __('settlement.col.actions') }}</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-100">
            @forelse($this->settlements as $s)
            @php
                $statusBadge = match($s->settlement_status) {
                    'pending'     => 'badge-blue',
                    'calculating' => 'badge-amber',
                    'confirmed'   => 'badge-green',
                    'paid'        => 'badge-gray',
                    default       => 'badge-gray',
                };
                $statusLabel = __('settlement.status.'.$s->settlement_status);
                // 회의확장씬 #8 (2026-05-22) — 2차 정산 status 보강 라벨.
                // 2026-10-06 jin — 2차 대기를 「2차 가능」(지급 뒤 비용 기입됨, secondary_ready_at) / 「비용 대기」로 가른다.
                $secondaryKey = match(true) {
                    $s->secondary_status === 'pending' && $s->secondary_ready_at !== null => 'ready',
                    $s->secondary_status === 'pending' => 'waiting',
                    $s->secondary_status === 'closed' => 'closed',
                    default => null,
                };
                $secondaryLabel = $secondaryKey ? __('settlement.secondary.'.$secondaryKey) : null;
                $secondaryBadge = match($secondaryKey) {
                    'ready'   => 'badge-green',
                    'waiting' => 'badge-amber',
                    'closed'  => 'badge-gray',
                    default   => null,
                };
                $canCloseSecondary = $s->secondary_status === 'pending'
                    && (bool) auth()->user()?->canCorrectSecondaryCosts();
                // 안건 1 v4 (2026-05-21) — 색 매핑: 선적=amber, 통관=green. v3 호환 키 동시 보유
                $progressBadge = match(true) {
                    in_array($s->vehicle?->progress_status, ['매입중','매입완료','말소완료']) => 'badge-blue',
                    in_array($s->vehicle?->progress_status, ['판매중','판매완료'])            => 'badge-purple',
                    in_array($s->vehicle?->progress_status, ['선적중','선적완료'])            => 'badge-amber',
                    in_array($s->vehicle?->progress_status, ['통관중','통관완료'])             => 'badge-green',
                    in_array($s->vehicle?->progress_status, ['수출통관중','수출통관완료'])    => 'badge-amber',
                    $s->vehicle?->progress_status === '거래완료'                              => 'badge-gray',
                    default => 'badge-gray',
                };
            @endphp
            <tr class="cursor-pointer hover:bg-gray-50" wire:click="openEdit({{ $s->id }})">
                {{-- 내수는 정산 공식이 달라 한눈에 갈려야 한다 — 행에 박제된 값을 읽는다(바이어가 아니라). --}}
                <td class="py-3 pr-4 font-medium text-gray-800">{{ $s->vehicle?->vehicle_number ?? '-' }}@if($s->is_domestic)<span class="ml-1 whitespace-nowrap rounded-full bg-teal-100 px-1.5 py-0.5 text-[10px] font-bold text-teal-700" title="{{ __('settlement.domestic_hint') }}">{{ __('vehicle.domestic.badge') }}</span>@endif</td>
                <td class="py-3 pr-4 text-gray-500">{{ $s->salesman?->name ?? '-' }}</td>
                <td class="py-3 pr-4">
                    @if($s->vehicle)
                    <span class="badge {{ $progressBadge }}">{{ __('domain.progress.'.$s->vehicle->progress_status) }}</span>
                    @else
                    <span class="text-gray-300">-</span>
                    @endif
                </td>
                {{-- 2026-05-20 #2 피드백 — 입금률 게이지 (vehicle.unpaid_ratio 기반, SKILLS §13 단일 출처) --}}
                <td class="py-3 pr-4">
                    @php
                        $ratio = $s->vehicle?->unpaid_ratio;
                        $unpaidAmount = $s->vehicle?->sale_unpaid_amount ?? 0;
                    @endphp
                    @if($ratio === null)
                        <span class="text-[10px] text-gray-400">{{ __('settlement.paid_ratio_no_rate') }}</span>
                    @elseif($ratio <= 0)
                        <div class="flex items-center gap-1">
                            <div class="h-2 w-full rounded-full bg-green-100 overflow-hidden">
                                <div class="h-full bg-green-500" style="width: 100%;"></div>
                            </div>
                            <span class="text-[10px] font-medium text-green-700">{{ __('settlement.paid_ratio_full') }}</span>
                        </div>
                    @else
                        @php $paidPct = max(0, min(100, (1 - $ratio) * 100)); @endphp
                        <div class="flex items-center gap-1">
                            <div class="h-2 w-full rounded-full bg-amber-100 overflow-hidden">
                                <div class="h-full bg-amber-500" style="width: {{ $paidPct }}%;"></div>
                            </div>
                            <span class="text-[10px] font-medium text-amber-700">{{ number_format($paidPct, 0) }}%</span>
                        </div>
                        <div class="mt-0.5 text-[10px] text-amber-700">{{ __('settlement.paid_ratio_receivable', ['amount' => number_format($unpaidAmount)]) }}</div>
                    @endif
                </td>
                <td class="py-3 pr-4 text-gray-600">
                    @if($s->settlement_type === 'ratio')
                        {{-- 자동 건이면 settlement_ratio 가 NULL 이라 0.0% 로 찍혔다 — 실제 적용 비율(jin 2026-11-03) --}}
                        @if($s->isBuyerRatio()){{ __('payout_batch.type_buyer_ratio', ['split' => \App\Models\Buyer::SETTLEMENT_RATIO_OPTIONS[(int) $s->settlement_ratio] ?? '']) }} · @endif{{ __('settlement.ratio_unit', ['ratio' => number_format($s->applied_ratio, 1)]) }}
                    @else
                        {{-- 자동 건이면 per_unit_amount 가 NULL 이라 ₩0 으로 찍혔다 — 실제 적용 건당액(승계·tier 반영)을 보인다 (jin 2026-10-30) --}}
                        {{ __('settlement.per_unit_unit', ['amount' => number_format($s->effective_per_unit_amount)]) }}@if($s->per_unit_tier_rate !== null) <span class="text-[11px] text-gray-500">{{ __('settlement.per_unit_tier_rate', ['rate' => $s->per_unit_tier_rate]) }}</span>@endif
                    @endif
                </td>
                {{-- 매입가 — tier 기준값(₩1억 이상이면 총마진×25%). 1억↑은 강조. --}}
                <td class="py-3 pr-4 text-right {{ ($s->vehicle?->purchase_price ?? 0) >= 100000000 ? 'font-semibold text-primary-text' : 'text-gray-500' }}">
                    ₩{{ number_format($s->vehicle?->purchase_price ?? 0) }}
                </td>
                <td class="py-3 pr-4 text-right {{ $s->display_margin < 0 ? 'text-red-500' : 'text-gray-700' }}">
                    ₩{{ number_format($s->display_margin) }}
                </td>
                <td class="py-3 pr-4 text-right text-xs text-gray-500 tabular-nums"
                    title="{{ __('settlement.margin_rate_title') }}">{{ \App\Models\Settlement::formatMarginRate($s->margin_rate) }}</td>
                <td class="py-3 pr-4 text-right text-gray-700">
                    ₩{{ number_format($s->settlement_amount) }}
                    {{-- 왜 이 금액인지 — 승계 바이어면 건당 5만 고정이라, 표시 없으면 재무가 이유를 못 찾는다 (jin 2026-08-04) --}}
                    @if($s->settlement_type === 'per_unit' && $s->isInheritedBuyerDeal())
                        <span class="badge badge-amber ml-1">{{ __('settlement.inherited_buyer') }}</span>
                    @endif
                </td>
                <td class="py-3 pr-4 text-right font-semibold {{ $s->actual_payout < 0 ? 'text-red-600' : 'text-gray-800' }}">
                    ₩{{ number_format($s->actual_payout) }}
                </td>
                {{-- 💱 환차 — **1차 정산부터 보인다** (jin 2026-09-18).
                     환차는 판매금원화의 환율(정산환율)을 타고 1차부터 금액에 이미 녹아 있는데,
                     `exchange_difference_krw` **컴럼**은 2차 마감 때만 쓰여 여기가 빈칸이었다.
                     🔑 값은 `Settlement::display_exchange_difference` 단일 출처 — 엑셀도 같은 걸 쓴다.
                     🔀 2026-10-01 (jin B안) 미완납도 **받은 몫의 환차**를 보여주고 「부분」 표식을 붙인다.
                     「—」는 KRW · 판매환율 없음 · 아직 받은 돈 0 뿐이다. --}}
                <td class="py-3 pr-4 text-right text-xs">
                    @php $diff = $s->display_exchange_difference; @endphp
                    @if($s->vehicle?->currency === 'KRW')
                        <span class="text-gray-300" title="{{ __('settlement.exchange_krw_vehicle_title') }}">—</span>
                    @elseif($diff === null)
                        <span class="text-gray-300" title="{{ __('settlement.exchange_needs_receipt') }}">—</span>
                    @else
                        @php $preview = $s->isExchangeDifferencePreview(); $partial = $s->isExchangeDifferencePartial(); @endphp
                        {{-- 💱 환차 제외 정산(2026-11-17)은 「1차에 이미 반영」이 틀린 말이 된다 — 그 정산엔 회사 몫이라고 적는다 --}}
                        <span title="{{ $s->fxExcluded() ? __('settlement.fx_excluded_hint') : ($partial ? __('settlement.exchange_partial_title') : ($preview ? __('settlement.exchange_preview_title') : ($diff > 0 ? __('settlement.exchange_profit_title') : ($diff < 0 ? __('settlement.exchange_loss_title') : __('settlement.exchange_same_title'))))) }}">
                            @if($diff > 0)
                            <span class="font-semibold text-emerald-600">+₩{{ number_format($diff) }}</span>
                            @elseif($diff < 0)
                            <span class="font-semibold text-red-600">-₩{{ number_format(abs($diff)) }}</span>
                            @else
                            <span class="text-gray-400">₩0</span>
                            @endif
                            @if($partial)<span class="ml-0.5 text-[10px] font-normal text-amber-600">{{ __('settlement.exchange_partial_mark') }}</span>
                            @elseif($preview)<span class="ml-0.5 text-[10px] font-normal text-gray-400">{{ __('settlement.exchange_preview_mark') }}</span>@endif
                        </span>
                    @endif
                </td>
                <td class="py-3 pr-4">
                    <span class="badge {{ $statusBadge }}">{{ $statusLabel }}</span>
                    {{-- 🚪 지급 대상 아닌 담당자 (jin 2026-09-16) — 자매 회사 계정 등.
                         표시가 없으면 「확정했는데 왜 지급이 안 되지」가 된다(§8 #60). --}}
                    @if($s->isPayoutExcludedBySalesman())
                    <span class="badge badge-gray ml-1"
                          title="{{ __('settlement.payout_excluded.tooltip', ['name' => $s->salesman?->name ?? '-']) }}">{{ __('settlement.payout_excluded.badge') }}</span>
                    @endif
                    {{-- 지급 게이트 (jin 2026-07-08) — 미수 있어 월정산·지급에서 제외되는 확정 정산 표시 --}}
                    @if($s->isPayoutHeldByUnpaid())
                    <span class="badge badge-red ml-1" title="{{ __('settlement.held.tooltip', ['amount' => number_format($s->vehicle?->sale_unpaid_amount ?? 0)]) }}">{{ __('settlement.held.badge') }}</span>
                    @endif
                    {{-- 📅 보류가 풀려 마감된 달에서 옮겨진 정산 (jin 2026-11-20) --}}
                    @if($s->reanchored_from)<span class="badge badge-blue ml-1" data-reanchored title="{{ __('settlement.reanchored.tooltip', ['from' => $s->reanchored_from->format('n'), 'to' => $s->attributed_month?->format('n')]) }}">{{ __('settlement.reanchored.badge', ['from' => $s->reanchored_from->format('n')]) }}</span>@endif
                    {{-- 🚪 게이트 예외 (jin 2026-09-12) — 미수가 남아 있는데 사유를 달고 통과시킨 건.
                         ⚠️ 표시가 없으면 매달 「왜 이건 지급됐지」가 된다(§8 #60). --}}
                    @if($s->hasGateOverride())
                    <span class="badge badge-amber ml-1"
                          title="{{ __('settlement.gate.badge_tooltip', [
                              'reason' => $s->gate_override_reason,
                              'then' => number_format((float) ($s->gate_override_unpaid_amount ?? 0), 2),
                              'now' => number_format((float) ($s->vehicle?->sale_unpaid_amount ?? 0), 2),
                              'at' => $s->gate_override_at?->format('Y-m-d'),
                          ]) }}">{{ __('settlement.gate.badge') }}</span>
                    @endif
                    {{-- 큐 14-4-2 — 지급 승인 요청 상태 인라인 표시 --}}
                    @php $pa = $s->latestPayApproval; @endphp
                    @if($pa && $pa->status === 'pending')
                    <span class="badge badge-amber ml-1" title="{{ __('settlement.approval_pending_title') }}">{{ __('settlement.approval_pending') }}</span>
                    @elseif($pa && $pa->status === 'rejected')
                    <span class="badge badge-red ml-1" title="{{ __('settlement.approval_rejected_title', ['name' => $pa->approver?->name ?? '?', 'reason' => $pa->decision_note ?? __('settlement.approval_no_reason')]) }}">
                        {{ __('settlement.approval_rejected') }}
                    </span>
                    @endif
                </td>
                {{-- 2차 정산 칸 (jin 2026-10-06) — 2차 가능 / 비용 대기 / 최종 마무리 뱃지 + 이월 미리보기. 1차 상태와 섞지 않는다. --}}
                <td class="py-3 pr-4 whitespace-nowrap" data-secondary-cell>
                    @if($secondaryLabel)
                    <span class="badge {{ $secondaryBadge }}" title="{{ __('settlement.col.secondary') }}">{{ $secondaryLabel }}</span>
                    {{-- 💱 2차 차액(이월) 미리보기 — 1차 지급액 대비 지금 얼마나 벌어졌나. 0 이면 조용히. 상세는 드로어. --}}
                    @php $rowBd = $s->secondaryBreakdown(); @endphp
                    @if($rowBd !== null && $rowBd['total'] !== 0)
                    <span class="ml-1 text-[10px] tabular-nums {{ $rowBd['total'] > 0 ? 'text-emerald-600' : 'text-red-500' }}"
                          title="{{ $rowBd['frozen'] ? __('settlement.breakdown.title_closed') : __('settlement.breakdown.title_pending') }}" data-row-carry>
                        {{ __('settlement.breakdown.row_label') }} {{ $rowBd['total'] > 0 ? '+' : '−' }}{{ number_format(abs($rowBd['total'])) }}
                    </span>
                    @endif
                    @else
                    <span class="text-gray-300">—</span>
                    @endif
                </td>
                <td class="py-3 text-right">
                    <div class="flex justify-end gap-2">
                        {{-- jin 2026-07-09 — 행 인라인 확정 (pending/calculating → confirmed). 편집모달 안 열고 바로. --}}
                        @if(in_array($s->settlement_status, ['pending', 'calculating'], true) && auth()->user()->canConfirmFinance())
                        <button wire:click.stop="confirmSettlement({{ $s->id }})"
                                wire:confirm="{{ __('settlement.confirm_confirm') }}"
                                class="text-xs font-medium text-emerald-600 hover:text-emerald-800">{{ __('settlement.btn_confirm') }}</button>
                        @endif
                        {{-- Phase 2 (2026-07-07) — 개별 지급 승인요청 은퇴. [관리]/업무관리자가 '월정산 제출'로 진행.
                             (레거시 requestPayApproval 메서드/executeSettlementPay 는 기존 pending 처리용 존치, 대표만 실행) --}}
                        {{-- 회의확장씬 #8 (2026-05-22) — 2차 정산 완료 액션 ([재무]/[관리]/admin) --}}
                        @if($canCloseSecondary)
                        <button wire:click.stop="closeSecondarySettlement({{ $s->id }})"
                                wire:confirm="{{ __('settlement.confirm_close_secondary') }}"
                                class="text-xs text-violet-600 hover:text-violet-800">{{ __('settlement.btn_close_secondary') }}</button>
                        @endif
                        {{-- 정산 락 개편 (jin 2026-07-24) — 마감된 정산 회계 재조정(잠금 해제 → 차량 편집) --}}
                        @if($s->secondary_status === 'closed' && $s->vehicle && auth()->user()->canUnlockLedger($s->vehicle))
                        <button wire:click.stop="openReadjustModal({{ $s->id }})"
                                class="text-xs text-amber-600 hover:text-amber-800"
                                title="{{ __('settlement.readjust.title') }}">🔓 {{ __('settlement.btn_readjust') }}</button>
                        @endif
                        {{-- 🚪 게이트 예외 (jin 2026-09-12) — 지급보류 행에서 바로 거는 **부 통로**.
                             주 통로는 헤더의 [예외 대상]이다(정산 행이 아예 없는 쪽이 실측상 전부). --}}
                        @if($s->isPayoutHeldByUnpaid() && auth()->user()->canConfirmFinance())
                        <button wire:click.stop="startGateOverrideForSettlement({{ $s->id }})"
                                class="text-xs font-medium text-amber-600 hover:text-amber-800">{{ __('settlement.gate.apply_btn') }}</button>
                        @elseif($s->hasGateOverride() && auth()->user()->canConfirmFinance())
                        <button wire:click.stop="releaseGateOverride({{ $s->id }})"
                                wire:confirm="{{ __('settlement.gate.confirm_release') }}"
                                class="text-xs text-gray-400 hover:text-gray-600">{{ __('settlement.gate.release_btn') }}</button>
                        @endif
                        <button wire:click.stop="delete({{ $s->id }})"
                                wire:confirm="{{ __('settlement.confirm_delete') }}"
                                class="text-xs text-red-400 hover:text-red-600">{{ __('common.delete') }}</button>
                    </div>
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="14" class="py-12 text-center text-sm text-gray-400">{{ __('settlement.empty') }}</td>
            </tr>
            @endforelse
        </tbody>
    </table>
</div>

{{-- 모바일 카드 --}}
<div class="block sm:hidden space-y-2">
    @forelse($this->settlements as $s)
    @php
        $statusBadge = match($s->settlement_status) {
            'pending' => 'badge-blue', 'calculating' => 'badge-amber',
            'confirmed' => 'badge-green', 'paid' => 'badge-gray', default => 'badge-gray',
        };
        $statusLabel = __('settlement.status.'.$s->settlement_status);
        // 2차 뱃지·마감 가능 — 데스크탑 행(위)과 같은 판정. 11-12 모바일 점검 A3: 카드에 뱃지가 없어 필터를 걸어도 이유가 안 보였다.
        $mSecondaryKey = match(true) {
            $s->secondary_status === 'pending' && $s->secondary_ready_at !== null => 'ready',
            $s->secondary_status === 'pending' => 'waiting',
            $s->secondary_status === 'closed' => 'closed',
            default => null,
        };
        $mSecondaryLabel = $mSecondaryKey ? __('settlement.secondary.'.$mSecondaryKey) : null;
        $mSecondaryBadge = ['ready' => 'badge-green', 'waiting' => 'badge-amber', 'closed' => 'badge-gray'][$mSecondaryKey] ?? '';
        $mCanCloseSecondary = $s->secondary_status === 'pending' && (bool) auth()->user()?->canCorrectSecondaryCosts();
        $mPa = $s->latestPayApproval;
        $mCanFinance = auth()->user()->canConfirmFinance();
    @endphp
    <div class="card-tight cursor-pointer" wire:click="openEdit({{ $s->id }})">
        <div class="flex items-center justify-between">
            <div class="font-medium text-gray-800">{{ $s->vehicle?->vehicle_number ?? '-' }}@if($s->is_domestic)<span class="ml-1 whitespace-nowrap rounded-full bg-teal-100 px-1.5 py-0.5 text-[10px] font-bold text-teal-700" title="{{ __('settlement.domestic_hint') }}">{{ __('vehicle.domestic.badge') }}</span>@endif</div>
            <span class="badge {{ $statusBadge }}">{{ $statusLabel }}</span>
        </div>
        <div class="mt-2 grid grid-cols-2 gap-x-4 text-xs text-gray-500">
            <div>{{ __('settlement.mobile_salesman') }}: {{ $s->salesman?->name ?? '-' }}</div>
            <div>{{ __('settlement.mobile_type') }}: {{ $s->settlement_type === 'ratio' ? number_format($s->applied_ratio, 1).'%' : __('settlement.mobile_type_per_unit') }}</div>
            <div>{{ __('settlement.mobile_purchase_price') }}: ₩{{ number_format($s->vehicle?->purchase_price ?? 0) }}</div>
            <div>{{ \App\Models\Setting::isKaraba() ? __('settlement.label_operating_profit') : __('settlement.mobile_total_margin') }}: ₩{{ number_format($s->display_margin) }}</div>
            <div class="font-semibold text-gray-700">{{ __('settlement.mobile_actual') }}: ₩{{ number_format($s->actual_payout) }}</div>
        </div>
        {{-- 폰에도 같은 뱃지(지급보류·게이트 예외·지급 대상 아님·승인·2차) — 테이블 칸과 같은 @if (11-12 A3) --}}
        @if($s->reanchored_from || $s->isPayoutExcludedBySalesman() || $s->isPayoutHeldByUnpaid() || $s->hasGateOverride() || ($mPa && in_array($mPa->status, ['pending', 'rejected'], true)) || $mSecondaryLabel)
        <div class="mt-2 flex flex-wrap items-center gap-1 text-[11px]" data-mobile-badges>
            @if($s->isPayoutExcludedBySalesman())<span class="badge badge-gray">{{ __('settlement.payout_excluded.badge') }}</span>@endif
            @if($s->reanchored_from)<span class="badge badge-blue" data-reanchored title="{{ __('settlement.reanchored.tooltip', ['from' => $s->reanchored_from->format('n'), 'to' => $s->attributed_month?->format('n')]) }}">{{ __('settlement.reanchored.badge', ['from' => $s->reanchored_from->format('n')]) }}</span>@endif
            @if($s->isPayoutHeldByUnpaid())<span class="badge badge-red">{{ __('settlement.held.badge') }}</span><span class="text-gray-500">{{ __('settlement.held.tooltip', ['amount' => number_format($s->vehicle?->sale_unpaid_amount ?? 0)]) }}</span>@endif
            @if($s->hasGateOverride())<span class="badge badge-amber">{{ __('settlement.gate.badge') }}</span>@endif
            @if($mPa && $mPa->status === 'pending')<span class="badge badge-amber">{{ __('settlement.approval_pending') }}</span>
            @elseif($mPa && $mPa->status === 'rejected')<span class="badge badge-red">{{ __('settlement.approval_rejected') }}</span>@endif
            @if($mSecondaryLabel)<span class="badge {{ $mSecondaryBadge }}">{{ $mSecondaryLabel }}</span>@endif
        </div>
        @endif
        {{-- 작업 버튼 — 데스크탑 작업 칸(위 테이블)과 같은 조건·같은 메서드. 11-12 A2: 폰엔 [확정]뿐이라 삭제·재조정·예외 등록을 할 길이 없었다 --}}
        <div class="mt-3 flex flex-wrap gap-2" data-mobile-actions>
            @if(in_array($s->settlement_status, ['pending', 'calculating'], true) && $mCanFinance)
            <button wire:click.stop="confirmSettlement({{ $s->id }})" wire:confirm="{{ __('settlement.confirm_confirm') }}"
                    class="flex-1 rounded-md border border-emerald-500 py-2 text-xs font-medium text-emerald-700 hover:bg-emerald-50">{{ __('settlement.btn_confirm') }}</button>
            @endif
            @if($mCanCloseSecondary)
            <button wire:click.stop="closeSecondarySettlement({{ $s->id }})" wire:confirm="{{ __('settlement.confirm_close_secondary') }}"
                    class="flex-1 rounded-md border border-violet-400 py-2 text-xs font-medium text-violet-700 hover:bg-violet-50">{{ __('settlement.btn_close_secondary') }}</button>
            @endif
            @if($s->secondary_status === 'closed' && $s->vehicle && auth()->user()->canUnlockLedger($s->vehicle))
            <button wire:click.stop="openReadjustModal({{ $s->id }})"
                    class="flex-1 rounded-md border border-amber-400 py-2 text-xs font-medium text-amber-700 hover:bg-amber-50">🔓 {{ __('settlement.btn_readjust') }}</button>
            @endif
            @if($s->isPayoutHeldByUnpaid() && $mCanFinance)
            <button wire:click.stop="startGateOverrideForSettlement({{ $s->id }})"
                    class="flex-1 rounded-md border border-amber-400 py-2 text-xs font-medium text-amber-700 hover:bg-amber-50">{{ __('settlement.gate.apply_btn') }}</button>
            @elseif($s->hasGateOverride() && $mCanFinance)
            <button wire:click.stop="releaseGateOverride({{ $s->id }})" wire:confirm="{{ __('settlement.gate.confirm_release') }}"
                    class="flex-1 rounded-md border border-gray-300 py-2 text-xs text-gray-500 hover:bg-gray-50">{{ __('settlement.gate.release_btn') }}</button>
            @endif
            <button wire:click.stop="delete({{ $s->id }})" wire:confirm="{{ __('settlement.confirm_delete') }}"
                    class="ml-auto rounded-md border border-red-200 px-3 py-2 text-xs text-red-500 hover:bg-red-50">{{ __('common.delete') }}</button>
        </div>
    </div>
    @empty
    <div class="py-12 text-center text-sm text-gray-400">{{ __('settlement.empty') }}</div>
    @endforelse
</div>

{{-- 하단 여백(pb-28) — 우하단 고정 통관서류 알람 위젯과 페이지네이션 화살표가 겹쳐 클릭 방해되던 문제 해소 (2026-07-07 jin). --}}
{{-- 아래 여백은 공용 페이지네이션 뷰가 갖고 있다(vendor/pagination/tailwind) — 여기서 땜질하지 말 것. --}}
<div>{{ $this->settlements->links() }}</div>

{{-- 🚪 예외 대상 모달 (jin 2026-09-12) — docs/design/settlement-gate-exception.md §2-4
     정산이 **아예 안 생긴** 차를 사유만 쓰고 자동 생성과 똑같이 만든다.
     🚫 수동 「신규 정산」 폼으로 대신하지 말 것 — 거긴 귀속월이 완납월이 아니라 생성월이 된다. --}}
@if($showGateCandidates)
{{-- ⚠️ 바깥을 눌러 닫기는 「누르기 시작도 바깥」일 때만 (2026-12-02) — `wire:click.self` 만 두면 검색 칸에서
     글자를 끌어 고르다 바깥에서 손을 떼는 순간 창이 닫혔다(실무자 제보 «다른 차량 검색하면 창이 사라진다»). --}}
<div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-3"
     x-data="{ downOutside: false }"
     @mousedown="downOutside = ($event.target === $el)"
     @click.self="if (downOutside) { $wire.closeGateCandidates() }" data-gate-backdrop>
    {{-- 머리(제목·검색)와 바닥(페이지)을 고정하고 가운데만 굴리는 형태.
         ⚠️ `min-h-0` 은 **보험이다** — 스크롤 칸 자신이 `overflow-y-auto` 면 사양상 최소높이가
            이미 0 이라 없어도 굴러간다(2026-09-14 정정, SKILLS §8 #96). 진짜 필요한 경우는
            스크롤 컨테이너가 이 flex 자식의 **자손**일 때다. 빼도 되지만 해롭지 않아 둔다. --}}
    <div class="flex max-h-[85vh] min-h-0 w-full max-w-4xl flex-col rounded-xl bg-white shadow-xl">
        <div class="flex items-start justify-between border-b px-5 py-4">
            <div>
                <h3 class="text-base font-bold text-gray-800">{{ __('settlement.gate.candidates_title') }}</h3>
                <p class="mt-0.5 text-xs text-gray-500">{{ __('settlement.gate.candidates_desc') }}</p>
            </div>
            <x-erp.modal-close wire:click="closeGateCandidates" data-gate-close />
        </div>

        {{-- 검색 + 건수 + 새로고침 (고정 머리) --}}
        <div class="flex flex-wrap items-center gap-2 border-b bg-gray-50 px-5 py-2">
            <input wire:model="gateSearch" wire:keydown.enter="searchGateNow" type="text"
                   class="input-filter w-52" placeholder="{{ __('settlement.gate.search_ph') }}" />
            <button type="button" wire:click="searchGateNow"
                    class="rounded border border-gray-300 bg-white px-2 py-1 text-xs text-gray-600 hover:bg-gray-50">
                {{ __('settlement.gate.search_btn') }}
            </button>
            <span class="text-xs text-gray-500">
                {{ __('settlement.gate.candidates_count', ['count' => $gateTotal]) }}
            </span>
            <button type="button" wire:click="loadGateCandidates"
                    class="ml-auto rounded border border-gray-300 bg-white px-2 py-1 text-xs text-gray-600 hover:bg-gray-50"
                    title="{{ __('settlement.gate.refresh_title') }}">{{ __('settlement.gate.refresh') }}</button>
        </div>

        {{-- ⚠️ `min-h-0` 없이는 이 칸이 내용만큼 커져 버려 스크롤이 안 생긴다. --}}
        <div class="min-h-0 flex-1 overflow-y-auto px-5 py-3">
            @if($gateTotal === 0)
            <p class="py-10 text-center text-sm text-gray-400">
                {{ $gateSearch === '' ? __('settlement.gate.candidates_empty') : __('settlement.gate.search_empty') }}
            </p>
            @else
            <div class="overflow-x-auto">
            <table class="w-full min-w-[640px] text-sm">
                <thead class="border-b text-xs text-gray-500">
                    <tr>
                        <th class="py-2 pr-3 text-left">{{ __('settlement.gate.col_vehicle') }}</th>
                        <th class="py-2 pr-3 text-left">{{ __('settlement.gate.col_salesman') }}</th>
                        <th class="py-2 pr-3 text-right">{{ __('settlement.gate.col_unpaid') }}</th>
                        <th class="py-2 pr-3 text-right">{{ __('settlement.gate.col_freight') }}</th>
                        <th class="py-2 pr-3 text-left">{{ __('settlement.gate.col_reasons') }}</th>
                        <th class="py-2 text-right"></th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                @foreach($gateRows as $row)
                <tr wire:key="gate-cand-{{ $row['id'] }}" class="{{ $gateVehicleId === $row['id'] ? 'bg-amber-50' : '' }}">
                    <td class="py-2 pr-3 font-medium text-gray-800">{{ $row['plate'] }}</td>
                    <td class="py-2 pr-3 text-gray-600">{{ $row['salesman'] }}</td>
                    <td class="py-2 pr-3 text-right whitespace-nowrap {{ $row['unpaid'] > 0 ? 'text-red-600' : 'text-gray-400' }}">
                        {{ $row['unpaid'] > 0 ? $row['currency'].' '.number_format($row['unpaid'], 2) : '-' }}
                    </td>
                    <td class="py-2 pr-3 text-right whitespace-nowrap text-gray-500">
                        {{ $row['freight'] > 0 ? $row['currency'].' '.number_format($row['freight'], 2) : '-' }}
                        @if($row['same_as_freight'])
                        <span class="ml-1 badge badge-teal">{{ __('settlement.gate.same_as_freight') }}</span>
                        @endif
                    </td>
                    <td class="py-2 pr-3 min-w-[150px]">
                        @foreach($row['blockers'] as $b)
                        <span class="badge badge-amber whitespace-nowrap">{{ __('settlement.gate.blocker.'.$b) }}</span>
                        @endforeach
                    </td>
                    <td class="py-2 text-right">
                        <button wire:click="startGateOverride({{ $row['id'] }})"
                                class="whitespace-nowrap rounded border border-amber-400 px-2 py-1 text-xs font-medium text-amber-700 hover:bg-amber-50">
                            {{ __('settlement.gate.create_btn') }}
                        </button>
                    </td>
                </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            @endif
        </div>

        {{-- 페이지 (고정 바닥) — 화면에 다 안 들어오는 걸 스크롤로만 버티게 하지 않는다. --}}
        @if($gatePages > 1)
        <div class="flex items-center justify-between border-t px-5 py-3 text-sm text-gray-600">
            <button type="button" wire:click="gatePageMove(-1)" @disabled($gatePage <= 1)
                    class="min-w-[88px] rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-40" data-gate-prev>&lsaquo; {{ __('settlement.gate.page_prev') }}</button>
            <span class="font-medium">{{ $gatePage }} / {{ $gatePages }}</span>
            <button type="button" wire:click="gatePageMove(1)" @disabled($gatePage >= $gatePages)
                    class="min-w-[88px] rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-40" data-gate-next>{{ __('settlement.gate.page_next') }} &rsaquo;</button>
        </div>
        @endif
    </div>
</div>
@endif

{{-- 사유 입력 — 생성(주 통로)·기존 정산(부 통로) 공용 --}}
@if($gateVehicleId || $gateSettlementId)
<div class="fixed inset-0 z-[60] flex items-center justify-center bg-black/50 p-3">
    <div class="w-full max-w-lg rounded-xl bg-white p-5 shadow-xl max-h-[90vh] overflow-y-auto">
        <h3 class="text-base font-bold text-gray-800">{{ __('settlement.gate.reason_title') }}</h3>
        <p class="mt-1 text-xs text-gray-500">{{ __('settlement.gate.reason_desc', ['min' => \App\Services\SettlementGateOverrideService::MIN_REASON_LENGTH]) }}</p>

        <textarea wire:model="gateReason" rows="3" class="input-base mt-3"
                  placeholder="{{ __('settlement.gate.reason_ph') }}"></textarea>

        {{-- ⚠️ 이 경고를 빼지 말 것 — 2차 마감 시점에 환차·이월이 **1회 확정**되고 그 뒤 들어온 돈은
             담당자 정산에 반영되지 않는다(post-close = record-only). 2026-07-24 개편의 기존 규칙이다. --}}
        <div class="mt-3 rounded border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-800">
            ⚠️ {{ __('settlement.gate.warn_fx') }}
        </div>

        <div class="mt-4 flex justify-end gap-2">
            <button wire:click="cancelGateOverride"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('common.cancel') }}</button>
            <button wire:click="confirmGateOverride" class="btn-primary"
                    wire:loading.attr="disabled" wire:target="confirmGateOverride">
                <span wire:loading.remove wire:target="confirmGateOverride">{{ __('settlement.gate.reason_submit') }}</span>
                <span wire:loading wire:target="confirmGateOverride">{{ __('common.saving') }}</span>
            </button>
        </div>
    </div>
</div>
@endif

</div>

{{-- 정산 락 개편 (jin 2026-07-24) — 마감(closed) 정산 회계 재조정(잠금 해제) 모달 --}}
@if($showReadjustModal)
<div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" wire:click.self="closeReadjustModal">
    <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-2xl max-h-[90vh] overflow-y-auto">
        <h3 class="text-sm font-bold text-gray-800">🔓 {{ __('settlement.readjust.title') }}</h3>
        <p class="mt-1 text-xs text-gray-500">{{ __('settlement.readjust.desc') }}</p>
        <textarea wire:model="readjustReason" rows="4"
                  placeholder="{{ __('settlement.readjust.reason_ph') }}"
                  class="input-base mt-3 w-full text-sm"></textarea>
        @error('readjustReason')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
        <div class="mt-4 flex justify-end gap-2">
            <button wire:click="closeReadjustModal" class="rounded-md border border-gray-300 px-3 py-1.5 text-xs text-gray-600 hover:bg-gray-50">{{ __('common.cancel') }}</button>
            <button wire:click="submitReadjust" class="rounded-md bg-amber-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-amber-700">{{ __('settlement.readjust.submit_btn') }}</button>
        </div>
    </div>
</div>
@endif

{{-- ══ 슬라이드 패널 ══ --}}
@if($showPanel)
<div class="fixed inset-0 z-40 bg-black/40" wire:click="close"></div>
<div class="fixed inset-y-0 right-0 z-50 flex w-full flex-col bg-white shadow-2xl sm:w-[700px] lg:w-[820px]">

    {{-- 헤더 --}}
    <div class="flex items-center justify-between border-b px-5 py-4">
        <h2 class="text-base font-bold text-gray-800">{{ $editingId ? __('settlement.panel_title_edit') : __('settlement.panel_title_add') }}</h2>
        <x-erp.modal-close wire:click="close" />
    </div>

    {{-- Validation 에러 박스 (큐 14-4-2 — Settlement::saving 가드 throw 잡힘) --}}
    @if($errors->any())
    <div class="border-b border-red-200 bg-red-50 px-5 py-3">
        <div class="flex items-start gap-2">
            <svg class="mt-0.5 h-4 w-4 flex-shrink-0 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <div class="flex-1">
                <p class="text-xs font-semibold text-red-700">{{ __('settlement.error_box_title') }}</p>
                <ul class="mt-1 space-y-0.5 text-xs text-red-600">
                    @foreach($errors->all() as $msg)
                    <li>· {{ $msg }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    </div>
    @endif

    {{-- 폼 본문 --}}
    <div class="flex-1 overflow-y-auto px-5 py-5 space-y-5">

        {{-- 차량 선택 (신규) / 차량 정보 표시 (수정) --}}
        <div>
            <div class="section-header">
                <span class="section-dot bg-blue-500"></span>
                <span class="section-title">{{ __('settlement.section_vehicle') }}</span>
            </div>
            @if(! $editingId)
            <div class="relative">
                <input wire:model.live.debounce.300ms="vehicleSearch"
                       type="text"
                       placeholder="{{ __('settlement.vehicle_search_ph') }}"
                       class="input-base w-full" />
                @if($this->vehicleSearchResults->isNotEmpty())
                <div class="absolute z-10 mt-1 w-full overflow-hidden rounded-lg border bg-white shadow-lg">
                    @foreach($this->vehicleSearchResults as $v)
                    <button wire:click="selectVehicle({{ $v->id }})"
                            {{-- 🎨 글자색 명시 필수 — 폰 다크 모드 강제에서 흰 글자가 된다(§8 #97). --}}
                            class="flex w-full items-center justify-between border-b px-3 py-2 text-left text-sm text-gray-800 last:border-0 hover:bg-gray-50">
                        <span class="font-medium">{{ $v->vehicle_number }}</span>
                        @if($v->salesman)
                        <span class="text-xs text-gray-400">{{ $v->salesman->name }}</span>
                        @endif
                    </button>
                    @endforeach
                </div>
                @endif
            </div>
            @if($vehicle_id && $this->selectedVehicle)
            <div class="mt-2 flex items-center gap-2 rounded-lg bg-blue-50 px-3 py-2 text-sm">
                <svg class="h-4 w-4 text-blue-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                <span class="font-medium text-blue-800">{{ $this->selectedVehicle->vehicle_number }}</span>
                <span class="text-blue-500">{{ __('domain.progress.'.$this->selectedVehicle->progress_status) }}</span>
            </div>
            @endif
            @error('vehicle_id')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
            @else
            @if($this->selectedVehicle)
            <div class="flex items-center gap-3 rounded-lg bg-gray-50 px-3 py-2 text-sm">
                <span class="font-medium text-gray-800">{{ $this->selectedVehicle->vehicle_number }}</span>
                @php
                    // 안건 1 v4 (2026-05-21) — 색 매핑 swap
                    $pb = match(true) {
                        in_array($this->selectedVehicle->progress_status, ['매입중','매입완료','말소완료']) => 'badge-blue',
                        in_array($this->selectedVehicle->progress_status, ['판매중','판매완료'])            => 'badge-purple',
                        in_array($this->selectedVehicle->progress_status, ['선적중','선적완료'])            => 'badge-amber',
                        in_array($this->selectedVehicle->progress_status, ['통관중','통관완료'])             => 'badge-green',
                        in_array($this->selectedVehicle->progress_status, ['수출통관중','수출통관완료'])    => 'badge-amber',
                        $this->selectedVehicle->progress_status === '거래완료'                              => 'badge-gray',
                        default => 'badge-red',
                    };
                @endphp
                <span class="badge {{ $pb }}">{{ __('domain.progress.'.$this->selectedVehicle->progress_status) }}</span>
            </div>
            @endif
            @endif
        </div>

        {{-- 마진 산출내역 --}}
        @if(! empty($this->marginData))
        <div>
            <div class="section-header">
                <span class="section-dot bg-emerald-500"></span>
                <span class="section-title">{{ __('settlement.section_margin') }}</span>
            </div>
            @if($this->marginData['isDomestic'] ?? false)
            {{-- 🏠 내수(국내 판매) — 수출 체인(판매금원화→비용→판매마진→부가세마진→×0.9)을 안 탄다.
                 그 항들을 그대로 보여주면 「비용 합계가 뭐랑 더해지는지 알 수 없는」 명세가 된다
                 (jin 2026-09-08 제보). 실제로 더하고 빼는 네 줄만 보여준다. --}}
            @php $dv = $this->selectedVehicle; @endphp
            <div class="rounded-lg bg-teal-50 p-3 text-sm space-y-1.5">
                <div class="flex justify-between text-gray-600">
                    <span>{{ __('settlement.domestic.sale_total') }}</span>
                    <span>₩{{ number_format($dv->sale_total_amount) }}</span>
                </div>
                <div class="flex justify-between text-gray-600">
                    <span class="pl-2">− {{ __('settlement.domestic.purchase_price') }}</span>
                    <span>₩{{ number_format((float) ($dv->purchase_price ?? 0)) }}</span>
                </div>
                <div class="flex justify-between text-gray-600">
                    <span class="pl-2">− {{ __('vehicle.field.cost_deregistration') }}</span>
                    <span>₩{{ number_format((float) ($dv->cost_deregistration ?? 0)) }}</span>
                </div>
                <div class="flex justify-between text-gray-600">
                    <span class="pl-2">− {{ __('vehicle.field.cost_towing') }}</span>
                    <span>₩{{ number_format((float) ($dv->cost_towing ?? 0)) }}</span>
                </div>
                <hr class="border-teal-200" />
                <div class="flex justify-between font-semibold text-gray-800">
                    <span>{{ __('settlement.domestic.base') }}</span>
                    <span class="{{ $this->marginData['totalMargin'] < 0 ? 'text-red-600' : '' }}">₩{{ number_format($this->marginData['totalMargin']) }}</span>
                </div>
                <p class="pt-1 text-[11px] leading-relaxed text-teal-800">{{ __('settlement.domestic.note') }}</p>
            </div>
            @elseif($this->marginData['isKaraba'] ?? false)
            {{-- karaba 이익율 정산 (Phase 3) — 영업이익 = 판매가 − (구매가 + 부대비용 − 매입세액VAT) --}}
            <div class="rounded-lg bg-gray-50 p-3 text-sm space-y-1.5">
                <div class="flex justify-between text-gray-600"><span>{{ __('settlement.karaba.sales') }} <span class="text-xs text-gray-400">{{ __('settlement.karaba.sales_note') }}</span></span><span>₩{{ number_format($this->marginData['karabaSalesKrw']) }}</span></div>
                <div class="flex justify-between text-gray-600"><span>{{ __('settlement.karaba.purchase') }} <span class="text-xs text-gray-400">{{ __('settlement.karaba.purchase_note') }}</span></span><span>₩{{ number_format($this->marginData['purchaseTotal']) }}</span></div>
                <div class="flex justify-between text-gray-600"><span>{{ __('settlement.karaba.costs') }}</span><span>₩{{ number_format($this->marginData['karabaCosts']) }}</span></div>
                <div class="flex justify-between text-gray-600"><span>{{ __('settlement.karaba.vat') }}</span><span>₩{{ number_format($this->marginData['karabaVat']) }}</span></div>
                <hr class="border-gray-200" />
                <div class="flex justify-between font-semibold text-gray-800"><span>{{ __('settlement.karaba.operating') }} <span class="text-xs font-normal text-gray-400">{{ __('settlement.karaba.operating_note') }}</span></span><span class="{{ $this->marginData['operatingProfit'] < 0 ? 'text-red-600' : '' }}">₩{{ number_format($this->marginData['operatingProfit']) }}</span></div>
                <div class="flex justify-between text-gray-600"><span>{{ __('settlement.karaba.rate') }} <span class="text-xs text-gray-400">(≥6% 20% / 5~6% 15% / &lt;5% 10%)</span></span><span>{{ $this->marginData['profitRate'] !== null ? $this->marginData['profitRate'].'%' : '-' }}</span></div>
            </div>
            @else
            <div class="rounded-lg bg-gray-50 p-3 text-sm space-y-1.5">
                @if($this->marginData['fxExcluded'] ?? false)
                    {{-- 💱 환차 제외 정산(jin 2026-11-17) — 판매환율로 계산. 왜 실입금과 다른지 사람이 바로 알게 --}}
                    <p class="rounded bg-sky-50 px-2 py-1 text-[11px] text-sky-800" data-fx-excluded>
                        <span class="font-semibold">{{ __('settlement.fx_excluded_badge') }}</span> — {{ __('settlement.fx_excluded_hint') }}
                    </p>
                @endif
                <div class="flex justify-between text-gray-600">
                    <span>{{ __('settlement.margin_sales_krw') }} <span class="text-xs text-gray-400">{{ __('settlement.margin_sales_krw_formula') }}</span></span>
                    <span>₩{{ number_format($this->marginData['salesAmountKrw']) }}</span>
                </div>
                <div class="flex justify-between text-gray-600">
                    <span>{{ __('settlement.margin_settle_sales_krw') }} <span class="text-xs text-gray-400">{{ __('settlement.margin_settle_sales_formula') }}</span></span>
                    <span>₩{{ number_format($this->marginData['settlementSalesKrw']) }}</span>
                </div>
                <div class="flex justify-between text-gray-600">
                    <span>{{ __('settlement.margin_sales_margin') }} <span class="text-xs text-gray-400">{{ __('settlement.margin_sales_margin_formula') }}</span></span>
                    <span class="{{ $this->marginData['salesMargin'] < 0 ? 'text-red-500' : '' }}">₩{{ number_format($this->marginData['salesMargin']) }}</span>
                </div>
                <div class="flex justify-between text-gray-600">
                    <span>{{ __('settlement.margin_vat') }} <span class="text-xs text-gray-400">{{ __('settlement.margin_vat_formula') }}</span></span>
                    <span>₩{{ number_format($this->marginData['vatMargin']) }}</span>
                </div>
                <hr class="border-gray-200" />
                <div class="flex justify-between font-semibold text-gray-800">
                    <span>{{ __('settlement.margin_total') }} <span class="text-xs text-gray-400 font-normal">{{ __('settlement.margin_total_formula') }}</span></span>
                    <span class="{{ $this->marginData['totalMargin'] < 0 ? 'text-red-600' : '' }}">₩{{ number_format($this->marginData['totalMargin']) }}</span>
                </div>
            </div>
            @endif
        </div>
        @endif

        {{-- 적용 비용 내역 (cost_total 분해) — read-only. 2차 정산에서 반영된 실측 비용을 투명화.
             🏠 내수는 이 표가 **아무 데도 안 쓰인다** — 기준액에 들어가는 말소비·탁송비는 위 블록에
                이미 있고, 나머지 8칸은 내수 계산 밖이다. 합계만 덩그러니 있으면 「574,000 이 뭐랑
                더해지는지 모르겠다」가 된다(jin 2026-09-08) → 통째로 숨긴다. --}}
        @if($this->selectedVehicle && ! ($this->marginData['isDomestic'] ?? false))
        @php
            $sv = $this->selectedVehicle;
            // 회사별 목록을 여기 옮겨 적지 말 것 — 갈리면 「표의 합계는 맞는데 줄을 더하면 안 맞는」
            //   화면이 된다. costBreakdown() 은 합이 반드시 cost_total 과 같다(SKILLS §8 #64).
            $costRows = $sv->costBreakdown();
            $costTotalSum = array_sum($costRows);
        @endphp
        <div>
            <div class="section-header">
                <span class="section-dot bg-blue-400"></span>
                <span class="section-title">{{ __('settlement.section_costs') }}</span>
            </div>
            <div class="rounded-lg bg-gray-50 p-3 text-sm space-y-1">
                @foreach($costRows as $col => $amt)
                <div class="flex justify-between {{ $amt === 0 ? 'text-gray-300' : 'text-gray-600' }}">
                    <span>{{ \App\Models\Vehicle::costLabel($col) }}</span>
                    <span>₩{{ number_format($amt) }}</span>
                </div>
                @endforeach
                <hr class="border-gray-200" />
                <div class="flex justify-between font-semibold text-gray-800">
                    <span>{{ __('settlement.costs_total') }} <span class="text-xs text-gray-400 font-normal">{{ __('settlement.costs_total_sub') }}</span></span>
                    <span>₩{{ number_format($costTotalSum) }}</span>
                </div>
            </div>
        </div>
        @endif

        {{-- 회의확장씬 #6+7 보강 (2026-05-23) — 정산 KRW 명세 (1차·입금·2차·환차). --}}
        @if(! empty($this->krwBreakdown))
        @php $kb = $this->krwBreakdown; @endphp
        <div>
            <div class="section-header">
                <span class="section-dot bg-amber-500"></span>
                <span class="section-title">
                    {{ __('settlement.krw_title') }}
                    @if($kb['status'] === 'closed')
                    <span class="ml-1 text-emerald-600 font-semibold">{{ __('settlement.krw_confirmed') }}</span>
                    @elseif($kb['status'] === 'pending')
                    <span class="ml-1 text-amber-600 font-semibold">{{ __('settlement.krw_secondary_pending') }}</span>
                    @endif
                </span>
            </div>
            @if($kb['is_krw_vehicle'])
            <div class="rounded-lg bg-gray-50 p-3 text-sm text-gray-500 text-center">
                {{ __('settlement.krw_krw_vehicle') }}
            </div>
            @else
            <div class="rounded-lg bg-gray-50 p-3 text-sm space-y-1.5">
                <div class="flex justify-between text-gray-600">
                    <span>{{ __('settlement.krw_primary') }} <span class="text-xs text-gray-400">{{ ($this->marginData['fxExcluded'] ?? false) ? __('settlement.krw_primary_sub_excluded') : __('settlement.krw_primary_sub') }}</span></span>
                    <span>₩{{ number_format($kb['primary_krw']) }}</span>
                </div>
                <div class="flex justify-between text-gray-600">
                    <span>{{ __('settlement.krw_received') }} <span class="text-xs text-gray-400">{{ __('settlement.krw_received_sub') }}</span></span>
                    <span>₩{{ number_format($kb['received_krw']) }}</span>
                </div>

                @if(! empty($kb['rate_unavailable']))
                <div class="mt-1 rounded border border-amber-200 bg-amber-50 px-2 py-1.5 text-xs text-amber-700">
                    {{ __('settlement.krw_rate_unavailable') }}
                </div>
                @elseif(! empty($kb['is_preview']))
                {{-- pending — 실입금 − baseline 라이브 미리보기 (2026-07-06 재피벗, 마감 시 확정값과 동일) --}}
                <hr class="border-gray-200">
                @php
                    $canEditRate = (bool) auth()->user()?->canCorrectSecondaryCosts();
                @endphp
                {{-- 🔀 2026-10-01 B안 — 미완납이면 기준액 = 받은 외화 × 판매환율. 미수 외화를 따로 보여 「받은 몫만 센 환차」임을 밝힌다. --}}
                <div class="flex justify-between text-xs">
                    <span class="text-gray-500">{{ __('settlement.krw_baseline') }} <span class="text-[10px] text-gray-400">{{ __(! empty($kb['is_partial']) ? 'settlement.krw_baseline_sub_partial' : 'settlement.krw_baseline_sub') }}</span></span>
                    <span class="text-gray-700">₩{{ number_format($kb['baseline_krw']) }}</span>
                </div>
                @if(! empty($kb['is_partial']))
                <div class="flex justify-between text-xs">
                    <span class="text-amber-700">{{ __('settlement.krw_unpaid_fx') }}</span>
                    <span class="text-amber-700">{{ $this->selectedVehicle?->currency }} {{ number_format($kb['unpaid_fx'], 2) }}</span>
                </div>
                @endif
                <div class="flex justify-between text-xs">
                    <span class="text-gray-500">{{ __('settlement.krw_expected_diff') }} <span class="text-[10px] text-gray-400">{{ __('settlement.krw_expected_diff_sub') }}</span></span>
                    @if($kb['exchange_diff'] > 0)
                    <span class="text-emerald-600 font-medium">+₩{{ number_format($kb['exchange_diff']) }} {{ __('settlement.diff_profit_suffix') }}</span>
                    @elseif($kb['exchange_diff'] < 0)
                    <span class="text-red-600 font-medium">-₩{{ number_format(abs($kb['exchange_diff'])) }} {{ __('settlement.diff_loss_suffix') }}</span>
                    @else
                    <span class="text-gray-400">{{ __('settlement.diff_same') }}</span>
                    @endif
                </div>
                {{-- 회의확장씬 #9 보강 안내 (2026-05-23) — 기타비용 수정 위치 안내. --}}
                @php
                    $vehicleEditUrl = $this->selectedVehicle
                        ? route('erp.vehicles.index').'?openVehicle='.$this->selectedVehicle->id
                        : null;
                @endphp
                <div class="mt-2 rounded border border-blue-200 bg-blue-50 px-2 py-2 text-[11px] text-blue-800 space-y-1">
                    <div class="font-semibold">{{ __('settlement.extra_cost_title') }}</div>
                    <div class="text-blue-700">
                        {{ __('settlement.extra_body_1') }}<strong>{{ __('settlement.extra_strong_1') }}</strong>{{ __('settlement.extra_body_2') }}<strong>{{ __('settlement.extra_strong_2') }}</strong>{{ __('settlement.extra_body_3') }}
                    </div>
                    @if($vehicleEditUrl)
                    <a href="{{ $vehicleEditUrl }}" wire:navigate
                       class="inline-flex items-center gap-1 mt-1 text-violet-700 hover:underline font-medium">
                        {{ __('settlement.btn_vehicle_edit') }}
                    </a>
                    @endif
                </div>

                @if($canEditRate)
                <button type="button"
                        wire:click="closeSecondarySettlement({{ $this->editingId }})"
                        wire:confirm="{{ __('settlement.confirm_close_secondary') }}"
                        class="mt-2 w-full rounded bg-violet-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-violet-700">
                    {{ __('settlement.btn_close_secondary_full') }}
                </button>
                @endif
                @else
                {{-- closed — 저장된 확정값 (2026-07-06 재피벗: baseline=판매환율) --}}
                <hr class="border-gray-200">
                <div class="flex justify-between text-gray-700">
                    <span>{{ __('settlement.krw_baseline') }} <span class="text-xs text-gray-400">{{ __(! empty($kb['is_partial']) ? 'settlement.krw_baseline_sub_partial' : 'settlement.krw_baseline_sub') }}</span></span>
                    <span class="font-medium">₩{{ number_format($kb['baseline_krw']) }}</span>
                </div>
                <div class="flex justify-between font-semibold">
                    <span class="text-gray-800">{{ __('settlement.krw_diff_confirmed') }}</span>
                    @if($kb['exchange_diff'] > 0)
                    <span class="text-emerald-600">+₩{{ number_format($kb['exchange_diff']) }} {{ __('settlement.diff_profit_suffix') }}</span>
                    @elseif($kb['exchange_diff'] < 0)
                    <span class="text-red-600">-₩{{ number_format(abs($kb['exchange_diff'])) }} {{ __('settlement.diff_loss_suffix') }}</span>
                    @else
                    <span class="text-gray-500">{{ __('settlement.diff_same') }}</span>
                    @endif
                </div>
                @endif
            </div>
            @endif
        </div>
        @endif

        {{-- 정산 설정 --}}
        <div>
            <div class="section-header">
                <span class="section-dot bg-purple-500"></span>
                <span class="section-title">{{ __('settlement.section_settle') }}</span>
            </div>

            {{-- 담당자 --}}
            <div class="mb-3">
                <label class="label-base">{{ __('settlement.field_salesman') }}</label>
                {{-- 🔽 드롭박스콤보공용 (2026-11-22) — 비우면(×) 미지정. 저장 때 같이 간다(deferred). --}}
                <x-erp.combobox wire:key="stl-sm-edit-{{ $editingId }}-{{ $salesman_id }}" model="salesman_id" :options="$this->salesmen"
                    :selected="$salesman_id" placeholder="{{ __('settlement.salesman_none') }}" deferred />
            </div>

            {{-- 정산방식 --}}
            <div class="mb-3">
                <label class="label-base">{{ __('settlement.field_type') }} <span class="text-red-500">*</span></label>
                <div class="mt-1.5 flex gap-5">
                    <label class="flex cursor-pointer items-center gap-2 text-sm text-gray-700">
                        <input wire:model.live="settlement_type" type="radio" value="ratio" class="accent-primary" />
                        {{ __('settlement.type_ratio') }}
                    </label>
                    <label class="flex cursor-pointer items-center gap-2 text-sm text-gray-700">
                        <input wire:model.live="settlement_type" type="radio" value="per_unit" class="accent-primary" />
                        {{ __('settlement.type_per_unit') }}
                    </label>
                </div>
            </div>

            @if($settlement_type === 'ratio')
            <div class="mb-3">
                <label class="label-base">{{ __('settlement.field_ratio') }} <span class="text-red-500">*</span></label>
                <input wire:model.live.debounce.500ms="settlement_ratio"
                       type="number" step="0.01" min="0" max="100"
                       class="input-base" placeholder="{{ __('settlement.field_ratio_ph') }}" />
                @error('settlement_ratio')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                {{-- karaba — 이익률로 정해지는 자동값을 알려준다. 칸은 그대로 고칠 수 있고,
                     고치면 그 값으로 정산액이 다시 계산된다(jin 2026-08-21). --}}
                @if(($this->marginData['isKaraba'] ?? false) && ($this->marginData['profitRate'] ?? null) !== null)
                    @php $autoPct = \App\Models\Settlement::karabaTierPercent((float) $this->marginData['profitRate']); @endphp
                    <p class="mt-1 text-xs text-gray-500">
                        {{ __('settlement.karaba_ratio_hint', [
                            'rate' => number_format((float) $this->marginData['profitRate'], 1),
                            'pct' => $autoPct,
                        ]) }}
                    </p>
                @endif
            </div>
            @else
            <div class="mb-3">
                <label class="label-base">{{ __('settlement.field_per_unit') }} <span class="text-red-500">*</span></label>
                <input wire:model.live.debounce.500ms="per_unit_amount"
                       type="number" step="1" min="0"
                       class="input-base" placeholder="{{ __('settlement.field_per_unit_ph') }}" />
                @error('per_unit_amount')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
            </div>
            @endif

            <div class="mb-3">
                <label class="label-base">{{ __('settlement.field_other_deduction') }}</label>
                <input wire:model.live.debounce.500ms="other_deduction"
                       type="number" step="1" min="0"
                       class="input-base" placeholder="0" />
            </div>
        </div>

        {{-- 정산 결과 --}}
        @if(! empty($this->marginData))
        <div class="rounded-lg bg-purple-50 p-3 text-sm space-y-1.5">
            <div class="flex justify-between text-gray-600">
                <span>{{ __('settlement.result_settlement_amount') }}
                    @if($settlement_type === 'ratio')
                        <span class="text-xs text-gray-400">{{ ($this->marginData['isKaraba'] ?? false)
                            ? __('settlement.karaba_ratio_formula', ['ratio' => ($settlement_ratio ?? null) !== null && (float) $settlement_ratio > 0 ? $settlement_ratio : \App\Models\Settlement::karabaTierPercent($this->marginData['profitRate'] ?? null)])
                            : __('settlement.result_ratio_formula', ['ratio' => ($settlement_ratio ?? null) !== null && (float) $settlement_ratio > 0 ? $settlement_ratio : 50]) }}</span>
                    @else
                        <span class="text-xs text-gray-400">{{ __('settlement.result_per_unit_formula') }}</span>
                    @endif
                </span>
                <span class="font-medium">₩{{ number_format($this->marginData['settlementAmount']) }}</span>
            </div>
            {{-- 2026-05-21 — 서류비 행 추가. 프리랜서(ratio)만 5만원 자동 차감 --}}
            @if($this->marginData['documentFee'] > 0)
            <div class="flex justify-between text-gray-500">
                <span>{{ __('settlement.result_document_fee') }} <span class="text-xs text-gray-400">{{ __('settlement.result_document_fee_sub') }}</span></span>
                <span class="text-red-500">- ₩{{ number_format($this->marginData['documentFee']) }}</span>
            </div>
            @endif
            {{-- 발송비 (jin 2026-08-31) — 정산액에서 전액 차감. 줄이 없으면 실지급액이 안 맞아 보인다. --}}
            @if(($this->marginData['shippingFee'] ?? 0) > 0)
            <div class="flex justify-between text-gray-500">
                <span>{{ __('settlement.result_shipping_fee') }} <span class="text-xs text-gray-400">{{ __('settlement.result_shipping_fee_sub') }}</span></span>
                <span class="text-red-500">- ₩{{ number_format($this->marginData['shippingFee']) }}</span>
            </div>
            @endif
            <div class="flex justify-between text-gray-500">
                <span>{{ __('settlement.result_other_deduction') }}</span>
                <span class="text-red-500">- ₩{{ number_format((int) ($other_deduction ?? 0)) }}</span>
            </div>
            {{-- 2026-08-06 (jin) — 실현 환차 참고 라인. 1차 정산에 이미 반영돼 있어 여기서 재가산하지 않는다. --}}
            @if(! empty($this->marginData['exchangeDiff']))
            <div class="flex justify-between text-gray-600">
                <span>{{ __('settlement.result_exchange') }} <span class="text-xs text-gray-400">{{ ($this->marginData['fxExcluded'] ?? false) ? __('settlement.result_exchange_sub_excluded') : __('settlement.result_exchange_sub') }}</span></span>
                @if($this->marginData['exchangeDiff'] > 0)
                <span class="text-emerald-600">+ ₩{{ number_format($this->marginData['exchangeDiff']) }}</span>
                @else
                <span class="text-red-500">- ₩{{ number_format(abs($this->marginData['exchangeDiff'])) }}</span>
                @endif
            </div>
            @endif
            {{-- 새회의 #8 보강 (2026-05-23) — 전월 이월 (영업담당자 카운오버). --}}
            @if(! empty($this->marginData['carryoverIn']))
            <div class="flex justify-between text-gray-600">
                <span>{{ __('settlement.result_carryover_in') }} <span class="text-xs text-gray-400">{{ __('settlement.result_carryover_in_sub') }}</span></span>
                @if($this->marginData['carryoverIn'] > 0)
                <span class="text-emerald-600">+ ₩{{ number_format($this->marginData['carryoverIn']) }}</span>
                @else
                <span class="text-red-500">- ₩{{ number_format(abs($this->marginData['carryoverIn'])) }}</span>
                @endif
            </div>
            @endif
            <hr class="border-purple-200" />
            <div class="flex justify-between text-base font-bold">
                <span class="text-gray-800">{{ __('settlement.result_actual_payout') }}</span>
                <span class="{{ $this->marginData['actualPayout'] < 0 ? 'text-red-600' : 'text-purple-700' }}">
                    ₩{{ number_format($this->marginData['actualPayout']) }}
                </span>
            </div>
            {{-- 💱 2차 차액 분해 (jin 2026-10-06) — 「1차 지급액 → 환차분 → 2차 차액(비용) → (기타) → 이월금액(최종)」.
                 월정산 모달을 띄우기 전에 실무자가 차액이 얼마나 생겼는지 보려는 것. 값은 Settlement::secondaryBreakdown() 단일 출처 —
                 마감 전엔 「예상」(지금 값 − 지급 스냅샷), 마감 뒤엔 박제값. 지급 전 정산(스냅샷 없음)엔 안 그린다. --}}
            @php
                $bdSettlement = $editingId ? \App\Models\Settlement::find($editingId) : null;
                $bd = $bdSettlement && in_array($bdSettlement->secondary_status, ['pending', 'closed'], true) ? $bdSettlement->secondaryBreakdown() : null;
                $bdSigned = fn (?int $n) => $n === null ? '—' : (($n > 0 ? '+' : ($n < 0 ? '−' : '')).'₩'.number_format(abs($n)));
                $bdColor = fn (?int $n) => $n === null || $n === 0 ? 'text-gray-500' : ($n > 0 ? 'text-emerald-700' : 'text-red-600');
            @endphp
            @if($bd !== null)
            <div class="mt-1 rounded border border-violet-200 bg-violet-50 px-2 py-1.5 text-[11px] text-violet-800 space-y-0.5" data-secondary-breakdown>
                <div class="flex justify-between font-semibold">
                    <span>{{ $bd['frozen'] ? __('settlement.breakdown.title_closed') : __('settlement.breakdown.title_pending') }}</span>
                </div>
                <div class="flex justify-between text-gray-600"><span>{{ __('settlement.breakdown.base') }}</span><span class="tabular-nums">₩{{ number_format($bd['base']) }}</span></div>
                <div class="flex justify-between"><span>{{ __('settlement.breakdown.fx') }}</span><span class="tabular-nums {{ $bdColor($bd['fx']) }}">{{ $bdSigned($bd['fx']) }}</span></div>
                <div class="flex justify-between"><span>{{ __('settlement.breakdown.cost') }} <span class="text-gray-400">{{ __('settlement.breakdown.cost_sub') }}</span></span><span class="tabular-nums {{ $bdColor($bd['cost']) }}">{{ $bdSigned($bd['cost']) }}</span></div>
                @if(($bd['other'] ?? 0) !== 0 && $bd['other'] !== null)
                <div class="flex justify-between"><span>{{ __('settlement.breakdown.other') }} <span class="text-gray-400">{{ __('settlement.breakdown.other_sub') }}</span></span><span class="tabular-nums {{ $bdColor($bd['other']) }}">{{ $bdSigned($bd['other']) }}</span></div>
                @endif
                <div class="flex justify-between border-t border-violet-200 pt-0.5 font-semibold"><span>{{ __('settlement.breakdown.total') }}</span><span class="tabular-nums {{ $bdColor($bd['total']) }}">{{ $bdSigned($bd['total']) }}</span></div>
                <p class="text-[10px] text-violet-600">{{ $bd['frozen'] ? __('settlement.result_carryover_out_note') : __('settlement.breakdown.pending_note') }}</p>
            </div>
            @endif
        </div>
        @endif

        {{-- 진행상태 --}}
        <div>
            <div class="section-header">
                <span class="section-dot bg-amber-500"></span>
                <span class="section-title">{{ __('settlement.section_status') }}</span>
            </div>
            @if($editingId && \App\Models\Settlement::whereKey($editingId)->value('secondary_status') === 'closed')
            <p class="mb-1 rounded bg-amber-50 px-2 py-1 text-[11px] text-amber-800" data-closed-readonly>🔒 {{ __('settlement.guard.closed_notice') }}</p>
            @endif
            <select wire:model="settlement_status" class="input-base">
                <option value="pending">{{ __('settlement.status.pending') }}</option>
                <option value="calculating">{{ __('settlement.status.calculating') }}</option>
                <option value="confirmed">{{ __('settlement.status.confirmed') }}</option>
                <option value="paid">{{ __('settlement.status.paid') }}</option>
            </select>
            @if($editingId)
            @php
                $existing = \App\Models\Settlement::find($editingId);
            @endphp
            @if($existing?->confirmed_at)
            <p class="mt-1 text-xs text-gray-400">{{ __('settlement.confirmed_at', ['datetime' => $existing->confirmed_at->format('Y-m-d H:i')]) }}</p>
            @endif
            @if($existing?->paid_at)
            <p class="mt-0.5 text-xs text-gray-400">{{ __('settlement.paid_at', ['datetime' => $existing->paid_at->format('Y-m-d H:i')]) }}</p>
            @endif
            {{-- 귀속월 이동 (jin 2026-10-06) — 1차는 ◀▶ 한 칸 버튼이었는데 승인된 달을 못 건너뛰어(07→09, 08 마감) 드롭박스로 바꿨다(2차).
                 선택지·판정은 모델(Settlement::movableMonths / moveAttributedMonthTo). 마감·제출중인 달은 목록에 아예 없다. --}}
            @if($existing?->attributed_month && auth()->user()?->canConfirmFinance())
            @php
                $shiftYm = $existing->attributed_month->format('Y-m');
                $shiftPay = $existing->attributed_month->copy()->addMonthNoOverflow()->format('Y-m').'-10';
                $shiftLocked = $existing->settlement_status === 'paid' || $existing->paid_at || $existing->payout_batch_id;
                $shiftOptions = $shiftLocked ? [] : \App\Models\Settlement::movableMonths(null, $shiftYm);
            @endphp
            <div class="mt-2 rounded border border-gray-200 bg-gray-50 px-2 py-1.5 text-xs" data-shift-month>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-gray-600">{{ __('settlement.shift.label') }} <strong class="text-gray-800">{{ $shiftYm }}</strong> → {{ $shiftPay }} {{ __('settlement.filter_month_pay') }}</span>
                    @unless($shiftLocked)
                    <select wire:model="shiftTargetYm" class="input-base h-9 py-1 text-xs sm:h-7">
                        <option value="">{{ __('settlement.shift.select_ph') }}</option>
                        @foreach($shiftOptions as $ym => $pay)
                        <option value="{{ $ym }}">{{ $ym }} → {{ $pay }} {{ __('settlement.filter_month_pay') }}</option>
                        @endforeach
                    </select>
                    <button type="button" wire:click="moveAttributedMonth" wire:loading.attr="disabled" wire:target="moveAttributedMonth"
                            class="rounded border border-gray-300 bg-white px-2 py-1 text-xs hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50">{{ __('settlement.shift.move') }}</button>
                    @endunless
                </div>
                <p class="mt-1 text-[11px] text-gray-400">{{ $shiftLocked ? __('settlement.shift.locked_hint') : __('settlement.shift.hint') }}</p>
            </div>
            @endif
            @endif
        </div>

        {{-- 🚪 게이트 예외 (jin 2026-09-12) — 막히기 전에 「왜 못 만드나」를 먼저 보여준다(§8 #60).
             생성 모드에서만 뜬다. 편집은 게이트를 안 타므로 칩도 안 뜬다. --}}
        @php $pb = $this->panelBlockers; @endphp
        @if($pb)
        @php $pbOverridable = array_diff($pb, \App\Services\SettlementGateOverrideService::OVERRIDABLE) === []; @endphp
        <div class="rounded-lg border {{ $pbOverridable ? 'border-amber-300 bg-amber-50' : 'border-red-300 bg-red-50' }} px-4 py-3">
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="text-xs font-semibold {{ $pbOverridable ? 'text-amber-800' : 'text-red-800' }}">{{ __('settlement.gate.panel_title') }}</span>
                @foreach($pb as $b)
                <span class="badge {{ in_array($b, \App\Services\SettlementGateOverrideService::OVERRIDABLE, true) ? 'badge-amber' : 'badge-red' }}">{{ __('settlement.gate.blocker.'.$b) }}</span>
                @endforeach
            </div>
            @if($pbOverridable)
            <p class="mt-2 text-xs text-amber-700">{{ __('settlement.gate.panel_overridable') }}</p>
            <textarea wire:model="gateReason" rows="2" class="input-base mt-1.5"
                      placeholder="{{ __('settlement.gate.reason_ph') }}"></textarea>
            @error('gateReason')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
            <p class="mt-1.5 text-xs text-amber-700">⚠️ {{ __('settlement.gate.warn_fx') }}</p>
            @else
            <p class="mt-2 text-xs text-red-700">{{ __('settlement.gate.panel_blocked') }}</p>
            @endif
        </div>
        @endif

        {{-- 메모 --}}
        <div>
            <label class="label-base">{{ __('settlement.field_memo') }}</label>
            <textarea wire:model="note" class="input-base" rows="2" placeholder="{{ __('settlement.memo_ph') }}"></textarea>
        </div>

    </div>

    {{-- 푸터 --}}
    <div class="flex items-center justify-end gap-2 border-t px-5 py-4">
        <button wire:click="close"
                class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">
            {{ __('common.cancel') }}
        </button>
        <button wire:click="save" class="btn-primary"
                wire:loading.attr="disabled" wire:target="save">
            <span wire:loading.remove wire:target="save">{{ __('common.save') }}</span>
            <span wire:loading wire:target="save">{{ __('common.saving') }}</span>
        </button>
    </div>

</div>
@endif

</div>
