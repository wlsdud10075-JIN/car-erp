<?php

use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\BuyerCashReceipt;
use App\Models\BuyerDocument;
use App\Models\Consignee;
use App\Models\Country;
use App\Models\FinalPayment;
use App\Models\ReceivableHistory;
use App\Models\SavingsStatus;
use App\Models\Setting;
use App\Models\Vehicle;
use App\Services\BuyerRebindService;
use App\Support\ListFilters;
use App\Support\ListSearch;
use App\Support\SearchTerm;
use App\Support\StackedHeaderSort;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

new #[Layout('components.layouts.app')] class extends Component {
    use WithPagination, WithFileUploads;
    use ListSearch;    // 🔎 검색공용
    use ListFilters;   // 🏷️ 필터칩공용
    use StackedHeaderSort {   // 🔼🔽 헤더정렬공용 (jin 2026-11-22 «헤더가 있는 곳은 전체 적용»)
        clickSort as stackedClickSort;
    }

    /** 헤더 키 → 정렬 선언(`applySortSpec`). 적립금 칸은 계산값이라 따로(`paginateBySavings`). */
    private const SORTABLE = [
        'name' => ['text', 'name'], 'salesman' => ['rel', 'salesmen', 'buyers.salesman_id'],
        'country' => ['rel', 'countries', 'buyers.country_id'], 'email' => ['text', 'contact_email'],
        'phone' => ['text', 'contact_phone'], 'status' => ['col', 'is_active'], 'b2b' => ['col', 'is_b2b_partner'],
    ];

    protected function sortableKeys(): array
    {
        return array_merge(array_keys(self::SORTABLE), ['savings']);
    }

    /**
     * 💳 적립금 칸 정렬 (jin 2026-11-22 «지금 말해준 방식이 나은 것 같아») — **통화별로 묶고 그 안에서 금액순**.
     *    잔액은 저장된 칸이 아니라 원장에서 계산하는 값이고 통화가 섞여 있다(실측 11-22: ssancarerp EUR 105·USD 26, 두 통화를
     *    같이 가진 바이어 1명 / heymanerp EUR 8·USD 2·KRW 1). 환율로 합치지 않는다 — 화면에 보이는 숫자 그대로 줄이 서야 눈으로 확인된다.
     *    겹쳐 누르기 없음(한 칸만) · ▼(큰 것부터) → ▲ → 기본. 적립금 없는 바이어는 방향과 무관하게 뒤.
     */
    public function clickSort(string $col): void
    {
        if ($col !== 'savings' && $this->sortColumn !== 'savings') {
            $this->stackedClickSort($col);

            return;
        }
        if (! $this->sortable($col)) {
            return;
        }
        // 🔽 금액 칸은 **큰 것부터**(▼ → ▲ → 기본) — jin 2026-11-22 «두 번 눌러야 최고 금액이 맨 위로 온다». 글자 칸은 종전대로 ▲ 먼저.
        $toSavings = $col === 'savings';
        if ($this->sortColumn === $col) {
            if ($this->sortDirection === ($toSavings ? 'asc' : 'desc')) {
                $this->resetSort();
            } else {
                $this->setSort($col);   // 방향 뒤집기
            }

            return;
        }
        $this->setSort($col);
        if ($toSavings) {
            $this->sortDirection = 'desc';
        }
    }

    /** 걸린 바이어 전부의 잔액을 한 번에 읽어 줄 세운 뒤, 이 페이지의 바이어만 다시 읽는다. */
    private function paginateBySavings($q): \Illuminate\Pagination\LengthAwarePaginator
    {
        $ids = (clone $q)->pluck('buyers.id')->all();
        $balances = app(\App\Services\SavingsLedger::class)->balancesFor($ids);
        $main = [];      // 바이어 id => [통화, 금액] — 두 통화를 가진 바이어는 금액이 큰 쪽 통화 묶음에
        $holders = [];   // 통화 => 그 통화가 주 통화인 바이어 수
        foreach ($ids as $id) {
            $shown = array_filter($balances[$id] ?? [], fn ($v) => abs((float) $v) >= 0.005);
            if ($shown === []) {
                continue;
            }
            uasort($shown, fn ($a, $b) => abs((float) $b) <=> abs((float) $a));
            $cur = array_key_first($shown);
            $main[$id] = [$cur, (float) $shown[$cur]];
            $holders[$cur] = ($holders[$cur] ?? 0) + 1;
        }
        // 통화 묶음 순서 = 가진 바이어가 많은 통화부터(동수면 통화 코드순) — 방향을 바꿔도 묶음 순서는 그대로, 묶음 안의 금액만 뒤집힌다
        uksort($holders, fn ($a, $b) => $holders[$b] <=> $holders[$a] ?: strcmp($a, $b));
        $rank = array_flip(array_keys($holders));
        $desc = $this->sortDirection === 'desc';
        usort($ids, function ($a, $b) use ($main, $rank, $desc) {
            [$ma, $mb] = [$main[$a] ?? null, $main[$b] ?? null];
            if ($ma === null || $mb === null) {
                return ($ma === null) <=> ($mb === null) ?: $a <=> $b;
            }

            return $rank[$ma[0]] <=> $rank[$mb[0]] ?: ($desc ? $mb[1] <=> $ma[1] : $ma[1] <=> $mb[1]) ?: $a <=> $b;
        });
        $total = count($ids);
        $perPage = max(1, $this->perPage);
        $page = max(1, min((int) $this->getPage(), (int) ceil(max(1, $total) / $perPage)));
        $pageIds = array_slice($ids, ($page - 1) * $perPage, $perPage);
        $rows = (clone $q)->whereIn('buyers.id', $pageIds)->get()->sortBy(fn ($b) => array_search($b->id, $pageIds, true))->values();

        return new \Illuminate\Pagination\LengthAwarePaginator($rows, $total, $perPage, $page, ['path' => request()->url()]);
    }

    protected function applySortKey($q, string $col, string $dir)
    {
        return $this->applySortSpec($q, self::SORTABLE[$col], $dir);
    }

    protected function afterSortChanged(): void
    {
        unset($this->buyers);
        $this->resetPage();
    }


    /** 🔎 검색 대상 — 표에 보이는 칸만(검색공용 ListSearch). */
    protected function searchColumns(): array
    {
        return ['name', 'contact_email', 'contact_name'];
    }

    /** 🏷️ 필터칩 — 행 뱃지와 같은 모양(필터칩공용 ListFilters). */
    protected function filterChips(): array
    {
        return [
            'active' => ['type' => 'single', 'column' => 'is_active', 'options' => [
                '1' => ['label' => __('common.active'), 'class' => 'badge badge-green'],
                '0' => ['label' => __('common.inactive'), 'class' => 'badge badge-gray'],
            ]],
        ];
    }

    #[Url] public int $perPage = 10;
    // 회의확장씬 #2 Phase 3-1 (a) (2026-05-23) — 영업담당자 필터 + 영업담당자별 정렬.
    /** 담당자 미지정 필터 토큰 — 숫자 id 와 안 섞이게 문자열로. */
    public const SALESMAN_NONE = '__none';

    #[Url] public string $salesmanFilter = '';

    // ── 패널 ─────────────────────────────────────────────────────
    public bool   $showPanel  = false;
    public ?int   $editingId  = null;

    // ── 삭제 게이트 (2026-09-24) — 차량이 붙은 바이어는 이관 대상을 고른 뒤 삭제. 판정 = BuyerRebindService.
    public bool   $showDeleteGate = false;
    public ?int   $deleteTargetId = null;
    /** @var array<string,mixed> 모달 표시용(이름·건수) — 모델을 담지 않는다(페이로드) */
    public array  $deleteTargetInfo = [];
    public string $deleteRebindTargetStr = '';

    // ── 기본정보 ──────────────────────────────────────────────────
    public string $name          = '';
    public string $country_id_str = '';
    // 회의확장씬 #5-1 (2026-05-22) — 영업담당자 직접 지정.
    public string $salesman_id_str = '';
    public string $contact_name  = '';
    public string $contact_email = '';
    public string $contact_phone = '';
    public string $passport_id   = '';
    public string $address       = '';
    public string $memo          = '';
    public bool   $is_active     = true;
    // 2026-08-04 jin — 퇴사자 승계 바이어. 사내직원 정산 시 건당 5만원 고정(영구).
    //   정산 금액 직결이라 저장 시 canApprove() 재인가 — [관리] 이상(role 관리·업무관리자·최고관리자·시스템관리자).
    public bool   $is_inherited  = false;
    // 2026-09-08 jin — 내수(국내 판매) 바이어. 이 바이어로 판 차량은 내수정산으로 빠진다.
    public bool   $is_domestic   = false;

    // ── B2B 파트너스 1차 + 포털 2단계 (jin 2026-11-01) — 기획 docs/design/b2b-partners-2026-10-30.md ──
    //   관리대상·계약서·공개지도 동의·API 연동 = 관리 이상(canApprove, 저장 시 재인가 §8 #26). 홈페이지·주소·도시·WhatsApp·사진은 편집 권한자 누구나.
    /** 목록 필터 `?b2b=1` = 관리대상만 — 사이드바 「B2B 파트너스」 메뉴가 이 링크다. */
    #[Url(as: 'b2b')] public string $b2bFilter = '';

    /** 🆕 신규 바이어만(jin 11-12 «신규 뱃지 버튼축으로 필터») — 배지와 같은 기준(Buyer::scopeNewBuyers). ⚠️ 메서드명 ≠ 프로퍼티명(§8 #32) */
    #[Url(as: 'new')] public bool $newOnly = false;

    /** 🏷️ DP/FD 필터 (jin 2026-11-17 «B2B 파트너스에도 DP, FD 뱃지 필터 버튼») — '' · 'DP' · 'FD'. 바이어 지정 또는 그 유형 차량 보유. */
    #[Url(as: 'deal')] public string $dealFilter = '';

    /** 🧾 「클레임 N건」 필터 (jin 2026-11-20) — 인정됐고 아직 쓸 돈이 남은 클레임이 있는 바이어만. 뱃지와 같은 기준(VehicleClaim::scopeOpen). ⚠️ 메서드명 ≠ 프로퍼티명(§8 #32). */
    #[Url(as: 'claim')] public bool $openClaimOnly = false;

    public bool   $is_b2b_partner = false;
    /** 🏷️ 바이어 「DP·FD 진행 중」 — 각각 지정(jin 2026-11-17). 차량 거래 유형(vehicles.deal_type)과 따로. 관리 이상. */
    public bool   $is_dp = false;
    public bool   $is_fd = false;
    /** 🤝 B2B 파트너스 메모(jin 2026-11-26) — 일반 메모와 따로, 목록 B2B 칸에 보인다. 관리 이상. */
    public string $b2b_memo = '';
    public string $website = '';
    public string $office_address = '';
    public string $city = '';
    public string $whatsapp_phone = '';
    public bool   $map_name_public = false;
    public bool   $api_linked = false;
    public $photoUpload = null;
    public bool   $removePhoto = false;
    public ?string $photoUrl = null;

    public $contractUpload = null;
    public string $contract_kind = 'base';
    public string $contract_note = '';
    public ?int   $contractReplaceId = null;
    /** 패널 표시용 계약서 목록(현행 + 이전 버전) — 모델이 아니라 배열(§8 #96-C). */
    public array  $contractList = [];
    // 2026-10-21 jin — 바이어 정산 방식: '' = 기본(담당자 유형) · '50' = 5:5 · '30' = 7:3. 정산액을 바꾸므로 [관리] 이상.
    public string $settlement_ratio_pct_str = '';
    public string $inherited_from_salesman_id_str = '';
    public string $inherited_at  = '';
    // 2026-08-10 jin — 무담보 한도. 담보(선적 전 국내 차량)가 없어도 이 금액까지는 매입해준다.
    //   빈 값·0 = 미설정 → 기존 미수율 게이트 그대로. > 0 = 한도 소진 시 매입 차단.
    //   매입 락을 좌우하므로 저장 시 canApprove() 재인가 + 감사 기록 (is_inherited 와 같은 취급).
    public string $unsecured_limit_krw_str = '';

    //   🔒 바이어별 락 필요입금률(%) — **super 전용**. 빈 문자열 = 미설정(전역값 사용).
    //   ⚠️ '0' 은 유효값이다(= 필요입금 0% = 락 없음). 빈칸과 구분해야 한다 —
    //      0 을 미설정으로 취급하면 일부러 풀어준 바이어가 조용히 전역으로 돌아간다.
    public string $lock_shipping_entry_pct_str = '';

    public string $lock_purchase_registration_pct_str = '';

    // ── 컨사이니 탭 ────────────────────────────────────────────────
    public array  $consigneeList      = [];
    public bool   $showConsigneeForm  = false;
    public ?int   $editConsigneeId    = null;
    public string $cons_name          = '';
    public string $cons_country_id_str = '';
    public string $cons_contact_name  = '';
    public string $cons_contact_email = '';
    public string $cons_contact_phone = '';
    public string $cons_address       = '';
    public string $cons_memo          = '';
    public bool   $cons_is_active     = true;
    // 회의확장씬 #4 (2026-05-22) — Consignee ID 2컬럼 입력
    // ⚠️ cons_id_type 은 입력칸을 없앤 뒤에도 남겨둔다(jin 2026-08-06) — openConsignee 가 기존 값을
    //    읽어 담고 save 가 그대로 되쓰기 때문에, 지우면 기존에 저장된 ID 종류가 null 로 덮인다.
    public string $cons_id_type       = '';
    public string $cons_id_value      = '';
    // deep-interview 2026-05-28 Q1 — EORI/TAX 식별번호.
    public string $cons_eori_number   = '';
    public string $cons_tax_number    = '';

    // ── 적립금 탭 ──────────────────────────────────────────────────
    public array  $balances = [];   // ['USD' => 500.00, ...]
    public array  $txnList  = [];   // recent transactions (array)
    // 통화별 원화 환산 (FIFO 잔여 lot × 적립 시점 환율) — ['USD' => ['krw'=>..,'unrated'=>..], ...]
    public array  $balancesKrw = [];
    // 통화별 잔여 적립분 lot (선입선출 소진 반영) — ['USD' => [[at, remaining, exchange_rate, krw], ...]]
    public array  $lots = [];
    public string $txn_currency = 'USD';
    public string $txn_type     = 'EARNED';
    public string $txn_amount   = '';
    public string $txn_rate     = '';   // 적립 시점 환율 (수기 거래용, 선택)
    public string $txn_note     = '';

    // ── 현금 탭 (jin 2026-09-04) — 기획 docs/design/buyer-cash-ledger.md ────────────
    //   🚫 적립금과 다른 원장이다. 적립금 = 회사가 준 크레딧 / 현금 = 실제로 들어온 돈.
    //   🚨 여기엔 **환율이 없다**. 원화 환산은 판매잔금 행이 계속 담당한다 —
    //      두 곳에서 원화를 만들면 정산 환율이 갈린다.
    /** ['EUR' => ['received'=>, 'allocated'=>, 'remaining'=>], ...] */
    public array  $cashBalances    = [];
    /** 입금 목록(최근 순) + 각 입금의 배분 내역. */
    public array  $cashReceiptList = [];
    public string $cash_currency   = 'USD';
    public string $cash_date       = '';
    public string $cash_amount     = '';
    public string $cash_note       = '';

    /**
     * 수수료 — 남은 현금을 0 으로 터는 통로 (jin 2026-09-08).
     * 바이어가 보낸 돈을 쓰다 보면 **한참 뒤에 송금 수수료가 잡혀** 잔돈이 영영 남는다.
     */
    public array  $cashFeeList     = [];

    public string $fee_currency    = 'USD';

    public string $fee_date        = '';

    public string $fee_amount      = '';

    /** 💳 남은 현금 → 적립금 전환 금액(외화, 통화별) — 비우면 그 통화의 남은 현금 전부(jin 2026-10-01). */
    public array $savings_transfer_amount = [];

    public string $fee_note        = '';

    // 💳 적립금 사용 — 현금 탭 (jin 2026-09-22 «적립금사용을 하는걸 추가하는게 여기다. 같이 미러도 되야 하고»)
    //   저장 경로 = 채권관리 「적립금」 회수와 **같은 행**(ReceivableHistory method=savings) → syncSavingsUsed →
    //   vehicles.savings_used → Vehicle H6 → SavingsStatus USED(vehicle_id) — 판매탭·채권관리·적립금 잔액에 한 번에 미러.
    //   🚫 현금 원장(buyer_cash_*)엔 행을 넣지 않는다 — 적립금은 「회사가 준 크레딧」이라 원장 밖(설계 확정 #1, §8 #83).
    public string $sv_vehicle_id = '';
    public string $sv_amount = '';
    public string $sv_date = '';
    public string $sv_note = '';
    public array $savingsUseBalances = [];   // 통화 => 잔액
    public array $savingsUseVehicles = [];   // 이 바이어의 미수 차량(select)
    public array $savingsUseList = [];       // 사용 이력(USED/REFUND, 차량번호 포함)

    public bool   $showFeeForm     = false;

    // ─────────────────────────────────────────────────────────────

    /**
     * 🏠 이 바이어에게 아직 원화가 아닌 차가 몇 대인가 — 내수 토글 밑 안내용.
     *
     * 저장을 막지 않기로 한 만큼(jin 2026-09-16) 그 상태가 화면에 보여야 한다(SKILLS §8 #60).
     * ⚠️ 신규 등록(편집 중이 아님)이면 붙은 차가 없으므로 0 이다.
     */
    /**
     * 🧾 클레임 탭(jin 2026-11-11, claim-management.md §10) — board 에서 결재가 끝나 넘어온 클레임. 횟수·인정/기각·통화별 확정 금액 합.
     * 적립금과 별도(지표용 기록). 기각 = 0원. 드로어가 열린 바이어 한 명만 계산.
     */
    #[Computed]
    public function buyerClaims(): array
    {
        if (! $this->editingId) {
            return ['rows' => collect(), 'groups' => [], 'count' => 0, 'accepted' => 0, 'declined' => 0, 'sums' => [], 'board_count' => null];
        }
        $rows = \App\Models\VehicleClaim::where('buyer_id', $this->editingId)->orderByDesc('approved_at')->orderByDesc('id')->get();
        $sums = [];
        foreach ($rows->where('result', 'accepted') as $c) {
            $sums[$c->currency] = ($sums[$c->currency] ?? 0) + (float) $c->confirmed_amount;
        }

        // 📦 묶음(jin 11-24) — board 가 한 번에 보낸 N건은 머리 줄 하나(통화 합계)로, 펼치면 차량별 줄. 묶음 없는 건은 한 줄씩.
        $groups = [];
        foreach ($rows as $c) {
            $key = $c->board_bundle_id !== null ? 'b:'.$c->board_bundle_id : 'c:'.$c->id;
            $groups[$key] ??= ['bundle' => $c->board_bundle_id, 'rows' => [], 'total' => 0.0, 'currency' => $c->currency];
            $groups[$key]['rows'][] = $c;
            $groups[$key]['total'] += (float) $c->confirmed_amount;
        }

        return [
            'rows' => $rows,
            'groups' => array_values($groups),
            'count' => $rows->count(),
            'accepted' => $rows->where('result', 'accepted')->count(),
            'declined' => $rows->where('result', 'declined')->count(),
            'sums' => $sums,
            'board_count' => $rows->max('board_buyer_claim_count'),   // board 가 센 누적(아직 안 보낸 것 포함일 수 있다)
        ];
    }

    /** 🧾 클레임 탭의 발생·사용 원장 (jin 2026-11-27) — 계산은 ClaimUsage::ledger 한 곳. 드로어가 열린 바이어 한 명만. */
    #[Computed]
    public function buyerClaimLedger(): array
    {
        return $this->editingId ? \App\Services\ClaimUsage::ledger((int) $this->editingId) : ['balances' => [], 'next' => [], 'months' => [], 'multi' => false];
    }

    #[Computed]
    public function domesticForeignCount(): int
    {
        if (! $this->is_domestic || ! $this->editingId) {
            return 0;
        }

        return \App\Models\Vehicle::where('buyer_id', $this->editingId)
            ->where('currency', '!=', 'KRW')
            ->count();
    }

    /**
     * 회의확장씬 #2 개발예정 Phase 3-1 (c) (2026-05-23) — 바이어 미수금 게이지.
     * 분모: Σ(sale_total_amount × exchange_rate) — SKILLS §13 단일 출처.
     * 분자: Σ(sale_unpaid_amount_krw_cache) — Vehicle saving 훅 자동 갱신.
     * KRW 차량 또는 환율 미입력 차량은 분모·분자 모두 제외 (의미 없는 비율 방지).
     */
    #[Computed]
    public function creditScore(): ?array
    {
        // 🚨 **제안 전용**이다. 여기서 아무것도 저장하지 않는다 — [적용]을 눌러야 입력칸이 채워지고,
        //    그것도 [저장]을 눌러야 DB 로 간다. 자동 반영하면 점수가 조용히 내려가 선적이 막히는데
        //    영업은 이유를 모른다(BuyerCreditScore 주석 참조).
        // ⚠️ 목록에서 부르지 말 것 — 지급 행태가 차량별 집계라 N+1 이다. 편집 패널에서만.
        // 🔓 **열람은 관리 이상**(jin 2026-08-24). 실무자가 「이 바이어가 왜 막혔나」를 못 보면
        //    문의가 전부 시스템관리자에게 몰린다. 고치는 것은 여전히 super 뿐이다.
        if (! $this->editingId || ! auth()->user()?->canViewOperationLogs()) {
            return null;
        }
        $buyer = Buyer::find($this->editingId);

        return $buyer ? \App\Services\BuyerCreditScore::for($buyer) : null;
    }

    /** 권장 락 %를 **입력칸에만** 채운다. 저장은 사람이 [저장]을 눌러야 일어난다. */
    public function applyRecommendedLocks(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);   // 화면 노출은 편의일 뿐 (SKILLS §8 #26)
        $credit = $this->creditScore();
        if (! $credit || ! $credit['available']) {
            return;
        }
        $this->lock_shipping_entry_pct_str = (string) $credit['recommended']['shipping_entry'];
        $this->lock_purchase_registration_pct_str = (string) $credit['recommended']['purchase_registration'];
        $this->dispatch('notify', message: __('buyer.field.lock_applied'), type: 'success');
    }

    #[Computed]
    public function buyerReceivable(): ?array
    {
        if (! $this->editingId) {
            return null;
        }
        $buyer = Buyer::find($this->editingId);
        if (! $buyer) {
            return null;
        }

        // 단일 출처 — Buyer::computeReceivableGauge (매입 게이트와 동일 로직·임계, 숫자 일치 보장).
        //   ⚠️ 무담보 한도를 안 넘기면 화면 숫자와 게이트 판정이 갈린다(게이트는 receivableGauge() 경유).
        return Buyer::computeReceivableGauge(
            $buyer->vehicles()->cars()->with('purchaseBalancePayments')->get(),
            null,
            $buyer->effectiveUnsecuredLimit(),
        );
    }

    /**
     * 2026-07-08 — 바이어 목록 행 배경 게이지(차량관리 동일 방식). 현재 페이지 바이어만 배치 로딩(N+1 방지).
     * 반환: [buyer_id => Buyer::computeReceivableGauge()] (미수 데이터 있는 바이어만).
     */
    #[Computed]
    public function receivableGauges(): array
    {
        // 배치 로더는 Buyer::computeReceivableGaugesFor 단일 출처 — board 읽기 API 도 같은 걸 쓴다.
        //   컬럼 목록·무담보 한도 주입이 두 벌이 되면 화면과 board 숫자가 조용히 갈린다.
        return Buyer::computeReceivableGaugesFor(
            collect($this->buyers->items())->pluck('id')->all()
        );
    }

    /**
     * 2026-05-28 — 바이어별 누적 셀러부담액 (영업 협상 카드 — "우리가 그동안 이만큼 떠안았다").
     * 2026-06-16 — 송금수수료 + 손실(write_off) 합산. 표시는 통합 한 줄, 내역은 건수로만 구분.
     *   · 수수료 = FinalPayment type='fee' confirmed 의 amount_krw 합 (이미 KRW 환산됨)
     *   · 손실   = ReceivableHistory method='write_off' 의 amount × 환율 (KRW 차량은 amount 그대로)
     * 환율 미입력 외화는 KRW 산정 불가 → 제외 (수수료의 amount_krw null 제외와 동일 정책).
     */
    #[Computed]
    public function buyerFees(): ?array
    {
        if (! $this->editingId) {
            return null;
        }

        // 수수료 — 이미 KRW 환산된 amount_krw 합산
        $feeRows = FinalPayment::query()
            ->whereHas('vehicle', fn ($q) => $q->where('buyer_id', $this->editingId))
            ->where('type', 'fee')
            ->whereNotNull('confirmed_at')
            ->get(['amount_krw']);
        $feeKrw = (int) $feeRows->sum('amount_krw');
        $feeCount = $feeRows->count();

        // 손실(셀러부담) — 차량 통화 × 환율로 KRW 환산
        $woRows = ReceivableHistory::query()
            ->where('method', 'write_off')
            ->whereHas('vehicle', fn ($q) => $q->where('buyer_id', $this->editingId))
            ->with('vehicle:id,currency,exchange_rate')
            ->get();
        $woKrw = 0;
        $woCount = 0;
        foreach ($woRows as $r) {
            $v = $r->vehicle;
            if (! $v) {
                continue;
            }
            $krw = $v->currency === 'KRW'
                ? (float) $r->amount
                : (float) $r->amount * (float) ($v->exchange_rate ?? 0);
            if ($krw <= 0) {
                continue;   // 환율 미입력 외화 → 제외
            }
            $woKrw += $krw;
            $woCount++;
        }

        $totalKrw = $feeKrw + (int) $woKrw;
        if ($totalKrw <= 0) {
            return null;
        }

        return [
            'total_krw' => $totalKrw,
            'fee_count' => $feeCount,
            'wo_count' => $woCount,
            'count' => $feeCount + $woCount,
        ];
    }


    public function toggleNewOnly(): void
    {
        $this->newOnly = ! $this->newOnly;
        unset($this->buyers, $this->newBuyerCount);
        $this->resetPage();
    }

    public function toggleOpenClaimOnly(): void
    {
        $this->openClaimOnly = ! $this->openClaimOnly;
        unset($this->buyers, $this->openClaimBuyerCount);
        $this->resetPage();
    }

    /** 칩 숫자 = 지금 조건(이 칩 제외)에서 쓸 돈이 남은 클레임이 있는 바이어 수 — 0 이면 칩을 안 그린다. */
    #[Computed]
    public function openClaimBuyerCount(): int
    {
        return $this->buyerQuery()->whereHas('claims', fn ($q) => $q->open())->count();
    }

    /** 🏷️ DP/FD 버튼 — 같은 걸 다시 누르면 해제. ⚠️ 메서드명 ≠ 프로퍼티명(§8 #32). */
    public function toggleDealFilter(string $type): void
    {
        $this->dealFilter = ($this->dealFilter === $type || ! in_array($type, ['DP', 'FD'], true)) ? '' : $type;
        unset($this->buyers, $this->newBuyerCount, $this->dealBuyerCounts);
        $this->resetPage();
    }

    /** 버튼 숫자 = 지금 조건(DP/FD 버튼만 빼고)에서 그 유형 바이어 수 — 목록 조건과 같은 판정(buyerQuery). */
    #[Computed]
    public function dealBuyerCounts(): array
    {
        $keep = $this->dealFilter;
        $out = [];
        foreach (['DP', 'FD'] as $t) {
            $this->dealFilter = $t;
            $out[$t] = $this->buyerQuery()->when($this->newOnly, fn ($q) => $q->newBuyers())->count();
        }
        $this->dealFilter = $keep;

        return $out;
    }

    /** 버튼 숫자 = 지금 조건(이 버튼 제외)에서 신규 바이어 수 */
    #[Computed]
    public function newBuyerCount(): int
    {
        return $this->buyerQuery()->newBuyers()->count();
    }

    public function updatedPerPage(): void
    {
        if (! in_array($this->perPage, [10, 30, 50, 100], true)) {
            $this->perPage = 10;
        }
        $this->resetPage();
    }

    /**
     * 💳 목록 「적립금」 열 (jin 2026-11-09 «바이어명/담당자/국가/이메일 헤더에 적립금 헤더») — 이 페이지 바이어들의
     * 통화별 최신 잔액을 한 번에 뽑는다(`SavingsLedger::balancesFor`, 쿼리 2개·N+1 ✗). 숫자는 적립금 탭·포털과 같은 함수.
     *
     * @return array<int, array<string, float>> buyer_id => [currency => balance]
     */
    #[Computed]
    public function savingsBalances(): array
    {
        return app(\App\Services\SavingsLedger::class)->balancesFor($this->buyers->pluck('id')->all());
    }

    #[Computed]
    public function buyers()
    {
        $q = $this->buyerQuery()
            ->when($this->newOnly, fn ($q) => $q->newBuyers())
            ->when($this->openClaimOnly, fn ($q) => $q->whereHas('claims', fn ($c) => $c->open()))
            ->with(['country', 'salesman'])
            // 🏷️ DP/FD 는 차량(거래)에 있다 — 바이어 목록은 **센 개수**만(요청서 02 ↔ 03 모순을 이렇게 닫음, 출처 하나).
            ->withCount([
                'vehicles as dp_count' => fn ($q) => $q->where('deal_type', 'DP'),
                'vehicles as fd_count' => fn ($q) => $q->where('deal_type', 'FD'),
                'claims as open_claim_count' => fn ($q) => $q->open(),   // 🧾 「클레임 N건」 뱃지 (jin 2026-11-20)
            ]);
        if ($this->sortColumn === 'savings') {
            return $this->paginateBySavings($q);
        }

        return $q
            // 회의확장씬 #2 (2026-05-23) — 영업담당자별 그룹 정렬 (담당자별 묶음 + 이름순).
            // 🔼🔽 헤더를 눌렀으면 그 순서, 아니면 종전 기본(담당자별 묶음 + 이름순).
            ->when(! $this->isDefaultSort(), fn ($q) => $this->applyStackedSort($q), fn ($q) => $q
                ->orderByRaw('salesman_id IS NULL ASC')   // NULL 마지막
                ->orderBy('salesman_id')
                ->orderBy('name')
                // 동점 tie-break (jin 2026-09-11) — 정렬키가 같은 행의 순서는 DB 가 안 정해 준다.
                //   페이지네이션에서 같은 행이 두 페이지에 나오거나 통째로 빠질 수 있다(SKILLS §8 #92).
                ->orderBy('id'))
            ->paginate($this->perPage);
    }

    /** 목록 조건(권한 범위·담당자·B2B·검색) — 목록과 「신규」 버튼 숫자가 같이 쓴다(갈리면 숫자와 목록이 어긋난다) */
    private function buyerQuery()
    {
        // 회의확장씬 #11 + #2 (2026-05-22) — 영업/[관리] 본인 바이어 솔팅.
        // E-2 보강 (2026-05-22) — buyers.salesman_id 직접 관계 우선 + vehicles 간접 fallback (운영 호환).
        //   - 직접: buyer.salesman_id IN ids
        //   - 간접 fallback: vehicle.salesman_id IN ids (기존 운영 데이터 — buyer.salesman_id NULL row 호환)
        //   - 운영자가 UI 에서 buyer.salesman_id 일괄 입력하면 자연스럽게 직접 관계로 수렴
        // admin/super: 전체 (분기 X)
        $user = auth()->user();
        $restrictToOwnSalesman = $user && ! $user->isAdmin() && ! $user->isManager() && $user->role === '영업';
        $restrictToManagerScope = $user && ! $user->isAdmin() && ! $user->isManager() && $user->role === '관리';
        $managerScopeSalesmanIds = $restrictToManagerScope ? $user->getSubordinateSalesmanIds() : [];

        return Buyer::query()
            ->when($this->b2bFilter === '1' && Setting::b2bPartnersEnabled(), fn ($q) => $q->where('is_b2b_partner', true))
            // 🏷️ DP/FD — 바이어가 그 유형으로 지정됐거나 그 유형 차량이 있는 바이어(둘 중 하나만 된 것도 보여야 맞춰 볼 수 있다).
            ->when(in_array($this->dealFilter, ['DP', 'FD'], true) && Setting::b2bPartnersEnabled(), fn ($q) => $q->where(fn ($q2) => $q2
                ->where($this->dealFilter === 'DP' ? 'is_dp' : 'is_fd', true)
                ->orWhereHas('vehicles', fn ($q3) => $q3->where('deal_type', $this->dealFilter))
            ))
            ->when($restrictToOwnSalesman, fn ($q) => $q->where(fn ($q2) => $q2
                ->where('salesman_id', $user->ownSalesmanScopeId())
                ->orWhereHas('vehicles', fn ($q3) => $q3->where('salesman_id', $user->ownSalesmanScopeId()))
            ))
            ->when($restrictToManagerScope, fn ($q) => $q->where(fn ($q2) => $q2
                ->whereIn('salesman_id', $managerScopeSalesmanIds)
                ->orWhereHas('vehicles', fn ($q3) => $q3->whereIn('salesman_id', $managerScopeSalesmanIds))
            ))
            // 담당자 필터 — `__none` 은 **미지정만**(jin 2026-08-27). 숫자 id 와 섞이지 않는 토큰이라
            //   누가 나중에 바이어를 그 id 로 넣어도 충돌하지 않는다.
            //   퍼사 승계 뒤에 「주인 없는 바이어」를 찾는 자리다 — 안 보이면 영영 남는다.
            ->when($this->salesmanFilter === self::SALESMAN_NONE, fn ($q) => $q->whereNull('salesman_id'))
            ->when($this->salesmanFilter !== '' && $this->salesmanFilter !== self::SALESMAN_NONE,
                fn ($q) => $q->where('salesman_id', $this->salesmanFilter))
            ->tap(fn ($q) => $this->applySearch($q))
            ->tap(fn ($q) => $this->applyChipFilters($q));
    }

    // 회의확장씬 #5-1 (2026-05-22) — 바이어 폼 영업담당자 select 옵션.
    // 영업 role 본인은 자동 채움. [관리] 본인 담당 영업만 노출 (vehicles/index salesmen() 패턴 차용).
    #[Computed]
    public function salesmen()
    {
        $q = \App\Models\Salesman::where('is_active', true)->sales()->orderBy('name');   // sales() = 검차직원 제외(월정산 v3)

        $user = auth()->user();
        if ($user && ! $user->isAdmin() && ! $user->isManager() && $user->role === '관리') {
            $q->whereIn('id', $user->getSubordinateSalesmanIds());
        }

        return $q->get(['id', 'name']);
    }

    #[Computed]
    public function countries()
    {
        return Country::orderBy('name')->get();
    }

    // ── 패널 열기/닫기 ────────────────────────────────────────────
    public function openCreate(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->editingId = null;
        $this->showPanel = true;
    }

    public function openEdit(int $id): void
    {
        $buyer = Buyer::findOrFail($id);
        $this->editingId     = $id;
        $this->name          = $buyer->name;
        $this->country_id_str = $buyer->country_id ? (string)$buyer->country_id : '';
        $this->salesman_id_str = $buyer->salesman_id ? (string) $buyer->salesman_id : '';
        $this->contact_name  = $buyer->contact_name  ?? '';
        $this->contact_email = $buyer->contact_email ?? '';
        $this->contact_phone = $buyer->contact_phone ?? '';
        $this->passport_id   = $buyer->passport_id   ?? '';
        $this->address       = $buyer->address       ?? '';
        $this->memo          = $buyer->memo          ?? '';
        $this->is_active     = $buyer->is_active;
        $this->is_inherited  = (bool) $buyer->is_inherited;
        $this->is_domestic   = (bool) $buyer->is_domestic;
        $this->is_b2b_partner = (bool) $buyer->is_b2b_partner;
        $this->is_dp = (bool) $buyer->is_dp;
        $this->is_fd = (bool) $buyer->is_fd;
        $this->b2b_memo = $buyer->b2b_memo ?? '';
        $this->website = $buyer->website ?? '';
        $this->office_address = $buyer->office_address ?? '';
        $this->city = $buyer->city ?? '';
        $this->whatsapp_phone = $buyer->whatsapp_phone ?? '';
        $this->map_name_public = (bool) $buyer->map_name_public;
        $this->api_linked = (bool) $buyer->api_linked;
        $this->photoUpload = null;
        $this->removePhoto = false;
        $this->photoUrl = $buyer->photo_path ? \App\Support\VehicleDocUrl::for($buyer->photo_path) : null;
        $this->contractUpload = null;
        $this->contract_kind = 'base';
        $this->contract_note = '';
        $this->contractReplaceId = null;
        $this->settlement_ratio_pct_str = $buyer->settlement_ratio_pct === null ? '' : (string) $buyer->settlement_ratio_pct;
        $this->inherited_from_salesman_id_str = $buyer->inherited_from_salesman_id ? (string) $buyer->inherited_from_salesman_id : '';
        $this->inherited_at  = $buyer->inherited_at?->format('Y-m-d') ?? '';
        $this->unsecured_limit_krw_str = ($buyer->unsecured_limit_krw ?? 0) > 0
            ? number_format((int) $buyer->unsecured_limit_krw) : '';
        // NULL 만 빈칸. 0 은 '0' 으로 실어야 "락 없음"이 화면에서 살아난다.
        $this->lock_shipping_entry_pct_str = $buyer->lock_shipping_entry_pct !== null
            ? (string) $buyer->lock_shipping_entry_pct : '';
        $this->lock_purchase_registration_pct_str = $buyer->lock_purchase_registration_pct !== null
            ? (string) $buyer->lock_purchase_registration_pct : '';

        $this->loadConsignees($id);
        $this->loadContracts($id);
        $this->loadSavings($id);
        $this->loadCash($id);
        $this->showPanel = true;
    }

    public function close(): void
    {
        $this->resetValidation();
        $this->showPanel = false;
        $this->editingId = null;
        $this->showConsigneeForm = false;
    }

    // ── 바이어 저장 ───────────────────────────────────────────────
    public function save(): void
    {
        $this->validate([
            'name' => 'required|string|max:100',
            // 회의확장씬 #5-1 (2026-05-22) — 영업담당자 nullable + exists 검증.
            'salesman_id_str' => 'nullable|integer|exists:salesmen,id',
            'inherited_from_salesman_id_str' => 'nullable|integer|exists:salesmen,id',
            'inherited_at' => 'nullable|date',
            // 포털 2단계 칸 (jin 2026-11-01)
            'website' => 'nullable|string|max:200',
            'office_address' => 'nullable|string|max:200',
            'city' => 'nullable|string|max:100',
            'whatsapp_phone' => 'nullable|string|max:30',
            'photoUpload' => 'nullable|image|max:4096',
            'b2b_memo' => 'nullable|string|max:2000',
        ]);

        // 영업 role 신규 등록 시 본인 salesman 자동 채움 (vehicles/index L1240~1241 패턴 대칭).
        $user = auth()->user();
        if ($this->salesman_id_str === '' && ! $this->editingId
            && $user && ! $user->isAdmin() && ! $user->isManager() && $user->role === '영업' && $user->salesman) {
            $this->salesman_id_str = (string) $user->salesman->id;
        }

        $data = [
            'name'          => $this->name,
            'country_id'    => $this->country_id_str !== '' ? (int) $this->country_id_str : null,
            'salesman_id'   => $this->salesman_id_str !== '' ? (int) $this->salesman_id_str : null,
            'contact_name'  => $this->contact_name  ?: null,
            'contact_email' => $this->contact_email ?: null,
            'contact_phone' => $this->contact_phone ?: null,
            'passport_id'   => $this->passport_id   ?: null,
            'address'       => $this->address       ?: null,
            'memo'          => $this->memo           ?: null,
            'is_active'     => $this->is_active,
            // 포털 2단계 — 지도·카드 재료. 빈칸은 null(포털이 「없음」으로 읽는다).
            'website'       => trim($this->website) ?: null,
            'office_address' => trim($this->office_address) ?: null,
            'city'          => trim($this->city) ?: null,
            'whatsapp_phone' => trim($this->whatsapp_phone) ?: null,
        ];

        // 승계 표시는 정산액(건당 5만)을 바꾸므로 화면 노출과 별개로 저장 시점 재인가 (SKILLS §8 #26).
        if ($user?->canApprove()) {
            $data['is_inherited'] = $this->is_inherited;
            $data['inherited_from_salesman_id'] = $this->is_inherited && $this->inherited_from_salesman_id_str !== ''
                ? (int) $this->inherited_from_salesman_id_str : null;
            // 해제 시 부속 정보도 함께 비운다 — "승계 ON 일 때만 원담당자·승계일 존재" 불변식.
            $data['inherited_at'] = $this->is_inherited && $this->inherited_at !== '' ? $this->inherited_at : null;

            // 내수 지정도 정산 공식을 통째로 바꾸므로 승계와 같은 무게로 재인가한다 (SKILLS §8 #26).
            //   🔀 2026-09-16 (jin) — 「원화 아닌 차가 있으면 저장 차단」을 걷어냈다.
            //      실제 작업 순서가 «먼저 내수로 묶고 통화는 나중에» 라서 막으면 그 순서가 불가능해진다.
            //      숫자는 정산 박제(`Vehicle::isDomesticSettlement`)가 지킨다 — 통화가 외화인 채로
            //      정산이 나면 일반(수출) 공식으로 떨어지지, 외화를 원화로 오인하지 않는다.
            //      🚫 여기에 다시 막지 말 것. 대신 아래 화면이 몇 대가 남았는지 말한다.
            $data['is_domestic'] = $this->is_domestic;
            // 🤝 B2B 파트너스 관리대상·API 연동 표시 (공개지도 동의 칸은 11-03 제거 — 불러온 값을 그대로 다시 저장) — 관리 이상(요청서 05 「지정 담당자」, jin 11-01 «관리 이상»).
            if (Setting::b2bPartnersEnabled()) {   // 꺼진 회사에선 칸이 안 보이니 값도 안 건드린다
                $data['is_b2b_partner'] = $this->is_b2b_partner;
                $data['is_dp'] = $this->is_dp;   // 🏷️ DP·FD 진행 중(jin 11-17) — 같은 권한(관리 이상)
                $data['is_fd'] = $this->is_fd;
                $data['b2b_memo'] = trim($this->b2b_memo) ?: null;   // 🤝 B2B 메모(jin 11-26) — 같은 권한(관리 이상)
            }
            $data['map_name_public'] = $this->map_name_public;
            $data['api_linked'] = $this->api_linked;
            // 🤝 바이어 정산 방식 — 선택지 밖 값은 기본으로(§8 #26 프로퍼티 주입 방어). karaba 는 화면도 저장도 없다.
            if (! \App\Models\Setting::isKaraba()) {
                $pct = (int) $this->settlement_ratio_pct_str;
                $data['settlement_ratio_pct'] = array_key_exists($pct, Buyer::SETTLEMENT_RATIO_OPTIONS) ? $pct : null;
            }
        }

        // 💳 무담보 한도 — **업무관리자 이상**(manager·admin·super, jin 2026-09-29). 화면 노출은 편의일 뿐이라 저장 시 재인가(SKILLS §8 #26).
        //   08-21 엔 락 % 와 같은 무게로 super 전용이었으나, 실무 요청이 전부 시스템관리자에게 몰려 되돌렸다.
        //   자기 락을 자기가 푸는 문제는 남는다 — 감사로그(아래)가 유일한 견제다. 락 % 는 그대로 super 전용.
        //   🚫 canApprove() 를 쓰지 말 것 — role=관리 일반 사용자까지 열린다(요청 범위 밖).
        //   빈 값은 null(미설정). 0 을 넣어도 hasUnsecuredLimit() 이 false 라 기존 동작.
        if ($user?->canAccessAdmin()) {
            $limit = (int) preg_replace('/[^0-9]/', '', $this->unsecured_limit_krw_str);
            $data['unsecured_limit_krw'] = $limit > 0 ? $limit : null;
        }

        // 🔒 락 기준선 — **super 전용** (jin 2026-08-21). 화면 노출은 편의일 뿐이라 저장 시 재인가(SKILLS §8 #26).
        //   실무자가 자기가 막히면 자기가 푸는 걸 막는 게 이 권한 분리의 목적이다.
        if ($user?->isSuperAdmin()) {
            // 🚨 빈칸만 null(미설정). '0' 은 유효값(필요입금 0% = 락 없음)이라 그대로 저장한다.
            foreach ([
                'lock_shipping_entry_pct' => $this->lock_shipping_entry_pct_str,
                'lock_purchase_registration_pct' => $this->lock_purchase_registration_pct_str,
            ] as $column => $raw) {
                $raw = trim($raw);
                $data[$column] = $raw === '' ? null : max(0, min(100, (int) $raw));
            }
        }

        if ($this->editingId) {
            $buyer = Buyer::findOrFail($this->editingId);
            $wasInherited = (bool) $buyer->is_inherited;
            $wasInheritedFrom = $buyer->inherited_from_salesman_id;
            $wasDomestic = (bool) $buyer->is_domestic;
            $wasB2b = (bool) $buyer->is_b2b_partner;
            $wasDeal = ['is_dp' => (bool) $buyer->is_dp, 'is_fd' => (bool) $buyer->is_fd];
            $wasMapPublic = (bool) $buyer->map_name_public;
            $wasRatio = $buyer->settlement_ratio_pct;
            $wasLimit = (int) ($buyer->unsecured_limit_krw ?? 0);
            $wasLocks = [
                'lock_shipping_entry_pct' => $buyer->lock_shipping_entry_pct,
                'lock_purchase_registration_pct' => $buyer->lock_purchase_registration_pct,
            ];
            $buyer->update($data);
            // 승계 표시는 정산액(건당 5만)을 바꾸므로 변경 이력을 남긴다 (Buyer 엔 감사 훅이 없어 여기서 직접).
            if (array_key_exists('is_inherited', $data) && $wasInherited !== $this->is_inherited) {
                \App\Models\AuditLog::recordChange($buyer, 'is_inherited', $wasInherited, $this->is_inherited);
            }
            // 「승계 전 담당자」도 건당액을 바꾼다 — 그 사람의 정산은 승계 단가(5만)가 아니다(Settlement::isInheritedBuyerDeal).
            //   2026-12-04: 지급 뒤 이 칸이 바뀌어 2차 마감 때 +50,000 이월이 났는데 언제 누가 바꿨는지 기록이 없었다(값 = 영업담당자 번호).
            if (array_key_exists('inherited_from_salesman_id', $data) && (int) $wasInheritedFrom !== (int) $data['inherited_from_salesman_id']) {
                \App\Models\AuditLog::recordChange($buyer, 'inherited_from_salesman_id', $wasInheritedFrom, $data['inherited_from_salesman_id']);
            }
            // 내수 지정은 그 바이어로 파는 모든 차의 정산 공식을 바꾼다 — 누가 언제 켰는지 남긴다.
            if (array_key_exists('is_domestic', $data) && $wasDomestic !== $this->is_domestic) {
                \App\Models\AuditLog::recordChange($buyer, 'is_domestic', $wasDomestic, $this->is_domestic);
            }
            // B2B 관리대상·공개지도 동의 — 누가 언제 켰는지(요청서 05 「변경자·변경일 기록」). Buyer 엔 감사 훅이 없어 여기서 직접.
            if (array_key_exists('is_b2b_partner', $data) && $wasB2b !== $this->is_b2b_partner) {
                \App\Models\AuditLog::recordChange($buyer, 'is_b2b_partner', $wasB2b, $this->is_b2b_partner, 'b2b_partner_toggled');
            }
            // 🏷️ DP·FD 진행 중 — 누가 언제 켰는지(계약 시점 확인용)
            foreach ($wasDeal as $col => $was) {
                if (array_key_exists($col, $data) && $was !== (bool) $data[$col]) {
                    \App\Models\AuditLog::recordChange($buyer, $col, $was, (bool) $data[$col], 'buyer_deal_flag_toggled');
                }
            }
            if (array_key_exists('map_name_public', $data) && $wasMapPublic !== $this->map_name_public) {
                \App\Models\AuditLog::recordChange($buyer, 'map_name_public', $wasMapPublic, $this->map_name_public);
            }
            // 바이어 정산 방식은 그 바이어로 생길 정산의 비율을 바꾼다 — 누가 언제 골랐는지 남긴다.
            if (array_key_exists('settlement_ratio_pct', $data) && $wasRatio !== $data['settlement_ratio_pct']) {
                \App\Models\AuditLog::recordChange($buyer, 'settlement_ratio_pct', $wasRatio, $data['settlement_ratio_pct']);
            }
            // 무담보 한도는 매입 락 기준선이라 변경 이력 필수 — 누가 언제 얼마로 올렸는지가 감사 핵심.
            if (array_key_exists('unsecured_limit_krw', $data) && $wasLimit !== (int) ($data['unsecured_limit_krw'] ?? 0)) {
                \App\Models\AuditLog::recordChange($buyer, 'unsecured_limit_krw', $wasLimit, (int) ($data['unsecured_limit_krw'] ?? 0));
            }
            // 🔒 락 기준선 변경은 **유일한 견제 수단**이다 — super 전용이라 사유 입력은 두지 않고 기록만 남긴다.
            //   Buyer 엔 감사 훅이 없어(AUDITED_COLUMNS 대상 아님) 여기서 직접 남겨야 한다.
            //   ⚠️ 0 ↔ null 은 뜻이 완전히 다르다(락 없음 vs 전역값) → 느슨한 비교로 뭉개지 말 것.
            foreach (['lock_shipping_entry_pct', 'lock_purchase_registration_pct'] as $column) {
                if (array_key_exists($column, $data) && $wasLocks[$column] !== $data[$column]) {
                    \App\Models\AuditLog::recordChange($buyer, $column, $wasLocks[$column], $data[$column]);
                }
            }
        } else {
            $buyer = Buyer::create($data);
            $this->editingId = $buyer->id;
        }
        $this->applyPhoto($buyer);

        unset($this->buyers);
        // 2026-07-09 jin — 등록/저장 시 시각 피드백 + 패널 자동 닫기 (사용자등록 패턴 대칭, session flash 불안정 제거).
        $this->close();
        $this->dispatch('notify', message: __('buyer.saved'), type: 'success');
    }

    /**
     * 삭제 — 바이어 삭제 가드 (jin 2026-09-23 → 2026-09-24, SKILLS §8 #110).
     *   돈(적립금·현금·이체)이 붙어 있으면 차단 토스트. 차량이 붙어 있으면 「이관 후 삭제」 모달. 둘 다 없으면 바로 삭제.
     *   모델 `Buyer::deleting` 이 같은 판정을 한 번 더 던지므로(DomainException) 여기 분기를 지워도 조용히 지워지진 않는다.
     */
    public function delete(int $id): void
    {
        // (나) jin 2026-09-26 — 삭제·이관은 관리 role·업무관리자·최고관리자·시스템관리자만(canApprove). 버튼도 같은 조건으로 숨긴다.
        abort_unless(auth()->user()?->canApprove(), 403, __('buyer.delete_gate.no_permission'));
        $buyer = Buyer::findOrFail($id);
        $refs = BuyerRebindService::references($buyer);

        if ($refs['money']['total'] > 0 || $refs['vehicles']['total'] > 0) {
            if (! BuyerRebindService::canRebind($buyer)) {
                $this->dispatch('notify', message: BuyerRebindService::blockReason($buyer), type: 'error');

                return;
            }
            $this->deleteTargetId = $id;
            $this->deleteTargetInfo = [
                'name' => $buyer->name,
                'count' => $refs['vehicles']['total'],
                'sale' => $refs['vehicles']['buyer_id'],
                'export' => $refs['vehicles']['export_buyer_id'],
                'bl' => $refs['vehicles']['bl_buyer_id'],
                'consignees' => $refs['consignees'],
            ];
            $this->deleteRebindTargetStr = '';
            $this->resetErrorBag(['deleteRebindTargetStr']);
            $this->showDeleteGate = true;

            return;
        }

        $this->performBuyerDelete($buyer, null);
    }

    /** 이관 대상 후보 — 삭제 대상 자신을 뺀 살아있는 바이어. `<select>` 라 SearchRequiresButtonTest 무관. */
    #[Computed]
    public function rebindCandidates()
    {
        return Buyer::query()->where('id', '!=', (int) $this->deleteTargetId)->orderBy('name')->get(['id', 'name']);
    }

    /** 「이관 후 삭제」 확정 — 차량 3컬럼 + 컨사이니를 넘기고 삭제(한 트랜잭션). */
    public function confirmDeleteWithRebind(): void
    {
        if (! $this->deleteTargetId) {
            return;
        }
        abort_unless(auth()->user()?->canApprove(), 403, __('buyer.delete_gate.no_permission'));
        $this->validate(['deleteRebindTargetStr' => ['required', 'integer', 'exists:buyers,id']], [
            'deleteRebindTargetStr.required' => __('buyer.delete_gate.rebind_required'),
            'deleteRebindTargetStr.exists' => __('buyer.delete_gate.target_deleted'),
        ]);

        $buyer = Buyer::findOrFail($this->deleteTargetId);
        $target = Buyer::findOrFail((int) $this->deleteRebindTargetStr);   // 살아있는 바이어만(글로벌 스코프)
        $this->performBuyerDelete($buyer, $target);
    }

    public function cancelDeleteGate(): void
    {
        $this->showDeleteGate = false;
        $this->deleteTargetId = null;
        $this->deleteTargetInfo = [];
        $this->deleteRebindTargetStr = '';
        $this->resetErrorBag(['deleteRebindTargetStr']);
        unset($this->rebindCandidates);
    }

    private function performBuyerDelete(Buyer $buyer, ?Buyer $rebindTo): void
    {
        try {
            $plan = null;
            DB::transaction(function () use ($buyer, $rebindTo, &$plan) {
                if ($rebindTo) {
                    $plan = BuyerRebindService::rebind($buyer, $rebindTo, apply: true);
                }
                $buyer->delete();   // 이관 뒤엔 참조 0 → Buyer::deleting 가드 통과
            });
        } catch (\DomainException $e) {
            $this->dispatch('notify', message: $e->getMessage(), type: 'error');

            return;
        }

        if ($this->editingId === $buyer->id) {
            $this->close();
        }
        $this->cancelDeleteGate();
        unset($this->buyers);
        $this->dispatch('notify', type: 'success', message: $plan
            ? __('buyer.delete_gate.rebound', ['count' => count($plan['vehicles']), 'consignees' => $plan['consignees'], 'target' => $rebindTo->name])
            : __('buyer.deleted'));
    }

    // ── 컨사이니 ──────────────────────────────────────────────────
    private function loadConsignees(int $buyerId): void
    {
        $this->consigneeList = Consignee::where('buyer_id', $buyerId)
            ->with('country')
            ->orderBy('name')
            ->get()
            ->map(fn($c) => [
                'id'            => $c->id,
                'name'          => $c->name,
                'country_name'  => $c->country?->name ?? '-',
                'contact_name'  => $c->contact_name ?? '',
                'contact_email' => $c->contact_email ?? '',
                'is_active'     => $c->is_active,
            ])
            ->toArray();
    }

    public function openConsigneeForm(?int $id = null): void
    {
        $this->editConsigneeId = $id;
        if ($id) {
            $c = Consignee::findOrFail($id);
            $this->cons_name           = $c->name;
            $this->cons_country_id_str = $c->country_id ? (string)$c->country_id : '';
            $this->cons_id_type        = $c->id_type      ?? '';
            $this->cons_id_value       = $c->id_value     ?? '';
            $this->cons_eori_number    = $c->eori_number  ?? '';
            $this->cons_tax_number     = $c->tax_number   ?? '';
            $this->cons_contact_name   = $c->contact_name  ?? '';
            $this->cons_contact_email  = $c->contact_email ?? '';
            $this->cons_contact_phone  = $c->contact_phone ?? '';
            $this->cons_address        = $c->address       ?? '';
            $this->cons_memo           = $c->memo          ?? '';
            $this->cons_is_active      = $c->is_active;
        } else {
            $this->cons_name = $this->cons_country_id_str = $this->cons_contact_name
                = $this->cons_contact_email = $this->cons_contact_phone
                = $this->cons_address = $this->cons_memo
                = $this->cons_id_type = $this->cons_id_value
                = $this->cons_eori_number = $this->cons_tax_number = '';
            $this->cons_is_active = true;
        }
        $this->showConsigneeForm = true;
    }

    public function closeConsigneeForm(): void
    {
        $this->showConsigneeForm = false;
        $this->editConsigneeId = null;
        // 현금 탭 — 신규 등록 패널을 열 때 직전 바이어의 입금이 남아 보이면 안 된다.
        $this->cashBalances = $this->cashReceiptList = $this->cashFeeList = [];
        $this->cash_amount = $this->cash_note = '';
        $this->cash_currency = 'USD';
        $this->cash_date = now()->toDateString();
        $this->fee_amount = $this->fee_note = '';
        $this->fee_currency = 'USD';
        $this->fee_date = now()->toDateString();
        $this->showFeeForm = false;
    }

    public function saveConsignee(): void
    {
        // ID 종류 선택은 화면에서 제거(jin 2026-08-06) — 검증도 id_value 만 본다.
        // attribute 라벨은 lang/{ko,en}/validation.php attributes 전역 맵에서 해석 (양쪽 언어 대응).
        $this->validate([
            'cons_name' => 'required|string|max:100',
            'cons_id_value' => 'nullable|string|max:50',
        ]);

        if (! $this->editingId) {
            $this->addError('cons_name', '바이어를 먼저 저장해주세요.');

            return;
        }

        $data = [
            'buyer_id'      => $this->editingId,
            'name'          => $this->cons_name,
            'country_id'    => $this->cons_country_id_str !== '' ? (int) $this->cons_country_id_str : null,
            'id_type'       => $this->cons_id_type  ?: null,
            'id_value'      => $this->cons_id_value ?: null,
            'eori_number'   => $this->cons_eori_number ?: null,
            'tax_number'    => $this->cons_tax_number  ?: null,
            'contact_name'  => $this->cons_contact_name  ?: null,
            'contact_email' => $this->cons_contact_email ?: null,
            'contact_phone' => $this->cons_contact_phone ?: null,
            'address'       => $this->cons_address       ?: null,
            'memo'          => $this->cons_memo          ?: null,
            'is_active'     => $this->cons_is_active,
        ];

        if ($this->editConsigneeId) {
            Consignee::findOrFail($this->editConsigneeId)->update($data);
        } else {
            Consignee::create($data);
        }

        $this->loadConsignees($this->editingId);
        $this->closeConsigneeForm();
        $this->dispatch('notify', message: __('buyer.cons.saved'), type: 'success');
    }

    public function deleteConsignee(int $id): void
    {
        Consignee::findOrFail($id)->delete();
        if ($this->editingId) $this->loadConsignees($this->editingId);
        $this->dispatch('notify', message: __('buyer.cons.deleted'), type: 'success');
    }

    // ── 적립금 ────────────────────────────────────────────────────
    private function loadSavings(int $buyerId): void
    {
        // 선입선출 원장 (jin 2026-07-29) — 환율은 적립 시점 값. SavingsLedger 단일 출처.
        $ledger = app(\App\Services\SavingsLedger::class);
        // 통화별 최신 잔액 — 2026-11 ③ 부터 board 포털(/by-buyer·/buyers/{id}/savings)과 같은 함수(§8 #44 복사 금지).
        $this->balances = $ledger->balances($buyerId);
        $this->balancesKrw = [];
        $this->lots = [];
        $details = [];
        foreach (array_keys($this->balances) as $cur) {
            $this->balancesKrw[$cur] = $ledger->balanceKrw($buyerId, $cur);
            $this->lots[$cur] = $ledger->lots($buyerId, $cur)
                ->reject(fn ($l) => $l['consumed'])          // 다 쓴 적립분은 다음 차감 안내에서 제외
                ->values()
                ->all();
            $details += $ledger->rowDetails($buyerId, $cur);   // row_id 는 전역 유일이라 통화별 병합 안전
        }

        // 거래내역 **전체** — 각 행에 "어느 적립분을 얼마 썼고 그 적립분 잔여는 얼마"를 붙인다.
        //   🔀 2026-11-17 — 구: 최근 50건. 그보다 오래된 기록은 화면에 아예 없었다(GOLDEN AUTO 54건 중 4건). 화면이 월별로 접어 보여준다.
        $this->txnList = SavingsStatus::where('buyer_id', $buyerId)
            ->with('creator:id,name')
            ->orderByDesc('id')
            ->get()
            ->map(fn($t) => [
                'id'               => $t->id,
                'by'               => $t->creator?->name ?? '',   // 👤 처리자(2026-10-16) — 옛 행은 빈칸
                'currency'         => $t->currency,
                'transaction_type' => $t->transaction_type,
                'savings'          => $t->savings,
                'balance'          => $t->balance,
                'exchange_rate'    => $t->exchange_rate !== null ? (float) $t->exchange_rate : null,
                'note'             => $t->note ?? '',
                'created_at'       => $t->created_at->format('Y-m-d H:i'),
                'fifo'             => $details[$t->id] ?? null,
            ])
            ->toArray();
    }

    public function addSavingsTransaction(): void
    {
        $this->validate([
            'txn_amount' => 'required|numeric|min:0.01',
            'txn_rate'   => 'nullable|numeric|min:0',
        ]);

        if (!$this->editingId) return;

        $amount = (float) $this->txn_amount;
        // 적립 시점 환율 — KRW 는 자명하게 1. 미입력이면 null(화면에 "환율 미입력"으로 표시).
        $rate = $this->txn_currency === 'KRW'
            ? 1.0
            : (($this->txn_rate !== '' && (float) $this->txn_rate > 0) ? (float) $this->txn_rate : null);
        $ok = false;

        DB::transaction(function () use ($amount, $rate, &$ok) {
            $latest = SavingsStatus::where('buyer_id', $this->editingId)
                ->where('currency', $this->txn_currency)
                ->lockForUpdate()
                ->orderByDesc('id')
                ->first();

            $currentBalance = $latest?->balance ?? 0.0;
            $savings = ($this->txn_type === 'USED') ? -$amount : $amount;
            $newBalance = $currentBalance + $savings;

            if ($newBalance < 0) {
                $this->addError('txn_amount', "잔액 부족 (현재: {$currentBalance} {$this->txn_currency})");
                return;
            }

            SavingsStatus::create([
                'buyer_id'         => $this->editingId,
                'currency'         => $this->txn_currency,
                'exchange_rate'    => $rate,
                'transaction_type' => $this->txn_type,
                'savings'          => $savings,
                'balance'          => $newBalance,
                'note'             => $this->txn_note ?: null,
            ]);
            $ok = true;
        });

        if (! $ok) {
            return;
        }

        $this->txn_amount = '';
        $this->txn_rate   = '';
        $this->txn_note   = '';
        $this->loadSavings($this->editingId);
        $this->dispatch('notify', message: __('buyer.savings.added'), type: 'success');
    }

    public function cancelSavingsTransaction(int $id): void
    {
        if (!$this->editingId) return;

        $original = SavingsStatus::where('buyer_id', $this->editingId)->findOrFail($id);
        $ok = false;

        DB::transaction(function () use ($original, &$ok) {
            $latest = SavingsStatus::where('buyer_id', $this->editingId)
                ->where('currency', $original->currency)
                ->lockForUpdate()
                ->orderByDesc('id')
                ->first();

            $cancelledSavings = -$original->savings;
            $newBalance = ($latest?->balance ?? 0) + $cancelledSavings;

            if ($newBalance < 0) {
                $this->dispatch('notify', message: __('buyer.savings.neg_balance'), type: 'error');
                return;
            }

            // 사용(−)을 취소하면 이 행이 양수 = 다시 유입 lot 이 된다 → 원거래의 적립 시점 환율을 승계.
            SavingsStatus::create([
                'buyer_id'                => $this->editingId,
                'currency'               => $original->currency,
                'exchange_rate'          => $original->exchange_rate,
                'transaction_type'       => 'CANCELLED',
                'savings'                => $cancelledSavings,
                'balance'                => $newBalance,
                'original_transaction_id' => $original->id,
                'note'                   => '취소: ' . ($original->note ?? "#{$original->id}"),
            ]);

            // 💳 현금에서 전환한 적립이면 그 현금 차감 줄도 지운다 — 배분이 cascade 로 사라져 현금이 돌아온다
            //    (jin 2026-11-17 «적립금을 취소하면 다시 현금으로 돌아와야», heymanerp R.S.H 2,400 EUR 가 어디에도 없었다).
            //    같은 트랜잭션이라 한쪽만 되는 일은 없다.
            if ($original->transaction_type === 'EARNED' && $original->buyer_cash_fee_id) {
                $fee = \App\Models\BuyerCashFee::where('buyer_id', $this->editingId)->find($original->buyer_cash_fee_id);
                if ($fee) {
                    \App\Models\AuditLog::recordEvent($fee, 'buyer_cash_savings_reverted');
                    $fee->allocations()->delete();   // DB cascade 와 같은 일 — FK 를 끈 환경에서도 현금이 돌아오게
                    $fee->delete();
                }
            }
            $ok = true;
        });

        if (! $ok) {
            return;
        }

        $this->loadSavings($this->editingId);
        $this->dispatch('notify', message: __('buyer.savings.cancelled'), type: 'success');
    }

    // ── 현금 탭 (jin 2026-09-04) — 기획 docs/design/buyer-cash-ledger.md ──────────

    /**
     * 이 회사가 현금 원장을 쓰는가. **화면 노출과 저장이 같은 출처를 본다** —
     * 갈리면 「탭은 보이는데 저장이 안 되는」 형태가 된다(SKILLS §8 #60).
     */
    #[Computed]
    public function cashEnabled(): bool
    {
        return Setting::buyerCashEnabled();
    }

    /** 기재 권한 = 재무·관리·업무관리자(+admin·super) — 판매잔금 재무확정과 같은 권한(jin). */
    #[Computed]
    public function canManageCash(): bool
    {
        return (bool) auth()->user()?->canConfirmFinance();
    }

    private function loadCash(?int $buyerId): void
    {
        $this->cashBalances = [];
        $this->cashReceiptList = [];
        $this->cashFeeList = [];
        if (! $buyerId || ! Setting::buyerCashEnabled()) {
            return;
        }
        // 수령일 기본값 = 오늘. openEdit 은 resetForm 을 안 타므로 여기서 채운다.
        $this->cash_date = $this->cash_date ?: now()->toDateString();
        $this->fee_date = $this->fee_date ?: now()->toDateString();

        $receipts = BuyerCashReceipt::where('buyer_id', $buyerId)
            // ⚠️ finalPayment 의 `type` 이 있어야 판매탭 송금수수료를 구분한다 — 빼면 늘 잔금처럼 보인다.
            //    `payment_date`·`fee` 는 배분 줄의 날짜·라벨 출처다(BuyerCashAllocation::usedDate — 빼면 날짜가 빈다).
            ->with([
                'allocations.vehicle:id,vehicle_number',
                'allocations.finalPayment:id,type,payment_date',
                'allocations.fee:id,kind,charged_date',
                'creator:id,name',
            ])
            ->fifo()
            ->get();

        // 통화별 합계 — 게이트가 쓰는 BuyerCashReceipt::balanceFor 와 **같은 뺄셈**이라 숫자가 안 갈린다.
        foreach ($receipts as $r) {
            $cur = $r->currency;
            $this->cashBalances[$cur] ??= ['received' => 0.0, 'allocated' => 0.0, 'remaining' => 0.0];
            $this->cashBalances[$cur]['received'] += (float) $r->amount;
            $this->cashBalances[$cur]['allocated'] += $r->allocated_amount;
            $this->cashBalances[$cur]['remaining'] += $r->remaining_amount;
        }

        // 「다음에 여기서 나갑니다」 — FIFO 상 남은 게 있는 첫 건(통화별).
        //   적립금 탭의 next_out 칩과 같은 취지: 소진 순서가 화면에 보여야 사람이 예측할 수 있다.
        $nextIds = [];
        foreach ($receipts as $r) {
            if ($r->has_remaining && ! isset($nextIds[$r->currency])) {
                $nextIds[$r->currency] = $r->id;
            }
        }

        // 목록은 최근 순(사람은 방금 들어온 돈을 먼저 본다). 소진 순서는 위 칩이 알려준다.
        $this->loadCashFees($buyerId);
        $this->loadSavingsUse($buyerId);

        $this->cashReceiptList = $receipts
            ->sortByDesc(fn (BuyerCashReceipt $r) => [$r->received_date->format('Y-m-d'), $r->id])
            ->values()
            ->map(function (BuyerCashReceipt $r) use ($nextIds) {
                // 🔑 표와 호버가 같은 출처를 보도록 한 번만 만든다(아래 uses_title 이 이걸 쓴다).
                $uses = $this->cashUseRows($r);

                return [
                    'id' => $r->id,
                    'received_date' => $r->received_date->format('Y-m-d'),
                    'currency' => $r->currency,
                    'amount' => (float) $r->amount,
                    'allocated' => $r->allocated_amount,
                    'remaining' => $r->remaining_amount,
                    'note' => $r->note ?? '',
                    'by' => $r->creator?->name ?? '',
                    'is_next' => ($nextIds[$r->currency] ?? null) === $r->id,
                    'uses' => $uses,
                    // 좁은 패널에서 여러 줄이 잘려도 호버로 전문이 보이게(적립금 탭과 같은 방식).
                    //   🔑 `uses` 를 그대로 쓴다 — 따로 조립하면 날짜·라벨이 표와 호버에서 갈린다(SKILLS §8 #45).
                    'uses_title' => collect($uses)
                        ->map(fn (array $u) => ($u['date'] ?? '-').' '.$u['label'].' '.number_format($u['amount'], 2)
                            .($u['is_wire_fee'] ? ' ('.__('buyer.cash.fee_badge').')' : '')
                            .($u['is_backfill'] ? ' ('.__('buyer.cash.backfill_badge').')' : ''))
                        ->implode(' / '),
                ];
            })->all();
    }

    /** 💳 적립금 구역(현금 탭) — 잔액·미수 차량·사용 이력. 판매탭/채권관리에서 쓴 것도 여기 같이 보인다(미러). */
    private function loadSavingsUse(int $buyerId): void
    {
        $this->sv_date = $this->sv_date ?: now()->toDateString();

        // 통화별 잔액 — SavingsLedger::balances() 단일 출처(2026-11 ③, 복사 금지 §8 #44). 0 인 통화는 고를 수 없게 뺀다.
        $this->savingsUseBalances = array_filter(
            app(\App\Services\SavingsLedger::class)->balances($buyerId),
            fn ($b) => abs($b) > 0.005,
        );

        // 미수 차량 — 적립금은 그 차 잔금에만 쓴다. 통화가 다른 차는 고를 수 없다(잔액은 통화별).
        $this->savingsUseVehicles = Vehicle::where('buyer_id', $buyerId)
            ->where('sale_price', '>', 0)
            ->where(fn ($q) => $q->where('sale_unpaid_amount_krw_cache', '>', 0)->orWhereNull('sale_unpaid_amount_krw_cache'))
            ->with(['finalPayments', 'receivableHistories'])
            ->orderByDesc('id')
            ->get()
            ->filter(fn (Vehicle $v) => $v->sale_unpaid_amount > 0.005 && isset($this->savingsUseBalances[$v->currency]))
            ->map(fn (Vehicle $v) => [
                'id' => $v->id,
                'vehicle_number' => $v->vehicle_number,
                'currency' => $v->currency,
                'unpaid' => (float) $v->sale_unpaid_amount,
            ])->values()->all();

        $this->savingsUseList = SavingsStatus::where('buyer_id', $buyerId)
            ->whereIn('transaction_type', ['USED', 'REFUND'])
            ->with('vehicle:id,vehicle_number')
            ->orderByDesc('id')
            ->get()   // 🔀 2026-11-17 전체(구: 50건) — 화면이 월별로 접는다
            ->map(fn (SavingsStatus $t) => [
                'id' => $t->id,
                'date' => $t->created_at->format('Y-m-d'),
                'currency' => $t->currency,
                'amount' => (float) $t->savings,                       // USED 는 음수, REFUND 는 양수
                'vehicle_number' => $t->vehicle?->vehicle_number,      // 차량 없는 옛 「적립금 탭」 입력은 null
                'note' => $t->note ?? '',
            ])->all();
    }

    /** 💳 적립금으로 잔금 결제 — 채권관리 「적립금」 회수와 같은 행을 만든다(미러 단일 경로). */
    public function useSavingsForVehicle(): void
    {
        if (! $this->editingId) {
            return;
        }
        if (! $this->canManageCash) {
            $this->dispatch('notify', message: __('buyer.cash.no_permission'), type: 'error');

            return;
        }
        $this->validate([
            'sv_vehicle_id' => 'required|integer',
            'sv_amount' => 'required|numeric|min:0.01',
            'sv_date' => 'required|date',
        ]);

        $vehicle = Vehicle::where('buyer_id', $this->editingId)->find((int) $this->sv_vehicle_id);
        if (! $vehicle) {
            $this->addError('sv_vehicle_id', __('buyer.cash.savings_no_vehicle'));

            return;
        }
        $amount = round((float) $this->sv_amount, 2);
        $balance = (float) (SavingsStatus::where('buyer_id', $this->editingId)
            ->where('currency', $vehicle->currency)->orderByDesc('id')->first()?->balance ?? 0);
        if ($amount > $balance + 0.005) {
            $this->addError('sv_amount', __('buyer.cash.savings_insufficient', ['balance' => number_format($balance, 2), 'currency' => $vehicle->currency]));

            return;
        }
        $unpaid = (float) $vehicle->sale_unpaid_amount;
        if ($amount > $unpaid + 0.005) {
            $this->addError('sv_amount', __('buyer.cash.savings_over_unpaid', ['unpaid' => number_format($unpaid, 2), 'currency' => $vehicle->currency]));

            return;
        }

        try {
            DB::transaction(fn () => ReceivableHistory::create([
                'vehicle_id' => $vehicle->id,
                'collected_at' => $this->sv_date,
                'collector_id' => auth()->id(),
                'method' => 'savings',
                'amount' => $amount,
                'note' => $this->sv_note ?: __('buyer.cash.savings_note_default'),
            ]));
        } catch (\DomainException $e) {
            $this->addError('sv_amount', $e->getMessage());

            return;
        }

        $this->sv_vehicle_id = '';
        $this->sv_amount = '';
        $this->sv_note = '';
        $this->loadCash($this->editingId);
        $this->loadSavings($this->editingId);
        $this->dispatch('notify', message: __('buyer.cash.savings_used_ok', ['vehicle' => $vehicle->vehicle_number]), type: 'success');
    }

    /**
     * 🗓️ 입금 1건의 「쓴 내역」 줄 — 날짜·라벨·금액 (jin 2026-09-10 제보).
     *
     * 제보: 「기록되는 날짜나 수정사항이 반영되는 게 이상하게 보인다」. 금액은 맞았다 —
     * 빠진 것은 **각 줄이 언제 것인지**였다. `allocate()` 는 잔금이 바뀔 때마다 배분을
     * 지우고 FIFO 로 다시 깔기 때문에, 한 잔금이 두 입금에 걸치면 같은 차량이 서로 다른
     * 입금 줄에 나뉘어 붙는다(실측: 368머4746 의 09-09 잔금이 09-10 입금 줄에 0.49).
     * 날짜가 없으면 그게 「09-10 에 생긴 일」로 읽힌다.
     *
     * 🚫 **배분 행의 created_at 을 쓰지 말 것** — 그 행은 재배분마다 새로 생기므로 그 값은
     *    「FIFO 가 마지막으로 돌아간 시각」이다. 돈이 오간 날은 잔금의 수금일(`payment_date`)이고,
     *    원장 수수료는 수수료일(`charged_date`)이다.
     */
    private function cashUseRows(BuyerCashReceipt $receipt): array
    {
        return $receipt->allocations
            // 날짜순 — id 순으로 두면 재배분 때마다 줄 순서가 뒤바뀐다(바로 그 혼란의 일부).
            ->sortBy(fn ($a) => [$a->usedDate() ?? '9999-99-99', $a->id])
            ->values()
            ->map(fn ($a) => [
                'date' => $d = $a->usedDate(),
                // 표는 좁으니 월-일만 — 연도까지는 호버(uses_title)가 보여준다.
                'date_short' => $d ? substr($d, 5) : null,
                // 🔁 나중 입금이 메운 줄 — 안 알려주면 「시간이 거꾸로 간다」로 읽힌다(모델 주석).
                'is_backfill' => $a->isBackfillFor($receipt->received_date),
                // 원장 수수료 배분은 차량이 없다 — 라벨을 안 주면 `- 6.00` 으로만 찍혀
                //   「아주 작은 잔금」처럼 보인다(실측 R.S.H 에 3줄).
                'label' => $a->isFee()
                    ? ($a->fee?->isSavingsTransfer()
                        ? __('buyer.cash.savings_badge')
                        : ($a->fee?->isOverpayCleanup()
                            ? __('buyer.cash.overpay_section')
                            : __('buyer.cash.ledger_fee')))
                    : ($a->vehicle?->vehicle_number ?? '-'),
                'amount' => (float) $a->amount,
                // 💸 판매탭 송금수수료(2026-09-09~)는 차량이 붙어 있다 — 표시를 안 하면
                //    6 EUR 짜리가 「아주 작은 잔금」으로 보여 원장에서 또 털게 된다.
                'is_wire_fee' => $a->isVehicleFee(),
                'is_ledger_fee' => $a->isFee(),
            ])->all();
    }

    /** 수수료 목록 — 최근 순. 「어느 입금에서 얼마씩 나갔는지」도 같이 보여준다(입금 행과 같은 방식). */
    private function loadCashFees(int $buyerId): void
    {
        $this->cashFeeList = \App\Models\BuyerCashFee::where('buyer_id', $buyerId)
            // ⚠️ `amount` 를 함께 받는다 — 같은 날 입금이 여럿이면 날짜만으론 어느 건지 못 가린다.
            ->with(['allocations.receipt:id,received_date,amount', 'creator:id,name'])
            ->orderByDesc('charged_date')->orderByDesc('id')
            ->get()
            ->map(fn ($f) => [
                'id' => $f->id,
                'charged_date' => $f->charged_date->format('Y-m-d'),
                'currency' => $f->currency,
                'amount' => (float) $f->amount,
                // 종류(2026-09-09) — 수수료 / 과입금 정리. 안 구분하면 「무슨 수수료지?」가 된다.
                'is_overpay' => $f->isOverpayCleanup(),
                'is_savings' => $f->isSavingsTransfer(),
                'note' => $f->note,
                'by' => $f->creator?->name,
                // 어느 입금에서 나갔나 — 좁은 패널이라 호버로 전문(입금 행의 uses_title 과 같은 방식).
                //   🗓️ **입금 금액을 같이 적는다** (jin 2026-09-10 제보). 날짜만 쓰면 같은 날 입금이
                //      여러 건일 때 전부 똑같이 보인다 — 실측 R.S.H 는 09-09 에 입금 3건(58,027.81 /
                //      3,900 / 9,658.28)이고 수수료 3건이 모두 3,900 에서 나갔는데 화면엔
                //      `09/09 6.00` 이 세 줄로 찍혀 「같은 날짜가 왜 세 번」으로 읽혔다.
                'from' => $f->allocations
                    ->map(fn ($a) => ($a->receipt?->received_date?->format('m/d') ?? '-')
                        .' ('.number_format((float) ($a->receipt?->amount ?? 0), 2).') '
                        .number_format((float) $a->amount, 2))
                    ->implode(' / '),
            ])->all();
    }

    /**
     * 💸 수수료 부과 — 남은 현금을 FIFO 로 갉아 0 으로 턴다 (jin 2026-09-08).
     *
     * 🚫 **입금 행을 고쳐서 맞추지 않는다** — 감사 기록이 사라지고 배분이 cascade 로 날아간다.
     * 🚫 적립금으로 넘기지 않는다 — 다른 원장이다.
     */
    public function addCashFee(): void
    {
        // 화면 노출은 편의일 뿐 — 변경 액션은 매번 재인가한다(SKILLS §8 #26).
        abort_unless(auth()->user()?->canConfirmFinance(), 403);
        if (! $this->editingId || ! Setting::buyerCashEnabled()) {
            return;
        }

        $this->validate([
            'fee_date' => 'required|date',
            'fee_currency' => 'required|in:USD,JPY,EUR,GBP,CNY,KRW',
            'fee_amount' => 'required|numeric|min:0.01',
            'fee_note' => 'nullable|string|max:255',
        ]);

        try {
            DB::transaction(function () {
                $fee = \App\Models\BuyerCashFee::create([
                    'buyer_id' => $this->editingId,
                    'currency' => $this->fee_currency,
                    'charged_date' => $this->fee_date,
                    'amount' => (float) $this->fee_amount,
                    'note' => $this->fee_note ?: null,
                    'created_by' => auth()->id(),
                ]);
                \App\Models\AuditLog::recordEvent($fee, 'buyer_cash_fee_added');
                // 남은 현금이 모자라면 여기서 던진다 → 수수료 행 생성까지 통째로 롤백된다.
                app(\App\Services\BuyerCashService::class)->chargeFee($fee);
            });
        } catch (\DomainException $e) {
            $this->addError('fee_amount', $e->getMessage());

            return;
        }

        $this->fee_amount = $this->fee_note = '';
        $this->loadCash($this->editingId);
        $this->dispatch('notify', message: __('buyer.cash.fee_added'), type: 'success');
    }

    /**
     * 💳 남은 현금 → 적립금 전환 (jin 2026-10-01, 기획 §6). 판매 탭 「적립금 적립」과 같은 서비스를 부른다 —
     *    어디서 넣든 적립금 +N · 현금 남은 금액 −N 한 쌍이 생긴다. 비우면 그 통화의 남은 현금 전부.
     */
    public function transferCashToSavings(string $currency): void
    {
        abort_unless(auth()->user()?->canConfirmFinance(), 403);
        if (! $this->editingId || ! Setting::buyerCashEnabled()) {
            return;
        }
        abort_unless(in_array($currency, ['USD', 'JPY', 'EUR', 'GBP', 'CNY'], true), 422);   // wire:click 인자 — 화이트리스트(§8 #26)

        $service = app(\App\Services\BuyerCashService::class);
        $raw = trim((string) ($this->savings_transfer_amount[$currency] ?? ''));
        $amount = $raw === ''
            ? $service->feeCeilingFor((int) $this->editingId, $currency)
            : (float) str_replace(',', '', $raw);

        try {
            $service->transferToSavings((int) $this->editingId, $currency, $amount, null, __('buyer.cash.savings_note'));
        } catch (\DomainException $e) {
            $this->addError('savings_transfer_amount.'.$currency, $e->getMessage());

            return;
        }

        unset($this->savings_transfer_amount[$currency]);
        $this->loadCash($this->editingId);
        $this->loadSavings($this->editingId);
        $this->dispatch('notify', message: __('buyer.cash.savings_added', ['amount' => number_format($amount, 2).' '.$currency]), type: 'success');
    }

    /** 수수료 취소 — 배분이 cascade 로 사라져 **현금이 그대로 돌아온다**. */
    public function deleteCashFee(int $id): void
    {
        abort_unless(auth()->user()?->canConfirmFinance(), 403);
        if (! $this->editingId) {
            return;
        }
        // 바이어 스코프 재확인 — public 프로퍼티로 오는 id 를 그대로 믿지 않는다.
        $fee = \App\Models\BuyerCashFee::where('buyer_id', $this->editingId)->findOrFail($id);
        // 🚫 적립금 전환 행은 지우지 않는다 — 현금만 돌아오고 적립금은 남아 이중 크레딧이 된다(BuyerCashFee::KIND_SAVINGS).
        if ($fee->isSavingsTransfer()) {
            $this->dispatch('notify', message: __('buyer.cash.savings_delete_blocked'), type: 'error');

            return;
        }
        \App\Models\AuditLog::recordEvent($fee, 'buyer_cash_fee_deleted');
        $fee->delete();

        $this->loadCash($this->editingId);
        $this->dispatch('notify', message: __('buyer.cash.fee_deleted'), type: 'success');
    }

    public function addCashReceipt(): void
    {
        // 화면 노출은 편의일 뿐 — 변경 액션은 매번 재인가한다(SKILLS §8 #26).
        abort_unless(auth()->user()?->canConfirmFinance(), 403);
        if (! $this->editingId || ! Setting::buyerCashEnabled()) {
            return;
        }

        $this->validate([
            'cash_date' => 'required|date',
            'cash_currency' => 'required|in:USD,JPY,EUR,GBP,CNY,KRW',
            'cash_amount' => 'required|numeric|min:0.01',
        ]);

        $receipt = BuyerCashReceipt::create([
            'buyer_id' => $this->editingId,
            'currency' => $this->cash_currency,
            'received_date' => $this->cash_date,
            'amount' => (float) $this->cash_amount,
            'note' => $this->cash_note ?: null,
            'created_by' => auth()->id(),
        ]);
        \App\Models\AuditLog::recordEvent($receipt, 'buyer_cash_receipt_added');

        $this->cash_amount = '';
        $this->cash_note = '';
        $this->loadCash($this->editingId);
        $this->dispatch('notify', message: __('buyer.cash.added'), type: 'success');
    }

    /**
     * 입금 삭제 — **이미 쓰인 입금도 지울 수 있다**(jin 2026-09-05 «잘못 기재했을 수도 있으니
     * 지워지면 최근 10,000usd 이 나와야 할것같아»).
     *
     * 지우면 그 입금의 배분이 cascade 로 사라진다. 그대로 두면 **판매잔금은 남았는데 현금은
     * 안 빠진** 상태가 되므로, 영향받은 잔금을 **남은 다른 입금에서 FIFO 로 다시 채운다**.
     * 남은 현금이 모자라면 통째로 롤백하고 사유를 보여준다 — 그때는 그 판매잔금 행을 먼저 지워야 한다.
     */
    public function deleteCashReceipt(int $id): void
    {
        abort_unless(auth()->user()?->canConfirmFinance(), 403);
        if (! $this->editingId) {
            return;
        }
        // 바이어 스코프 재확인 — public 프로퍼티로 오는 id 를 그대로 믿지 않는다.
        $receipt = BuyerCashReceipt::where('buyer_id', $this->editingId)->findOrFail($id);
        $affected = $receipt->allocations()->whereNotNull('final_payment_id')
            ->pluck('final_payment_id')->unique()->all();
        // 💸 이 입금에서 나간 **수수료**도 같이 되살려야 한다 (2026-09-08).
        //    안 하면 입금이 사라지면서 수수료 배분도 cascade 로 날아가, 수수료 행은 남았는데
        //    **현금은 도로 늘어난** 상태가 된다(화면엔 아무 표시도 안 뜬다).
        $affectedFees = $receipt->allocations()->whereNotNull('fee_id')
            ->pluck('fee_id')->unique()->all();

        try {
            DB::transaction(function () use ($receipt, $affected, $affectedFees) {
                \App\Models\AuditLog::recordEvent($receipt, 'buyer_cash_receipt_deleted');
                $receipt->delete();

                $service = app(\App\Services\BuyerCashService::class);
                foreach (\App\Models\FinalPayment::whereIn('id', $affected)->get() as $payment) {
                    // 남은 현금으로 못 덮으면 여기서 던진다 → 삭제까지 통째로 롤백된다.
                    $service->assertAvailable($payment);
                    $service->allocate($payment);
                }
                foreach (\App\Models\BuyerCashFee::whereIn('id', $affectedFees)->get() as $fee) {
                    $service->chargeFee($fee);   // 모자라면 던진다 → 삭제까지 롤백
                }
            });
        } catch (\DomainException $e) {
            $this->dispatch('notify', message: __('buyer.cash.delete_short', ['reason' => $e->getMessage()]), type: 'error');

            return;
        }

        $this->loadCash($this->editingId);
        $this->dispatch('notify', message: $affected
            ? __('buyer.cash.deleted_reallocated')
            : __('buyer.cash.deleted'), type: 'success');
    }

    // ── B2B 계약서 (jin 2026-11-01) — 1바이어 N건, 교체는 보관. 업로드·교체 = 관리 이상, 열람 = 패널을 열 수 있는 사람(감사 기록) ──

    private function loadContracts(int $buyerId): void
    {
        $this->contractList = BuyerDocument::where('buyer_id', $buyerId)->with('uploader:id,name')->orderByDesc('id')->get()
            ->map(fn (BuyerDocument $d) => [
                'id' => $d->id, 'kind' => $d->kind, 'note' => $d->note, 'filename' => $d->filename,
                'superseded' => $d->superseded_at !== null, 'by' => $d->uploader?->name,
                'date' => $d->created_at?->format('Y-m-d'),
            ])->all();
    }

    /** 교체 모드 — 그 행을 「이전 버전」으로 돌리고 새 파일을 현행으로. 🚫 삭제 아님. */
    public function startReplaceContract(int $docId): void
    {
        $doc = BuyerDocument::whereKey($docId)->where('buyer_id', (int) $this->editingId)->first();
        if (! $doc) {
            return;
        }
        $this->contractReplaceId = $docId;
        $this->contract_kind = $doc->kind;
        $this->contract_note = $doc->note ?? '';
    }

    public function cancelReplaceContract(): void
    {
        $this->contractReplaceId = null;
        $this->contract_note = '';
    }

    public function addContract(): void
    {
        $user = auth()->user();
        abort_unless((bool) $user?->canApprove() && Setting::b2bPartnersEnabled(), 403);
        if (! $this->editingId) {
            return;
        }
        $this->validate([
            'contractUpload' => 'required|file|max:10240|mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,hwp,hwpx',
            'contract_kind' => 'required|in:'.implode(',', BuyerDocument::KINDS),
            'contract_note' => 'nullable|string|max:200',
        ]);
        $buyer = Buyer::findOrFail($this->editingId);

        $current = BuyerDocument::where('buyer_id', $buyer->id)->whereNull('superseded_at')->count();
        if ($this->contractReplaceId === null && $current >= BuyerDocument::MAX_PER_BUYER) {
            $this->dispatch('notify', message: __('buyer.field.contract_max', ['max' => BuyerDocument::MAX_PER_BUYER]), type: 'error');

            return;
        }

        $disk = config('filesystems.vehicle_docs_disk');
        $safe = preg_replace('/[^\p{L}\p{N}._-]+/u', '_', $this->contractUpload->getClientOriginalName());
        $path = $this->contractUpload->storeAs("buyers/{$buyer->id}/contracts", time().'_'.$safe, $disk);
        // ⚠️ 파일 쓰기는 예외를 안 던진다 — 반환값과 exists() 를 본다(§8 #47). 안 보면 DB 행만 남는다.
        if (! $path || ! Storage::disk($disk)->exists($path)) {
            $this->dispatch('notify', message: __('common.upload_failed'), type: 'error');

            return;
        }

        $doc = BuyerDocument::create([
            'buyer_id' => $buyer->id, 'path' => $path, 'kind' => $this->contract_kind,
            'note' => trim($this->contract_note) ?: null, 'uploaded_by' => $user->id,
        ]);
        AuditLog::recordChange($buyer, 'b2b_contract', null, $doc->filename, 'b2b_contract_uploaded');

        if ($this->contractReplaceId !== null) {
            $old = BuyerDocument::whereKey($this->contractReplaceId)->where('buyer_id', $buyer->id)->whereNull('superseded_at')->first();
            if ($old) {
                $old->update(['superseded_at' => now()]);
                AuditLog::recordChange($buyer, 'b2b_contract', $old->filename, $doc->filename, 'b2b_contract_superseded');
            }
        }

        $this->contractUpload = null;
        $this->contract_note = '';
        $this->contractReplaceId = null;
        $this->loadContracts($buyer->id);
        $this->dispatch('notify', message: __('buyer.field.contract_uploaded'), type: 'success');
    }

    /** 열람 — 서명 URL(S3 3분)을 새 탭으로. 패널을 열 수 있으면 볼 수 있고, 누가 봤는지 남긴다(요청서 05). */
    public function openContract(int $docId): void
    {
        $doc = BuyerDocument::whereKey($docId)->where('buyer_id', (int) $this->editingId)->first();
        if (! $doc || ! $this->editingId) {
            return;
        }
        AuditLog::recordChange($doc->buyer, 'b2b_contract', null, $doc->filename, 'b2b_contract_read');
        $url = $doc->url;
        if ($url !== '') {
            $this->js("window.open(".json_encode($url).", '_blank')");
        }
    }

    /** 사진/로고 — 교체하면 이전 파일은 지운다(계약서와 달리 보관 가치가 없다). 삭제 체크면 파일·칸 둘 다 비운다. */
    private function applyPhoto(Buyer $buyer): void
    {
        $disk = config('filesystems.vehicle_docs_disk');
        if ($this->removePhoto && $buyer->photo_path) {
            Storage::disk($disk)->delete($buyer->photo_path);
            $buyer->update(['photo_path' => null, 'photo_updated_at' => now()]);
            $this->removePhoto = false;
        }
        if ($this->photoUpload) {
            $ext = strtolower($this->photoUpload->getClientOriginalExtension() ?: 'jpg');
            $path = $this->photoUpload->storeAs("buyers/{$buyer->id}", 'photo_'.time().'.'.$ext, $disk);
            if ($path && Storage::disk($disk)->exists($path)) {
                if ($buyer->photo_path && $buyer->photo_path !== $path) {
                    Storage::disk($disk)->delete($buyer->photo_path);
                }
                $buyer->update(['photo_path' => $path, 'photo_updated_at' => now()]);
            } else {
                $this->dispatch('notify', message: __('common.upload_failed'), type: 'error');
            }
            $this->photoUpload = null;
        }
    }

    private function resetForm(): void
    {
        $this->name = $this->country_id_str = $this->salesman_id_str = $this->contact_name
            = $this->contact_email = $this->contact_phone = $this->passport_id
            = $this->address = $this->memo = $this->b2b_memo = '';
        $this->is_active = true;
        $this->is_b2b_partner = $this->map_name_public = $this->api_linked = $this->removePhoto = false;
        $this->is_dp = $this->is_fd = false;
        $this->website = $this->office_address = $this->city = $this->whatsapp_phone = $this->contract_note = '';
        $this->contract_kind = 'base';
        $this->photoUpload = $this->contractUpload = null;
        $this->photoUrl = null;
        $this->contractReplaceId = null;
        $this->contractList = [];
        $this->consigneeList = $this->balances = $this->txnList = [];
        $this->txn_amount = $this->txn_note = '';
        $this->txn_currency = 'USD';
        $this->txn_type = 'EARNED';
        $this->showConsigneeForm = false;
        $this->editConsigneeId = null;
    }
}; ?>

