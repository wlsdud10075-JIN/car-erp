<?php

namespace App\Http\Controllers\Api\Internal;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\Consignee;
use App\Models\DailyExchangeRate;
use App\Models\PayoutHold;
use App\Models\SavingsStatus;
use App\Models\Settlement;
use App\Models\SettlementPayoutAdjustment;
use App\Models\SettlementPayoutBatch;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleClaim;
use App\Services\BoardPurchaseLockAllowance;
use App\Services\BuyerCreditScore;
use App\Services\ExchangeRateService;
use App\Services\PurchaseRegistrationGate;
use App\Services\SalesmanResolver;
use App\Services\SavingsLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * board 영업 포털 ④ 재무 읽기 API (읽기전용).
 *
 * 권위 스펙 = docs/integration/board-portal-api.md §3·§4.
 * - 응답은 **명시 화이트리스트만** — RRN(nice_reg_owner_rrn)·계좌(purchase_seller_account)·
 *   마진(sales/vat/total_margin) 절대 미포함. toArray() 금지.
 *   🔀 2026-10-14 예외 = `margin_rate`(마진율, Settlement accessor) 하나만 — 정산 행 3곳(/settlements · /payout-batches settlements[] · unbatched_paid[]).
 *      jin 이 board 요약 화면 「차량번호·마진율·건당금액」 표를 지시(마진 노출은 대표 승인 사안 — 그 승인). 마진 raw(총마진·판매마진)는 여전히 미포함.
 *   🔀 2026-12-02 예외 둘째 = 클레임용 `/buyers/{id}/summary` 의 `vehicle` 블록에 **그 차 한 대의** `margin_rate` · `total_margin_krw`.
 *      jin «마진율에 대한 금액도»(board 클레임 드로어 「바이어 추가 정보」 — 클레임 담당자·결재자만 보는 창, `claim_context_required` 문 뒤).
 *      🚫 영업에게 그대로 보이는 응답(/settlements · /payout-batches)에는 금액을 넣지 않는다 — 금액이 나가는 곳은 이 한 칸뿐이다.
 * - accessor/cache 그대로 반환(raw SQL 재계산 금지 = drift). 환율0 외화 = unpaid_krw null.
 * - 본인격리 = SalesmanResolver::resolveActiveOrFail (퇴사자 403).
 */
class InternalPortalController extends Controller
{
    private function salesmanId(Request $request): int
    {
        return SalesmanResolver::resolveActiveOrFail((string) $request->query('salesman_email', ''))->id;
    }

    /**
     * 🔓 `scope=all` — **ERP super 계정 한 사람만** 전 바이어·컨사이니를 본다 (jin 2026-10-28, e2e 시험용).
     *
     *   board 가 「로그인 사용자가 super 다」라고 붙여 보내지만, 그 말을 믿지 않는다 — `salesman_email` 자리에 온
     *   이메일이 **이 회사 ERP 의 super 계정**(`users.permission='super'`)일 때만 연다. 아니면 종전대로 403.
     *   §2 의 「서명 + 매핑 이중」은 그대로다: 매핑 대상이 Salesman 이 아니라 User(super) 로 바뀔 뿐이다.
     *   영업·관리는 이 플래그를 붙여도 403 — 본인 스코프(2026-06-23 jin 결정)는 super 외엔 예외가 없다.
     *   ⚠️ 쓰기(선적요청·신호)는 이 플래그를 보지 않는다 — 읽기 드롭다운 두 개뿐이다.
     */
    private function superScopeAll(Request $request): bool
    {
        if ((string) $request->query('scope', '') !== 'all') {
            return false;
        }
        $user = User::where('email', (string) $request->query('salesman_email', ''))->first();
        abort_unless($user !== null && $user->isSuperAdmin(), 403, 'Forbidden');

        return true;
    }

    /** 영업 본인 담당 차량 base 쿼리 (IDOR 단일출처). */
    private function ownVehicles(int $salesmanId)
    {
        // 🧩 품목(부품 · 기타)은 board 에 내보내지 않는다 — 1차는 ERP 에서만(jin 2026-12-02). 미수 · 매입 탭에도 안 나온다.
        return Vehicle::query()->cars()->whereNull('deleted_at')->where('salesman_id', $salesmanId);
    }

    /**
     * 환율 read — board 가 car-erp 값을 그대로 받아 씀 (인계 handoff-car-erp-exchange-rate).
     * ⚠️ 스코프 없음 (환율은 전역값, salesman_email 불필요). HMAC 인증만.
     * car-erp 가 실제 계산·저장에 쓰는 네이버 전신환 매입률(송금받을때) 그대로 노출.
     * 값은 car-erp 원본 그대로(소수 가능) — 반올림하면 board 값과 어긋나 통일 목적 무너짐.
     * JPY 는 100엔 기준(car-erp 관례). board 는 필요한 통화만 사용, 없는 키는 board 폴백.
     */
    public function rates(Request $request): JsonResponse
    {
        $service = app(ExchangeRateService::class);

        return response()->json([
            'rates' => $service->getRates() ?? [],
            'fetched_at' => $service->fetchedAt(),
            'source' => 'naver_전신환매입률',
            'closing' => $this->closingBlock($request),
        ]);
    }

    /**
     * 마감환율 블록 (jin 2026-11-27 — board 매입예정·전달 대기·구매 화면이 ERP 대시보드처럼 보여 준다, 스펙 §4-1).
     * 값·날짜·stale 은 업무 대시보드와 같은 함수(`DailyExchangeRate::closingSummary`)에서 나온다 — board 는 계산하지 않고 그대로 쓴다.
     * `closing_date=YYYY-MM-DD` 가 오면 그 날짜 기준(그날 또는 직전 영업일). 값이 하나도 없으면 null.
     *
     * @return array{date: string, stale: bool, receive: array<string, ?float>, base: array<string, ?float>}|null
     */
    private function closingBlock(Request $request): ?array
    {
        $on = $request->query('closing_date');
        if ($on !== null) {
            // 연동 API 라 검증 실패를 302 로 돌려보내지 않는다 — 날짜 모양이 틀리면 JSON 422
            $d = is_string($on) ? \DateTime::createFromFormat('!Y-m-d', $on) : false;
            abort_if(! $d || $d->format('Y-m-d') !== $on, response()->json(['error' => 'invalid_closing_date'], 422));
        }
        $c = DailyExchangeRate::closingSummary($on !== null ? (string) $on : null);
        if ($c['date'] === null) {
            return null;
        }

        return [
            'date' => $c['date'],
            'stale' => $c['stale'],
            'receive' => $c['rows'][DailyExchangeRate::KIND_RECEIVE],
            'base' => $c['rows'][DailyExchangeRate::KIND_BASE],
        ];
    }

