<?php

namespace App\Models;

use App\Exceptions\ClaimUsageException;
use App\Services\ClaimUsage;
use App\Services\LockThresholdResolver;
use App\Support\AlimtalkRecipients;
use App\Support\SearchTerm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class Vehicle extends Model
{
    // 문자열 앞뒤 공백 자동 제거 (jin 2026-08-06) — '19더9065' 와 '19더9065 ' 가 두 값으로 갈려
    //   검색이 나뉘던 문제. 저장 경로(화면·엑셀 import·purchase-sync API) 전부에 걸린다.
    use Concerns\TrimsStringAttributes;
    use SoftDeletes;

    /** 매입취소 상태 (jin 2026-07-18) — 위약금은 sale_price·채권 배관 재사용, progress 오염만 이 마커로 분리. */
    /**
     * 「예외 대상」 목록이 그 행의 `settlementBlockers()` 를 담아 두는 자리 — **DB 컬럼이 아니다**.
     *
     * 🔑 **선언된 프로퍼티여야 한다.** 동적 속성으로 붙이면 Eloquent `__set` 을 타서 **어트리뷰트가
     *    되고**, 그 모델을 저장하는 순간 「컬럼 없음」으로 죽는다. 여기 선언해 두면 그 경로를 안 탄다.
     * 🚫 판정에 쓰지 말 것 — 단일 출처는 `settlementBlockers()` 다. 이건 같은 요청 안에서
     *    같은 계산을 두 번 하지 않으려는 것뿐이다(후보 458행이면 poll 마다 쿼리 900개 차이).
     */
    public ?array $gateBlockers = null;

    public const CANCEL_NONE = 'none';

    public const CANCEL_ACTIVE = 'cancelled';        // 매입취소 — 위약금 채권 추적(미수>0=진행, 미수0=취소완료 표시)

    public const CANCEL_CLOSED = 'cancelled_closed'; // 미수 마감 — 못 받고 종료(프리랜서 손실 절반 부담)

    /**
     * 🚫 **매입취소 차량이 들어가면 안 되는 단계 큐** (jin 2026-09-09 제보).
     *
     * 매입을 취소했으면 **말소·통관·선적·B/L·DHL 은 영영 일어나지 않는다.** 그런데 위약금을
     * `sale_price` 로 추적하는 구조(2026-07-18) 때문에 진행상태가 「판매완료」로 계산되고,
     * 그 아래 단계 큐들이 전부 «이 차는 수출해야 하는데 말소가 안 됐다» 로 읽었다.
     *
     * 실사고 = heymanerp `222나4513`(2026-07-18 취소 · 위약금 600 EUR **완납** · 라벨 「취소완료」)이
     * **6개 큐**에 걸려 매입 완납일부터 **107일째** 말소 재촉을 받고 있었다(말소 알림톡 대상 6대 중 1대).
     * 회사 전체 매입취소 4대 중 `clearance_info_missing`·`clearance_candidates` 는 **4대 전부**였다.
     *
     * 🔑 **돈 큐는 여기 넣지 않는다** — 위약금 채권 추적이 매입취소 기능의 본체다:
     *   · `sale_unpaid` · `receivable_*` — 위약금을 계속 받아야 한다
     *   · `purchase_unpaid` · `purchase_balance_due` — 딜러 대금은 재무가 봐야 할 돈이다(jin 2026-09-09 확인)
     *   · `exchange_rate_missing` — 위약금이 외화면 환율이 필요하다
     *
     * ⚠️ 이 목록은 `scopeAction` **한 곳**에서만 적용된다 — 대시보드 카운트·차량목록·알림톡이 같은
     *    출처를 보므로 세 숫자가 함께 맞는다. 큐마다 따로 빼면 조용히 갈린다(§8 #44).
     */
    private const NOT_FOR_CANCELLED = [
        'deregistration_needed',
        'clearance_needed', 'clearance_request_needed', 'clearance_info_missing',
        'clearance_stuck', 'clearance_candidates', 'forwarding_missing',
        'export_declaration_upload_needed',
        'shipping_needed', 'shipping_process_needed', 'bl_upload_needed',
        'dhl_needed', 'dhl_dispatch_needed',
        'eta_clearance_reminder', 'eta_missing',
        'document_deadline_reminder',
    ];

    /**
     * 🏠 **내수(국내 판매) 차량이 안 들어가는 단계 큐** (jin 2026-09-17).
     *
     * jin: *「정산 안 하는 사용자는 내수용처럼 국내에서 사고파는 거라 **말소를 직접적으로 하지 않아서**
     *        지금 말소처리필요에 다 잡힌다」* — ssancarerp 실측 「말소 처리 필요」 274대 중 **21대(7.7%)**,
     *        「말소 필요」 토글 270대 중 21대, 말소 재촉 알림톡 15대 중 1대가 그것이었다.
     *        말소는 **사는 쪽이 한다**(jin 2026-09-17 «말소는 ssancarerp 에서 안 한다») — 재촉해도 우리 일이 아니다.
     *        ⚠️ 그 차들에도 말소 체크(11대)·말소등록증(10대)이 있는데, 그건 **상대가 한 것을 뒤에 기록**한 것이다.
     *
     * 🔑 **판정은 「내수 바이어」다 — 담당자가 아니다.** 실측으로 두 키가 지금은 같은 집합을 가르지만
     *    (담당자 「헤이맨」 33대 = 내수 바이어 33대 = KRW 33대), 말소를 안 하는 **원인은 국내 거래**이지
     *    「지급 대상이 아니라서」가 아니다. `salesmen.payout_excluded`(2026-09-16, 사람이 아닌 계정용)에
     *    두 번째 뜻을 얹으면 「지급은 제외인데 말소는 우리가 하는」 담당자가 생길 때 조용히 빠진다(§8 #64).
     *    게다가 내수 바이어 차량은 34대인데 그 담당자는 33대다 — **1대는 담당자가 다르다.** 바이어 키만 그걸 잡는다.
     *
     * 🚫 **돈 큐는 여기 넣지 않는다** — 매입취소(`NOT_FOR_CANCELLED`)와 같은 선이다. 내수도 돈은 받고
     *    정산도 한다(내수 공식 2026-09-08): `purchase_unpaid` · `sale_unpaid` · `receivable_*` ·
     *    `settlement_*` · `exchange_rate_missing` 은 그대로 잡혀야 한다.
     *
     * ⚠️ 목록이 위(`NOT_FOR_CANCELLED`)와 **같다** — 둘 다 「이 차는 수출 흐름을 안 탄다」이기 때문이다.
     *    복사해 적지 않고 **참조**한다(갈리면 한쪽만 고쳐진다, §8 #45). 나중에 갈라야 하면 그때 풀어 쓸 것.
     */
    private const NOT_FOR_DOMESTIC = self::NOT_FOR_CANCELLED;

    /**
     * 🧩 품목(부품 · 기타 — `kind='item'`)이 들어가지 않는 큐 (jin 2026-12-02 기획).
     *
     * 품목은 서류 · 선적 · 말소 흐름이 없고 정산도 만들지 않는다 → 단계 큐 전부 + 정산 생성 · 운임 확정 대기 · 판매/매입 대수 필터에서 뺀다.
     * 🔑 **돈 큐는 넣지 않는다**(`sale_unpaid` · `purchase_unpaid` · `purchase_balance_due` · `receivable_*` · `exchange_rate_missing`) —
     *    품목은 미수를 보려고 만든 것이다. 「다 받음」(거래완료)이어도 매입 대금이 남았으면 `purchase_unpaid` 에 남는다(아래 scopeAction).
     */
    private const NOT_FOR_ITEMS = [
        ...self::NOT_FOR_CANCELLED,
        'settlement_create_needed', 'settlement_blocked_by_unpaid', 'freight_confirm_pending',
        'has_sale', 'has_purchase',
    ];

    /** 매입취소(진행/완료/마감 어느 단계든) 여부. progress·정산·판매KPI 분기 단일 출처. */
    public function isPurchaseCancelled(): bool
    {
        return ($this->cancel_status ?? self::CANCEL_NONE) !== self::CANCEL_NONE;
    }

    /** 매입취소 상태 한글 라벨 (배지·목록용). null=정상. '취소완료'는 미수0에서 계산(별도 저장 안 함). */
    public function getCancelStatusLabelAttribute(): ?string
    {
        return match ($this->cancel_status) {
            self::CANCEL_ACTIVE => $this->sale_unpaid_amount <= 0 ? '취소완료' : '매입취소',
            self::CANCEL_CLOSED => '미수마감',
            default => null,
        };
    }

    /**
     * 미수 마감 시 담당자(프리랜서) 부담 몫 = 동결 부족분(cancel_shortfall_krw)의 절반.
     * 사내직원(employee) / 미마감 / 미동결 = 0 (회사 전액 부담). 월정산 조정 입력 기준값.
     */
    public function getCancelFreelancerLossKrwAttribute(): int
    {
        if ($this->cancel_status !== self::CANCEL_CLOSED || $this->cancel_shortfall_krw === null) {
            return 0;
        }

        return $this->salesman?->type === 'freelance' ? intdiv((int) $this->cancel_shortfall_krw, 2) : 0;
    }

    /**
     * 미반영 매입취소 손실 — 담당자별 프리랜서 부담 몫 (jin 2026-08-06).
     *
     * 정산관리 담당자 카드에 "필터 무관 현재 잔액"으로 노출한다(unconsumed_carryover 와 같은 성격).
     * 실무자가 정산관리만 보고 있어서 월정산 지급 화면의 손실 요약을 놓친다는 제보에서 나왔다.
     *
     * ⚠️ **표시 전용이다.** 실제 차감은 「월정산 지급」의 담당자 조정에서 한 번만 하고,
     *    거기서 「반영 표시」를 누르면 cancel_loss_settled_at 이 찍혀 이 목록에서 빠진다.
     *    정산 합계(actual_payout_sum)에 더하면 월정산과 **이중 청구**가 된다.
     *
     * 기간 필터를 받지 않는다 — 월정산 쪽은 cancelled_at 기간(지급 실행 축)으로 거르지만,
     * 여기는 "지금 남아 있는 미반영 잔액"이 알고 싶은 값이라 축이 다르다.
     *
     * ⚠️ `vehicle_ids` 를 함께 준다 — 호출부가 차량번호로 id 를 되찾으면 안 된다.
     *    운영에 **같은 차량번호가 여러 행** 존재한다(재등록·중복입력). 번호로 조회하면 엉뚱한 차에 도장이 찍힌다.
     *
     * @return array<int, array{sum: int, plates: array<int, string>, vehicle_ids: array<int, int>}>
     */
    public static function unsettledCancelLossBySalesman(): array
    {
        $rows = static::query()
            ->where('cancel_status', self::CANCEL_CLOSED)
            ->whereNull('cancel_loss_settled_at')
            ->whereNotNull('cancel_shortfall_krw')
            ->whereNotNull('salesman_id')
            ->with('salesman:id,type')
            ->get(['id', 'vehicle_number', 'salesman_id', 'cancel_status', 'cancel_shortfall_krw']);

        $out = [];
        foreach ($rows as $v) {
            $half = $v->cancel_freelancer_loss_krw;   // 사내직원 = 0 (회사 전액 부담)
            if ($half <= 0) {
                continue;
            }
            $sid = (int) $v->salesman_id;
            $out[$sid] ??= ['sum' => 0, 'plates' => [], 'vehicle_ids' => []];
            $out[$sid]['sum'] += $half;
            $out[$sid]['plates'][] = $v->vehicle_number;
            $out[$sid]['vehicle_ids'][] = (int) $v->id;
        }

        return $out;
    }

    /**
     * 🧩 구분(`vehicles.kind`) — 차량 / 품목 (jin 2026-12-02 기획 · 12-05 착수).
     *
     * 품목 = 차가 아닌 것(부품 · 기타)을 같은 표에 두고 **미수금만** 본다. 대수 · 매출 · 마진 · 재고 · 서류 · board · 바이어 사이트에는
     * 안 나오고, 판매 미수 · 매입 미지급 · 자금보고에는 나온다.
     *
     * 🚫 전역 스코프로 가르지 않는다 — 입금 줄의 `$p->vehicle?->refreshCaches()` 가 품목이면 조용히 null 이 되어 미수 캐시가 안 갱신된다.
     *    대수 · 매출을 세는 조회마다 `->cars()` 를 명시한다.
     * 🚫 `kind` 는 `$fillable` 에 없다 — 만들 때 직접 대입하고, 만든 뒤에는 못 바꾼다(`booted` 의 updating 훅).
     * ⚠️ 새 인스턴스에는 DB 기본값이 안 보인다(SKILLS §8 #80) — 판정은 `isItem()` 으로만.
     */
    public const KIND_CAR = 'car';

    public const KIND_ITEM = 'item';

    public function isItem(): bool
    {
        return ($this->kind ?? self::KIND_CAR) === self::KIND_ITEM;
    }

    /** 다음 품목 번호 — 이번 달의 가장 큰 순번 + 1. 같은 순간에 둘이 만들면 락을 기다린다. */
    public static function nextItemNumber(): string
    {
        $prefix = 'P-'.now()->format('ym').'-';

        return Cache::lock('vehicle-item-number', 5)->block(5, function () use ($prefix) {
            $max = 0;
            foreach (self::withTrashed()->where('vehicle_number', 'like', $prefix.'%')->pluck('vehicle_number') as $no) {
                $max = max($max, (int) substr((string) $no, strlen($prefix)));
            }

            return $prefix.str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
        });
    }

    /** 차량만 — 대수 · 매출 · 마진 · 재고 · 진행 단계 · 서류 · 연동처럼 「차」를 세는 조회에 붙인다. */
    public function scopeCars(Builder $q): Builder
    {
        return $q->where($q->qualifyColumn('kind'), self::KIND_CAR);
    }

    /** 품목만. */
    public function scopeItems(Builder $q): Builder
    {
        return $q->where($q->qualifyColumn('kind'), self::KIND_ITEM);
    }

    protected $fillable = [
        'vehicle_number', 'sales_channel', 'progress_status_cache',
        'item_name', 'hold_vehicle_id',   // 품목 등록(2026-12-05) — `kind` 는 일부러 뺐다(아래 KIND_* 주석)
        'progress_status_rule_version', 'is_override_active',
        'receivable_risk', 'sale_unpaid_amount_krw_cache', 'receivable_manager_id',
        'cancel_status', 'cancelled_at', 'cancel_shortfall_krw', 'cancel_loss_settled_at',
        // 큐 16 — 헤이맨/카풀 5컬럼 drop (tax_invoice_1·2_date·amount, agency_fee).
        'brand', 'model_type', 'year', 'cc', 'weight_kg', 'mileage', 'color',
        'nice_reg_vin', 'nice_reg_engine_no', 'nice_reg_fuel_type', 'nice_reg_use_type',
        'nice_reg_vehicle_form', 'nice_reg_first_date', 'nice_reg_date',
        'nice_reg_owner_name', 'nice_reg_owner_addr', 'nice_reg_owner_rrn', 'nice_reg_owner_rrn_encrypted_at', 'nice_reg_max_load',
        'nice_reg_passengers', 'nice_reg_color',
        'nice_spec_maker', 'nice_spec_model', 'nice_spec_year', 'nice_spec_displacement',
        'nice_spec_transmission', 'nice_spec_drive_type', 'nice_spec_length',
        'nice_spec_width', 'nice_spec_height', 'nice_spec_wheelbase',
        'nice_spec_curb_weight', 'nice_spec_fuel_efficiency',
        'purchase_date', 'warehouse_out_date', 'stock_location', 'stock_location_note',
        'salesman_id', 'purchase_from', 'purchase_source', 'c_no', 'purchase_price', 'selling_fee',
        'purchase_evidence_type', 'purchase_partner_type',   // karaba (구) flat — 존치(데이터 안전)
        'purchase_registration_type', 'purchase_evidence_subtype', 'is_dealer_purchase',   // karaba 2단 캐스케이드 + 매매상 체크 (Phase 1, 2026-07-22)
        'is_deposit_purchase', 'deposit_purchase_at',   // 보증금 매입 마커 + 도장 일시 — 재무 C2 선지급 확정 시 자동 set (2026-07-23)
        'is_unsecured_down',   // 무담보로 지급한 계약금 표시 (jin 2026-08-10) — 회사가 바이어 대신 낸 것만 체크
        'has_mortgage',        // 저당 설정 표시 (jin 2026-08-21) — 딜러 입금완료 알림톡의 저당 해지 요청 문구를 가른다
        // 큐 20-A — 매입처 계좌 4컬럼 (purchase_seller_account encrypted)
        'purchase_seller_bank', 'purchase_seller_account', 'purchase_seller_holder', 'purchase_bank_memo',
        // 2026-11 ② (jin 10-28) — 송금인 Name·ID. 차량 단위(바이어 passport_id 와 다른 사람). remitter_id 는 encrypted cast.
        'remitter_name', 'remitter_id',
        'deal_type',   // 2026-11-01 B2B 파트너스 — DP/FD (거래별, Vehicle::DEAL_TYPES)
        // 2026-07-03 — 매도비 계좌 3컬럼 (purchase_fee_account encrypted). 매입가 계좌와 별도 주체.
        'purchase_fee_bank', 'purchase_fee_account', 'purchase_fee_holder',
        'cost_deregistration', 'cost_license', 'cost_towing', 'cost_carry',
        'cost_shoring', 'cost_insurance', 'cost_transfer', 'cost_parking', 'cost_extra1', 'cost_extra2',
        'cost_inspection', 'cost_performance', 'cost_repair', 'cost_advertising',   // karaba 비용 4개 (Phase 2, 2026-07-22)
        'parts_amount',   // karaba 부품 기록(미추적 — 미수·정산·매출 제외)
        'transport_fee_usd',   // 운임비 USD 기록칸(순수 메모 — 어떤 계산에도 미포함, jin 2026-08-05)
        'usd_exchange_rate',   // board 매입 때 USD 환율 메모(계산 미포함 — 판매통화 환율은 exchange_rate, jin 2026-10-22)
        'purchase_vat_amount',   // karaba 매입세액VAT (Phase 3 — 이익율 정산 영업이익 계산)
        // 큐 22-C-E (2026-05-20) — down_payment / selling_fee_payment DROP.
        // 2컬럼은 purchase_balance_payments.type enum (down/selling_fee) 로 통합.
        'purchase_remittance_memo',
        'registration_number', 'reg_cert_number',
        'is_deregistered', 'deregistration_document', 'deregistration_notice_phone',
        'sale_date', 'currency', 'exchange_rate', 'buyer_id', 'buyer_undecided', 'consignee_id',
        'sale_price', 'tax_dc', 'commission', 'transport_fee', 'auto_loading',
        // 큐 22-A-3 (2026-05-20) — deposit_down_payment / interim_payment / advance_payment1 / advance_payment2 DROP.
        // 4컬럼은 final_payments.type enum (deposit_down/interim/advance_1/advance_2) 로 통합.
        'sale_other_costs', 'savings_used',
        'export_buyer_id', 'export_consignee_id', 'forwarding_company_id',
        'export_declaration_amount', 'shipping_date', 'eta_date', 'shipping_method',
        'port_of_loading', 'incoterms', 'discharge_port_id',
        'export_declaration_document', 'export_declaration_number', 'is_export_cleared',
        'forwarding_email_sent',
        'bl_buyer_id', 'bl_consignee_id', 'bl_number', 'container_number',
        'bl_loading_location', 'vessel_name', 'bl_document', 'checkbill_document', 'bl_type', 'bl_issue_date', 'document_deadline_date',
        'dhl_recipient_name', 'dhl_recipient_address', 'dhl_recipient_phone',
        'dhl_sender_name', 'dhl_sender_address', 'dhl_weight', 'dhl_dimensions',
        'dhl_request', 'memo', 'imported_at',
        // 탭별 메모 5칸 (2026-08-11) — 목록은 self::TAB_MEMOS 단일 출처.
        'memo_purchase', 'memo_sale', 'memo_clearance', 'memo_shipping', 'memo_bl',
        // Phase 3 서류 자동기입 (2026-05-24) — NICE 원본 보관 + 말소일 + 기통수
        'nice_raw', 'deregistration_date', 'nice_spec_cylinders',
        'nice_spec_control_no', 'nice_spec_form_name', 'nice_spec_max_power', 'nice_inspection_start', 'nice_inspection_end',   // 2026-10-02 편집 가능 NICE 칸
    ];

    protected $casts = [
        'is_deregistered' => 'boolean',
        'is_export_cleared' => 'boolean',
        'forwarding_email_sent' => 'boolean',
        'dhl_request' => 'boolean',
        'is_dealer_purchase' => 'boolean',
        'buyer_undecided' => 'boolean',
        'is_deposit_purchase' => 'boolean',
        'is_unsecured_down' => 'boolean',
        'has_mortgage' => 'boolean',
        'deposit_purchase_at' => 'datetime',
        'is_override_active' => 'boolean',
        'progress_status_rule_version' => 'integer',
        'shipping_sent_date_cache' => 'date',
        'shipping_fee_total_cache' => 'integer',
        'ems_fee_total_cache' => 'integer',
        'dhl_fee_total_cache' => 'integer',
        'nice_reg_first_date' => 'date',
        'nice_reg_date' => 'date',
        'nice_inspection_start' => 'date',
        'nice_inspection_end' => 'date',
        'deregistration_date' => 'date',
        'imported_at' => 'datetime',   // 엑셀 적재로 들어온 차(vehicles:import 신규 생성 때 · 소급 = vehicles:mark-imported) — 관제 「끊긴 참조」 제외 기준
        'nice_raw' => 'array',
        'purchase_date' => 'date',
        'warehouse_out_date' => 'date',
        'sale_date' => 'date',
        'shipping_date' => 'date',
        'eta_date' => 'date',
        'bl_issue_date' => 'date',
        'document_deadline_date' => 'date',
        'nice_reg_owner_rrn_encrypted_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'cancel_shortfall_krw' => 'integer',
        'cancel_loss_settled_at' => 'datetime',
        // 큐 20-A — 매입처 계좌번호 자동 암호화 (Laravel Crypt — AES-256-CBC)
        'purchase_seller_account' => 'encrypted',
        'purchase_fee_account' => 'encrypted',
        // 2026-11 ② — 송금인 여권/ID 번호. 🚨 암호문이라 LIKE 검색 불가 — 검색은 remitter_name 만.
        'remitter_id' => 'encrypted',
    ];

    /**
     * 신규 매입 차량 기본 기타비용 (회의확장씬 #9, 2026-05-22 — 사용자 명세).
     * 운영자가 수정/0 가능, 2차 정산에서 실측치로 정정. UI 신규등록(openCreate)과
     * 연동 B 수신(PurchaseSyncController) **양쪽이 이 단일 출처를 참조** — drift 방지.
     *
     * 🔀 **2026-09-02 (jin) — 면허비 11,000 · 탁송비 30,000 을 0 으로 내렸다.** 말소비만 남는다.
     *    둘 다 업체 월명세서로 실측 기입되는 항목이라(면허=선적요청 2차비용 탭 · 탁송=명세서 기입)
     *    추정치를 미리 깔아둘 이유가 없다. 대상 = heyman·ssancar(이 상수). karaba 는 자기 세트라 무관.
     *    ⚠️ 그동안 이 추정치가 **미기입 구간의 마진을 눌러주는 역할**을 했다 — 이제 명세서를 올리기
     *    전에 1차 정산을 확정하면 총마진이 그만큼 크게 잡힌다(2차 정산 이월로 정정된다).
     */
    public const DEFAULT_PURCHASE_COSTS = [
        'cost_deregistration' => 24000,
        'cost_license' => 0,
        'cost_towing' => 0,
    ];

    /**
     * 2026-09-02 이전 면허비 기본값. 「면허비 미기입」 판정(선적요청 2차 비용 탭)이
     * **전환 전에 등록된 차량**(11,000 그대로인 미기입 건)을 놓치지 않도록 남긴다.
     * 🚫 지우지 말 것 — 지우면 그 차량들의 미기입 뱃지가 조용히 꺼진다(SKILLS §8 #38 의 그 형태).
     */
    public const LEGACY_DEFAULT_LICENSE_FEE = 11000;

    /**
     * karaba 전용 매입 기본비용 — 고정비 3종 (jin 2026-08-26).
     *   말소비 17,300 / 점검비 80,000 / 주차료 50,000. 면허비·탁송비는 0(엑셀 명세서로 나중 기입).
     *   ⚠️ 점검비는 **cost_extra1** 이다 — karaba 는 그 칸을 「점검비」로 부른다(costLabel).
     *      cost_inspection 은 2026-08-26 이관으로 비워졌다(KarabaCostRemap).
     * heyman/ssancar 는 위 공통 기본값 유지.
     */
    public const DEFAULT_PURCHASE_COSTS_KARABA = [
        'cost_deregistration' => 17300,
        'cost_license' => 0,
        'cost_towing' => 0,
        'cost_extra1' => 80000,
        'cost_parking' => 50000,
    ];

    /** 회사 프로파일별 매입 기본비용 단일 출처 — karaba면 karaba 세트, 그 외 공통 세트. */
    public static function defaultPurchaseCosts(): array
    {
        return Setting::isKaraba() ? self::DEFAULT_PURCHASE_COSTS_KARABA : self::DEFAULT_PURCHASE_COSTS;
    }

    /**
     * 회사 프로파일별 비용 라벨 오버라이드 (jin 2026-08-26) — karaba 는 기타비1/2 를 점검비/기타비로 부른다.
     *   값 = lang 키 접미. 라벨 문자열을 여기 박지 않는다(EN 이 안 따라온다).
     */
    public const COST_LABEL_KEYS_KARABA = [
        'cost_extra1' => 'cost_extra1_karaba',
        'cost_extra2' => 'cost_extra2_karaba',
    ];

    /**
     * 비용 컬럼 → 화면 라벨 **단일 출처**.
     * 🚫 화면에서 `__('vehicle.field.cost_*')` 를 직접 부르지 말 것 — 한 곳만 고치면
     *    매입탭·정산 비용표·감사로그에서 같은 칸이 다른 이름으로 뜬다(SKILLS §8 #45).
     */
    public static function costLabel(string $column): string
    {
        $key = Setting::isKaraba()
            ? (self::COST_LABEL_KEYS_KARABA[$column] ?? $column)
            : $column;

        return __('vehicle.field.'.$key);
    }

    /**
     * 화면에 표시하는 비용 10칸 — 3사 공통 (jin 2026-08-26).
     * karaba 전용 12칸 레이아웃(2026-07-22 Phase 2)은 폐기되고 주차료가 공통 칸으로 들어왔다.
     * 라벨은 costLabel() 이 회사별로 고른다 — karaba 는 기타비1=점검비 / 기타비2=기타비.
     */
    public const DISPLAY_COST_FIELDS = [
        'cost_deregistration', 'cost_license', 'cost_towing', 'cost_carry',
        'cost_shoring', 'cost_insurance', 'cost_transfer', 'cost_parking',
        'cost_extra1', 'cost_extra2',
    ];

    /** cost_total 을 구성하지만 입력칸이 없는 레거시 컬럼 — 값이 남아 있으면 화면에 드러내야 한다. */
    public const LEGACY_COST_FIELDS = [
        'cost_inspection', 'cost_performance', 'cost_repair', 'cost_advertising',
    ];

    /**
     * 비용 분해 [컬럼 => 금액] — **합이 반드시 cost_total 과 같다**(닫힘, SKILLS §8 #64).
     *
     * 표준 9칸은 0이어도 항상 넣고, 입력칸 없는 레거시 4칸은 **0이 아닐 때만** 넣는다.
     * 그래야 「표의 합계는 맞는데 줄을 더하면 안 맞는」 화면이 안 생기고, 입력칸이 사라진 뒤에도
     * 남은 금액이 사람 눈에 보인다(입력칸만 없애고 cost_total 에는 계속 더해지던 함정).
     */
    public function costBreakdown(): array
    {
        $rows = [];
        foreach (self::DISPLAY_COST_FIELDS as $col) {
            $rows[$col] = (int) ($this->{$col} ?? 0);
        }
        foreach (self::LEGACY_COST_FIELDS as $col) {
            $amt = (int) ($this->{$col} ?? 0);
            if ($amt !== 0) {
                $rows[$col] = $amt;
            }
        }

        return $rows;
    }

    /**
     * karaba 매입탭 2단 캐스케이드 (Phase 1, 2026-07-22, jin 확정 — 매입탭.png).
     *   1단 매입등록(purchase_registration_type) → 2단 증빙유형(purchase_evidence_subtype) 자동 필터.
     *   매매상은 별도 체크박스(is_dealer_purchase)로 분리 — 캐스케이드와 독립, 잔금 10일 알림 트리거.
     *   ⚠️ 맵은 정본 그대로 — 임의 변경 금지. 구매대행·선적대행은 2단 없음.
     */
    public const KARABA_REGISTRATION_TYPES = ['일반매입', '의제매입', '혼합매입', '리스/캐피탈', '구매대행', '선적대행'];

    public const KARABA_EVIDENCE_CASCADE = [
        '일반매입' => ['세금계산서', '대체서류', '영세율 및 기타'],
        '의제매입' => ['개인', '개인사업자(비사업용 차량확인서)', '간이과세자'],
        '혼합매입' => ['의제매입+세금계산서', '의제매입+대체서류', '세금계산서+대체서류'],
        '리스/캐피탈' => ['세금계산서+의제매입', '승계서+의제매입', '불공제'],
        '구매대행' => [],
        '선적대행' => [],
    ];

    // ── RRN 암호화 (개인정보보호법 §29) ─────────────────────────────
    // 표식 컬럼 nice_reg_owner_rrn_encrypted_at 기반 점진 전환:
    // - NULL: 평문 row (마이그레이션 전 또는 신규 마이그레이션 도중 부분 상태)
    // - NOT NULL: 암호화 row (Laravel Crypt — AES-256-CBC + base64 + MAC)
    // accessor는 표식에 따라 분기, mutator는 자동 암호화.
    public function getNiceRegOwnerRrnAttribute(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if (($this->attributes['nice_reg_owner_rrn_encrypted_at'] ?? null) === null) {
            return $value;
        }
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable $e) {
            // APP_KEY 변경·데이터 손상 시 — 화면에는 빈 값으로 표시
            return null;
        }
    }

    public function setNiceRegOwnerRrnAttribute(?string $value): void
    {
        // 빈 값 정규화
        $value = ($value === null || $value === '') ? null : $value;

        // 큐 11-4: 동일 평문 재할당 시 재암호화 skip.
        // - 매 save마다 random IV로 ciphertext가 달라져 wasChanged()가 false-positive
        // - audit_logs에서 RRN 변경을 정확히 감지하려면 무변동 케이스를 거른다
        $current = $this->getAttribute('nice_reg_owner_rrn');
        if ($value === $current) {
            return;
        }

        if ($value === null) {
            $this->attributes['nice_reg_owner_rrn'] = null;
            $this->attributes['nice_reg_owner_rrn_encrypted_at'] = null;

            return;
        }
        $this->attributes['nice_reg_owner_rrn'] = Crypt::encryptString($value);
        $this->attributes['nice_reg_owner_rrn_encrypted_at'] = now();
    }

    // 2026-07-09 — 옛 G2 guardSameBuyerOverlap 제거(ERP 죽은 락). 미수 바이어 신규거래 차단은
    //   UI save() 의 미수 매입 게이트(②, Buyer::computeReceivableGauge 미수율>50%)가 단일 담당.
    //   ApprovalRequest::TYPE_INTER_BUYER_OVERLAP 상수·실행핸들러는 과거기록 보존 위해 존치(신규 생성 없음).

    /**
     * G1 — B/L 100% 발급 게이트 (2026-05-26 외부리뷰 감사 회의 §사용자결정 1).
     *
     * 룰: `bl_document` 신규 첨부 시 `unpaid_ratio > 0`(미완납)이면 차단.
     * 잔금 100% 완납 후 B/L 발행 가능. (통관·선적 진입 C5는 50% 유지 — 별개 게이트.)
     *
     * ⚠️ 2026-05-14 도입 시엔 50% 게이트였으나, 사용자 워크플로우 실제 의도
     *    ("통관·선적은 50%, B/L(화물 인도권)은 100%")에 맞춰 100%로 상향.
     *
     * 분기:
     *   ① grandfather — 기존에 bl_document 있던 차량은 모든 변경 통과 (수정·교체·삭제 포함)
     *      (사용자 결정 2026-05-18: 이미 운영중 차량은 우회)
     *   ② 판매가 미입력(unpaid_ratio = null ⟺ sale_total_amount ≤ 0) → 별도 메시지로 차단
     *      (unpaid_ratio는 통화 비의존 — sale_total_amount에 환율 안 곱함. 환율 누락과 무관.)
     *   ③ `unpaid_export_override` (stage='bl') 승인 있으면 우회 — 관리/관리자 승인
     *      ⚠ 선적 진입 우회('shipping', C5 50%)와 **별개** — B/L 발행은 'bl' 우회만 통과(2026-06-23 jin).
     *      (큐 2.6 인프라 재사용. 승인 권한 = User::canApproveUnpaidExport)
     *
     * 호출 위치: saving 훅 (시드·artisan auth 없으면 우회).
     */
    public function guardBlFiftyPercentRuleOnSaving(): void
    {
        if (! auth()->check()) {
            return;   // 시드/artisan
        }
        if (! Setting::lockEnabled('bl_issue')) {
            return;   // 🔒 락 관제 — B/L 발행 락 OFF (super 토글). grandfather·우회는 락 ON일 때만 평가.
        }
        if (! $this->isDirty('bl_document')) {
            return;   // bl_document 변경 없음
        }

        $original = $this->getOriginal('bl_document');
        $current = $this->bl_document;

        // grandfather: 기존에 bl_document가 있었으면 통과 (수정·교체·삭제 모두)
        if (! empty($original)) {
            return;
        }

        // null → null 또는 새로 빈 값 — 검사 대상 외
        if (empty($current)) {
            return;
        }

        // 신규 첨부 (null → not null) — G1 평가. 판정은 blRatioBlocker() 단일 출처.
        $blocker = $this->blRatioBlocker();
        if ($blocker === null) {
            return;
        }

        if ($blocker === self::BL_BLOCK_HOLD_UNPAID) {
            $names = $this->holdUnpaidItems()->map(fn (Vehicle $i) => $i->item_name ?: $i->vehicle_number)->implode(', ');
            throw ValidationException::withMessages([
                'bl_document' => "B/L 발행 차단 — 이 차에 묶인(홀딩) 품목의 미수가 남아 있습니다: {$names}. 품목 대금을 다 받거나 묶음을 푼 뒤 발행할 수 있습니다. 또는 관리/관리자 미입금 우회 승인('B/L 발행' 단계) 필요.",
            ]);
        }

        if ($blocker === self::BL_BLOCK_NO_SALE_PRICE) {
            // 판매가 미입력 (sale_total_amount ≤ 0) — 미수율 평가 불가
            throw ValidationException::withMessages([
                'bl_document' => 'B/L 발행 전 판매가 입력이 필요합니다 — 판매 탭. (판매가 미입력으로 미수율 평가 불가.)',
            ]);
        }

        $percent = number_format($this->unpaid_ratio * 100, 1);
        throw ValidationException::withMessages([
            'bl_document' => "B/L 발행 차단 — 미수율 {$percent}% (잔금 100% 미완납). 완납 후 발행 가능. 또는 관리/관리자 미입금 우회 승인('B/L 발행' 단계) 필요.",
        ]);
    }

    public const BL_BLOCK_NO_SALE_PRICE = 'bl_no_sale_price';

    public const BL_BLOCK_UNPAID = 'bl_unpaid';

    public const BL_BLOCK_HOLD_UNPAID = 'bl_hold_unpaid';

    public const BL_BLOCK_NO_LOADING_LOCATION = 'bl_no_loading_location';

    /**
     * G1 미수율 판정만 — 저장 훅과 일괄 업로드 미리보기가 **같은 함수**를 쓴다(사본 금지 SKILLS §8 #45).
     * 통과면 null, 막히면 사유 상수.
     */
    public function blRatioBlocker(): ?string
    {
        // 🧩 홀딩 — 묶인 품목의 미수가 남아 있으면 B/L 을 붙일 수 없다. 락 관제 토글보다 먼저 본다(아래 blHoldBlocker 주석).
        if ($hold = $this->blHoldBlocker()) {
            return $hold;
        }
        if (! Setting::lockEnabled('bl_issue')) {
            return null;   // 🔒 락 관제 — B/L 발행 락 OFF (super 토글)
        }

        $ratio = $this->unpaid_ratio;
        if ($ratio === null) {
            return self::BL_BLOCK_NO_SALE_PRICE;
        }
        if ($ratio <= Setting::lockThreshold('bl_issue')) {
            return null;   // 필요 입금률 충족(기본 100%=완납)
        }

        // 미입금 우회 승인 ('bl' 단계). ⚠ 'shipping'(선적 진입) 우회로는 안 뚫린다(2026-06-23 jin).
        return $this->hasUnpaidOverride('bl') ? null : self::BL_BLOCK_UNPAID;
    }

    /** 🧩 이 차에 묶인(홀딩) 품목들 — 품목의 `hold_vehicle_id` 가 이 차를 가리킨다(차 1대 : 품목 여러 개). */
    public function heldItems(): HasMany
    {
        return $this->hasMany(self::class, 'hold_vehicle_id');
    }

    /** 🧩 이 품목이 묶인 차량. */
    public function holdVehicle(): BelongsTo
    {
        return $this->belongsTo(self::class, 'hold_vehicle_id');
    }

    /** 묶인 품목 가운데 판매 미수가 남은 것(미수는 accessor 로 — SQL 로 다시 세지 않는다). */
    public function holdUnpaidItems(): Collection
    {
        if (! $this->exists || $this->isItem()) {
            return collect();
        }

        return $this->heldItems()->get()->filter(fn (Vehicle $i) => $i->sale_unpaid_amount > 0)->values()->toBase();
    }

    /**
     * 🧩 홀딩 B/L 차단 (jin 2026-12-03 «부품 미수 받기 전까지는 B/L 을 풀면 안 된다»).
     *
     * 차에 묶인 품목의 미수가 하나라도 남아 있으면 그 차의 B/L 을 붙일 수 없다. 여는 길 = 품목 완납 · 묶음 풀기 · `bl` 우회 승인.
     * ⚠️ **B/L 발행 락 토글(`bl_issue`)과 무관하게 건다** — 홀딩은 실무자가 그 차에 직접 건 묶음이라, 회사가 미수율 락을 꺼 놨어도 지킨다.
     * 막는 것은 B/L 파일 붙이기(와 선적요청 묶음의 B/L 번호 기입)뿐 — 반입지 · 선적일 · 수출신고서는 안 막는다.
     * 품목은 바이어 미수율 락 · 수출 진입 게이트에는 관여하지 않는다(이 한 곳만 예외).
     */
    public function blHoldBlocker(): ?string
    {
        if ($this->holdUnpaidItems()->isEmpty()) {
            return null;
        }

        return $this->hasUnpaidOverride('bl') ? null : self::BL_BLOCK_HOLD_UNPAID;
    }

    /**
     * B/L 문서를 **지금 새로 붙일 수 있나** — 붙일 수 있으면 null, 아니면 사유 상수.
     *
     * 일괄 업로드가 「막힐 행」을 **미리 회색으로** 보여주고, 실행이 같은 판정으로 건너뛴다
     * (SKILLS §8 #67 — 미리보기와 실행이 갈리면 목록엔 되는데 저장이 안 되는 행이 남는다).
     * 저장 훅(guardBlFiftyPercentRuleOnSaving · H3 반입지)은 그대로 자기 예외를 던진다 — 여기는 예고편이다.
     */
    public function blUploadBlocker(): ?string
    {
        if (filled($this->bl_document)) {
            return null;   // grandfather — 기존에 있던 차는 교체·삭제 자유(저장 훅과 동일)
        }
        if (blank($this->bl_loading_location)) {
            return self::BL_BLOCK_NO_LOADING_LOCATION;   // H3 — 반입지 선행
        }

        return $this->blRatioBlocker();
    }

    /**
     * 큐 21 — Ledger 영향 컬럼 잠금 가드.
     *
     * 회의록 2026-05-18 vehicle-ledger-field-lock — 사용자 최종 결정 반영:
     *   ① 트리거 = confirmed FinalPayment OR PurchaseBalancePayment 1건 이상
     *   ② 잠금 컬럼 = LEDGER_LOCK_FIELDS (Tier 1·2 통합 21컬럼)
     *   ③ 잠금 해제 권한 = super/admin + role '관리'(본인 팀, User::canUnlockLedger) — 2026-06-22 jin override
     *   ④ 사유 10자 이상 + 저장 1회 완료 즉시 재잠금 (cache token pull 패턴)
     *
     * 신규 차량 등록(exists=false)은 자유 — 잔금 자체가 없음.
     * 시드·artisan(auth 없음)은 우회 — 도메인 시뮬레이션.
     * VehicleLedgerUnlockService::unlock 으로 발급된 cache token이 있으면
     * 1회 소비 후 통과 + AuditLog 자동 기록 (saving 훅 통합 — updated 훅의 recordChange와 중복 회피).
     */
    public function guardLedgerLockOnSaving(): void
    {
        if (! $this->exists) {
            return;   // 신규 차량 — 자유 입력
        }
        if (! auth()->check()) {
            return;   // 시드/artisan
        }

        // isDirty()는 Eloquent strcmp 기반이라 numeric 컬럼에서 false-positive 발생.
        // 예: DB int 1000000 vs 폼 float 1000000.0 → strcmp("1000000","1000000.0") ≠ 0 → dirty=true.
        // 실제 값 차이만 잡기 위해 정밀 비교 적용 (사용자 검증 2026-05-18 발견).
        //
        // 또한 운영 흐름상 "빈 값(0/null) → 첫 입력"은 retroactive 변경이 아니라 최초 set이므로 통과.
        // 예: 매입 잔금 confirm 후 영업이 판매가·바이어 처음 입력하는 정상 흐름 보호.
        // 일단 값이 set된 이후의 변경은 차단 (회의 의도 = retroactive 보호).
        //
        // ⚠️ DB 컬럼이 decimal(15,2)이면 "0.00" string으로 오므로 strict === 비교로는 0 인정 안 됨.
        // numeric 절대값 비교로 강화 (사용자 검증 2026-05-18 재발견).
        $isEmpty = fn ($v) => $v === null || $v === ''
            || (is_numeric($v) && abs((float) $v) < 0.0001);

        $dirtyLocked = [];
        foreach (self::LEDGER_LOCK_FIELDS as $field) {
            if (! $this->isDirty($field)) {
                continue;
            }
            $original = $this->getOriginal($field);
            $current = $this->getAttribute($field);

            // 빈 값 ↔ 빈 값 (PHP 형변환 차이 흡수)
            if ($isEmpty($original) && $isEmpty($current)) {
                continue;
            }

            // 빈 값 → 신규 입력 (최초 set — 운영 정상 흐름 보호)
            if ($isEmpty($original)) {
                continue;
            }

            // numeric은 float 절대차 비교
            if (is_numeric($original) && is_numeric($current)) {
                if (abs((float) $original - (float) $current) < 0.0001) {
                    continue;
                }
            } elseif ((string) $original === (string) $current) {
                continue;
            }

            $dirtyLocked[] = $field;
        }
        if (empty($dirtyLocked)) {
            return;   // 잠금 컬럼 변경 없음
        }

        if (! $this->hasClosedSecondarySettlement()) {
            return;   // 2차 정산 마감(closed) 전 — 자유 수정 (정산이 차익으로 흡수, jin 2026-07-24)
        }

        // unlock 토큰 1회 소비 시도
        $token = $this->consumeLedgerUnlockToken();
        if ($token !== null) {
            // 통과 — AuditLog는 booted updated 훅의 recordChange가 처리.
            // unlock 자체 이벤트는 VehicleLedgerUnlockService에서 별도 기록(ledger_field_unlocked).
            return;
        }

        // 차단
        throw ValidationException::withMessages([
            $dirtyLocked[0] => '재무 확정 잔금이 있는 차량의 회계 영향 필드는 잠금 해제 후 수정 가능합니다. 시도된 필드: '.implode(', ', $dirtyLocked).'. admin/super가 [🔓 잠금 해제] 버튼으로 사유 입력 후 1회 변경할 수 있습니다.',
        ]);
    }

    /**
     * 큐 21 — confirmed 잔금 존재 여부.
     * finalPayments OR purchaseBalancePayments 중 confirmed_at IS NOT NULL 1건이라도 있으면 true.
     * 2026-07-24 정산 락 개편 이후: 차량 회계컬럼 락(guardLedgerLockOnSaving)의 트리거에서는 제외되고,
     *   차량 삭제 가드(파괴적 액션)·삭제 모달 판정에만 사용된다. 금액 수정 락은 hasClosedSecondarySettlement.
     */
    public function hasConfirmedPaymentLock(): bool
    {
        return $this->finalPayments()->whereNotNull('confirmed_at')->exists()
            || $this->purchaseBalancePayments()->whereNotNull('confirmed_at')->exists();
    }

    /**
     * 정산 락 개편 (jin 2026-07-24) — 차량 회계컬럼·잔금 소급 수정 락의 단일 트리거.
     * 2차 정산이 secondary_status='closed'(이월·환차 확정·동결)된 차량만 잠근다.
     *   근거: 마진은 computed라 마감(closed) 전 앞단 수정은 carryover_out 으로 자동 흡수됨.
     *   closed 시점이 이월 확정·동결 지점이라 흡수할 다음 단계가 없어 여기가 최종 락 경계.
     *   confirmed 잔금만 있고 정산이 없거나 아직 안 닫힌 차량은 자유 수정(정산이 차익으로 걸러냄).
     */
    public function hasClosedSecondarySettlement(): bool
    {
        return $this->settlements()->where('secondary_status', 'closed')->exists();
    }

    /**
     * 🚪 **신규 잔금을 넣을 수 있나** — 게이트 예외가 회계 잠금을 「유예」하는 지점 (jin 2026-09-12).
     * 정본 = `docs/design/settlement-gate-exception.md` §2-2.
     *
     * ```
     * 잠금 = 2차 마감된 정산이 있다  AND  차량 미수 ≤ 0        ← 2026-10-06 (jin) 미수 있어도 마감 가능해지며 확대
     * (구 2026-09-12: … AND NOT ( 그 마감 정산이 **전부** 예외다  AND  차량 미수 > 0 ))
     * ```
     *
     * 🔑 **유예지 해제가 아니다.** 열리는 것은 **B-① 신규 잔금 추가**(+재무확정·채권관리 입금)뿐이고
     *    차량 회계 26칸(A)·기존 잔금 수정(B-②)·삭제(B-③)는 `hasClosedSecondarySettlement()` 를
     *    그대로 본다. 과거 기록은 못 건드리고 **새로 받은 돈만** 추가한다 — 사후에 판매가·환율이
     *    바뀌면 그 변경이 마감 정산에 반영되지 않아(record-only) 차량과 스냅샷이 갈린다.
     *
     * 🔁 **재잠금은 자동이다** — 별도 상태값이 없고 매번 계산하므로, 잔금이 들어와 미수가 0 이 되거나
     *    예외를 해제하는 순간 다음 저장부터 바로 잠긴다(어긋날 여지 없음 — §8 #80).
     *
     * ⚠️ 마감 정산이 여럿이고 **하나라도 예외가 아니면 잠근다**(안전한 쪽). 담당자 승계·재생성으로
     *    한 차에 마감 정산이 둘 이상 생기는 일이 실재한다.
     */
    public function ledgerLockedForNewPayments(): bool
    {
        $closed = $this->settlements()
            ->where('secondary_status', 'closed')
            ->get(['id', 'gate_override_at']);

        if ($closed->isEmpty()) {
            return false;
        }

        /*
         * 🔓 **회계 재조정 중이면 신규 잔금도 함께 연다** (jin 2026-09-17).
         *
         * 운임비처럼 **마감 뒤에 확정되는 매출**을 재조정으로 기입하면 그만큼 **미수가 새로 생긴다**.
         * 그 돈을 받아 기록할 길이 없으면 재조정이 반쪽이 된다 — 아래 게이트 예외(2026-09-12)를
         * 만든 것과 **같은 이유**다. jin 2026-09-17: *「운임비를 기록해야 하고 미수로 남고,
         * 추후에 받아야 해. 이거까지 진행이 되어야 해.」*
         *
         * 토큰은 발급에 **권한 + 사유 10자**가 필요하고 **5분 TTL** 이라 열리는 창이 좁다.
         * ⚠️ **여기서 소비하지 않는다** — 소비는 `guardLedgerLockOnSaving()` 한 곳이다. 여기서 당기면
         *    「운임비 + 잔금」을 한 번에 저장할 때 차량 칸 쪽이 토큰을 못 찾아 그 저장이 통째로 막힌다.
         */
        if ($this->id && Cache::has(self::ledgerUnlockCacheKey($this->id))) {
            return false;
        }

        /*
         * 🔀 **2026-10-06 (jin) — 미수가 남은 마감 차량은 예외 여부와 무관하게 신규 잔금이 열린다.**
         * 2차 마감이 「미수 있어도」 가능해졌다(완납 게이트 제거). 마감 뒤 들어오는 돈을 기록할 길이 없으면
         * 그 미수는 영영 못 지우는 숫자가 된다 — jin: *「미수금액만 보여주고, 그건 받아야 하는 금액으로 남기기만 하면 돼」*.
         * 구: 예외(`gate_override_at`) 마감만 유예. 신: 마감 + 미수 > 0 이면 유예. 0 이 되면 즉시 재잠금(종전과 같다).
         * 그 돈의 환차는 담당자 정산에 반영되지 않는다(마감 = 1회 확정, record-only — 종전 규칙 그대로).
         */
        return (int) ($this->sale_unpaid_amount ?? 0) <= 0;
    }

    /**
     * 삭제 시 사유 모달 + AuditLog 필요 대상 — 회계 연관 차량 (2026-07-08 jin).
     * 확정 잔금(회계잠금) 또는 정산 이력이 있으면 "그냥 삭제" 대신 사유 입력·기록을 강제.
     * (권한 자체는 Vehicle::deleting 가드가 별도 판정 — confirmed 잔금은 admin/super 전용.)
     */
    public function requiresDeleteReason(): bool
    {
        return $this->hasConfirmedPaymentLock() || $this->settlements()->exists();
    }

    /**
     * 큐 21 — Ledger unlock 토큰 1회 소비 (저장 1회 후 즉시 재잠금).
     * VehicleLedgerUnlockService::unlock 으로 발급된 cache key를 pull (읽기 + 즉시 삭제).
     * 동일 차량을 추가 수정하려면 다시 잠금 해제 필요.
     */
    public function consumeLedgerUnlockToken(): ?array
    {
        if (! $this->id) {
            return null;
        }
        // 🔓 차량 패널의 「재조정 저장」 중이면 여기서 당기지 않는다 (jin 2026-11-20) — 그 저장이 끝날 때 패널이 한 번 지운다.
        //    당기면 같은 저장 안의 뒤쪽 판정(발송 금액·지급 줄·새 입금)이 토큰을 못 찾는다.
        if (self::$readjustSaveVehicleId === $this->id) {
            return Cache::get(self::ledgerUnlockCacheKey($this->id));
        }

        return Cache::pull(self::ledgerUnlockCacheKey($this->id));
    }

    /**
     * 🔓 **지금 재조정 저장 중인 차량 id** (jin 2026-11-20 «2차 마감 뒤 돈은 회계 재조정으로만»).
     * 차량 패널 save() 가 「이 저장은 회계 재조정 토큰을 쓴 저장」이라고 시작할 때 한 번 정하고, 끝나면 토큰을 지운다.
     *   ① 한 번의 저장 안에서 차량 칸·지급 줄·발송 금액이 **같은 토큰**을 본다(먼저 쓴 쪽이 당겨 가 뒤쪽이 조용히 막히지 않게)
     *   ② 빈 칸 첫 입력처럼 모델 가드가 토큰을 안 쓰는 저장에서도 **저장 한 번으로 토큰이 끝난다**(5분간 남지 않게).
     * 요청 단위 값 — 테스트는 Tests\TestCase::setUp 이 비운다.
     */
    public static ?int $readjustSaveVehicleId = null;

    /**
     * 큐 21 — Cache key 단일 출처. Service / Component / Model 모두 동일 키 사용.
     */
    public static function ledgerUnlockCacheKey(int $vehicleId): string
    {
        return "vehicle_ledger_unlock:{$vehicleId}";
    }

    /**
     * 큐 11-4 G7 — 감사 로그 추적 컬럼 (Vehicle 기준).
     * settlement_status / paid_at는 Settlement 모델에서 별도 추적.
     *
     * 큐 21 — 회계 영향 컬럼(LEDGER_LOCK_FIELDS) 변경 추적 확장.
     * 잠금 해제 후 변경은 반드시 AuditLog 기록 — Specialist F 권고.
     */
    /**
     * 차량 서류 업로드 공통 검증 (2026-09-04) — 단건 4칸과 **일괄 업로드**가 같은 규칙을 쓴다.
     * 종전엔 같은 문자열이 `vehicles/index` 검증에 4벌 복사돼 있었다(SKILLS §8 #45).
     */
    public const DOCUMENT_MIMES = 'jpeg,jpg,png,gif,webp,bmp,pdf,xlsx,xls,csv,docx,doc,hwp,hwpx,pptx,ppt,txt,zip';

    /**
     * 100MB (jin 2026-11-17 — 구 10MB 에 B/L PDF 가 막혔다. «100MB 넘으면 줄여서 올리라고 하는 게 맞다»).
     * 넘으면 「압축하거나 나눠서」 안내(lang validation.custom). 서버 nginx·PHP 상한은 110M.
     */
    public const DOCUMENT_MAX_KB = 102400;

    /**
     * 거래 유형 뱃지 (B2B 파트너스 1차, jin 2026-11-01) — 차량(거래) 단위. 바이어 지정만으로 자동 표시 ❌.
     * DP = Delay Payment(지연 결제) · FD = First Deal(선수금 거래). 표시·필터·검증이 전부 이 상수를 본다(§8 #45).
     * 🚫 컬럼은 string(2) — enum 으로 바꾸지 말 것(§8 #36). 🚫 포털/board 응답에 싣지 말 것(요청서 05).
     */
    public const DEAL_TYPES = [
        'DP' => ['label' => 'DP', 'title' => 'Delay Payment (지연 결제)', 'class' => 'bg-purple-100 text-purple-700'],
        'FD' => ['label' => 'FD', 'title' => 'First Deal (선수금 거래)', 'class' => 'bg-blue-100 text-blue-700'],
    ];

    /** 필터: 'DP' | 'FD' | 'none'(뱃지 없음). 그 외 값은 무시(순수 확대 안전). */
    public function scopeDealType($q, string $val)
    {
        if ($val === 'none') {
            return $q->whereNull('deal_type');
        }

        return array_key_exists($val, self::DEAL_TYPES) ? $q->where('deal_type', $val) : $q;
    }

    public const AUDITED_COLUMNS = [
        // 기존
        'sale_price',
        'progress_status_cache',
        'nice_reg_owner_rrn',                  // 마스킹 — value 미저장
        // 큐 22-A-3 — 4컬럼(deposit_down_payment / interim_payment / advance_payment1 / advance_payment2) DROP.
        // 변경 추적은 이제 final_payments rows 단위 (FinalPayment 모델 events).
        // 큐 22-C-E (2026-05-20) — down_payment / selling_fee_payment DROP.
        // 추적은 purchase_balance_payments rows 단위 (PBP 모델 events).
        'savings_used',
        // 큐 21 — 회계 영향 컬럼 (LEDGER_LOCK_FIELDS와 동일)
        'purchase_price', 'selling_fee', 'tax_dc', 'commission',
        'transport_fee', 'auto_loading', 'sale_other_costs', 'exchange_rate',
        'export_declaration_amount',
        'cost_deregistration', 'cost_license', 'cost_towing', 'cost_carry',
        'cost_shoring', 'cost_insurance', 'cost_transfer', 'cost_extra1', 'cost_extra2',
        'cost_inspection', 'cost_performance', 'cost_repair', 'cost_advertising', 'purchase_vat_amount',
        'buyer_id', 'salesman_id',
        // 2026-10-13 (jin) — 판매일·통화. 59오5691 「판매가 누가 넣었나」를 물었을 때 ERP 로그만으로 답이 안 됐다
        //   (판매가는 있었지만 판매일·통화 변경은 기록이 없고, board 연동 생성분은 값이 아예 안 남았다).
        'sale_date', 'currency',
        // 2026-08-09 (jin) — 바이어 미정 매입(투기). 미수 통제를 우회하는 명시적 예외라 누가 켰는지 추적한다.
        'buyer_undecided',
        // 2026-05-19 풀회의 P0-3 — 말소 처리 actor 책임 추적 (4 role 누구나 처리 시 감사 필수).
        'is_deregistered', 'deregistration_document',
        // 2026-09-04 (jin) — 서류 3종. 말소증만 감사 대상이었는데, 일괄 업로드로 수십 대를 한 번에
        //   바꾸는 입구가 생기면서 추적이 없으면 안 된다(07-28 에 shipping_date·eta_date 를 등재한 것과 같은 이유).
        //   특히 bl_document 는 올리는 순간 거래완료 → 출고일 자동생성까지 연쇄한다.
        'export_declaration_document', 'checkbill_document', 'bl_document',
        // 2026-11 ④ (jin 10-28) — 국내 딜러 알림톡 번호. board 가 OCR 동봉으로 **쓰기 시작하는 첫 칸**이라
        //   누가 넣었는지(board 동봉 vs 사람) 남겨야 한다. 평문 — 딜러 전화는 화면·알림톡 로그에 이미 평문.
        'deregistration_notice_phone',
        // 2026-11 ② (jin 10-28) — 송금인 Name·ID. board 전용 엔드포인트가 **덮어쓰는** 칸이라 누가 언제 바꿨는지 남긴다(ID 는 MASKED).
        'remitter_name', 'remitter_id',
        // 2026-11-12 탁송 배차(board 기획 §11) — 보관위치 비고(보관위치 자체는 10-23 부터 아래에 있다). board 가 전용 엔드포인트로 **덮어쓰는** 칸이라 함께 남긴다.
        'stock_location_note',
        'deal_type',   // 2026-11-01 — DP/FD 지정·해제는 돈 표시 규칙이라 흔적을 남긴다
        // 2026-09-17 (jin) — B/L 번호. 차량관리 「번호 일괄 기입」으로 **수십 대를 한 번에** 바꾸는
        //   입구가 생겼다. 07-28 에 shipping_date·eta_date 를 같은 이유로 등재한 것과 같다
        //   (컨테이너번호·수출신고번호는 이미 대상이었다).
        'bl_number',
        // 큐 22-C-light (2026-05-20) Security 해소조건 — 매입처 계좌 4컬럼 변경 audit.
        // purchase_seller_account는 AuditLog::MASKED_COLUMNS 통해 마스킹 저장.
        'purchase_seller_bank', 'purchase_seller_account', 'purchase_seller_holder', 'purchase_bank_memo',
        // 2026-07-03 — 매도비 계좌 3컬럼 변경 audit (purchase_fee_account 는 MASKED_COLUMNS 마스킹).
        'purchase_fee_bank', 'purchase_fee_account', 'purchase_fee_holder',
        // 2026-08-11 (jin) — 탭별 메모 5칸. 돈·통관·선적 얘기가 적히는 자리라 누가 언제 바꿨는지 남긴다
        //   (`purchase_bank_memo` 가 이미 감사 대상인 것과 같은 이유). 공통 `memo` 는 종전대로 비감사.
        ...self::TAB_MEMOS,
        // 2026-07-28 (jin) — 출고일. 찍는 순간 차량이 재고에서 빠지고(scopeInStock) 선적전/후 미수
        //   분류 pivot 도 바뀌는데 누가 언제 처리했는지 기록이 없었다. 되돌림(비우기)도 추적 대상.
        'warehouse_out_date',
        // 2026-07-28 (jin) — 선적일·ETA. 묶음 단위로 수백 대를 한 번에 바꾸는 일괄 지정이 생겨서,
        //   누가 언제 어느 값으로 돌렸는지 개별 추적이 필요해졌다. (일괄 출처는 bulk_shipping_date_applied 로 별도 기록.)
        //   2026-08-12 — 선박명도 같은 도구에 합류(jin). 잘못 덮으면 다른 배에 실린 차의 배 이름이
        //   수백 대 단위로 날아가는데, 그걸 되짚을 기록이 없었다.
        'shipping_date', 'eta_date', 'vessel_name',
        // 2026-09-01 (jin) — 컨테이너 번호. 선적이 밀리면 접두어(`6.08_G`)를 **한 배 통째로**
        //   다음 배로 옮기는 일괄 교체가 생겼다(ssancarerp 실측 한 접두어에 최대 383대).
        //   통관 SET 의 컨테이너 NO 칸이 이 값을 그대로 쓰므로 서류에도 바로 반영된다.
        'container_number',
        // 2026-09-08 (jin) — 수출신고번호. 선적요청 묶음 화면에 이어 차량관리 「선택 N대」에서도 일괄로
        //   찍는 입구가 생겼다. 세관에 신고한 번호가 수십 대 단위로 덮이는데 추적이 없으면 안 된다
        //   (07-28 에 shipping_date·eta_date 를 등재한 것과 같은 이유).
        'export_declaration_number',
        // 2026-07-30 (jin) — 보증금 매입 마커. 켜는 순간 바이어 입금 독촉 알림톡 타이머가 돌기 시작하고,
        //   끄면 독촉이 멈춘다. 누가 언제 켰는지 없으면 "왜 독촉이 오냐/안 오냐"를 못 따진다.
        'is_deposit_purchase',
        'is_unsecured_down',   // 돈의 출처 기록 — 누가 언제 표시했는지 추적 필요
        // 2026-08-21 (jin) — 저당 표시. 딜러에게 나가는 문장을 좌우하고 해제가 수동이라 추적한다.
        'has_mortgage',
        // 2026-08-12 (board 인계) — board 선적 계획이 원장에 쓰는 첫 두 컬럼.
        //   포워딩사는 채우는 순간 관리 할 일 큐(`forwarding_missing`)에서 그 차가 빠진다 —
        //   "영업이 잘못 골라도 관리가 눈치챌 기회가 사라진다" 는 우려의 유일한 대응이 이 기록이다.
        //   운임비(USD)는 회계 미포함 메모지만 서류·정산 대화에 쓰이므로 같이 남긴다.
        'forwarding_company_id', 'transport_fee_usd',
        'usd_exchange_rate',   // 2026-10-22 board 연동 메모 — 누가 바꿨는지 남긴다
        // 🔀 2026-10-23 (jin «로그에 남지 않는 항목들을 살펴보자») — 사람이 고르는 칸 중 돈·진행·거래 상대에 닿는 것.
        //    🚨 주차료는 비용 10칸 중 **유일하게 빠져 있었다**(2026-08-26 공통 칸 편입 때 누락).
        //    제원·NICE 조회값·DHL 주소는 자동으로 채워지는 값이라 일부러 뺀다(기록만 늘어난다).
        'cost_parking', 'purchase_date', 'purchase_from', 'nice_reg_owner_name', 'cancel_status', 'vehicle_number',
        'consignee_id', 'export_buyer_id', 'export_consignee_id', 'bl_buyer_id', 'bl_consignee_id',
        'incoterms', 'bl_loading_location', 'is_export_cleared', 'bl_issue_date', 'port_of_loading', 'discharge_port_id', 'shipping_method',
        'deregistration_date', 'stock_location', 'memo',
        'hold_vehicle_id',   // 🧩 홀딩 묶기 · 풀기(품목 줄에 남는다 — 값 = 묶인 차량의 id). 풀기는 그 차의 B/L 차단을 여는 길이다
    ];

    /**
     * 큐 21 — Ledger 영향 잠금 컬럼.
     * 회의록 2026-05-18 — confirmed FinalPayment OR PurchaseBalancePayment 1건 이상 존재 시
     * 본 컬럼 변경은 admin/super 잠금 해제 후 1회만 가능 (저장 직후 자동 재잠금).
     *
     * Tier 1 (금액 직결) + Tier 2 (관계 식별 buyer_id·salesman_id) 통합 (사용자 결정 2026-05-18).
     */
    public const LEDGER_LOCK_FIELDS = [
        // Tier 1 — 금액 직결 19컬럼
        'purchase_price', 'selling_fee', 'sale_price', 'tax_dc', 'commission',
        'transport_fee', 'auto_loading', 'sale_other_costs', 'exchange_rate',
        'export_declaration_amount',
        'cost_deregistration', 'cost_license', 'cost_towing', 'cost_carry',
        'cost_shoring', 'cost_insurance', 'cost_transfer', 'cost_parking', 'cost_extra1', 'cost_extra2',
        'cost_inspection', 'cost_performance', 'cost_repair', 'cost_advertising', 'purchase_vat_amount',
        // Tier 2 — 관계 식별
        'buyer_id', 'salesman_id',
    ];

    /**
     * 회수이력 중 **미수 합산에서 빼야 하는** 방법들 (2026-07-28).
     * 둘 다 다른 컬럼으로 이미 미수에 반영되는 "미러" 기록이라, 회수이력 합에 또 넣으면 이중 차감된다.
     *   - deposit  → final_payments 로 미러 (ReceivableHistory::syncFinalPayment)
     *   - savings  → vehicles.savings_used 로 미러 (ReceivableHistory::syncSavingsUsed)
     * 미수 accessor 와 실입금KRW(환차 baseline) 양쪽이 이 상수를 공유한다 — 새 미러 방법이 생기면 여기만 추가.
     */
    /**
     * 미수 계산에서 **제외**하는 회수이력 방법 — 다른 기록의 미러라 또 빼면 이중 차감이다.
     *
     * · `deposit` = 확정 잔금(FinalPayment)의 미러
     * · `savings` = `vehicles.savings_used` 의 미러
     * · `misc_loss` = **과입금 정리의 기록**(2026-09-09). 🚨 여기 안 넣으면 정리 직후 미수가
     *   다시 음수로 돌아간다 — 잔금을 감액해 0 으로 만든 만큼을 이 행이 또 빼기 때문이다.
     */
    public const MIRRORED_RECEIVABLE_METHODS = ['deposit', 'savings', 'misc_loss', 'company_income'];   // company_income(2026-10-16) = 과입금 → 회사이익 기록, misc_loss 와 같은 이유로 제외

    /**
     * 판매탭發 savings_used 변경 시 회수이력 미러 행 생성을 건너뛰는 플래그 (2026-07-28).
     * 채권관리에서 적립금 행을 만들면 그 행이 savings_used 를 갱신하는데, 그때 H6 가 또 미러 행을
     * 만들면 이력이 2배가 된다 → ReceivableHistory 가 이 플래그를 try/finally 로 세운다.
     */
    public static bool $skipSavingsHistory = false;

    /**
     * 차량 편집 **탭별 메모** — `탭 key => 컬럼`. 화면·모델·감사가 전부 이 목록 하나를 쓴다 (jin 2026-08-11).
     *
     * 종전엔 메모가 `memo` 하나뿐이었는데 그 입력칸이 탭 컨테이너 **밖**에 있어 8개 탭 어디서든
     * 같은 박스가 보였다(공유 버그가 아니라 애초에 한 칸). 라벨엔 그 사정이 없어 "탭마다 따로 쓰는
     * 칸"으로 읽혔다 — jin 제보.
     *
     * ⚠️ **공통 `memo` 는 살려 둔다.** 운영 데이터가 들어 있고 "차량 전체에 대한 한마디" 자리는 여전히 쓴다.
     * 🧭 탭을 늘리려면 **여기 한 줄 + 마이그레이션 + 그 탭 blade 한 줄**. 화면이 이 목록을 돌므로
     *    라벨·저장·감사는 자동으로 따라온다(열거를 복제하지 말 것 — SKILLS §8 #45).
     */
    public const TAB_MEMOS = [
        'purchase' => 'memo_purchase',
        'sale' => 'memo_sale',
        'clearance' => 'memo_clearance',
        'shipping' => 'memo_shipping',
        'bl' => 'memo_bl',
    ];

    /**
     * 2차 정산 비용 일괄 기입 대상 컬럼 화이트리스트 (표시 비용 10개만).
     * 면허비 묶음 n/1·탁송비 명세서 매칭 도구는 **이 컬럼만** 건드릴 수 있음.
     * → fleet-wide(전체 차량) 권한이어도 판매가·환율·매입가·바이어·담당자 등 민감 21필드는 봉인.
     * ⚠️ DISPLAY_COST_FIELDS 와 같아야 한다 — 화면에 없는 칸을 일괄로 채우면 아무도 못 본다.
     */
    public const BULK_COST_FIELDS = self::DISPLAY_COST_FIELDS;

    // 명세서 엑셀 일괄 업로드가 지원되는 비용 컬럼 (「명세서 기입」 도구 대상비용 드롭박스).
    //   - cost_towing  : 업체 월명세서, 차량번호 건바이건 매칭
    //   - cost_license : 통관 면허비 월명세서, 수출신고번호로 묶어 합계 n/1 분배
    // ⚠️ 봉인 화이트리스트는 BULK_COST_FIELDS(9개) 그대로 — 이건 UI 노출/파서 분기용 축소 목록.
    //   - cost_insurance : 데일리 가입이력조회 xlsx, 차량번호 + 차대번호 매칭 (jin 2026-10-01)
    public const BULK_COST_UPLOAD_FIELDS = ['cost_towing', 'cost_license', 'cost_insurance', 'cost_carry'];   // 캐리비 = 디케이로지스(jin 2026-11-03). 🔀 11-26 jin — 명세서 기입은 전부 기존 금액에 더한다

    // 명세서 기입 — 대상비용별 거래처(서식) 목록. 회사마다 엑셀 서식이 달라 좌표 파서를 분기한다.
    //   탁송비: wika(기존 범용) / gucheonyuk / hyundai_a1  — 면허비: mutual(기존 xlsx n/1) / seongji(→선적요청 딥링크)
    public const COST_IMPORT_COMPANIES = [
        'cost_towing' => ['wika', 'gucheonyuk', 'hyundai_a1'],
        'cost_license' => ['mutual', 'seongji'],
        'cost_insurance' => ['daily'],
        'cost_carry' => ['dk_logis'],
    ];

    // 대상 비용별 기본 거래처 — 비용을 바꾸면 거래처를 이 값으로 되돌린다(현대A1 선택 뒤 면허 전환 시 stale 방지).
    public const COST_IMPORT_DEFAULT_COMPANY = [
        'cost_towing' => 'wika',
        'cost_license' => 'mutual',
        'cost_insurance' => 'daily',
        'cost_carry' => 'dk_logis',
    ];

    // 탁송비 회사별 좌표 고정 파서 맵 — start=데이터 시작행, plate=차량번호열, amount=합산할 금액 성분열.
    //   (범용 '마지막 숫자' 파서는 차종 숫자[아우디 Q5→5]·비고 오염 위험 → 좌표 고정. wika 는 좌표 미검증이라 기존 범용 유지.)
    //   🔑 'vin' 이 있으면 차대번호(17자)까지 읽어 **차량번호 + 차대번호**로 매칭한다 — 번호판은 재사용되므로
    //      같은 번호의 다른 차에 기입되는 사고를 막는다(데일리 보험료, jin 2026-10-01).
    public const TOWING_IMPORT_LAYOUTS = [
        'gucheonyuk' => ['start' => 2, 'plate' => 'J', 'amount' => ['F', 'G']],   // 탁송비 F + 주유 G = 총액
        // 현대A1(현대글로비스) — 🔀 2026-11-05 jin «이게 최종» 9월분 서식: 시트 1개 「1.싼카」 · 1행 머리글 · F 차량번호 · L 합계(부가세 포함).
        //   🔑 L(합계) = jin 2026-09-02 「합계가 맞다」(탁송비 칸에 부가세 포함). 맨 끝 「합 계」 줄은 번호가 없어 skip.
        //   구 서식(R13~ · M 차량번호 · I 탁송 + J 추가)은 폐기 — 그 파일을 올리면 0건이다.
        //   🔀 2026-12-03 — 11월분부터 실비가 3칸으로 나뉘어 열이 2개 늘었다(L 공급가 · M 부가세 · N 청구금액, 시트도 「요약 · 통합 · 싼카1…」 여러 장).
        //   L 고정이면 부가세 빠진 공급가가 들어간다 → 'headers' 가 있으면 **머리글로 시트 · 시작행 · 열을 찾는다**(금액은 앞에 적은 이름부터).
        //   못 찾으면 0건 + 안내(좌표로 추측하지 않는다). 아래 start · plate · amount 는 9월분 서식의 자리(기록용).
        'hyundai_a1' => ['start' => 2, 'plate' => 'F', 'amount' => ['L'], 'headers' => ['plate' => ['차량번호'], 'amount' => ['청구금액', '합계']]],
        'daily' => ['start' => 2, 'plate' => 'B', 'vin' => 'C', 'amount' => ['G']],   // 데일리 가입이력조회: B 차량번호 · C 차대번호 · G 가입금액. 마지막 합계행은 번호가 비어 skip
        // 디케이로지스 거래명세서(캐리비, jin 2026-11-03): 13행 머리글 · F 「차대NO」 칸에 실제로는 **차량번호** · H 「비고」 = 공급가액×1.1(부가세 포함 — jin 「H열」).
        //   합계·회사정보 줄은 번호가 없어 skip. 같은 차가 두 줄이면 합산(applyCostRowsToPreview).
        'dk_logis' => ['start' => 14, 'plate' => 'F', 'amount' => ['H']],
    ];

    // ── Boot: 진행상태/채권 캐시 자동 갱신 ─────────────────────────
    protected static function booted(): void
    {
        // 🧩 품목 번호 자동 — `P-연월-순번`(예 P-2612-001). 화면이 아니라 여기서 붙인다(어느 경로로 만들어도 같게).
        //    DB 유일 제약이 없어 캐시 락으로 줄을 세우고, 지운 품목의 번호도 다시 쓰지 않는다(withTrashed).
        static::creating(function (Vehicle $vehicle) {
            if ($vehicle->isItem() && blank($vehicle->vehicle_number)) {
                $vehicle->vehicle_number = self::nextItemNumber();
            }
        });

        // 🧩 구분(차량 ↔ 품목)은 만든 뒤 바꿀 수 없다 — 바뀌면 그 줄이 대수 · 매출 · 재고 집계에 들어갔다 나갔다 한다.
        static::updating(function (Vehicle $vehicle) {
            if ($vehicle->isDirty('kind')) {
                throw new \LogicException('vehicles.kind 는 만든 뒤 바꿀 수 없다.');
            }
        });

        // 🧹 일이 끝난 알림 정리 (jin 2026-11-20) — 반입지·선적일·B/L 파일·통관 체크가 들어가면 그 차의 선적요청·B/L 요청·
        //    통관서류·새 차 도착 알림이 사라진다. 판정 = TaskAlarm::resolveSettled(열린 알림이 없으면 쿼리 1개).
        static::saved(function (Vehicle $vehicle) {
            if ($vehicle->wasChanged(['bl_loading_location', 'shipping_date', 'bl_document', 'is_export_cleared', 'eta_date', 'progress_status_cache'])) {
                TaskAlarm::resolveSettledFor($vehicle->id);
            }
        });

        // 🧾 클레임을 쓴 차는 바이어·통화를 바꿀 수 없다 (jin 2026-11-20) — 사용 내역이 그 바이어·그 통화의 클레임에 물려 있다.
        //    먼저 판매탭 「클레임 사용」을 0 으로 되돌린 뒤 바꾼다. 화면은 저장 전에 같은 안내를 띄운다(이건 그 뒤의 안전망).
        static::updating(function (Vehicle $vehicle) {
            if ($vehicle->isDirty(['buyer_id', 'currency']) && ClaimUsage::usedOn($vehicle->id) > 0) {
                throw new ClaimUsageException(__('vehicle.valmsg.claim_blocks_change'));
            }
        });

        static::saving(function (Vehicle $vehicle) {
            // 차량번호 앞뒤 공백 제거 (jin 2026-07-27) — 엑셀 적재·복붙에서 " 239수1388" / "114마1731  "
            //   처럼 공백이 섞여 들어와 검색·중복판정이 어긋났다. 진입점 통합(UI·시드·import 전부).
            if (is_string($vehicle->vehicle_number)) {
                $vehicle->vehicle_number = trim($vehicle->vehicle_number);
            }

            // 바이어 미정 매입 (jin 2026-08-09) — 바이어가 실제로 정해지면 플래그를 자동으로 내린다.
            //   안 내리면 뱃지가 영영 남아 "미정인데 바이어가 있는" 모순 상태로 보인다.
            //   진입점 통합(UI·import·API 전부) — 사람이 체크를 해제하는 걸 잊어도 안전하다.
            if ($vehicle->buyer_id && $vehicle->buyer_undecided) {
                $vehicle->buyer_undecided = false;
            }

            // 🏷️ 거래 유형(DP/FD)은 「그 바이어와의 그 거래」 표시다 — 바이어가 바뀌면(재판매) 물려주지 않는다(요청서 03, jin 2026-11-01 (가)).
            //   같은 저장에서 사람이 deal_type 을 직접 고쳤으면 그 값을 따른다. 감사 1줄로 해제를 보이게 한다.
            if ($vehicle->exists && $vehicle->isDirty('buyer_id') && $vehicle->getOriginal('buyer_id') !== null
                && $vehicle->deal_type !== null && ! $vehicle->isDirty('deal_type')) {
                AuditLog::recordChange($vehicle, 'deal_type', $vehicle->deal_type, null, 'deal_type_cleared_on_buyer_change');
                $vehicle->deal_type = null;
            }

            // 🚚 출고일 자동 채움 (jin 2026-08-20) — B/L 이 나왔는데 출고일이 비어 있으면 **선적일**로 채운다.
            //   왜 필요한가: 2026-07-23 에 "거래완료면 출고일 미입력이어도 재고 아님" 으로 정하면서,
            //   B/L 이 먼저 나온 차는 재고 화면에서 사라져 **출고일을 찍을 경로가 없어졌다**
            //   (실측 heymanerp: 거래완료 100대 중 92대가 출고일 공란 — 실무자 잘못이 아니라 화면이 없었다).
            //   그런데 채권 선적전/후 pivot 은 출고일이라, 이미 떠난 차가 「선적전 미수」로 남았다.
            //   ⚠️ **비어 있을 때만** 채운다 — 사람이 넣은 날짜를 저장할 때마다 덮으면 안 된다(SKILLS §8 #38).
            //   ⚠️ 값은 선적일이라 실제 출고보다 늦다(운영 129대 실측: 출고가 평균 10일 먼저).
            //      계산에 쓰이는 곳은 없고(청산가치는 2026-07-31 에 선적일 기준으로 이동) 정렬·표시뿐이라 무해하다.
            //      정확한 날짜를 아는 실무자는 재고관리 출고완료 탭에서 그대로 고칠 수 있다.
            //   ⚠️ 판정은 **진행상태 「거래완료」** 다(jin) — `bl_document` 유무로 보면 grandfather(v1~v3) 차량에서
            //      어긋난다. 그리고 `progress_status_cache` 가 아니라 **computed `progress_status`** 를 본다:
            //      캐시는 이 훅 뒤(742행)에서 갱신되므로 여기선 아직 옛 값이라 한 박자 늦게 채워진다.
            //   🔀 2026-10-20 (jin «추천대로») — 선적일이 없어도 채운다: 선적일 → B/L 발행일 → 거래완료가 된 날(오늘).
            //      FOB포워더(바이어가 직접 B/L·선적)·선적일 없이 B/L 만 올라간 차가 출고일 없이 재고 어디에도 안 보였다.
            //      🚫 매입취소 차는 비워 둔다 — 실제로 나간 적이 없다. 판정·값 = autoWarehouseOutDate() 단일 출처(raw 갱신 경로도 같이 쓴다).
            if (! $vehicle->isItem() && $vehicle->progress_status === '거래완료' && blank($vehicle->warehouse_out_date)) {
                $vehicle->warehouse_out_date = $vehicle->autoWarehouseOutDate();
            }

            // 2026-05-20 사용자 정정 — KRW 통화 시 환율 자동 1 normalize.
            // "한국돈인데 환율 쓸 필요 없음" 직관 보존 + DB CHECK (sale_price > 0 시 exchange_rate > 0) 통과.
            // 진입점 통합 (UI 폼·시드·factory·tinker 모두 동일 정책).
            if ($vehicle->currency === 'KRW' && (float) $vehicle->exchange_rate !== 1.0) {
                $vehicle->exchange_rate = 1;
            }

            // 2026-07-03 사용자 결정 — 면장금액 = 총판매가(sale_total_amount) 자동 추종.
            //   (2026-05-21 최초엔 sale_price 였으나 jin "면장금액=총판매가가 맞다" → 부대비용 포함 총액으로 교체.)
            //   총판매가 = sale_price + transport_fee + sale_other_costs + commission + auto_loading - tax_dc.
            //   추종 규칙(2026-07-08 jin 버그신고 "총판매가 바꿔도 면장 안 변함"):
            //     ① 면장 비었으면 채움  ② 면장이 (구)총판매가와 일치 = 자동복사분이면 신 총판매가로 갱신(추종)
            //     ③ 이번 저장에 면장 직접 편집(수동) or 총판매가와 다른 값(CIF/FOB 수기)이면 보존.
            if (! $vehicle->isItem() && (float) ($vehicle->sale_price ?? 0) > 0) {
                // ⚠️ 총판매가가 아니라 **면장 기준액**(기타 판매비용 제외)을 따라간다 — jin 2026-08-27.
                //    B/L 재발급비 같은 후발 비용은 「받을 돈」에만 더하고 신고 금액은 건드리지 않는다.
                $newTotal = (float) $vehicle->declaration_base_amount;
                $curDecl = (float) ($vehicle->export_declaration_amount ?? 0);
                $oldDecl = (float) $vehicle->getOriginal('export_declaration_amount');
                $oldTotal = (float) (
                    $vehicle->getOriginal('sale_price') + $vehicle->getOriginal('transport_fee')
                    + $vehicle->getOriginal('commission')
                    + $vehicle->getOriginal('auto_loading') - $vehicle->getOriginal('tax_dc')
                );
                // ⚠️ isDirty('export_declaration_amount') 는 쓰지 말 것 — decimal 컬럼은 DB가 "5200.00"(문자열)로
                //   반환하는데 폼 float 5200.0 은 (string) 변환 시 "5200" 이라 Laravel originalIsEquivalent 의
                //   strcmp("5200","5200.00")≠0 → 값이 같아도 항상 dirty 오탐 → 추종(②)이 절대 안 걸림
                //   (2026-07-10 jin 버그신고 "기타비용 넣어도 면장 안 따라옴"). 대신 면장 값의 실제 숫자 변화로 판정.
                $declManuallyChanged = abs($curDecl - $oldDecl) >= 0.01;
                if ($curDecl <= 0) {
                    $vehicle->export_declaration_amount = $newTotal;                              // ① 미입력
                } elseif (! $declManuallyChanged && abs($oldDecl - $oldTotal) < 0.01) {
                    $vehicle->export_declaration_amount = $newTotal;                              // ② 자동복사분 → 추종
                }
                // ③ else 보존 (수동 CIF/FOB 또는 이번 저장에 면장 직접 편집)
            }

            /*
             * 보증금 매입 도장 (jin 2026-07-30) — 독촉 알림톡(erp_deposit_cash_due/overdue) 타이머 기산점.
             *
             * 구 트리거였던 재무 '매입 선지급 확정'(confirmPurchaseFundingByFinance)이 2026-07-29 에
             * 제거되면서 이 마커를 찍는 코드가 사라져 독촉 대상이 영구 0건이 돼 있었다. 이제 매입 탭
             * 체크박스가 유일한 진입점이고, 도장 시각은 여기서 찍는다(진입점 통합 — UI·시드·tinker 동일).
             *
             * ⚠️ 최초 1회만 — 껐다 켜는 게 아니라 계속 켜져 있는 한 첫 도장일을 보존한다(구 훅과 같은 규칙).
             *   D+5/D+10 을 세는 기준이라 저장할 때마다 갱신되면 독촉이 영원히 안 온다.
             * 해제하면 시각도 비운다 — "플래그가 켜져 있을 때만 시각이 있다"는 단순 불변식 유지.
             *   (AlimtalkDepositCash 는 둘 다 요구하므로 잔재가 남아도 오발송은 없지만, 재체크 시
             *    옛 날짜로 즉시 초과 독촉이 나가는 걸 막는다.)
             */
            if ($vehicle->is_deposit_purchase) {
                $vehicle->deposit_purchase_at ??= now();
            } else {
                $vehicle->deposit_purchase_at = null;
            }

            // 큐 21 — Ledger 영향 컬럼 잠금 가드 (캐시 갱신 전 최우선 검사).
            // 재무 확정 잔금 있는 차량의 매입가·판매가·환율·면장금액·비용·바이어·담당자 변경은
            // admin/super 잠금 해제 후 1회만 통과 (cache token 1회 소비 → 즉시 재잠금).
            $vehicle->guardLedgerLockOnSaving();

            // G1 — B/L 100% 발급 게이트 (2026-05-26 회의 §사용자결정 1, SKILLS §13).
            // bl_document 신규 첨부 시 unpaid_ratio > 0(미완납)면 차단. grandfather + 관리/관리자 우회 분기.
            $vehicle->guardBlFiftyPercentRuleOnSaving();

            // 2026-07-09 — 옛 G2(guardSameBuyerOverlap) 제거. ERP 신규 등록자(관리·업무관리자·admin)는
            //   전부 canApprove 라 이 가드를 늘 우회 = ERP에선 죽은 락. 미수 바이어 신규거래 차단은
            //   UI save() 의 미수 매입 게이트(②, Buyer 미수율>50%)가 단일 담당. 영업 경로는 추후 board.

            // 캐시 자동 갱신 — 시드·UI 저장 모두 발동.
            // C4·C5 단계 의존성 검증은 saving 이벤트가 아닌 UI save() 흐름에서만
            // (Vehicle::guardStageOrderForExport()를 vehicles/index::save()가 명시 호출)
            // 시드는 도메인 시뮬레이션이라 검증 우회. UI 사용자 입력만 차단 대상.
            $vehicle->progress_status_cache = $vehicle->progress_status;
            $vehicle->receivable_risk = $vehicle->receivable_risk_computed;
            $krw = $vehicle->sale_unpaid_amount_krw;
            $vehicle->sale_unpaid_amount_krw_cache = $krw !== null ? (int) round($krw) : null;
        });

        // 큐 21 — confirmed 잔금 있는 차량 삭제는 admin/super 전용 (Specialist E 권고).
        // soft delete · force delete 둘 다 적용. 시드·artisan(auth 없음)은 우회.
        static::deleting(function (Vehicle $vehicle) {
            if (! auth()->check()) {
                return;   // 시드/artisan 우회
            }
            if (auth()->user()->canAccessAdmin()) {
                return;   // admin/super 우회
            }
            if ($vehicle->hasConfirmedPaymentLock()) {
                throw new \DomainException('재무 확정 잔금이 있는 차량은 admin/super만 삭제할 수 있습니다.');
            }
        });

        /*
         * 정산 동반 삭제 (jin 2026-07-27) — 차량만 지우고 정산이 남아 **고아 정산**이 되는 걸 막는다.
         *   실사고: 2026-07-23 heymanerp 에서 차량 3대를 지우고 같은 번호로 재등록 → 옛 정산 3건이 그대로
         *   남아 정산 목록에 "차량번호 없는 행"으로 뜨고 같은 차가 두 번 계상됐다.
         *
         * ⚠️ 위 가드와 **별도 리스너**로 등록한다 — 위 훅은 시드·admin 에서 early return 하는데,
         *   이번 사고를 낸 것도 admin 이다. 동반 삭제는 누가 지우든 항상 돌아야 한다.
         *
         * 잠긴 정산(confirmed/paid/closed)이 하나라도 있으면 **아무것도 지우지 않고** 중단한다
         * (부분 삭제 방지 — soft delete 는 트랜잭션으로 안 묶여 있어 검사를 먼저 끝낸다).
         * 조건은 Settlement::deleting 가드와 동일하게 유지할 것.
         *
         * restore() 는 정산을 되살리지 않는다 — 거래완료 시 자동 재생성되므로 의도적으로 둔다.
         */
        static::deleting(function (Vehicle $vehicle) {
            $settlements = $vehicle->settlements()->get();

            foreach ($settlements as $s) {
                if (in_array($s->settlement_status, ['confirmed', 'paid'], true)
                    || $s->secondary_status === 'closed') {
                    throw new \DomainException('정산이 확정·지급된 차량은 삭제할 수 없습니다. 정산을 먼저 정리하세요.');
                }
            }

            foreach ($settlements as $s) {
                $s->delete();
            }
        });

        // hard delete(forceDelete) 시 첨부(서류+사진)를 즉시 삭제하지 않고
        // 같은 디스크의 deleted/{id}-{timestamp}/ 로 보존 이동 (큐 11-2, 사고 복구).
        // soft delete는 첨부 유지 — 복구 가능성 보호.
        //
        // 서류·사진 모두 vehicles/{id}/ 아래 저장되므로 prefix 하나로 전부 커버.
        // 디스크 = vehicle_docs_disk (로컬 public / 운영 private S3) — 양쪽 동일 동작.
        // (claudereview D — 기존 로컬 File:: 이동은 storage_path 기반이라 운영 S3 미처리 →
        //  S3 서류·사진 orphan + 삭제 백업 누락. Storage 추상화로 교체해 S3도 보존 이동.)
        static::forceDeleted(function (Vehicle $vehicle) {
            $disk = Storage::disk(config('filesystems.vehicle_docs_disk'));
            $srcPrefix = "vehicles/{$vehicle->id}";
            $timestamp = now()->format('Ymd_His');

            foreach ($disk->allFiles($srcPrefix) as $from) {
                $rel = ltrim(substr($from, strlen($srcPrefix)), '/');
                $to = "deleted/{$vehicle->id}-{$timestamp}/{$rel}";

                // 복사 실패 시 원본을 삭제하지 않는다 (데이터 보존 우선).
                try {
                    if (! $disk->copy($from, $to)) {
                        throw new \RuntimeException('copy returned false');
                    }
                } catch (\Throwable $e) {
                    Log::critical('forceDelete 첨부 백업 복사 실패 — 원본 보존', [
                        'vehicle' => $vehicle->id, 'path' => $from, 'error' => $e->getMessage(),
                    ]);

                    continue;
                }

                // 복사 성공 후 원본 삭제 실패는 백업본이 있어 치명적이지 않으나 기록.
                try {
                    $disk->delete($from);
                } catch (\Throwable $e) {
                    Log::critical('forceDelete 원본 삭제 실패 — 백업본 존재', [
                        'vehicle' => $vehicle->id, 'path' => $from, 'error' => $e->getMessage(),
                    ]);
                }
            }

            AuditLog::recordEvent($vehicle, 'force_deleted');
        });

        // H7 — soft-delete 후 restore 시 캐시 stale 가능. 복구 직후 재계산.
        static::restored(function (Vehicle $vehicle) {
            $vehicle->refreshCaches();
            AuditLog::recordEvent($vehicle, 'restored');
        });

        // 큐 11-4 — 라이프사이클 + 컬럼 변경 감사 로그.
        static::created(function (Vehicle $vehicle) {
            AuditLog::recordEvent($vehicle, 'created');
            // 🆕 등록 때 넣은 값도 남긴다 (jin 2026-10-19 61거7486 «로그 기록이 없고») — 종전엔 「등록됨」 한 줄뿐이라
            //   누가 처음에 얼마를 넣었는지(판매가·환율·적립금 사용 등)는 다음 수정의 old_value 로만 짐작됐다.
            //   빈 값·0·false 는 적지 않는다(새 차 한 대에 0 행이 수십 줄 쌓이는 소음, §8 #108).
            foreach (array_diff(self::AUDITED_COLUMNS, ['progress_status_cache', 'vehicle_number']) as $col) {   // 진행상태는 계산값 — 첫 값은 소음 · 차량번호는 「생성」 줄의 대상이 이미 그 차다
                $val = $vehicle->getAttribute($col);
                if ($val === null || $val === '' || $val === false || (is_numeric($val) && (float) $val == 0.0)) {
                    continue;
                }
                AuditLog::recordChange($vehicle, $col, null, $val, 'created');   // 「수정」과 섞이지 않게 action=created
            }
        });
        static::deleted(function (Vehicle $vehicle) {
            // SoftDeletes에서 소프트 삭제·강제 삭제 모두 deleted 발동 → forceDeleting과 분리.
            if (! $vehicle->isForceDeleting()) {
                AuditLog::recordEvent($vehicle, 'deleted');
            }
        });
        static::updated(function (Vehicle $vehicle) {
            foreach (self::AUDITED_COLUMNS as $col) {
                // 🧹 `wasChanged()` 만 보면 「0.00 → 0」 같은 표기 차이가 매번 쌓인다 — 판정은
                //    `AuditLog::isRealChange()` 단일 출처다(jin 2026-09-17, 실측 82.9%가 그 부류였다).
                if (AuditLog::isRealChange($vehicle, $col)) {
                    AuditLog::recordChange(
                        $vehicle,
                        $col,
                        $vehicle->getOriginal($col),
                        $vehicle->getAttribute($col),
                    );
                }
            }

            // 💱 판매가·환율 수정 알림 (jin 2026-11-18) — 이미 판매가가 있던 차에서만(처음 기입은 제외).
            //    판정은 감사와 같은 isRealChange + 최소 차이(반올림 103006.44→103006 류 제외). 조건·받는 사람 = TaskAlarm::PRICE_WATCH.
            if ((float) $vehicle->getOriginal('sale_price') > 0) {
                $priceChanges = [];
                foreach (TaskAlarm::PRICE_WATCH as $col => $minDiff) {
                    if (! AuditLog::isRealChange($vehicle, $col)) {
                        continue;
                    }
                    $old = (float) $vehicle->getOriginal($col);
                    $new = (float) $vehicle->getAttribute($col);
                    if (abs($old - $new) >= $minDiff) {
                        $priceChanges[] = ['field' => $col, 'old' => $old, 'new' => $new, 'at' => now()->format('m-d H:i'), 'by' => auth()->id()];
                    }
                }
                if ($priceChanges !== []) {
                    TaskAlarm::recordPriceChange($vehicle, $priceChanges);
                }
            }

            // 💴 「2차 가능」(jin 2026-10-06) — 비용 칸(10개) 중 하나라도 **실제로** 바뀌었으면 이 차의 2차 대기
            //    정산을 2차 가능으로 표시한다. 명세서 기입 일괄·패널 수동 입력 모두 이 훅을 지난다.
            //    같은 `isRealChange` 를 쓴다 — 재저장의 「0.00 → 0」으로 전 차량이 2차 가능이 되면 필터가 무의미(§8 #108).
            foreach (self::DISPLAY_COST_FIELDS as $col) {
                if (AuditLog::isRealChange($vehicle, $col)) {
                    Settlement::markSecondaryReadyForVehicle($vehicle);
                    break;
                }
            }
        });

        // H6 — savings_used delta 감지 → SavingsStatus(USED/REFUND) 자동 생성.
        // 이중 사용 방지 (Vehicle만 차감 표시 + buyer 잔액 미감소 → 다른 차량서 또 사용 가능).
        // 🆕 신규 등록 때 넣은 적립금도 기록한다 (jin 2026-10-19 ssancarerp 61거7486) — insert 는 `wasChanged()` 가
        //   늘 false 라(Laravel 은 performUpdate 에서만 changes 를 채운다) `saved` 만 보면 등록과 함께 쓴 적립금이
        //   원장 차감·회수이력 없이 차량에만 남았다(바이어 잔액이 안 줄어 또 쓸 수 있다). `created` 는 insert 때 정확히 1번.
        //   적재(ImportVehicles·ImportSsancarSettled)는 withoutEvents 라 여기 안 온다 — 원장을 직접 만든다.
        static::created(function (Vehicle $vehicle) {
            $vehicle->recordSavingsUsedDelta((float) ($vehicle->savings_used ?? 0));
        });
        static::saved(function (Vehicle $vehicle) {
            if ($vehicle->wasRecentlyCreated && ! $vehicle->wasChanged()) {
                return;   // 방금 insert — 위 created 가 처리했다
            }
            if (! $vehicle->wasChanged('savings_used')) {
                return;
            }
            $original = (float) ($vehicle->getOriginal('savings_used') ?? 0);
            $current = (float) ($vehicle->savings_used ?? 0);
            $vehicle->recordSavingsUsedDelta($current - $original);
        });

        // 매입 저장 훅 — 미확정 매입 잔금 payment_date 동기화 (매입일 변경 시).
        // ⚠️ 자동 PBP Draft 생성 제거 (jin 2026-07-03) — 단순 저장(매입가/매도비 입력)이 재무처리 큐로
        //   자동 유입되지 않도록. 매입 미지급은 accessor(확정 PBP 기준, getPurchaseUnpaidAmountAttribute)라
        //   대시보드 매입 미지급 KPI·매입 미지급 요약 박스에 그대로 노출됨. 재무는 실제 지급 시
        //   transfers 매입 잔금 탭 '신규 입력'(createNewPbp)으로 직접 기록·확정.
        //   (구 큐 22-C 자동 Draft 흐름 폐기. AUTO_DRAFT_NOTE 상수·reconcile 가드는 레거시 Draft 대비 유지.)
        static::saved(function (Vehicle $vehicle) {
            if (! auth()->check()) {
                return;
            }
            if ($vehicle->purchase_price <= 0) {
                return;
            }
            // 매입일 변경 시 — 미확정(대기) 매입 잔금 payment_date 동기화.
            if ($vehicle->wasChanged('purchase_date') && $vehicle->purchase_date) {
                $vehicle->purchaseBalancePayments()
                    ->whereNull('confirmed_at')
                    ->update(['payment_date' => $vehicle->purchase_date]);
            }
        });

        // 2026-05-20 #2-2+2-4 — 거래완료 진입 시 pending Settlement 자동 생성.
        // 2026-05-21 정산 공식 재구조 — type 별 default 값(ratio=50 또는 per_unit=100000) 자동 채움.
        //   사용자 결정: "role 에 따라서 프리랜서랑 사내직원으로 나눈거에서 정산에서 자동으로 될 수 없나?"
        //   재무가 override 필요 시 명시 입력 — 그러면 H3 가드 통과. 기본 흐름은 자동.
        // Skip: auth 없음(시드/artisan), salesman 미지정, 이미 Settlement 존재.
        static::saved(function (Vehicle $vehicle) {
            if (! auth()->check()) {
                return;
            }
            // A-3 (2026-07-08) — 정산은 판매완료(완납) 시 FinalPayment::saved 에서 우선 생성.
            //   거래완료 훅은 안전망(완납+거래완료 동시 저장 등 완납 트리거 못 탄 경우).
            //   createSettlementIfComplete 가 완납·담당자·정산없음(재귀속 금지) 가드.
            if ($vehicle->progress_status_cache !== '거래완료' || ! $vehicle->wasChanged('progress_status_cache')) {
                return;
            }
            $vehicle->createSettlementIfComplete('자동 생성 — 거래완료 진입 시');
        });

        // 운임 확정 게이트 재트리거 (jin 2026-07-09) — 완납이지만 운임 미확정으로 대기하던 차량이
        //   인코텀즈(FOB/CFR) 또는 운임비 입력으로 확정되면 그 저장 시점에 정산 자동 생성.
        //   createSettlementIfComplete 가 완납·담당자·정산없음·운임확정 전부 재가드 → 조건 미달이면 no-op.
        //   (FinalPayment 로 완납되는 경로는 FinalPayment::saved 가 이미 담당 — 여긴 차량 필드 변경 경로.)
        static::saved(function (Vehicle $vehicle) {
            if (! auth()->check()) {
                return;
            }
            $freightTouched = $vehicle->wasChanged('incoterms') || $vehicle->wasChanged('transport_fee');
            // 🏠 내수는 「차액 0」이면 정산을 안 만든다 — 그런데 탁송비·말소비는 **나중에 명세서로**
            //    기입된다(일괄 기입 도구). 그때 차액이 생기는데 재트리거가 없으면 정산이 영영 안 생기고
            //    아무 신호도 없다. 그래서 기준액을 이루는 칸이 바뀌면 다시 본다.
            //    (createSettlementIfComplete 가 완납·담당자·정산없음을 재가드하므로 조건 미달이면 no-op.)
            //    ⚠️ 순서가 중요하다 — **공짜 검사(wasChanged)를 먼저** 두고, 새로 만든 차는 아예 건너뛴다.
            //       갓 만든 차는 잔금이 없어 완납일 수 없으니 어차피 no-op 인데, isDomesticSale() 이
            //       바이어를 조회하므로 **차량 저장(대량 적재 포함)마다 쿼리가 한 번씩 늘어난다.**
            $domesticTouched = ! $vehicle->wasRecentlyCreated
                && $vehicle->wasChanged(self::DOMESTIC_BASE_FIELDS)
                && $vehicle->isDomesticSale();
            if (! $freightTouched && ! $domesticTouched) {
                return;
            }
            $vehicle->createSettlementIfComplete('자동 생성 — 운임/인코텀즈 확정 시');
        });

        // 2026-06-18 ETA 알람 즉시 자동해소 (Hybrid — 매일 alarms:scan 보정과 별개).
        //   수출신고서 업로드/거래완료 시 24h 기다리지 않고 즉시 해소 → obsolete 알람 노출 방지.
        static::saved(function (Vehicle $vehicle) {
            static $hasAlarmTable = null;
            if ($hasAlarmTable === null) {
                $hasAlarmTable = Schema::hasTable('task_alarms');
            }
            if (! $hasAlarmTable) {
                return;
            }
            if (! $vehicle->export_declaration_document && $vehicle->progress_status_cache !== '거래완료') {
                return;
            }
            TaskAlarm::where('type', 'eta_clearance')
                ->where('vehicle_id', $vehicle->id)
                ->whereNull('resolved_at')
                ->update(['resolved_at' => now(), 'resolved_reason' => 'document_uploaded']);
        });

        /**
         * board 매입 신호 자동 해소 — 매입 미지급 0 이면 신호가 스스로 꺼진다.
         *
         * 권위 = docs/integration/board-portal-api.md §11. **완료 버튼을 만들지 않는 것이 핵심**이다
         * (누를 사람이 있으면 결국 카톡으로 돌아간다 — jin 2026-08-07).
         * 매입 잔금은 `PurchaseBalancePayment::saved` → `refreshCaches()` → 저장을 타므로 여기서 잡힌다.
         */
        static::saved(function (Vehicle $vehicle) {
            static $hasBoardRequestTable = null;
            if ($hasBoardRequestTable === null) {
                $hasBoardRequestTable = Schema::hasTable('board_requests');
            }
            if (! $hasBoardRequestTable) {
                return;
            }
            $vehicle->resolveAutoClosingBoardRequests();
        });
    }

    /**
     * 매입 미지급이 0 이하면 **자동소멸 대상 신호**를 닫는다. 사람이 안 누른다(confirmed_by = null).
     * 야간 보정 없이 즉시 반영 — 재무가 지급을 기입하는 순간 뱃지가 사라져야 자연스럽다.
     *
     * 🚫 **대상을 여기서 열거하지 말 것** — 단일 출처는 `BoardRequest::TYPE_META['auto_resolve']` 다.
     *    특히 **계약금(purchase_deposit)은 대상이 아니다**: 미지급 0 = 잔금까지 다 준 상태라,
     *    그때 계약금 신호가 꺼지면 "계약금 아직 안 보냈다"는 거짓 신호가 차 인수 시점까지 남는다.
     *    계약금 신호는 **매입 탭 계약금 행(type='down') 저장**이 닫는다(jin 2026-09-22,
     *    `PurchaseBalancePayment::saved` · `TYPE_META['resolve_on_deposit']`) — 그리고 「입금 확인」 수동.
     *    가드 = `BoardRequestAutoResolveTest::test_deposit_request_survives_full_payment`.
     */
    public function resolveAutoClosingBoardRequests(): void
    {
        $open = BoardRequest::query()
            ->where('vehicle_id', $this->id)
            ->whereIn('type', BoardRequest::typesWith('auto_resolve'))
            ->open()
            ->get();

        // 열린 요청이 없는 게 대부분 — 인덱스 조회 1회로 끝내고 미지급 계산조차 하지 않는다.
        if ($open->isEmpty()) {
            return;
        }

        // ⚠️ 관계 리로드 필수 — 이 훅은 `PurchaseBalancePayment::saved` → `refreshCaches()` 경로로도
        //    불리는데, 그때 $this 에 이미 로드된 purchaseBalancePayments 는 **방금 만든 잔금을 모른다**.
        //    리로드를 빼면 "전액 지급했는데 뱃지가 안 꺼진다"가 된다(실측으로 밟음).
        $this->load('purchaseBalancePayments');

        if ($this->purchase_unpaid_amount > 0) {
            return;
        }

        $open->each(fn (BoardRequest $r) => $r->markDone());
    }

    /**
     * H6 본체 — savings_used 변화량을 원장(SavingsStatus)과 회수이력 미러로 남긴다. `created`·`saved` 훅이 같이 쓴다.
     */
    private function recordSavingsUsedDelta(float $delta): void
    {
        if (! $this->buyer_id || ! $this->currency || abs($delta) < 0.01) {
            return;
        }
        $this->syncSavingsUsage($delta);

        // 2026-07-28 (jin) — 적립금 사용을 채권관리에서도 쓰게 되면서, 판매탭에서 바뀐 분도
        //   회수이력에 남긴다. 안 남기면 "이력 합 ≠ savings_used" 가 되고, 판매탭 사용분은
        //   지금처럼 누가 언제 썼는지 추적이 안 된다. 채권관리發 변경은 이미 자기 행이 있으므로 skip.
        if (! self::$skipSavingsHistory) {
            ReceivableHistory::$skipSavingsSync = true;   // 이 행이 savings_used 를 또 건드리면 이중 반영
            try {
                ReceivableHistory::create([
                    'vehicle_id' => $this->id,
                    'collected_at' => now()->toDateString(),
                    'collector_id' => auth()->id(),
                    'method' => 'savings',
                    'amount' => $delta,
                    'note' => __('receivable.savings.auto_note'),
                ]);
            } finally {
                ReceivableHistory::$skipSavingsSync = false;
            }
        }
    }

    /**
     * H6 — savings_used 변화량을 SavingsStatus 거래로 자동 기록.
     * delta > 0 → USED (잔액 차감 / savings 음수)
     * delta < 0 → REFUND (잔액 환원 / savings 양수)
     * 동시성 대비 buyer×currency 잔액에 lockForUpdate.
     */
    public function syncSavingsUsage(float $delta): void
    {
        DB::transaction(function () use ($delta) {
            $latest = SavingsStatus::where('buyer_id', $this->buyer_id)
                ->where('currency', $this->currency)
                ->lockForUpdate()
                ->orderByDesc('id')
                ->first();
            $currentBalance = (float) ($latest?->balance ?? 0);
            $savings = -$delta;
            $newBalance = $currentBalance + $savings;

            // 환율 = 이 차량 판매환율. 사용(USED) 행의 원화 가치는 FIFO 로 소진되는 **적립분의 환율**로
            // 정해지므로(SavingsLedger) 여기 값은 참고용이다. REFUND(delta<0)는 되돌아온 크레딧이
            // 다시 유입 lot 이 되는데, 그 원화 가치는 이 차량 환율이 맞다.
            SavingsStatus::create([
                'buyer_id' => $this->buyer_id,
                'vehicle_id' => $this->id,
                'currency' => $this->currency,
                'exchange_rate' => ($this->exchange_rate > 0) ? $this->exchange_rate : null,
                'transaction_type' => $delta > 0 ? 'USED' : 'REFUND',
                'savings' => $savings,
                'balance' => $newBalance,
                'note' => "차량 {$this->vehicle_number} savings_used 자동 동기화 (delta {$delta})",
            ]);
        });
    }

    /**
     * 회의확장씬 #12 (2026-05-22) — 판매 탭 적립금 적립 입력 시 SavingsStatus EARNED 거래 추가.
     *
     * 사용자 명세: "1번차 잔금 300 + 적립금 50 → 1번차 미수금엔 50 차감 X, 바이어 적립금에만 50 누적".
     * 적립금은 FinalPayment 가 아닌 SavingsStatus 직접 거래로 기록 — sale_unpaid_amount 분자 자연 제외.
     *
     * 호출자: vehicles/index::save() 가 canConfirmFinance 사용자 입력 시 호출.
     * 동시성: syncSavingsUsage 패턴 동일 — buyer×currency lockForUpdate + 잔액 누적.
     */
    public function syncSavingsDeposit(float $amount, ?int $buyerCashFeeId = null): void
    {
        if ($amount <= 0 || ! $this->buyer_id) {
            return;
        }

        DB::transaction(function () use ($amount, $buyerCashFeeId) {
            $latest = SavingsStatus::where('buyer_id', $this->buyer_id)
                ->where('currency', $this->currency)
                ->lockForUpdate()
                ->orderByDesc('id')
                ->first();
            $currentBalance = (float) ($latest?->balance ?? 0);
            $newBalance = $currentBalance + $amount;

            // ⭐ 적립 시점 판매환율을 박제한다 (jin 2026-07-29) — 바이어탭 원화 병기의 근거값이고,
            //    나중에 이 lot 이 FIFO 로 소진될 때의 원화 가치도 이 환율로 정해진다.
            SavingsStatus::create([
                'buyer_id' => $this->buyer_id,
                'vehicle_id' => $this->id,
                'currency' => $this->currency,
                'exchange_rate' => ($this->exchange_rate > 0) ? $this->exchange_rate : null,
                'transaction_type' => 'EARNED',
                'savings' => $amount,
                'balance' => $newBalance,
                'note' => "차량 {$this->vehicle_number} 판매 탭 적립금 적립",
                'buyer_cash_fee_id' => $buyerCashFeeId,   // 현금에서 온 적립이면 그 차감 줄 — 취소가 같이 되돌린다(2026-11-17)
            ]);
        });
    }

    /**
     * H1·H3 + 큐 2.6 — 첨부/전제 조건 + 단계 캐스케이드 검증.
     *
     * 회의확장씬 #1 v4 (2026-05-21) — 워크플로우 순서: 선적 → 통관 → B/L → 거래완료.
     * 사용자 보고 (2026-05-22): H4 가드 ↔ #4 컨사이니 가드 도돌이표 형성.
     *
     * 가드 정리 (v4 cascade 정합):
     *   - 큐 2.6 H3: bl_document 업로드 시 bl_loading_location(반입지) 필수 (B/L 발행 = 선적 후)
     *   - H1: dhl_request=true 시 bl_document 필수 (DHL 발송 = B/L 후)
     *
     * 폐기 (v4 정합 X):
     *   - 큐 2.6 H4 (bl_loading_location → is_export_cleared 필요) — v3 가정 (통관 → 선적).
     *     v4 에서는 선적이 통관보다 먼저라 의미 없음. 회의확장씬 #4 컨사이니 가드와
     *     순환 차단 형성 → 폐기. (사용자 보고 2026-05-22)
     *   - H2 (is_export_cleared → export_declaration_document) — 큐 21 모달 격하 (별건)
     */
    public function guardAttachmentDeps(): void
    {
        // 큐 2.6 H3 — B/L 문서는 반입지 입력 후 (v4: 선적 → 통관 → B/L)
        if ($this->bl_document && empty($this->bl_loading_location)) {
            throw ValidationException::withMessages([
                'bl_document' => 'B/L 문서를 업로드하려면 반입지 입력이 먼저 필요합니다 — 수출 탭.',
            ]);
        }

        // H1 — DHL 발송 신청 시 B/L 문서 강제
        if ($this->dhl_request && empty($this->bl_document)) {
            throw ValidationException::withMessages([
                'dhl_request' => 'DHL 발송 신청을 하려면 B/L 문서 업로드가 먼저 필요합니다 — B/L 탭.',
            ]);
        }
    }

    /**
     * C4·C5 — 단계 의존성 검증. 수출 정보 입력 시점에 선행 단계 강제.
     * - C4: 말소(is_deregistered)가 완료돼야 통관 진입 가능 (2026-07-27 서류 요구 제외 — 아래 주석)
     * - C5: 판매 입금률 < 50% (unpaid_ratio > 0.5) 시 통관 진입 불가
     *
     * G 완화 (2026-05-20 회의록 §G, Q4 해석 A) — 입금 100% 임계값을 50%로 완화.
     *   - 입금률 ≥ 50% (unpaid_ratio ≤ 0.5) → 통관 자유, admin 승인 불필요
     *   - 입금률 < 50% (unpaid_ratio > 0.5) → admin unpaid_export_override 승인 필요
     *   - 환율 미입력 외화 차량 (unpaid_ratio = null) → 환율 입력 또는 admin 승인 필요
     *
     * 큐 17 — 폐기 컨셉 제거. 신규 차량(exists=false)은 미입금 자체가 없어 C5 skip.
     */
    public function guardStageOrderForExport(): void
    {
        // 2026-07-08 (방향1) — 당사자 배정(export_buyer_id)은 게이트 트리거에서 제외.
        //   바이어 이름 배정/전파(item8 propagateBlToExport 포함)는 "통관 행위"가 아니라 데이터일 뿐인데,
        //   트리거에 있으면 배정만으로 C4(말소완료 강제)/C5(50% 입금)가 오발동해 판매/말소 저장이 통째 차단됨
        //   (말소 도중이면 "말소 완료 후 통관 진입" 닭-달걀). 실제 통관/선적 행위 5개에만 게이트 발동.
        //   에러 메시지의 'export_buyer_id' 키는 사용자 표시 앵커로 존치. (SKILLS §8 #24 근본 해소)
        $hasExportInput = $this->shipping_date
            || $this->export_declaration_document
            || $this->bl_loading_location
            || $this->bl_document
            || $this->dhl_request;

        if (! $hasExportInput) {
            return;
        }

        // C4 — 말소 강제 (선적 전 말소 원칙)
        //   ⚠️ 2026-07-27 jin — 판정 기준에서 서류 업로드(deregistration_document) 제외, 말소 체크만 본다.
        //   실무는 말소를 먼저 처리하고 서류 파일은 나중에 올린다(운영 실측: 선적 진입 차량 중
        //   '체크됨+서류없음' 83대 / '체크 안 됨' 0대). 서류까지 요구하면 말소를 실제로 마친 차량이
        //   미완료로 판정돼, 이미 선적 정보가 있는 차량은 판매 탭 잔금 저장까지 통째로 막혔다.
        //   막아야 할 것은 "말소도 안 하고 배에 태우는 것"이지 "서류 업로드가 늦는 것"이 아니다.
        //   서류 자체는 진행상태 cascade('말소완료')와 서류 탭에서 계속 추적된다.
        if (! $this->is_deregistered) {
            throw ValidationException::withMessages([
                'export_buyer_id' => '말소 처리를 완료해야 수출 진입이 가능합니다 — 매입 탭.',
            ]);
        }

        // 선적 진입(bl_loading_location) 시 선적 컨사이니(bl_consignee_id) 필수.
        //   당사자 축소 (jin 2026-07-09) — 판매탭 컨사이니 입력칸 제거로 옛 consignee_id 가 항상 비어
        //   오발동("판매 탭에서 컨사이니 등록" 데드엔드)하던 것을, 실제 입력 필드(선적 탭 bl_consignee_id)로 전환.
        //   컨사이니는 선적에서 입력 → 통관 이어받음(export_consignee_id). B/L·선적서류에 필요.
        if ($this->bl_loading_location && ! $this->bl_consignee_id) {
            throw ValidationException::withMessages([
                'bl_consignee_id_str' => '선적하려면 컨사이니를 지정해야 합니다 — 수출 탭.',
            ]);
        }

        // C5 + G 완화 (2026-05-20) — 입금률 < 50% 시만 차단. admin 우회 인프라 그대로 재사용.
        //   🔒 락 관제 — 선적 진입 락 OFF 시 이 블록(50%·환율 평가) 전체 skip. C4 말소완료·컨사이니 필수는 구조라 유지.
        if ($this->sale_price > 0 && $this->exists && Setting::lockEnabled('shipping_entry')) {
            // C5(50%) 진입 게이트 — 통관·선적은 동일 50% 관문이므로 진입 우회 1건(clearance∪shipping)이면 통과.
            //   (2026-07-01 jin: 입력 순서에 따라 stage 라벨이 clearance↔shipping 으로 갈려
            //    같은 미수·같은 50% 인데 우회를 2번 해야 하던 마찰 제거. 서버 실증 = 145나1447.)
            //   ⚠ B/L 발행 100% 우회 'bl' 은 별개 — G1(guardBlFiftyPercentRuleOnSaving)에서만 소비.
            //     진입 우회로는 안 쳐줌 (G1BlLockTest::test_g1_shipping_override_alone_does_not_bypass_bl 가드).
            if ($this->hasEntryUnpaidOverride()) {
                return;   // 진입 우회 승인 — 통관·선적 모두 통과
            }

            // 가드1 (jin 2026-07-18, item 2) — 선적대기 허용 항로: shipping_method=RORO + 도착항 마스터
            //   allow_shipping_wait 플래그. 해당 항로는 우회 없이 통관·선적 진입(선적대기 서류작업) 허용 →
            //   C5(50%) 게이트 skip. 하드코딩('알바니아 두레스') 대신 항구 마스터 데이터로 지정(관리자 편집).
            //   ⚠ 선적된 게 아니라 항구 주차장 대기 = 선적전 미수(warehouse_out_date pivot, item 3)로 유지.
            if ($this->isShippingWaitRoute()) {
                return;
            }

            // 외화 환율 미입력 → 미수율 평가 불가
            if ($this->currency !== 'KRW' && ((float) $this->exchange_rate <= 0)) {
                throw ValidationException::withMessages([
                    'export_buyer_id' => '환율 미입력 외화 차량은 수출 진입 불가 — 판매 탭에서 환율을 입력하세요. (또는 관리자 미입금 우회 승인.)',
                ]);
            }

            $ratio = $this->unpaid_ratio;
            // 바이어별 재정의 우선 (jin 2026-08-21) — 없으면 전역. 승인 우회는 이 위 블록에서 이미 처리.
            $buyerForLock = $this->buyer;
            if ($ratio !== null && $ratio > LockThresholdResolver::threshold($buyerForLock, 'shipping_entry')) {
                $percent = number_format($ratio * 100, 1);
                $needPaid = LockThresholdResolver::requiredPaidPct($buyerForLock, 'shipping_entry');
                throw ValidationException::withMessages([
                    'export_buyer_id' => "판매 입금률 < {$needPaid}% (미수율 {$percent}%) 차량은 수출 진입 불가. {$needPaid}% 이상 입금 또는 관리자 승인(미입금 우회) 후 진행하세요.",
                ]);
            }
        }
    }

    /**
     * 「선적대기 허용 항로」인가 (jin 2026-07-18) — RORO + 도착항 마스터의 `allow_shipping_wait`.
     *
     * 이 항로는 **돈을 다 받기 전에 항구 주차장에 차를 세워두는** 흐름이라 반입지가 먼저 찍힌다.
     * 그래서 C5(진입 입금률) 게이트를 건너뛴다. 실제 인도는 여전히 G1(B/L 100% 완납)이 막는다 —
     * B/L 이 화물인도권이므로 그것만이 「물건이 넘어가는」 단계다.
     *
     * 🚫 **조건을 옮겨 적지 말 것.** 아래 `scopeOnShippingWaitRoute` 가 같은 판정의 쿼리판이고,
     *    board 후보 목록(`/shippable`)이 그걸 쓴다. 갈리면 「ERP 는 저장되는데 board 에선 안 뜨는」
     *    형태가 된다(SKILLS §8 #44). 가드 = `BoardShippableScopeTest` 의 술어↔스코프 대조.
     */
    public function isShippingWaitRoute(): bool
    {
        return $this->shipping_method === 'RORO'
            && $this->discharge_port_id
            && (bool) $this->dischargePort?->allow_shipping_wait;
    }

    /** 위 술어의 쿼리판 — 반드시 같은 조건을 유지할 것. */
    public function scopeOnShippingWaitRoute($query)
    {
        return $query->where('shipping_method', 'RORO')
            ->whereNotNull('discharge_port_id')
            ->whereHas('dischargePort', fn ($q) => $q->where('allow_shipping_wait', true));
    }

    /**
     * 잔금 / 회수 이력 변경으로 잔액 의존 캐시가 바뀌었을 때 호출.
     * Eloquent saving 이벤트를 우회하고 컬럼만 직접 갱신해 무한 루프 방지.
     */
    /**
     * 정산을 만들 수 없는 사유 — 자동 생성·수동 생성·화면 칩의 **단일 출처**. 빈 배열이면 생성 가능.
     *
     * `['purchase_cancelled','no_sale','unpaid','no_salesman','already_exists','freight_unconfirmed','domestic_zero']`
     *
     * 🧭 **첫 사유에서 멈추지 않고 전부 모은다.** 「예외로 정산 생성」이 대상을 고를 때
     *    *남은 사유가 `unpaid`·`freight_unconfirmed` 뿐인가* 를 봐야 하기 때문이다 —
     *    early-return 이면 담당자 없는 차가 「미수만 걸렸다」로 보여 예외 대상에 섞인다.
     *
     * 🚫 조건을 다른 곳에 옮겨 적지 말 것(SKILLS §8 #44) — 자동 훅·수동 폼·지급보류가 전부 이걸 본다.
     * ⚠️ `settlementStage()`·`scopeAwaitingFreightConfirm()` 은 **축이 다른 사본**이라 일부러 안 합친다
     *    (「지금 어느 단계인가」 vs 「왜 못 만드나」).
     */
    public function settlementBlockers(): array
    {
        $blockers = [];

        // 매입취소 차량은 정산 대상 아님 — 위약금을 sale_price 로 넣어도 정산 자동생성 원천 차단.
        //   (통화·인코텀즈 무관 명시 가드. 이전엔 외화+인코텀즈 미입력 우연 차단에만 의존 — jin 2026-07-18)
        if ($this->isPurchaseCancelled()) {
            $blockers[] = 'purchase_cancelled';
        }
        // 🧩 품목(부품 · 기타)은 정산을 만들지 않는다 — 회사이익이 없고 미수만 본다(jin 2026-12-02). 예외로도 못 넘긴다(OVERRIDABLE 밖).
        if ($this->isItem()) {
            $blockers[] = 'item';
        }
        if ((float) ($this->sale_price ?? 0) <= 0) {
            $blockers[] = 'no_sale';
        }
        if ($this->sale_unpaid_amount > 0) {
            $blockers[] = 'unpaid';               // 아직 미완납
        }
        // 담당자 — id 가 비었거나, id 는 있는데 행이 사라진 경우(삭제) 둘 다 같은 사유다.
        if (! $this->salesman_id || ! $this->salesman) {
            $blockers[] = 'no_salesman';
        }
        if ($this->settlements()->exists()) {
            $blockers[] = 'already_exists';       // 재귀속 금지
        }
        if (! $this->isFreightConfirmedForSettlement()) {
            $blockers[] = 'freight_unconfirmed';  // 운임 미확정 — 인코텀즈/운임비 확정 시 재트리거
        }
        // 🔑 내수는 「본전」이 기본이다 — 차액이 0 이면 **정산 자체를 만들지 않는다** (jin 2026-09-08).
        //    0 원짜리 정산 행이 담당자 카드·월정산에 쌓이면 확정할 것도 없는 행만 늘어난다.
        //    ⚠️ 나중에 비용이 정정돼 차액이 생기면 그때 Vehicle::saved 가 다시 여기로 와서 만든다.
        if ($this->isDomesticSettlement() && $this->domestic_margin === 0) {
            $blockers[] = 'domestic_zero';
        }

        return $blockers;
    }

    /**
     * 정산에 박제될 「내수인가」 — `settlements.is_domestic` 의 단일 출처.
     *
     * ⚠️ `isDomesticSale()` 과 다르다 — 저쪽은 통화를 안 본다(화면 뱃지용).
     *    원화일 때만 찍는다 — 외화 차량에 내수 바이어가 붙어 있으면(적재·시드 우회) 내수
     *    기준액이 외화를 원화로 오인해 계산되므로, 차라리 종전 공식으로 떨어뜨린다.
     */
    public function isDomesticSettlement(): bool
    {
        return $this->currency === 'KRW' && (bool) $this->domesticBuyer()?->is_domestic;
    }

    /**
     * A-3 (2026-07-08) — 판매완료(완납) 또는 거래완료 시 pending 정산 자동 생성.
     *   조건은 전부 `settlementBlockers()` 단일 출처가 판정한다(2026-09-12 리팩터, 동작 불변).
     *   귀속월(attributed_month) = settlementAttributionMonth() — 완납월 기준, 단 완납월이 이미
     *     마감된 달이면 현재 열린 달로 이월 (jin 2026-07-18 "마감된 달은 동결" 규칙).
     *   type default(ratio/per_unit)는 null 위임(Setting 기반 자동 산정).
     *   ⚠️ 호출부는 auth()->check() 가드 필수 — 시드·artisan 대량 유입 차단(기존 거래완료 훅과 동일 정책).
     */
    public function createSettlementIfComplete(string $note): void
    {
        if ($this->settlementBlockers() !== []) {
            return;
        }

        $this->createSettlementNow($note);
    }

    /**
     * 조건을 **보지 않고** 정산을 만든다 — 자동 경로와 예외 경로가 **같은 본체**를 쓰게 하는 지점.
     *
     * 🚫 직접 부르지 말 것 — 게이트는 호출부가 진다(`createSettlementIfComplete` 또는 예외 처리 화면).
     *    본체를 복제하면 예외로 만든 정산만 `attributed_month`·`is_domestic` 이 비어
     *    귀속월이 완납월이 아니라 생성월이 된다(수동 「신규 정산」 폼이 정확히 그 상태다).
     */
    public function createSettlementNow(string $note): ?Settlement
    {
        $salesman = $this->salesman;
        if (! $salesman) {
            return null;   // 담당자 없이는 만들 수 없다 — 예외로도 못 넘긴다(입력 미비)
        }

        // 🤝 바이어별 정산 비율 (jin 2026-10-21) — 판매 바이어에 5:5·7:3 이 정해져 있으면 담당자 유형과 무관하게 그 비율.
        //    여기서 한 번 박제한다(내수와 같은 이유 — 바이어 칸을 나중에 바꿔도 이미 생긴 정산은 그대로). karaba 는 정산 공식이 달라 제외.
        $buyerPct = Setting::isKaraba() ? null : $this->domesticBuyer()?->settlement_ratio_pct;

        return $this->settlements()->create([
            'salesman_id' => $salesman->id,
            'settlement_type' => $buyerPct !== null ? 'ratio' : $salesman->defaultSettlementType(),
            'settlement_ratio' => $buyerPct,
            'ratio_source' => $buyerPct !== null ? 'buyer' : null,
            'per_unit_amount' => null,
            'settlement_status' => 'pending',
            'attributed_month' => $this->settlementAttributionMonth(),
            // 내수 여부는 **여기서 한 번 박제**하고 이후 바뀌지 않는다 (jin 2026-09-08).
            //   바이어를 매번 보고 판정하면, 나중에 그 바이어의 내수 체크를 풀었을 때 과거 정산이
            //   조용히 일반정산으로 뒤집힌다(담당자 승계에서 겪은 그 형태).
            'is_domestic' => $this->isDomesticSettlement(),
            'note' => $note,
        ]);
    }

    /**
     * 판매 바이어 (삭제분 포함) — 내수 판정 단일 출처 (jin 2026-09-08).
     *
     * ⚠️ 판매 바이어(`buyer_id`)만 본다. 통관(`export_buyer_id`)·B/L(`bl_buyer_id`) 당사자는
     *    정산과 무관하다(승계 판정이 같은 이유로 판매 바이어만 보는 것과 같은 관례).
     * ⚠️ `Buyer` 는 SoftDeletes 라 그냥 `$this->buyer` 로 읽으면 삭제된 바이어에서 **조용히 null**
     *    이 되어 내수 건이 일반정산으로 떨어진다 → `withTrashed`.
     */
    public function domesticBuyer(): ?Buyer
    {
        if (! $this->buyer_id) {
            return null;
        }
        // ⚠️ 목록은 buyer 를 eager load 한다 — 이미 있으면 그걸 쓴다(행마다 재질의하면 N+1).
        if ($this->relationLoaded('buyer') && $this->buyer !== null) {
            return $this->buyer;
        }

        return Buyer::withTrashed()->find($this->buyer_id);
    }

    /**
     * 내수 기준액 = 총판매가 − 매입탭 합계  (jin 2026-09-08)  — **단일 출처**.
     *
     *   매입탭 합계 = 매입가 + 말소비 + 탁송비        (jin 확인 2026-09-08)
     *
     * 🚫 **부가세 계산이 없다**(jin) — 부가세마진(매입가 × 9%)도 ×0.9 부가세 차감도 안 탄다.
     *    수출 마진 공식과 완전히 별개다. 「판 값 − 들어간 값」 그 자체다.
     * 🚫 **비용 10칸 전부가 아니다** — 말소비·탁송비 두 칸만이다. 면허·캐리·쇼링·보험·이전비·
     *    주차료·기타1·2 는 수출용 비용이라 내수 계산에 안 들어간다.
     *    ⚠️ 한때 「매입탭 전체」로 넓혔다가 되돌렸다(jin: *"매입가 + 말소비 + 탁송비 이게 맞아"*).
     * 🚫 **매도비(selling_fee)도 안 뺀다.**
     *    ⚠️ 단 사내직원 tier 의 「차값 1억」 판정은 종전대로 매입합계(매입가+매도비)를 쓴다 — 별개 축이다.
     * 🚨 내수는 원화 전제라 환율이 끼어들지 않는다(`sale_total_amount` 는 통화 그대로다).
     */
    /**
     * 내수 기준액을 이루는 칸들 — **위 공식과 같은 자리에 둔다**(따로 적으면 갈린다).
     * 정산이 「차액 0」으로 건너뛰어진 차가 나중에 이 칸들이 바뀌면 그때 만들어 준다.
     */
    public const DOMESTIC_BASE_FIELDS = [
        'sale_price', 'transport_fee', 'sale_other_costs', 'commission', 'auto_loading', 'tax_dc',
        'purchase_price', 'cost_deregistration', 'cost_towing',
    ];

    public function getDomesticMarginAttribute(): int
    {
        return (int) round(
            $this->sale_total_amount
            - (float) ($this->purchase_price ?? 0)
            - (float) ($this->cost_deregistration ?? 0)
            - (float) ($this->cost_towing ?? 0)
        );
    }

    /**
     * 경매로 산 차인가 — 매입 탭 구입처에 「경매」가 들어 있으면(「경매장-AJ셀카」 등, jin 2026-11-05 «경매 또는 경매장»).
     * 말소 재촉 알림톡이 역할별 날짜를 따로 본다(AlimtalkRecipients::auctionEscalationDays). 자유 입력칸이라 글자로만 판정.
     */
    public function isAuctionPurchase(): bool
    {
        return str_contains((string) $this->purchase_from, '경매');
    }

    /** 이 차량이 지금 내수 판매인가 — 화면 뱃지·저장 가드용. 정산은 박제된 값을 쓴다. */
    public function isDomesticSale(): bool
    {
        return (bool) $this->domesticBuyer()?->is_domestic;
    }

    /**
     * 🏠 내수 판매 차량 — `isDomesticSale()` 의 **SQL 짝** (jin 2026-09-17).
     *
     * ⚠️ **`buyers.deleted_at` 을 보지 않는다** — accessor 가 `withTrashed` 로 읽기 때문이다(위 `domesticBuyer`).
     *    여기서 걸러 버리면 바이어를 지운 순간 그 차가 **다시 수출 큐로 돌아온다**(예외도 로그도 없다).
     * ⚠️ `isDomesticSettlement()` 이 아니라 `isDomesticSale()` 과 맞춘다 — 통화를 안 본다.
     *    jin 2026-09-16 결정대로 「내수로 먼저 묶고 통화는 나중에」가 정상 순서라, 그 사이에도 말소 재촉이
     *    가면 안 된다. 실측 33대 전부 KRW 라 지금은 숫자 차이도 없다.
     * 가드 = `DomesticExportQueueTest`.
     */
    public function scopeDomesticSale(Builder $q): Builder
    {
        return $q->whereExists(fn ($sub) => $sub->select(DB::raw(1))
            ->from('buyers')
            ->whereColumn('buyers.id', 'vehicles.buyer_id')
            ->where('buyers.is_domestic', true));
    }

    /**
     * 🚦 단계 빈칸 토글 (jin 2026-10-19 «말소필요처럼 선적필요·통관필요·B/L필요») — 그 단계의 「완료 조건」이 안 채워진 차.
     *   - shipping  = 선적완료 조건(반입지 + 선적일) 중 하나라도 빈 차
     *   - clearance = 통관완료 조건(통관 체크 + 수출신고서) 중 하나라도 빈 차 — 신고서 없이 체크만 켠 차도 잡는다
     *   - bl        = 통관 체크는 됐는데 B/L 파일만 빈 차 (2026-10-20 신고서 조건 제거 — 대시보드 「B/L 업로드 필요」와 같은 조건)
     *   진행상태(cascade 첫 매칭)와 **다른 축**이다 — 칸을 순서와 다르게 채운 차(신고서만 있고 선적일 없는 「통관중」 등)를 찾는다.
     *   모수 = 판매된 차(판매가>0) · 거래완료 아님 · 매입취소 아님 · 내수 아님(수출 흐름을 안 탄다, NOT_FOR_DOMESTIC 와 같은 이유).
     *   ⚠️ 적재로 「완료」 처리됐는데 선적일이 없는 차(ssancarerp 24대)도 여기 잡힌다 — jin «실무자가 추후에 바꾸게».
     */
    public const STAGE_GAPS = ['shipping', 'clearance', 'bl'];

    public function scopeStageGap(Builder $q, string $stage): Builder
    {
        $q->cars()   // 🧩 품목은 선적 · 통관 · B/L 단계가 없다
            ->where('sale_price', '>', 0)
            ->where(fn ($q2) => $q2->where('progress_status_cache', '!=', '거래완료')->orWhereNull('progress_status_cache'))
            ->where('cancel_status', self::CANCEL_NONE)
            ->notDomesticSale();

        return match ($stage) {
            'shipping' => $q->where(fn ($q2) => $q2
                ->whereNull('bl_loading_location')->orWhere('bl_loading_location', '')
                ->orWhereNull('shipping_date')),
            'clearance' => $q->where(fn ($q2) => $q2
                ->where('is_export_cleared', false)->orWhereNull('is_export_cleared')
                ->orWhereNull('export_declaration_document')->orWhere('export_declaration_document', '')),
            // B/L 은 「통관완료 조건이 다 됐는데 B/L 만 없는 차」로 좁힌다(jin 2026-10-19) — 안 좁히면 진행 중 판매 차 전부(ssancarerp 1,307 = 모수 전체)라
            //   토글이 아무것도 안 거른다. 좁히면 854대 = 실제로 B/L 을 기다리는 차.
            // 🔀 2026-10-20 — 신고서 조건 제거(대시보드 「B/L 업로드 필요」 큐와 같은 조건). 체크했는데 신고서가 없는 차는 「통관 필요」가 잡는다.
            'bl' => $q->where('is_export_cleared', true)
                ->where(fn ($q2) => $q2->whereNull('bl_document')->orWhere('bl_document', '')),
            default => $q->whereRaw('1 = 0'),
        };
    }

    /** 내수가 아닌 차 — `scopeDomesticSale` 의 **정확한 여집합**(바이어 없는 차도 여기 들어온다). */
    public function scopeNotDomesticSale(Builder $q): Builder
    {
        return $q->whereNotExists(fn ($sub) => $sub->select(DB::raw(1))
            ->from('buyers')
            ->whereColumn('buyers.id', 'vehicles.buyer_id')
            ->where('buyers.is_domestic', true));
    }

    /**
     * 🏠 **내수 바이어인데 아직 통화가 원화가 아니다** — 저장은 되고, 화면이 그 상태를 말한다.
     *
     * 🔀 **2026-09-16 (jin) — 저장 차단을 걷어냈다.** 원래는 여기서 `ValidationException` 을 던져
     *    외화 차량에 내수 바이어를 붙이지 못하게 했는데, jin 의 실제 작업 순서가 그 반대였다:
     *    *«입력된것이 usd로 해놓은게 있거든 … 어차피 정산으로 되기전까지는 krw로 바뀔거거든?»*
     *    ⇒ 먼저 내수로 묶어 두고 통화는 나중에 정리한다. 막으면 그 순서가 통째로 불가능해진다.
     *
     * 🔑 **막지 않아도 숫자는 안 틀린다** — 돈을 지키는 자리는 여기가 아니라 정산 박제다.
     *    `isDomesticSettlement()` 가 `currency === 'KRW'` 를 요구하므로, 통화가 외화인 채로
     *    정산이 만들어지면 **일반(수출) 공식**으로 떨어진다. 1,300 EUR 를 1,300원으로 읽는 일은
     *    일어나지 않는다. 가드 = `DomesticSettlementTest::test_foreign_currency_is_never_stamped_as_domestic`.
     *
     * ⚠️ **대신 조용하다** — 화면엔 「내수」라고 붙어 있는데 정산은 수출로 나간다.
     *    그래서 이 값이 참이면 **목록 뱃지와 판매 탭이 그 사실을 말한다**(SKILLS §8 #60 —
     *    동작을 결정하는 것은 화면에 있어야 한다). 막는 대신 보여주는 쪽으로 바꾼 것이지
     *    「신경 안 써도 된다」가 아니다.
     *
     * 🚫 되살려서 다시 막지 말 것 — jin 2026-09-16 명시 결정이다.
     */
    public function isDomesticAwaitingKrw(): bool
    {
        return $this->isDomesticSale() && $this->currency !== 'KRW';
    }

    /**
     * 정산 자동생성 운임 확정 게이트 (jin 2026-07-09).
     *   KRW(원화 정산) → 국제 운임/인코텀즈 개념 없음 → 완납 즉시 통과 (국내판매 동결 방지).
     *   FOB          → 운임비 0원이 정상 → 통과.
     *   CFR + 운임비>0 → 운임비 기입+수금(미수 분모 포함) 완료 → 통과.
     *   그 외(외화 + (CFR+운임0 · incoterms 미입력)) → 대기 (사람이 인코텀즈/운임비 확정 시 재트리거).
     * 전 차량 export 단일채널이라 채널 분기 없음. 구분은 currency(원화 vs 외화).
     * ⚠️ 아래 scopeAwaitingFreightConfirm 의 SQL 부정조건과 동일 정의 — 함께 유지.
     */
    public function isFreightConfirmedForSettlement(): bool
    {
        if ($this->currency === 'KRW') {
            return true;
        }
        if ($this->incoterms === 'FOB') {
            return true;
        }

        return $this->incoterms === 'CFR' && (float) ($this->transport_fee ?? 0) > 0;
    }

    /**
     * 정산 진행 단계 — 차량목록 「정산」 컬럼 단일 출처 (jin 2026-09-07).
     *
     *   done    정산됨   — 정산이 지급까지 끝났다(settlement_status='paid').
     *   waiting 정산대기 — 정산 행은 생겼고 아직 지급 전(pending·calculating·confirmed).
     *   freight 운임대기 — 정산이 없고, 완납·담당자는 있는데 운임/인코텀즈 게이트에 막혀 있다.
     *   none    -        — 그 외(미판매·미완납·담당자 없음·매입취소).
     *
     * 🚨 **게이트 통과와 정산 존재는 실제로 어긋난다** — 그 불일치를 정리하는 명령이 따로 있을 정도다
     *    (`ReconcileFreightGate`). 그래서 「빠졌나」의 판정은 게이트가 아니라 **정산 행의 실재**로 한다.
     * 🚫 인코텀즈·운임을 화면에서 다시 평가하지 말 것 — 게이트는 `isFreightConfirmedForSettlement()`
     *    하나뿐이고, KRW 는 무조건 통과 / FOB 는 운임비 0이어도 통과 / CFR 만 운임비>0 을 요구한다.
     *
     * ⚡ 목록에서는 `settlement_status_peek` 별칭(서브쿼리 1회)을 미리 실어 준다.
     *    별칭이 없으면 관계를 직접 읽으므로 **행마다 쿼리가 나간다** — 목록에 쓸 땐 반드시 별칭과 함께.
     */
    public const SETTLEMENT_STAGE_DONE = 'done';

    public const SETTLEMENT_STAGE_WAITING = 'waiting';

    public const SETTLEMENT_STAGE_FREIGHT = 'freight';

    public const SETTLEMENT_STAGE_NONE = 'none';

    public function settlementStage(): string
    {
        // 🚗 매입취소 차는 정산 행이 아니라 **손실 반영 도장**으로 본다 (jin 2026-10-06 「매입취소된 거 드로어에
        //    정산됨으로 바로 표시되던데, 정산처리 되기까지는 정산대기 똑같이 되고 정산되면 정산처리로」).
        //    미수마감(손실 확정) = 월정산 손실 조정에 반영(`cancel_loss_settled_at`)돼야 끝난 것이고,
        //    매입취소 진행중 = 위약금 미수가 남아 있으면 대기, 다 받았으면(취소완료) 더 정산할 게 없다.
        if ($this->isPurchaseCancelled()) {
            if ($this->cancel_status === self::CANCEL_CLOSED) {
                // 사내직원(프리랜서 몫 0)은 회사 전액 부담이라 월정산에 반영할 조정이 없다 — 도장이 영영 안 찍히므로
                // 마감 즉시 끝난 것으로 본다(jin 2026-10-16, 60두1818 이 「정산대기」에 영구 고정돼 있었다).
                return ($this->cancel_loss_settled_at || $this->cancel_freelancer_loss_krw <= 0)
                    ? self::SETTLEMENT_STAGE_DONE : self::SETTLEMENT_STAGE_WAITING;
            }

            return $this->sale_unpaid_amount <= 0 ? self::SETTLEMENT_STAGE_DONE : self::SETTLEMENT_STAGE_WAITING;
        }

        $status = array_key_exists('settlement_status_peek', $this->attributes)
            ? $this->attributes['settlement_status_peek']
            : $this->settlements()->value('settlement_status');

        if ($status !== null) {
            return $status === 'paid' ? self::SETTLEMENT_STAGE_DONE : self::SETTLEMENT_STAGE_WAITING;
        }

        // 정산 없음 — scopeAwaitingFreightConfirm 과 같은 조건을 같은 순서로 본다(§8 #44).
        //   완납 판정은 환율 미입력(cache NULL)이면 불가라 제외한다. 매입취소 차는 정산 자체가 안 생긴다.
        $awaiting = ! $this->isPurchaseCancelled()
            && $this->sale_price > 0
            && $this->salesman_id !== null
            && $this->sale_unpaid_amount_krw_cache !== null
            && $this->sale_unpaid_amount_krw_cache <= 0
            && ! $this->isFreightConfirmedForSettlement();

        return $awaiting ? self::SETTLEMENT_STAGE_FREIGHT : self::SETTLEMENT_STAGE_NONE;
    }

    /**
     * 운임/인코텀즈 확정 대기 큐 — 완납인데 운임 게이트에 막혀 정산이 안 뜬 차량 (jin 2026-07-09).
     * isFreightConfirmedForSettlement()의 SQL 부정형. 대시보드 카드·목록 필터·카운트 단일 출처.
     *   완납 = sale_unpaid_amount_krw_cache <= 0 (환율 미입력 NULL 은 완납 판정 불가 → 제외).
     *   외화만 대상 (KRW 는 게이트 자동통과 → 대기 아님). currency 는 NOT NULL(default USD).
     *   freight 미확정 = incoterms NULL  OR  (CFR AND 운임비 ≤ 0).  (FOB / CFR+운임>0 은 정산됨)
     */
    public function scopeAwaitingFreightConfirm($query)
    {
        // 🚫 매입취소는 정산을 안 만드니 운임 확정을 기다릴 일도 없다(jin 2026-10-19 — 위약금 차가 영원히 남았다).
        return $query->cars()   // 🧩 품목은 정산을 안 만든다 — 운임 확정을 기다릴 일이 없다
            ->where('cancel_status', self::CANCEL_NONE)
            ->where('sale_price', '>', 0)
            ->whereNotNull('sale_unpaid_amount_krw_cache')
            ->where('sale_unpaid_amount_krw_cache', '<=', 0)
            ->whereNotNull('salesman_id')
            ->where('currency', '!=', 'KRW')
            ->whereDoesntHave('settlements')
            ->where(function ($w) {
                $w->whereNull('incoterms')
                    ->orWhere(function ($c) {
                        $c->where('incoterms', 'CFR')
                            ->where(function ($t) {
                                $t->whereNull('transport_fee')->orWhere('transport_fee', '<=', 0);
                            });
                    });
            });
    }

    /** A-3 — 완납월(그 달 1일). 완납일 ≈ 최근 확정 잔금(입금)일, 없으면 sale_date, 그것도 없으면 오늘. */
    public function fullPaymentMonth(): string
    {
        $last = $this->finalPayments()->whereNotNull('confirmed_at')->max('payment_date')
            ?: $this->finalPayments()->max('payment_date')
            ?: $this->sale_date;
        $date = $last ? Carbon::parse($last) : now();

        return $date->copy()->startOfMonth()->format('Y-m-d');
    }

    /**
     * 정산 귀속월 (jin 2026-07-18) — 완납월 기준. 단 완납월이 이미 마감된 달(승인된 배치 존재)이면
     *   현재 열린 달로 이월한다. 사용자 규칙: "6월 마감되면 그 순간 끝. 6월자 잔금이 7월에 뒤늦게
     *   들어와도 6월에 우겨넣지 않고, 완성된 달(현재 열린 달)에 포함." 현재 달도 마감이면 다음 열린 달로.
     */
    public function settlementAttributionMonth(): string
    {
        $natural = $this->fullPaymentMonth();   // 'Y-m-01'
        if (! SettlementPayoutBatch::isMonthClosed(substr($natural, 0, 7))) {
            return $natural;
        }
        // 완납월이 마감됨 → 현재 열린 달로 이월 (이번 달부터 마감 안 된 첫 달).
        $cursor = now()->startOfMonth();
        while (SettlementPayoutBatch::isMonthClosed($cursor->format('Y-m'))) {
            $cursor->addMonth();
        }

        return $cursor->format('Y-m-d');
    }

    public function refreshCaches(): void
    {
        $this->refresh();
        DB::table('vehicles')->where('id', $this->id)->update([
            'progress_status_cache' => $this->progress_status,
            'receivable_risk' => $this->receivable_risk_computed,
            'sale_unpaid_amount_krw_cache' => ($krw = $this->sale_unpaid_amount_krw) !== null ? (int) round($krw) : null,
            ...$this->shippingCacheValues(),
            ...$this->autoWarehouseOutValues(),
        ]);
        // 📅 미수 보류가 풀린 정산이 **마감된 달**에 남아 있으면 열린 달로 옮긴다 (jin 2026-11-20 (가)).
        //    입금·회수 줄 저장은 전부 여기를 지난다. 그 밖(raw update·시간 경과)은 매일 `settlements:reanchor-closed-month --apply`.
        Settlement::reanchorReleasedForVehicle($this->id);
    }

    /**
     * 🚚 거래완료인데 출고일이 빈 차의 자동 출고일 (jin 2026-10-20) — 선적일 → B/L 발행일 → 오늘(거래완료가 된 날).
     *    매입취소 차는 null(실제로 나간 적이 없다). `saving` 훅과 raw 갱신 경로(refreshCaches·rebuild-caches)가 같이 쓴다 —
     *    입금 저장으로 거래완료가 되는 FOB포워더 완납은 `FinalPayment::saved → refreshCaches()` raw update 라 훅이 안 뜬다.
     *    ⚠️ 불리언(떠났나)으로만 쓰는 값이다 — 날짜 정밀도는 선적일 복사와 같은 수준(§14 「departed」).
     */
    public function autoWarehouseOutDate(): ?string
    {
        // ⚠️ 새 차는 cancel_status 가 DB 기본값('none')이라 훅에서 null 로 보인다(§8 #80) — null = 취소 아님.
        if (($this->cancel_status ?? self::CANCEL_NONE) !== self::CANCEL_NONE) {
            return null;
        }

        return ($this->shipping_date ?? $this->bl_issue_date ?? now())->toDateString();
    }

    /** raw 갱신용 — 거래완료 + 출고일 없음일 때만 컬럼을 싣는다(사람이 넣은 출고일은 안 건드린다). */
    public function autoWarehouseOutValues(): array
    {
        if ($this->isItem() || $this->progress_status !== '거래완료' || filled($this->warehouse_out_date)) {
            return [];   // 품목은 출고일이 없다(선적 흐름을 안 탄다)
        }
        $date = $this->autoWarehouseOutDate();

        return $date === null ? [] : ['warehouse_out_date' => $date];
    }

    /**
     * 서류 발송(EMS·DHL) 캐시값 4개 — 돈의 **원본은 `vehicle_shipments` 행**이고 여기는 읽기 지점이다.
     *
     * 목록 정렬·검색·필터·포털 전송이 join 없이 돌게 하려고 둔다(`progress_status_cache` 와 같은 이유).
     * 야간 `vehicles:rebuild-caches` 가 `refreshCaches()` 를 부르므로 어긋나도 하루 안에 자가복구된다.
     *
     * ⚠️ 번호는 **최신 발송분**을 담는다 — 재발송이면 바이어가 조회해야 하는 건 마지막 번호다.
     *    정렬 기준은 접수일이고, 같은 날이면 나중에 넣은 행(id)이 이긴다.
     */
    public function shippingCacheValues(): array
    {
        $rows = $this->shipments()->get();

        // ⚠️ sortBy 에 클로저 **배열**을 넘기면 Laravel 이 그걸 「비교자」로 취급한다(키 추출기가 아니다).
        //    한 인자짜리 클로저를 넣으면 조용히 엉뚱한 순서가 나온다 → 합성 키 하나로 정렬한다.
        $order = fn (VehicleShipment $r) => sprintf('%s-%012d', $r->sent_date?->format('Y-m-d') ?? '0000-00-00', $r->id);

        $latest = fn (string $carrier): ?string => $rows->where('carrier', $carrier)
            ->sortBy($order)
            ->last()?->tracking_no;

        $lastSent = $rows->filter(fn ($r) => $r->sent_date !== null)
            ->sortBy($order)
            ->last()?->sent_date;

        // 🔑 셋을 **여기서 같이** 만든다 — `ems + dhl ≡ total` 이 항상 참이어야 한다.
        //    따로 갱신하면 「합계는 맞는데 줄을 더하면 안 맞는」 화면이 된다(SKILLS §8 #64).
        $feeOf = fn (string $carrier) => (int) $rows->where('carrier', $carrier)->sum('fee');

        return [
            'ems_tracking_no_cache' => $latest(VehicleShipment::CARRIER_EMS),
            'dhl_tracking_no_cache' => $latest(VehicleShipment::CARRIER_DHL),
            'ems_fee_total_cache' => $feeOf(VehicleShipment::CARRIER_EMS),
            'dhl_fee_total_cache' => $feeOf(VehicleShipment::CARRIER_DHL),
            'shipping_fee_total_cache' => (int) $rows->sum('fee'),
            'shipping_sent_date_cache' => $lastSent?->format('Y-m-d'),
        ];
    }

    /**
     * 발송 행이 바뀐 뒤 — 캐시 갱신 + **금액·번호 변경을 감사로그에 남긴다**.
     *
     * `refreshCaches()` 는 raw update 라 `Vehicle::updated` 훅이 안 뜬다(SKILLS §8 #43) →
     * 여기서 명시적으로 기록하지 않으면 **정산에 들어가는 돈이 아무 흔적 없이 바뀐다**.
     * 기록 대상은 실제 컬럼명이라 감사 드롭다운이 무한히 늘어나지 않는다(SKILLS §8 #41).
     */
    public function refreshShippingCaches(): void
    {
        $tracked = ['ems_tracking_no_cache', 'dhl_tracking_no_cache',
            'ems_fee_total_cache', 'dhl_fee_total_cache', 'shipping_fee_total_cache'];
        $before = [];
        foreach ($tracked as $col) {
            $before[$col] = $this->getRawOriginal($col) ?? $this->{$col};
        }

        $this->refreshCaches();
        $this->refresh();

        foreach ($tracked as $col) {
            $old = $before[$col];
            $now = $this->{$col};
            if ((string) $old !== (string) $now) {
                AuditLog::recordChange($this, $col, $old, $now);
            }
        }
    }

    /**
     * @deprecated refreshCaches() 사용. 외부 호출자 호환성을 위해 alias로 유지.
     */
    public function refreshProgressCache(): void
    {
        $this->refreshCaches();
    }

    // ── Relations ──────────────────────────────────────────────────
    public function salesman(): BelongsTo
    {
        return $this->belongsTo(Salesman::class);
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(Buyer::class);
    }

    public function consignee(): BelongsTo
    {
        return $this->belongsTo(Consignee::class);
    }

    public function exportBuyer(): BelongsTo
    {
        return $this->belongsTo(Buyer::class, 'export_buyer_id');
    }

    public function exportConsignee(): BelongsTo
    {
        return $this->belongsTo(Consignee::class, 'export_consignee_id');
    }

    public function forwardingCompany(): BelongsTo
    {
        return $this->belongsTo(ForwardingCompany::class);
    }

    // 2026-05-21 — CIPL 도착항 마스터.
    public function dischargePort(): BelongsTo
    {
        return $this->belongsTo(Port::class, 'discharge_port_id');
    }

    public function blBuyer(): BelongsTo
    {
        return $this->belongsTo(Buyer::class, 'bl_buyer_id');
    }

    public function blConsignee(): BelongsTo
    {
        return $this->belongsTo(Consignee::class, 'bl_consignee_id');
    }

    /**
     * 실효 컨사이니 — 통관 → 선적 → (레거시) 판매 순 폴백. 목록·필터·엑셀의 단일 출처.
     *
     * 당사자 축소(jin 2026-07-09)로 판매 탭 컨사이니 입력칸이 사라져 `consignee_id` 는
     * 신규 차량에서 항상 빈다. 그런데 읽는 쪽(차량목록·재고목록·재고필터·엑셀)이 그 칸만 보고 있어
     * 컨사이니가 통째로 '-' 로 뜨고 재고 필터는 0건이 됐다(실측 2026-08-07:
     * ssancarerp 14대 전부 / heymanerp 07-09 이후 59대 전부 빈칸).
     * 서류(`DocValue::invoiceConsignee`)가 쓰던 3단 폴백과 같은 규칙으로 통일한다.
     *
     * ⚠️ 마지막 폴백(판매 칸)을 지우지 말 것 — 07-09 이전 차량(heymanerp 76대)은 거기에만 값이 있다.
     * ⚠️ 목록에서 쓸 땐 `with(['consignee','blConsignee','exportConsignee'])` 로 eager load (N+1).
     */
    public function getEffectiveConsigneeAttribute(): ?Consignee
    {
        return $this->exportConsignee ?: $this->blConsignee ?: $this->consignee;
    }

    /** 위 폴백의 SQL 판 — 우선순위 순. 필터(OR)·정렬(COALESCE)이 화면 표시와 갈리지 않게 하는 단일 출처. */
    public const CONSIGNEE_FALLBACK_COLUMNS = ['export_consignee_id', 'bl_consignee_id', 'consignee_id'];

    /**
     * 총판매가 SQL (= sale_total_amount 접근자, SKILLS §13 미수 분모) — 정렬·집계에서 식이 필요할 때 이걸 쓴다(옮겨 적지 말 것).
     *   ⚠️ 차량관리 `vehicles/index` 의 private SALE_TOTAL_SQL · freightTotalsByCurrency() SUM 식도 같은 항이다 — 항을 바꾸면 셋 다.
     */
    public const SALE_TOTAL_SQL = '(COALESCE(vehicles.sale_price, 0) + COALESCE(vehicles.transport_fee, 0) + COALESCE(vehicles.sale_other_costs, 0) + COALESCE(vehicles.commission, 0) + COALESCE(vehicles.auto_loading, 0) - COALESCE(vehicles.tax_dc, 0))';

    /** 컨사이니 필터 — 3칸 중 어디에 들어 있든 잡는다. */
    public function scopeWhereEffectiveConsignee(Builder $q, int|string $consigneeId): Builder
    {
        return $q->where(function (Builder $sub) use ($consigneeId) {
            foreach (self::CONSIGNEE_FALLBACK_COLUMNS as $col) {
                $sub->orWhere($col, $consigneeId);
            }
        });
    }

    /** 컨사이니 정렬용 SQL 식 — 표시값과 같은 우선순위. */
    public static function effectiveConsigneeSortExpression(): string
    {
        return 'COALESCE('.implode(', ', self::CONSIGNEE_FALLBACK_COLUMNS).')';
    }

    public function finalPayments(): HasMany
    {
        return $this->hasMany(FinalPayment::class);
    }

    /** board 요청·확인 신호 (§11). 목록에서 쓸 땐 `with(['boardRequests' => fn ($q) => $q->open()])`. */
    public function boardRequests(): HasMany
    {
        return $this->hasMany(BoardRequest::class);
    }

    /**
     * 열려 있는 board 신호 종류 — 차량관리 목록·드로어 뱃지 단일 출처.
     *
     * jin 2026-08-09: 신호는 **차량관리에서 뱃지로 바로 보여야 한다**(보증금 매입 뱃지와 같은 자리).
     * 재무 처리 화면으로 건너가 기입하는 흐름은 실무와 안 맞는다 — 차값·계약금·매도비가 거기엔 없다.
     *
     * @return array<int, string> BoardRequest::TYPE_* (없으면 빈 배열)
     */
    public function getOpenBoardRequestTypesAttribute(): array
    {
        return $this->boardRequests
            ->where('status', BoardRequest::STATUS_OPEN)
            ->pluck('type')->unique()->values()->all();
    }

    /** 🏦 은행 서류(전신문 · 은행용 Proforma · 은행 메일) — 서류탭 「은행」 영역 (jin 2026-11-24). */
    public function bankRemittances(): BelongsToMany
    {
        return $this->belongsToMany(BankRemittance::class, 'bank_remittance_vehicle')->orderByDesc('bank_remittances.id');
    }

    /** 차량 등록 사진 (N장, jpg/png) — 업로드 순서대로. */
    public function photos(): HasMany
    {
        return $this->hasMany(VehiclePhoto::class)->orderBy('sort_order')->orderBy('id');
    }

    public function purchaseBalancePayments(): HasMany
    {
        return $this->hasMany(PurchaseBalancePayment::class);
    }

    /** 서류 발송 이력(EMS·DHL) — 1행 = 이 차량 몫. 재발송이면 여러 행. */
    public function shipments(): HasMany
    {
        return $this->hasMany(VehicleShipment::class);
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(Settlement::class);
    }

    public function savingsStatuses(): HasMany
    {
        return $this->hasMany(SavingsStatus::class);
    }

    public function receivableHistories(): HasMany
    {
        return $this->hasMany(ReceivableHistory::class);
    }

    public function receivableManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'receivable_manager_id');
    }

    /**
     * 화면에 보이는 채권담당자 이름 — 따로 지정한 사람이 없으면 **영업담당자**(jin 2026-11-14
     * «영업담당자가 채권담당자인 거랑 같다 — 미러로, 다를 때만 수동»). DB 에는 안 쓴다 — 담당 영업을 바꾸면 그대로 따라간다.
     * 실측 11-14: 3사 미수 차 498대 중 지정 0대. karabaerp 는 영업담당자에 ERP 계정이 없어 이름으로만 미러한다.
     * ⚠️ receivableManager·salesman 을 eager load 해서 쓸 것(목록 N+1).
     */
    public function getReceivableManagerNameAttribute(): ?string
    {
        return $this->receivableManager?->name ?? $this->salesman?->name;
    }

    public function unpaidExportOverrides(): HasMany
    {
        return $this->hasMany(UnpaidExportOverride::class);
    }

    // 큐 19-A — 차량 간 자금 이체 양방향 관계 (회의록 v5 §13)
    public function transfersAsSource(): HasMany
    {
        return $this->hasMany(InterVehicleTransfer::class, 'source_vehicle_id');
    }

    public function transfersAsTarget(): HasMany
    {
        return $this->hasMany(InterVehicleTransfer::class, 'target_vehicle_id');
    }

    /**
     * 큐 2.6 — 특정 단계에 대한 admin 미입금 우회 승인 여부.
     * unpaid_export_overrides에 해당 stage 레코드가 1건 이상 있으면 true.
     */
    public function hasUnpaidOverride(string $stage): bool
    {
        return $this->unpaidExportOverrides()
            ->where('stage', $stage)
            ->exists();
    }

    /**
     * C5(50%) 진입 우회 — 통관·선적은 같은 50% 관문이라 하나로 취급.
     * clearance ∪ shipping 중 하나라도 승인돼 있으면 통관·선적 진입 모두 통과.
     * (bl(100%)은 제외 — B/L 발행은 G1 에서 hasUnpaidOverride('bl')로만 소비. 2026-07-01 jin.)
     */
    public function hasEntryUnpaidOverride(): bool
    {
        return $this->unpaidExportOverrides()
            ->whereIn('stage', ['clearance', 'shipping'])
            ->exists();
    }

    // ── Computed: 진행상태 10단계 ───────────────────────────────────
    // 큐 16 — 채널 단순화 (export 단일). 채널 분기 제거.
    // 큐 17 — 폐기 컨셉 제거 (운영상 없음). 11단계 → 10단계.
    // 큐 2.6 — rule_version 분기. v1=단일 트리거(grandfather) / v2=이중 트리거 강화.
    //   v2 이중 트리거 (캐스케이드 — 다음 단계 진입 = 이전 단계 트리거 + 현재 단계 트리거):
    //     #5 수출통관완료 = is_export_cleared && export_declaration_document
    //     #4 선적중       = is_export_cleared && bl_loading_location
    //     #3 선적완료     = bl_loading_location && bl_document
    //     #2 거래완료     = bl_document && dhl_request
    // 안건 J 본격 (2026-05-20) — v3 거래완료 단순화 (사용자 의도 100% 반영):
    //   v3 거래완료 = bl_document 단독 (DHL 무관, B/L 발급 시점이 거래완료).
    //   DHL 발송 신청은 거래완료 이후 별도 액션(dhl_dispatch_needed 액션 큐).
    //   선적완료·선적중·수출통관완료·수출통관중 = v2 동일 trigger 유지.
    //   부작용: B/L 발급일 ≈ 반입지 입력일이라 cascade 우선순위로 '선적완료' 단계 매칭 짧음 (운영 현실 반영).
    // 회의확장씬 안건 1 (2026-05-21) — v4 워크플로우 순서 변경:
    //   사용자 의도: 반입(선적) → 통관 → B/L → 거래완료 (v3 통관→선적→B/L 순서 정반대).
    //   '선적'의 도메인 의미 = 반입(bl_loading_location 입력). 단계명 swap (수출통관중/완료 → 통관중/완료).
    //   v4 cascade 5단계 (우선순위 높→낮) — 🔀 2026-10-16 (jin) 조건 재정의, 본문 docblock 참조:
    //     1. bl_document 단독                                     → 거래완료 (B/L 발급 = 거래완료, v3 동일)
    //     2. is_export_cleared                                    → 통관완료 (통관 체크 — 구: + B/L 파일이라 도달 불가였다)
    //     3. export_declaration_document                          → 통관중   (수출신고서 업로드 — 구: 반입지 + 통관 체크)
    //     4. bl_loading_location AND shipping_date                → 선적완료 (반입 + 선적일 — 구: 반입 + 수출신고서)
    //     5. bl_loading_location                                  → 선적중   (반입지 입력)
    public function getProgressStatusAttribute(): string
    {
        // 🧩 품목 — 상태는 둘뿐이다: 판매 대금을 다 받았으면 「거래완료」(화면 이름 「다 받음」), 아니면 「판매중」(「받는 중」).
        //    매입 완납은 조건이 아니다(바이어가 준 돈만 본다) · 서류 · 선적 칸은 보지 않는다.
        if ($this->isItem()) {
            return ((float) ($this->sale_price ?? 0) > 0 && $this->sale_unpaid_amount <= 0) ? '거래완료' : '판매중';
        }

        $ruleVersion = (int) ($this->progress_status_rule_version ?? 4);
        $v5 = $ruleVersion >= 5;
        $v4 = $ruleVersion >= 4;
        $v3 = $ruleVersion >= 3;
        $v2 = $ruleVersion >= 2;

        if ($v4) {
            /**
             * v5 — **소급 정리 전용** (jin 2026-08-27). 기본값은 v4 그대로다.
             *
             * 엑셀 임포트로 들어온 옛 차량들이 선적일·ETA·선사·출고일까지 다 있고 완납·정산까지 끝났는데
             * **B/L 서류 파일만 ERP 에 없어서** 진행상태가 판매완료/선적중에 머물렀다. 배가 떴으니 B/L 은
             * 실제로 발급됐고(번호가 남은 차도 있다) 파일만 안 올라온 것이다. 그 상태가 ssancar.com 포털에
             * 「아직 진행중」으로 나가 데이터가 이상해졌다.
             *
             * ⚠️ **차량별로 명시 지정한 행에서만 켜진다** — `progress_status_rule_version = 5`.
             *    새 행 기본값은 4 라 다른 차량은 지금도 앞으로도 영향이 없다(v1~v3 grandfather 와 같은 방식).
             * ⚠️ 이 분기를 「모두에게」 열지 말 것 — 「거래완료 = B/L 발급」 도메인 불변식이 통째로 깨진다
             *    (실측 2026-08-26 heymanerp: 거래완료 104대 전부 bl_document 보유, 예외 0).
             * 🔁 나중에 실무자가 진짜 B/L 을 올리면 아래 v4 규칙으로도 거래완료라 결과가 같다(충돌 없음).
             *
             * 성능 — 출고일(컬럼)을 먼저 보고 통과한 행에서만 미수 accessor 를 부른다.
             *
             * 🔜 **ssancarerp 과거 데이터 업로드에도 이 장치를 쓴다**(jin 2026-08-27, 곧 유입).
             *    「정산이 끝난 과거분은 문서가 없어도 거래완료」가 같은 요구다. 다만 **그대로는 안 걸린다** —
             *    적재양식에 출고일 칸이 없고(실측) `ImportVehicles` 가 rule_version=4 를 명시로 넣는다.
             *    ⇒ 그때 조건에서 출고일을 빼고 「완납」만 볼지 정한다. 🚫 출고일 자동채움은 금지 —
             *      선적일 복사가 되어 실제보다 늦은 가짜 날짜가 남는다(SKILLS §14 「불리언으로만」).
             *    🚫 판정에 정산을 조회하지 말 것 — 완납 시 정산 자동생성이 Vehicle::saved 에 걸려 얽힌다.
             *      「끝났나」 판정은 선정 단계(마이그·스크립트)에서 하고 규칙은 차량 컬럼만 본다.
             */
            if ($v5 && $this->warehouse_out_date && $this->sale_unpaid_amount <= 0) {
                return '거래완료';
            }
            // 안건 1 — 반입 → 통관 → B/L → 거래완료
            if ($this->bl_document) {
                return '거래완료';
            }
            /**
             * 🚢 FOB + 「FOB포워더」(바이어가 직접 고른 포워딩사, B/L 을 바이어가 발급) + 판매 완납 ⇒ 거래완료 (jin 2026-10-14).
             *
             * 우리가 운임을 안 내고(FOB) B/L 도 바이어가 뽑으니 ERP 에 B/L 파일이 올 일이 없다 — 종전 규칙(거래완료 = B/L 파일)으로는
             * 영영 판매완료에 머물렀다. 판정은 포워딩사 **플래그**(`forwarding_companies.buyer_handles_bl`)로, 이름이 아니다.
             * 🔑 반입지·통관 규칙보다 **앞**에 둔다 — 이런 차에 반입지를 적어도 완납이면 끝난 거래다(B/L 경로가 없으니 다른 출구가 없다).
             * ⚠️ 순수 확대 — 플래그 켜진 포워딩사가 붙은 차만 움직인다(실측 10-14: 3사 「FOB포워더」 차량 0대). 가드 = ProgressRuleFobForwarderTest.
             * 성능 — 컬럼 둘(incoterms·forwarding_company_id)을 먼저 보고 통과한 행에서만 미수 accessor 를 부른다.
             */
            if ($this->incoterms === 'FOB' && $this->forwarding_company_id
                && in_array((int) $this->forwarding_company_id, ForwardingCompany::buyerHandledIds(), true)
                && $this->sale_price > 0 && $this->sale_unpaid_amount <= 0) {
                return '거래완료';
            }
            /**
             * 🚫 매입취소 + 위약금 완납(「취소완료」) ⇒ 거래완료 (jin 2026-10-16 「판매금 받고 완납되면 그냥 끝」).
             *
             * 위약금을 `sale_price` 로 추적하는 구조라 종전엔 「판매완료」에 머물러, 끝난 거래가 진행중 분포에
             * 섞였다. 말소·통관·선적·B/L 은 영영 안 오므로(`NOT_FOR_CANCELLED`) 더 갈 단계가 없다.
             * ⚠️ `sale_price > 0` 이 필요하다 — 위약금을 아예 안 넣은 취소 차(ssancarerp 실측 5대, 매입중·매입완료)는
             *    미수가 0 이어도 「받고 끝난」 게 아니라 그대로 둔다. 미수 마감(`cancelled_closed`)은 미수가 남은
             *    상태라 이 분기에 안 걸린다 — 채권이 계속 센다(관리자 대시보드 「미수마감 n건」).
             * 💸 돈 큐(`purchase_unpaid`·`sale_unpaid` 등)는 거래완료를 빼지만 **취소 차는 예외**로 남긴다
             *    (`scopeAction` $activeOnly 분기) — 딜러 대금 미지급은 재무가 봐야 할 돈이다(jin 2026-09-09).
             * 성능 — 컬럼(`cancel_status`·`sale_price`)을 먼저 보고 통과한 행에서만 미수 accessor 를 부른다.
             * 가드 = PurchaseCancelTest::test_fully_paid_cancel_is_a_closed_deal.
             */
            if ($this->cancel_status === self::CANCEL_ACTIVE && $this->sale_price > 0 && $this->sale_unpaid_amount <= 0) {
                return '거래완료';
            }
            /**
             * 🔀 2026-10-20 (jin) — 4단계를 **실무 입력 순서**에 맞춤: 반입지·신고서 → 선적일 → ETA → 통관 체크.
             *   통관완료 = 통관 체크                         (같음 — 단독, 앞 단계 칸 없어도 통관완료)
             *   통관중   = 선적일 + ETA                      (구 10-16: 수출신고서)
             *   선적완료 = 선적일                            (구 10-16: 반입지 + 선적일)
             *   선적중   = 반입지 **또는** 수출신고서        (구 10-16: 반입지)
             *   ⚠️ 선적일·ETA 는 반입지나 신고서가 있을 때만 단계로 친다(jin «추천 좋네») — 엑셀 적재로 선적일·ETA 만
             *      들어간 판매 단계 차(ssancarerp 128대, 그중 미수 남은 판매중 46대)가 통관중으로 튀지 않게.
             * 흐름 = 통관중+🚢운항중 → (서류 끝내고 체크) 통관완료+운항중 → 통관완료+도착예정(jin 2026-10-20).
             * 근거 실측(10-20 감사로그, ssancarerp): 반입지→신고서 406:2 · 신고서→선적일 471:16 · 선적일→B/L 32:0.
             * 가드 = ProgressRuleV4StagesTest. 캐시 컬럼이라 배포 뒤 재계산 1회(§8 #101).
             */
            if ($this->is_export_cleared) {
                return '통관완료';
            }
            $hasLoading = (bool) $this->bl_loading_location || (bool) $this->export_declaration_document;
            if ($hasLoading && $this->shipping_date && $this->eta_date) {
                return '통관중';
            }
            if ($hasLoading && $this->shipping_date) {
                return '선적완료';
            }
            if ($hasLoading) {
                return '선적중';
            }
        } elseif ($v3) {
            // 안건 J 본격 — 거래완료 trigger 만 변경 (bl_document 단독). 나머지 v2 그대로.
            if ($this->bl_document) {
                return '거래완료';
            }
            if ($this->bl_document && $this->bl_loading_location) {
                return '선적완료';
            }
            if ($this->bl_loading_location && $this->is_export_cleared) {
                return '선적중';
            }
            if ($this->is_export_cleared && $this->export_declaration_document) {
                return '수출통관완료';
            }
            if ($this->export_buyer_id && $this->shipping_date) {
                return '수출통관중';
            }
        } elseif ($v2) {
            if ($this->dhl_request && $this->bl_document) {
                return '거래완료';
            }
            if ($this->bl_document && $this->bl_loading_location) {
                return '선적완료';
            }
            if ($this->bl_loading_location && $this->is_export_cleared) {
                return '선적중';
            }
            if ($this->is_export_cleared && $this->export_declaration_document) {
                return '수출통관완료';
            }
            if ($this->export_buyer_id && $this->shipping_date) {
                return '수출통관중';
            }
        } else {
            // v1 grandfather — 큐 2.6 마이그 이전 row. 단일 트리거 그대로 평가.
            if ($this->dhl_request) {
                return '거래완료';
            }
            if ($this->bl_document) {
                return '선적완료';
            }
            if ($this->bl_loading_location) {
                return '선적중';
            }
            if ($this->export_declaration_document) {
                return '수출통관완료';
            }
            if ($this->export_buyer_id && $this->shipping_date) {
                return '수출통관중';
            }
        }

        if ($this->sale_price > 0 && $this->sale_unpaid_amount <= 0) {
            return '판매완료';
        }
        if ($this->sale_price > 0) {
            return '판매중';
        }
        if ($this->is_deregistered && $this->deregistration_document) {
            return '말소완료';
        }
        if ($this->purchase_price > 0 && $this->purchase_unpaid_amount <= 0) {
            return '매입완료';
        }

        return '매입중';
    }

    // i18n — 진행상태 표시 라벨 (현재 locale). 키(progress_status)는 한글 그대로, 표시만 번역.
    public function getProgressStatusLabelAttribute(): string
    {
        return (string) trans('domain.progress.'.$this->progress_status);
    }

    // ── Computed: 비용 합계 ─────────────────────────────────────────
    public function getCostTotalAttribute(): int
    {
        return (int) (
            $this->cost_deregistration + $this->cost_license + $this->cost_towing +
            $this->cost_carry + $this->cost_shoring + $this->cost_insurance +
            $this->cost_transfer + $this->cost_parking + $this->cost_extra1 + $this->cost_extra2 +
            $this->cost_inspection + $this->cost_performance + $this->cost_repair + $this->cost_advertising
        );
    }

    /**
     * 서류 발송비 합계(EMS + DHL, 원) — **정산 실지급액에서 전액 차감되는 값** (jin 2026-08-31).
     *
     * 🚫 `cost_total` 에 넣지 않는다 — 비용 10칸은 매입 부대비용이고 ×0.9 를 통과해 총마진을 줄인다.
     *    발송비는 담당자가 전액 부담하기로 한 값이라 정산액 옆에서 그대로 빠져야 한다
     *    (실무 집계표의 「담당자 × 월 → 월 계」가 그 사람 차감액과 숫자가 같아야 한다).
     *
     * 읽기 지점은 캐시 컬럼이다 — 정산 목록이 행마다 `shipments` 를 다시 읽으면 N+1 이 된다
     * (2026-08-29 성능 작업으로 없앤 그 형태). 원본 행이 바뀌면 모델 이벤트가 즉시 갱신한다.
     */
    public function getShippingFeeTotalAttribute(): int
    {
        return (int) ($this->shipping_fee_total_cache ?? 0);
    }

    // ── Computed: 판매 미입금액 ─────────────────────────────────────
    // 적립금 사용(savings_used)도 이 차량 잔금 결제로 반영한다 (jin 2026-07-09).
    //   적립금은 원 차량 초과분/선수금을 옮겨둔 buyer×currency 크레딧 풀 — 이미 원 차량 입금에서
    //   빠진 돈이라, 이 차량에 쓰면(savings_used) 그만큼 잔금(미수)이 줄어야 회계가 맞다(이중계상 없음).
    //   savings_used 는 이 차량 통화 기준(Vehicle::saved 가 currency 매칭 USED 거래) → 미수도 동일 통화.
    //   ⚠️ 미수 단일 출처(SKILLS §13) — 게이지·채권·진행상태(판매완료)·지급보류·운임게이트 전부 여기 따라옴.
    //
    // 큐 20-B — 분자 A안 필터: finalPayments 중 confirmed_at IS NOT NULL 행만 합산.
    // SAP/Odoo Draft/Posted 정석 — 영업 입력 = Draft, 재무 확정(confirmed_at SET) = Posted.
    // ledger == sale_unpaid 단일 기준으로 회계 무결성 보장.
    public function getSaleUnpaidAmountAttribute(): float
    {
        $totalSale = $this->sale_price + $this->transport_fee + $this->sale_other_costs
            + $this->commission + $this->auto_loading - $this->tax_dc;

        // 큐 22-A-3 (2026-05-20) — 4컬럼 합산 제거. 단일 출처 = finalPayments(confirmed_at IS NOT NULL).
        // + 적립금 사용(savings_used) = 크레딧으로 잔금 결제 (2026-07-09).
        // ⚠️ 회수이력에서 'savings' 도 제외 (2026-07-28) — 적립금 회수이력은 savings_used 컬럼을 갱신하는
        //    기록용 행이라, 여기서 또 더하면 같은 돈이 두 번 차감된다(deposit 이 final_payments 로
        //    반영되므로 제외되는 것과 같은 이유). 미수 반영은 savings_used 단일 출처로만.
        $totalReceived = $this->finalPayments->whereNotNull('confirmed_at')->sum('amount')
            + $this->receivableHistories->whereNotIn('method', self::MIRRORED_RECEIVABLE_METHODS)->sum('amount')
            + (float) ($this->savings_used ?? 0);

        $unpaid = $totalSale - $totalReceived;

        // 통화 1단위 미만 양수 잔차(외화 소수점, 예: 8397.34 EUR 판매 - 8397 입금 = 0.34)는
        // 회계상 완납으로 스냅 → 0. 여기가 미수 단일 출처(SKILLS §13)라 게이지·채권 KPI·
        // 진행상태(판매완료)·위험도가 전부 일관되게 완납 처리됨 (jin 2026-07-02).
        // 음수(과입금)는 건드리지 않음 — 환급 표시 보존. KRW는 정수라 영향 없음.
        return ($unpaid > 0 && $unpaid < 1) ? 0.0 : $unpaid;
    }

    /**
     * 보증금 매입 마커 뱃지 상태 (2026-07-23, jin). 표시 전용 — 게이트와 무관.
     *   null     = 보증금 매입 아님 (뱃지 없음)
     *   'waiting' = 보증금으로 산 차이나 바이어 판매입금 미완납 (주황 — "바이어 입금 대기")
     *   'paid'    = 보증금 매입 + 판매완료(미수 0) (초록 — "완납"). jin: 판매완료=미수금 없음 → 자동 green.
     * ⚠️ 이 상태는 '바이어 미수' 기준일 뿐 — 매입 미지급([!매입], 셀러 채무)은 실제 지급 기준 별개로 유지.
     */
    public function getDepositPurchaseStateAttribute(): ?string
    {
        if (! $this->is_deposit_purchase) {
            return null;
        }

        return ($this->sale_price > 0 && $this->sale_unpaid_amount <= 0) ? 'paid' : 'waiting';
    }

    /**
     * 정산 적용 환율 (jin 2026-08-06) — 1차 정산을 **실제 입금된 환율**로 계산한다.
     *
     * 구: 1차는 판매환율로 계산하고, 실입금과의 차이는 2차 마감에서 환차로 실지급액에 1:1 가산.
     * 신: 1차 정산 자체를 실효 입금환율로 계산 → 환차가 마진공식(×0.9×비율)을 그대로 통과한다.
     *     2차 정산은 명세서 기입(탁송비·면허비 등 비용 9개) 변동분만 다음달로 이월(carryover).
     *
     * 실효환율 = 실입금KRW ÷ 총판매가(외화) — 전 회수경로의 가중평균.
     *   · 기타회수·적립금은 sale_received_krw_accumulated 가 판매환율로 평가(FX 중립)하므로
     *     그 몫만큼 실효환율이 판매환율 쪽으로 당겨진다. 의도된 동작 — 그 돈엔 FX 사건이 없다.
     *   · 분모가 총판매가(운임비 포함)라 운임비의 환차익·손은 정산 base(운임비 제외)를 안 거친다.
     *     = 운임비 환차는 회사 몫. jin 2026-08-06 확인.
     *
     * 🔀 **2026-10-01 (jin) — 미완납은 「받은 몫만 실효, 미수분은 판매환율」로 섞는다.**
     *    구: 미완납이면 판매환율로 통째 폴백(절반만 입금됐을 때 실입금÷총판매가 가 반토막 나는 것을 막으려고).
     *    신: 섞은 환율 = (실입금KRW + 미수외화 × 판매환율) ÷ 총판매가.
     *      · 입금 0 → 판매환율과 같다 · 완납 → 실효환율과 같다 · 그 사이는 받은 몫의 환차만 들어간다.
     *      · 미수 원금이 환율로 둔갑하지 않는다(미수분은 판매환율로 평가하므로 차이가 0).
     *    이유 = 게이트 예외(「받은 만큼은 정산해 준다」)로 미수인 채 지급·마감하는 길이 열려 있는데,
     *    예외 건 156(ssancarerp 09-10 지급분 154 + 10-01 2)은 미수가 잔돈이라 완납 전엔 환차가
     *    영영 담당자에게 안 갔다. 받은 몫의 환차는 이미 실현된 것이라 같은 논리로 넣는다.
     *    가드 = `SettlementReceiptRateTest::test_partial_receipt_blends_received_fx_with_sale_rate`.
     */
    public function getSettlementExchangeRateAttribute(): float
    {
        $saleRate = (float) ($this->exchange_rate ?? 0);
        $total = (float) $this->sale_total_amount;

        if (($this->currency ?? 'KRW') === 'KRW' || $saleRate <= 0 || $total <= 0) {
            return $saleRate;
        }

        $unpaidFx = max(0.0, (float) $this->sale_unpaid_amount);   // 과입금(음수)은 완납으로 본다 — 종전 실효환율 그대로

        return ((float) $this->sale_received_krw_accumulated + $unpaidFx * $saleRate) / $total;
    }

    /**
     * 💱 **환차를 전부 실현한 차인가**(완납) — 2026-09-20 신설 · 2026-10-01 뜻이 좁아졌다.
     *
     * 외화 · 판매환율 있음 · 총판매가 > 0 · **미수 없음**. 10-01 부터 정산환율은 미완납에도 받은 몫을
     * 섞어 쓰므로 이 판정은 폴백 스위치가 아니라 **「부분」과 「전체」를 가르는 표시용**이다
     * (목록 환차 칸의 「부분」 표식 · 드로어 명세의 기준액 라벨).
     *
     * 🚫 이 조건을 다른 곳에 옮겨 적지 말 것(§8 #44·#45).
     *
     * ⚠️ **2차 마감 저장값에는 이 판정을 걸지 않는다** — 게이트 예외(`hasGateOverride`)로 미수인
     *    채 마감하는 길이 설계상 열려 있고(jin 2026-09-12), 그때 환차·이월이 1회 확정된다.
     *    여기서 막으면 그 정산이 영영 안 닫히고 프리랜서 이월이 증발한다.
     */
    public function hasRealizedFxBasis(): bool
    {
        if (($this->currency ?? 'KRW') === 'KRW' || (float) ($this->exchange_rate ?? 0) <= 0) {
            return false;
        }

        return (float) $this->sale_total_amount > 0 && $this->sale_unpaid_amount <= 0;
    }

    /**
     * 회의확장씬 #7 (2026-05-22) — 실제 받은 KRW 누적 (입금 시점 환율 반영).
     *
     * 사용자 명세: "당시 실시간 환율로 계산되어진 한국 금액을 옆에 표시"
     * 회계 (SKILLS §13 실입금 단일출처 — 2026-07-06 재피벗 규칙 #2):
     *   ① 잔금(final_payments, confirmed) = Σ(amount × row 환율). 환율 없으면 판매환율 fallback.
     *   ② 기타회수(receivable_histories, method≠deposit) = Σ(amount) × 판매환율.
     *      ReceivableHistory 엔 환율 컬럼이 없고, 기타회수는 소액·소수점 잔차의 회사 자체흡수분이라
     *      baseline 과 동일한 판매환율로 평가 → FX 중립(환차 0 기여). 프리랜서 2차 환차분에 새지 않음.
     *
     * 2차 정산 환차(재피벗) = 이 값(실입금KRW) − (sale_total_amount × 판매환율) baseline.
     * sale_unpaid_amount (외화) 와 별개 — KPI 분모 단일 출처 (SKILLS §13) 위반 없음.
     */
    public function getSaleReceivedKrwAccumulatedAttribute(): int
    {
        $saleRate = (float) ($this->exchange_rate ?? 1);

        // ① 잔금 — row 별 입금 시점 환율
        $finalKrw = $this->finalPayments
            ->whereNotNull('confirmed_at')
            ->sum(function ($p) use ($saleRate) {
                $rate = $p->exchange_rate !== null ? (float) $p->exchange_rate : $saleRate;

                return (float) $p->amount * $rate;
            });

        // ② 기타회수 — 판매환율 평가 (FX 중립). 미수 accessor 와 동일하게 미러 방식(deposit·savings) 제외.
        $receivableKrw = (float) $this->receivableHistories
            ->whereNotIn('method', self::MIRRORED_RECEIVABLE_METHODS)
            ->sum('amount') * $saleRate;

        // ③ 적립금 사용 — 크레딧이라 사용 시점 새 FX 없음 → 판매환율 평가(FX 중립).
        //   미수 accessor 가 savings_used 를 실입금으로 잡으므로(2026-07-09), 환차 baseline 과 대칭 맞춤.
        //   빠지면 적립금 결제분이 실입금KRW 에서 누락돼 환차가 거짓 손실로 계산됨.
        $savingsKrw = (float) ($this->savings_used ?? 0) * $saleRate;

        return (int) ($finalKrw + $receivableKrw + $savingsKrw);
    }

    // ── Computed: 매입 미지급액 ─────────────────────────────────────
    // 큐 20-B — 분자 A안 필터: purchaseBalancePayments 중 confirmed_at IS NOT NULL 행만 합산.
    // payment_date <= today AND confirmed_at IS NOT NULL 동시 만족해야 ledger 반영.
    /**
     * 매입 지급액 (확정분) — SKILLS §13 총지급액의 단일 출처.
     * 큐 22-C-E (2026-05-20) — down_payment / selling_fee_payment DROP 후 단순화.
     * type 무관 confirmed PBP rows 만 합산 (22-A-3 FP 분자와 대칭).
     * payment_date <= today AND confirmed_at IS NOT NULL 동시 만족해야 ledger 반영.
     */
    public function getPurchasePaidAmountAttribute(): int
    {
        return (int) $this->purchaseBalancePayments
            ->filter(fn ($p) => $p->payment_date !== null
                && $p->payment_date->lte(now())
                && $p->confirmed_at !== null)
            ->sum('amount');
    }

    /** 총매입액 = 매입가 + 매도비 (SKILLS §13). 차량관리 「매입총액」 컬럼·매입 미지급 분모의 단일 출처. */
    public function getPurchaseTotalAmountAttribute(): int
    {
        return (int) ($this->purchase_price + $this->selling_fee);
    }

    public function getPurchaseUnpaidAmountAttribute(): int
    {
        return $this->purchase_total_amount - $this->purchase_paid_amount;
    }

    /**
     * 확정 **계약금**만 (jin 2026-08-10) — 무담보 한도가 묶이는 유일한 대상.
     *
     * 무담보는 "국내에 차가 없어 보증금을 못 쓰는 단골이 **새 차 계약금을 걸 때**" 쓰라고 만든 것이라
     * 매입 잔금(`balance`)·매도비(`selling_fee`)에는 쓰지 않는다. 그래서 type='down' 만 센다.
     * 확정 조건은 `purchase_paid_amount` 와 동일(payment_date 도래 + confirmed_at).
     */
    /**
     * 선적 진입 조건(판매대금 N% 입금)을 넘었는가 — **무담보 해제 판정의 단일 출처** (jin 2026-08-10).
     *
     * 무담보에 묶인 계약금은 이 시점에 풀린다. 회사가 대신 낸 돈이 판매대금으로 회수됐다는 뜻이다.
     * `Buyer::computeReceivableGauge` 와 저장 가드가 **같은 이 메서드**를 쓴다 —
     * 각자 계산하면 "화면은 풀렸다는데 저장은 막힌다"가 생긴다.
     *
     * ⚠️ 관계가 아니라 **컬럼만** 본다(`sale_unpaid_amount_krw_cache`). 바이어 목록 게이지는
     *    컬럼을 제한해 차량을 로드하므로, 관계 기반 accessor 를 쓰면 거기서 조용히 틀린다.
     * ⚠️ 임계는 매입 게이트가 아니라 `shipping_entry` 키다(운영에서 값이 다르다).
     */
    public function isShippingEntryMet(?float $threshold = null): bool
    {
        $rate = (float) ($this->exchange_rate ?? 0);
        $total = (float) ($this->sale_total_amount ?? 0);
        $krw = ($total > 0 && $rate > 0) ? (int) ($total * $rate) : 0;
        if ($krw <= 0) {
            return false;   // 판매가·환율 미입력 — 판정 불가라 "아직 아님"으로 본다
        }

        // 🚨 $threshold 를 안 주면 **전역이 아니라 이 차의 바이어**로 해석한다 (jin 2026-08-21).
        //    전역으로 폴백하면 바이어 재정의가 조용히 무시되는데 예외도 로그도 안 난다.
        //    대신 배치(게이지)는 바이어당 1회 해석해 주입할 것 — 안 주면 차량마다 조회라 N+1 이다.
        $threshold ??= LockThresholdResolver::threshold($this->buyer, 'shipping_entry');

        $unpaid = (int) ($this->sale_unpaid_amount_krw_cache ?? 0);

        return ($unpaid / $krw) <= $threshold;
    }

    public function getConfirmedDownPaymentAttribute(): int
    {
        return (int) $this->purchaseBalancePayments
            ->filter(fn ($p) => $p->type === 'down'
                && $p->payment_date !== null
                && $p->payment_date->lte(now())
                && $p->confirmed_at !== null)
            ->sum('amount');
    }

    /**
     * 매매상 잔금 10일 알림 앵커 (karaba, jin 2026-07-12) — 계약금(down PBP) 최초 payment_date.
     * 계약금 미입력이면 null. 알림/목록 배지 단일 출처.
     */
    public function getContractDownDateAttribute(): ?Carbon
    {
        $dates = $this->purchaseBalancePayments
            ->filter(fn ($p) => $p->type === 'down' && (int) $p->amount > 0 && $p->payment_date)
            ->pluck('payment_date');

        return $dates->isEmpty() ? null : $dates->min();
    }

    /**
     * 매매상 잔금 마감까지 남은 일수 (계약금일 + 10). 음수 = 마감 지남. null = 알림 대상 아님.
     * 대상 = 거래처구분 '매매상'(karaba) + 매입가>0 + 매입 미지급>0 + 계약금 입력됨.
     * scopeAction('purchase_balance_due') 와 동일 조건(단일 출처).
     */
    public function getPurchaseBalanceDueDaysAttribute(): ?int
    {
        if (! $this->is_dealer_purchase) {
            return null;
        }
        if ($this->purchase_price <= 0 || $this->purchase_unpaid_amount <= 0) {
            return null;
        }
        $down = $this->contract_down_date;
        if (! $down) {
            return null;
        }
        $leadDays = (int) Setting::get('alarm_balance_due_days', 10);

        return (int) now()->startOfDay()->diffInDays($down->copy()->addDays($leadDays)->startOfDay(), false);
    }

    /**
     * 입고일 (재고관리, jin 2026-07-09) = 매입 완납일. 미완납/미등록이면 null(입고 전).
     * 완납일 ≈ 매입잔금을 0으로 만든 마지막 확정 지급일(payment_date ≤ today).
     */
    public function getWarehouseInDateAttribute(): ?Carbon
    {
        if ($this->purchase_price <= 0 || $this->purchase_unpaid_amount > 0) {
            return null;
        }
        // 로드된 컬렉션(프로퍼티)에서 계산 — 관계 메서드 호출(매행 새 SQL, N+1)을 피함.
        //   getPurchaseUnpaidAmountAttribute 와 동일 패턴. 재고 목록은 purchaseBalancePayments eager load.
        $today = now();
        $last = $this->purchaseBalancePayments
            ->filter(fn ($p) => $p->confirmed_at !== null
                && $p->payment_date !== null
                && $p->payment_date->lte($today))
            ->max('payment_date');

        return $last ? Carbon::parse($last) : null;
    }

    /** 일반재고 매입 상한 2억 — 대당 초과 뱃지(07-18) + 인원별 일반재고 합 상한(jin 2026-11-20, 재고 화면 스트립). */
    public const GENERAL_STOCK_PRICE_CAP = 200_000_000;

    /** 일반재고 권장 판매 기한(입고일 기준 개월) — 경과 시 뱃지 표시만. */
    public const GENERAL_STOCK_SELL_MONTHS = 3;

    /**
     * 재고 보관 위치 (jin 2026-07-28) — 재고관리 화면에서 버튼으로 찍는다.
     * 야적장이 늘면 여기에 추가하면 화면 버튼·필터가 함께 늘어난다(컬럼은 string 이라 마이그 불필요).
     */
    public const STOCK_LOCATIONS = ['홈플', '화물', '야드'];

    /** karaba 전용 보관 위치 (jin 2026-08-19) — 홈플·화물 대신 쇼링·항입고. 야드는 공통. */
    public const STOCK_LOCATIONS_KARABA = ['쇼링', '항입고', '야드'];

    /**
     * 회사 프로파일별 보관 위치 단일 출처 — karaba면 karaba 세트, 그 외 공통 세트.
     *
     * ⚠️ 화면 버튼·필터·저장 검증이 **모두 이걸** 봐야 한다. 한 곳만 상수를 직접 보면
     *    "버튼엔 있는데 저장이 안 되는" 형태로 갈린다(SKILLS §8 #45 — 같은 목록의 복제).
     */
    public static function stockLocations(): array
    {
        return Setting::isKaraba() ? self::STOCK_LOCATIONS_KARABA : self::STOCK_LOCATIONS;
    }

    /**
     * 재고 2분류 (jin 2026-07-18):
     *   일반재고(general)   = 재고 중 바이어 미정 **그리고** 판매가 없음(투기매입 — 아직 아무에게도 안 팔린 차).
     *   선적전 재고(pre_ship) = 재고 중 바이어 지정 **또는** 판매가 > 0(팔 곳이 정해진 차, 출고 전).
     * 둘 다 inStock() 기반(매입완납 + 출고 전). 두 스코프는 서로 여집합이다.
     *
     * 🔀 2026-11-20 (jin «바이어가 지정되면 그건 선적전 … 일반재고는 바이어미정+판매가없음, 이걸로 같이 세는 걸로») —
     *    구 기준은 판매가만 봤다(sale_price ≤ 0). 바이어만 지정하고 판매가를 안 넣은 차가 일반재고에 남아
     *    인원당 2억 한도(GeneralStockCap)를 채웠다(실측 ssancarerp 14대 3.12억 · heymanerp 7대 0.68억이 선적전으로 옮겨 간다).
     *    한도 판정도 이 스코프를 그대로 쓴다. 화면 행 판정은 isGeneralStock() — 🚫 조건을 옮겨 적지 말 것.
     */
    public function scopeGeneralStock($query)
    {
        return $query->inStock()->whereNull('vehicles.buyer_id')
            ->where(fn ($q) => $q->whereNull('vehicles.sale_price')->orWhere('vehicles.sale_price', '<=', 0));
    }

    public function scopePreShippingStock($query)
    {
        return $query->inStock()->where(fn ($q) => $q->whereNotNull('vehicles.buyer_id')->orWhere('vehicles.sale_price', '>', 0));
    }

    /**
     * 일반재고 중 입고 3개월(GENERAL_STOCK_SELL_MONTHS) 경과 — 재고 화면 「3개월 경과」 뱃지의 SQL 짝 (필터칩, jin 2026-11-20).
     * 입고일 = 매입 완납일 = 오늘까지의 마지막 확정 지급일(getWarehouseInDateAttribute 와 같은 정의).
     */
    public function scopeGeneralStockOverAge($query)
    {
        $today = now()->toDateString();
        $cutoff = now()->subMonths(self::GENERAL_STOCK_SELL_MONTHS)->toDateString();

        return $query->generalStock()->whereRaw(
            '(select max(p.payment_date) from purchase_balance_payments p where p.vehicle_id = vehicles.id and p.confirmed_at is not null and p.payment_date <= ?) <= ?',
            [$today, $cutoff]
        );
    }

    /** 이 차가 「일반재고」 쪽인가(바이어 미정 + 판매가 없음) — scopeGeneralStock 의 행 단위 짝. 재고 여부(inStock)는 따로 본다. */
    public function isGeneralStock(): bool
    {
        return $this->buyer_id === null && (float) ($this->sale_price ?? 0) <= 0;
    }

    /**
     * 운항 상태 (jin 2026-08-09) — **진행상태와 직교하는 표시 전용 축**.
     *
     * 선적일(= 실제 출항일, jin 확인)과 ETA 가 둘 다 있으면 배가 떴다고 본다.
     * ETA 가 미래면 아직 바다 위(`운항중`), 지났으면 `도착예정`.
     * 🔀 2026-11-15 (jin «고치는게 좋겠네») — **선적일이 오늘 이후(미래)면 칩 없음.** 배를 미리 잡아 둔 차가
     *    운항중으로 보였다(CIG 실측 61대 중 4대). 선적일 = 오늘이면 떠난 것(`departed()` 와 같은 경계).
     * ⚠️ **'도착'이 아니라 '도착예정'이다** — ETA 는 예정일이고 지연되면 배는 아직 바다에 있다.
     *    실제 입항을 확인하려면 포워더 소스가 필요하다(2026-08-09 현재 ERP 에 없음).
     *
     * 🚫 **`progress_status` cascade 에 넣지 않는다.** 넣으면 두 가지가 조용히 깨진다(실측 확인):
     *   ① 정산 자동생성은 `progress_status_cache` 가 '거래완료'로 **바뀌는 순간**(`wasChanged`)을 보는데,
     *      시간 경과 전이는 `refreshCaches()`(raw update)로만 일어나 **모델 훅이 안 뜬다** → 정산 영구 미생성.
     *      (SKILLS §8 #43 과 같은 형태.)
     *   ② `scopeInStock` 이 "거래완료면 출고일 없어도 재고 제외"를 쓰는데, 거래완료가 아니게 되면
     *      **출고일 미입력 92대(heymanerp 실측)가 재고로 복귀**한다.
     *   ③ ETA 를 미래로 고치면 거래완료 → 운항중으로 **역행**한다(진행상태 단조 전진 원칙 위반).
     *
     * ⚠️ **진행상태로 대상을 좁히지 않는다** — 선적일+ETA 만 본다. 단계 게이트를 두면
     *    v3 grandfather 라벨(`수출통관중` 등)이나 회사별 데이터 차이에서 조용히 빠진다.
     *    실측상 4단계(선적중·선적완료·통관중·거래완료) 밖에도 선적일 보유 차가 24대 있는데,
     *    그건 반입지 미입력 등 **데이터 미비를 드러내는 쪽이 낫다**고 판단해 포함한다.
     *
     * ⚠️ 캐시 컬럼을 만들지 않는다 — 시간 의존이라 저장하는 순간 낡는다. 매 쿼리 날짜 비교.
     */
    public const SAILING_IN_TRANSIT = '운항중';

    /** ⚠️ 라벨이 '도착'이 아니라 '도착예정' 인 이유 — ETA 는 예정일이라 실제 입항 확인이 아니다(jin 2026-08-09). */
    public const SAILING_ARRIVED = '도착예정';

    public const SAILING_PHASES = ['in_transit', 'arrived'];

    public function getSailingStatusAttribute(): ?string
    {
        if (! $this->shipping_date || ! $this->eta_date) {
            return null;
        }
        if ($this->shipping_date->toDateString() > now()->toDateString()) {
            return null;   // 아직 안 떠났다 — scopeSailing 과 같은 판정
        }

        return $this->eta_date->toDateString() > now()->toDateString()
            ? self::SAILING_IN_TRANSIT
            : self::SAILING_ARRIVED;
    }

    /**
     * ⚓ **배가 이미 도착했나** — 채권 위험도가 쓰는 단일 출처 (jin 2026-09-14).
     *
     * 🚫 조건을 옮겨 적지 말 것 — `sailing_status` / `scopeSailing('arrived')` 와 **같은 판정**이어야
     *    한다(§8 #44). 셋이 갈리면 차량관리 운항 pill 과 채권 등급이 서로 다른 답을 한다.
     * ⚠️ 선적일·ETA 가 둘 다 있어야 판정된다 — 하나라도 없으면 **「도착 안 함」**이다(모르는 것을
     *    위험으로 올리면 ETA 를 안 적는 회사에서 전 차량이 심각이 된다).
     * 🧭 jin 2026-09-14 확인: *「도착기준 응 맞아. 그거 변경되면 어차피 변경하거든」* — ETA 를 고치면
     *    등급이 따라 움직이는 것이 의도다.
     */
    public function hasArrived(): bool
    {
        return $this->sailing_status === self::SAILING_ARRIVED;
    }

    /**
     * 기계용 키 — API·필터 파라미터가 쓰는 값. 표시용 한글 라벨(`sailing_status`)과 짝이다.
     *
     * ⚠️ 라벨을 쿼리 파라미터로 쓰지 말 것 — board 연동은 **쿼리 문자열이 HMAC 서명 대상**이라
     *    한글이 들어가면 인코딩이 한 바이트만 달라도 서명이 깨진다.
     */
    public function getSailingPhaseAttribute(): ?string
    {
        return match ($this->sailing_status) {
            self::SAILING_IN_TRANSIT => 'in_transit',
            self::SAILING_ARRIVED => 'arrived',
            default => null,
        };
    }

    /**
     * 포워딩사 화물추적 링크 — 만들 수 없으면 null(호출부는 버튼을 안 그린다).
     *
     * 🔑 **판정은 여기 한 곳뿐이다.** 화면·API·나중에 ssancar 포털까지 전부 이 값을 받아 쓴다.
     *    조건을 옮겨 적으면 *"ERP 는 열리는데 포털은 안 열린다"* 가 되고 눈으로 못 잡는다
     *    (SKILLS §8 #44 · ssancar 협업에서 같은 형태가 다섯 번 나왔다).
     *
     * 조건 셋 — 하나라도 빠지면 null:
     *   ① 포워딩사에 URL 템플릿이 있다        (없는 회사는 애초에 링크가 없다)
     *   ② 차대번호가 있다                     (템플릿의 `{VIN}` 을 채울 값)
     *   ③ **출항 D+1 이 지났다**              (당일은 선사 준비·데이터 전달 중이라 조회가 안 된다)
     *
     * ⚠️ ③ 을 `sailing_phase` 로 판정하지 않는다 — 그 값은 (2026-11-15 전까지) **선적일이 미래여도 ETA 만 있으면
     *    `운항중`** 이었다(실측 CIG 61대 중 4대). 지금은 고쳐졌지만 출항 당일(D+0)은 운항중이면서 링크는 닫혀야 하므로
     *    여전히 `shipping_date` 로 직접 본다.
     *    「실제 출항」은 `shipping_date` 로만 판정한다.
     */
    public function getTrackingUrlAttribute(): ?string
    {
        if (! $this->shipping_date || ! $this->forwardingCompany) {
            return null;
        }

        $openFrom = $this->shipping_date->copy()->startOfDay()
            ->addDays(ForwardingCompany::TRACKING_ACTIVE_AFTER_DAYS);

        if (now()->startOfDay()->lt($openFrom)) {
            return null;   // 아직 이르다 — 화면은 「출항 다음날부터 조회됩니다」를 보여준다
        }

        return $this->forwardingCompany->trackingUrlFor($this->nice_reg_vin);
    }

    /**
     * 링크가 아직 안 열린 이유 — 화면이 **왜 비활성인지 말해주기 위한** 값이다.
     *
     * 🧭 버튼을 그냥 숨기면 사용자는 이유를 못 봐서 문의가 몰린다(SKILLS §8 #60).
     *    「템플릿 없음」은 그 회사가 추적을 안 하는 것이라 숨기는 게 맞고,
     *    「아직 이르다」·「차대번호 없음」은 **보이되 잠그고 사유를 적는다**.
     */
    public function getTrackingBlockReasonAttribute(): ?string
    {
        if (! $this->forwardingCompany || trim((string) $this->forwardingCompany->tracking_url_template) === '') {
            return null;   // 링크 자체가 없는 회사 — 버튼을 그리지 않는다
        }
        if (trim((string) $this->nice_reg_vin) === '') {
            return 'no_vin';
        }
        if (! $this->shipping_date) {
            return 'not_departed';
        }

        return $this->tracking_url === null ? 'too_early' : null;
    }

    /**
     * 포털 서류함 — **저장된 파일 경로**로 볼 수 있는 값만 돌려준다(아니면 null). (2026-10-12 jin)
     *
     * 🔑 목록 플래그(`has_*`)와 실물 발급(`/files`)이 **같은 술어**를 쓴다 — 갈리면 「Issued·Open 이 뜨는데
     *    누르면 502」가 된다(SKILLS §8 #44). 실측 heymanerp 2026-10-12: `bl_document` filled 186 중 **76 이
     *    `CIGSINDU2603HY01` 같은 B/L 번호 문자열**(2026-06 엑셀 적재분이 번호를 문서 칸에 넣었다) — S3 에 없다.
     *    진짜 업로드는 전부 `vehicles/…` 다. 🚫 데이터는 안 고친다 — `bl_document` 는 v4 cascade 1번(거래완료)
     *    근거라 비우면 진행상태가 바뀐다. jin: *「그건 업로드 안 할 거니까. 앞으로 진행되는 것만 올라가서 다운이 된다」*.
     *    ⇒ 「슬래시가 있나」로 가른다. 존재 여부(`exists()`)는 발급 시점에만 본다(목록은 S3 를 안 두드린다).
     */
    public function storedDocumentPath(string $column): ?string
    {
        $value = $this->{$column};

        return (is_string($value) && str_contains($value, '/')) ? $value : null;
    }

    /**
     * ssancar.com 바이어 포털 — **서류함이 열렸나.** 열렸으면 null, 아니면 그 사유.
     *
     * 🔑 jin 2026-08-27: *"운항중 뱃지가 달리면 서류작업이 B/L 빼고 전부 완료"*
     *    ⇒ **서류함 4종이 한 시점에 같이 열린다.** 서류별로 다른 문을 만들지 말 것.
     *
     * ⚠️ **`sailing_status`(운항중/도착)로 판정하면 ETA 가 지나는 순간 닫힌다.**
     *    바이어가 서류를 제일 필요로 하는 때가 **도착 직후 수입통관**이라 거꾸로다.
     *    **뱃지가 붙은 조건**(`sailing_phase !== null` = 선적일·ETA 둘 다 있음)으로 본다 —
     *    한 번 열리면 도착해도 닫히지 않는다.
     *
     * ⚠️ 알려진 함정 — `sailing_phase` 는 **선적일이 미래여도 ETA 만 채워지면 값이 생긴다**
     *    (실측 CIG 61대 중 4대). 서류 공개 기준으로는 관대한 쪽이라 그대로 둔다.
     *    「실제 출항」이 필요한 판정(화물추적)은 `shipping_date` 를 따로 본다.
     */
    public function portalDocumentsBlocker(): ?string
    {
        if (blank($this->buyer_id)) {
            return 'no_buyer';   // 바이어 미정(투기 매입) — 어느 바이어에게도 발행하지 않는다
        }

        return $this->sailing_phase === null ? 'not_sailing' : null;
    }

    /**
     * ssancar.com 바이어 포털 — **통관 SET 을 낼 수 있나.** 낼 수 있으면 null, 못 내면 그 사유.
     *
     * 🔑 **판정은 여기 한 곳뿐이다.** 목록 응답의 `can_download_clearance_set` 와 실제 다운로드
     *    엔드포인트가 **같은 값을 읽는다.** 조건을 옮겨 적으면 「버튼은 뜨는데 받으면 거절」이 된다
     *    (SKILLS §8 #44 — ssancar 협업에서 같은 형태가 다섯 번 나왔다).
     *    ⚠️ 다운로드 시점에도 **다시 부른다** — 목록을 받은 뒤 차량이 조건에서 벗어날 수 있다(§8 #26).
     *
     * 조건 셋:
     *  ① **운항 단계 진입** — jin 2026-08-27: *"운항중 뱃지가 달리면 서류작업이 B/L 빼고 전부 완료"*.
     *     ⚠️ `sailing_status`(운항중/도착)로 판정하면 **ETA 가 지나는 순간 닫힌다.** 바이어가 서류를
     *        제일 필요로 하는 때가 **도착 직후 수입통관**이라 거꾸로다 → **뱃지가 붙은 조건**
     *        (`sailing_phase !== null` = 선적일·ETA 둘 다 있음)으로 본다.
     *  ② **필수 칸 충족** — 빈 서류 방어. jin 2026-08-18: *"내용이 빈 서류가 나오면 아무도 못 잡습니다"*.
     *     🔑 이건 ① 을 의심하는 게 아니다 — ① 이 참이면 **한 대도 안 막는다.**
     *        실제로 걸리는 집합 = **엑셀 import 과거 차량**(선적·통관이 끝난 상태로 적재되어 면장·B/L·ETA 는
     *        있는데 NICE 조회를 안 거쳐 제원이 비어 있다 — 2026-06-11 운영 실측 149대 중 147대 `nice_raw` NULL).
     *        jin 2026-08-27: *"과거 거는 바이어도 다운로드 할 이유가 없다"* ⇒ **막히는 것이 의도한 결과**다.
     *        ⚠️ 빈 채로 내보내면 말소증·등록증 시트가 **거의 백지인 채 관청 서식 모양**을 하고,
     *           그 시트엔 원본의 위·변조 확인 문구(car365.go.kr)까지 인쇄돼 있다.
     *  ③ **바이어가 정해져 있다** — 바이어 미정(투기 매입)은 어느 바이어에게도 발행하지 않는다.
     *
     * 🚫 여기에 「판매가 > 0」 같은 board 용 조건을 옮겨 붙이지 말 것 — 청중이 다르다.
     */
    /**
     * 편집 폼 신선도 지문 (jin 2026-10-02) — 패널을 연 뒤 누가 먼저 저장했는지 알아채는 기준.
     *   = 차량 updated_at + 판매잔금 행 id 목록 + 매입잔금 행 id 목록.
     * 패널 열 때(openEdit) 들고 있다가 저장 트랜잭션 안(행 잠금 뒤)에서 다시 계산해 대조한다 — 다르면 StaleFormException.
     * ⚠️ 관계 캐시가 아니라 **DB 를 다시 읽는다**(잠금 뒤의 값이어야 한다). raw update(refreshCaches·배치)는 updated_at 을
     *    안 건드리므로 야간 캐시 재계산은 옛 폼으로 안 보인다.
     */
    /**
     * 🧾 입금이 지워지거나 줄어 **미수가 되살아났으면** 확정 전 정산을 정리한다 (jin 2026-10-23, ssancarerp 67머3910).
     *
     * 정산은 「완납」이 계기로 생긴다. 그 뒤 입금 줄이 빠져 미수가 다시 생기면, 재무처리 화면은 확정 전 정산을 지웠지만
     * 차량 패널·채권관리에서 지울 땐 그대로 남아 **「미수인데 정산대기」** 가 됐다. 세 화면이 이 메서드 하나를 부른다.
     * 다시 완납되면 정산은 종전 계기(잔금 저장)로 새로 생긴다.
     *
     * 🚫 지우지 않는 것: 확정·지급된 정산(경고만 — `locked`) · **미수 예외 승인으로 만든 정산**(`gate_override_reason` —
     *    원래 미수가 있는 상태에서 사람이 승인해 만든 것이다).
     * ⚠️ 부르는 쪽은 「작업 전엔 미수 0, 작업 뒤 미수 > 0」일 때만 부른다 — 원래부터 미수가 있던 차의 정산은 건드리지 않는다.
     *
     * @return array{removed:int, locked:bool}
     */
    public function reconcileSettlementsAfterUnpaidRevived(): array
    {
        $v = $this->fresh();
        if (! $v || (float) $v->sale_unpaid_amount <= 0) {
            return ['removed' => 0, 'locked' => false];
        }
        $open = $v->settlements()->whereIn('settlement_status', ['pending', 'calculating'])->whereNull('gate_override_reason')->get();
        foreach ($open as $s) {
            AuditLog::recordChange($v, 'settlement_id', $s->id, null, 'settlement_removed_unpaid_revived');
            $s->delete();
        }

        return [
            'removed' => $open->count(),
            'locked' => $v->settlements()->whereIn('settlement_status', ['confirmed', 'paid'])->exists(),
        ];
    }

    public function editFingerprint(): string
    {
        $fp = FinalPayment::where('vehicle_id', $this->id)->orderBy('id')->pluck('id')->implode(',');
        $pbp = PurchaseBalancePayment::where('vehicle_id', $this->id)->orderBy('id')->pluck('id')->implode(',');
        $updated = self::query()->whereKey($this->id)->value('updated_at');

        return md5((string) $updated.'|'.$fp.'|'.$pbp);
    }

    public function clearanceSetBlocker(): ?string
    {
        // ①③ — 서류함 전체와 같은 문. 통관 SET 만의 조건이 아니므로 따로 둔다.
        if ($portal = $this->portalDocumentsBlocker()) {
            return $portal;
        }

        // ② 필수 칸 — 통관 SET 이 「빈 서식」이 되는 자리만 본다.
        if (blank($this->nice_reg_vin)) {
            return 'no_vin';                 // 차대번호 — 등록증·말소증·인보이스 전부가 쓴다
        }
        if (blank($this->brand) && blank($this->model_type)) {
            return 'no_car_name';            // 차명 — 등록증 ④ 차명 / 인보이스 Commodity
        }
        // 컨사이니 — 인보이스·팩킹·Travel Invoice 수취인.
        // ⚠️ `effective_consignee`(관계)를 쓰지 않는다 — 목록 응답이 262행을 도는데 관계를 건드리면
        //    차량마다 3쿼리가 붙는다. 폴백 **컬럼** 단일 출처로 본다(표시와 같은 우선순위).
        $hasConsignee = false;
        foreach (self::CONSIGNEE_FALLBACK_COLUMNS as $col) {
            $hasConsignee = $hasConsignee || filled($this->{$col});
        }
        if (! $hasConsignee) {
            return 'no_consignee';
        }
        // NICE 제원 — 안 채워지면 한글/영문등록증 두 시트가 통째로 빈다.
        if (blank($this->nice_reg_vehicle_form) || blank($this->nice_spec_displacement)) {
            return 'no_nice_spec';
        }

        return null;
    }

    /**
     * board 포털 차량 행의 공통 메타 (인계 2026-08-10) — **차량번호가 보이는 곳이면 같이 보인다**.
     *
     * 🔑 board 는 **정확히 이 세 키**를 읽는다(`vin`·`brand`·`model_type`). 이름을 바꾸면 board 는
     *    조용히 아무것도 안 그린다 — 그래서 emit 지점 6곳이 각자 배열을 짜지 않고 여기를 부른다.
     *    (같은 배열이 여러 곳에 복제되면 한 곳만 고쳤을 때 탭마다 다르게 보인다.)
     *
     * ⚠️ 값이 없으면 `null` — board 는 없는 값에 대시조차 안 그린다(각 필드 독립 degrade).
     *    그래서 car-erp 배포 전에 board 를 올려도 화면이 안 틀어진다.
     *
     * 🔒 `nice_reg_vin` 노출은 §3 PII 화이트리스트 판단을 거쳤다(2026-08-10):
     *    VIN 은 **차량 식별자이지 소유자 식별정보가 아니다**(⛔ 목록 = RRN·소유자명/주소·계좌·마진).
     *    암호화 대상도 아니고, 이 엔드포인트들은 전부 **영업 본인 차량 스코프**라 그 영업이 ERP
     *    기본정보 탭·선적서류에서 이미 보는 값이다. 노출면이 늘지 않는다.
     *    🚫 여기에 소유자·계좌 필드를 얹지 말 것 — 그 순간 판단 근거가 통째로 무너진다.
     */
    public static function portalMeta(?self $vehicle): array
    {
        return [
            'vin' => $vehicle?->nice_reg_vin,
            'brand' => $vehicle?->brand,
            'model_type' => $vehicle?->model_type,
        ];
    }

    /**
     * 위 accessor 와 **같은 판정을 SQL 로**. 둘이 갈리면 화면 카운트와 목록이 어긋난다
     * (가드 = `SailingStatusTest::test_scope_and_accessor_agree`).
     */
    /**
     * 차량 통합검색 **단일 출처** (2026-09-05 추출).
     *
     * 종전엔 이 조건이 차량관리 blade 안에 인라인으로 있었다. 새 화면(바이어 정산현황)이
     * 같은 검색을 필요로 하면서, 복사하면 두 벌이 되어 **한쪽만 고쳐지는** 형태가 된다
     * (SKILLS §8 #45 — 같은 SQL 식이 4곳에 복제돼 있던 그 부류). 그래서 여기로 옮겼다.
     *
     * 검색 대상 = 차량번호 · 브랜드 · 차종 · 소유자 · 수출신고번호 · 선박명 · 컨테이너번호 ·
     *            B/L번호 · 구입처 (+ 등기·운송장번호는 정규화형으로) / 차대번호는 별도 인자.
     *
     * ⚠️ 등기·운송장번호는 **정규화형**(대문자·기호 제거)으로 저장돼 있다 — 검색어도 같은 모양으로
     *    맞춰야 `ED-1054` 처럼 쳐도 찾힌다(안 맞추면 조용히 0건).
     * 🚫 새 검색 화면을 만들 때 조건을 옮겨 적지 말고 이 스코프를 부를 것.
     */
    public function scopeSearchAny(Builder $query, ?string $search = '', ?string $vin = ''): Builder
    {
        $hasSearch = SearchTerm::of($search) !== '';
        $hasVin = SearchTerm::of($vin) !== '';
        if (! $hasSearch && ! $hasVin) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($search, $vin, $hasSearch, $hasVin) {
            if ($hasSearch) {
                $q->where('vehicle_number', 'like', SearchTerm::like($search))
                    ->orWhere('item_name', 'like', SearchTerm::like($search))         // 🧩 품목명(부품 · 기타)
                    ->orWhere('brand', 'like', SearchTerm::like($search))
                    ->orWhere('model_type', 'like', SearchTerm::like($search))
                    ->orWhere('nice_reg_owner_name', 'like', SearchTerm::like($search))
                    ->orWhere('export_declaration_number', 'like', SearchTerm::like($search))
                    ->orWhere('vessel_name', 'like', SearchTerm::like($search))       // 선박명(VSL)
                    ->orWhere('container_number', 'like', SearchTerm::like($search))  // 컨테이너번호
                    ->orWhere('bl_number', 'like', SearchTerm::like($search))         // B/L 번호
                    ->orWhere('purchase_from', 'like', SearchTerm::like($search))     // 구입처(매입처)
                    ->orWhere('remitter_name', 'like', SearchTerm::like($search));    // 송금인 이름(2026-11 ②) — ID 는 암호화라 검색 불가

                if ($shipNo = VehicleShipment::normalizeTrackingNo($search)) {
                    $q->orWhere('ems_tracking_no_cache', 'like', "%{$shipNo}%")
                        ->orWhere('dhl_tracking_no_cache', 'like', "%{$shipNo}%");
                }
            }
            if ($hasVin) {
                $q->orWhere('nice_reg_vin', 'like', SearchTerm::like($vin));   // 차대번호(끝 6자리 등)
            }
        });
    }

    /**
     * 🚢 운항 pill 전용 제외 — 「거래완료 + 2차 정산 마감」은 끝난 일이다 (jin 2026-09-10).
     *
     * 왜 필요했나 — ssancarerp 소급 적재(3,839대)가 선적일·ETA 를 전부 들고 들어왔다.
     * `scopeSailing` 은 **진행상태를 일부러 안 보는** 설계(2026-08-09)라 그 과거분이 그대로
     * 「도착예정」으로 쓸렸다 — 실측 3,883 / 전체 4,793 = **81%**. pill 이 사실상 「과거 전체」가 됐다.
     *
     * ⏳ **시간이 지나면 저절로 줄어든다** — 2차가 닫히는 순간 빠진다. 고정 목록이 아니라
     *    「아직 안 끝난 배」만 남는 구조다(실측 적용 후 580 대, 그중 337 대가 2차 미마감).
     *
     * 🚫 **`scopeSailing`·`sailing_status` 를 좁히지 않는다.** 그 값은 ssancar.com 포털과 board 가
     *    그대로 받아 화면을 그리고(`PortalVehicleController` · `InternalPortalController`),
     *    `SailingStatusTest::test_scope_and_accessor_agree` 가 scope↔accessor 일치를 박아둔다.
     *    ⇒ **차량관리 목록·pill 카운트·그 목록의 엑셀만** 이걸 덧붙인다(「매입중」과 같은 형태).
     *
     * ⚠️ 조건을 「2차 마감」 하나로 줄이지 않는다 — 지금은 마감된 차가 전부 거래완료라
     *    결과가 같지만(실측 3,303 동일), 나중에 거래완료가 아닌 차에 마감된 정산이 생기면
     *    그건 아직 배 위에 있는 차다. 둘 다 보는 게 뜻에 맞는다.
     */
    public function scopeExcludeClosedDeals(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('progress_status_cache', '!=', '거래완료')
            ->orWhereNull('progress_status_cache')   // 판정 불가 — 숨기지 않는다
            ->orWhereDoesntHave('settlements', fn ($s) => $s->where('secondary_status', 'closed')));
    }

    public function scopeSailing(Builder $query, string $phase): Builder
    {
        // ⚠️ 경계는 '오늘 23:59:59' 로 잡는다 — SQLite 는 date 컬럼을 'Y-m-d 00:00:00' 로 저장해서
        //    `eta_date <= '2026-08-09'` 가 오늘 도착 건을 **놓친다**(문자열 비교라 00:00:00 이 더 큼).
        //    whereDate() 는 인덱스를 죽이므로 범위 비교를 쓴다(export 컨트롤러와 같은 관례).
        $endOfToday = now()->toDateString().' 23:59:59';

        return $query->whereNotNull('shipping_date')
            ->where('shipping_date', '<=', $endOfToday)   // 미래 선적일 = 아직 안 떠남(2026-11-15)
            ->whereNotNull('eta_date')
            ->when($phase === 'in_transit', fn ($q) => $q->where('eta_date', '>', $endOfToday))
            ->when($phase === 'arrived', fn ($q) => $q->where('eta_date', '<=', $endOfToday));
    }

    /**
     * 🏁 재고 「거래완료」 분류 (jin 2026-10-20 B안, board 포털 재고 탭) = 거래완료 AND 지금 운항중 아님 AND 매입취소 아님.
     *   출고일과 **무관** — 출고일 없는 거래완료 차가 재고 4분류 어디에도 안 뜨던 빈틈을 닫는다.
     *   운항중(배 위)인 거래완료 차는 「출고완료」에 남는다(움직이는 차가 거래완료에 묻히지 않게).
     *   매입취소로 끝난 차는 판매·선적이 실제로 없었으므로 뺀다(jin «추천대로»).
     *   🚫 조건을 옮겨 적지 말 것 — 출고완료(scopeInventoryShippedOut)가 이 집합의 여집합을 쓴다.
     */
    public function scopeInventoryCompleted(Builder $query): Builder
    {
        $endOfToday = now()->toDateString().' 23:59:59';   // scopeSailing('in_transit') 와 같은 경계

        return $query->cars()   // 🧩 품목은 재고가 아니다(「다 받음」이 거래완료로 저장된다)
            ->where('progress_status_cache', '거래완료')
            ->where('cancel_status', self::CANCEL_NONE)
            ->where(fn ($q) => $q->whereNull('shipping_date')->orWhereNull('eta_date')->orWhere('eta_date', '<=', $endOfToday)
                ->orWhere('shipping_date', '>', $endOfToday));   // 미래 선적일 = 운항중 아님(2026-11-15)
    }

    /**
     * 🚚 재고 「출고완료」 분류 (2026-10-20 B안) = 출고일 있음 AND 「거래완료」 분류가 아님.
     *   = 거래완료 아닌(또는 진행상태 NULL) 출고차 + 운항중인 거래완료 출고차 + 출고일 있는 매입취소 차.
     *   ⚠️ NULL 안전하게 풀어 쓴다 — `NOT(cache='거래완료' AND …)` 는 cache NULL 에서 NULL 이 되어 행이 빠진다.
     */
    public function scopeInventoryShippedOut(Builder $query): Builder
    {
        $endOfToday = now()->toDateString().' 23:59:59';

        return $query->leftStock()
            ->where(fn ($q) => $q->whereNull('progress_status_cache')
                ->orWhere('progress_status_cache', '!=', '거래완료')
                ->orWhere('cancel_status', '!=', self::CANCEL_NONE)
                ->orWhere(fn ($q2) => $q2->whereNotNull('shipping_date')->where('shipping_date', '<=', $endOfToday)->whereNotNull('eta_date')->where('eta_date', '>', $endOfToday)));
    }

    /**
     * 🚚 **재고 관점 「나갔나」** (jin 2026-10-29 (가)) = 출고일 있음 **또는 선적일이 오늘 이전**.
     *
     *   출고일 자동 채움은 「거래완료가 되는 순간」(B/L 파일·FOB포워더 완납)에만 돌아서, 통관완료까지 가고
     *   B/L 파일을 안 올리는 차는 **떠났는데 영원히 재고**였다(10-29 실측 ssancarerp 857 · heymanerp 38 · karabaerp 7 —
     *   9월 「선적후 미수 0」과 같은 뿌리, §8 #97). 미수의 `departed()` 가 쓰는 신호 중 **선적일**만 가져온다 —
     *   B/L 발행일·B/L 파일은 거래완료라 재고 스코프가 이미 뺀다. 미래 선적일(배 예약)은 아직 안 나간 것.
     *   🚫 출고일 데이터는 안 건드린다(매입 등록 락 pivot = 출고일, SKILLS §13 박스) — 판정만 넓힌다.
     *   `scopeInStock`·`scopeInventoryShippedOut`·재고 화면 출고완료 탭이 전부 이 둘을 쓴다 — 조건을 옮겨 적지 말 것(§8 #44).
     */
    public function scopeLeftStock(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q
            ->whereNotNull('warehouse_out_date')
            ->orWhere('shipping_date', '<=', self::departedDateBoundary()));
    }

    /** `scopeLeftStock` 의 여집합 — 출고일 없음 AND (선적일 없음 OR 미래). */
    public function scopeStillInYard(Builder $query): Builder
    {
        return $query->whereNull('warehouse_out_date')
            ->where(fn ($q) => $q->whereNull('shipping_date')->orWhere('shipping_date', '>', self::departedDateBoundary()));
    }

    /**
     * 재고 (jin 2026-07-09) = 매입 완납(입고됨) AND 출고일 없음 AND 거래완료 아님.
     *   🔀 2026-10-29 (jin (가)) — 「출고일 없음」이 「아직 안 나감」(`stillInYard`: 출고일 없음 AND 선적일 없거나 미래)으로 넓어졌다.
     *   미완납 = 입고 전(제외) / 출고일 찍힘 = 출고됨(제외).
     *   거래완료(출항) = 출고일 미입력이어도 제외 (jin 2026-07-23) — 거래완료는 확실히 나간 것.
     *     선적중 등 그 외 진행상태는 미출고면 재고 잔존(진행상태 무관 원칙 유지, 거래완료만 예외).
     *     progress_status_cache NULL 은 판정 불가라 재고 잔존(orWhereNull).
     *   매입 미지급 식은 scopeAction('purchase_unpaid') 와 동일 단일 출처(≤ 0 반전).
     */
    /**
     * 매입 미지급 SQL 식 — **단일 출처**. 확정 PBP(payment_date 도래 + confirmed_at) 기준으로
     * `매입가 + 매도비 − 지급합` 을 계산한다. `getPurchaseUnpaidAmountAttribute` 와 정합(SKILLS §13).
     *
     * ⚠️ 이 식을 복사해 쓰지 말 것 — 2026-08-09 기준 이미 4곳에 같은 문자열이 퍼져 있었고,
     *    한 곳만 고치면 화면마다 숫자가 갈린다(회사이익 공식이 3곳에 복제됐던 사고와 같은 형태).
     *    부호만 바꿔 쓴다: 미지급 있음 `> 0` / 완납 `<= 0`.
     * CAST AS SIGNED — BIGINT UNSIGNED underflow 방지(환불·선지급 케이스).
     */
    public static function purchaseUnpaidRawExpr(): string
    {
        return '(CAST(purchase_price AS SIGNED) + CAST(selling_fee AS SIGNED)
                         - COALESCE((SELECT SUM(amount) FROM purchase_balance_payments
                                      WHERE vehicle_id = vehicles.id
                                      AND payment_date IS NOT NULL AND payment_date <= ?
                                      AND confirmed_at IS NOT NULL), 0))';
    }

    /**
     * 지급대기 (jin 2026-08-09) — **매입 대금이 남은 차 = 입고 전**. 재고관리 화면의 첫 탭.
     *
     * `inStock()` 에서 매입완납 조건 하나만 뒤집은 것이라 재고와 **정확히 배타적**이고,
     * 둘을 합치면 "출고 전 매입차 전체"가 된다. 지급을 마치는 순간 여기서 빠져 재고로 넘어간다.
     *
     * 왜 필요한가: board 포털이 「매입내역」(전량조회)을 재고 3분류로 대체하는데,
     * **[입금요청]을 보낼 차량이 정확히 이 집합**이라 재고에만 있으면 버튼을 달 곳이 없다.
     * ERP 에서도 그동안 이 차들은 차량관리 필터로만 볼 수 있었다 — 재고 생애주기의 앞 칸을 채운다.
     */
    /**
     * 🎯 진행상태 단계 필터 — **단일 출처** (jin 2026-09-10).
     *
     * 다른 단계는 캐시 컬럼과 정확히 일치한다. 「매입중」만 넓다 —
     * **매입 잔금이 남은 차는 판매중·선적완료여도 매입중**이다.
     * jin: *"매입중이 붙은 건 앞에 어떤 게 붙어있든 상관없이 매입중에 전부 떠줘야 맞다"*.
     * 실측 heymanerp: 미지급 30대 중 26대(87%)가 그 상태라, 좁은 정의로는 대부분이 빠졌다.
     *
     * ⚠️ **순수 확대다** — `progress_status_cache='매입중'` 인 차는 미지급이 0 이어도(매입가 미입력 등)
     *    그대로 남는다. 조건을 「미지급>0」 하나로 바꾸면 기존에 보이던 차가 조용히 사라진다(§8 #55).
     *
     * 🚨 **그 대가 = 파이프라인 합계가 전체 대수를 넘는다.** 한 차가 「선적완료」이면서 「매입중」이다.
     *    대시보드 카운트도 이 스코프를 쓰므로 숫자와 목록은 일치하지만, 단계 합이 총 대수와 다르다.
     *    jin 이 그 대가를 알고 고른 동작이다 — 「분포」가 아니라 「할 일이 남았나」로 읽는다.
     *
     * 🚫 조건을 화면에 옮겨 적지 말 것 — 차량관리 필터·업무 대시보드·관리자 대시보드 셋이 이걸 쓴다.
     */
    public function scopeProgressStage(Builder $q, string $status): Builder
    {
        // 📄 「말소완료」도 넓다 (jin 2026-10-19) — **말소일이 찍힌 차는 판매중~거래완료여도 말소완료**에 함께 나온다.
        //   말소 뒤 서류 준비를 하려면 판매중·판매완료로 따로 찾아 들어가야 했고, 거기엔 말소 안 된 차가 섞여 있었다.
        //   순수 확대 — 캐시가 말소완료인 차는 그대로 남는다. 🚫 거래완료는 뺀다(jin «거래완료는 빼줘» — 서류 준비 대상이 아니다).
        //   실측 ssancarerp 9대 → 약 1,300대(거래완료 3,911 제외).
        if ($status === '말소완료') {
            return $q->where(fn ($q2) => $q2
                ->where('progress_status_cache', '말소완료')
                ->orWhere(fn ($q3) => $q3->whereNotNull('deregistration_date')->where('progress_status_cache', '!=', '거래완료')));
        }
        if ($status !== '매입중') {
            return $q->where('progress_status_cache', $status);
        }

        return $q->where(fn ($q2) => $q2
            ->where('progress_status_cache', '매입중')
            ->orWhere(fn ($q3) => $q3
                ->where('purchase_price', '>', 0)
                ->whereRaw(self::purchaseUnpaidRawExpr().' > 0', [now()->toDateString()])));
    }

    /**
     * 진행상태 제외 필터 — `scopeProgressStage` 의 반대. 「매입중」의 넓은 뜻을 그대로 뒤집는다.
     *
     * 🧭 포함만 넓히고 제외를 안 넓히면 「매입중을 빼고 본다」에 선적완료+매입 미지급 차가 남아
     *    같은 pill 이 방향에 따라 다른 뜻이 된다.
     */
    public function scopeNotProgressStages(Builder $q, array $statuses): Builder
    {
        $plain = array_values(array_diff($statuses, ['매입중', '말소완료']));
        if ($plain !== []) {
            $q->whereNotIn('progress_status_cache', $plain);
        }
        if (in_array('말소완료', $statuses, true)) {
            $q->where(fn ($q2) => $q2->where('progress_status_cache', '!=', '말소완료')->orWhereNull('progress_status_cache'))
                ->where(fn ($q2) => $q2->whereNull('deregistration_date')->orWhere('progress_status_cache', '거래완료'));
        }
        if (in_array('매입중', $statuses, true)) {
            $q->where('progress_status_cache', '!=', '매입중')
                ->where(fn ($q2) => $q2
                    ->where('purchase_price', '<=', 0)
                    ->orWhereRaw(self::purchaseUnpaidRawExpr().' <= 0', [now()->toDateString()]));
        }

        return $q;
    }

    public function scopeAwaitingPurchasePayment($query)
    {
        // 🧩 품목은 재고 화면(「지급대기」 탭 포함)에 안 나온다 — 품목의 매입 미지급은 돈 큐(`action('purchase_unpaid')`) · 재무 처리 · 자금보고에서 본다.
        return $query->cars()
            ->where('purchase_price', '>', 0)
            ->whereNull('warehouse_out_date')
            ->where(function ($q) {
                $q->where('progress_status_cache', '!=', '거래완료')
                    ->orWhereNull('progress_status_cache');
            })
            ->where('cancel_status', self::CANCEL_NONE)   // 취소된 매입은 입고될 일이 없다 (2026-09-09)
            ->whereRaw(self::purchaseUnpaidRawExpr().' > 0', [now()->toDateString()]);
    }

    public function scopeInStock($query)
    {
        // 🧩 품목은 재고가 아니다 — generalStock · preShippingStock · 일반재고 상한 · board 재고 탭이 전부 이 스코프를 품고 있어 같이 빠진다.
        return $query->cars()
            ->where('purchase_price', '>', 0)
            // 🚫 매입취소 차는 우리 재고가 아니다 (jin 2026-09-09). generalStock·preShippingStock ·
            //    board 포털 미러가 전부 이 스코프를 품고 있어 한 줄로 따라온다(§8 #44).
            //    ⚠️ 청산가치의 「재고」는 **다른 함수**다(CapitalStatusService::inventoryKrw — 선적일 기준).
            //       거기도 같은 제외가 들어가 있다.
            ->where('cancel_status', self::CANCEL_NONE)
            ->stillInYard()
            ->where(function ($q) {
                $q->where('progress_status_cache', '!=', '거래완료')
                    ->orWhereNull('progress_status_cache');
            })
            ->whereRaw(self::purchaseUnpaidRawExpr().' <= 0', [now()->toDateString()]);
    }

    // ── Computed: 채권기준금액 (판매합계 — 통화 단위) ───────────────
    public function getSaleTotalAmountAttribute(): float
    {
        return (float) (
            $this->sale_price + $this->transport_fee + $this->sale_other_costs
            + $this->commission + $this->auto_loading - $this->tax_dc
        );
    }

    /**
     * 면장금액(수출신고 금액)이 자동 추종하는 기준액 — **단일 출처** (jin 2026-08-27).
     *
     * 총판매가에서 **기타 판매비용을 뺀** 값이다. 총판매가와 한 글자 차이지만 뜻이 다르다:
     *   총판매가   = 바이어에게 **받을 돈** (미수 분모)
     *   면장 기준액 = 세관에 신고하는 **물건 값**
     *
     * B/L 재발급 수수료처럼 완납 뒤에 생기는 비용을 기타 판매비용에 넣으면 「받을 돈」은 늘어야 하지만
     * **이미 신고한 면장 금액은 그대로여야 한다**(jin). 그래서 그 항목만 뺀다.
     * 운임비는 CIF 신고에 들어가므로 **그대로 둔다**.
     *
     * 🚫 이 계산을 옮겨 적지 말 것 — 저장 훅과 `vehicles:sync-declaration-amount` 가 같이 쓴다.
     *    갈리면 저장할 때와 보정 커맨드가 서로 다른 값을 넣어 매번 되돌린다.
     */
    public function getDeclarationBaseAmountAttribute(): float
    {
        return (float) $this->sale_total_amount - (float) ($this->sale_other_costs ?? 0);
    }

    // ── Computed: 미납 비율 (게이지·판매탭 % 표시용, 0~1 또는 null) ──
    // 분자 = sale_unpaid_amount (KPI·채권관리와 동일 출처)
    // 분모 = sale_total_amount
    // sale_total_amount <= 0 (매입중·말소완료 등 판매 전) → null = 게이지 미표시
    public function getUnpaidRatioAttribute(): ?float
    {
        $total = (float) $this->sale_total_amount;
        if ($total <= 0) {
            return null;
        }
        // 1단위 미만 외화 잔차는 sale_unpaid_amount 단일 출처에서 이미 0 스냅됨 (§13).
        $unpaid = (float) $this->sale_unpaid_amount;
        if ($unpaid <= 0) {
            return 0.0;
        }

        return max(0.0, min(1.0, $unpaid / $total));
    }

    /**
     * 집계 판매총액(KRW) — 미수율의 **분모**. SKILLS §13 「집계 미수율」 규칙.
     *   Σ (sale_total_amount × 환율)  ← sale_price 가 아니라 **판매총액**(부대비용 포함)
     *   환율 미입력 외화(캐시 null)는 제외 — 분자와 같은 기준이어야 비율이 안 왜곡된다.
     *
     * ℹ️ **현재 호출처 0** (jin 2026-08-20). 대표 알림톡이 유일한 소비자였는데, 그 % 가
     *   「미수 총액 대비 구성비」로 바뀌면서 이 분모를 안 쓰게 됐다. 같은 개념(= 미수 차량끼리의 비율)은
     *   채권관리 KPI 「미납률」로 살아 있다(`receivables/index` `default_ratio_pct`).
     *   ⚠️ 지우지 않은 이유 = §13 의 참조 구현이고, 통화 필터가 없는 집계에서 재사용 가치가 있어서다.
     *   다시 쓸 땐 화면의 미납률과 **같은 값이 나오는지** 먼저 확인할 것 — 두 벌로 갈리면 SKILLS §8 #45 다.
     *
     * @param  Builder  $query
     */
    public static function aggregateSaleTotalKrw($query): int
    {
        $denom = 0.0;

        foreach ((clone $query)->get() as $v) {
            if ($v->sale_unpaid_amount_krw_cache === null) {
                continue;
            }
            $total = (float) $v->sale_total_amount;
            $denom += $v->currency === 'KRW' ? $total : $total * (float) ($v->exchange_rate ?: 0);
        }

        return (int) round($denom);
    }

    /** 집계 미수액(KRW) — 미수율의 **분자**. 환율 미입력(null)은 SUM 에서 자동 제외된다. */
    public static function aggregateUnpaidKrw($query): int
    {
        return (int) (clone $query)->sum('sale_unpaid_amount_krw_cache');
    }

    /**
     * 집계 미수율 % (KRW 기준, 0~100) — 여러 대를 묶어서 볼 때. 대상 없으면 null.
     * 단일 차량이면 이걸 쓰지 말고 `unpaid_ratio` accessor 를 쓸 것.
     *
     * ⚠️ `$denominatorKrw` 를 주면 **그 분모로** 계산한다 — 여러 그룹의 비율을 나란히 보여줄 때
     *    분모를 통일하기 위한 것이다. 통일하지 않으면 그룹마다 모수가 달라 **더할 수 없는 숫자**가 되는데,
     *    나란히 놓이면 사람은 자연히 더해서 읽는다(jin 2026-08-06 — 선적전 31% + 선적후 60% = 91% 로 오독).
     *    같은 분모를 주면 각 % 의 합이 곧 전체 미수율이 되어 그 오독이 정답이 된다.
     *
     * @param  Builder  $query
     * @param  int|null  $denominatorKrw  공유 분모. null 이면 그 쿼리 자체의 판매총액.
     */
    public static function aggregateUnpaidRatioPct($query, ?int $denominatorKrw = null): ?float
    {
        $denom = $denominatorKrw ?? self::aggregateSaleTotalKrw($query);

        return $denom > 0 ? round(self::aggregateUnpaidKrw($query) / $denom * 100, 1) : null;
    }

    // ── Computed: 미납액 원화 환산 (KPI 합산용) ─────────────────────
    public function getSaleUnpaidAmountKrwAttribute(): ?float
    {
        $unpaid = $this->sale_unpaid_amount;
        if ($this->currency === 'KRW') {
            return (float) $unpaid;
        }
        if (! $this->exchange_rate) {
            return null;
        }

        return (float) ($unpaid * $this->exchange_rate);
    }

    /**
     * Computed 채권 위험도. DB 컬럼 receivable_risk와는 다른 이름으로
     * 구분 — 컬럼은 캐시(SQL 필터용), 이건 실시간 계산값.
     *
     * 코드: safe / caution / danger / critical / none
     */
    /**
     * 결제대기(grace) 유예 일수 기본값 — 선적 전 미수는 판매일+이 일수 지나야 채권 (jin 2026-07-06 A안).
     * ⚠️ 실제 판정은 Setting::graceDays()(super 조정, 회사별). 이 상수는 기본값 참조용(2026-07-20).
     */
    public const RECEIVABLE_GRACE_DAYS = 10;

    /** 보증금 매입 바이어 입금 독촉 알림 — 도장 후 N일부터 독촉(영업·관리), M일 초과 시 대표 처분요청 (2026-07-23, jin). */
    public const DEPOSIT_CASH_DUE_DAYS = 5;

    public const DEPOSIT_CASH_OVERDUE_DAYS = 10;

    /**
     * 📅 **판매 후 며칠 지났나** — 채권 화면과 위험도 등급이 **같은 숫자**를 쓰게 하는 단일 출처.
     *
     * 기준일이 판매일인 이유(jin 2026-09-14 실측):
     *   등록일 = 2026-08-28 일괄 적재로 **전부 최근**(최장 17일)이 되어 시계가 지워졌다
     *   매입 완납일 = 확정 잔금 행이 있어야 생겨 **152/289 만 값이 있다**(빈 차가 조용히 빠진다)
     *   판매일 = **100% 존재**(판매가가 있으면 DB 제약이 판매일을 강제한다 — §8 #25)
     *
     * 🚫 화면에서 날짜를 다시 빼지 말 것 — 갈리면 「90일인데 왜 아직 주의야?」가 된다.
     * ⚠️ Carbon 3 의 `diffInDays` 는 **부호가 있다**(§8 #34) — 기준→대상 방향으로 쓴다.
     *    판매일이 미래인 행(오입력)은 음수가 나오는데 **그대로 보여준다**(0 으로 눕히면 오입력이 숨는다).
     */
    public function getDaysSinceSaleAttribute(): ?int
    {
        return $this->sale_date
            ? (int) $this->sale_date->copy()->startOfDay()->diffInDays(now()->startOfDay())
            : null;
    }

    public function getReceivableRiskComputedAttribute(): string
    {
        $total = $this->sale_total_amount;
        if ($total <= 0) {
            return 'none';
        }

        $unpaid = $this->sale_unpaid_amount;

        if ($unpaid <= 0) {
            return 'safe';
        }

        // ① 받을 수단이 사라진 것 — B/L(화물인도권)을 넘겼거나 배가 **이미 도착**했다.
        //    도착하면 바이어가 차를 찾아가므로 지렛대가 없다. jin: 「진짜 심각한 건 배가 도착인데 돈을 안 받은 것」.
        if ($this->bl_document || $this->hasArrived()) {
            return 'critical';
        }

        // 🚨 「떠났나」는 반드시 isDeparted() 단일 출처를 쓸 것 — 조건을 옮겨 적지 말 것(§8 #97-B).
        $departed = $this->isDeparted();

        /*
         * ② 떠났는데 **선적 진입 게이트 미달** — 입금이 덜 된 채 나간 차다.
         *
         * 🔑 임계는 **바이어별 재정의를 존중**한다(`LockThresholdResolver`). 처음엔 전역값을 쓰려 했는데
         *    기존 가드(`BuyerLockThresholdTest::no code bypasses the resolver`)가 잡았고, 그게 옳다 —
         *    바이어에게 **승인된 완화**로 나간 차는 jin 이 말한 「60%에 맞지 않게 **우회**」가 아니다.
         *    전역값을 쓰면 그 차가 억울하게 「위험」이 된다.
         * ⚠️ 그 대신 `$this->buyer` 를 탄다 — **재계산 명령은 buyer 를 eager load** 해야 N+1 이 안 된다
         *    (`RebuildVehicleCaches` 에 넣어 뒀다). 저장 훅은 1대라 무관하다.
         */
        if ($departed && ($unpaid / $total) > LockThresholdResolver::threshold($this->buyer, 'shipping_entry')) {
            return 'danger';
        }

        // ③ **아직 안 나갔는데 너무 오래됐다.** 보통 선적 전후로 돈을 거의 다 받으므로
        //    미출고가 길어지는 것 자체가 비정상이다(jin 2026-09-14). 기준일 = 판매일.
        // 🚫 여기서 날짜를 다시 빼지 말 것 — 화면(채권 목록 「경과일」)과 **같은 출처**여야 한다.
        $soldDaysAgo = $this->days_since_sale;

        if (! $departed && $soldDaysAgo !== null && $soldDaysAgo >= Setting::receivableStaleDays()) {
            return 'danger';
        }

        // ④ 결제대기 유예 (jin 2026-07-06 A안) — 아직 안 떠났고 판매 후 유예일 이내면 채권이 아니다.
        //    ⚠️ 캐시 컬럼이라 시간 경과는 야간 rebuild(05:00)로 flip 된다.
        if (! $departed && $this->sale_date
            && $this->sale_date->copy()->addDays(Setting::graceDays())->startOfDay()->isFuture()) {
            return 'grace';
        }

        return 'caution';
    }

    /**
     * UI 라벨 (한국어). 캐시된 receivable_risk 컬럼을 사용.
     */
    public function getReceivableRiskLabelAttribute(): string
    {
        return match ($this->receivable_risk) {
            'grace' => '결제대기',
            'safe' => '안전',
            'caution' => '주의',
            'danger' => '위험',
            'critical' => '심각',
            default => '-',
        };
    }

    /**
     * 대시보드 카드 카운트와 vehicles 목록 SQL where를 동일 헬퍼로 통일.
     * SKILLS.md §9 100% 일치 원칙. Laravel local scope — `Vehicle::action('foo')` 또는
     * `$query->action('foo')`로 체이닝. 호출자에서 salesman_id·채널·날짜 등 추가 필터 자유 chain.
     *
     * 14 액션 (영업 5 / 통관 7 / 정산 5) + 관리자 2 = 16 케이스.
     * 큐 16 — 채널 단순화 후 sales_channel='export' 격리는 enum 단일값으로 자동 보장 (where 불필요).
     *
     * 주의: `clearance_needed`(영업 라벨) ≡ `clearance_request_needed`(통관 라벨),
     *      `dhl_needed`(영업) ≡ `dhl_dispatch_needed`(통관)는 동일 SQL이고 라벨만 다름.
     *      role별 화면에서 맥락에 맞는 라벨 노출을 위해 의도적으로 별도 키 유지 — 통합 금지.
     */
    public function scopeAction(Builder $q, string $action): Builder
    {
        // active 한정 액션: progress_status_cache != '거래완료' (v2·v3 호환 단일 출처)
        // 정산 액션 중 settlement_*·receivable_risk는 거래완료·잔여 미수금 대상이라 active 제외
        // 안건 J 본격 (2026-05-20) — dhl_request=false 직접 참조 폐기. v2/v3 cascade 결과가 progress_status_cache 에 string 저장됨.
        $activeOnly = [
            'purchase_unpaid', 'sale_unpaid', 'clearance_needed', 'shipping_needed', 'dhl_needed',
            'deregistration_needed', 'purchase_balance_due',
            'clearance_request_needed', 'clearance_info_missing', 'forwarding_missing',
            'export_declaration_upload_needed', 'shipping_process_needed', 'bl_upload_needed', 'dhl_dispatch_needed',
            'exchange_rate_missing', 'clearance_stuck',
            // 2026-06-18 ETA 영구 알람 — 알람 생성/자동해소 + 보정 섹션 (단일출처)
            'eta_clearance_reminder', 'eta_missing',
            // item 6 (2026-07-07) 서류마감 임박 알람 — 거래완료 시 자동해소
            'document_deadline_reminder',
            // 2026-05-20 #1 피드백 — 수출통관 후보 차량 (말소 대기 + 통관 준비 합집합)
            'clearance_candidates',
            // receivable_* 액션은 active 제한 X — 거래완료 차량도 미수금 가능 (위험도는 단계 무관)
        ];
        if (in_array($action, $activeOnly, true)) {
            // 💸 돈 큐는 매입취소 차를 진행상태와 무관하게 남긴다 — 「취소완료」가 거래완료로 계산되기 시작했는데
            //    (2026-10-16 cascade) 딜러 대금 미지급·위약금은 그대로 재무가 봐야 할 돈이다(jin 2026-09-09).
            //    단계 큐는 어차피 NOT_FOR_CANCELLED 로 빠지므로 이 예외는 돈 큐에만 실효가 있다.
            $moneyQueue = in_array($action, ['purchase_unpaid', 'sale_unpaid', 'purchase_balance_due', 'exchange_rate_missing'], true);
            // 🧩 품목도 돈 큐에서는 진행상태와 무관하게 남긴다 — 품목의 「거래완료」는 판매 대금을 다 받았다는 뜻일 뿐이라
            //    구입처에 줄 돈이 남았으면 매입 미지급에 계속 보여야 한다(차량은 거래완료면 돈 큐에서 빠진다).
            $q->where(fn ($q2) => $q2
                ->where('progress_status_cache', '!=', '거래완료')
                ->orWhereNull('progress_status_cache')
                ->when($moneyQueue, fn ($m) => $m->orWhere('cancel_status', '!=', self::CANCEL_NONE)->orWhere('kind', self::KIND_ITEM)));
        }
        if (in_array($action, self::NOT_FOR_ITEMS, true)) {
            $q->cars();   // 🧩 품목 제외 — 위 NOT_FOR_ITEMS 주석
        }
        if (in_array($action, self::NOT_FOR_CANCELLED, true)) {
            // 🚫 매입취소 차량은 이 단계 큐에 안 들어간다 (jin 2026-09-09 — 아래 상수 주석 참조).
            //    `cancel_status` 는 NOT NULL DEFAULT 'none' 이라 이 한 줄로 충분하다
            //    (whereNotIn 을 쓰면 컬럼이 나중에 nullable 로 바뀌는 순간 전 행이 조용히 빠진다).
            $q->where('cancel_status', self::CANCEL_NONE);
        }
        if (in_array($action, self::NOT_FOR_DOMESTIC, true)) {
            // 🏠 내수(국내 판매) 차량은 수출 흐름 큐에 안 들어간다 (jin 2026-09-17 — 위 상수 주석).
            //    조건은 `scopeNotDomesticSale` 단일 출처다 — 옮겨 적지 말 것(§8 #44).
            $q->notDomesticSale();
        }

        return match ($action) {
            // ── 영업 role (5) ──
            /**
             * 💸 매입 미지급 **전량** (jin 2026-09-10) — 차량관리 「미지급 총액」 지표·클릭 필터 전용.
             *
             * `purchase_unpaid` 와 식은 같고 **범위만 다르다**: 그쪽은 $activeOnly 라 거래완료를 빼는
             * 「할일 큐」이고, 이쪽은 «지금 지급해야 할 돈 전부» 라 거래완료도 센다.
             * 실측 heymanerp: 미지급 30대 중 거래완료 2대·1,480만원 — 큐 기준으로 합치면 그만큼 빈다.
             *
             * 🔑 **합계와 클릭 필터가 이 한 곳을 같이 본다** — 화면의 숫자를 누르면 그 숫자를 만든 차가
             *    정확히 나온다(§9 의 「카운트 = 목록 where」 불변식). 조건을 옮겨 적지 말 것.
             * ⚠️ 매입취소도 포함한다(jin 2026-09-10 «화면 그대로») — NOT_FOR_CANCELLED 에 넣지 말 것.
             *    대신 화면이 「매입취소 N대 포함」을 꼬리로 밝힌다.
             */
            'purchase_unpaid_all' => $q
                ->where('purchase_price', '>', 0)
                ->whereRaw(self::purchaseUnpaidRawExpr().' > 0', [now()->toDateString()]),
            'purchase_unpaid' => $q
                ->where('purchase_price', '>', 0)
                // 큐 22-C-E (2026-05-20) — 2컬럼 DROP 후 단순화.
                // CAST AS SIGNED — BIGINT UNSIGNED underflow 방지 (환불·선지급 케이스).
                // 큐 20-B 분자 A안 — confirmed_at IS NOT NULL 가드 (재무 승인 우회 차단).
                // getPurchaseUnpaidAmountAttribute 와 정합 (SKILLS §13 분모 단일 출처).
                ->whereRaw(self::purchaseUnpaidRawExpr().' > 0', [now()->toDateString()]),
            // 매매상 잔금 10일 알림 (karaba) — 매매상 체크(is_dealer_purchase) + 계약금 입력 + 잔금 미납.
            //   is_dealer_purchase 는 karaba 만 채워 자연 격리. due_date = 계약금일+10 (scan 에서 산정).
            //   getPurchaseBalanceDueDaysAttribute 와 동일 조건(단일 출처). alarms:scan 이 생성/자동해소.
            //   (2026-07-22 Phase 1 — 트리거를 구 purchase_partner_type='매매상' 에서 체크박스로 이관.)
            'purchase_balance_due' => $q
                ->where('is_dealer_purchase', true)
                ->where('purchase_price', '>', 0)
                ->whereRaw(self::purchaseUnpaidRawExpr().' > 0', [now()->toDateString()])
                ->whereExists(function ($sub) {
                    $sub->select(DB::raw(1))->from('purchase_balance_payments')
                        ->whereColumn('purchase_balance_payments.vehicle_id', 'vehicles.id')
                        ->where('type', 'down')->where('amount', '>', 0)->whereNotNull('payment_date');
                }),
            'sale_unpaid' => $q
                ->where('sale_price', '>', 0)
                ->where(fn ($q2) => $q2
                    ->where('sale_unpaid_amount_krw_cache', '>', 0)
                    ->orWhereNull('sale_unpaid_amount_krw_cache'))
                // 결제대기 유예 — 선적 전(bl_loading_location 없음)은 판매일+10일 지난 것만 알림 대상.
                //   grace(유예 중)는 제외. 선적 후는 즉시. (scopeExcludeReceivableGrace 단일 출처)
                ->excludeReceivableGrace(),
            'clearance_needed' => $q->where('sale_price', '>', 0)
                ->whereNotNull('sale_unpaid_amount_krw_cache')
                ->where('sale_unpaid_amount_krw_cache', '<=', 0)
                ->whereNull('export_declaration_document'),
            'shipping_needed' => $q->whereNotNull('export_declaration_document')
                ->whereNull('bl_document'),
            'dhl_needed' => $q->whereNotNull('bl_document'),

            // 운임/인코텀즈 확정 대기 (jin 2026-07-09) — 완납이지만 운임 게이트에 막혀 정산 미생성.
            //   activeOnly 아님: 거래완료여도 운임 미확정이면 정산 안 떠서 여기 남아야 함.
            'freight_confirm_pending' => $q->awaitingFreightConfirm(),

            // 2026-05-20 사용자 요청 — 매입 완료(미지급 ≤ 0) AND 말소 미처리 차량.
            // canHandleDeregistration 사용자(영업·수출통관·관리·admin)의 액션 큐.
            // SQL은 scopeAction('purchase_unpaid') 미지급 식의 부호 반전 (≤ 0).
            'deregistration_needed' => $q->where('purchase_price', '>', 0)
                ->where(fn ($q2) => $q2->where('is_deregistered', false)
                    ->orWhereNull('deregistration_document'))
                // 큐 22-C-E (2026-05-20) — 2컬럼 DROP 후 단순화. purchase_unpaid 부호 반전.
                ->whereRaw(self::purchaseUnpaidRawExpr().' <= 0', [now()->toDateString()]),

            /*
             * 🗑️ **말소 필요(작업 대기)** — 위 큐 중 **완납 후 N일 경과분만** (jin 2026-09-14).
             *
             * jin: *「완납되고 D+2 일부터 말소중 토글에 솔팅될 수 있도록. 알림톡도 가긴 하지만
             *        화면에서 찾기가 어려움.」*
             *
             * 🚫 **진행상태(cascade)에 「말소중」을 새로 만들지 않았다**(jin 2026-09-14 「다」안).
             *    cascade 는 **판매가 말소보다 먼저**라, 팔린 차는 말소 단계가 아예 안 보인다
             *    (그래서 지금 「말소완료」로 보이는 차도 안 팔린 것뿐이다 — 실측 ssancarerp 29 · heymanerp 11).
             *    단계를 끼우면 실측 ssancarerp 306대 중 **3대**만 잡히고(나머지는 이미 판매 단계),
             *    말소를 판매 위로 올리면 **306대가 판매중·판매완료에서 통째로 빠져나가** 판매 통계가 흔들린다.
             *    ⇒ 「찾기 어렵다」만 푸는 **목록 필터**로 했다. 기존 숫자는 하나도 안 바뀐다.
             *
             * 🔑 **일수는 알림톡 설정을 그대로 읽는다**(`deregistrationDueDays()`).
             *    새 상수를 만들면 화면과 알림톡이 다른 날에 걸려 「알림은 왔는데 목록엔 없다」가 된다.
             */
            /*
             * ⚠️ **`DATE(...)` 로 감싸는 것이 필수다** — 안 감싸면 **경계에서 하루가 갈린다**(§8 #36).
             *    운영 MySQL 은 `date` 컬럼이라 `2026-09-12` 로 저장되는데, 테스트 SQLite 는 Eloquent
             *    `date` 캐스트가 `2026-09-12 00:00:00` 으로 쓴다. 문자열 비교라 같은 날이 MySQL 에선
             *    포함되고 SQLite 에선 빠진다 ⇒ **테스트가 초록인 채로 운영만 하루 이르게 뜬다.**
             *    실제로 이 가드를 깨뜨려 보다 「완납 당일」 케이스가 안 빨개져서 발견했다(§8 #73).
             */
            'deregistration_due' => $q->action('deregistration_needed')
                ->whereRaw('DATE((SELECT MAX(p.payment_date) FROM purchase_balance_payments p'
                    .' WHERE p.vehicle_id = vehicles.id AND p.confirmed_at IS NOT NULL'
                    .' AND p.payment_date IS NOT NULL AND DATE(p.payment_date) <= ?)) <= ?', [
                        now()->toDateString(),
                        now()->subDays(self::deregistrationDueDays())->toDateString(),
                    ]),

            // ── 통관 role (8) ──
            // 2026-05-20 #1 피드백 — 수출통관 후보 차량 (말소 대기 + 통관 준비 합집합).
            // 사용자 의도 원문: 수출통관 사이드바에 두 그룹 차량 솔팅.
            //   (a) 매입완료 + 판매 진행 + 말소 안 됨 → 말소 대기 (영업에 푸시 용도)
            //   (b) 말소완료 + 판매 진행 + 입금률 ≥ 50% → 통관 진행 가능
            // 공통: 수출통관 시작 전 (export_declaration_document IS NULL)
            'clearance_candidates' => $q
                ->where('purchase_price', '>', 0)
                ->where('sale_price', '>', 0)
                ->where(fn ($q2) => $q2
                    // (a) 통관 신청 대기 — 말소 안 됨 + 수출신고서 미업로드 (말소 푸시 대상)
                    ->where(fn ($qa) => $qa
                        ->whereNull('export_declaration_document')
                        ->where(fn ($qa2) => $qa2
                            ->where('is_deregistered', false)
                            ->orWhereNull('deregistration_document')))
                    // (b) 통관 신청 가능 — 말소완료 + 입금률 ≥ 50% + 수출신고서 미업로드
                    ->orWhere(fn ($qb) => $qb
                        ->whereNull('export_declaration_document')
                        ->where('is_deregistered', true)
                        ->whereNotNull('deregistration_document')
                        ->whereNotNull('sale_unpaid_amount_krw_cache')
                        ->whereRaw('sale_unpaid_amount_krw_cache <= (CAST(sale_price AS SIGNED) * CAST(COALESCE(exchange_rate, 1) AS DECIMAL(10,4)) * 0.5)'))
                    // (c) 2026-05-21 사용자 피드백 — 통관 후 선적 단계도 노출 (수출통관완료·선적중·선적완료).
                    //     거래완료는 위 active 조건에서 자동 제외 → 진행 중 단계만 사이드바에 카운트.
                    ->orWhereNotNull('export_declaration_document')),

            'clearance_request_needed' => $q->where('sale_price', '>', 0)
                ->whereNotNull('sale_unpaid_amount_krw_cache')
                ->where('sale_unpaid_amount_krw_cache', '<=', 0)
                ->whereNull('export_declaration_document'),

            // 2026-06-18 ETA 영구 알람 (v1) — 단일출처. alarms:scan 이 생성/자동해소 둘 다 이 스코프로 판정.
            //   도착(eta_date) N일 이내 + 수출신고서 미업로드 + export 채널 (active = 거래완료 제외).
            //   리드데이 N = Setting('alarm_eta_lead_days', 기본 10).
            'eta_clearance_reminder' => $q
                ->where('sales_channel', 'export')
                ->whereNotNull('eta_date')
                ->where('eta_date', '<=', now()->addDays((int) Setting::get('alarm_eta_lead_days', 10))->toDateString())
                ->whereNull('export_declaration_document'),

            // item 6 (2026-07-07) 선적 서류마감 임박 — 마감일 N일 이내(기본 5). '관리' 대상 알람.
            //   active 한정(거래완료 제외, $activeOnly). 서류마감일 입력된 차량만. 마감 지나도 유지(overdue 표시).
            'document_deadline_reminder' => $q
                ->whereNotNull('document_deadline_date')
                ->where('document_deadline_date', '<=', now()->addDays((int) Setting::get('alarm_doc_deadline_lead_days', 5))->toDateString()),

            // 2026-06-18 데이터 보정 — 선적(반입)됐는데 도착일(ETA) 미입력 (수출통관 보드 보정 섹션).
            //   '알림' 아닌 '데이터 품질' — 벨 알람으로 안 띄움. ETA 채우면 자동으로 목록에서 빠짐.
            'eta_missing' => $q
                ->where('sales_channel', 'export')
                ->whereNotNull('shipping_date')
                ->whereNull('eta_date'),
            'clearance_info_missing' => $q->where('sale_price', '>', 0)
                ->where(fn ($q2) => $q2
                    ->whereNull('export_buyer_id')
                    ->orWhereNull('shipping_date')),
            'forwarding_missing' => $q->whereNotNull('export_buyer_id')
                ->whereNotNull('shipping_date')
                ->whereNull('forwarding_company_id'),
            'export_declaration_upload_needed' => $q->whereNotNull('export_buyer_id')
                ->whereNotNull('shipping_date')
                ->whereNull('export_declaration_document'),
            'shipping_process_needed' => $q->whereNotNull('export_declaration_document')
                ->whereNull('bl_loading_location'),
            // 🔀 2026-10-20 (jin «B/L 업로드가 안 된 걸 찾아야 하는 거 아냐?») — 「B/L 차례인 차」 = 통관 체크 + B/L 없음.
            //   구: 반입지 + B/L 없음 — 반입지만 넣은 선적중 차까지 섞였다(ssancarerp 1,027 → 877). 차량관리 「B/L 필요」 토글
            //   (scopeStageGap 'bl')과 **같은 조건** — 대시보드 숫자를 누르면 같은 대수가 나와야 한다(§8 #44).
            'bl_upload_needed' => $q->where('sale_price', '>', 0)
                ->where('is_export_cleared', true)
                ->where(fn ($q2) => $q2->whereNull('bl_document')->orWhere('bl_document', '')),
            'dhl_dispatch_needed' => $q->whereNotNull('bl_document'),

            // 큐 4 8-7 — 통관 정체 (admin 대시보드 stuck_count와 SQL 100% 일치).
            // 판매완료(unpaid<=0 OR NULL) + 수출신고서 NULL + sale_date 30일 경과.
            'clearance_stuck' => $q->where('sale_price', '>', 0)
                ->where(fn ($q2) => $q2
                    ->whereNull('sale_unpaid_amount_krw_cache')
                    ->orWhere('sale_unpaid_amount_krw_cache', '<=', 0))
                ->whereNull('export_declaration_document')
                ->whereNotNull('sale_date')
                ->where('sale_date', '<=', now()->subDays(30)->toDateString()),

            // ── 정산 role (5) ──
            'exchange_rate_missing' => $q
                ->where('currency', '!=', 'KRW')
                ->where('sale_price', '>', 0)
                ->where(fn ($q2) => $q2
                    ->whereNull('exchange_rate')
                    ->orWhere('exchange_rate', 0)),
            // 안건 J 본격 (2026-05-20) — v2/v3 호환. progress_status_cache 단일 출처.
            // 🚫 매입취소는 정산을 안 만든다(settlementBlockers 'purchase_cancelled') — 「취소완료 = 거래완료」(10-16)부터
            //    여기 영원히 남는 거짓 신호였다(jin 2026-10-19, ssancarerp 3대).
            'settlement_create_needed' => $q
                ->where('progress_status_cache', '거래완료')
                ->where('cancel_status', self::CANCEL_NONE)
                ->whereDoesntHave('settlements'),
            // 2026-05-20 #2 피드백 — 거래완료지만 미수금 남은 차량 (정산 진행 차단 상태).
            'settlement_blocked_by_unpaid' => $q
                ->where('progress_status_cache', '거래완료')
                ->whereNotNull('sale_unpaid_amount_krw_cache')
                ->where('sale_unpaid_amount_krw_cache', '>', 0),
            'settlement_confirm_needed' => $q
                ->whereHas('settlements', fn ($q2) => $q2->where('settlement_status', 'pending')),
            'settlement_pay_needed' => $q
                ->whereHas('settlements', fn ($q2) => $q2->where('settlement_status', 'confirmed')),
            'receivable_risk' => $q
                ->whereIn('receivable_risk', ['danger', 'critical']),

            /*
             * 큐 4 8-6 — 채권 위험도 카드별 vehicles 라우팅 (admin 대시보드 receivableKpis 와 같은 집합).
             * 미수금 캐시 NULL 은 환율 미입력 외화 → 통계 제외 (카운트 정책과 동일).
             *
             * 🕳️ **「안전」만 `> 0` 을 요구하지 않는다** (jin 2026-09-14). `safe` 의 뜻이 **미수 ≤ 0**(완납)
             *    이라, `> 0` 을 함께 걸면 **구조적으로 영원히 0 건**이 된다. 실제로 카드가 늘 0 이었다.
             *    나머지 셋은 정의상 미수가 있지만 `> 0` 을 안전망으로 남긴다(환율 미입력 NULL 배제).
             */
            'receivable_safe' => $q->where('receivable_risk', 'safe'),
            'receivable_caution', 'receivable_danger', 'receivable_critical' => $q
                ->where('receivable_risk', str_replace('receivable_', '', $action))
                ->where('sale_unpaid_amount_krw_cache', '>', 0),

            // ── 관리자 액션 ──
            'has_sale' => $q->where('sale_price', '>', 0),
            'has_purchase' => $q->where('purchase_price', '>', 0),

            // ── 미수 분류 — pivot=「이미 떠났나」 = 출고일 또는 B/L (jin 2026-07-18 → 08-20 보강) ──
            // 선적전 미수: 아직 안 떠남(항구 주차장 대기) AND sale_unpaid_amount > 0. 반입지·진행단계 무관.
            //   결제대기(grace) 제외 — 판매일+10일 미경과 선적전 미수는 아직 채권 아님 (jin 2026-07-06).
            'receivable_before_shipping' => $q
                ->notDeparted()
                ->where('sale_unpaid_amount_krw_cache', '>', 0)
                ->excludeReceivableGrace(),

            // 선적후 미수: 이미 떠남(출고일 또는 B/L) AND sale_unpaid_amount > 0. 유예 없이 즉시 채권.
            'receivable_after_shipping' => $q
                ->departed()
                ->where('sale_unpaid_amount_krw_cache', '>', 0),

            // 디파짓: savings_used > 0 (적립금 사용분)
            'deposit_by_buyer' => $q->where('savings_used', '>', 0),

            default => $q,
        };
    }

    /**
     * 결제대기(grace) 차량을 채권 집계에서 제외 — grace = 선적 전(출고 전) + 판매일+유예일 미경과 미수.
     * jin 2026-07-06: "결제대기는 아직 채권 아님". 채권금액 총액(채권관리·관리자/업무 대시보드)에서 빠져야 함.
     *
     * 판정은 캐시(receivable_risk) 대신 sale_date 로 = fresh(야간 rebuild 대기 없이 판매일+10일 정확 flip),
     * scopeAction('sale_unpaid')·채권관리 before_shipping 탭과 동일 단일 기준(SKILLS §13). grace 는 선적
     * 전에만 성립하므로, 선적 후(출고일 입력 = 출항) 미수는 이 스코프로 절대 제외되지 않는다(즉시 채권).
     * pivot=출고일(jin 2026-07-18, 구 pivot=bl_loading_location). sale_date NULL(판매가 있으나 날짜 미상 —
     * chk_sale_required 상 실질 없음)은 grace 아님으로 간주해 유지한다.
     */
    /**
     * 🚢 이미 떠난 차 — **출고일이 찍혔거나 B/L 이 나왔다**(= 거래완료 = 출항). jin 2026-08-20.
     *
     * 재고 판정과 **같은 규칙**이다: 2026-07-23 `cfd17f6` 에서 "거래완료(출항) = 확실히 나간 것 →
     * 출고일 미입력이어도 재고 아님" 으로 정했는데, 채권 선적전/후 pivot 만 그 규칙을 안 따라와
     * **이미 떠난 차가 「선적전 미수」로 남아 있었다**(실측 heymanerp 11대 881만원).
     * 07-18 에 pivot 을 출고일로 정하고 5일 뒤 재고 규칙을 바꾸면서 채권을 같이 안 고친 것이다.
     *
     * ⚠️ 조건을 옮겨 적지 말고 이 스코프를 쓸 것 — 채권 분류는 화면·대시보드·알림톡 4곳에 흩어져 있다(SKILLS §8 #45).
     * ℹ️ 2026-08-20 부터 `Vehicle::saving` 이 B/L 발급 시 출고일을 선적일로 자동 채우므로 신규 차량엔
     *    `bl_document` 분기가 거의 안 걸린다. 선적일조차 없는 예외를 위한 안전망으로 남긴다.
     */
    /**
     * 「이미 떠났나」 — 채권 선적전/후 pivot 의 **단일 출처**.
     *
     * 🔀 **2026-09-14 (jin) — 선적일·B/L 번호를 더했다.** 그 전엔 「출고일 또는 B/L 파일」뿐이었는데,
     *    출고일은 **거래완료가 되어야** 자동으로 찍히고 거래완료는 **B/L 파일**을 요구한다 ⇒
     *    **두 문이 결국 같은 하나에 물려 있었다.** 파일을 안 올리는 회사에선 선적후 미수가
     *    **구조적으로 영원히 0** 이다(실측: ssancarerp 미수 459대 중 0, karabaerp 0 — B/L 파일이
     *    각각 14/4794, 0/전체). heymanerp 만 파일을 올려서(149/294) 살아 있었다.
     *
     *    jin: *「선적일만 찍혀 있어도 재고로는 잡혀 있지만 선적후 미수로는 잡히고,
     *          거래완료되면 자연스레 빠지는 거고.」* — 사람이 **실제로 찍는 값**을 기준으로 삼는다.
     *    ➕ **B/L 발행일**도 넣는다 — 선하증권 발급 = 물건이 넘어갔다는 뜻이고, 파일 업로드와 무관해서
     *       3사에서 똑같이 작동한다(heymanerp 45대 기입 중).
     *    🚫 **`bl_number` 는 쓰지 않는다**(2026-09-14 실측으로 기각) — 자유 입력칸이라 메모장처럼
     *       쓰이고 있다. ssancarerp 미수 237대가 「번호 있음」으로 잡히는데 그중 **120대가 빈 문자열**,
     *       10대가 `-`, 4대가 「인천항에 있음」·「야드위치」 같은 **한글 메모**였다.
     *       「인천항에 있음」은 **아직 안 떠났다**는 뜻이라 정반대로 읽힌다.
     *       모양 검사로 거르는 규칙은 곧 뚫린다(띄어쓴 번호·슬래시 넣은 번호) — 돈 분류를 거기 걸지 않는다.
     *
     * 🚫 **미래 선적일은 제외한다** — 배를 미리 잡아 둔 차(ETD 가 다음 주)를 오늘 「떠났다」로
     *    보면 안 된다. 실측 당시엔 0건이었지만 앞으로 생긴다.
     * 🚫 **반입지(`bl_loading_location`)는 안 본다** — 항구 주차장에 세운 것이라 돈 관점에선 아직이다
     *    (2026-07-18 jin 결정, SKILLS §8 #55). 그 규칙은 그대로다.
     *
     * ⚠️ 조건을 옮겨 적지 말고 이 스코프를 쓸 것 — 채권 분류는 화면·대시보드·알림톡·포털에 흩어져 있다(§8 #45).
     * ⚠️ 순수 확대다 — 전에 선적후였던 차가 선적전으로 가는 일은 없다(가드가 단언한다).
     */
    public function scopeDeparted(Builder $q): Builder
    {
        return $q->where(fn ($q2) => $q2
            ->whereNotNull('warehouse_out_date')
            ->orWhereNotNull('bl_document')
            ->orWhere('bl_issue_date', '<=', self::departedDateBoundary())
            ->orWhere('shipping_date', '<=', self::departedDateBoundary()));
    }

    /**
     * 「오늘까지」의 경계값.
     *
     * ⚠️ `'Y-m-d'` 로 비교하지 말 것 — SQLite 는 date 컬럼을 `'Y-m-d 00:00:00'` 로 저장해서
     *    `shipping_date <= '2026-09-14'` 가 **오늘 선적한 차를 놓친다**(문자열 비교라 00:00:00 이 더 크다).
     *    `whereDate()` 는 인덱스를 죽이므로 범위 비교를 쓴다(`scopeSailing` 과 같은 관례).
     */
    public static function departedDateBoundary(): string
    {
        return now()->toDateString().' 23:59:59';
    }

    /**
     * 인스턴스 판정 — `scopeDeparted` 의 PHP 짝 (2026-08-25, 포털 발행용).
     *
     * 🚨 **`$v->departed()` 를 부르지 말 것.** 그건 쿼리 스코프라 인스턴스에서 부르면
     *    예외 없이 **Builder 객체가 돌아온다** — JSON 에 그대로 실려도 아무도 모른다.
     *
     * ⚠️ SQL 과 PHP 는 표현이 다를 수밖에 없어 **두 벌이 된다.** 그래서
     *    `PortalVehicleApiTest::test_is_departed_agrees_with_the_scope` 가 둘의 일치를 강제한다.
     */
    public function isDeparted(): bool
    {
        return self::departedFrom(
            $this->warehouse_out_date, $this->bl_document, $this->bl_issue_date, $this->shipping_date
        );
    }

    /**
     * 원시 값에서의 판정 — **`isDeparted()` 와 같은 규칙, 같은 코드**.
     *
     * 🔑 관리자 대시보드는 미수를 `select(...)->chunk()` 로 도는데(수천 행) 행마다 모델을 만들 수
     *    없다. 그렇다고 조건을 옮겨 적으면 **화면과 대시보드가 갈린다**(§8 #45 — 실제로 그렇게
     *    적혀 있었다). 그래서 판정만 여기로 뽑아 양쪽이 같은 것을 부른다.
     * ⚠️ 부르는 쪽은 `bl_number`·`shipping_date` 를 **select 에 포함**해야 한다 — 빠지면 늘 null 이라
     *    조용히 「선적전」이 된다(§8 #83 의 그 형태).
     */
    public static function departedFrom(mixed $out, mixed $blDoc, mixed $blIssued, mixed $shipping): bool
    {
        if (filled($out) || filled($blDoc)) {
            return true;
        }

        // 🚫 **미래 날짜는 아직 안 떠난 것** — 배를 미리 잡아 둔 차(ETD 가 다음 주)를
        //    오늘 「떠났다」로 보면 안 된다. 두 날짜에 같은 규칙을 쓴다.
        foreach ([$blIssued, $shipping] as $raw) {
            if (blank($raw)) {
                continue;
            }
            $date = $raw instanceof \DateTimeInterface
                ? $raw->format('Y-m-d')
                : substr((string) $raw, 0, 10);
            if ($date <= now()->toDateString()) {
                return true;
            }
        }

        return false;
    }

    /** 아직 안 떠난 차 — `scopeDeparted` 의 **정확한 여집합**. 넷 다 없어야 한다. */
    public function scopeNotDeparted(Builder $q): Builder
    {
        return $q->whereNull('warehouse_out_date')
            ->whereNull('bl_document')
            ->where(fn ($q2) => $q2
                ->whereNull('bl_issue_date')
                ->orWhere('bl_issue_date', '>', self::departedDateBoundary()))
            ->where(fn ($q2) => $q2
                ->whereNull('shipping_date')
                ->orWhere('shipping_date', '>', self::departedDateBoundary()));
    }

    /**
     * 🗑️ 「말소 필요」로 뜨기까지의 일수 — **알림톡 설정이 단일 출처**다 (jin 2026-09-14).
     *
     * 🚫 숫자를 여기 박지 말 것. 회사별로 「알림톡 안내」 화면에서 바꿀 수 있고(기본 2),
     *    박아 두면 **알림은 왔는데 목록엔 안 뜨는** 날이 생긴다(§8 #60 — 화면에 안 보이는 규칙).
     * ⚠️ 확대 단계 중 **첫 단계(영업)** 를 쓴다 — 담당자에게 처음 알림이 가는 날과 목록 진입이 같아야 한다.
     */
    public static function deregistrationDueDays(): int
    {
        return AlimtalkRecipients::escalationDays('erp_deregistration_reminder', '영업');
    }

    /** 「바이어 지정됨」 필터가 돌아보는 기간(일) — jin 2026-11-18 «최근 5일». */
    public const BUYER_ASSIGNED_RECENT_DAYS = 5;

    /**
     * 🆕 최근 바이어가 정해진 차 (jin 2026-11-18) — 「바이어 미정」이 꺼진 지 N일 안이고, 지금 바이어가 있고, 다시 미정이 아닌 차.
     *
     * 미정 플래그는 바이어를 넣으면 저장 훅(saving)이 조용히 내린다 → 「미정」 필터에서 그냥 사라져 실무자가 어느 차인지 몰랐다.
     * 새 칸을 만들지 않고 **감사로그**(buyer_undecided 는 AUDITED_COLUMNS, 1→0 이 남는다)를 읽는다.
     */
    public function scopeBuyerAssignedRecently(Builder $q, ?int $days = null): Builder
    {
        $since = now()->subDays($days ?? self::BUYER_ASSIGNED_RECENT_DAYS);

        return $q->whereNotNull('vehicles.buyer_id')
            ->where(fn ($w) => $w->where('vehicles.buyer_undecided', false)->orWhereNull('vehicles.buyer_undecided'))
            ->whereIn('vehicles.id', AuditLog::query()
                ->select('auditable_id')
                ->where('auditable_type', self::class)
                ->where('column_name', 'buyer_undecided')
                ->where('old_value', '1')
                ->where('created_at', '>=', $since));
    }

    /**
     * 💰 미수금 있는 차 (jin 2026-10-22 차량관리 「미수금」 토글) — 채권관리 미수 KPI 와 같은 기준(미수 KRW 캐시 > 0).
     * 결제대기(유예)·거래완료도 미수가 있으면 포함한다. 과입금(음수)·환율 미입력(캐시 null)은 빠진다.
     */
    public function scopeHasReceivable(Builder $q): Builder
    {
        return $q->where('sale_unpaid_amount_krw_cache', '>', 0);
    }

    public function scopeExcludeReceivableGrace(Builder $q): Builder
    {
        // 유예 = **아직 안 떠난** 차의 미수 중 판매일+유예일 미경과분. 떠난 차는 유예 없이 즉시 채권이다.
        // 🚨 「떠났나」는 notDeparted() 단일 출처 — 조건을 옮겨 적지 말 것(§8 #97-B).
        return $q->whereNot(fn ($q2) => $q2
            ->notDeparted()
            ->whereNotNull('sale_date')
            ->where('sale_date', '>', now()->subDays(Setting::graceDays())->toDateString()));
    }

    /**
     * 결제대기(grace)만 — scopeExcludeReceivableGrace 의 정확한 여집합(선적 전·판매일+유예일 미경과).
     * 대시보드/채권관리 "결제대기" 카드(제외된 미수를 따로 표시)용. 호출측에서 미수>0 필터 추가.
     */
    public function scopeOnlyReceivableGrace(Builder $q): Builder
    {
        return $q->notDeparted()
            ->whereNotNull('sale_date')
            ->where('sale_date', '>', now()->subDays(Setting::graceDays())->toDateString());
    }
}
