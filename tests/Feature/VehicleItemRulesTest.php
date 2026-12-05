<?php

namespace Tests\Feature;

use App\Models\Buyer;
use App\Models\FinalPayment;
use App\Models\Salesman;
use App\Models\Setting;
use App\Models\Settlement;
use App\Models\UnpaidExportOverride;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\SettlementGateOverrideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * 품목 등록 3단계 — 품목의 상태(받는 중 / 다 받음) · 정산을 만들지 않는다 · 홀딩된 차의 B/L 차단.
 */
class VehicleItemRulesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Buyer $buyer;

    private Salesman $salesman;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('PRAGMA foreign_keys = OFF');
        $this->admin = User::factory()->create(['permission' => 'admin', 'role' => '관리']);
        $this->actingAs($this->admin);
        $this->buyer = Buyer::create(['name' => 'ITEM TEST BUYER', 'is_active' => true]);
        $this->salesman = Salesman::create(['name' => '품목담당', 'type' => 'freelance', 'is_active' => true]);
    }

    private function base(array $over = []): array
    {
        return array_merge([
            'sales_channel' => 'export', 'currency' => 'KRW', 'exchange_rate' => 1,
            'buyer_id' => $this->buyer->id, 'salesman_id' => $this->salesman->id,
            'sale_price' => 1_000_000, 'sale_date' => '2026-12-01',
        ], $over);
    }

    private function item(string $no, array $over = []): Vehicle
    {
        $v = new Vehicle($this->base(array_merge(['vehicle_number' => $no, 'item_name' => '미션 '.$no], $over)));
        $v->kind = Vehicle::KIND_ITEM;
        $v->save();

        return $v->fresh();
    }

    private function car(string $no, array $over = []): Vehicle
    {
        return Vehicle::create($this->base(array_merge(['vehicle_number' => $no], $over)))->fresh();
    }

    private function pay(Vehicle $v, float $amount): void
    {
        FinalPayment::$skipCashGate = true;
        try {
            FinalPayment::create(['vehicle_id' => $v->id, 'type' => 'balance', 'amount' => $amount, 'exchange_rate' => 1, 'payment_date' => '2026-12-02', 'confirmed_at' => now()]);
        } finally {
            FinalPayment::$skipCashGate = false;
        }
    }

    public function test_item_is_receiving_until_fully_paid_then_done(): void
    {
        $item = $this->item('P-2612-001');
        $this->assertSame('판매중', $item->progress_status);
        $this->assertSame('판매중', $item->progress_status_cache);

        $this->pay($item, 400_000);
        $this->assertSame('판매중', $item->fresh()->progress_status_cache);

        $this->pay($item, 600_000);
        $item = $item->fresh();
        $this->assertSame('거래완료', $item->progress_status_cache);
        $this->assertNull($item->warehouse_out_date, '품목은 거래완료가 돼도 출고일을 자동으로 채우지 않는다');
        $this->assertSame(0.0, (float) $item->sale_unpaid_amount_krw_cache);
    }

    public function test_item_ignores_shipping_columns_for_status(): void
    {
        // 차라면 B/L 파일 하나로 거래완료가 된다 — 품목은 돈만 본다
        $item = $this->item('P-2612-002');
        DB::table('vehicles')->where('id', $item->id)->update(['bl_document' => 'vehicles/x/bl.pdf']);

        $this->assertSame('판매중', $item->fresh()->progress_status);
    }

    public function test_item_never_gets_a_settlement(): void
    {
        $item = $this->item('P-2612-003');
        $this->pay($item, 1_000_000);
        $item = $item->fresh();
        $item->update(['memo_sale' => '완납 뒤 저장 한 번 더']);   // 거래완료 안전망 훅까지 태운다

        $this->assertContains('item', $item->fresh()->settlementBlockers());
        $this->assertSame(0, Settlement::where('vehicle_id', $item->id)->count());
        $this->assertNotContains('item', SettlementGateOverrideService::OVERRIDABLE);
    }

    public function test_item_does_not_copy_sale_total_into_declaration_amount(): void
    {
        $item = $this->item('P-2612-004');

        $this->assertEmpty((float) $item->export_declaration_amount);
    }

    public function test_car_with_unpaid_held_item_cannot_attach_bl(): void
    {
        $car = $this->car('00가9101');
        $this->pay($car, 1_000_000);   // 차 자체는 완납
        $item = $this->item('P-2612-005', ['hold_vehicle_id' => $car->id]);

        $car = $car->fresh();
        $this->assertSame(Vehicle::BL_BLOCK_HOLD_UNPAID, $car->blRatioBlocker());

        try {
            $car->update(['bl_loading_location' => '인천', 'bl_document' => 'vehicles/1/bl.pdf']);
            $this->fail('홀딩 품목 미수가 남았는데 B/L 이 붙었다');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('미션 P-2612-005', $e->errors()['bl_document'][0]);
        }

        // 품목을 다 받으면 열린다
        $this->pay($item, 1_000_000);
        $car = $car->fresh();
        $this->assertNull($car->blRatioBlocker());
        $car->update(['bl_loading_location' => '인천', 'bl_document' => 'vehicles/1/bl.pdf']);
        $this->assertNotNull($car->fresh()->bl_document);
    }

    public function test_hold_block_ignores_the_bl_lock_toggle_and_opens_with_bl_override(): void
    {
        $car = $this->car('00가9102');
        $this->pay($car, 1_000_000);
        $this->item('P-2612-006', ['hold_vehicle_id' => $car->id]);

        Setting::updateOrCreate(['key' => 'lock_bl_issue_'.Setting::companyTemplateSet()], ['value' => '0', 'type' => 'boolean']);
        $this->assertFalse(Setting::lockEnabled('bl_issue'));
        $this->assertSame(Vehicle::BL_BLOCK_HOLD_UNPAID, $car->fresh()->blRatioBlocker(), '락을 꺼도 홀딩은 지킨다');

        UnpaidExportOverride::create([
            'vehicle_id' => $car->id, 'stage' => 'bl', 'approved_by' => $this->admin->id,
            'reason' => '품목 대금은 다음 주 입금 약정 — 컨테이너 출항 일정 때문에 먼저 발행.',
            'approved_at' => now(), 'ip_address' => '127.0.0.1', 'sale_unpaid_amount_snapshot' => 0,
        ]);
        $this->assertNull($car->fresh()->blRatioBlocker());
    }

    public function test_releasing_the_hold_opens_bl_and_items_never_block_themselves(): void
    {
        $car = $this->car('00가9103');
        $this->pay($car, 1_000_000);
        $item = $this->item('P-2612-007', ['hold_vehicle_id' => $car->id]);

        $item->update(['hold_vehicle_id' => null]);
        $this->assertNull($car->fresh()->blRatioBlocker());
        $this->assertTrue($item->fresh()->holdUnpaidItems()->isEmpty());
    }

    public function test_cars_without_holds_are_unchanged(): void
    {
        $paid = $this->car('00가9104');
        $this->pay($paid, 1_000_000);
        $unpaid = $this->car('00가9105');

        $this->assertNull($paid->fresh()->blRatioBlocker());
        $this->assertSame(Vehicle::BL_BLOCK_UNPAID, $unpaid->fresh()->blRatioBlocker());
        $this->assertNotContains('item', $paid->fresh()->settlementBlockers());
    }
}