<div wire:poll.30s>
{{-- 토스트 = 전역 @notify.window 리스너 (sidebar.blade.php) 사용 — dispatch('notify') --}}

<div class="flex h-full flex-col gap-4 p-3 md:p-6">

{{-- 헤더 --}}
<div class="flex items-center justify-between">
    <div>
        <h1 class="text-xl font-bold text-gray-800">{{ __('buyer.title') }}</h1>
        <p class="mt-0.5 text-xs text-gray-500">{{ __('common.total', ['count' => $this->buyers->total()]) }}</p>
    </div>
    <div class="flex items-center gap-2">
        <select wire:model.live="perPage" class="input-filter">
            <option value="10">{{ __('common.per_page', ['count' => 10]) }}</option>
            <option value="30">{{ __('common.per_page', ['count' => 30]) }}</option>
            <option value="50">{{ __('common.per_page', ['count' => 50]) }}</option>
            <option value="100">{{ __('common.per_page', ['count' => 100]) }}</option>
        </select>
        <button wire:click="openCreate" class="btn-primary">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
            {{ __('buyer.create_btn') }}
        </button>
    </div>
</div>

{{-- 검색 --}}
<div class="flex flex-wrap items-center gap-2 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2">
    <x-erp.search-bar :placeholder="__('buyer.search_ph')" width="w-64">
    {{-- 회의확장씬 #2 Phase 3-1 (a) (2026-05-23) — 영업담당자 select 필터 --}}
    {{-- 🔽 드롭박스콤보공용 (jin 2026-11-22 «지금 할 때 하는 게 낫지 않나») — 담당자도 치면서 찾는다. 비우면(×) 전체. --}}
    <x-erp.combobox wire:key="buyer-sm-filter-{{ $salesmanFilter }}" model="salesmanFilter" :options="$this->salesmen"
        :selected="$salesmanFilter" :extra="[self::SALESMAN_NONE => __('buyer.no_salesman_filter')]"
        placeholder="{{ __('buyer.all_salesmen') }}" class="w-40" deferred />
    @if(Setting::b2bPartnersEnabled())
    {{-- 🤝 B2B 파트너스 필터 (jin 2026-11-01) — 사이드바 「B2B 파트너스」 = ?b2b=1 --}}
    <select wire:model="b2bFilter" class="input-filter">
        <option value="">{{ __('buyer.b2b_filter_all') }}</option>
        <option value="1">{{ __('buyer.b2b_filter_only') }}</option>
    </select>
    @endif
    </x-erp.search-bar>
    <x-erp.filter-chips :axes="$this->chipAxes()" />
    {{-- 🏷️ 칩 = 행 뱃지와 같은 모양(jin 2026-11-20·11-22 통일) — 꺼짐 흐리게 · 켜짐 테두리. 주소(?…)는 그대로다. --}}
    {{-- 🆕 신규 버튼축(jin 11-12 — 차량관리 「운항중」 버튼과 같은 모양) — 누르면 배지 붙은 바이어만, 다시 누르면 해제 --}}
    <div class="flex flex-wrap items-center gap-1 border-l border-gray-200 pl-3" data-new-only-filter>
        <button type="button" wire:click="toggleNewOnly" aria-pressed="{{ $newOnly ? 'true' : 'false' }}" title="{{ __('buyer.new_filter_hint') }}"
                class="cursor-pointer whitespace-nowrap rounded bg-rose-100 px-1.5 py-0.5 text-[10px] font-semibold text-rose-700 {{ $newOnly ? 'ring-2' : 'opacity-60 hover:opacity-100' }}">
            {{ __('buyer.new_badge') }} ({{ number_format($this->newBuyerCount) }})
        </button>
    </div>
    {{-- 🧾 「클레임 N건」 칩 (jin 2026-11-20) — 행 뱃지와 같은 모양. 해당 바이어가 없으면(그리고 꺼져 있으면) 안 그린다. --}}
    @if($this->openClaimBuyerCount > 0 || $openClaimOnly)
    <div class="flex flex-wrap items-center gap-1 border-l border-gray-200 pl-3" data-open-claim-filter>
        <button type="button" wire:click="toggleOpenClaimOnly" aria-pressed="{{ $openClaimOnly ? 'true' : 'false' }}" title="{{ __('buyer.claims.filter_hint') }}"
                class="cursor-pointer whitespace-nowrap rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800 {{ $openClaimOnly ? 'ring-2' : 'opacity-60 hover:opacity-100' }}">
            {{ __('buyer.claims.badge_label') }} ({{ number_format($this->openClaimBuyerCount) }})
        </button>
    </div>
    @endif
    @if(Setting::b2bPartnersEnabled())
    {{-- 🏷️ DP/FD 버튼축(jin 11-17 «B2B 파트너스에도 DP, FD 뱃지 필터 버튼») — 차량관리 거래 유형 토글과 같은 모양. 같은 걸 다시 누르면 해제. --}}
    <div class="flex flex-wrap items-center gap-1 border-l border-gray-200 pl-3" data-deal-filter>
        @foreach(['DP' => ['bg-purple-600 text-white shadow-sm', 'bg-purple-100 text-purple-700 hover:bg-purple-200'], 'FD' => ['bg-blue-600 text-white shadow-sm', 'bg-blue-100 text-blue-700 hover:bg-blue-200']] as $dk => [$on, $off])
            <button type="button" wire:click="toggleDealFilter('{{ $dk }}')" aria-pressed="{{ $dealFilter === $dk ? 'true' : 'false' }}"
                    title="{{ \App\Models\Vehicle::DEAL_TYPES[$dk]['title'] }} — {{ __('buyer.deal.filter_hint') }}"
                    class="cursor-pointer whitespace-nowrap rounded-full px-1.5 py-0.5 text-[10px] font-bold {{ \App\Models\Vehicle::DEAL_TYPES[$dk]['class'] }} {{ $dealFilter === $dk ? 'ring-2' : 'opacity-60 hover:opacity-100' }}">
                {{ $dk }} ({{ number_format($this->dealBuyerCounts[$dk]) }})
            </button>
        @endforeach
    </div>
    @endif
</div>

{{-- 테이블 --}}
<div class="hidden sm:block overflow-x-auto">
    <table class="w-full text-sm">
        <thead>
            <tr class="border-b border-gray-200 text-left text-xs text-gray-500">
                <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('name', __('buyer.col_name')) }}</th>
                <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('salesman', __('common.contact')) }}</th>
                <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('country', __('common.country')) }}</th>
                <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('email', __('common.email')) }}</th>
                <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('phone', __('common.phone')) }}</th>
                <th class="pb-2 pr-4 font-medium" data-savings-col>{{ $this->sortTh('savings', __('buyer.col_savings')) }}</th>
                <th class="pb-2 pr-4 font-medium">{{ $this->sortTh('status', __('common.status')) }}</th>
                @if(Setting::b2bPartnersEnabled())<th class="pb-2 pr-4 font-medium">{{ $this->sortTh('b2b', __('buyer.col_b2b')) }}</th>@endif
                {{-- 📝 B2B 메모 열 (jin 11-26 «헤더를 따로, 작아서 보기 불편») — B2B 파트너스 화면(?b2b=1)에서만 --}}
                @if(Setting::b2bPartnersEnabled() && $b2bFilter === '1')<th class="pb-2 pr-4 font-medium" data-buyer-b2b-memo-th>{{ __('buyer.col_b2b_memo') }}</th>@endif
                <th class="pb-2 font-medium"></th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-100">
            @php $gauges = $this->receivableGauges; $savingsAll = $this->savingsBalances; @endphp
            @forelse($this->buyers as $b)
            @php $bg = $gauges[$b->id] ?? null; $sv = $savingsAll[$b->id] ?? []; @endphp
            {{-- 2026-07-08 — 바이어별 미수금 행 배경 게이지 (차량관리와 동일: app.js tr[data-ratio]). --}}
            <tr class="cursor-pointer {{ $bg ? '' : 'hover:bg-gray-50' }}" wire:click="openEdit({{ $b->id }})"
                @if($bg)
                    data-ratio="{{ number_format($bg['ratio'], 6, '.', '') }}"
                    data-unpaid="{{ $bg['unpaid_krw'] }}"
                    data-total="{{ $bg['total_krw'] }}"
                    data-currency="원"
                @endif
            >
                <td class="py-3 pr-4 font-medium text-gray-800">{{ $b->name }}@if($b->isNewBuyer())<span class="ml-1.5 rounded bg-rose-100 px-1.5 py-0.5 text-[10px] font-semibold text-rose-700" data-buyer-new title="{{ __('buyer.new_badge_hint', ['date' => $b->created_at->format('Y-m-d')]) }}">{{ __('buyer.new_badge') }}</span>@endif@if(($b->open_claim_count ?? 0) > 0)<span class="ml-1.5 whitespace-nowrap rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800" data-buyer-open-claim title="{{ __('buyer.claims.badge_hint') }}">{{ __('buyer.claims.badge', ['n' => $b->open_claim_count]) }}</span>@endif</td>
                <td class="py-3 pr-4 text-gray-500">
                    @if($b->salesman)
                        <span class="badge badge-blue">{{ $b->salesman->name }}</span>
                    @else
                        <span class="text-gray-300">{{ __('buyer.unassigned') }}</span>
                    @endif
                </td>
                <td class="py-3 pr-4 text-gray-500">{{ $b->country?->name ?? '-' }}</td>
                <td class="py-3 pr-4 text-gray-500">{{ $b->contact_email ?? '-' }}</td>
                <td class="py-3 pr-4 text-gray-500">{{ $b->contact_phone ?? '-' }}</td>
                {{-- 💳 적립금 — 통화별 잔액(양수 초록·음수 빨강). 0 인 통화는 안 적는다. 없으면 '-'. --}}
                <td class="py-3 pr-4 text-xs tabular-nums" data-savings-cell>
                    @php $svShown = array_filter($sv, fn ($v) => abs((float) $v) >= 0.005); @endphp
                    @forelse($svShown as $cur => $bal)
                        <div class="whitespace-nowrap {{ (float) $bal < 0 ? 'text-red-600' : 'text-emerald-700' }}"><span class="font-mono font-semibold">{{ $cur }}</span> {{ number_format((float) $bal, 2) }}</div>
                    @empty
                        <span class="text-gray-300">-</span>
                    @endforelse
                </td>
                <td class="py-3 pr-4">
                    <span class="badge {{ $b->is_active ? 'badge-green' : 'badge-gray' }}">
                        {{ $b->is_active ? __('common.active') : __('common.inactive') }}
                    </span>
                </td>
                @if(Setting::b2bPartnersEnabled())
                {{-- 🤝 B2B 관리대상 + DP/FD(바이어 지정 = 진한색 · 숫자 = 그 유형 차량 대수, jin 11-17) --}}
                <td class="py-3 pr-4 text-xs text-gray-600">
                    @if($b->is_b2b_partner)<span class="badge badge-amber">{{ __('buyer.b2b_badge') }}</span>@endif
                    <x-erp.buyer-deal-badges :buyer="$b" />
                </td>
                @endif
                @if(Setting::b2bPartnersEnabled() && $b2bFilter === '1')
                <td class="min-w-[200px] max-w-sm py-3 pr-4 text-sm text-gray-700" data-buyer-b2b-memo-row>
                    @if(filled($b->b2b_memo))<div class="whitespace-pre-line break-words">{{ $b->b2b_memo }}</div>@else<span class="text-gray-300">-</span>@endif
                </td>
                @endif
                <td class="py-3 text-right">
                    @if(auth()->user()?->canApprove())
                    <button wire:click.stop="delete({{ $b->id }})"
                            wire:confirm="{{ __('buyer.delete_confirm', ['name' => $b->name]) }}"
                            class="text-xs text-red-400 hover:text-red-600">{{ __('common.delete') }}</button>
                    @endif
                </td>
            </tr>
            @empty
            <tr><td colspan="{{ (Setting::b2bPartnersEnabled() ? 9 : 8) + (Setting::b2bPartnersEnabled() && $b2bFilter === '1' ? 1 : 0) }}" class="py-12 text-center text-sm text-gray-400">{{ __('buyer.empty') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

{{-- 모바일 --}}
<div class="block sm:hidden space-y-2">
    @forelse($this->buyers as $b)
    <div class="card-tight flex items-center justify-between cursor-pointer" wire:click="openEdit({{ $b->id }})">
        <div>
            <div class="font-medium text-gray-800">{{ $b->name }}@if($b->isNewBuyer())<span class="ml-1.5 rounded bg-rose-100 px-1.5 py-0.5 text-[10px] font-semibold text-rose-700" data-buyer-new title="{{ __('buyer.new_badge_hint', ['date' => $b->created_at->format('Y-m-d')]) }}">{{ __('buyer.new_badge') }}</span>@endif@if(($b->open_claim_count ?? 0) > 0)<span class="ml-1.5 whitespace-nowrap rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800" data-buyer-open-claim title="{{ __('buyer.claims.badge_hint') }}">{{ __('buyer.claims.badge', ['n' => $b->open_claim_count]) }}</span>@endif</div>
            <div class="text-xs text-gray-500">{{ $b->country?->name ?? '' }} {{ $b->contact_email ? '· '.$b->contact_email : '' }}</div>
            @php $svm = array_filter($this->savingsBalances[$b->id] ?? [], fn ($v) => abs((float) $v) >= 0.005); @endphp
            @if($svm)
            <div class="mt-0.5 text-[11px] tabular-nums" data-savings-card>💳
                @foreach($svm as $cur => $bal)<span class="ml-1 whitespace-nowrap {{ (float) $bal < 0 ? 'text-red-600' : 'text-emerald-700' }}"><span class="font-mono font-semibold">{{ $cur }}</span> {{ number_format((float) $bal, 2) }}</span>@endforeach
            </div>
            @endif
            @if(Setting::b2bPartnersEnabled() && ($b->is_b2b_partner || $b->is_dp || $b->is_fd || ($b->dp_count ?? 0) > 0 || ($b->fd_count ?? 0) > 0))
            <div class="mt-0.5 text-[10px]">
                @if($b->is_b2b_partner)<span class="badge badge-amber">{{ __('buyer.b2b_badge') }}</span>@endif
                <x-erp.buyer-deal-badges :buyer="$b" />
            </div>
            @endif
            @if(Setting::b2bPartnersEnabled() && $b2bFilter === '1' && filled($b->b2b_memo))<div class="mt-1 whitespace-pre-line break-words text-sm text-gray-700" data-buyer-b2b-memo-card><span class="mr-1 text-xs font-semibold text-amber-700">{{ __('buyer.col_b2b_memo') }}</span>{{ $b->b2b_memo }}</div>@endif
        </div>
        <span class="badge {{ $b->is_active ? 'badge-green' : 'badge-gray' }}">{{ $b->is_active ? __('common.active') : __('common.inactive') }}</span>
    </div>
    @empty
    <div class="py-12 text-center text-sm text-gray-400">{{ __('buyer.empty') }}</div>
    @endforelse
</div>

<div>{{ $this->buyers->links() }}</div>

</div>

{{-- ══ 슬라이드 패널 ══ --}}
@if($showPanel)
{{-- 큐 18: close confirm — 기존 tab Alpine과 dirty 추적 병합 --}}
<div x-data="{
    tab: 'basic',
    dirty: false,
    confirmOpen: false,
    attemptClose() {
        if (this.confirmOpen) { this.confirmOpen = false; return; }
        if (this.dirty) { this.confirmOpen = true; } else { $wire.close(); }
    },
    confirmDiscard() { this.confirmOpen = false; $wire.close(); },
}" @keyup.escape.window="attemptClose()">
<div class="fixed inset-0 z-40 bg-black/40" @click="attemptClose()"></div>
<div class="fixed inset-y-0 right-0 z-50 flex w-full flex-col bg-white shadow-2xl sm:w-[700px] lg:w-[820px]"
     @input="dirty = true" @change="dirty = true">

    {{-- 헤더 --}}
    <div class="flex items-center justify-between border-b px-5 py-4">
        <h2 class="text-base font-bold text-gray-800">{{ $editingId ? __('buyer.edit_title') : __('buyer.create_title') }}</h2>
        <x-erp.modal-close @click="attemptClose()" />
    </div>

    {{-- 검증 에러 요약 (2026-07-09 jin — 저장 눌러도 반응 없어 보이던 문제: 실은 검증 실패라 상단에 노출) --}}
    @if($errors->any())
    <div class="border-b border-red-200 bg-red-50 px-5 py-3">
        <p class="text-xs font-semibold text-red-700">{{ __('common.error_box_title') }}</p>
        <ul class="mt-1 space-y-0.5 text-xs text-red-600">
            @foreach($errors->all() as $msg)
            <li>· {{ $msg }}</li>
            @endforeach
        </ul>
    </div>
    @endif

    {{-- 탭 --}}
    {{-- 폰: 5탭 404px > 390 이라 「클레임」 끝이 잘렸다(11-12 모바일 점검 B6) → 가로 스크롤 --}}
    <div class="flex overflow-x-auto border-b px-5">
        {{-- 현금 탭은 토글 ON 인 회사에만 뜬다 — 목록 자체를 갈아서 「보이는데 안 되는」 상태를 안 만든다. --}}
        @foreach($this->cashEnabled ? ['basic','consignees','savings','cash','claims'] : ['basic','consignees','savings','claims'] as $k)
        <button @click="tab='{{ $k }}'"
                :class="tab==='{{ $k }}' ? 'border-b-2 border-violet-600 text-violet-600' : 'text-gray-500 hover:text-gray-700'"
                class="px-4 py-3 text-sm font-medium transition flex-shrink-0">{{ __('buyer.tab.'.$k) }}</button>
        @endforeach
    </div>

    {{-- 탭 컨텐츠 --}}
    <div class="flex-1 overflow-y-auto px-5 py-5">

        {{-- ── 기본정보 --}}
        <div x-show="tab==='basic'" x-cloak>

            {{-- 회의확장씬 Phase 3-1 (c) (2026-05-23) — 바이어 미수금 게이지 (기존 차량 있는 경우만) --}}
            @if($this->buyerReceivable)
            @php $br = $this->buyerReceivable; @endphp
            <div class="mb-4 rounded-lg border border-gray-200 bg-gray-50 p-3">
                <div class="flex items-center justify-between text-xs text-gray-500 mb-1.5">
                    <span class="font-semibold text-gray-700">{{ __('buyer.receivable.title') }}</span>
                    <span>{{ __('buyer.receivable.summary', ['count' => $br['vehicle_count'], 'amount' => number_format($br['total_krw'])]) }}</span>
                </div>
                {{-- 2026-07-08 jin — 목록/차량관리 행 게이지와 동일하게 통일: '입금률' 채움(반대방향)은 헷갈려서
                     미수 비율만큼 채우고 app.js ratioToColor 와 같은 신호색(초록→노랑→빨강)으로 표시. --}}
                @php
                    $r = max(0, min(1, $br['ratio']));
                    $hue = $r <= 0.5 ? 120 - ($r / 0.5) * 70 : 50 - (($r - 0.5) / 0.5) * 50;   // app.js ratioToColor 동일
                @endphp
                <div class="h-3 bg-white rounded-full overflow-hidden border border-gray-200">
                    @if($br['unpaid_krw'] <= 0)
                    <div class="h-full" style="width:100%; background: hsla(120,65%,50%,.45)"></div>
                    @else
                    <div class="h-full" style="width: {{ number_format($r * 100, 2, '.', '') }}%; background: hsla({{ round($hue) }},65%,50%,.6)"></div>
                    @endif
                </div>
                <div class="mt-1.5 flex items-center justify-between text-xs">
                    @if($br['unpaid_krw'] <= 0)
                    <span class="font-medium text-emerald-700">{{ __('buyer.receivable.fully_paid') }}</span>
                    @else
                    <span class="font-medium text-gray-800">{{ __('buyer.receivable.unpaid', ['amount' => number_format($br['unpaid_krw'])]) }}</span>
                    <span class="font-medium" style="color: hsl({{ round($hue) }},70%,38%)">{{ __('buyer.receivable.unpaid_ratio', ['pct' => number_format($r * 100, 1)]) }}</span>
                    @endif
                </div>
                {{-- 매입 가능 금액 (jin 2026-07-29) — 입금액 × 50% 중 매입 지급으로 쓰고 남은 액수.
                     순수 표시용이라 아무것도 차단하지 않는다(매입등록 락은 ratio 로 별도 판정). --}}
                @if(($br['limit_krw'] ?? 0) > 0)
                @php $depAvail = $br['available_krw']; @endphp
                {{-- 계산 과정을 그대로 보여준다 — 한 줄에 숫자를 몰아넣으면 '사용'이 뭘 뜻하는지 안 보인다(jin 2026-07-29). --}}
                <div class="mt-2 rounded-md border border-violet-200 bg-violet-50/70 px-2.5 py-2">
                    <div class="space-y-1 text-[11px]">
                        <div class="flex items-center justify-between text-violet-700">
                            <span>{{ __('buyer.receivable.room_received', ['pct' => $br['deposit_pct']]) }}</span>
                            <span class="font-mono">₩{{ number_format($br['limit_krw']) }}</span>
                        </div>
                        <div class="flex items-center justify-between text-violet-700">
                            <span>{{ __('buyer.receivable.room_spent') }}</span>
                            <span class="font-mono">− ₩{{ number_format($br['used_krw']) }}</span>
                        </div>
                        <div class="flex items-center justify-between border-t border-violet-200 pt-1">
                            <span class="text-xs font-semibold text-violet-800">{{ __('buyer.receivable.deposit_title') }}</span>
                            <span class="font-mono text-sm font-bold {{ $depAvail > 0 ? 'text-violet-900' : 'text-red-600' }}">₩{{ number_format($depAvail) }}</span>
                        </div>
                    </div>
                    <div class="mt-1.5 text-[11px] text-violet-400">
                        {{ __('buyer.receivable.room_basis', ['paid' => number_format($br['paid_krw']), 'count' => $br['vehicle_count']]) }}
                    </div>
                    <div class="mt-1 text-[11px] {{ $depAvail > 0 ? 'text-violet-600' : 'font-medium text-red-600' }}">
                        {{ $depAvail > 0 ? __('buyer.receivable.deposit_note') : __('buyer.receivable.deposit_note_full') }}
                    </div>
                </div>
                @endif
                {{-- 거래완료 분리 (jin 2026-07-18) — 위 미수/총액은 '진행중'만. 거래완료는 별도 표기(미수율 희석 방지). --}}
                @if(($br['completed_count'] ?? 0) > 0)
                <div class="mt-1.5 flex items-center justify-between border-t border-gray-200 pt-1.5 text-xs text-gray-400">
                    <span>{{ __('buyer.receivable.completed_label') }}</span>
                    <span>{{ __('buyer.receivable.completed_value', ['count' => $br['completed_count'], 'amount' => number_format($br['completed_krw'])]) }}</span>
                </div>
                @endif
                {{-- 선적 후(출고) 분리 (jin 2026-07-20) — 매입 락은 선적 전(국내) 총액 기준. 선적 후는 별도 표기. --}}
                @if(($br['shipped_count'] ?? 0) > 0)
                <div class="mt-1 flex items-center justify-between text-xs text-gray-400">
                    <span>{{ __('buyer.receivable.shipped_label') }}</span>
                    <span>{{ __('buyer.receivable.shipped_value', ['count' => $br['shipped_count'], 'amount' => number_format($br['shipped_krw'])]) }}</span>
                </div>
                @endif
            </div>
            @endif

            {{-- 2026-05-28 — 누적 송금 수수료 (셀러 부담) — 영업 협상 카드용 --}}
            @if($this->buyerFees)
            @php $bf = $this->buyerFees; @endphp
            <div class="mb-4 rounded-lg border border-violet-200 bg-violet-50 p-3">
                <div class="flex items-center justify-between">
                    <div class="text-xs">
                        <div class="font-semibold text-violet-700">{{ __('buyer.fees.title') }}</div>
                        <div class="mt-0.5 text-violet-600">{{ __('buyer.fees.desc') }}</div>
                    </div>
                    <div class="text-right">
                        <div class="text-base font-bold text-violet-700">₩{{ number_format($bf['total_krw']) }}</div>
                        @if($bf['wo_count'] > 0)
                            <div class="text-xs text-violet-500">{{ __('buyer.fees.breakdown', ['fee' => $bf['fee_count'], 'wo' => $bf['wo_count']]) }}</div>
                        @else
                            <div class="text-xs text-violet-500">{{ __('buyer.fees.count', ['count' => $bf['count']]) }}</div>
                        @endif
                    </div>
                </div>
            </div>
            @endif

            <div class="space-y-3">
                <div>
                    <label class="label-base">{{ __('buyer.field.name') }} <span class="text-red-500">*</span></label>
                    <input wire:model="name" type="text" class="input-base" placeholder="{{ __('buyer.field.name_ph') }}" />
                    @error('name')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label class="label-base">{{ __('common.country') }}</label>
                    <x-country-picker name="country_id_str" :value="$country_id_str" />
                </div>
                {{-- 회의확장씬 #5-1 (2026-05-22) — 영업담당자 직접 지정 ([관리] 솔팅 직접 관계) --}}
                <div>
                    <label class="label-base">{{ __('buyer.field.salesman') }}</label>
                    {{-- 🔽 드롭박스콤보공용 (2026-11-22) — 비우면(×) 미지정. 저장 때 같이 간다(deferred). --}}
                    <x-erp.combobox wire:key="buyer-sm-edit-{{ $editingId }}-{{ $salesman_id_str }}" model="salesman_id_str" :options="$this->salesmen"
                        :selected="$salesman_id_str" placeholder="{{ __('buyer.field.salesman_unassigned') }}" deferred />
                    <p class="mt-1 text-xs text-gray-400">{{ __('buyer.field.salesman_note') }}</p>
                    @error('salesman_id_str')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                </div>
                {{-- 🤝 정산 방식 (jin 2026-10-21) — 기본 / 5:5 / 7:3. 고르면 이 바이어 차는 담당자 유형과 무관하게 총마진 × 비율만(차등 없음).
                     정한 뒤 새로 생기는 정산부터 · 담당자가 바뀌면 기본으로. [관리] 이상, karaba 제외. --}}
                @if(auth()->user()?->canApprove() && ! \App\Models\Setting::isKaraba())
                <div class="rounded-lg border border-violet-200 bg-violet-50 p-3" data-buyer-settlement-ratio>
                    <label class="label-base">{{ __('buyer.field.settlement_ratio') }}</label>
                    <div class="flex flex-wrap gap-1">
                        @foreach(['' => __('buyer.field.settlement_ratio_default'), '50' => '5:5', '30' => '7:3'] as $val => $lab)
                        <button type="button" wire:click="$set('settlement_ratio_pct_str', '{{ $val }}')"
                                class="tab-pill {{ $settlement_ratio_pct_str === (string) $val ? 'is-active' : '' }}">{{ $lab }}</button>
                        @endforeach
                    </div>
                    <p class="mt-1 text-[11px] leading-relaxed text-gray-600">{{ __('buyer.field.settlement_ratio_hint') }}</p>
                </div>
                @endif
                {{-- 내수(국내 판매) 바이어 (jin 2026-09-08) — 이 바이어로 판 차량은 내수정산으로 빠진다.
                     정산 공식을 통째로 바꾸므로 승계와 같은 [관리] 이상 권한. --}}
                @if(auth()->user()?->canApprove())
                <div class="rounded-lg border border-teal-200 bg-teal-50 p-3">
                    <label class="flex items-start gap-2 cursor-pointer">
                        <input wire:model.live="is_domestic" type="checkbox" class="mt-0.5 rounded" />
                        <span class="text-sm text-gray-800">
                            {{ __('buyer.field.domestic') }}
                            <span class="mt-1 block text-[11px] leading-relaxed text-gray-600">
                                {{ __('buyer.field.domestic_hint') }}
                            </span>
                        </span>
                    </label>
                    @error('is_domestic')<p class="mt-2 text-xs text-red-500">{{ $message }}</p>@enderror
                    {{-- 🏠 막지 않는 대신 상태를 말한다 (jin 2026-09-16) — 이 바이어에게 아직 원화가
                         아닌 차가 몇 대인지. 그 차들은 통화를 바꾸기 전까지 수출 공식으로 정산된다. --}}
                    @if($this->domesticForeignCount > 0)
                    <p class="mt-2 rounded border border-amber-200 bg-amber-50 px-2 py-1 text-[11px] leading-relaxed text-amber-800">
                        {{ __('vehicle.domestic.buyer_has_foreign', ['count' => $this->domesticForeignCount]) }}
                    </p>
                    @endif
                </div>
                @endif

                @if(Setting::b2bPartnersEnabled())
                {{-- 🤝 B2B 파트너스 (jin 2026-11-01) — 관리대상 체크 + 계약서. 관리 이상만 바꾼다(저장 시 재인가). --}}
                @php $canB2b = (bool) auth()->user()?->canApprove(); @endphp
                <div class="rounded-lg border border-amber-200 bg-amber-50 p-3" data-buyer-b2b>
                    <label class="flex items-start gap-2 {{ $canB2b ? 'cursor-pointer' : '' }}">
                        <input wire:model.live="is_b2b_partner" type="checkbox" class="mt-0.5 rounded" @disabled(! $canB2b) />
                        <span class="text-sm text-gray-800">
                            {{ __('buyer.field.b2b_partner') }}
                            <span class="mt-1 block text-[11px] leading-relaxed text-gray-600">{{ __('buyer.field.b2b_partner_hint') }}</span>
                        </span>
                    </label>
                    {{-- 🏷️ DP·FD 진행 중 — 바이어 단위, 각각(jin 2026-11-17). 차량(거래)별 지정은 판매 탭에서 따로. --}}
                    <div class="mt-2 flex flex-wrap items-center gap-3 border-t border-amber-200 pt-2" data-buyer-deal-flags>
                        <label class="flex items-center gap-1.5 text-sm text-gray-800 {{ $canB2b ? 'cursor-pointer' : '' }}">
                            <input wire:model="is_dp" type="checkbox" class="rounded" @disabled(! $canB2b) />
                            <span class="rounded-full bg-purple-600 px-1.5 py-0.5 text-[10px] font-bold text-white">DP</span> {{ __('buyer.deal.dp_label') }}
                        </label>
                        <label class="flex items-center gap-1.5 text-sm text-gray-800 {{ $canB2b ? 'cursor-pointer' : '' }}">
                            <input wire:model="is_fd" type="checkbox" class="rounded" @disabled(! $canB2b) />
                            <span class="rounded-full bg-blue-600 px-1.5 py-0.5 text-[10px] font-bold text-white">FD</span> {{ __('buyer.deal.fd_label') }}
                        </label>
                        <span class="block w-full text-[11px] leading-relaxed text-gray-600">{{ __('buyer.deal.flags_hint') }}</span>
                    </div>
                    {{-- 📝 B2B 메모 (jin 2026-11-26) — 일반 메모와 따로. B2B 목록 행에 보인다. 관리 이상만 쓴다(저장 시 재인가). --}}
                    <div class="mt-2 border-t border-amber-200 pt-2" data-buyer-b2b-memo>
                        <label class="label-base">{{ __('buyer.field.b2b_memo') }}</label>
                        <textarea wire:model="b2b_memo" class="input-base" rows="2" maxlength="2000" placeholder="{{ __('buyer.field.b2b_memo_ph') }}" @disabled(! $canB2b)></textarea>
                        @error('b2b_memo')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                    </div>
                    @if(! $canB2b)<p class="mt-1 text-[11px] text-gray-500">{{ __('buyer.field.b2b_readonly') }}</p>@endif

                    @if($editingId)
                    <div class="mt-3 border-t border-amber-200 pt-3">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-semibold text-gray-700">{{ __('buyer.field.contracts') }}</span>
                            <span class="text-[10px] text-gray-400">{{ count(array_filter($contractList, fn ($d) => ! $d['superseded'])) }}/{{ \App\Models\BuyerDocument::MAX_PER_BUYER }}</span>
                        </div>
                        <p class="mt-0.5 text-[11px] text-gray-500">{{ __('buyer.field.contracts_hint', ['max' => \App\Models\BuyerDocument::MAX_PER_BUYER]) }}</p>
                        @if($contractList === [])
                            <p class="mt-2 text-xs text-gray-400">{{ __('buyer.field.contract_none') }}</p>
                        @else
                        <ul class="mt-2 space-y-1">
                            @foreach($contractList as $d)
                            <li class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs {{ $d['superseded'] ? 'text-gray-400' : 'text-gray-700' }}" wire:key="bdoc-{{ $d['id'] }}">
                                <span class="rounded bg-white px-1.5 py-0.5 text-[10px] font-semibold {{ $d['superseded'] ? 'text-gray-400' : 'text-amber-700' }}">{{ __('buyer.field.contract_kind_'.$d['kind']) }}</span>
                                <button type="button" wire:click="openContract({{ $d['id'] }})" class="font-medium hover:underline {{ $d['superseded'] ? 'line-through' : '' }}">{{ $d['filename'] }}</button>
                                @if($d['note'])<span class="text-gray-500">— {{ $d['note'] }}</span>@endif
                                <span class="text-[10px] text-gray-400">{{ $d['date'] }}{{ $d['by'] ? ' · '.$d['by'] : '' }}</span>
                                @if($d['superseded'])<span class="text-[10px]">({{ __('buyer.field.contract_superseded') }})</span>
                                @elseif($canB2b)<button type="button" wire:click="startReplaceContract({{ $d['id'] }})" class="text-[10px] text-primary-text hover:underline">{{ __('buyer.field.contract_replace') }}</button>@endif
                            </li>
                            @endforeach
                        </ul>
                        @endif
                        @if($canB2b)
                        <div class="mt-2 grid grid-cols-1 gap-2 rounded border border-amber-200 bg-white p-2 sm:grid-cols-[auto_1fr_auto] sm:items-end">
                            <div>
                                <label class="label-base">{{ __('buyer.field.contract_kind') }}</label>
                                <select wire:model="contract_kind" class="input-base">
                                    <option value="base">{{ __('buyer.field.contract_kind_base') }}</option>
                                    <option value="extra">{{ __('buyer.field.contract_kind_extra') }}</option>
                                </select>
                            </div>
                            <div>
                                <label class="label-base">{{ __('buyer.field.contract_file') }}</label>
                                <input wire:model="contractUpload" type="file" class="input-base text-xs" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.hwp,.hwpx" />
                                @error('contractUpload')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                            </div>
                            <div class="flex gap-1">
                                <button type="button" wire:click="addContract" wire:loading.attr="disabled" wire:target="contractUpload,addContract" class="btn-primary text-xs py-1.5 px-3">
                                    {{ $contractReplaceId ? __('buyer.field.contract_replace') : __('buyer.field.contract_add') }}
                                </button>
                                @if($contractReplaceId)<button type="button" wire:click="cancelReplaceContract" class="rounded border border-gray-300 px-2 py-1.5 text-xs text-gray-600">{{ __('common.cancel') }}</button>@endif
                            </div>
                            <div class="sm:col-span-3">
                                <input wire:model="contract_note" type="text" class="input-base" maxlength="200" placeholder="{{ __('buyer.field.contract_note_ph') }}" />
                            </div>
                        </div>
                        @endif
                    </div>
                    @endif
                </div>
                @endif

                {{-- 퇴사자 승계 바이어 (jin 2026-08-04) — 사내직원 정산 건당 5만원 고정. [관리] 이상만 --}}
                @if(auth()->user()?->canApprove())
                <div class="rounded-lg border border-amber-200 bg-amber-50 p-3">
                    <label class="flex items-start gap-2 cursor-pointer">
                        <input wire:model.live="is_inherited" type="checkbox" class="mt-0.5 rounded" />
                        <span class="text-sm text-gray-800">
                            {{ __('buyer.field.inherited') }}
                            <span class="mt-1 block text-[11px] leading-relaxed text-gray-600">
                                {{ __('buyer.field.inherited_hint') }}
                            </span>
                        </span>
                    </label>
                    @if($is_inherited)
                    <p class="mt-3 text-[11px] leading-relaxed text-gray-500">{{ __('buyer.field.inherited_optional_note') }}</p>
                    <div class="mt-2 grid grid-cols-2 gap-3">
                        <div>
                            <label class="label-base">{{ __('buyer.field.inherited_from') }}</label>
                            <select wire:model="inherited_from_salesman_id_str" class="input-base">
                                <option value="">-</option>
                                @foreach($this->salesmen as $s)
                                <option value="{{ $s->id }}">{{ $s->name }}</option>
                                @endforeach
                            </select>
                            @error('inherited_from_salesman_id_str')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label class="label-base">{{ __('buyer.field.inherited_at') }}</label>
                            <input wire:model="inherited_at" type="text" data-date class="input-base" placeholder="2026-08-04" />
                            @error('inherited_at')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    @endif
                </div>

                @endif
                {{-- 🔒 락 기준선 — **보기는 관리 이상, 고치기는 시스템관리자**(jin 2026-08-24 분리).
                     실무자가 자기가 막히면 자기가 풀 수 있으면 락이 통제로서 의미가 없다(그래서 편집은 super).
                     그렇다고 숨겨 두면 「이 바이어가 왜 막혔나」를 아무도 못 봐서 문의가 전부 super 에게 몰린다.
                     ⇒ 값·근거는 보여주고 입력만 잠근다. 저장 시 재인가는 그대로다(SKILLS §8 #26).
                     💳 무담보 한도는 **업무관리자 이상**이 고친다(jin 2026-09-29 — 요청이 전부 super 에게 몰려서).
                        08-21 엔 락 % 와 같은 무게로 super 전용이었다. 락 % 는 그대로 super. 저장 재인가는 save() 가 갈라 본다. --}}
                @php $canEditLocks = (bool) auth()->user()?->isSuperAdmin(); $canEditUnsecured = (bool) auth()->user()?->canAccessAdmin(); @endphp
                @if(auth()->user()?->canViewOperationLogs())
                {{-- 바이어별 락 필요입금률 — 전역 설정보다 먼저 적용된다. 비우면 전역값. --}}
                <div class="rounded-lg border border-rose-200 bg-rose-50 p-3">
                    <div class="text-sm font-semibold text-gray-800">{{ __('buyer.field.lock_section') }}</div>
                    <p class="mt-1 text-[11px] leading-relaxed text-gray-600">{{ __('buyer.field.lock_hint') }}</p>
                    <div class="mt-3 grid grid-cols-2 gap-3">
                        @foreach(['shipping_entry' => 'lock_shipping_entry_pct_str', 'purchase_registration' => 'lock_purchase_registration_pct_str'] as $lockKey => $prop)
                        <div>
                            <label class="label-base">{{ __('buyer.field.lock_'.$lockKey) }}</label>
                            <div class="flex items-center gap-1">
                                <input wire:model="{{ $prop }}" type="number" min="0" max="100" inputmode="numeric"
                                       @disabled(! $canEditLocks)
                                       class="input-base disabled:cursor-not-allowed disabled:bg-gray-100 disabled:text-gray-500"
                                       placeholder="{{ \App\Models\Setting::lockRequiredPaidPct($lockKey) }}" />
                                <span class="text-sm text-gray-500">%</span>
                            </div>
                            <p class="mt-1 text-[11px] text-gray-500">
                                {{ __('buyer.field.lock_global', ['pct' => \App\Models\Setting::lockRequiredPaidPct($lockKey)]) }}
                            </p>
                            @error($prop)<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                        </div>
                        @endforeach
                    </div>
                    <p class="mt-2 text-[11px] leading-relaxed text-amber-700">{{ __('buyer.field.lock_zero_note') }}</p>
                    @unless($canEditLocks)
                    <p class="mt-1 text-[11px] leading-relaxed text-gray-500">{{ __('buyer.field.lock_readonly') }}</p>
                    @endunless

                    {{-- 신용도 제안 (jin 2026-08-21) — **보여주기만 한다.** [적용]은 위 입력칸을 채울 뿐이고,
                         DB 로 가려면 [저장]을 눌러야 한다. 총점만 던지지 않고 축마다 왜 그 점수인지 찍는다 —
                         지금 손실 이력은 운영에 사실상 0건이라 전원이 만점이다. 그 사실이 화면에 안 보이면
                         "72점 B등급"이 실제보다 근거 있어 보인다. --}}
                    @php $credit = $this->creditScore; @endphp
                    @if($editingId && $credit)
                    <div class="mt-3 border-t border-rose-200 pt-3">
                        @if(! $credit['available'])
                        <p class="text-[11px] leading-relaxed text-gray-500">{{ __('buyer.field.credit_unavailable') }}</p>
                        @else
                        <div class="flex items-center justify-between">
                            <div class="text-sm text-gray-800">
                                {{ __('buyer.field.credit_score', ['score' => $credit['score']]) }}
                                <span class="ml-1 rounded px-1.5 py-0.5 text-xs font-bold
                                    {{ in_array($credit['grade'], ['A','B']) ? 'bg-emerald-100 text-emerald-700' : ($credit['grade'] === 'C' ? 'bg-amber-100 text-amber-700' : 'bg-red-100 text-red-700') }}">
                                    {{ $credit['grade'] }}
                                </span>
                                @if($credit['capped_by_loss'])
                                <span class="ml-1 text-[11px] text-red-600">{{ __('buyer.field.credit_loss_capped') }}</span>
                                @endif
                            </div>
                            @if($canEditLocks)
                            <button type="button" wire:click="applyRecommendedLocks"
                                    class="rounded border border-rose-300 bg-white px-2 py-1 text-xs text-rose-700 hover:bg-rose-100">
                                {{ __('buyer.field.credit_apply', [
                                    'entry' => $credit['recommended']['shipping_entry'],
                                    'purchase' => $credit['recommended']['purchase_registration'],
                                ]) }}
                            </button>
                            @endif
                        </div>
                        <dl class="mt-2 space-y-0.5">
                            @foreach($credit['axes'] as $axis)
                            <div class="flex items-baseline gap-2 text-[11px]">
                                <dt class="w-14 shrink-0 text-gray-500">{{ $axis['label'] }}</dt>
                                <dd class="w-12 shrink-0 tabular-nums text-gray-700">{{ $axis['score'] }}/{{ $axis['max'] }}</dd>
                                <dd class="text-gray-500">{{ $axis['why'] }}</dd>
                            </div>
                            @endforeach
                        </dl>
                        {{-- 어긋남 표시 — 한 번 넣은 값은 고정이라 점수가 내려가도 안 따라온다.
                             이게 없으면 넣어놓고 잊어버린다. --}}
                        @php
                            $mismatch = [];
                            foreach (['shipping_entry' => $lock_shipping_entry_pct_str, 'purchase_registration' => $lock_purchase_registration_pct_str] as $k => $cur) {
                                if (trim((string) $cur) !== '' && (int) $cur !== $credit['recommended'][$k]) {
                                    $mismatch[] = __('buyer.field.lock_'.$k).' '.(int) $cur.'% → '.$credit['recommended'][$k].'%';
                                }
                            }
                        @endphp
                        @if($mismatch)
                        <p class="mt-2 text-[11px] leading-relaxed text-amber-700">
                            {{ __('buyer.field.credit_mismatch', ['list' => implode(' · ', $mismatch)]) }}
                        </p>
                        @endif
                        @endif
                    </div>
                    @endif
                </div>

                {{-- 무담보 한도 (jin 2026-08-10) — 담보(선적 전 국내 차량)가 없어도 이 금액까지 매입 허용. --}}
                @php $ug = $this->buyerReceivable; @endphp
                <div class="rounded-lg border border-indigo-200 bg-indigo-50 p-3">
                    <label class="label-base">{{ __('buyer.field.unsecured_limit') }}</label>
                    <input wire:model="unsecured_limit_krw_str" type="text" data-money inputmode="numeric"
                           @disabled(! $canEditUnsecured)
                           class="input-base disabled:cursor-not-allowed disabled:bg-gray-100 disabled:text-gray-500"
                           placeholder="{{ __('buyer.field.unsecured_limit_ph') }}" />
                    <p class="mt-1 text-[11px] leading-relaxed text-gray-600">{{ __('buyer.field.unsecured_limit_hint') }}</p>
                    @unless($canEditUnsecured)
                    {{-- role=관리 일반 사용자 — 보이지만 못 고친다(락 % 안내와 문구가 다르다: 여기는 업무관리자 이상). --}}
                    <p class="mt-1 text-[11px] leading-relaxed text-gray-500">{{ __('buyer.field.unsecured_readonly') }}</p>
                    @endunless

                    @if($editingId && $ug && ($ug['unsecured_limit_krw'] ?? 0) > 0)
                    {{-- 무담보분 잔액만 보여준다 (jin 2026-08-10) — 담보 한도·총액·전체 사용액까지 같이 늘어놓으니
                         복잡하고, 무엇보다 담보 한도를 이미 넘긴 바이어는 「남은 여력 0」으로 보여
                         "한도를 줬는데 못 쓴다"는 오해를 부른다. 여기 숫자는 무담보분만이다. --}}
                    <div class="mt-3 flex items-center justify-between border-t border-indigo-200 pt-2 text-sm">
                        <span class="text-gray-600">{{ __('buyer.field.unsecured_available') }}</span>
                        <span class="font-bold {{ $ug['unsecured_available_krw'] > 0 ? 'text-emerald-700' : 'text-red-600' }}">
                            ₩{{ number_format($ug['unsecured_available_krw']) }}
                            @if($ug['unsecured_used_krw'] > 0)
                                <span class="ml-1 text-[11px] font-normal text-gray-500">({{ __('buyer.field.unsecured_used', ['amount' => number_format($ug['unsecured_used_krw'])]) }})</span>
                            @endif
                        </span>
                    </div>
                    @if($ug['unsecured_used_krw'] <= 0)
                    <p class="mt-1 text-[11px] text-gray-500">{{ __('buyer.field.unsecured_untouched') }}</p>
                    @endif
                    @if(($ug['shipped_unpaid_krw'] ?? 0) > 0)
                    {{-- 선적 후 미수는 한도 계산에 **안 들어간다**(jin 2026-08-10 — 이번 범위 밖).
                         한도를 얼마로 줄지 판단할 때 보라고 표시만 한다. --}}
                    <p class="mt-1.5 text-[11px] text-amber-700">
                        {{ __('buyer.field.shipped_unpaid_note', ['amount' => number_format($ug['shipped_unpaid_krw'])]) }}
                    </p>
                    @endif
                    @endif
                </div>
                @endif
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="label-base">{{ __('buyer.field.contact_name') }}</label>
                        <input wire:model="contact_name" type="text" class="input-base" />
                    </div>
                    <div>
                        <label class="label-base">{{ __('common.phone') }}</label>
                        <input wire:model="contact_phone" type="text" class="input-base" />
                    </div>
                </div>
                <div>
                    <label class="label-base">{{ __('common.email') }}</label>
                    <input wire:model="contact_email" type="email" class="input-base" />
                </div>
                <div>
                    <label class="label-base">{{ __('buyer.field.passport_id') }}</label>
                    <input wire:model="passport_id" type="text" class="input-base" maxlength="50" placeholder="{{ __('buyer.field.passport_id_ph') }}" />
                    <p class="mt-1 text-xs text-gray-400">{{ __('buyer.field.passport_id_hint') }}</p>
                </div>
                <div>
                    <label class="label-base">{{ __('common.address') }}</label>
                    <input wire:model="address" type="text" class="input-base" />
                </div>
                <div>
                    <label class="label-base">{{ __('common.memo') }}</label>
                    <textarea wire:model="memo" class="input-base" rows="2"></textarea>
                </div>
                {{-- 🗺️ 포털·지도 정보 (ssancar 2단계, jin 2026-11-01) — 사진/로고·홈페이지·주소·도시·WhatsApp 은 실무자 기입. 공개지도 동의·API 연동은 관리 이상. --}}
                <div class="rounded-lg border border-sky-200 bg-sky-50 p-3 space-y-2" data-buyer-portal>
                    <div class="text-xs font-semibold text-gray-700">{{ __('buyer.field.portal_section') }}</div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="label-base">{{ __('buyer.field.website') }}</label>
                            <input wire:model="website" type="text" class="input-base" maxlength="200" placeholder="https://" />
                            @error('website')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label class="label-base">{{ __('buyer.field.city') }}</label>
                            <input wire:model="city" type="text" class="input-base" maxlength="100" />
                        </div>
                    </div>
                    <div>
                        <label class="label-base">{{ __('buyer.field.office_address') }}</label>
                        <input wire:model="office_address" type="text" class="input-base" maxlength="200" />
                    </div>
                    <div>
                        <label class="label-base">{{ __('buyer.field.whatsapp_phone') }}</label>
                        <input wire:model="whatsapp_phone" type="text" class="input-base" maxlength="30" placeholder="+383 …" />
                        <p class="mt-1 text-[11px] text-gray-500">{{ __('buyer.field.whatsapp_hint') }}</p>
                    </div>
                    <div>
                        <label class="label-base">{{ __('buyer.field.photo') }}</label>
                        <div class="flex items-start gap-3">
                            @if($photoUrl && ! $removePhoto)
                                <img src="{{ $photoUrl }}" alt="" class="h-14 w-14 rounded border border-gray-200 object-cover bg-white" />
                            @endif
                            <div class="flex-1">
                                <input wire:model="photoUpload" type="file" accept="image/*" class="input-base text-xs" />
                                @error('photoUpload')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                                <p class="mt-1 text-[11px] text-gray-500">{{ __('buyer.field.photo_hint') }}</p>
                                @if($photoUrl)
                                <label class="mt-1 flex items-center gap-1 text-[11px] text-red-600 cursor-pointer"><input wire:model.live="removePhoto" type="checkbox" class="rounded" /> {{ __('buyer.field.photo_remove') }}</label>
                                @endif
                            </div>
                        </div>
                    </div>
                    @if(auth()->user()?->canApprove())
                    {{-- 🚫 「공개 지도 이름 노출 동의」 체크칸 제거 (jin 2026-11-03) — ERP 는 데이터만 보내고 공개 여부는 ssancar.com 관리자가
                         정한다(연동 전 규칙). 값은 그대로 남아 하위호환으로 포털 응답에 계속 실린다(ssancar 는 읽지 않는다). --}}
                    <label class="flex items-center gap-2 cursor-pointer text-sm text-gray-800">
                        <input wire:model="api_linked" type="checkbox" class="rounded" /> {{ __('buyer.field.api_linked') }}
                    </label>
                    @endif
                </div>
                <div>
                    <label class="flex items-center gap-2 text-sm text-gray-600 cursor-pointer">
                        <input wire:model="is_active" type="checkbox" class="rounded" /> {{ __('common.active') }}
                    </label>
                </div>
            </div>
        </div>

        {{-- ── 컨사이니 --}}
        <div x-show="tab==='consignees'" x-cloak>
            @if(!$editingId)
            <p class="text-sm text-gray-400">{{ __('buyer.cons.save_first') }}</p>
            @else
            <div class="space-y-2">
                @forelse($consigneeList as $c)
                <div class="flex items-center justify-between rounded-lg border border-gray-200 px-3 py-2.5">
                    <div>
                        <div class="text-sm font-medium text-gray-800">{{ $c['name'] }}</div>
                        <div class="text-xs text-gray-400">{{ $c['country_name'] }}{{ $c['contact_email'] ? ' · '.$c['contact_email'] : '' }}</div>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="badge {{ $c['is_active'] ? 'badge-green' : 'badge-gray' }} text-[10px]">{{ $c['is_active'] ? __('common.active') : __('common.inactive') }}</span>
                        <button wire:click="openConsigneeForm({{ $c['id'] }})" class="text-xs text-violet-600 hover:underline">{{ __('common.edit') }}</button>
                        <button wire:click="deleteConsignee({{ $c['id'] }})"
                                wire:confirm="{{ __('buyer.cons.delete_confirm') }}"
                                class="text-xs text-red-400 hover:text-red-600">{{ __('common.delete') }}</button>
                    </div>
                </div>
                @empty
                <p class="text-sm text-gray-400">{{ __('buyer.cons.empty') }}</p>
                @endforelse

                {{-- 추가 버튼 --}}
                @if(!$showConsigneeForm)
                <button wire:click="openConsigneeForm()" class="mt-2 text-sm text-violet-600 hover:underline">{{ __('buyer.cons.add') }}</button>
                @endif
            </div>

            {{-- 인라인 폼 --}}
            @if($showConsigneeForm)
            <div class="mt-4 rounded-xl border border-violet-200 bg-violet-50 p-4 space-y-3">
                <h3 class="text-sm font-semibold text-violet-700">{{ $editConsigneeId ? __('buyer.cons.form_edit') : __('buyer.cons.form_add') }}</h3>
                <div>
                    <label class="label-base">{{ __('buyer.cons.name') }} <span class="text-red-500">*</span></label>
                    <input wire:model="cons_name" type="text" class="input-base" />
                    @error('cons_name')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                </div>
                {{-- ID 종류 선택은 제거(jin 2026-08-06) — 실무에서 구분할 일이 없었고, 서류도
                     id_value 만 쓴다(DocValue::consigneeIdValue). 컬럼·기존 데이터는 그대로 둔다. --}}
                <div>
                    <label class="label-base">{{ __('buyer.cons.id_value') }}</label>
                    <input wire:model="cons_id_value" type="text" class="input-base" maxlength="50" />
                    @error('cons_id_value')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label class="label-base">{{ __('common.country') }}</label>
                    <x-country-picker name="cons_country_id_str" :value="$cons_country_id_str" />
                </div>
                {{-- deep-interview 2026-05-28 Q1 — EORI/TAX --}}
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="label-base">EORI Number</label>
                        <input wire:model="cons_eori_number" type="text" class="input-base" placeholder="{{ __('buyer.field.eori_ph') }}" />
                    </div>
                    <div>
                        <label class="label-base">TAX Number</label>
                        <input wire:model="cons_tax_number" type="text" class="input-base" placeholder="{{ __('buyer.field.tax_ph') }}" />
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="label-base">{{ __('common.contact') }}</label>
                        <input wire:model="cons_contact_name" type="text" class="input-base" />
                    </div>
                    <div>
                        <label class="label-base">{{ __('common.email') }}</label>
                        <input wire:model="cons_contact_email" type="email" class="input-base" />
                    </div>
                    <div>
                        <label class="label-base">{{ __('common.phone') }}</label>
                        <input wire:model="cons_contact_phone" type="text" class="input-base" />
                    </div>
                </div>
                <div>
                    <label class="label-base">{{ __('common.address') }}</label>
                    <input wire:model="cons_address" type="text" class="input-base" />
                </div>
                <div>
                    <label class="label-base">{{ __('common.memo') }}</label>
                    <textarea wire:model="cons_memo" class="input-base" rows="1"></textarea>
                </div>
                <div>
                    <label class="flex items-center gap-2 text-sm cursor-pointer">
                        <input wire:model="cons_is_active" type="checkbox" class="rounded" /> {{ __('common.active') }}
                    </label>
                </div>
                <div class="flex gap-2 pt-1">
                    <button wire:click="saveConsignee" class="btn-primary text-xs py-1.5 px-3">{{ __('common.save') }}</button>
                    <button wire:click="closeConsigneeForm" class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs text-gray-600">{{ __('common.cancel') }}</button>
                </div>
            </div>
            @endif
            @endif
        </div>

        {{-- ── 클레임 (jin 2026-11-11 — board 결재 끝난 클레임, 적립금과 별도) --}}
        <div x-show="tab==='claims'" x-cloak data-buyer-claims>
            @if(!$editingId)
            <p class="text-sm text-gray-400">{{ __('buyer.claims.save_first') }}</p>
            @else
            @php $cl = $this->buyerClaims; @endphp
            <div class="mb-4 grid grid-cols-2 gap-2 sm:grid-cols-4">
                <div class="rounded-lg border border-gray-200 bg-white p-3"><div class="text-xs text-gray-500">{{ __('buyer.claims.count') }}</div><div class="text-lg font-bold text-gray-800">{{ $cl['count'] }}</div></div>
                <div class="rounded-lg border border-gray-200 bg-white p-3"><div class="text-xs text-gray-500">{{ __('buyer.claims.accepted') }}</div><div class="text-lg font-bold text-green-700">{{ $cl['accepted'] }}</div></div>
                <div class="rounded-lg border border-gray-200 bg-white p-3"><div class="text-xs text-gray-500">{{ __('buyer.claims.declined') }}</div><div class="text-lg font-bold text-gray-700">{{ $cl['declined'] }}</div></div>
                <div class="rounded-lg border border-gray-200 bg-white p-3"><div class="text-xs text-gray-500">{{ __('buyer.claims.sum') }}</div>
                    <div class="text-sm font-bold text-gray-800">@forelse($cl['sums'] as $cur => $amt)<span class="block">{{ $cur }} {{ number_format($amt, 2) }}</span>@empty — @endforelse</div></div>
            </div>
            @if($cl['board_count'] !== null)
                <p class="mb-3 text-xs text-gray-500">{{ __('buyer.claims.board_count', ['n' => $cl['board_count']]) }}</p>
            @endif
            {{-- 🧾 발생·사용 원장 (jin 2026-11-27 «적립금탭처럼») — 통화별 남은 금액 + 달마다 묶은 내역. 읽기 전용(발생 = board 결재, 사용 = 차량 판매탭). --}}
            @php $lg = $this->buyerClaimLedger; @endphp
            @if($lg['balances'] !== [])
            @php $lgMax = max(array_map('abs', $lg['balances'])) ?: 1; @endphp
            <div class="mb-4 space-y-2 rounded-lg border border-gray-200 bg-gray-50 p-3" data-claim-balances>
                <div class="text-[10px] font-semibold uppercase text-gray-400">{{ __('buyer.claims.balances_title') }}</div>
                @foreach($lg['balances'] as $cur => $bal)
                <div data-claim-balance="{{ $cur }}">
                    <div class="flex items-center gap-2 text-xs">
                        <span class="w-10 shrink-0 font-mono font-semibold text-gray-600">{{ $cur }}</span>
                        <div class="h-3 flex-1 overflow-hidden rounded-full border border-gray-200 bg-white">
                            <div class="h-full {{ $bal > 0 ? 'bg-emerald-400' : 'bg-gray-300' }}" style="width: {{ max(2, min(100, abs($bal) / $lgMax * 100)) }}%"></div>
                        </div>
                        <span class="w-28 shrink-0 text-right font-medium tabular-nums {{ $bal > 0 ? 'text-emerald-700' : 'text-gray-500' }}">{{ number_format($bal, 2) }}</span>
                    </div>
                    @if(! empty($lg['next'][$cur]))
                    <div class="mt-1 pl-12">
                        <span class="inline-flex items-center gap-1.5 rounded-md border border-primary-light bg-primary-light/50 px-2 py-1 text-xs font-medium text-primary-text" data-claim-next>
                            <span class="text-[13px] leading-none">↓</span>
                            {{ __('buyer.claims.next_out_line', ['date' => $lg['next'][$cur]['date'], 'vehicle' => $lg['next'][$cur]['vehicle_number'] ?: '—', 'amount' => number_format($lg['next'][$cur]['remaining'], 2)]) }}
                        </span>
                    </div>
                    @endif
                </div>
                @endforeach
                <p class="text-[11px] text-gray-500">{{ __('buyer.claims.ledger_hint') }}</p>
            </div>

            <div class="mb-5 overflow-x-auto rounded-lg border border-gray-200" data-claim-ledger>
                <table class="w-full text-left text-xs">
                    <thead class="bg-gray-50 text-gray-500">
                        <tr>
                            <th class="px-2 py-2">{{ __('buyer.claims.col_date') }}</th>
                            <th class="px-2 py-2">{{ __('buyer.claims.lg_kind') }}</th>
                            <th class="px-2 py-2">{{ __('buyer.claims.col_vehicle') }}</th>
                            <th class="px-2 py-2 text-right">{{ __('buyer.claims.lg_amount') }}</th>
                            <th class="px-2 py-2 text-right">{{ __('buyer.claims.lg_balance') }}</th>
                            <th></th>
                        </tr>
                    </thead>
                    @foreach($lg['months'] as $ym => $monthRows)
                    <tbody x-data="{ open: {{ $loop->first ? 'true' : 'false' }}, sel: null }" wire:key="clm-{{ $ym }}" data-claim-month="{{ $ym }}">
                        <tr class="cursor-pointer select-none border-t border-gray-200 bg-gray-100/80 hover:bg-gray-100" @click="open = !open">
                            <td colspan="6" class="px-2 py-1.5 text-[11px] font-semibold text-gray-600">
                                <span x-text="open ? '▾' : '▸'"></span> {{ $ym }} <span class="font-normal text-gray-400">· {{ __('buyer.claims.month_count', ['n' => count($monthRows)]) }}</span>
                            </td>
                        </tr>
                        @foreach($monthRows as $e)
                        <tr x-show="open" class="cursor-pointer border-t border-gray-100 hover:bg-violet-50/40" :class="sel === '{{ $e['key'] }}' && 'bg-violet-50/60'"
                            @click="sel = sel === '{{ $e['key'] }}' ? null : '{{ $e['key'] }}'" data-claim-ledger-row="{{ $e['kind'] }}">
                            <td class="px-2 py-2 whitespace-nowrap text-gray-500">{{ substr($e['at'], 5, 5) }}</td>
                            <td class="px-2 py-2 whitespace-nowrap font-medium {{ $e['kind'] === 'in' ? 'text-green-600' : 'text-red-500' }}">{{ __('buyer.claims.lg_'.$e['kind']) }}</td>
                            <td class="px-2 py-2 whitespace-nowrap font-mono text-gray-700">{{ $e['vehicle_number'] ?: '—' }}</td>
                            <td class="px-2 py-2 whitespace-nowrap text-right font-mono {{ $e['amount'] >= 0 ? 'text-green-600' : 'text-red-500' }}">
                                {{ $e['amount'] >= 0 ? '+' : '' }}{{ number_format($e['amount'], 2) }}@if($lg['multi']) <span class="text-[10px] text-gray-400">{{ $e['currency'] }}</span>@endif
                            </td>
                            <td class="px-2 py-2 whitespace-nowrap text-right font-mono text-gray-700">{{ number_format($e['balance'], 2) }}</td>
                            <td class="pr-2 text-right text-gray-300"><span x-text="sel === '{{ $e['key'] }}' ? '⌄' : '›'"></span></td>
                        </tr>
                        <tr x-show="open && sel === '{{ $e['key'] }}'" x-cloak class="bg-violet-50/40">
                            <td colspan="6" class="px-3 pb-3 pt-1 text-[11px] leading-relaxed text-gray-600" data-claim-ledger-detail>
                                @if($e['kind'] === 'in')
                                    <div>
                                        {{ $e['type'] ? __('buyer.claims.type_'.$e['type']).' · ' : '' }}{{ __('buyer.claims.lg_used', ['amount' => number_format($e['used'], 2)]) }} ·
                                        @if($e['left'] > 0.004)<span class="text-emerald-700">{{ __('buyer.claims.lg_left', ['amount' => number_format($e['left'], 2)]) }}</span>@else{{ __('buyer.claims.lg_spent') }}@endif
                                    </div>
                                @else
                                    <div><span class="mr-1 text-gray-400">{{ __('buyer.claims.lg_from') }}</span>
                                        @foreach($e['parts'] as $pt){{ $loop->first ? '' : ' · ' }}{{ __('buyer.claims.lg_take_line', ['date' => $pt['date'], 'vehicle' => $pt['vehicle_number'] ?: '—', 'amount' => number_format($pt['amount'], 2), 'left' => number_format($pt['left'], 2)]) }}@endforeach
                                    </div>
                                @endif
                                <div class="mt-1 flex flex-wrap items-center justify-between gap-2 text-gray-400">
                                    <span>{{ $e['at'] }} · {{ $e['currency'] }}@if($e['by'] !== '') · {{ $e['by'] }}@endif</span>
                                    @if($e['vehicle_id'])
                                    <a href="{{ route('erp.vehicles.index', ['openVehicle' => $e['vehicle_id']]) }}" wire:navigate @click.stop
                                       class="rounded border border-gray-200 bg-white px-2 py-0.5 text-[11px] text-blue-700 hover:border-blue-300" data-claim-open-vehicle>{{ __('buyer.claims.lg_open_vehicle') }}</a>
                                    @endif
                                </div>
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                    @endforeach
                </table>
            </div>
            <h3 class="mb-2 text-xs font-semibold uppercase tracking-wider text-gray-500">{{ __('buyer.claims.list_title') }}</h3>
            @endif

            @if($cl['count'] === 0)
                <p class="text-sm text-gray-400">{{ __('buyer.claims.empty') }}</p>
            @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[560px] text-xs">
                    <thead><tr class="border-b text-left text-gray-500">
                        <th class="px-2 py-1.5">{{ __('buyer.claims.col_date') }}</th><th class="px-2 py-1.5">{{ __('buyer.claims.col_vehicle') }}</th>
                        <th class="px-2 py-1.5">{{ __('buyer.claims.col_result') }}</th><th class="px-2 py-1.5">{{ __('buyer.claims.col_type') }}</th>
                        <th class="px-2 py-1.5 text-right">{{ __('buyer.claims.col_amount') }}</th><th class="px-2 py-1.5">{{ __('buyer.claims.col_reason') }}</th>
                    </tr></thead>
                    @foreach($cl['groups'] as $g)
                    @php $isBundle = $g['bundle'] !== null; @endphp
                    <tbody @if($isBundle) x-data="{ open: false }" data-claim-bundle="{{ $g['bundle'] }}" @endif wire:key="claim-group-{{ $g['bundle'] ?? $g['rows'][0]->id }}">
                    @if($isBundle)
                        @php $dates = collect($g['rows'])->pluck('approved_at')->filter(); @endphp
                        <tr class="cursor-pointer border-b border-gray-200 bg-gray-50 align-top hover:bg-gray-100" @click="open = !open">
                            <td class="px-2 py-1.5 whitespace-nowrap">{{ $dates->min()?->format('Y-m-d') ?? '—' }}@if($dates->count() && $dates->min()->format('Y-m-d') !== $dates->max()->format('Y-m-d')) ~ {{ $dates->max()->format('m-d') }}@endif</td>
                            <td class="px-2 py-1.5 whitespace-nowrap font-semibold text-gray-800"><span x-text="open ? '▾' : '▸'">▸</span> {{ __('buyer.claims.bundle', ['n' => count($g['rows'])]) }}</td>
                            <td class="px-2 py-1.5 whitespace-nowrap text-gray-500" colspan="2">{{ $g['bundle'] }}</td>
                            <td class="px-2 py-1.5 whitespace-nowrap text-right font-mono font-semibold" data-claim-bundle-total>{{ $g['currency'] }} {{ number_format($g['total'], 2) }}</td>
                            <td class="px-2 py-1.5 text-gray-500">{{ __('buyer.claims.bundle_hint') }}</td>
                        </tr>
                    @endif
                    @foreach($g['rows'] as $c)
                        <tr class="border-b border-gray-100 align-top" @if($isBundle) x-show="open" x-cloak @endif>
                            <td class="px-2 py-1.5 whitespace-nowrap">{{ $c->approved_at?->format('Y-m-d') ?? '—' }}</td>
                            <td class="px-2 py-1.5 whitespace-nowrap">@if($isBundle)<span class="text-gray-300">└ </span>@endif{{ $c->vehicle_number ?? '—' }}</td>
                            <td class="px-2 py-1.5 whitespace-nowrap"><span class="badge {{ $c->result === 'accepted' ? 'badge-green' : 'badge-gray' }}">{{ __('buyer.claims.result_'.$c->result) }}</span></td>
                            <td class="px-2 py-1.5 whitespace-nowrap">{{ $c->compensation_type ? __('buyer.claims.type_'.$c->compensation_type) : '—' }}</td>
                            <td class="px-2 py-1.5 whitespace-nowrap text-right font-mono">{{ $c->currency }} {{ number_format((float) $c->confirmed_amount, 2) }}</td>
                            <td class="px-2 py-1.5 text-gray-600"><span @if(mb_strlen((string) $c->result_reason) > 80) title="{{ $c->result_reason }}" class="cursor-help" @endif data-claim-reason>{{ \Illuminate\Support\Str::limit((string) $c->result_reason, 80) }}</span>@if($c->handler_name)<span class="block text-gray-400">{{ $c->handler_name }}@if($c->approved_by_name) · {{ $c->approved_by_name }}@endif</span>@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                    @endforeach
                </table>
            </div>
            @endif
            @endif
        </div>

        {{-- ── 적립금 --}}
        <div x-show="tab==='savings'" x-cloak>
            @if(!$editingId)
            <p class="text-sm text-gray-400">{{ __('buyer.savings.save_first') }}</p>
            @else

            {{-- 회의확장씬 #12 Phase 3-1 (b) (2026-05-23) — 카드 → 통화별 게이지 변환 --}}
            @if(count($balances))
            @php
                // 게이지 정규화 기준 — 모든 통화 잔액 절대값 중 최대
                $maxBal = max(array_map(fn ($v) => abs((float) $v), $balances));
                $maxBal = $maxBal > 0 ? $maxBal : 1;   // div by 0 방지
            @endphp
            <div class="mb-4 rounded-lg border border-gray-200 bg-gray-50 p-3 space-y-2">
                <div class="text-[10px] font-semibold uppercase text-gray-400">{{ __('buyer.savings.balances_title') }}</div>
                @foreach($balances as $cur => $bal)
                @php
                    $bal = (float) $bal;
                    $pct = $maxBal > 0 ? max(2, min(100, abs($bal) / $maxBal * 100)) : 0;
                    $isNeg = $bal < 0;
                    $barColor = $isNeg ? 'bg-red-400' : ($bal > 0 ? 'bg-emerald-400' : 'bg-gray-300');
                    $textColor = $isNeg ? 'text-red-600' : ($bal > 0 ? 'text-emerald-700' : 'text-gray-500');
                @endphp
                @php
                    $k    = $balancesKrw[$cur] ?? null;
                    $next = $lots[$cur][0] ?? null;   // 선입선출로 다음에 나갈 적립분
                @endphp
                <div>
                    <div class="flex items-center gap-2 text-xs">
                        <span class="w-10 shrink-0 font-mono font-semibold text-gray-600">{{ $cur }}</span>
                        <div class="h-3 flex-1 overflow-hidden rounded-full border border-gray-200 bg-white">
                            <div class="h-full {{ $barColor }}" style="width: {{ $pct }}%"></div>
                        </div>
                        <span class="w-28 shrink-0 text-right font-medium tabular-nums {{ $textColor }}">{{ number_format($bal, 2) }}</span>
                        {{-- 원화 병기 (jin 2026-07-29) — 적립 시점 환율 × 선입선출 잔여분 --}}
                        <span class="hidden w-32 shrink-0 text-right text-[11px] tabular-nums text-gray-500 sm:block">
                            @if($k && ($k['krw'] > 0 || $k['unrated'] <= 0))
                                ≈ {{ number_format($k['krw']) }}{{ __('buyer.savings.won') }}
                            @else
                                —
                            @endif
                        </span>
                    </div>
                    {{-- 폰: 원화 병기는 아랫줄로(위 줄에 두면 게이지가 20px 로 찌그러진다 — 11-12 B7) --}}
                    <div class="mt-0.5 pl-12 text-[11px] tabular-nums text-gray-500 sm:hidden">{{ ($k && ($k['krw'] > 0 || $k['unrated'] <= 0)) ? '≈ '.number_format($k['krw']).__('buyer.savings.won') : '—' }}</div>
                    {{-- 다음에 나갈 적립분 — 금액까지 보여야 쓸 때마다 줄어드는 게 보인다(jin 2026-07-29).
                         잘 안 보인다는 피드백으로 10px 회색 → 칩 형태로 키움. --}}
                    @if($next)
                    <div class="mt-1 pl-12">
                        <span class="inline-flex items-center gap-1.5 rounded-md border border-primary-light bg-primary-light/50 px-2 py-1 text-xs font-medium text-primary-text">
                            <span class="text-[13px] leading-none">↓</span>
                            {{ __('buyer.savings.next_out_line', [
                                'date'   => $next['at'],
                                'amount' => number_format($next['remaining'], 2),
                                'rate'   => $next['exchange_rate'] ? __('buyer.savings.rate_label', ['rate' => number_format($next['exchange_rate'], 2)]) : __('buyer.savings.rate_none'),
                            ]) }}
                        </span>
                    </div>
                    @endif
                    @if(!empty($k['unrated']))
                    <div class="pl-12 text-[10px] text-amber-600">
                        {{ __('buyer.savings.unrated_note', ['amount' => number_format($k['unrated'], 2), 'currency' => $cur]) }}
                    </div>
                    @endif
                </div>
                @endforeach
            </div>
            @else
            <p class="mb-4 text-xs text-gray-400">{{ __('buyer.savings.no_balance') }}</p>
            @endif

            {{-- 거래 추가 폼 --}}
            <div class="mb-4 rounded-xl border border-gray-200 bg-gray-50 p-4">
                <h3 class="mb-3 text-xs font-semibold uppercase tracking-wider text-gray-500">{{ __('buyer.savings.add_txn') }}</h3>
                <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                    <div>
                        <label class="label-base">{{ __('buyer.savings.currency') }}</label>
                        <select wire:model="txn_currency" class="input-base">
                            @foreach(['USD','JPY','EUR','GBP','CNY','KRW'] as $cur)
                            <option value="{{ $cur }}">{{ $cur }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="label-base">{{ __('buyer.savings.type') }}</label>
                        <select wire:model="txn_type" class="input-base">
                            <option value="EARNED">{{ __('buyer.savings.type_earned') }}</option>
                            <option value="USED">{{ __('buyer.savings.type_used') }}</option>
                            <option value="REFUND">{{ __('buyer.savings.type_refund') }}</option>
                            <option value="ADJUSTMENT">{{ __('buyer.savings.type_adjustment') }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="label-base">{{ __('buyer.savings.amount') }}</label>
                        <input wire:model="txn_amount" type="text" class="input-base" placeholder="0.00" />
                        @error('txn_amount')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        {{-- 적립 시점 환율 (jin 2026-07-29) — 원화 병기의 근거값. 차량 판매탭發 적립은 자동. --}}
                        <label class="label-base">
                            {{ __('buyer.savings.rate') }}
                            <span class="text-[10px] text-gray-400">{{ __('buyer.savings.rate_note') }}</span>
                        </label>
                        <input wire:model="txn_rate" type="text" class="input-base" placeholder="0"
                               @if($txn_currency === 'KRW') disabled @endif />
                        @error('txn_rate')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label class="label-base">{{ __('common.memo') }}</label>
                        <input wire:model="txn_note" type="text" class="input-base" />
                    </div>
                </div>
                <button wire:click="addSavingsTransaction" class="btn-primary mt-3 text-xs py-1.5">{{ __('buyer.savings.add_btn') }}</button>
            </div>

            {{-- 거래 내역 — 🔀 2026-11-17 jin «어지럽고 복잡해 보인다» → 한 건 = 한 줄(날짜·유형·금액·잔액·메모 앞부분), 누르면 그 아래에 상세.
                 상세 = 메모 전체 · 선입선출 차감 · 처리자·시각·통화 · [취소]. 달마다 묶어 최근 달만 펼침(전체 — 구: 최근 50건만, GOLDEN AUTO 4건 누락).
                 상태는 Alpine(서버 왕복 없음). 통화가 둘 이상인 바이어만 금액 옆에 통화를 붙인다. --}}
            @php
                $txnMonths = collect($txnList)->groupBy(fn ($t) => substr((string) $t['created_at'], 0, 7));
                $txnMultiCur = collect($txnList)->pluck('currency')->unique()->count() > 1;
            @endphp
            <div class="overflow-hidden rounded-lg border border-gray-200">
                <table class="w-full table-fixed text-xs">
                    <colgroup><col class="w-12"><col class="w-12"><col class="w-24"><col class="w-24"><col><col class="w-6"></colgroup>
                    <thead>
                        <tr class="bg-gray-50 text-left text-[11px] font-semibold text-gray-500">
                            <th class="px-2 py-2">{{ __('buyer.savings.col_date') }}</th>
                            <th class="px-2 py-2">{{ __('buyer.savings.type') }}</th>
                            <th class="px-2 py-2 text-right">{{ __('buyer.savings.col_amount') }}</th>
                            <th class="px-2 py-2 text-right">{{ __('buyer.savings.col_balance') }}</th>
                            <th class="px-2 py-2">{{ __('common.memo') }}</th>
                            <th></th>
                        </tr>
                    </thead>
                    @forelse($txnMonths as $ym => $monthRows)
                    <tbody x-data="{ open: {{ $loop->first ? 'true' : 'false' }}, sel: null }" wire:key="svm-{{ $ym }}" data-savings-month="{{ $ym }}">
                        <tr class="cursor-pointer select-none border-t border-gray-200 bg-gray-100/80 hover:bg-gray-100" @click="open = !open">
                            <td colspan="6" class="px-2 py-1.5 text-[11px] font-semibold text-gray-600">
                                <span x-text="open ? '▾' : '▸'"></span> {{ $ym }} <span class="font-normal text-gray-400">· {{ __('buyer.savings.month_count', ['n' => $monthRows->count()]) }}</span>
                            </td>
                        </tr>
                        @foreach($monthRows as $t)
                        @php
                            $typeLabel = match($t['transaction_type']) {
                                'EARNED' => __('buyer.savings.t_earned'), 'USED' => __('buyer.savings.t_used'),
                                'REFUND' => __('buyer.savings.t_refund'), 'ADJUSTMENT' => __('buyer.savings.t_adjustment'), 'CANCELLED' => __('buyer.savings.t_cancelled'),
                                default => $t['transaction_type'],
                            };
                            $typeColor = match($t['transaction_type']) {
                                'EARNED','REFUND' => 'text-green-600',
                                'USED' => 'text-red-500',
                                'CANCELLED' => 'text-gray-400',
                                default => 'text-amber-600',
                            };
                            $f = $t['fifo'] ?? null;
                        @endphp
                        {{-- 요약 한 줄 — 누르면 상세가 열리고 닫힌다 --}}
                        <tr x-show="open" class="cursor-pointer border-t border-gray-100 hover:bg-violet-50/40" :class="sel === {{ $t['id'] }} && 'bg-violet-50/60'"
                            @click="sel = sel === {{ $t['id'] }} ? null : {{ $t['id'] }}" data-savings-row>
                            <td class="px-2 py-2 whitespace-nowrap text-gray-500">{{ substr((string) $t['created_at'], 5, 5) }}</td>
                            <td class="px-2 py-2 whitespace-nowrap font-medium {{ $typeColor }}">{{ $typeLabel }}</td>
                            <td class="px-2 py-2 whitespace-nowrap text-right font-mono {{ $t['savings'] >= 0 ? 'text-green-600' : 'text-red-500' }}">
                                {{ $t['savings'] >= 0 ? '+' : '' }}{{ number_format($t['savings'], 2) }}@if($txnMultiCur) <span class="text-[10px] text-gray-400">{{ $t['currency'] }}</span>@endif
                            </td>
                            <td class="px-2 py-2 whitespace-nowrap text-right font-mono text-gray-700">{{ number_format($t['balance'], 2) }}</td>
                            <td class="truncate px-2 py-2 text-gray-500" title="{{ $t['note'] }}">{{ $t['note'] }}</td>
                            <td class="pr-2 text-right text-gray-300"><span x-text="sel === {{ $t['id'] }} ? '⌄' : '›'"></span></td>
                        </tr>
                        {{-- 상세 — 메모 전체·선입선출 차감·처리 정보·취소 --}}
                        <tr x-show="open && sel === {{ $t['id'] }}" x-cloak class="bg-violet-50/40">
                            <td colspan="6" class="px-3 pb-3 pt-1 text-[11px] leading-relaxed text-gray-600" data-savings-detail>
                                @if($t['note'] !== '')
                                <div class="whitespace-normal break-words" data-savings-note><span class="mr-1 text-gray-400">{{ __('common.memo') }}</span>{{ $t['note'] }}</div>
                                @endif
                                @if($f)
                                <div class="mt-1"><span class="mr-1 text-gray-400">{{ __('buyer.savings.col_fifo') }}</span>
                                    @if($f['kind'] === 'in')
                                        @if(!empty($f['exchange_rate'])){{ __('buyer.savings.rate_label', ['rate' => number_format($f['exchange_rate'], 2)]) }}@else<span class="text-amber-600">{{ __('buyer.savings.rate_none') }}</span>@endif
                                        · @if(($f['remaining'] ?? 0) > 0.004)<span class="text-emerald-700">{{ __('buyer.savings.lot_left', ['amount' => number_format($f['remaining'], 2)]) }}</span>@else{{ __('buyer.savings.lot_spent') }}@endif
                                    @elseif($f['kind'] === 'out')
                                        @foreach($f['takes'] as $tk){{ $loop->first ? '' : ' · ' }}{{ __('buyer.savings.take_line', ['date' => $tk['at'], 'amount' => number_format($tk['take'], 2), 'left' => number_format($tk['lot_left'], 2)]) }}@endforeach
                                    @elseif($f['kind'] === 'back')
                                        <span class="text-blue-600">@foreach($f['backs'] as $bk){{ $loop->first ? '' : ' · ' }}{{ __('buyer.savings.back_line', ['date' => $bk['at'], 'amount' => number_format($bk['amount'], 2)]) }}@endforeach</span>
                                    @endif
                                </div>
                                @endif
                                <div class="mt-1 flex flex-wrap items-center justify-between gap-2 text-gray-400">
                                    <span>{{ $t['created_at'] }} · {{ $t['currency'] }}@if($t['by'] !== '') · <span data-savings-by>{{ $t['by'] }}</span>@endif</span>
                                    @if($t['transaction_type'] !== 'CANCELLED')
                                    <button wire:click="cancelSavingsTransaction({{ $t['id'] }})" wire:confirm="{{ __('buyer.savings.cancel_confirm') }}"
                                            class="rounded border border-gray-200 bg-white px-2 py-0.5 text-[11px] text-gray-500 hover:border-red-300 hover:text-red-500">{{ __('buyer.savings.cancel_title') }}</button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                    @empty
                    <tbody><tr><td colspan="6" class="py-6 text-center text-gray-400">{{ __('buyer.savings.no_history') }}</td></tr></tbody>
                    @endforelse
                </table>
            </div>
            @endif
        </div>

        {{-- ── 현금 (jin 2026-09-04) — 기획 docs/design/buyer-cash-ledger.md
             🚫 적립금과 다른 원장이다. 적립금 = 회사가 준 크레딧 / 현금 = 실제로 들어온 돈.
             🚨 여기엔 환율 칸이 없다 — 원화 환산은 판매잔금 행이 담당한다. --}}
        @if($this->cashEnabled)
        <div x-show="tab==='cash'" x-cloak>
            @if(!$editingId)
            <p class="text-sm text-gray-400">{{ __('buyer.cash.save_first') }}</p>
            @else

            {{-- 통화별 현금 --}}
            @if(count($cashBalances))
            <div class="mb-4 space-y-2">
                <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-500">{{ __('buyer.cash.balances_title') }}</h3>
                @foreach($cashBalances as $cur => $b)
                <div class="rounded-lg border border-gray-200 bg-gray-50 p-3">
                    <div class="flex items-center justify-between">
                        <span class="font-mono text-sm font-semibold text-gray-700">{{ $cur }}</span>
                        <span class="font-mono text-base font-bold {{ $b['remaining'] > 0.005 ? 'text-emerald-700' : 'text-gray-400' }}">
                            {{ number_format($b['remaining'], 2) }}
                        </span>
                    </div>
                    <div class="mt-1 flex flex-wrap gap-x-3 text-[11px] text-gray-500">
                        <span>{{ __('buyer.cash.received') }} <span class="font-mono">{{ number_format($b['received'], 2) }}</span></span>
                        <span>·</span>
                        <span>{{ __('buyer.cash.allocated') }} <span class="font-mono">{{ number_format($b['allocated'], 2) }}</span></span>
                        <span>·</span>
                        <span class="font-medium text-gray-700">{{ __('buyer.cash.remaining') }}</span>
                    </div>
                </div>
                @endforeach
            </div>
            @else
            <p class="mb-4 text-xs text-gray-400">{{ __('buyer.cash.no_receipt') }}</p>
            @endif

            {{-- 입금 기재 — 재무·관리만. 권한 없으면 폼 대신 이유를 보여준다(숨기면 문의가 몰린다). --}}
            @if($this->canManageCash)
            <div class="mb-4 rounded-xl border border-gray-200 bg-gray-50 p-4">
                <h3 class="mb-3 text-xs font-semibold uppercase tracking-wider text-gray-500">{{ __('buyer.cash.add_title') }}</h3>
                <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                    <div>
                        <label class="label-base">{{ __('buyer.cash.received_date') }}</label>
                        <input wire:model="cash_date" type="date" class="input-base" />
                        @error('cash_date')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label class="label-base">{{ __('buyer.cash.currency') }}</label>
                        <select wire:model="cash_currency" class="input-base">
                            @foreach(['USD','JPY','EUR','GBP','CNY','KRW'] as $cur)
                            <option value="{{ $cur }}">{{ $cur }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="label-base">{{ __('buyer.cash.amount') }}</label>
                        <input wire:model="cash_amount" type="text" class="input-base" placeholder="0.00" />
                        @error('cash_amount')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label class="label-base">{{ __('common.memo') }}</label>
                        <input wire:model="cash_note" type="text" class="input-base" />
                    </div>
                </div>
                <p class="mt-2 text-[11px] text-gray-400">{{ __('buyer.cash.rate_note') }}</p>
                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <button wire:click="addCashReceipt" class="btn-primary text-xs py-1.5">{{ __('buyer.cash.add_btn') }}</button>
                    {{-- 💸 수수료 (jin 2026-09-08) — 평소엔 접어둔다. 입금 기재만큼 자주 쓰는 게 아니고,
                         펼쳐 두면 「입금 금액」칸과 헷갈려 엉뚱한 칸에 적는다. --}}
                    <button type="button" wire:click="$toggle('showFeeForm')"
                            class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-1.5 text-xs font-medium text-amber-700 hover:bg-amber-100">
                        {{ $showFeeForm ? __('buyer.cash.fee_close') : __('buyer.cash.fee_open') }}
                    </button>
                </div>

                {{-- 💳 남은 현금 → 적립금 (jin 2026-10-01, 기획 §6) — 수수료 폼 밖, **통화별**로 그린다.
                     수수료 폼의 통화 드롭박스(기본 USD)에 묶었더니 EUR 바이어에서 버튼이 죽어 있었다(jin 로컬 확인). 남은 현금이 있는 통화만. --}}
                @php $savingsTargets = collect($cashBalances)->filter(fn ($b) => ($b['remaining'] ?? 0) > 0.005); @endphp
                @if($savingsTargets->isNotEmpty())
                <div class="mt-3 rounded-lg border border-emerald-200 bg-emerald-50/60 p-3">
                    <h4 class="text-xs font-semibold text-emerald-800">{{ __('buyer.cash.savings_section') }}</h4>
                    <p class="mt-1 text-[11px] leading-snug text-emerald-800/80">{{ __('buyer.cash.savings_hint') }}</p>
                    @foreach($savingsTargets as $cur => $b)
                    <div class="mt-2 flex flex-wrap items-end gap-2">
                        <span class="pb-1.5 font-mono text-xs text-gray-700">{{ $cur }} {{ number_format($b['remaining'], 2) }}</span>
                        <div>
                            <label class="label-base">{{ __('buyer.cash.savings_amount') }}</label>
                            <input wire:model="savings_transfer_amount.{{ $cur }}" type="text" inputmode="decimal" class="input-base w-36"
                                   placeholder="{{ number_format($b['remaining'], 2) }}" />
                        </div>
                        <button wire:click="transferCashToSavings('{{ $cur }}')" wire:confirm="{{ __('buyer.cash.savings_confirm') }}"
                                class="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-emerald-700">
                            {{ __('buyer.cash.savings_btn') }}
                        </button>
                    </div>
                    @error('savings_transfer_amount.'.$cur)<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                    @endforeach
                </div>
                @endif

                @if($showFeeForm)
                <div class="mt-3 rounded-lg border border-amber-200 bg-amber-50/60 p-3">
                    <h4 class="text-xs font-semibold text-amber-800">{{ __('buyer.cash.fee_section') }}</h4>
                    <p class="mt-1 text-[11px] leading-snug text-amber-700/80">{{ __('buyer.cash.fee_hint') }}</p>
                    {{-- 🚫 이중 차감 방지 (2026-09-09) — 판매탭 송금수수료가 이제 현금을 스스로 줄인다. --}}
                    <p class="mt-1 rounded border border-amber-300 bg-amber-100/70 px-2 py-1 text-[11px] leading-snug text-amber-800">{{ __('buyer.cash.fee_hint_vehicle') }}</p>
                    <div class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <div>
                            <label class="label-base">{{ __('buyer.cash.fee_date') }}</label>
                            <input wire:model="fee_date" type="date" class="input-base" />
                            @error('fee_date')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label class="label-base">{{ __('buyer.cash.currency') }}</label>
                            <select wire:model.live="fee_currency" class="input-base">
                                @foreach(['USD','JPY','EUR','GBP','CNY','KRW'] as $cur)
                                <option value="{{ $cur }}">{{ $cur }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="label-base">{{ __('buyer.cash.fee_amount') }}</label>
                            <input wire:model="fee_amount" type="text" class="input-base" placeholder="0.00" />
                            @error('fee_amount')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label class="label-base">{{ __('buyer.cash.fee_note') }}</label>
                            <input wire:model="fee_note" type="text" class="input-base"
                                   placeholder="{{ __('buyer.cash.fee_note_ph') }}" />
                        </div>
                    </div>
                    {{-- 지금 털 수 있는 최대 = 그 통화의 남은 현금. 안 보여주면 「왜 안 되지」로 되묻게 된다. --}}
                    <p class="mt-2 text-[11px] text-amber-700/80">
                        {{ __('buyer.cash.fee_ceiling', ['amount' => number_format($cashBalances[$fee_currency]['remaining'] ?? 0, 2).' '.$fee_currency]) }}
                    </p>
                    <button wire:click="addCashFee"
                            class="mt-2 rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-amber-700">
                        {{ __('buyer.cash.fee_add_btn') }}
                    </button>

                </div>
                @endif
            </div>
            @else
            <p class="mb-4 text-xs text-gray-400">{{ __('buyer.cash.no_permission') }}</p>
            @endif

            {{-- 입금 내역 + 배분(「10,000 이 어디로 갔나」)
                 ⚠️ 패널이 580px 라 열을 늘리면 **가로 스크롤 밖으로 밀려 안 보인다**
                    (jin 2026-09-05 «메모는 안나오네?» — 8열이라 메모가 화면 밖에 있었다).
                    그래서 메모·기재자는 열을 따로 두지 않고 수령일 아래에 붙이고,
                    잘리는 것은 전부 title(호버)로 전문을 보여준다. --}}
            <div class="overflow-x-auto rounded-lg border border-gray-200">
                <table class="w-full text-xs">
                    <thead>
                        <tr class="bg-gray-50 text-left text-[11px] font-semibold uppercase tracking-wide text-gray-500">
                            <th class="px-2 py-2">{{ __('buyer.cash.col_date') }}</th>
                            <th class="px-2 py-2 text-right">{{ __('buyer.cash.col_amount') }}</th>
                            <th class="px-2 py-2 text-right">{{ __('buyer.cash.col_remaining') }}</th>
                            <th class="px-2 py-2" title="{{ __('buyer.cash.used_date_title') }}">{{ __('buyer.cash.col_used') }}</th>
                            <th class="px-2 py-2"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse($cashReceiptList as $r)
                        <tr class="align-top even:bg-gray-50/60">
                            <td class="px-2 py-1.5">
                                <div class="whitespace-nowrap text-gray-500">{{ $r['received_date'] }}</div>
                                {{-- 👤 처리자를 툴팁이 아니라 글자로 (jin 2026-10-16 «누가 변경했는지 사용자를 넣어줄 수 있어?») --}}
                                <div class="whitespace-nowrap text-[10px] text-gray-400" data-cash-by>{{ __('buyer.cash.col_by') }} {{ $r['by'] ?: '-' }}</div>
                                @if($r['note'] !== '')
                                {{-- 메모는 열이 아니라 여기 붙인다. 잘려도 호버로 전문이 보인다. --}}
                                <div class="hidden max-w-[130px] truncate text-[10px] text-gray-400 sm:block" title="{{ $r['note'] }}">{{ $r['note'] }}</div><div class="min-w-[160px] whitespace-normal text-[10px] text-gray-400 sm:hidden">{{ $r['note'] }}</div>
                                @endif
                            </td>
                            <td class="px-2 py-1.5 whitespace-nowrap text-right font-mono text-gray-700">
                                {{ number_format($r['amount'], 2) }}
                                <span class="text-[10px] text-gray-400">{{ $r['currency'] }}</span>
                            </td>
                            <td class="px-2 py-1.5 whitespace-nowrap text-right font-mono {{ $r['remaining'] > 0.005 ? 'text-emerald-700' : 'text-gray-400' }}">
                                {{ number_format($r['remaining'], 2) }}
                                @if($r['is_next'])
                                <span class="mt-0.5 block text-[10px] font-medium text-primary-text">↓ {{ __('buyer.cash.next_out') }}</span>
                                @endif
                            </td>
                            <td class="px-2 py-1.5 text-[11px]" title="{{ $r['uses_title'] }}">
                                @forelse($r['uses'] as $u)
                                {{-- 🗓️ 날짜 = 그 잔금의 수금일(원장 수수료는 수수료일). 한 잔금이 두 입금에
                                     걸치면 같은 차량이 두 줄로 나뉘므로, 날짜가 없으면 「이 입금 날짜에
                                     생긴 일」로 읽힌다(jin 2026-09-10 제보). 🚫 created_at 아님 — 재배분마다 갱신된다. --}}
                                <div class="whitespace-nowrap {{ $u['is_wire_fee'] || $u['is_ledger_fee'] ? 'text-amber-700' : 'text-gray-600' }}">
                                    <span class="font-mono text-[10px] {{ $u['is_backfill'] ? 'font-semibold text-sky-700' : 'text-gray-400' }}">{{ $u['date_short'] ?? '—' }}</span>
                                    {{ $u['label'] }} <span class="font-mono">{{ number_format($u['amount'], 2) }}</span>
                                    @if($u['is_backfill'])
                                    {{-- 🔁 이 입금보다 **먼저** 기입된 잔금이다. 표시가 없으면 시간이 거꾸로 간 것으로 읽힌다. --}}
                                    <span class="rounded bg-sky-100 px-1 text-[9px] font-medium text-sky-700"
                                          title="{{ __('buyer.cash.backfill_hint') }}">{{ __('buyer.cash.backfill_badge') }}</span>
                                    @endif
                                    @if($u['is_wire_fee'])
                                    <span class="rounded bg-amber-100 px-1 text-[9px] font-medium text-amber-700">{{ __('buyer.cash.fee_badge') }}</span>
                                    @endif
                                </div>
                                @empty
                                <span class="text-gray-300">{{ __('buyer.cash.not_used') }}</span>
                                @endforelse
                            </td>
                            <td class="px-2 py-1.5">
                                {{-- 이미 쓰인 입금도 지울 수 있다 — 남은 다른 입금에서 다시 채운다(jin 2026-09-05).
                                     그래서 확인 문구가 갈린다. 못 채우면 서버가 막고 사유를 보여준다. --}}
                                @if($this->canManageCash)
                                <button wire:click="deleteCashReceipt({{ $r['id'] }})"
                                        wire:confirm="{{ empty($r['uses']) ? __('buyer.cash.delete_confirm') : __('buyer.cash.delete_used_confirm') }}"
                                        class="text-gray-300 hover:text-red-400">×</button>
                                @endif
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="5" class="py-6 text-center text-gray-400">{{ __('buyer.cash.no_receipt') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- 💸 수수료 내역 (jin 2026-09-08) — 있을 때만 보여준다. 없는 게 정상이라 빈 표를 띄우면 잡음이다. --}}
            @if(! empty($cashFeeList))
            <div class="mt-4 overflow-x-auto">
                <h4 class="mb-1.5 text-xs font-semibold uppercase tracking-wider text-gray-500">{{ __('buyer.cash.fee_list_title') }}</h4>
                <table class="w-full text-xs">
                    <thead>
                        <tr class="bg-gray-50 text-left text-[11px] font-semibold uppercase tracking-wide text-gray-500">
                            <th class="px-2 py-2">{{ __('buyer.cash.fee_date') }}</th>
                            <th class="px-2 py-2 text-right">{{ __('buyer.cash.col_amount') }}</th>
                            <th class="px-2 py-2">{{ __('buyer.cash.fee_from') }}</th>
                            <th class="px-2 py-2"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($cashFeeList as $f)
                        <tr class="align-top even:bg-gray-50/60">
                            <td class="px-2 py-1.5">
                                <div class="whitespace-nowrap text-gray-500">
                                    {{ $f['charged_date'] }}
                                    @if(! empty($f['is_savings']))
                                    <span class="ml-1 rounded bg-emerald-100 px-1 text-[9px] font-medium text-emerald-700">{{ __('buyer.cash.savings_badge') }}</span>
                                    @else
                                    <span class="ml-1 rounded bg-amber-100 px-1 text-[9px] font-medium text-amber-700">{{ $f['is_overpay'] ? __('buyer.cash.overpay_section') : __('buyer.cash.fee_badge') }}</span>
                                    @endif
                                </div>
                                <div class="whitespace-nowrap text-[10px] text-gray-400" data-cash-fee-by>{{ __('buyer.cash.col_by') }} {{ $f['by'] ?: '-' }}</div>
                                @if($f['note'])
                                <div class="hidden max-w-[130px] truncate text-[10px] text-gray-400 sm:block" title="{{ $f['note'] }}">{{ $f['note'] }}</div><div class="min-w-[160px] whitespace-normal text-[10px] text-gray-400 sm:hidden">{{ $f['note'] }}</div>
                                @endif
                            </td>
                            <td class="px-2 py-1.5 whitespace-nowrap text-right font-mono text-amber-700">
                                −{{ number_format($f['amount'], 2) }}
                                <span class="text-[10px] text-gray-400">{{ $f['currency'] }}</span>
                            </td>
                            <td class="px-2 py-1.5 text-[11px] text-gray-600">
                                {{-- title 은 **자르는 요소 자체**에 붙인다 — 부모에 붙이면 가드가 잡는다(호버 위치도 어긋난다). --}}
                                <div class="hidden max-w-[150px] truncate sm:block" title="{{ $f['from'] }}">{{ $f['from'] ?: '-' }}</div><div class="min-w-[160px] whitespace-normal sm:hidden">{{ $f['from'] ?: '-' }}</div>
                            </td>
                            <td class="px-2 py-1.5">
                                @if($this->canManageCash)
                                <button wire:click="deleteCashFee({{ $f['id'] }})"
                                        wire:confirm="{{ __('buyer.cash.fee_delete_confirm') }}"
                                        class="text-gray-300 hover:text-red-400">×</button>
                                @endif
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @endif

            {{-- 💳 적립금 (jin 2026-09-22) — 현금과 **다른 돈**(회사가 준 크레딧)이라 위 원장 표엔 안 섞는다.
                 여기서 차량을 골라 쓰면 판매탭·채권관리·적립금 잔액에 한 번에 미러된다(같은 행: 채권관리 「적립금」 회수). --}}
            <div class="mt-5 rounded-xl border border-violet-200 bg-violet-50/40 p-4">
                <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-violet-700">{{ __('buyer.cash.savings_title') }}</h3>
                    <div class="flex flex-wrap gap-1.5">
                        @forelse($savingsUseBalances as $cur => $bal)
                        <span class="rounded-full bg-white px-2 py-0.5 font-mono text-[11px] font-semibold text-violet-700 ring-1 ring-violet-200">{{ $cur }} {{ number_format($bal, 2) }}</span>
                        @empty
                        <span class="text-[11px] text-gray-400">{{ __('buyer.cash.savings_balance_none') }}</span>
                        @endforelse
                    </div>
                </div>
                <p class="mb-3 text-[11px] text-gray-500">{{ __('buyer.cash.savings_hint') }}</p>

                @if($this->canManageCash && count($savingsUseBalances))
                <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                    <div class="col-span-2 sm:col-span-1">
                        <label class="label-base">{{ __('buyer.cash.savings_vehicle') }}</label>
                        <select wire:model="sv_vehicle_id" class="input-base">
                            <option value="">{{ __('buyer.cash.savings_vehicle_ph') }}</option>
                            @foreach($savingsUseVehicles as $sv)
                            <option value="{{ $sv['id'] }}">{{ $sv['vehicle_number'] }} · {{ $sv['currency'] }} {{ number_format($sv['unpaid'], 2) }}</option>
                            @endforeach
                        </select>
                        @error('sv_vehicle_id')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label class="label-base">{{ __('buyer.cash.savings_amount') }}</label>
                        <input wire:model="sv_amount" type="text" inputmode="decimal" class="input-base" placeholder="0.00" />
                        @error('sv_amount')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label class="label-base">{{ __('buyer.cash.savings_date') }}</label>
                        <input wire:model="sv_date" type="date" class="input-base" />
                        @error('sv_date')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label class="label-base">{{ __('common.memo') }}</label>
                        <input wire:model="sv_note" type="text" class="input-base" />
                    </div>
                </div>
                <button wire:click="useSavingsForVehicle" class="mt-3 rounded-lg bg-violet-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-violet-700">
                    {{ __('buyer.cash.savings_use_btn') }}
                </button>
                @endif

                <div class="mt-3 overflow-x-auto rounded-lg border border-violet-200 bg-white">
                    <table class="w-full text-xs">
                        <thead>
                            <tr class="bg-violet-50 text-left text-[11px] font-semibold uppercase tracking-wide text-violet-700">
                                <th class="px-2 py-2">{{ __('buyer.cash.col_date') }}</th>
                                <th class="px-2 py-2">{{ __('buyer.cash.savings_col_vehicle') }}</th>
                                <th class="px-2 py-2 text-right">{{ __('buyer.cash.col_amount') }}</th>
                                <th class="px-2 py-2">{{ __('common.memo') }}</th>
                            </tr>
                        </thead>
                        {{-- 📅 월별 접기/펼치기(2026-11-17) — 거래 내역과 같은 방식. 최근 달만 펼침. --}}
                        @php $useMonths = collect($savingsUseList)->groupBy(fn ($u) => substr((string) $u['date'], 0, 7)); @endphp
                        @forelse($useMonths as $ym => $monthRows)
                        <tbody x-data="{ open: {{ $loop->first ? 'true' : 'false' }} }" class="divide-y divide-violet-100" wire:key="svu-{{ $ym }}" data-savings-use-month="{{ $ym }}">
                            <tr class="cursor-pointer select-none bg-violet-100/60 hover:bg-violet-100" @click="open = !open">
                                <td colspan="4" class="px-2 py-1.5 text-[11px] font-semibold text-violet-800">
                                    <span x-text="open ? '▾' : '▸'"></span> {{ $ym }} <span class="font-normal text-violet-500">· {{ __('buyer.savings.month_count', ['n' => $monthRows->count()]) }}</span>
                                </td>
                            </tr>
                            @foreach($monthRows as $u)
                            <tr x-show="open" class="align-top even:bg-violet-50/40">
                                <td class="px-2 py-1.5 whitespace-nowrap text-gray-500">{{ $u['date'] }}</td>
                                <td class="px-2 py-1.5 whitespace-nowrap text-gray-700">{{ $u['vehicle_number'] ?? __('buyer.cash.savings_no_vehicle_label') }}</td>
                                <td class="px-2 py-1.5 whitespace-nowrap text-right font-mono {{ $u['amount'] < 0 ? 'text-violet-700' : 'text-emerald-700' }}">
                                    {{ number_format($u['amount'], 2) }} <span class="text-[10px] text-gray-400">{{ $u['currency'] }}</span>
                                </td>
                                <td class="px-2 py-1.5 text-[11px] text-gray-500"><div class="min-w-[160px] max-w-[320px] whitespace-normal break-words" data-savings-use-note>{{ $u['note'] }}</div></td>
                            </tr>
                            @endforeach
                        </tbody>
                        @empty
                        <tbody><tr><td colspan="4" class="py-4 text-center text-gray-400">{{ __('buyer.cash.savings_no_use') }}</td></tr></tbody>
                        @endforelse
                    </table>
                </div>
            </div>
            @endif
        </div>
        @endif

    </div>

    {{-- 푸터 --}}
    <div class="flex items-center justify-end gap-2 border-t px-5 py-4">
        {{-- 🗑️ 폰 전용 삭제 (jin 2026-09-14) — 목록 카드가 아니라 **패널 푸터**에 둔다.
             카드 자체가 「누르면 편집 열림」이라 거기 삭제를 붙이면 오탭이 곧 사고가 된다.
             여기는 항목을 이미 연 상태라 의도가 분명하고, 확인창이 한 번 더 받는다.
             데스크탑은 표에 삭제가 있으므로 `sm:hidden` — 렌더가 안 바뀐다. --}}
        @if($editingId && auth()->user()?->canApprove())
        <button wire:click="delete({{ $editingId }})"
                wire:confirm="{{ __('buyer.delete_confirm_simple') }}"
                class="mr-auto rounded-lg border border-red-300 px-3 py-2 text-sm text-red-600 hover:bg-red-50 sm:hidden">
            {{ __('common.delete') }}
        </button>
        @endif
        <div x-show="tab==='basic'" class="flex gap-2">
            <button @click="attemptClose()" class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('common.cancel') }}</button>
            <button wire:click="save" class="btn-primary" wire:loading.attr="disabled" wire:target="save">
                <span wire:loading.remove wire:target="save">{{ __('common.save') }}</span><span wire:loading wire:target="save">{{ __('common.saving') }}</span>
            </button>
        </div>
        <div x-show="tab!=='basic'">
            <button @click="attemptClose()" class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('common.close') }}</button>
        </div>
    </div>

</div>

{{-- 큐 18: close confirm 모달 (.card) --}}
<div x-show="confirmOpen" x-cloak x-transition.opacity
     class="fixed inset-0 z-[60] flex items-center justify-center bg-black/50 p-3"
     @click.self="confirmOpen = false">
    <div class="card max-w-sm mx-4 shadow-2xl max-h-[90vh] overflow-y-auto">
        <h3 class="text-base font-semibold text-gray-900">{{ __('common.unsaved_title') }}</h3>
        <p class="mt-2 text-sm text-gray-600">{{ __('common.unsaved_body') }}</p>
        <div class="mt-5 flex justify-end gap-2">
            <button @click="confirmOpen = false" class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('common.cancel') }}</button>
            <button @click="confirmDiscard()" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700">{{ __('common.close') }}</button>
        </div>
    </div>
</div>

</div>
@endif

{{-- 삭제 게이트 모달 (2026-09-24) — 차량이 붙은 바이어: 이관 대상을 고른 뒤 삭제. 차량 삭제 게이트(vehicles/index) 와 같은 틀. --}}
@if($showDeleteGate)
<div class="fixed inset-0 z-[110] flex items-center justify-center bg-black/60 p-4" wire:key="buyer-delete-gate-modal"
     x-data @keyup.escape.window="$wire.cancelDeleteGate()">
    <div class="fixed inset-0" @click="$wire.cancelDeleteGate()"></div>
    <div class="relative w-full max-w-md rounded-xl bg-white shadow-2xl max-h-[90vh] overflow-y-auto">
        <div class="flex items-start gap-3 border-b border-gray-100 px-5 py-4">
            <span class="mt-0.5 text-2xl">🗑️</span>
            <div>
                <h3 class="text-base font-bold text-gray-900">{{ __('buyer.delete_gate.title') }}</h3>
                <p class="mt-0.5 text-xs text-gray-500">{{ __('buyer.delete_gate.ctx') }}</p>
            </div>
        </div>
        <div class="px-5 py-4">
            <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm font-medium text-amber-800">
                {{ __('buyer.delete_gate.target', [
                    'name' => $deleteTargetInfo['name'] ?? '', 'count' => $deleteTargetInfo['count'] ?? 0,
                    'sale' => $deleteTargetInfo['sale'] ?? 0, 'export' => $deleteTargetInfo['export'] ?? 0,
                    'bl' => $deleteTargetInfo['bl'] ?? 0, 'consignees' => $deleteTargetInfo['consignees'] ?? 0,
                ]) }}
            </div>
            <div class="mt-4">
                <label class="label-base">{{ __('buyer.delete_gate.rebind_label') }} <span class="text-red-500">*</span></label>
                <select wire:model="deleteRebindTargetStr" class="input-base">
                    <option value="">{{ __('buyer.delete_gate.rebind_ph') }}</option>
                    @foreach($this->rebindCandidates as $c)
                        <option value="{{ $c->id }}">{{ $c->name }}</option>
                    @endforeach
                </select>
                @error('deleteRebindTargetStr')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
            </div>
        </div>
        <div class="flex justify-end gap-2 border-t border-gray-100 px-5 py-4">
            <button type="button" wire:click="cancelDeleteGate"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('common.cancel') }}</button>
            <button type="button" wire:click="confirmDeleteWithRebind" wire:loading.attr="disabled"
                    class="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700">{{ __('buyer.delete_gate.confirm_btn') }}</button>
        </div>
    </div>
</div>
@endif

</div>
