<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Internal\InternalDocumentController;
use App\Http\Controllers\VehicleDocumentController;
use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\Consignee;
use App\Models\DailyExchangeRate;
use App\Models\Salesman;
use App\Models\SavingsStatus;
use App\Models\Settlement;
use App\Models\ShippingRequest;
use App\Models\TaskAlarm;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleClaim;
use App\Services\BuyerCreditScore;
use App\Services\SavingsLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class BoardPortalApiTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'test-board-read-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.board_read.hmac_secret' => $this->secret]);
    }

    /**
     * 권위 스펙 §1 canonical 서명으로 GET 호출.
     * ⚠️ getJson 은 GET 에도 빈 JSON 바디([])를 보내 canonical 이 어긋남 → 실제 board 처럼 빈 바디 get() 사용.
     */
    private function signedGet(string $path, array $query, ?int $ts = null, ?string $nonce = null, array $headerOverride = [])
    {
        ksort($query);
        $ts ??= now()->timestamp;
        $nonce ??= (string) Str::uuid();
        $canonical = "GET\n".$path.'?'.http_build_query($query)."\n".$ts."\n";
        $sig = hash_hmac('sha256', $canonical, $this->secret);

        return $this->get($path.'?'.http_build_query($query), array_merge([
            'X-Board-Signature' => 'sha256='.$sig,
            'X-Timestamp' => (string) $ts,
            'X-Nonce' => $nonce,
        ], $headerOverride));
    }

    private function signedPost(string $path, array $payload, ?string $nonce = null)
    {
        $body = json_encode($payload);
        $ts = now()->timestamp;
        $nonce ??= (string) Str::uuid();
        $canonical = "POST\n".$path."?\n".$ts."\n".$body;
        $sig = hash_hmac('sha256', $canonical, $this->secret);

        return $this->postJson($path, $payload, [
            'X-Board-Signature' => 'sha256='.$sig, 'X-Timestamp' => (string) $ts, 'X-Nonce' => $nonce,
        ]);
    }

    private function salesman(string $email, bool $active = true): Salesman
    {
        return Salesman::create(['name' => 'S'.Str::random(3), 'email' => $email, 'is_active' => $active]);
    }

    private function exportVehicle(int $salesmanId, string $vn): Vehicle
    {
        return Vehicle::create(['vehicle_number' => $vn, 'sales_channel' => 'export', 'salesman_id' => $salesmanId]);
    }

    /**
     * 서류 발급이 가능한 차 — **바이어 + 판매가**가 있어야 한다(2026-08-18 빈 서류 가드 §6-B).
     *
     * `exportVehicle()` 는 판매 전 상태(바이어·판매가 없음)라 서류 대상이 아니다 —
     * 그 상태를 일부러 쓰는 테스트가 있어(라인 244 "판매 전 → 제외") 공용 헬퍼는 안 건드린다.
     */
    private function docVehicle(int $salesmanId, string $vn, ?int $buyerId = null): Vehicle
    {
        $buyerId ??= Buyer::create(['name' => 'DOC BUYER '.$vn, 'is_active' => true])->id;

        return Vehicle::create([
            'vehicle_number' => $vn, 'sales_channel' => 'export', 'salesman_id' => $salesmanId,
            'buyer_id' => $buyerId, 'currency' => 'USD', 'exchange_rate' => 1300,
            'sale_date' => '2026-06-01', 'sale_price' => 5000,
        ]);
    }

    public function test_valid_signature_returns_own_receivables_only(): void
    {
        $me = $this->salesman('me@a.com');
        $other = $this->salesman('other@a.com');
        Vehicle::create(['vehicle_number' => '11가1111', 'sales_channel' => 'export', 'salesman_id' => $me->id, 'sale_price' => 1000, 'currency' => 'USD', 'exchange_rate' => 1200]);
        Vehicle::create(['vehicle_number' => '22나2222', 'sales_channel' => 'export', 'salesman_id' => $other->id, 'sale_price' => 9999, 'currency' => 'USD', 'exchange_rate' => 1200]);

        $res = $this->signedGet('/api/internal/board/receivables', ['salesman_email' => 'me@a.com'])->assertOk();

        $res->assertJsonPath('count', 1);
        $res->assertJsonFragment(['vehicle_number' => '11가1111']);
        $res->assertJsonMissing(['vehicle_number' => '22나2222']);   // 타 영업 차 0건 (IDOR)
    }

    public function test_fx_missing_returns_null_krw_not_paid(): void
    {
        $me = $this->salesman('me@a.com');
        Vehicle::create(['vehicle_number' => '33다3333', 'sales_channel' => 'export', 'salesman_id' => $me->id, 'sale_price' => 500, 'currency' => 'USD', 'exchange_rate' => 0]);

        $res = $this->signedGet('/api/internal/board/receivables', ['salesman_email' => 'me@a.com'])->assertOk();
        $res->assertJsonPath('data.0.unpaid_krw', null);   // 환율0 = null (완납 아님)
        $res->assertJsonPath('data.0.currency', 'USD');
        $res->assertJsonPath('data.0.unpaid_ratio', 1);  // 통화 비의존 — 환율0이어도 미납률은 100% (board 게이지용). JSON 직렬화로 1.0→1
    }

    public function test_response_never_leaks_rrn_account_or_margin(): void
    {
        $me = $this->salesman('me@a.com');
        Vehicle::create(['vehicle_number' => '44라4444', 'sales_channel' => 'export', 'salesman_id' => $me->id, 'sale_price' => 1000, 'currency' => 'USD', 'exchange_rate' => 1200, 'nice_reg_owner_rrn' => '900101-1234567']);

        $body = $this->signedGet('/api/internal/board/receivables', ['salesman_email' => 'me@a.com'])->assertOk()->getContent();
        foreach (['nice_reg_owner_rrn', '900101', 'purchase_seller_account', 'sales_margin', 'vat_margin', 'total_margin'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $body, "응답에 $forbidden 노출 금지");
        }
    }

    public function test_inactive_salesman_forbidden(): void
    {
        $this->salesman('gone@a.com', active: false);
        $this->signedGet('/api/internal/board/receivables', ['salesman_email' => 'gone@a.com'])->assertStatus(403);
    }

    public function test_unknown_email_forbidden(): void
    {
        $this->signedGet('/api/internal/board/receivables', ['salesman_email' => 'nobody@a.com'])->assertStatus(403);
    }

    public function test_bad_signature_rejected(): void
    {
        $this->salesman('me@a.com');
        $this->get('/api/internal/board/receivables?salesman_email=me@a.com', [
            'X-Board-Signature' => 'sha256=deadbeef', 'X-Timestamp' => (string) now()->timestamp, 'X-Nonce' => (string) Str::uuid(),
        ])->assertStatus(401);
    }

    public function test_missing_secret_rejects_all(): void
    {
        config(['services.board_read.hmac_secret' => '']);
        $this->signedGet('/api/internal/board/receivables', ['salesman_email' => 'me@a.com'])->assertStatus(401);
    }

    public function test_stale_timestamp_rejected(): void
    {
        $this->salesman('me@a.com');
        $this->signedGet('/api/internal/board/receivables', ['salesman_email' => 'me@a.com'], ts: now()->timestamp - 600)
            ->assertStatus(401);   // 10분 전 = 윈도우(300초) 초과
    }

    public function test_replayed_nonce_rejected(): void
    {
        $this->salesman('me@a.com');
        $nonce = (string) Str::uuid();
        $this->signedGet('/api/internal/board/receivables', ['salesman_email' => 'me@a.com'], nonce: $nonce)->assertOk();
        $this->signedGet('/api/internal/board/receivables', ['salesman_email' => 'me@a.com'], nonce: $nonce)->assertStatus(401); // 같은 nonce 재사용
    }

    public function test_other_finance_endpoints_smoke(): void
    {
        $me = $this->salesman('me@a.com');
        Vehicle::create(['vehicle_number' => '55마5555', 'sales_channel' => 'export', 'salesman_id' => $me->id, 'sale_price' => 1000, 'currency' => 'USD', 'exchange_rate' => 1200, 'purchase_price' => 800]);

        foreach (['finance', 'sales', 'purchases', 'settlements'] as $ep) {
            $this->signedGet("/api/internal/board/$ep", ['salesman_email' => 'me@a.com'])->assertOk();
        }
    }

    /**
     * 🔒 §11 신호 전송용 식별자 — 이 3개가 빠지면 **board 의 [입금요청]·[판매대금확인] 버튼이 죽는다**.
     *
     * board 는 `vehicle_id` 가 없는 행을 "전송 불가"로 비활성 처리하므로, 삭제해도 예외·로그 없이
     * 버튼만 조용히 안 켜진다(2026-08-08 board 세션 실측으로 발견). `buyer_id` 는 판매대금확인의
     * 바이어 확정에 쓰이며, 이름 문자열로 대신하면 동명이인·표기흔들림에서 422 로 튕긴다.
     *
     * PII 아님(내부 정수) + `shippable()` 이 이미 같은 값을 같은 스코프로 내준다 → §3 취지 유지.
     */
    public function test_portal_exposes_ids_needed_for_board_requests(): void
    {
        $me = $this->salesman('me@a.com');
        $buyer = Buyer::create(['name' => 'TOKYO', 'is_active' => true, 'country_id' => null]);
        $v = Vehicle::create([
            'vehicle_number' => '55마5555', 'sales_channel' => 'export', 'salesman_id' => $me->id,
            'sale_price' => 1000, 'currency' => 'USD', 'exchange_rate' => 1200,
            'purchase_price' => 800, 'buyer_id' => $buyer->id,
        ]);

        $this->signedGet('/api/internal/board/purchases', ['salesman_email' => 'me@a.com'])
            ->assertOk()
            ->assertJsonPath('data.0.vehicle_id', $v->id);

        $this->signedGet('/api/internal/board/sales', ['salesman_email' => 'me@a.com'])
            ->assertOk()
            ->assertJsonPath('data.0.vehicle_id', $v->id)
            ->assertJsonPath('data.0.buyer_id', $buyer->id);
    }

    /** 식별자를 추가해도 노출 범위는 그대로 — 남의 차 id 가 새면 안 된다. */
    public function test_portal_ids_stay_within_own_scope(): void
    {
        $me = $this->salesman('me@a.com');
        $other = $this->salesman('other@a.com');
        $mine = Vehicle::create(['vehicle_number' => '11가1111', 'sales_channel' => 'export', 'salesman_id' => $me->id, 'purchase_price' => 800]);
        $theirs = Vehicle::create(['vehicle_number' => '99자9999', 'sales_channel' => 'export', 'salesman_id' => $other->id, 'purchase_price' => 900]);

        $res = $this->signedGet('/api/internal/board/purchases', ['salesman_email' => 'me@a.com'])->assertOk();

        $ids = collect($res->json('data'))->pluck('vehicle_id')->all();
        $this->assertSame([$mine->id], $ids);
        $this->assertNotContains($theirs->id, $ids);
    }

    public function test_by_buyer_groups_sales_and_payout_scoped(): void
    {
        $me = $this->salesman('me@a.com');
        $other = $this->salesman('other@a.com');
        $tokyo = Buyer::create(['name' => 'TOKYO', 'is_active' => true, 'country_id' => null]);
        $osaka = Buyer::create(['name' => 'OSAKA', 'is_active' => true, 'country_id' => null]);

        // 내 차: TOKYO 2대(USD 1000+500) + OSAKA 1대
        $t1 = Vehicle::create(['vehicle_number' => '11가1111', 'sales_channel' => 'export', 'salesman_id' => $me->id, 'sale_price' => 1000, 'currency' => 'USD', 'exchange_rate' => 1200, 'buyer_id' => $tokyo->id]);
        Vehicle::create(['vehicle_number' => '22나2222', 'sales_channel' => 'export', 'salesman_id' => $me->id, 'sale_price' => 500, 'currency' => 'USD', 'exchange_rate' => 1200, 'buyer_id' => $tokyo->id]);
        Vehicle::create(['vehicle_number' => '33다3333', 'sales_channel' => 'export', 'salesman_id' => $me->id, 'sale_price' => 700, 'currency' => 'JPY', 'exchange_rate' => 9, 'buyer_id' => $osaka->id]);
        // 타 영업 차 — 같은 바이어라도 안 섞여야(IDOR)
        Vehicle::create(['vehicle_number' => '99자9999', 'sales_channel' => 'export', 'salesman_id' => $other->id, 'sale_price' => 9999, 'currency' => 'USD', 'exchange_rate' => 1200, 'buyer_id' => $tokyo->id]);

        // TOKYO 차 1대에 확정정산 — "나에게 준 이득"
        Settlement::create(['vehicle_id' => $t1->id, 'salesman_id' => $me->id, 'settlement_type' => 'per_unit', 'per_unit_amount' => 150000, 'settlement_status' => 'confirmed']);

        $res = $this->signedGet('/api/internal/board/by-buyer', ['salesman_email' => 'me@a.com'])->assertOk();

        $res->assertJsonPath('count', 2);   // TOKYO·OSAKA 2개 바이어
        // payout 큰 바이어부터 → TOKYO 선두
        $res->assertJsonPath('data.0.buyer', 'TOKYO');
        $res->assertJsonPath('data.0.vehicle_count', 2);
        $res->assertJsonPath('data.0.sales_by_currency.USD', 1500);   // 1000+500, 타 영업 9999 안 섞임
        $res->assertJsonPath('data.0.payout_total_krw', 150000);
        $this->assertStringNotContainsString('9999', $res->getContent());
    }

    // ── ③ 선적요청 ──────────────────────────────────────────

    /**
     * 🔀 **2026-08-11 후보 확대** — 판정 기준이 `progress_status_cache='판매완료'`(= 완납) 에서
     * **`sale_price > 0`** 로 바뀌었다(board 인계 §4). 그래서 이 테스트의 옛 전제
     * (판매가 없이 캐시 컬럼만 '판매완료' 로 raw update) 는 더 이상 통하지 않는다 — 이제
     * 라벨이 아니라 **실제 판매 데이터**를 본다. 확대가 순수 확대인지는 `BoardShippableScopeTest`.
     */
    public function test_shippable_returns_own_sold_vehicles(): void
    {
        $me = $this->salesman('me@a.com');
        $buyer = Buyer::create(['name' => 'TOKYO', 'is_active' => true, 'country_id' => null]);
        $v = $this->exportVehicle($me->id, '11가1111');
        $v->update(['buyer_id' => $buyer->id, 'sale_price' => 1000, 'currency' => 'USD', 'exchange_rate' => 1200]);
        $this->exportVehicle($me->id, '99자9999');   // 판매 전 → 제외

        $res = $this->signedGet('/api/internal/board/shippable', ['salesman_email' => 'me@a.com'])->assertOk();
        $res->assertJsonPath('count', 1);
        $res->assertJsonFragment(['vehicle_number' => '11가1111']);
        $res->assertJsonMissing(['vehicle_number' => '99자9999']);
    }

    public function test_store_creates_then_rerequest_updates_in_place(): void
    {
        $me = $this->salesman('me@a.com');
        $v = $this->exportVehicle($me->id, '22나2222');

        $this->signedPost('/api/internal/board/shipping-request', [
            'vehicle_ids' => [$v->id], 'shipping_method' => 'RORO', 'salesman_email' => 'me@a.com',
        ])->assertStatus(201)->assertJsonPath('created', [$v->id]);

        $this->assertDatabaseHas('shipping_requests', ['vehicle_id' => $v->id, 'status' => 'requested', 'shipping_method' => 'RORO']);
        $this->assertDatabaseHas('task_alarms', ['type' => 'shipping_requested', 'vehicle_id' => $v->id, 'target_role' => '수출통관']);

        $batchId = ShippingRequest::where('vehicle_id', $v->id)->value('batch_id');

        // 재요청 — 방식 정정(RORO→CONTAINER). 새 row 안 만들고 제자리 갱신, 같은 batch 유지.
        $this->signedPost('/api/internal/board/shipping-request', [
            'vehicle_ids' => [$v->id], 'shipping_method' => 'CONTAINER', 'salesman_email' => 'me@a.com',
        ])->assertStatus(201)->assertJsonPath('updated', [$v->id]);

        $this->assertSame(1, ShippingRequest::where('vehicle_id', $v->id)->count());
        $this->assertDatabaseHas('shipping_requests', ['vehicle_id' => $v->id, 'shipping_method' => 'CONTAINER', 'batch_id' => $batchId]);
    }

    public function test_store_skips_rerequest_when_in_progress(): void
    {
        $me = $this->salesman('me@a.com');
        $v = $this->exportVehicle($me->id, '33다3333');
        ShippingRequest::create([
            'batch_id' => 'b1', 'vehicle_id' => $v->id, 'shipping_method' => 'RORO',
            'requested_by_email' => 'me@a.com', 'status' => 'in_progress', 'requested_at' => now(),
        ]);

        // 관리가 처리중(in_progress) → 재요청 skip, 갱신 안 됨
        $this->signedPost('/api/internal/board/shipping-request', [
            'vehicle_ids' => [$v->id], 'shipping_method' => 'CONTAINER', 'salesman_email' => 'me@a.com',
        ])->assertStatus(201)->assertJsonPath('skipped', [$v->id]);
        $this->assertDatabaseHas('shipping_requests', ['vehicle_id' => $v->id, 'shipping_method' => 'RORO', 'status' => 'in_progress']);
    }

    public function test_shippable_excludes_open_bundle_vehicle_now_in_bundles(): void
    {
        // v2 (2026-06-30): 이미 open 묶음(requested/in_progress)에 든 차는 /shippable 에서 제외 → /bundles 가 담당.
        $me = $this->salesman('me@a.com');
        $buyer = Buyer::create(['name' => 'TOKYO', 'is_active' => true, 'country_id' => null]);
        $v = $this->exportVehicle($me->id, '11가1111');
        $v->update(['buyer_id' => $buyer->id]);
        Vehicle::where('id', $v->id)->update(['progress_status_cache' => '판매완료']);
        ShippingRequest::create([
            'batch_id' => 'b1', 'vehicle_id' => $v->id, 'shipping_method' => 'RORO',
            'requested_by_email' => 'me@a.com', 'status' => 'requested', 'requested_at' => now(),
        ]);

        // 새로 묶을 차 후보(shippable)서는 제외
        $this->signedGet('/api/internal/board/shippable', ['salesman_email' => 'me@a.com'])
            ->assertOk()->assertJsonPath('count', 0);

        // 대신 영속 묶음(/bundles)에 보임
        $res = $this->signedGet('/api/internal/board/bundles', ['salesman_email' => 'me@a.com'])->assertOk();
        $res->assertJsonPath('count', 1);
        $res->assertJsonPath('data.0.ship_status', 'requested');
        $res->assertJsonPath('data.0.shipping_method', 'RORO');
    }

    /** 📊 /bundles 차량 행의 미수 4필드 = /shippable 과 같은 이름·의미 (board 요청 2026-10-14). 없으면 board 가 「환율 미입력」 거짓 경고를 그린다. */
    public function test_bundles_vehicle_rows_carry_the_same_unpaid_fields_as_shippable(): void
    {
        $me = $this->salesman('me@a.com');
        $buyer = Buyer::create(['name' => 'TOKYO', 'is_active' => true, 'country_id' => null]);
        $v = $this->exportVehicle($me->id, '22가2222');
        $v->update(['buyer_id' => $buyer->id]);
        $v->refresh();
        ShippingRequest::create([
            'batch_id' => 'b2', 'vehicle_id' => $v->id, 'shipping_method' => 'RORO',
            'requested_by_email' => 'me@a.com', 'status' => 'requested', 'requested_at' => now(),
        ]);

        $row = $this->signedGet('/api/internal/board/bundles', ['salesman_email' => 'me@a.com'])->assertOk()->json('data.0.vehicles.0');

        foreach (['currency', 'unpaid_krw', 'unpaid_ratio', 'fully_paid'] as $key) {
            $this->assertArrayHasKey($key, $row, "/bundles 차량 행에 {$key} 가 없다");
        }
        $this->assertSame($v->currency, $row['currency']);
        $this->assertSame($v->sale_unpaid_amount_krw_cache, $row['unpaid_krw'], 'null 은 null 그대로(환율 미입력), 0 으로 바꾸지 않는다');
        $this->assertSame($v->sale_unpaid_amount_krw_cache !== null && $v->sale_unpaid_amount_krw_cache <= 0, $row['fully_paid']);
        $this->assertEquals($v->unpaid_ratio, $row['unpaid_ratio']);
    }

    public function test_store_skips_other_salesman_vehicle(): void
    {
        $me = $this->salesman('me@a.com');
        $other = $this->salesman('other@a.com');
        $theirs = $this->exportVehicle($other->id, '33다3333');

        $this->signedPost('/api/internal/board/shipping-request', [
            'vehicle_ids' => [$theirs->id], 'shipping_method' => 'CONTAINER', 'salesman_email' => 'me@a.com',
        ])->assertStatus(201)->assertJsonPath('skipped', [$theirs->id]);   // IDOR — 타 영업 차 skip
        $this->assertDatabaseMissing('shipping_requests', ['vehicle_id' => $theirs->id]);
    }

    // ── ①② 서류 다운로드 ─────────────────────────────────────

    public function test_documents_streams_allowed_type_and_logs(): void
    {
        $me = $this->salesman('me@a.com');
        $v = $this->docVehicle($me->id, '44라4444');

        $this->signedGet('/api/internal/board/documents/roro_invoice_packing', ['salesman_email' => 'me@a.com', 'ids' => (string) $v->id])
            ->assertOk();

        $this->assertDatabaseHas('document_access_logs', [
            'vehicle_id' => $v->id, 'document_type' => 'roro_invoice_packing', 'source' => 'board_api', 'actor_email' => 'me@a.com', 'user_id' => null,
        ]);
    }

    public function test_documents_rejects_rrn_bearing_type(): void
    {
        $me = $this->salesman('me@a.com');
        $v = $this->exportVehicle($me->id, '55마5555');
        // 말소서류 = RRN 포함 → board 차단
        $this->signedGet('/api/internal/board/documents/deregistration', ['salesman_email' => 'me@a.com', 'ids' => (string) $v->id])
            ->assertStatus(403);
    }

    public function test_documents_rejects_other_salesman_vehicle(): void
    {
        $me = $this->salesman('me@a.com');
        $other = $this->salesman('other@a.com');
        $theirs = $this->exportVehicle($other->id, '66바6666');

        $this->signedGet('/api/internal/board/documents/roro_contract', ['salesman_email' => 'me@a.com', 'ids' => (string) $theirs->id])
            ->assertStatus(403);
    }

    /** 2026-07-31 (jin) — 판매계약서·인보이스 개방. board 영업이 많이 쓰는 서류. */
    public function test_documents_allows_sales_contract_and_invoice(): void
    {
        $me = $this->salesman('me@a.com');
        $buyer = Buyer::create(['name' => 'GYSII AUTO', 'is_active' => true]);
        $v = $this->docVehicle($me->id, '77사7777', $buyer->id);

        foreach (['sales_contract', 'invoice'] as $type) {
            $this->signedGet('/api/internal/board/documents/'.$type, ['salesman_email' => 'me@a.com', 'ids' => (string) $v->id])
                ->assertOk();

            $this->assertDatabaseHas('document_access_logs', [
                'vehicle_id' => $v->id, 'document_type' => $type, 'source' => 'board_api', 'actor_email' => 'me@a.com',
            ]);
        }
    }

    /**
     * 동질성 가드 — 혼합 묶음이면 매핑이 primary 로만 헤더를 채워 **조용히 틀린 서류**가 나간다.
     * board 는 422 를 "동일 바이어·단일 통화" 안내로 분기한다(board 인계문서 §3).
     */
    public function test_documents_rejects_mixed_buyer_or_currency_for_homogeneous_type(): void
    {
        $me = $this->salesman('me@a.com');
        $a = Buyer::create(['name' => 'BUYER A', 'is_active' => true]);
        $b = Buyer::create(['name' => 'BUYER B', 'is_active' => true]);

        $v1 = $this->docVehicle($me->id, '88아8881', $a->id);
        $v2 = $this->docVehicle($me->id, '88아8882', $b->id);       // 바이어 다름
        $v3 = $this->docVehicle($me->id, '88아8883', $a->id);
        $v3->update(['currency' => 'EUR']);                        // 통화 다름

        foreach (['sales_contract', 'invoice'] as $type) {
            $this->signedGet('/api/internal/board/documents/'.$type,
                ['salesman_email' => 'me@a.com', 'ids' => $v1->id.','.$v2->id])->assertStatus(422);

            $this->signedGet('/api/internal/board/documents/'.$type,
                ['salesman_email' => 'me@a.com', 'ids' => $v1->id.','.$v3->id])->assertStatus(422);
        }

        // 선적 4종은 동질성 대상이 아니다 — 혼합이어도 그대로 발급.
        $this->signedGet('/api/internal/board/documents/roro_contract',
            ['salesman_email' => 'me@a.com', 'ids' => $v1->id.','.$v2->id])->assertOk();
    }

    /** 개방 범위가 새지 않았나 — 위임장·통관SET 은 계속 차단이어야 한다. */
    public function test_documents_still_rejects_non_opened_types(): void
    {
        $me = $this->salesman('me@a.com');
        $v = $this->exportVehicle($me->id, '99자9999');

        foreach (['poa', 'clearance', 'deregistration_contract'] as $type) {
            $this->signedGet('/api/internal/board/documents/'.$type, ['salesman_email' => 'me@a.com', 'ids' => (string) $v->id])
                ->assertStatus(403);
        }
    }

    /**
     * HOMOGENEOUS_TYPES 가 두 컨트롤러에 복제돼 있다. 한쪽에만 type 을 추가하면
     * board 경로에서 조용히 틀린 서류가 나가므로 lockstep 을 강제한다.
     */
    public function test_homogeneous_types_match_between_controllers(): void
    {
        $read = function (string $class) {
            $c = new \ReflectionClass($class);

            return $c->getConstant('HOMOGENEOUS_TYPES');
        };

        $this->assertSame(
            $read(VehicleDocumentController::class),
            $read(InternalDocumentController::class),
            'ERP 화면과 board 프록시의 동질성 대상이 어긋났다',
        );
    }

    // ── 연동 B v3 — board 드로어 바이어/컨사이니 드롭다운 (영업 본인 스코프) ──────

    public function test_buyers_returns_own_active_buyers_only(): void
    {
        $me = $this->salesman('me@a.com');
        $other = $this->salesman('other@a.com');
        $mine = Buyer::create(['name' => 'Mine', 'salesman_id' => $me->id, 'is_active' => true]);
        Buyer::create(['name' => 'MyDead', 'salesman_id' => $me->id, 'is_active' => false]);
        Buyer::create(['name' => 'Theirs', 'salesman_id' => $other->id, 'is_active' => true]);

        $res = $this->signedGet('/api/internal/board/buyers', ['salesman_email' => 'me@a.com'])->assertOk();
        $res->assertJsonPath('count', 1);
        $res->assertJsonFragment(['id' => $mine->id, 'name' => 'Mine']);
        $res->assertJsonMissing(['name' => 'MyDead']);    // 비활성 제외
        $res->assertJsonMissing(['name' => 'Theirs']);    // 타 영업 제외 (IDOR)
    }

    public function test_buyers_response_has_no_pii(): void
    {
        $me = $this->salesman('me@a.com');
        Buyer::create([
            'name' => 'PII', 'salesman_id' => $me->id, 'is_active' => true,
            'contact_phone' => '010-1111-2222', 'contact_email' => 'secret@x.com', 'address' => '비밀주소',
        ]);

        $body = $this->signedGet('/api/internal/board/buyers', ['salesman_email' => 'me@a.com'])->assertOk()->getContent();
        foreach (['010-1111-2222', 'secret@x.com', '비밀주소'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $body, "buyers 응답에 $forbidden 노출 금지");
        }
    }

    public function test_consignees_returns_active_under_owned_buyer(): void
    {
        $me = $this->salesman('me@a.com');
        $buyer = Buyer::create(['name' => 'B', 'salesman_id' => $me->id, 'is_active' => true]);
        $c = Consignee::create(['name' => 'C1', 'buyer_id' => $buyer->id, 'is_active' => true]);
        Consignee::create(['name' => 'Cdead', 'buyer_id' => $buyer->id, 'is_active' => false]);

        $res = $this->signedGet('/api/internal/board/consignees', ['salesman_email' => 'me@a.com', 'buyer_id' => (string) $buyer->id])->assertOk();
        $res->assertJsonPath('count', 1);
        $res->assertJsonFragment(['id' => $c->id, 'name' => 'C1']);
        $res->assertJsonMissing(['name' => 'Cdead']);
    }

    /**
     * 🔓 `scope=all` — ERP super 계정 이메일이면 전 활성 바이어(+ 담당 영업 이름) (jin 2026-10-28 e2e 시험용).
     *    판정은 ERP 가 한다 — board 가 붙인 플래그만으로는 안 열린다.
     */
    public function test_scope_all_opens_every_active_buyer_for_the_erp_super_account(): void
    {
        $me = $this->salesman('me@a.com');
        $other = $this->salesman('other@a.com');
        Buyer::create(['name' => 'Mine', 'salesman_id' => $me->id, 'is_active' => true]);
        Buyer::create(['name' => 'Theirs', 'salesman_id' => $other->id, 'is_active' => true]);
        Buyer::create(['name' => 'Dead', 'salesman_id' => $other->id, 'is_active' => false]);
        User::factory()->create(['email' => 'super@a.com', 'permission' => 'super']);

        $res = $this->signedGet('/api/internal/board/buyers', ['salesman_email' => 'super@a.com', 'scope' => 'all'])->assertOk();
        $res->assertJsonPath('count', 2);
        $res->assertJsonFragment(['name' => 'Theirs', 'salesman_name' => $other->name]);
        $res->assertJsonMissing(['name' => 'Dead']);
    }

    /** 영업·관리가 `scope=all` 을 붙여도 403 — super 외엔 예외가 없다. super 이메일이라도 플래그 없으면 종전(403: Salesman 매핑 없음). */
    public function test_scope_all_is_refused_for_anyone_but_the_super_account(): void
    {
        $me = $this->salesman('me@a.com');
        Buyer::create(['name' => 'Mine', 'salesman_id' => $me->id, 'is_active' => true]);
        User::factory()->create(['email' => 'admin@a.com', 'permission' => 'admin']);
        User::factory()->create(['email' => 'super@a.com', 'permission' => 'super']);

        $this->signedGet('/api/internal/board/buyers', ['salesman_email' => 'me@a.com', 'scope' => 'all'])->assertForbidden();
        $this->signedGet('/api/internal/board/buyers', ['salesman_email' => 'admin@a.com', 'scope' => 'all'])->assertForbidden();
        $this->signedGet('/api/internal/board/buyers', ['salesman_email' => 'super@a.com'])->assertForbidden();
        $this->signedGet('/api/internal/board/consignees', ['salesman_email' => 'me@a.com', 'scope' => 'all', 'buyer_id' => '1'])->assertForbidden();
    }

    /** `scope=all` 컨사이니 — 남의 바이어 밑 활성 컨사이니도 본다(소유 검사만 건너뛴다). */
    public function test_scope_all_consignees_skip_the_ownership_check(): void
    {
        $other = $this->salesman('other@a.com');
        $theirBuyer = Buyer::create(['name' => 'TB', 'salesman_id' => $other->id, 'is_active' => true]);
        $c = Consignee::create(['name' => 'TC', 'buyer_id' => $theirBuyer->id, 'is_active' => true]);
        Consignee::create(['name' => 'Tdead', 'buyer_id' => $theirBuyer->id, 'is_active' => false]);
        User::factory()->create(['email' => 'super@a.com', 'permission' => 'super']);

        $res = $this->signedGet('/api/internal/board/consignees', ['salesman_email' => 'super@a.com', 'scope' => 'all', 'buyer_id' => (string) $theirBuyer->id])->assertOk();
        $res->assertJsonPath('count', 1);
        $res->assertJsonFragment(['id' => $c->id, 'name' => 'TC']);
    }

    public function test_consignees_idor_other_salesman_buyer_returns_empty(): void
    {
        $me = $this->salesman('me@a.com');
        $other = $this->salesman('other@a.com');
        $theirBuyer = Buyer::create(['name' => 'TB', 'salesman_id' => $other->id, 'is_active' => true]);
        Consignee::create(['name' => 'TC', 'buyer_id' => $theirBuyer->id, 'is_active' => true]);

        // 본인 소유 아닌 buyer_id 로 조회 → 빈 목록 (타 영업 컨사이니 열람 차단).
        $res = $this->signedGet('/api/internal/board/consignees', ['salesman_email' => 'me@a.com', 'buyer_id' => (string) $theirBuyer->id])->assertOk();
        $res->assertJsonPath('count', 0);
    }

    // ── v2 선적·B/L 묶음 (2026-06-30 회의) ──────────────────────

    public function test_sync_creates_updates_cancels_and_locks(): void
    {
        $me = $this->salesman('me@a.com');
        $other = $this->salesman('other@a.com');
        $a = $this->exportVehicle($me->id, '11가1111');
        $b = $this->exportVehicle($me->id, '22나2222');
        $c = $this->exportVehicle($me->id, '33다3333');
        $theirs = $this->exportVehicle($other->id, '99자9999');

        // c = 관리 착수(in_progress) → sync 로 못 바꿈(locked)
        ShippingRequest::create(['batch_id' => 'bx', 'vehicle_id' => $c->id, 'shipping_method' => 'RORO', 'requested_by_email' => 'me@a.com', 'status' => 'in_progress', 'requested_at' => now()]);

        // 1차 sync — a,b 생성 / c 잠금 / theirs IDOR skip
        $res = $this->signedPost('/api/internal/board/shipping-requests/sync', [
            'salesman_email' => 'me@a.com',
            'bundles' => [['shipping_method' => 'RORO', 'vehicle_ids' => [$a->id, $b->id, $c->id, $theirs->id]]],
        ])->assertOk();
        $res->assertJsonCount(2, 'created');
        $res->assertJsonPath('locked.0', $c->id);
        $res->assertJsonPath('skipped.0', $theirs->id);
        $this->assertDatabaseHas('shipping_requests', ['vehicle_id' => $a->id, 'status' => 'requested']);
        $this->assertDatabaseMissing('shipping_requests', ['vehicle_id' => $theirs->id]);

        // 2차 sync — b 빠짐 → b 자동취소 / a 갱신(CONTAINER)
        $res2 = $this->signedPost('/api/internal/board/shipping-requests/sync', [
            'salesman_email' => 'me@a.com',
            'bundles' => [['shipping_method' => 'CONTAINER', 'vehicle_ids' => [$a->id]]],
        ])->assertOk();
        $res2->assertJsonPath('updated.0', $a->id);
        $res2->assertJsonPath('cancelled.0', $b->id);
        $this->assertDatabaseHas('shipping_requests', ['vehicle_id' => $b->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('shipping_requests', ['vehicle_id' => $a->id, 'shipping_method' => 'CONTAINER']);
    }

    /** 🔇 변경 없는 requested 행은 no-op — 선언형 sync 가 기존 묶음을 그대로 실어 와도 갱신·알람 재발사·updated 집계가 없다 (board 요청 2026-10-14). */
    public function test_sync_leaves_unchanged_requested_rows_alone(): void
    {
        $me = $this->salesman('me@a.com');
        $a = $this->exportVehicle($me->id, '11가1111');
        $b = $this->exportVehicle($me->id, '22나2222');
        $payload = ['salesman_email' => 'me@a.com', 'bundles' => [['shipping_method' => 'RORO', 'vehicle_ids' => [$a->id]]]];

        $this->signedPost('/api/internal/board/shipping-requests/sync', $payload)->assertOk()->assertJsonCount(1, 'created');
        $row = ShippingRequest::where('vehicle_id', $a->id)->firstOrFail();
        $alarm = TaskAlarm::where('type', 'shipping_requested')->where('vehicle_id', $a->id)->firstOrFail();
        $this->travel(5)->minutes();

        // 같은 묶음 그대로 + 새 차 b 추가 → a 는 손대지 않고 b 만 생성
        $payload['bundles'][0]['vehicle_ids'] = [$a->id, $b->id];
        $res = $this->signedPost('/api/internal/board/shipping-requests/sync', $payload)->assertOk();

        $res->assertJsonCount(1, 'created')->assertJsonCount(0, 'updated')->assertJsonCount(0, 'skipped')->assertJsonCount(0, 'cancelled');
        $this->assertEquals($row->requested_at, $row->fresh()->requested_at, 'requested_at 이 갱신되면 안 된다');
        $this->assertEquals($alarm->updated_at, $alarm->fresh()->updated_at, '관리 알람이 재발사되면 안 된다');

        // 속성이 하나라도 다르면 종전대로 갱신
        $payload['bundles'][0]['shipping_method'] = 'CONTAINER';
        $this->signedPost('/api/internal/board/shipping-requests/sync', $payload)->assertOk()->assertJsonCount(2, 'updated');
        $this->assertNotEquals($row->requested_at, $row->fresh()->requested_at);
    }

    public function test_sync_empty_bundles_cancels_all_requested_and_keeps_in_progress_locked(): void
    {
        // 마지막 묶음 취소 = board 가 bundles:[] 전송 → 본인 requested 전체 자동취소.
        // (present·min:1 제거 전엔 422 로 거부돼 조용히 실패하던 회귀 방지.)
        $me = $this->salesman('me@a.com');
        $a = $this->exportVehicle($me->id, '11가1111');
        $c = $this->exportVehicle($me->id, '33다3333');

        ShippingRequest::create(['batch_id' => 'ba', 'vehicle_id' => $a->id, 'shipping_method' => 'RORO', 'requested_by_email' => 'me@a.com', 'status' => 'requested', 'requested_at' => now()]);
        ShippingRequest::create(['batch_id' => 'bc', 'vehicle_id' => $c->id, 'shipping_method' => 'RORO', 'requested_by_email' => 'me@a.com', 'status' => 'in_progress', 'requested_at' => now()]);

        $res = $this->signedPost('/api/internal/board/shipping-requests/sync', [
            'salesman_email' => 'me@a.com',
            'bundles' => [],
        ])->assertOk();

        $res->assertJsonPath('cancelled.0', $a->id);
        $res->assertJsonCount(0, 'created');
        $res->assertJsonCount(0, 'updated');
        $this->assertDatabaseHas('shipping_requests', ['vehicle_id' => $a->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('shipping_requests', ['vehicle_id' => $c->id, 'status' => 'in_progress']);
    }

    public function test_bundle_fx_missing_is_not_fake_fully_paid(): void
    {
        // ⚠️ cash_audit 교훈 — 환율 미입력(cache null)을 0 완납으로 coerce 금지.
        $me = $this->salesman('me@a.com');
        $v = Vehicle::create(['vehicle_number' => '44라4444', 'sales_channel' => 'export', 'salesman_id' => $me->id, 'sale_price' => 500, 'currency' => 'USD', 'exchange_rate' => 0]);
        ShippingRequest::create(['batch_id' => 'bz', 'vehicle_id' => $v->id, 'shipping_method' => 'RORO', 'requested_by_email' => 'me@a.com', 'status' => 'requested', 'requested_at' => now()]);

        $res = $this->signedGet('/api/internal/board/bundles', ['salesman_email' => 'me@a.com'])->assertOk();
        $res->assertJsonPath('data.0.fx_missing_count', 1);
        $res->assertJsonPath('data.0.unpaid_total_krw', 0);
        $res->assertJsonPath('data.0.fully_paid', false);
    }

    public function test_bl_request_sets_status_and_blocks_other_salesman(): void
    {
        $me = $this->salesman('me@a.com');
        $this->salesman('other@a.com');
        $v = $this->exportVehicle($me->id, '55마5555');
        ShippingRequest::create(['batch_id' => 'bb', 'vehicle_id' => $v->id, 'shipping_method' => 'RORO', 'requested_by_email' => 'me@a.com', 'status' => 'in_progress', 'requested_at' => now()]);

        // 타 영업이 내 batch 에 bl-request → 403 (IDOR)
        $this->signedPost('/api/internal/board/bundles/bb/bl-request', ['salesman_email' => 'other@a.com', 'bl_type' => 'surrender'])
            ->assertStatus(403);

        // 본인 → bl_status=requested + bl_type + 관리 알람
        $this->signedPost('/api/internal/board/bundles/bb/bl-request', ['salesman_email' => 'me@a.com', 'bl_type' => 'surrender'])
            ->assertOk();
        $this->assertDatabaseHas('shipping_requests', ['batch_id' => 'bb', 'bl_status' => 'requested', 'bl_type' => 'surrender']);
        $this->assertDatabaseHas('task_alarms', ['type' => 'bl_requested', 'vehicle_id' => $v->id, 'target_role' => '관리']);
    }

    public function test_change_request_requires_own_in_progress(): void
    {
        $me = $this->salesman('me@a.com');
        $v = $this->exportVehicle($me->id, '66바6666');
        $sr = ShippingRequest::create(['batch_id' => 'bc', 'vehicle_id' => $v->id, 'shipping_method' => 'RORO', 'requested_by_email' => 'me@a.com', 'status' => 'requested', 'requested_at' => now()]);

        // requested(관리 미착수) → 변경요청 대상 아님 403
        $this->signedPost('/api/internal/board/shipping-requests/change-request', ['salesman_email' => 'me@a.com', 'vehicle_id' => $v->id, 'note' => 'x'])
            ->assertStatus(403);

        // in_progress → 플래그 + 관리 알람
        $sr->update(['status' => 'in_progress']);
        $this->signedPost('/api/internal/board/shipping-requests/change-request', ['salesman_email' => 'me@a.com', 'vehicle_id' => $v->id, 'note' => '바꿔주세요'])
            ->assertOk();
        $this->assertNotNull(ShippingRequest::find($sr->id)->change_requested_at);
        $this->assertDatabaseHas('task_alarms', ['type' => 'shipping_change_requested', 'vehicle_id' => $v->id, 'target_role' => '관리']);
    }

    public function test_bundle_surrender_unpaid_warning(): void
    {
        $me = $this->salesman('me@a.com');
        $v = Vehicle::create(['vehicle_number' => '77사7777', 'sales_channel' => 'export', 'salesman_id' => $me->id, 'sale_price' => 1000, 'currency' => 'USD', 'exchange_rate' => 1200]);
        ShippingRequest::create(['batch_id' => 'bw', 'vehicle_id' => $v->id, 'shipping_method' => 'RORO', 'bl_type' => 'surrender', 'bl_status' => 'requested', 'requested_by_email' => 'me@a.com', 'status' => 'in_progress', 'requested_at' => now()]);

        $res = $this->signedGet('/api/internal/board/bundles', ['salesman_email' => 'me@a.com'])->assertOk();
        $res->assertJsonPath('data.0.surrender_unpaid_warning', true);
    }

    public function test_bundles_returns_buyer_consignee_objects_with_options(): void
    {
        // board 선언형 sync 재전송용 — buyer/consignee 는 {id,name} 객체 + consignees 옵션 필수.
        $me = $this->salesman('me@a.com');
        $buyer = Buyer::create(['name' => 'TOKYO', 'is_active' => true, 'country_id' => null, 'salesman_id' => $me->id]);
        $c1 = Consignee::create(['name' => 'C1', 'buyer_id' => $buyer->id, 'is_active' => true]);
        $v = $this->exportVehicle($me->id, '11가1111');
        $v->update(['buyer_id' => $buyer->id]);
        ShippingRequest::create(['batch_id' => 'bk', 'vehicle_id' => $v->id, 'buyer_id' => $buyer->id, 'consignee_id' => $c1->id, 'shipping_method' => 'RORO', 'requested_by_email' => 'me@a.com', 'status' => 'requested', 'requested_at' => now()]);

        $res = $this->signedGet('/api/internal/board/bundles', ['salesman_email' => 'me@a.com'])->assertOk();
        $res->assertJsonPath('data.0.buyer.id', $buyer->id);
        $res->assertJsonPath('data.0.buyer.name', 'TOKYO');
        $res->assertJsonPath('data.0.consignee.id', $c1->id);
        $res->assertJsonPath('data.0.consignees.0.id', $c1->id);   // 편집용 컨사이니 옵션
    }

    public function test_bl_cancel_resets_status_idor_and_blocks_after_issued(): void
    {
        $me = $this->salesman('me@a.com');
        $this->salesman('other@a.com');
        $v = $this->exportVehicle($me->id, '22나2222');
        ShippingRequest::create(['batch_id' => 'bd', 'vehicle_id' => $v->id, 'shipping_method' => 'RORO', 'bl_type' => 'surrender', 'bl_status' => 'requested', 'requested_by_email' => 'me@a.com', 'status' => 'in_progress', 'requested_at' => now()]);

        // 타 영업 무름 → 403 (IDOR)
        $this->signedPost('/api/internal/board/bundles/bd/bl-cancel', ['salesman_email' => 'other@a.com'])->assertStatus(403);

        // 본인 → bl_status none (bl_type 유지)
        $this->signedPost('/api/internal/board/bundles/bd/bl-cancel', ['salesman_email' => 'me@a.com'])->assertOk();
        $this->assertDatabaseHas('shipping_requests', ['batch_id' => 'bd', 'bl_status' => 'none', 'bl_type' => 'surrender']);

        // 관리 발급(issued) 후 = 무름 불가 409
        ShippingRequest::where('batch_id', 'bd')->update(['bl_status' => 'issued']);
        $this->signedPost('/api/internal/board/bundles/bd/bl-cancel', ['salesman_email' => 'me@a.com'])->assertStatus(409);
    }

    // ── 환율 read (/rates) — board 가 car-erp 값 받아쓰기 ──────────────────

    public function test_rates_returns_car_erp_rates_without_scope(): void
    {
        // 캐시 프라임 → getRates 는 네이버 호출 없이 캐시값 반환 (전신환 매입률 원본 그대로).
        Cache::put('exchange_rates', ['USD' => 1518.4, 'JPY' => 943.0, 'EUR' => 1738.8], 60);
        Cache::put('exchange_rates_fetched_at', '2026-07-03 15:00', 60);

        // salesman_email 없이(스코프 없음) 호출 → 200
        $res = $this->signedGet('/api/internal/board/rates', [])->assertOk();

        $res->assertJsonPath('rates.USD', 1518.4);
        $res->assertJsonPath('rates.EUR', 1738.8);   // board 가 쓰는 USD/EUR
        $res->assertJsonPath('fetched_at', '2026-07-03 15:00');
        $res->assertJsonPath('source', 'naver_전신환매입률');
    }

    // 마감환율 블록 (jin 2026-11-27) — 대시보드와 같은 값 · 날짜 지정 조회
    public function test_rates_carries_the_closing_block_and_accepts_a_closing_date(): void
    {
        Carbon::setTestNow('2026-11-27 10:00:00');   // 금요일
        Http::fake(['*' => Http::response('', 500)]);
        $row = fn (string $cur, string $date, float $rate, ?float $base) => DailyExchangeRate::create(['currency' => $cur, 'rate_date' => $date, 'rate' => $rate, 'base_rate' => $base, 'source' => 'test']);
        $row('USD', '2026-11-20', 1500.1, null);      // 금 — 매매기준율이 없는 옛 행
        $row('USD', '2026-11-26', 1516.4, 1531.5);    // 목 = 전날 마감
        $row('EUR', '2026-11-26', 1650.6, 1667.2);
        $row('USD', '2026-11-27', 1520.0, 1535.0);    // 오늘 값은 「전날 마감」이 아니다

        // 인자 없음 = 대시보드와 같은 값
        $c = $this->signedGet('/api/internal/board/rates', [])->assertOk()->json('closing');
        $dash = DailyExchangeRate::closingSummary();
        $this->assertSame('2026-11-26', $c['date']);
        $this->assertFalse($c['stale']);
        $this->assertSame(1516.4, (float) $c['receive']['USD']);
        $this->assertSame(1667.2, (float) $c['base']['EUR']);
        $this->assertNull($c['receive']['JPY'], '없는 통화는 null');
        $this->assertSame($dash['rows']['receive'], $c['receive']);
        $this->assertSame($dash['date'], $c['date']);

        // 날짜 지정 — 주말(11-22 일)은 직전 영업일(11-20) 값, date 는 실제 값이 있는 날, stale 은 늘 false
        $res = $this->signedGet('/api/internal/board/rates', ['closing_date' => '2026-11-22'])->assertOk();
        $this->assertArrayHasKey('rates', $res->json(), '기존 키는 그대로');
        $past = $res->json('closing');
        $this->assertSame('2026-11-20', $past['date']);
        $this->assertFalse($past['stale']);
        $this->assertSame(1500.1, (float) $past['receive']['USD']);
        $this->assertNull($past['base']['USD'], '매매기준율이 없는 옛 날짜는 null');

        // 그날 값이 있으면 그날 것(그날 포함)
        $this->assertSame(1516.4, (float) $this->signedGet('/api/internal/board/rates', ['closing_date' => '2026-11-26'])->json('closing.receive.USD'));

        // 그날 이전 데이터가 없으면 closing 은 null · 날짜 형식이 틀리면 거절
        $this->assertNull($this->signedGet('/api/internal/board/rates', ['closing_date' => '2026-01-05'])->assertOk()->json('closing'));
        $this->signedGet('/api/internal/board/rates', ['closing_date' => '11/22'])->assertStatus(422);
        Carbon::setTestNow();
    }

    public function test_rates_requires_valid_hmac(): void
    {
        Cache::put('exchange_rates', ['USD' => 1518.4], 60);

        // 서명 없이 → 401 (전역값이라도 인증은 필수)
        $this->get('/api/internal/board/rates?')->assertStatus(401);
    }

    // ── 2026-11 ③ 포털 적립금 (jin 10-28 «적립금만») — /by-buyer savings_balances[] · GET /buyers/{id}/savings ──

    /** 통화별 잔액 = 바이어탭과 같은 값(최신 행 balance 스냅샷) · balance_krw = 적립 시점 환율. 행 없는 바이어는 []. */
    public function test_by_buyer_carries_savings_balances_per_currency(): void
    {
        $me = $this->salesman('me@a.com');
        $rich = Buyer::create(['name' => 'RICH', 'is_active' => true, 'salesman_id' => $me->id]);
        $poor = Buyer::create(['name' => 'POOR', 'is_active' => true, 'salesman_id' => $me->id]);
        Vehicle::create(['vehicle_number' => '11가1111', 'sales_channel' => 'export', 'salesman_id' => $me->id, 'sale_price' => 1000, 'currency' => 'USD', 'exchange_rate' => 1200, 'buyer_id' => $rich->id]);
        Vehicle::create(['vehicle_number' => '22나2222', 'sales_channel' => 'export', 'salesman_id' => $me->id, 'sale_price' => 500, 'currency' => 'USD', 'exchange_rate' => 1200, 'buyer_id' => $poor->id]);
        SavingsStatus::create(['buyer_id' => $rich->id, 'currency' => 'USD', 'transaction_type' => 'EARNED', 'savings' => 100, 'balance' => 100, 'exchange_rate' => 1300]);
        SavingsStatus::create(['buyer_id' => $rich->id, 'currency' => 'USD', 'transaction_type' => 'USED', 'savings' => -30, 'balance' => 70]);
        SavingsStatus::create(['buyer_id' => $rich->id, 'currency' => 'JPY', 'transaction_type' => 'EARNED', 'savings' => 5000, 'balance' => 5000, 'exchange_rate' => 9]);

        $res = $this->signedGet('/api/internal/board/by-buyer', ['salesman_email' => 'me@a.com'])->assertOk();
        $rows = collect($res->json('data'))->keyBy('buyer');

        $usd = collect($rows['RICH']['savings_balances'])->firstWhere('currency', 'USD');
        $this->assertSame(70.0, (float) $usd['balance']);
        $this->assertSame(91000, $usd['balance_krw'], '70 USD × 적립 시점 환율 1300');
        $jpy = collect($rows['RICH']['savings_balances'])->firstWhere('currency', 'JPY');
        $this->assertSame(45000, $jpy['balance_krw']);
        $this->assertSame([], $rows['POOR']['savings_balances']);

        // 화면(바이어탭)과 같은 값 — 단일 출처 SavingsLedger::balances()
        $screen = app(SavingsLedger::class)->balances($rich->id);
        ksort($screen);
        $this->assertSame(['JPY' => 5000.0, 'USD' => 70.0], $screen);
    }

    /** 이력 = 최신순 · limit(기본 20 · 최대 100) · 차량번호 동봉 · note 는 절대 안 나간다. */
    public function test_buyer_savings_history_is_newest_first_without_notes(): void
    {
        $me = $this->salesman('me@a.com');
        $b = Buyer::create(['name' => 'RICH', 'is_active' => true, 'salesman_id' => $me->id]);
        $v = $this->exportVehicle($me->id, '33다3333');
        $r1 = SavingsStatus::create(['buyer_id' => $b->id, 'currency' => 'USD', 'transaction_type' => 'EARNED', 'savings' => 100, 'balance' => 100, 'exchange_rate' => 1300, 'note' => 'SECRET-NOTE-ONE']);
        $r2 = SavingsStatus::create(['buyer_id' => $b->id, 'currency' => 'USD', 'transaction_type' => 'USED', 'savings' => -30, 'balance' => 70, 'vehicle_id' => $v->id, 'note' => 'SECRET-NOTE-TWO']);
        $r3 = SavingsStatus::create(['buyer_id' => $b->id, 'currency' => 'USD', 'transaction_type' => 'ADJUSTMENT', 'savings' => 5, 'balance' => 75, 'note' => '사유는 내부용']);

        $res = $this->signedGet('/api/internal/board/buyers/'.$b->id.'/savings', ['salesman_email' => 'me@a.com', 'limit' => '2'])->assertOk();
        $res->assertJsonPath('buyer_id', $b->id)
            ->assertJsonPath('balances.0.currency', 'USD')
            ->assertJsonPath('balances.0.balance', 75)
            ->assertJsonPath('history.0.id', $r3->id)
            ->assertJsonPath('history.0.type', 'ADJUSTMENT')
            ->assertJsonPath('history.1.id', $r2->id)
            ->assertJsonPath('history.1.amount', -30)
            ->assertJsonPath('history.1.vehicle_number', '33다3333')
            ->assertJsonCount(2, 'history');
        $this->assertStringNotContainsString('SECRET-NOTE', $res->getContent());
        $this->assertStringNotContainsString('내부용', $res->getContent());
        $this->assertStringNotContainsString('"note"', $res->getContent());

        // limit 상한 100 · 기본 20
        $this->signedGet('/api/internal/board/buyers/'.$b->id.'/savings', ['salesman_email' => 'me@a.com', 'limit' => '999'])->assertOk()->assertJsonCount(3, 'history');
        $this->signedGet('/api/internal/board/buyers/'.$b->id.'/savings', ['salesman_email' => 'me@a.com'])->assertOk()->assertJsonCount(3, 'history');
        $this->assertNotNull($r1);
    }

    /** IDOR — 남의 바이어·없는 id·지운 바이어 = 404(목록과 달리 빈 응답이 아니다). */
    public function test_buyer_savings_of_someone_else_is_404(): void
    {
        $me = $this->salesman('me@a.com');
        $other = $this->salesman('other@a.com');
        $theirs = Buyer::create(['name' => 'THEIRS', 'is_active' => true, 'salesman_id' => $other->id]);
        $gone = Buyer::create(['name' => 'GONE', 'is_active' => true, 'salesman_id' => $me->id]);
        SavingsStatus::create(['buyer_id' => $theirs->id, 'currency' => 'USD', 'transaction_type' => 'EARNED', 'savings' => 100, 'balance' => 100]);
        $gone->delete();

        $this->signedGet('/api/internal/board/buyers/'.$theirs->id.'/savings', ['salesman_email' => 'me@a.com'])->assertNotFound();
        $this->signedGet('/api/internal/board/buyers/999999/savings', ['salesman_email' => 'me@a.com'])->assertNotFound();
        $this->signedGet('/api/internal/board/buyers/'.$gone->id.'/savings', ['salesman_email' => 'me@a.com'])->assertNotFound();
    }

    /** 환율 없는 적립분이 섞이면 balance_krw 는 null — 반쪽 원화를 보여 주지 않는다. */
    public function test_savings_balance_krw_is_null_when_a_lot_has_no_rate(): void
    {
        $me = $this->salesman('me@a.com');
        $b = Buyer::create(['name' => 'NORATE', 'is_active' => true, 'salesman_id' => $me->id]);
        SavingsStatus::create(['buyer_id' => $b->id, 'currency' => 'EUR', 'transaction_type' => 'EARNED', 'savings' => 100, 'balance' => 100]);

        $res = $this->signedGet('/api/internal/board/buyers/'.$b->id.'/savings', ['salesman_email' => 'me@a.com'])->assertOk();
        $res->assertJsonPath('balances.0.balance', 100)->assertJsonPath('balances.0.balance_krw', null);
    }

    // ── 2026-11 ② 송금인 전용 전송 POST /vehicles/{id}/remitter (§14-2) — 덮어쓰기 · no-op · 403 · 422 ──

    /** 덮어쓰기 + had_previous + updated 는 실제로 바뀐 칸만. 감사 = 이름 평문 · ID 가림. 응답에 ID 값 없음. */
    public function test_remitter_endpoint_overwrites_and_audits(): void
    {
        $me = $this->salesman('me@a.com');
        $user = User::factory()->create(['email' => 'me@a.com', 'permission' => 'user', 'role' => '영업']);
        $v = $this->exportVehicle($me->id, '51가5101');

        $first = $this->signedPost('/api/internal/board/vehicles/'.$v->id.'/remitter', ['salesman_email' => 'me@a.com', 'remitter_name' => ' JOHN DOE ', 'remitter_id' => 'AB1234567'])->assertOk();
        $first->assertJsonPath('vehicle_id', $v->id)->assertJsonPath('had_previous', false)->assertJsonPath('updated', ['remitter_name', 'remitter_id']);
        $this->assertStringNotContainsString('AB1234567', $first->getContent());

        $second = $this->signedPost('/api/internal/board/vehicles/'.$v->id.'/remitter', ['salesman_email' => 'me@a.com', 'remitter_name' => 'JANE ROE', 'remitter_id' => ''])->assertOk();
        $second->assertJsonPath('had_previous', true)->assertJsonPath('updated', ['remitter_name']);

        $v->refresh();
        $this->assertSame('JANE ROE', $v->remitter_name, '동봉과 달리 덮어쓴다');
        $this->assertSame('AB1234567', $v->remitter_id, '빈 문자열은 비우지 않고 무시');

        $rows = AuditLog::where('auditable_id', $v->id)->whereIn('column_name', ['remitter_name', 'remitter_id'])->orderBy('id')->get();
        $this->assertSame(['remitter_name', 'remitter_id', 'remitter_name'], $rows->pluck('column_name')->all());
        $this->assertSame('JANE ROE', $rows->last()->new_value);
        $this->assertSame(AuditLog::MASKED_COLUMNS['remitter_id'], $rows[1]->new_value);
        $this->assertSame($user->id, $rows->last()->user_id, '행위자 = salesman_email 의 User(§8 #56)');
    }

    // ── 2026-11-12 탁송 배차 — 보관위치 GET/POST (§16) ──

    public function test_stock_location_endpoint_overwrites_audits_and_returns_previous(): void
    {
        $me = $this->salesman('me@a.com');
        $user = User::factory()->create(['email' => 'me@a.com', 'permission' => 'user', 'role' => '영업', 'name' => '김영업']);
        $v = $this->exportVehicle($me->id, '61가6101');
        $v->forceFill(['stock_location' => '홈플', 'stock_location_note' => '처음'])->save();

        $res = $this->signedPost('/api/internal/board/vehicles/'.$v->id.'/stock-location', ['salesman_email' => 'me@a.com', 'stock_location' => '야드', 'stock_location_note' => ' 2열 끝 '])->assertOk();
        $res->assertJsonPath('stock_location', '야드')->assertJsonPath('stock_location_note', '2열 끝')
            ->assertJsonPath('previous.stock_location', '홈플')->assertJsonPath('previous.note', '처음')
            ->assertJsonPath('updated', ['stock_location', 'stock_location_note']);
        $v->refresh();
        $this->assertSame('야드', $v->stock_location, '동봉과 달리 덮어쓴다');

        // 비고 키를 안 보내면 그대로 · 빈 문자열이면 비움
        $this->signedPost('/api/internal/board/vehicles/'.$v->id.'/stock-location', ['salesman_email' => 'me@a.com', 'stock_location' => '화물'])->assertOk()->assertJsonPath('stock_location_note', '2열 끝');
        $this->signedPost('/api/internal/board/vehicles/'.$v->id.'/stock-location', ['salesman_email' => 'me@a.com', 'stock_location' => '화물', 'stock_location_note' => ''])->assertOk()->assertJsonPath('stock_location_note', null)->assertJsonPath('updated', ['stock_location_note']);

        $rows = AuditLog::where('auditable_id', $v->id)->whereIn('column_name', ['stock_location', 'stock_location_note'])->orderBy('id')->get();
        // 픽스처 저장 2 + POST① 2 + POST② 1(보관위치만) + POST③ 1(비고 비움) — 같은 값은 안 남는다
        $this->assertEqualsCanonicalizing(['stock_location', 'stock_location_note', 'stock_location', 'stock_location_note', 'stock_location', 'stock_location_note'], $rows->pluck('column_name')->all(), '감사 = 실제로 바뀐 칸만(한 저장 안의 순서는 AUDITED_COLUMNS 순)');
        $this->assertSame($user->id, $rows->last()->user_id, '행위자 = salesman_email 의 User');

        // GET — 현재값 + 마지막 변경자 + 이 회사의 목록
        $get = $this->signedGet('/api/internal/board/vehicles/'.$v->id.'/stock-location', ['salesman_email' => 'me@a.com'])->assertOk();
        $get->assertJsonPath('stock_location', '화물')->assertJsonPath('stock_location_note', null)->assertJsonPath('updated_by_name', '김영업')->assertJsonPath('options', Vehicle::stockLocations());
        $this->assertNotNull($get->json('updated_at'));
    }

    /** 목록 밖 값 = 422 · 남의 차 = 403(GET/POST 둘 다) · 감사 전 차의 GET 은 updated_at null. */
    public function test_stock_location_endpoint_validation_and_scope(): void
    {
        $me = $this->salesman('me@a.com');
        $other = $this->salesman('other@a.com');
        $mine = $this->exportVehicle($me->id, '61가6102');
        $theirs = $this->exportVehicle($other->id, '61가6103');

        $this->signedPost('/api/internal/board/vehicles/'.$mine->id.'/stock-location', ['salesman_email' => 'me@a.com', 'stock_location' => '없는곳'])->assertStatus(422);
        $this->signedPost('/api/internal/board/vehicles/'.$theirs->id.'/stock-location', ['salesman_email' => 'me@a.com', 'stock_location' => '야드'])->assertStatus(403);
        $this->signedGet('/api/internal/board/vehicles/'.$theirs->id.'/stock-location', ['salesman_email' => 'me@a.com'])->assertStatus(403);
        $this->assertNull($theirs->fresh()->stock_location);

        $this->signedGet('/api/internal/board/vehicles/'.$mine->id.'/stock-location', ['salesman_email' => 'me@a.com'])->assertOk()
            ->assertJsonPath('stock_location', null)->assertJsonPath('updated_at', null)->assertJsonPath('updated_by_name', null);
    }

    /** 같은 값이면 no-op — updated [] · 감사 행 0. */
    public function test_remitter_endpoint_same_values_are_a_noop(): void
    {
        $me = $this->salesman('me@a.com');
        $v = $this->exportVehicle($me->id, '51가5102');
        $this->signedPost('/api/internal/board/vehicles/'.$v->id.'/remitter', ['salesman_email' => 'me@a.com', 'remitter_name' => 'JOHN', 'remitter_id' => 'AB1'])->assertOk();
        $before = AuditLog::where('auditable_id', $v->id)->count();

        $this->signedPost('/api/internal/board/vehicles/'.$v->id.'/remitter', ['salesman_email' => 'me@a.com', 'remitter_name' => 'JOHN', 'remitter_id' => 'AB1'])
            ->assertOk()->assertJsonPath('updated', [])->assertJsonPath('had_previous', true);
        $this->assertSame($before, AuditLog::where('auditable_id', $v->id)->count());
    }

    /** IDOR — 남의 차·없는 차·지운 차 = 403(§2, 선적요청과 같은 코드). 이름 없음·길이 초과 = 422. */
    public function test_remitter_endpoint_scope_and_validation(): void
    {
        $me = $this->salesman('me@a.com');
        $other = $this->salesman('other@a.com');
        $theirs = $this->exportVehicle($other->id, '51가5103');
        $mine = $this->exportVehicle($me->id, '51가5104');
        $gone = $this->exportVehicle($me->id, '51가5105');
        $gone->delete();

        $this->signedPost('/api/internal/board/vehicles/'.$theirs->id.'/remitter', ['salesman_email' => 'me@a.com', 'remitter_name' => 'X'])->assertForbidden();
        $this->signedPost('/api/internal/board/vehicles/999999/remitter', ['salesman_email' => 'me@a.com', 'remitter_name' => 'X'])->assertForbidden();
        $this->signedPost('/api/internal/board/vehicles/'.$gone->id.'/remitter', ['salesman_email' => 'me@a.com', 'remitter_name' => 'X'])->assertForbidden();
        $this->assertNull($theirs->fresh()->remitter_name);

        $this->signedPost('/api/internal/board/vehicles/'.$mine->id.'/remitter', ['salesman_email' => 'me@a.com', 'remitter_name' => ''])->assertStatus(422);
        $this->signedPost('/api/internal/board/vehicles/'.$mine->id.'/remitter', ['salesman_email' => 'me@a.com', 'remitter_name' => str_repeat('A', 101)])->assertStatus(422);
        $this->signedPost('/api/internal/board/vehicles/'.$mine->id.'/remitter', ['salesman_email' => 'me@a.com', 'remitter_name' => 'OK', 'remitter_id' => str_repeat('1', 65)])->assertStatus(422);
    }

    // ── 2026-11 ②-주소·전화 GET /buyers/{id} (§3 서류 생성용 예외) ──

    /** 본인 바이어 = 주소·전화 그대로(자유서식) · 비면 null · contact_name/email/memo 는 안 나감 · 비활성도 읽음 · 접근 기록 1행. */
    public function test_buyer_show_opens_address_and_phone_with_an_access_log(): void
    {
        $me = $this->salesman('me@a.com');
        $b = Buyer::create(['name' => 'ATLAS', 'is_active' => false, 'salesman_id' => $me->id,
            'address' => 'Rr. Durresi 12, Tirana', 'contact_phone' => '+355 69 123 4567', 'contact_name' => 'SECRET CONTACT', 'contact_email' => 'secret@x.com', 'memo' => 'SECRET MEMO']);
        $empty = Buyer::create(['name' => 'EMPTY', 'is_active' => true, 'salesman_id' => $me->id, 'address' => '  ', 'contact_phone' => null]);

        $res = $this->signedGet('/api/internal/board/buyers/'.$b->id, ['salesman_email' => 'me@a.com'])->assertOk();
        $res->assertExactJson(['id' => $b->id, 'name' => 'ATLAS', 'country' => null, 'address' => 'Rr. Durresi 12, Tirana', 'phone' => '+355 69 123 4567']);   // 신용도는 이 통로에 없다(11-11 jin — 별도 /credit)
        $this->assertStringNotContainsString('SECRET', $res->getContent());

        $this->signedGet('/api/internal/board/buyers/'.$empty->id, ['salesman_email' => 'me@a.com'])->assertOk()
            ->assertJsonPath('address', null)->assertJsonPath('phone', null);

        $log = AuditLog::where('auditable_type', Buyer::class)->where('auditable_id', $b->id)->where('action', 'board_buyer_contact_read')->get();
        $this->assertCount(1, $log);
        $this->assertSame('me@a.com', $log->first()->old_value);
        $this->assertSame(0, AuditLog::where('action', 'board_buyer_credit_read')->count());   // 연락처 통로는 신용도 기록을 안 남긴다
    }

    /**
     * 🧮 신용도 전용 통로(2026-11-11 jin «그 바이어의 신용도만 가져와. 무슨 영업이랑 매칭을 하고 연락처를 가져온다고») —
     * 바이어 id 만(차를 판 영업 ≠ 담당 영업이어도 나온다, ssancarerp 14%), 연락처 ❌, 접근 기록 1행. 이력 없으면 0·'-'·false.
     */
    public function test_buyer_credit_is_by_buyer_id_only_without_contact(): void
    {
        $me = $this->salesman('me@a.com');
        $other = $this->salesman('other@a.com');
        $theirs = Buyer::create(['name' => 'THEIRS', 'is_active' => true, 'salesman_id' => $other->id, 'contact_phone' => '010', 'address' => 'SECRET ADDR']);
        $gone = Buyer::create(['name' => 'GONE', 'is_active' => true, 'salesman_id' => $me->id]);
        $gone->delete();

        $res = $this->signedGet('/api/internal/board/buyers/'.$theirs->id.'/credit', ['salesman_email' => 'me@a.com'])->assertOk();   // 남의 담당 바이어도 신용도는 나온다
        $res->assertExactJson(['buyer_id' => $theirs->id, 'credit_score' => 0, 'credit_grade' => '-', 'credit_available' => false]);
        $this->assertStringNotContainsString('010', $res->getContent());
        $this->assertStringNotContainsString('SECRET', $res->getContent());
        $this->signedGet('/api/internal/board/buyers/'.$gone->id.'/credit', ['salesman_email' => 'me@a.com'])->assertNotFound();
        $this->signedGet('/api/internal/board/buyers/999999/credit', ['salesman_email' => 'me@a.com'])->assertNotFound();

        $log = AuditLog::where('auditable_type', Buyer::class)->where('auditable_id', $theirs->id)->where('action', 'board_buyer_credit_read')->get();
        $this->assertCount(1, $log);
        $this->assertSame('me@a.com', $log->first()->old_value);
        $this->assertSame('-/0', $log->first()->new_value);
        $this->assertSame(0, AuditLog::where('action', 'board_buyer_contact_read')->count());   // 연락처 기록은 안 생긴다
    }

    // 바이어 전체 기준 요약 (jin 2026-11-27 «클레임이 있는 바이어만») — 클레임 담당자 창, 전 영업 합계, 클레임 차로만 열린다
    public function test_buyer_summary_is_buyer_wide_and_opens_only_with_a_claim_context(): void
    {
        $me = $this->salesman('me@a.com');
        $other = $this->salesman('other@a.com');
        $b = Buyer::create(['name' => 'WIDE', 'is_active' => true, 'salesman_id' => $other->id, 'contact_phone' => '010', 'address' => 'SECRET ADDR']);
        $car = fn (string $no, $sm, string $cur, ?float $rate, float $price, float $paid, int $monthsAgo) => tap(Vehicle::create([
            'vehicle_number' => $no, 'sales_channel' => 'export', 'salesman_id' => $sm->id, 'buyer_id' => $b->id,
            'purchase_price' => 1_000_000, 'sale_price' => $price, 'sale_date' => now()->subMonths($monthsAgo), 'currency' => $cur, 'exchange_rate' => $rate,
        ]), fn (Vehicle $v) => $paid > 0 ? $v->finalPayments()->create(['type' => 'balance', 'amount' => $paid, 'payment_date' => now()->subDays(3), 'confirmed_at' => now()]) : null);
        $mine = $car('11가1111', $me, 'USD', 1400, 2000, 2000, 2);      // 내가 판 차 — 완납
        $theirs = $car('22가2222', $other, 'USD', 1400, 3000, 1000, 20);   // 다른 영업이 판 차 — 미수 2000, 12개월 밖
        $noFx = $car('33가3333', $other, 'EUR', 0, 1000, 0, 1);        // 환율 없는 외화 — 원화 합에서 빠진다
        foreach ([$mine, $theirs, $noFx] as $v) {
            $v->fresh()->refreshCaches();
        }
        $stranger = Vehicle::create(['vehicle_number' => '99가9999', 'sales_channel' => 'export', 'salesman_id' => $me->id, 'sale_price' => 500, 'sale_date' => now(), 'currency' => 'USD', 'exchange_rate' => 1400,
            'buyer_id' => Buyer::create(['name' => 'ELSE', 'is_active' => true, 'salesman_id' => $me->id])->id]);
        $url = '/api/internal/board/buyers/'.$b->id.'/summary';

        // 🚪 클레임 맥락 없이는 안 열린다 — 차를 안 주거나, 이 바이어 차가 아니면 403(기록 0)
        $this->signedGet($url, ['salesman_email' => 'me@a.com'])->assertStatus(403)->assertJsonPath('error', 'claim_context_required');
        $this->signedGet($url, ['salesman_email' => 'me@a.com', 'vehicle_id' => $stranger->id])->assertStatus(403);
        $this->assertSame(0, AuditLog::where('action', 'board_buyer_summary_read')->count());

        // 클레임이 걸린 차(이 바이어에게 판 차)를 주면 — 전 영업 합계
        $res = $this->signedGet($url, ['salesman_email' => 'me@a.com', 'vehicle_id' => $theirs->id])->assertOk();
        $d = $res->json('data');
        $this->assertSame(3, $d['vehicle_count'], '내가 판 차 + 다른 영업이 판 차 전부');
        $this->assertSame(2, $d['vehicle_count_12m']);
        $this->assertSame(now()->subMonths(20)->toDateString(), $d['first_sale_date']);
        $usd = collect($d['by_currency'])->firstWhere('currency', 'USD');
        $this->assertSame([2, 5000.0, 2000.0, 0.6], [$usd['vehicle_count'], (float) $usd['sale_total'], (float) $usd['unpaid'], (float) $usd['paid_ratio']]);
        $this->assertSame(2_800_000, $d['unpaid_total_krw'], '환율 있는 차만 합(2000 USD × 1400)');
        $this->assertSame(1, $d['fx_missing_count']);
        $this->assertSame(2, $d['unpaid_vehicle_count'], '미수 차 + 환율 없는 차');
        $this->assertSame(0.6, (float) $d['paid_ratio'], '기존 집계 미수율(환율 없는 차 제외)의 반대');
        $this->assertSame([$theirs->id, 'USD', 3000.0, 2000.0, false], [$d['vehicle']['vehicle_id'], $d['vehicle']['currency'], (float) $d['vehicle']['sale_total'], (float) $d['vehicle']['unpaid'], $d['vehicle']['fully_paid']]);
        $this->assertEqualsWithDelta(2000 / 3000, (float) $d['vehicle']['unpaid_ratio'], 0.001);
        $this->assertStringNotContainsString('010', $res->getContent());
        $this->assertStringNotContainsString('SECRET', $res->getContent());
        // 마진은 클레임이 걸린 그 차 한 칸에만(2026-12-02) — 정산 행이 없으면 둘 다 null, 바이어 합계 쪽에는 키 자체가 없다
        $this->assertSame([null, null], [$d['vehicle']['margin_rate'], $d['vehicle']['total_margin_krw']]);
        $this->assertSame(2, substr_count($res->getContent(), 'margin'), '마진 키는 vehicle 블록의 두 개뿐');
        $st = Settlement::create(['vehicle_id' => $theirs->id, 'salesman_id' => $theirs->salesman_id, 'settlement_type' => 'ratio', 'settlement_status' => 'pending']);
        $v2 = $this->signedGet($url, ['salesman_email' => 'me@a.com', 'vehicle_id' => $theirs->id])->assertOk()->json('data.vehicle');
        $this->assertSame((int) $st->fresh()->display_margin, $v2['total_margin_krw'], '그 차 정산 행의 값 그대로');
        $this->assertEqualsWithDelta((float) $st->fresh()->margin_rate, (float) $v2['margin_rate'], 0.00001);
        $st->forceDelete();
        $log = AuditLog::where('action', 'board_buyer_summary_read')->firstOrFail();
        $this->assertSame(['me@a.com', 'vehicle:'.$theirs->id, $b->id], [$log->old_value, $log->new_value, (int) $log->auditable_id]);

        // ERP 에 이 바이어의 클레임 기록이 이미 있으면 차 없이도 열린다(vehicle 은 null)
        VehicleClaim::create(['source' => 'board', 'board_claim_id' => 901, 'revision' => 1, 'buyer_id' => $b->id, 'buyer_name' => 'WIDE', 'confirmed_amount' => 100, 'currency' => 'USD', 'result' => VehicleClaim::RESULTS[0]]);
        $this->assertNull($this->signedGet($url, ['salesman_email' => 'me@a.com'])->assertOk()->json('data.vehicle'));

        // 없는 · 지운 바이어 = 404
        $this->signedGet('/api/internal/board/buyers/999999/summary', ['salesman_email' => 'me@a.com', 'vehicle_id' => $mine->id])->assertNotFound();
    }

    /** 거래 이력이 있는 바이어는 실제 점수·등급이 실린다 — 화면(buyers/index creditScore)과 같은 단일 출처. */
    public function test_buyer_credit_carries_the_score_when_history_exists(): void
    {
        $me = $this->salesman('me@a.com');
        $b = Buyer::create(['name' => 'SCORED', 'is_active' => true, 'salesman_id' => $me->id]);
        foreach ([1, 2] as $i) {
            $v = Vehicle::create(['vehicle_number' => '1'.$i.'가123'.$i, 'sales_channel' => 'export', 'salesman_id' => $me->id, 'buyer_id' => $b->id,
                'purchase_price' => 1_000_000, 'sale_price' => 2000, 'sale_date' => now()->subMonths($i), 'currency' => 'USD', 'exchange_rate' => 1400]);
            $v->finalPayments()->create(['type' => 'balance', 'amount' => 2000, 'payment_date' => now()->subMonths($i)->addDays(3), 'confirmed_at' => now()]);
        }
        $expected = BuyerCreditScore::for($b->fresh());
        $this->assertTrue($expected['available']);

        $this->signedGet('/api/internal/board/buyers/'.$b->id.'/credit', ['salesman_email' => 'me@a.com'])->assertOk()
            ->assertJsonPath('credit_available', true)
            ->assertJsonPath('credit_score', $expected['score'])
            ->assertJsonPath('credit_grade', $expected['grade']);
    }

    /** 남의 바이어·없는 id·지운 바이어 = 404(기록 0) · super scope=all 이면 전체. */
    public function test_buyer_show_scope(): void
    {
        $me = $this->salesman('me@a.com');
        $other = $this->salesman('other@a.com');
        $theirs = Buyer::create(['name' => 'THEIRS', 'is_active' => true, 'salesman_id' => $other->id, 'contact_phone' => '010']);
        $gone = Buyer::create(['name' => 'GONE', 'is_active' => true, 'salesman_id' => $me->id]);
        $gone->delete();
        User::factory()->create(['email' => 'super@a.com', 'permission' => 'super']);

        // 남의 담당 바이어 = 404 가 아니라 **승계 안내**(jin 11-11 «ERP 관리자에게 바이어 승계가 필요합니다 정도로») — 연락처 없음·기록 없음
        $res = $this->signedGet('/api/internal/board/buyers/'.$theirs->id, ['salesman_email' => 'me@a.com'])->assertForbidden();
        $res->assertJsonPath('reason', 'handover_needed')->assertJsonPath('buyer_id', $theirs->id)->assertJsonPath('current_owner', $other->name);
        $this->assertStringContainsString('바이어 승계가 필요합니다', $res->json('message'));
        $this->assertStringNotContainsString('010', $res->getContent());
        $orphan = Buyer::create(['name' => 'ORPHAN', 'is_active' => true, 'salesman_id' => null, 'contact_phone' => '020']);   // 그만둔 영업의 바이어(담당 비어 있음)
        $this->signedGet('/api/internal/board/buyers/'.$orphan->id, ['salesman_email' => 'me@a.com'])->assertForbidden()
            ->assertJsonPath('reason', 'handover_needed')->assertJsonPath('current_owner', null);
        $this->signedGet('/api/internal/board/buyers/999999', ['salesman_email' => 'me@a.com'])->assertNotFound();
        $this->signedGet('/api/internal/board/buyers/'.$gone->id, ['salesman_email' => 'me@a.com'])->assertNotFound();
        $this->assertSame(0, AuditLog::where('action', 'board_buyer_contact_read')->count());

        $this->signedGet('/api/internal/board/buyers/'.$theirs->id, ['salesman_email' => 'super@a.com', 'scope' => 'all'])->assertOk()->assertJsonPath('phone', '010');
        $this->assertSame('scope=all', AuditLog::where('action', 'board_buyer_contact_read')->latest('id')->value('new_value'));
    }

    // ── 💱 2026-10-29 (jin «왜 한화로 보이지») — 묶음 미수는 판매 통화 그대로 합산 ──

    /** unpaid_by_currency = 통화별 Σ 미수(판매 통화). 환율 없는 차도 통화 금액은 들어간다(원화 합계·게이지는 종전대로 그 차를 뺀다). 차량 행엔 `unpaid`. */
    public function test_bundle_unpaid_is_summed_per_sale_currency(): void
    {
        $me = $this->salesman('me@a.com');
        $usd = $this->docVehicle($me->id, '71가7101');                       // USD 5000 · 환율 1300 · 입금 0
        $eur = Vehicle::create(['vehicle_number' => '72나7202', 'sales_channel' => 'export', 'salesman_id' => $me->id,
            'buyer_id' => $usd->buyer_id, 'currency' => 'EUR', 'exchange_rate' => 0, 'sale_date' => '2026-06-01', 'sale_price' => 3000]);   // 환율 미입력

        $this->signedPost('/api/internal/board/shipping-requests/sync', [
            'salesman_email' => 'me@a.com',
            'bundles' => [['shipping_method' => 'RORO', 'buyer_id' => $usd->buyer_id, 'vehicle_ids' => [$usd->id, $eur->id]]],
        ])->assertOk();

        $res = $this->signedGet('/api/internal/board/bundles', ['salesman_email' => 'me@a.com'])->assertOk();
        $res->assertJsonPath('data.0.unpaid_by_currency.USD', 5000)
            ->assertJsonPath('data.0.unpaid_by_currency.EUR', 3000)
            ->assertJsonPath('data.0.unpaid_total_krw', 6500000)
            ->assertJsonPath('data.0.fx_missing_count', 1);
        $rows = collect($res->json('data.0.vehicles'))->keyBy('vehicle_id');
        $this->assertSame(5000.0, (float) $rows[$usd->id]['unpaid']);
        $this->assertSame(3000.0, (float) $rows[$eur->id]['unpaid']);
        $this->assertNull($rows[$eur->id]['unpaid_krw'], '환율 미입력은 원화 null 그대로');
    }
}