    /**
     * 차량 존재 확인 — board 의 `purchase-sync:audit`(전송 감사)가 「board 는 완료(synced)인데 ERP 엔
     * 없는 차」를 확정하는 데 쓴다 (jin 2026-09-28 야간 배치 실행기 1단계, §11 · §12-1 D).
     *
     * - 스코프 없음(영업 본인격리 미적용): 응답이 **id 의 존재 여부뿐**이라 새는 정보가 없다.
     *   차량번호·금액·바이어를 절대 싣지 말 것 — 싣는 순간 본인격리 대상이 된다.
     * - 🔀 2026-10-06 (jin) — 소프트 삭제된 차는 `missing` 이 아니라 **`deleted`** 로 따로 돌려준다.
     *   09-28 엔 「산 행인가」가 질문이라 missing 으로 쳤는데, ERP 가 board 차량을 지울 때마다 그 차가 **영원히**
     *   아침점검 빨간 줄에 남았다(heymanerp 5대 — 전부 ERP 에 생긴 뒤 지워진 차). 전송 누락(ERP 에 아예 없음)만
     *   `missing` 이고, 지워진 차는 board 가 참고 건수로만 적는다. board 가 `deleted` 를 모르는 동안에도
     *   `missing` 에서 빠지므로 하위호환이다(board 는 모르는 키를 무시한다).
     * - 한 번에 500개까지. 그 이상은 board 가 나눠 부른다(감사 명령 명세 3항).
     */
    public function vehiclesExist(Request $request): JsonResponse
    {
        $raw = (string) $request->query('ids', '');
        $ids = array_values(array_unique(array_filter(
            array_map('intval', explode(',', $raw)),
            fn (int $id) => $id > 0,
        )));

        if ($ids === []) {
            return response()->json(['message' => 'ids 가 비었습니다.'], 422);
        }
        if (count($ids) > 500) {
            return response()->json(['message' => 'ids 는 한 번에 500개까지입니다.'], 422);
        }

        $exists = Vehicle::query()->whereKey($ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
        sort($exists);
        $deleted = Vehicle::onlyTrashed()->whereKey($ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
        sort($deleted);
        $missing = array_values(array_diff($ids, $exists, $deleted));
        sort($missing);

        return response()->json(['exists' => $exists, 'missing' => $missing, 'deleted' => $deleted]);
    }

    public function receivables(Request $request): JsonResponse
    {
        $sid = $this->salesmanId($request);
        $data = $this->ownVehicles($sid)->where('sale_price', '>', 0)->with('buyer')->get()
            ->map(fn (Vehicle $v) => Vehicle::portalMeta($v) + [
                'vehicle_number' => $v->vehicle_number,
                'buyer' => $v->buyer?->name,
                'currency' => $v->currency,
                'exchange_rate' => $v->exchange_rate !== null ? (float) $v->exchange_rate : null,
                'sale_total' => (float) $v->sale_total_amount,
                'unpaid_krw' => $v->sale_unpaid_amount_krw_cache,   // null = 환율 미입력 (완납 아님)
                'unpaid_ratio' => $v->unpaid_ratio,                 // 0~1(미납률)|0.0(완납)|null(판매가 미입력). 통화 비의존 accessor
            ])->values();

        return response()->json(['count' => $data->count(), 'data' => $data]);
    }

    public function sales(Request $request): JsonResponse
    {
        $sid = $this->salesmanId($request);
        // 진행상태 필터 (board 인계 2026-08-09 요청 ②) — 판매내역에서 거래완료인지 진행중인지 구분이 안 됐다.
        //   board 가 받아놓고 감추면 트래픽이 그대로라 의미가 없으므로 **서버에서 건다**.
        //   progress_status_cache 는 인덱스가 있어 필터가 실제로 행을 줄인다.
        $exclude = array_values(array_filter(array_map(
            'trim', explode(',', (string) $request->query('exclude_status', ''))
        )));
        // 운항 필터 (2026-08-09) — 진행상태와 **직교**하는 축이라 exclude_status 와 동시에 걸 수 있다.
        //   ⚠️ 값은 영문 키다(라벨은 한글) — 쿼리는 HMAC 서명 대상이라 한글이 들어가면 인코딩 차이로 서명이 깨진다.
        $sailing = (string) $request->query('sailing', '');
        $sailing = in_array($sailing, Vehicle::SAILING_PHASES, true) ? $sailing : '';

        $data = $this->ownVehicles($sid)->where('sale_price', '>', 0)->with('buyer')
            ->when($exclude !== [], fn ($q) => $q->whereNotIn('progress_status_cache', $exclude))
            ->when($sailing !== '', fn ($q) => $q->sailing($sailing))
            ->get()
            ->map(fn (Vehicle $v) => Vehicle::portalMeta($v) + [
                // §11 요청·확인 신호용 식별자 (2026-08-08) — board 가 [판매대금확인] 을 보내려면
                //   차량 id 와 **바이어 id** 가 필요하다. 바이어를 이름 문자열로 맞추면 동명이인·표기흔들림에
                //   깨지고, 그건 곧 422 buyer_mismatch 로 튕기거나 엉뚱한 바이어에 묶인다.
                //   PII 아님(내부 정수) + 스코프는 ownVehicles 그대로 → §3 화이트리스트 취지 유지.
                'vehicle_id' => $v->id,
                'buyer_id' => $v->buyer_id,
                'vehicle_number' => $v->vehicle_number,
                // ⚠️ ERP 값 **그대로** 내보낸다 — board 용으로 추리거나 이름을 바꾸면
                //    "ERP엔 있는데 board엔 없다"가 생긴다(jin 2026-08-09 확정).
                'progress_status' => $v->progress_status_cache,
                // 운항 상태 (2026-08-09) — 진행상태와 **별개 축**이다. 진행상태가 선적중이든 거래완료든
                //   선적일+ETA 가 있으면 배 위에 있다. `sailing` = 기계용 키(필터값과 동일) / `sailing_status` = 표시 라벨.
                //   ⚠️ 「도착예정」은 ETA 가 지났다는 뜻이지 **실제 입항 확인이 아니다** — board 화면에도 그렇게 쓸 것.
                'sailing' => $v->sailing_phase,
                'sailing_status' => $v->sailing_status,
                'vessel_name' => $v->vessel_name,
                'shipping_date' => $v->shipping_date?->toDateString(),
                'eta_date' => $v->eta_date?->toDateString(),
                'buyer' => $v->buyer?->name,
                'currency' => $v->currency,
                'sale_price' => (float) $v->sale_price,
                'sale_date' => $v->sale_date?->toDateString(),
            ])->values();

        return response()->json(['count' => $data->count(), 'data' => $data]);
    }

    public function purchases(Request $request): JsonResponse
    {
        $sid = $this->salesmanId($request);
        $data = $this->ownVehicles($sid)->where('purchase_price', '>', 0)->get()
            ->map(fn (Vehicle $v) => [
                // §11 [입금요청] 전송용 식별자 (2026-08-08) — 없으면 board 버튼이 비활성으로 죽는다.
                'vehicle_id' => $v->id,
                'vehicle_number' => $v->vehicle_number,
                'purchase_price' => (float) $v->purchase_price,
                'cost_total' => $v->cost_total,
                'purchase_unpaid' => $v->purchase_unpaid_amount,
                'purchase_date' => $v->purchase_date?->toDateString(),
            ])->values();

        return response()->json(['count' => $data->count(), 'data' => $data]);
    }

    /**
     * 재고 3분류 (board 인계 2026-08-09 요청 ①) — `erp/inventory` 화면의 미러.
     *
     * 왜: board 「매입내역」은 `purchases()`(매입가>0 **전량**)라 필터도 페이징도 없이
     * 영업이 평생 매입한 차가 매번 통째로 왔다. 단조증가라 절대 안 줄어든다.
     * 재고는 `inStock()` 이라 집합이 유한하고(영업당 20~50대), 누적되는 꼬리는 `shipped_out` 으로 빠진다.
     *
     * ⚠️ **분류 정의는 화면 scope 를 그대로 재사용한다** — 여기에 조건을 옮겨 적으면 갈리는 순간
     *    "ERP엔 재고인데 board엔 없다"가 된다. `inStock()` 은 출고일뿐 아니라 매입완납·거래완료까지
     *    보는 복합 조건이라 특히 그렇다.
     * 🚫 마진·PII 없음(§3) — 화면에도 마진 노출이 0건이라 그대로 옮기면 된다.
     */
    public function inventory(Request $request): JsonResponse
    {
        $sid = $this->salesmanId($request);

        $category = (string) $request->query('category', 'general');
        if (! in_array($category, ['awaiting_payment', 'general', 'pre_ship', 'shipped_out', 'completed'], true)) {
            return response()->json([
                'error' => 'invalid_category',
                'message' => 'category 는 awaiting_payment | general | pre_ship | shipped_out | completed 중 하나여야 합니다.',
            ], 422);
        }

        $search = trim((string) $request->query('search', ''));
        // 🏁 completed(거래완료, 2026-10-20 B안)도 누적 집합이라 shipped_out 과 같이 페이징·출고일 내림차순.
        $isShippedOut = in_array($category, ['shipped_out', 'completed'], true);

        $q = $this->ownVehicles($sid)
            ->with(['buyer', 'purchaseBalancePayments'])   // purchase_unpaid_amount·warehouse_in_date accessor N+1 방지
            // scope 를 그대로 쓴다 — generalStock/preShippingStock 은 inStock() 을 이미 품고 있다.
            //   awaiting_payment(지급대기) = 매입 대금이 남은 차 = 입고 전. **[입금요청]을 보낼 대상이 정확히 이 집합**이라
            //   재고 3분류만으로는 board 가 버튼을 달 곳이 없다(jin 2026-08-09 — ERP 재고관리에도 같은 탭을 만들었다).
            ->when($category === 'awaiting_payment', fn ($q2) => $q2->awaitingPurchasePayment())
            ->when($category === 'general', fn ($q2) => $q2->generalStock())
            ->when($category === 'pre_ship', fn ($q2) => $q2->preShippingStock())
            ->when($category === 'shipped_out', fn ($q2) => $q2->inventoryShippedOut())
            ->when($category === 'completed', fn ($q2) => $q2->inventoryCompleted())
            // 검색 대상은 화면과 동일(소유자명 제외 — PII).
            ->when($search !== '', fn ($q2) => $q2->where(fn ($q3) => $q3
                ->where('vehicle_number', 'like', "%{$search}%")
                ->orWhere('brand', 'like', "%{$search}%")
                ->orWhere('model_type', 'like', "%{$search}%")
                ->orWhere('nice_reg_vin', 'like', "%{$search}%")
                ->orWhere('export_declaration_number', 'like', "%{$search}%")
                ->orWhere('vessel_name', 'like', "%{$search}%")
                ->orWhere('container_number', 'like', "%{$search}%")
                // 바이어명 (board 인계 2026-08-12) — 화면과 **같은 칸**(`buyer_id`, 행에 찍히는 그 바이어).
                //   ⚠️ 인계서는 `export_buyer_id` 를 지목했지만 재고 행이 보여주는 건 `buyer` 다.
                //      통관 바이어로 훑으면 A 로 표시된 행이 B 로 검색돼 어긋난다.
                ->orWhereHas('buyer', fn ($q4) => $q4->where('name', 'like', "%{$search}%"))
            ))
            ->when($isShippedOut,
                fn ($q2) => $q2->orderByRaw('warehouse_out_date IS NULL ASC')->orderByDesc('warehouse_out_date')->orderByDesc('id'),
                fn ($q2) => $q2->orderByRaw('salesman_id IS NULL ASC')->orderBy('salesman_id')->orderBy('purchase_date')
            );

        $total = (clone $q)->count();

        // 누적되는 건 shipped_out 뿐이라 거기만 잘라 보낸다(board 는 최근 30건 + [더 보기] offset).
        if ($isShippedOut) {
            $limit = min(max((int) $request->query('limit', 30), 1), 200);
            $q->offset(max((int) $request->query('offset', 0), 0))->limit($limit);
        }

        $data = $q->get()->map(fn (Vehicle $v) => Vehicle::portalMeta($v) + [
            'vehicle_id' => $v->id,                       // §11 [입금요청] 전송용 — 없으면 board 버튼이 죽는다
            'vehicle_number' => $v->vehicle_number,
            'progress_status' => $v->progress_status_cache,
            // 운항 상태 (2026-08-09) — 출고완료 탭에서 특히 쓸모 있다("나갔다"만으론 배 위인지 도착인지 모른다).
            //   재고(지급대기·일반·선적전)는 출고 전이라 대개 null 이다.
            'sailing' => $v->sailing_phase,
            'sailing_status' => $v->sailing_status,
            'vessel_name' => $v->vessel_name,
            'shipping_date' => $v->shipping_date?->toDateString(),
            'eta_date' => $v->eta_date?->toDateString(),
            'stock_location' => $v->stock_location,
            'stock_location_note' => $v->stock_location_note,
            'warehouse_in_date' => $v->warehouse_in_date?->toDateString(),
            'warehouse_out_date' => $v->warehouse_out_date?->toDateString(),
            'buyer_id' => $v->buyer_id,                   // 일반재고는 바이어 미정이라 null 가능
            'buyer' => $v->buyer?->name,
            // 「일부러 바이어 없이 산 차」인가 (2026-09-08). `buyer_id === null` 만으로는 **실수로 빠뜨린 차**와
            //   구분이 안 된다 — board 포털도 ERP 화면과 같은 뱃지를 띄울 수 있게 실어 보낸다.
            'buyer_undecided' => (bool) $v->buyer_undecided,
            'purchase_price' => (float) $v->purchase_price,
            'purchase_unpaid' => $v->purchase_unpaid_amount,
            'purchase_date' => $v->purchase_date?->toDateString(),
        ])->values();

        return response()->json([
            'count' => $data->count(),
            'total' => $total,          // shipped_out 의 [더 보기] 종료 판정용
            'category' => $category,
            'data' => $data,
        ]);
    }

    public function settlements(Request $request): JsonResponse
    {
        $sid = $this->salesmanId($request);
        $data = Settlement::query()->where('salesman_id', $sid)->with('vehicle')->get()
            ->map(fn (Settlement $s) => [
                'vehicle_number' => $s->vehicle?->vehicle_number,
                'status' => $s->settlement_status,
                'actual_payout' => $s->actual_payout,   // 실지급액 — 마진 raw 는 미포함
                'margin_rate' => $s->margin_rate,       // 마진율만(2026-10-14 jin) — null 은 null 그대로(분모 없음·내수)
                'confirmed_at' => $s->confirmed_at?->toDateString(),
                'paid_at' => $s->paid_at?->toDateString(),   // 실제 지급일 — board 가 받은 月(5/6월) 기준으로 묶음
            ])->values();

        return response()->json(['count' => $data->count(), 'data' => $data]);
    }

    /**
     * 월정산 미러 — 영업 본인이 「그 달에 실제로 받은 금액」 (2026-08-31 board 인계).
     *
     * 왜 배치인가: `settlement_payout_adjustments` 는 **개별 차량 정산은 무손상, 배치 총액에만 반영**한다.
     * 환수(−)·특별지급(+)이 있던 달은 차량별 `actual_payout` 을 정확히 합해도 통장 금액과 다르다.
     * board 는 조정의 존재조차 모르므로 배치를 미러해야 숫자가 맞는다.
     *
     * 🚫 **`total_payout`·`settlement_count` 를 실어보내지 말 것 — 전 영업 합계다.**
     *    나가는 순간 board 영업이 남의 정산 총액을 본다. 여기서 주는 세 합계는 **본인 행만 재집계**한 값이다.
     *    가드 = `BoardPayoutBatchApiTest`(응답 **본문 문자열**을 검사한다 — 매핑 배열만 보면 새어도 통과한다).
     *
     * 🚨 **`unbatched_paid` 는 예외 항목이 아니라 본류다.** 배치는 2026-07 에 생긴 개념이라
     *    그 전에 적재된 과거 정산은 전부 배치 밖이다(2026-08-31 실측: ssancarerp 3,815/3,815 = 100%,
     *    heymanerp 101/155 = 65%). ⇒ **그 달 수령액 = Σ net_payout + Σ unbatched_paid(그 달)** 이다.
     *    배치만 그리면 ssancarerp 영업 화면은 통째로 빈다.
     *
     * ⚠️ 상태 필터는 배치 쪽 `approved` 하나면 충분하다 — `rejectBy()` 가 멤버의 `payout_batch_id` 를
     *    떼면서 정산을 `confirmed` 로 남기므로, 반려된 배치에 `paid` 정산이 붙어 있을 수 없다.
     * ⚠️ 차량이 soft delete 되면 `belongsTo` 가 null 을 준다 — 급여 명세에 번호 없는 줄이 생긴다.
     *    `withTrashed()` 로 번호를 살린다(고아 정산 사고와 같은 부류).
     * ⚠️ `actual_payout` 은 vehicle·finalPayments·receivableHistories·salesman 을 타고 계산된다.
     *    한 사람이 수백 건일 수 있으므로 **넷 다 eager load** 한다. 🚫 컬럼 제한(`salesman:id,name`) 금지 —
     *    사내직원 tier 판정이 `per_unit_tier_enabled` 를 읽어 정산액이 통째로 틀어진다.
     */
    public function payoutBatches(Request $request): JsonResponse
    {
        $sid = $this->salesmanId($request);
        $withVehicle = fn ($q) => $q->withTrashed()->with(['finalPayments', 'receivableHistories']);

        $data = SettlementPayoutBatch::query()
            ->where('status', SettlementPayoutBatch::STATUS_APPROVED)
            ->with([
                'settlements' => fn ($q) => $q->where('salesman_id', $sid)
                    ->with(['vehicle' => $withVehicle, 'salesman']),
                'adjustments' => fn ($q) => $q->where('salesman_id', $sid),
                // ⏸➕ 2026-11-09 (jin) — 이 배치에 적힌 본인 보류·추가 줄(취소 제외). board 포털 요약 월별 뱃지.
                'holdLedger' => fn ($q) => $q->where('salesman_id', $sid)->where('status', '!=', PayoutHold::CANCELLED)->orderBy('id'),
                // 「○월 지급보류분」 조정 줄의 원본 귀속월 — 본인 줄만(남의 보류 달이 섞이면 안 된다)
                'releasedHolds' => fn ($q) => $q->where('salesman_id', $sid)->where('status', PayoutHold::RELEASED_BATCH),
            ])
            ->orderByDesc('month')
            ->get()
            ->map(function (SettlementPayoutBatch $b) use ($sid) {
                $settlementTotal = (int) $b->settlements->sum(fn (Settlement $s) => $s->actual_payout);
                $adjustmentTotal = (int) $b->adjustments->sum('amount');
                $ledgerRow = fn (PayoutHold $h) => [
                    'month' => $h->month,
                    'amount_krw' => (int) $h->amount_krw,   // hold = 지급과 같은 부호의 크기(보통 +) / extra = +/− 서명값
                    'status' => $h->status,                 // held | queued | released_batch | released_paid
                    'note' => $h->note,                     // 사유 — jin 11-09 «보내자». 입력자는 영업에게 보이는 것을 안다
                    'released_at' => $h->released_at?->toDateString(),
                ];
                $holds = $b->holdLedger->where('kind', PayoutHold::KIND_HOLD)->map($ledgerRow)->values();
                $extras = $b->holdLedger->where('kind', PayoutHold::KIND_EXTRA)->map($ledgerRow)->values();
                $sourceMonths = fn (string $kind) => $b->releasedHolds->where('kind', $kind)->pluck('month')->unique()->sort()->values()->all();

                return [
                    'batch_id' => $b->id,
                    'kind' => $b->kind,                            // month=월정산 / leaver=퇴사 정산(한 사람, 2026-10-15 가산 필드)
                    'month' => $b->month,                          // 귀속월 — ERP 화면 라벨과 같은 축
                    'status' => $b->status,
                    'decided_at' => $b->decided_at?->toDateString(),   // 승인 확정일(≈ 지급일)
                    'settlements' => $b->settlements->map(fn (Settlement $s) => [
                        'vehicle_number' => $s->vehicle?->vehicle_number,
                        'actual_payout' => $s->actual_payout,
                        'margin_rate' => $s->margin_rate,   // 마진율만(2026-10-14 jin) — null 그대로
                        'paid_at' => $s->paid_at?->toDateString(),
                    ])->values(),
                    'adjustments' => $b->adjustments->map(fn ($a) => [
                        'amount' => (int) $a->amount,
                        // 사유를 준다 — 안 주면 「조정 −729,250」만 떠서 설명 없이 깎인 것으로 보인다.
                        // 본인 조정이고 본인 차 얘기다. 입력 화면에 「영업에게 그대로 보인다」고 적어 뒀다.
                        'reason' => $a->reason,
                        // 종류(2026-11-09) — manual·carryover·loss·incentive·deposit·held_release·extra_release. 문자열 컬럼이라 더 생길 수 있다.
                        'kind' => $a->kind,
                        // held_release / extra_release 만 — 그 줄이 어느 달 보류·추가를 반영한 것인지(여러 달이 한 줄로 합쳐질 수 있어 배열)
                        'source_months' => in_array($a->kind, [SettlementPayoutAdjustment::KIND_HELD_RELEASE, SettlementPayoutAdjustment::KIND_EXTRA_RELEASE], true)
                            ? $sourceMonths($a->kind === SettlementPayoutAdjustment::KIND_HELD_RELEASE ? PayoutHold::KIND_HOLD : PayoutHold::KIND_EXTRA)
                            : [],
                    ])->values(),
                    'settlement_total' => $settlementTotal,
                    'adjustment_total' => $adjustmentTotal,
                    'net_payout' => $settlementTotal + $adjustmentTotal,
                    // ⏸➕ 2026-11-09 — 이 배치에 적힌 본인 보류·추가(취소 제외). ERP 에서 취소하면 다음 응답부터 사라진다(board 는 저장하지 않는다).
                    'holds' => $holds,
                    'extras' => $extras,
                    'held_total' => (int) $holds->sum('amount_krw'),
                    'extra_total' => (int) $extras->sum('amount_krw'),
                    // 보류 구성(jin 11-09 «중복으로 보인다») — 보류가 지급합계를 넘은 만큼은 추가를 흡수한 것. board 는 ⏸ 뱃지 하나 + 구성 툴팁,
                    // ➕ 는 extra_outside_total 이 0 이 아닐 때만. 계산은 SettlementPayoutBatch::holdCompositionFor 한 곳.
                    ...(function () use ($b, $sid, $holds, $extras) {
                        if ($holds->isEmpty() && $extras->isEmpty()) {
                            return ['held_payout_part' => 0, 'held_extra_part' => 0, 'extra_outside_total' => 0];
                        }
                        $c = $b->holdCompositionFor($sid);

                        return ['held_payout_part' => $c['held_payout'], 'held_extra_part' => $c['held_extra'], 'extra_outside_total' => $c['extra_outside']];
                    })(),
                    'finalized_at' => $b->finalized_at?->toDateString(),   // 월정산 최종 확정 도장 — null 이면 보류·추가가 아직 바뀔 수 있다
                ];
            })
            // 본인 행이 하나도 없는 배치는 뺀다 — 목록에 0원짜리가 뜨면 "왜 0원이지"가 된다. 보류·추가만 있는 사람은 남긴다(2026-11-09).
            ->filter(fn (array $r) => $r['settlements']->isNotEmpty() || $r['adjustments']->isNotEmpty() || $r['holds']->isNotEmpty() || $r['extras']->isNotEmpty())
            ->values();

        $unbatched = Settlement::query()
            ->where('salesman_id', $sid)
            ->where('settlement_status', 'paid')
            ->whereNull('payout_batch_id')
            ->with(['vehicle' => $withVehicle, 'salesman'])
            ->orderByDesc('paid_at')
            ->get()
            ->map(fn (Settlement $s) => [
                'vehicle_number' => $s->vehicle?->vehicle_number,
                'actual_payout' => $s->actual_payout,
                'margin_rate' => $s->margin_rate,   // 마진율만(2026-10-14 jin) — null 그대로
                'paid_at' => $s->paid_at?->toDateString(),
            ])->values();

        return response()->json([
            'count' => $data->count(),
            'data' => $data,
            'unbatched_paid' => $unbatched,
        ]);
    }

    /**
     * 바이어별 묶음 — 영업이 "이 바이어가 나에게 얼마 이득을 줬나"를 보는 뷰.
     *
     * - 판매(sale): 바이어별 판매금액 합(통화별). 바이어 = 판매측 개념(`buyer_id`).
     * - 정산(이득): 바이어 차량의 `actual_payout`(영업 실지급액) 합 = "나에게 준 이득".
     *   accessor 그대로 합산(환차·이월 반영). paid(확정)/전체 분리.
     * - 매입은 구입처(`purchase_from`) 기준이라 바이어 무관 → 미포함(설계 확정).
     */
    public function byBuyer(Request $request): JsonResponse
    {
        $sid = $this->salesmanId($request);

        $byBuyer = [];

        // 판매금액 — 바이어 배정된(판매된) 본인 차량
        foreach ($this->ownVehicles($sid)->where('sale_price', '>', 0)->whereNotNull('buyer_id')->with('buyer')->get() as $v) {
            $bid = $v->buyer_id;
            $byBuyer[$bid] ??= $this->emptyBuyerRow($v->buyer?->name);
            $byBuyer[$bid]['vehicle_count']++;
            $cur = $v->currency ?: 'KRW';
            $byBuyer[$bid]['sales_by_currency'][$cur] = ($byBuyer[$bid]['sales_by_currency'][$cur] ?? 0) + (float) $v->sale_price;
        }

        // 정산 실지급액 — 본인 정산을 차량의 바이어로 귀속
        foreach (Settlement::query()->where('salesman_id', $sid)->with('vehicle.buyer')->get() as $s) {
            $bid = $s->vehicle?->buyer_id;
            if ($bid === null) {
                continue;
            }
            $byBuyer[$bid] ??= $this->emptyBuyerRow($s->vehicle->buyer?->name);
            $byBuyer[$bid]['payout_total_krw'] += (int) $s->actual_payout;
            if ($s->settlement_status === 'paid') {
                $byBuyer[$bid]['payout_paid_krw'] += (int) $s->actual_payout;
            }
        }

        // 2026-11 ③ (jin 10-28) — 적립금 통화별 잔액. 바이어탭과 같은 값(SavingsLedger 단일 출처). 행이 없는 바이어는 [].
        $ledger = app(SavingsLedger::class);
        $withSavings = array_keys($ledger->balancesFor(array_keys($byBuyer)));
        foreach ($withSavings as $bid) {
            $byBuyer[$bid]['savings_balances'] = $ledger->portalBalances((int) $bid);
        }

        $data = collect($byBuyer)
            ->map(fn (array $row, $bid) => ['buyer_id' => (int) $bid] + $row)
            ->sortByDesc('payout_total_krw')   // 이득 큰 바이어부터 (채권 TOP10 패턴)
            ->values();

        return response()->json(['count' => $data->count(), 'data' => $data]);
    }

    /** 바이어 1행 초기값. payout: 전체(예상+확정) / paid(확정)만 분리. */
    private function emptyBuyerRow(?string $name): array
    {
        return [
            'buyer' => $name,
            'vehicle_count' => 0,
            'sales_by_currency' => [],
            'payout_total_krw' => 0,
            'payout_paid_krw' => 0,
            'savings_balances' => [],   // 2026-11 ③ — [{currency, balance, balance_krw}]
        ];
    }

    /**
     * 2026-11 ② (jin 10-28) — 송금인 Name·ID 전용 전송 (won 뒤, ERP 차량이 있을 때). 권위 = §14-2.
     *
     * - **덮어쓰기 + 감사**(purchase-sync 동봉은 빈 칸만 — 경로마다 규칙이 다르다, §14-3).
     * - 값이 같으면 no-op(감사 0 — `AuditLog::isRealChange` 가 모델 훅에서 거른다). `remitter_id` 빈 문자열 = 무시(지우기는 ERP 화면에서).
     * - 스코프 = §2 본인 차만. 남의 차·없는 차·지운 차 = **403**(선적요청 묶음과 같은 코드 — 존재 여부를 404 로 노출하지 않는다).
     * - 행위자 = 세션 없는 경로라 `salesman_email` 의 User 로 귀속(§8 #56, purchase-sync 와 같은 방식). 🚫 응답에 `remitter_id` 를 싣지 않는다.
     */
    public function remitter(Request $request, int $id): JsonResponse
    {
        // POST 는 body 에 salesman_email 이 온다(선적요청·요청 신호와 같은 방식) — query 는 폴백.
        $email = (string) ($request->input('salesman_email') ?? $request->query('salesman_email', ''));
        $sid = SalesmanResolver::resolveActiveOrFail($email)->id;
        $vehicle = $this->ownVehicles($sid)->whereKey($id)->first();
        abort_if($vehicle === null, 403);

        $data = $request->validate([
            'remitter_name' => ['required', 'string', 'max:100'],
            'remitter_id' => ['nullable', 'string', 'max:64'],
        ]);
        $name = trim($data['remitter_name']);
        abort_if($name === '', 422);
        $idValue = trim((string) ($data['remitter_id'] ?? ''));

        $hadPrevious = trim((string) $vehicle->remitter_name) !== '' || trim((string) $vehicle->remitter_id) !== '';
        // 같은 값이면 대입하지 않는다 — encrypted cast 는 같은 평문도 새 암호문이라 dirty 로 잡혀 감사 행이 생긴다.
        if ((string) $vehicle->remitter_name !== $name) {
            $vehicle->remitter_name = $name;
        }
        if ($idValue !== '' && (string) $vehicle->remitter_id !== $idValue) {
            $vehicle->remitter_id = $idValue;
        }

        $userId = User::where('email', $email)->value('id');
        AuditLog::actingAs($userId, fn () => $vehicle->save());
        $updated = array_values(array_filter(['remitter_name', 'remitter_id'], fn (string $c) => $vehicle->wasChanged($c)));

        return response()->json(['vehicle_id' => $vehicle->id, 'updated' => $updated, 'had_previous' => $hadPrevious]);
    }

    /**
     * 2026-11-12 탁송 배차(board 기획 §11 ①, jin «착수») — 보관위치 쓰기. 권위 = §16.
     *
     * - **덮어쓰기 + 감사**(board 가 ERP 현재값을 보여 주고 확인창 뒤에만 보낸다) — purchase-sync 동봉(§16-2)은 빈 칸만. 경로마다 규칙이 다르다(§14 와 같은 구조).
     * - 값은 `Vehicle::stockLocations()`(회사별 3종) 밖이면 422. `stock_location_note` 는 키가 오면 그 값(빈 문자열 = 비움), 안 오면 그대로.
     * - 스코프 = §2 본인 차만. 남의 차·없는 차·지운 차 = 403. 행위자 = `salesman_email` 의 User(§8 #56). 같은 값은 감사 0(`AuditLog::isRealChange`).
     */
    public function stockLocation(Request $request, int $id): JsonResponse
    {
        $email = (string) ($request->input('salesman_email') ?? $request->query('salesman_email', ''));
        $sid = SalesmanResolver::resolveActiveOrFail($email)->id;
        $vehicle = $this->ownVehicles($sid)->whereKey($id)->first();
        abort_if($vehicle === null, 403);

        $data = $request->validate([
            'stock_location' => ['required', 'string', Rule::in(Vehicle::stockLocations())],
            'stock_location_note' => ['nullable', 'string', 'max:200'],
        ]);
        $previous = ['stock_location' => $vehicle->stock_location, 'note' => $vehicle->stock_location_note];
        $vehicle->stock_location = $data['stock_location'];
        if ($request->has('stock_location_note')) {
            $note = trim((string) ($data['stock_location_note'] ?? ''));
            $vehicle->stock_location_note = $note === '' ? null : $note;
        }

        $userId = User::where('email', $email)->value('id');
        AuditLog::actingAs($userId, fn () => $vehicle->save());
        $updated = array_values(array_filter(['stock_location', 'stock_location_note'], fn (string $c) => $vehicle->wasChanged($c)));

        return response()->json([
            'vehicle_id' => $vehicle->id,
            'stock_location' => $vehicle->stock_location,
            'stock_location_note' => $vehicle->stock_location_note,
            'previous' => $previous,
            'updated' => $updated,
        ]);
    }

    /**
     * 2026-11-12 탁송 배차(board 기획 §11 ③) — 보관위치 읽기(탁송 탭을 열 때 ERP 현재값·마지막 변경자). 권위 = §16-3.
     * `updated_at`·`updated_by_name` 은 감사 행(stock_location·note)의 마지막 것 — 감사 전(11-12 이전) 값은 null. `options` = 이 회사의 보관위치 목록(버튼 그리기용).
     */
    public function stockLocationShow(Request $request, int $id): JsonResponse
    {
        $sid = SalesmanResolver::resolveActiveOrFail((string) $request->query('salesman_email', ''))->id;
        $vehicle = $this->ownVehicles($sid)->whereKey($id)->first();
        abort_if($vehicle === null, 403);

        $last = AuditLog::query()->where('auditable_id', $vehicle->id)
            ->whereIn('column_name', ['stock_location', 'stock_location_note'])
            ->with('user:id,name')->latest('id')->first();

        return response()->json([
            'vehicle_id' => $vehicle->id,
            'stock_location' => $vehicle->stock_location,
            'stock_location_note' => $vehicle->stock_location_note,
            'updated_at' => $last?->created_at?->toIso8601String(),
            'updated_by_name' => $last?->user?->name,
            'options' => Vehicle::stockLocations(),
        ]);
    }

    /**
     * 2026-11 ②-주소·전화 (jin 10-28 «ERP 개방») — 바이어 한 건, board COMMERCIAL INVOICE 생성용. 권위 = §3 「서류 생성용 예외」·§4 행.
     *
     * - 스코프 = `buyers.salesman_id` 본인(super `scope=all` 이면 전체). **비활성도 읽는다**(옛 바이어 서류 재발급). 남의 바이어·없는 id·지운 바이어 = 404.
     * - `address`=`buyers.address` · `phone`=`buyers.contact_phone` **그대로**(자유서식, 정규화 없음). 비면 null.
     * - 🚫 `contact_name`·`contact_email`·`memo` 는 계속 안 나간다. board 는 저장하지 않고 생성 시점에만 읽는다 — ERP 는 접근 기록 1행(감사 `board_buyer_contact_read`).
     */
    public function buyer(Request $request, int $id): JsonResponse
    {
        $all = $this->superScopeAll($request);
        $sid = $all ? null : $this->salesmanId($request);
        $b = Buyer::query()->whereKey($id)->with('country')->first();
        abort_if($b === null, 404);
        // 🔁 바이어는 있는데 내 담당이 아니다(담당이 다른 영업이거나 비어 있음 — 그만둔 영업의 바이어를 승계 안 한 경우) → 404 대신 **승계 안내**
        //    (jin 11-11 «404 에러 표시보단, ERP 의 관리자에게 바이어 승계가 필요합니다 정도로 알려주면»). 연락처는 안 나가고 접근 기록도 안 남긴다.
        //    ssancarerp 최근 1년 판매 14%·바이어 96명이 이 경우. 승계 = ERP 바이어 편집의 영업담당자 칸(관리 이상).
        if (! $all && (int) $b->salesman_id !== $sid) {
            return response()->json([
                'message' => 'ERP 관리자에게 바이어 승계가 필요합니다 — 이 바이어의 담당 영업이 '.($b->salesman_id ? '다른 사람' : '비어 있어').' 연락처를 내려 줄 수 없습니다.',
                'reason' => 'handover_needed',
                'buyer_id' => $b->id,
                'current_owner' => $b->salesman?->name,   // 담당 영업 이름(없으면 null) — 관리자가 누구에게서 승계할지 보게
            ], 403);
        }

        // 접근 기록 — 연락처가 나간 사실을 남긴다(문서 다운로드 로그와 같은 결). 행위자는 세션이 없어 old_value 에 요청자 이메일.
        AuditLog::create([
            'user_id' => null,
            'auditable_type' => Buyer::class, 'auditable_id' => $b->id,
            'action' => 'board_buyer_contact_read', 'column_name' => 'contact_phone',
            'old_value' => (string) $request->query('salesman_email', ''), 'new_value' => $all ? 'scope=all' : 'own',
            'ip_address' => $request->ip(),
        ]);

        return response()->json([
            'id' => $b->id,
            'name' => $b->name,
            'country' => $b->country?->name,
            'address' => trim((string) $b->address) !== '' ? $b->address : null,
            'phone' => trim((string) $b->contact_phone) !== '' ? $b->contact_phone : null,
        ]);
    }

    /**
     * 🧮 바이어 신용도만 (2026-11-11 jin «그 바이어의 신용도만 가져와. 무슨 영업이랑 매칭을 하고 연락처를 가져온다고») — board 클레임 보고서 BUYER PRIORITY.
     *
     * - 값 = `BuyerCreditScore::for()` 그대로(화면 buyers/index creditScore 와 단일 출처). 이력 없으면 0·'-'·false.
     * - 스코프 = **바이어 id 만**(영업 매칭 없음 — 클레임은 「차를 판 영업」 명의라 담당 영업 스코프면 ssancarerp 14%·바이어 96명이 404 였다).
     *   연락처(`buyer()`)는 종전대로 담당 영업만 — 이 통로엔 연락처가 없다. 지워진 바이어·없는 id = 404.
     * - board 조건 = 클레임 담당자 드로어·대표 승인 화면만(ERP 안에선 관리 이상만 보는 값), 영업 화면 ❌, 서버 1회 조회 → 클레임 행 스냅샷.
     * - 접근 기록 1행 `board_buyer_credit_read`(new_value = 등급/점수).
     */
    public function buyerCredit(Request $request, int $id): JsonResponse
    {
        $b = Buyer::query()->whereKey($id)->first();
        abort_if($b === null, 404);

        $credit = BuyerCreditScore::for($b);
        AuditLog::create([
            'user_id' => null,
            'auditable_type' => Buyer::class, 'auditable_id' => $b->id,
            'action' => 'board_buyer_credit_read', 'column_name' => 'credit_score',
            'old_value' => (string) $request->query('salesman_email', ''), 'new_value' => $credit['grade'].'/'.$credit['score'],
            'ip_address' => $request->ip(),
        ]);

        return response()->json([
            'buyer_id' => $b->id,
            'credit_score' => (int) $credit['score'],
            'credit_grade' => (string) $credit['grade'],
            'credit_available' => (bool) $credit['available'],
        ]);
    }

    /**
     * 바이어 전체 기준 거래·미수 요약 — board **클레임 담당자 창** 전용 (jin 2026-11-27, 스펙 §21).
     *
     * 배경: 클레임 담당자를 ERP 에서 관리(본인 팀만)로 좁히면, 다른 영업이 판 차의 클레임을 볼 때 그 바이어의 구매 대수·미수·입금률을
     *   볼 곳이 없다. 영업 명의 응답(/receivables)은 「그 영업이 판 차」만 주므로, 신용도(/credit)처럼 **바이어 id 로**(전 영업) 모은다.
     *
     * 🚪 **금액이 영업 구분 없이 나가는 첫 응답이라 문을 둔다**(jin «클레임이 있는 바이어만»):
     *   ① `vehicle_id` 가 **이 바이어에게 판 차**이거나 ② ERP 에 이 바이어의 클레임 기록이 이미 있을 때만 연다. 아니면 403.
     *   (board 클레임은 최종 승인 뒤에야 ERP 로 오므로 「ERP 에 클레임이 있다」만으로는 새 클레임 접수 때 못 본다 — 그래서 ①을 같이 둔다.)
     * - 값은 전부 기존 accessor·캐시(`sale_total_amount` · `sale_unpaid_amount` · `sale_unpaid_amount_krw_cache` · `unpaid_ratio` ·
     *   `Vehicle::aggregateUnpaidRatioPct`) — 다시 계산하지 않는다. 환율 없는 외화 차는 원화 합·전체 입금률에서 빠지고 `fx_missing_count` 로 센다.
     * - 🚫 연락처·주소·정산·차량 목록 없음. 접근 기록 1행 `board_buyer_summary_read`.
     * - 마진은 **클레임이 걸린 그 차 한 대**만(2026-12-02 jin) — `vehicle.margin_rate`(비율) · `vehicle.total_margin_krw`(원화 정수). 그 차의 정산 행 accessor 그대로
     *   (`Settlement::margin_rate` · `display_margin` — karaba 는 영업이익), 정산 행이 없거나 내수면 둘 다 null. 바이어 전체 합계에는 마진이 없다.
     */
    public function buyerSummary(Request $request, int $id): JsonResponse
    {
        $b = Buyer::query()->whereKey($id)->first();
        abort_if($b === null, 404);

        $sold = fn () => Vehicle::query()->cars()->where('buyer_id', $b->id)->where('sale_price', '>', 0);
        $vid = (int) $request->query('vehicle_id', 0);
        $claimCar = $vid > 0 ? $sold()->whereKey($vid)->with(['finalPayments', 'receivableHistories'])->first() : null;
        if ($claimCar === null && ! VehicleClaim::where('buyer_id', $b->id)->exists()) {
            return response()->json(['error' => 'claim_context_required'], 403);
        }

        $cars = $sold()->with(['finalPayments', 'receivableHistories'])->get();
        $byCurrency = $cars->groupBy('currency')->map(function ($g, $cur) {
            $total = (float) $g->sum(fn (Vehicle $v) => (float) $v->sale_total_amount);
            $unpaid = (float) $g->sum(fn (Vehicle $v) => max(0.0, (float) $v->sale_unpaid_amount));   // 과입금(음수)은 다른 차 미수를 깎지 않는다

            return [
                'currency' => (string) $cur,
                'vehicle_count' => $g->count(),
                'sale_total' => round($total, 2),
                'unpaid' => round($unpaid, 2),
                'paid_ratio' => $total > 0 ? round(max(0.0, 1 - $unpaid / $total), 3) : null,
            ];
        })->sortByDesc('vehicle_count')->values()->all();
        $pct = Vehicle::aggregateUnpaidRatioPct($sold());
        $firstSale = $cars->pluck('sale_date')->filter()->min();

        AuditLog::create([
            'user_id' => null,
            'auditable_type' => Buyer::class, 'auditable_id' => $b->id,
            'action' => 'board_buyer_summary_read', 'column_name' => 'buyer_summary',
            'old_value' => (string) $request->query('salesman_email', ''), 'new_value' => $claimCar ? 'vehicle:'.$claimCar->id : 'claim-on-file',
            'ip_address' => $request->ip(),
        ]);

        return response()->json(['data' => [
            'buyer_id' => $b->id,
            'vehicle_count' => $cars->count(),
            'vehicle_count_12m' => $cars->filter(fn (Vehicle $v) => $v->sale_date && $v->sale_date->gte(now()->subMonths(12)->startOfDay()))->count(),
            'first_sale_date' => $firstSale ? Carbon::parse($firstSale)->toDateString() : null,
            'by_currency' => $byCurrency,
            'unpaid_total_krw' => (int) round($cars->sum(fn (Vehicle $v) => max(0.0, (float) ($v->sale_unpaid_amount_krw_cache ?? 0)))),
            'paid_ratio' => $pct === null ? null : round(max(0.0, 1 - $pct / 100), 3),
            'unpaid_vehicle_count' => $cars->filter(fn (Vehicle $v) => $v->sale_unpaid_amount_krw_cache === null || $v->sale_unpaid_amount_krw_cache > 0)->count(),
            'fx_missing_count' => $cars->filter(fn (Vehicle $v) => $v->sale_unpaid_amount_krw_cache === null)->count(),
            'vehicle' => $claimCar ? [
                'vehicle_id' => $claimCar->id,
                'currency' => $claimCar->currency,
                'sale_total' => (float) $claimCar->sale_total_amount,
                'unpaid' => (float) $claimCar->sale_unpaid_amount,
                'unpaid_ratio' => $claimCar->unpaid_ratio,
                'fully_paid' => $claimCar->sale_unpaid_amount_krw_cache !== null && $claimCar->sale_unpaid_amount_krw_cache <= 0,
            ] + $this->claimCarMargin($claimCar) : null,
        ]]);
    }

    /**
     * 클레임이 걸린 그 차의 마진율 · 총마진(원화) — 그 차의 정산 행 값 그대로 (jin 2026-12-02, 스펙 §21).
     * 다시 계산하지 않는다(board 가 마진율 × 판매가로 만들면 정산환율이 달라 ERP 값과 어긋난다). 정산 행 없음 · 내수 = 둘 다 null.
     *
     * @return array{margin_rate: float|null, total_margin_krw: int|null}
     */
    private function claimCarMargin(Vehicle $car): array
    {
        $s = Settlement::query()->where('vehicle_id', $car->id)->orderByDesc('id')->first();
        if ($s === null || $s->is_domestic) {
            return ['margin_rate' => null, 'total_margin_krw' => null];
        }
        $s->setRelation('vehicle', $car);
        $rate = $s->margin_rate;

        return ['margin_rate' => $rate, 'total_margin_krw' => $rate === null ? null : (int) $s->display_margin];
    }

    /**
     * 2026-11 ③ (jin 10-28 «적립금만») — 바이어 한 명의 적립금 잔액 + 이력. board 새 탭 「적립금」.
     *
     * - 스코프 = `buyers.salesman_id` **본인만** — 남의 바이어·없는 id·지운 바이어 = 404(§2 IDOR, 목록과 달리 빈 목록이 아니다).
     * - 현금 디파짓(`BuyerCashReceipt`)은 다른 돈 — 싣지 않는다.
     * - 🚫 `note` 는 내려주지 않는다(자유 입력 내부 메모 `sv_note` 가 섞인다). ADJUSTMENT·CANCELLED 는 라벨만.
     * - `limit` 기본 20 · 최대 100 · 최신순(id desc).
     */
    public function buyerSavings(Request $request, int $id): JsonResponse
    {
        $sid = $this->salesmanId($request);
        abort_unless(Buyer::where('id', $id)->where('salesman_id', $sid)->exists(), 404);

        $limit = max(1, min(100, (int) $request->query('limit', 20)));
        $history = SavingsStatus::where('buyer_id', $id)
            ->with('vehicle:id,vehicle_number')
            ->orderByDesc('id')->limit($limit)->get()
            ->map(fn (SavingsStatus $t) => [
                'id' => $t->id,
                'type' => $t->transaction_type,
                'amount' => (float) $t->savings,
                'currency' => $t->currency,
                'date' => $t->created_at?->toDateString(),
                'vehicle_number' => $t->vehicle?->vehicle_number,
            ])->values();

        return response()->json([
            'buyer_id' => $id,
            'balances' => app(SavingsLedger::class)->portalBalances($id),
            'history' => $history,
        ]);
    }

    /**
     * board 경매/구매 드로어용 — 영업 본인 바이어 목록 (드롭다운).
     * jin 2026-06-23: 전체 활성이 아니라 **영업 본인 바이어만**(IDOR 격리 유지). board 는
     * salesman_email 로 본인 바이어만 보고 신차에 지정. 응답 = 화이트리스트만(연락처·PII 금지).
     */
    public function buyers(Request $request): JsonResponse
    {
        // 🔓 super 전체 보기(scope=all) — 아니면 종전대로 본인 영업 스코프. 판정은 superScopeAll() 한 곳.
        $all = $this->superScopeAll($request);
        $sid = $all ? null : $this->salesmanId($request);
        $buyers = Buyer::query()->when(! $all, fn ($q) => $q->where('salesman_id', $sid))->where('is_active', true)
            ->with(['country', 'salesman:id,name'])->orderBy('name')->get();

        // 🔒 매입 등록 락 (2026-08-10) — board 가 **낙찰 전에** 막을 수 있게 같이 내려준다.
        //   ERP 차량관리는 저장 시점에 막지만, board 는 이미 `status='won'`(= 돈이 나간 뒤)에
        //   보내므로 그때 거부해봐야 늦다. 예방은 바이어를 고르는 이 화면에서만 가능하다.
        //   판정은 `PurchaseRegistrationGate` 단일 출처 — 조건을 여기 옮겨 적지 말 것(SKILLS §8 #44).
        //   ⚠️ 키가 없는 바이어 = 판정 근거 없음 = **통과**(락 아님). board 도 그렇게 읽어야 한다.
        $verdicts = PurchaseRegistrationGate::forBuyerIds($buyers->pluck('id')->all());
        // 🔐 매입 락 해제 승인으로 남은 대수(2026-11-19, §17) — 락이어도 이게 1 이상이면 board 는 구매확정을 통과시킨다.
        $allowances = BoardPurchaseLockAllowance::summaries($buyers->pluck('id')->all());

        $data = $buyers->map(function (Buyer $b) use ($verdicts, $allowances) {
            $v = $verdicts[$b->id] ?? null;
            $g = $v['gauge'] ?? null;

            return [
                'id' => $b->id,
                'name' => $b->name,
                'country' => $b->country?->name,
                // 누구 바이어인지 — scope=all 에서 super 가 고를 때 본다(이름뿐, PII 아님). 본인 스코프에선 늘 본인.
                'salesman_id' => $b->salesman_id,
                'salesman_name' => $b->salesman?->name,
                // 평탄한 bool — board 가 최소 구현으로도 막을 수 있게.
                'purchase_locked' => (bool) ($v['locked'] ?? false),
                // 승인으로 남은 등록 대수 — 없으면 null. `purchase_locked` 는 원판정 그대로다(승인이 있어도 true).
                'purchase_lock_allowance' => isset($allowances[$b->id])
                    ? ['remaining' => $allowances[$b->id]['remaining'], 'expires_at' => $allowances[$b->id]['expires_at']]
                    : null,
                // 사람에게 "왜 막혔는지"를 보여주기 위한 근거. 락이 아니어도 함께 내려간다
                // (남은 여력을 보고 판단하는 게 예방의 핵심이라 막힌 뒤에만 주면 늦다).
                //
                // 🚨 `basis`(락을 정하는 값)와 `reference`(참고 숫자)를 **일부러 분리**했다.
                //    ratio 모드에서 `available_krw`(보증금 여력)는 락 판정과 **무관**해서 서로 모순돼
                //    보인다 — "여력 0원인데 등록됨" / "락인데 여력 1천만" 이 둘 다 실제로 생긴다
                //    (게이트는 미수율을 보고, 여력은 입금액×비율−매입지급이라 분모·분자가 다르다).
                //    한 덩어리로 내려주면 board 가 반드시 나란히 렌더하고, 영업은 그걸 보고 오판한다.
                //    board 는 **`basis` 만 근거로 표시**할 것.
                'purchase_lock' => [
                    'locked' => (bool) ($v['locked'] ?? false),
                    'mode' => (string) ($v['mode'] ?? PurchaseRegistrationGate::MODE_OFF),
                    'basis' => self::purchaseLockBasis($v, $g),
                    'reference' => [
                        'unpaid_krw' => $g['unpaid_krw'] ?? null,
                        'vehicle_count' => $g['vehicle_count'] ?? null,   // 선적 전 진행중 대수
                        'unpaid_ratio_pct' => $g ? round($g['ratio'] * 100, 1) : null,
                        // 보증금 여력 = 입금액×비율 + 무담보 − 매입 지급. **락 판정 미사용**(표시 전용).
                        'available_krw' => $g['available_krw'] ?? null,
                        'unsecured_limit_krw' => $g['unsecured_limit_krw'] ?? null,
                        'unsecured_available_krw' => $g['unsecured_available_krw'] ?? null,
                    ],
                ],
            ];
        })->values();

        return response()->json(['count' => $data->count(), 'data' => $data]);
    }

    /**
     * 매입 락을 **실제로 결정하는 값 하나**만 골라 낸다 — board 표시의 단일 근거.
     *
     * `kind` 로 단위가 갈린다:
     *   - `ratio`         : current/limit = 미수율(%)  — 현재가 한계를 **초과**하면 락
     *   - `unsecured_krw` : current/limit = 원(무담보 잔액/한도) — 잔액이 **0 이하**면 락
     *   - `null`          : 판정 근거 없음(신규 바이어) 또는 락 토글 OFF
     */
    private static function purchaseLockBasis(?array $verdict, ?array $gauge): array
    {
        $mode = $verdict['mode'] ?? PurchaseRegistrationGate::MODE_OFF;

        if ($gauge === null || $mode === PurchaseRegistrationGate::MODE_OFF) {
            return ['kind' => null, 'current' => null, 'limit' => null];
        }

        if ($mode === PurchaseRegistrationGate::MODE_UNSECURED) {
            return [
                'kind' => 'unsecured_krw',
                'current' => (int) $gauge['unsecured_available_krw'],   // 남은 무담보
                'limit' => (int) $gauge['unsecured_limit_krw'],
            ];
        }

        return [
            'kind' => 'ratio',
            'current' => round($gauge['ratio'] * 100, 1),                        // 현재 미수율(%)
            'limit' => round(((float) ($verdict['threshold'] ?? 0)) * 100, 1),   // 임계(%)
        ];
    }

    /**
     * board 드로어용 — 선택 바이어 하위 컨사이니 목록.
     * IDOR — 요청 buyer_id 가 본인 소유일 때만 반환(타 영업 바이어 컨사이니 열람 차단).
     */
    public function consignees(Request $request): JsonResponse
    {
        // 🔓 super 전체 보기(scope=all) — 소유 검사만 건너뛴다(바이어 존재·활성은 그대로).
        $all = $this->superScopeAll($request);
        $sid = $all ? null : $this->salesmanId($request);
        $buyerId = (int) $request->query('buyer_id', 0);

        $ownsBuyer = $buyerId > 0
            && Buyer::where('id', $buyerId)->when(! $all, fn ($q) => $q->where('salesman_id', $sid))->exists();

        $data = $ownsBuyer
            ? Consignee::query()->where('buyer_id', $buyerId)->where('is_active', true)
                ->orderBy('name')->get()
                ->map(fn (Consignee $c) => ['id' => $c->id, 'name' => $c->name])->values()
            : collect();

        return response()->json(['count' => $data->count(), 'data' => $data]);
    }

    public function finance(Request $request): JsonResponse
    {
        $sid = $this->salesmanId($request);
        $vehicles = $this->ownVehicles($sid)->get();

        return response()->json([
            // NULL(환율 미입력)은 합산서 제외(?? 0 금지 — cash_audit 교훈). fx_missing_count 로 별도 노출.
            // 결제대기(grace) 제외 — board 도 같은 DB·같은 채권 정의를 봄(jin 2026-07-06). scopeExcludeReceivableGrace
            //   단일 출처(=채권관리·대시보드와 동일 fresh 기준). 컬렉션($vehicles) 대신 fresh 쿼리로 스코프 적용.
            'unpaid_total_krw' => (int) $this->ownVehicles($sid)
                ->whereNotNull('sale_unpaid_amount_krw_cache')
                ->excludeReceivableGrace()
                ->sum('sale_unpaid_amount_krw_cache'),
            'purchase_unpaid_total' => (int) $vehicles->where('purchase_price', '>', 0)->sum->purchase_unpaid_amount,
            'fx_missing_count' => $vehicles->where('sale_price', '>', 0)
                ->filter(fn (Vehicle $v) => $v->sale_unpaid_amount_krw_cache === null)->count(),
            'settlement_pending_count' => Settlement::where('salesman_id', $sid)
                ->whereIn('settlement_status', ['pending', 'calculating', 'confirmed'])->count(),
        ]);
    }
}
