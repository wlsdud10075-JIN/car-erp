<?php

namespace Tests\Feature;

use App\Models\Buyer;
use App\Models\FinalPayment;
use App\Models\Salesman;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\CapitalStatusService;
use App\Services\Dashboard\MonthlySalesStats;
use App\Services\Dashboard\WorkDashboardData;
use App\Services\SettlementGateOverrideService;
use App\Services\Stats\DailyStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 품목 등록 2단계 — 품목(부품 · 기타)은 대수 · 매출 · 재고 · 진행 분포 · 서류 큐 · 연동에 섞이지 않고, 미수 · 매입 미지급에는 들어간다.
 *
 * 방법: 차량만 있는 상태의 숫자를 뜬 뒤 품목 1건(판매 미수 1,000,000 + 매입 미지급 400,000)을 만들고 다시 떠서 비교한다.
 */
class VehicleItemExclusionTest extends TestCase
{
    use RefreshDatabase;

    private Buyer $buyer;

    private Salesman $salesman;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('PRAGMA foreign_keys = OFF');
        $this->actingAs(User::factory()->create(['permission' => 'admin', 'role' => '관리']));
        $this->buyer = Buyer::create(['name' => 'EXCL BUYER', 'is_active' => true]);
        $this->salesman = Salesman::create(['name' => '제외담당', 'type' => 'freelance', 'is_active' => true]);
        // 차량 한 대 — 팔렸고 미수 · 매입 미지급이 있다
        Vehicle::create($this->attrs(['vehicle_number' => '00가9201', 'sale_price' => 3_000_000, 'purchase_price' => 2_000_000]));
    }

    private function attrs(array $over): array
    {
        return array_merge([
            'sales_channel' => 'export', 'currency' => 'KRW', 'exchange_rate' => 1,
            'buyer_id' => $this->buyer->id, 'salesman_id' => $this->salesman->id,
            'sale_date' => now()->subDays(30)->toDateString(), 'purchase_date' => now()->subDays(35)->toDateString(),   // 유예(판매 후 10일) 밖
        ], $over);
    }

    private function makeItem(): Vehicle
    {
        $v = new Vehicle($this->attrs(['vehicle_number' => 'P-2612-001', 'item_name' => '미션', 'sale_price' => 1_000_000, 'purchase_price' => 400_000]));
        $v->kind = Vehicle::KIND_ITEM;
        $v->save();

        return $v->fresh();
    }

    /** 차를 세는 숫자 — 품목이 생겨도 한 글자도 달라지면 안 된다. */
    private function carNumbers(): array
    {
        $w = new WorkDashboardData;
        $year = (int) now()->format('Y');
        $daily = DailyStats::collect();
        $queues = [];
        foreach (['deregistration_needed', 'clearance_needed', 'shipping_needed', 'bl_upload_needed', 'export_declaration_upload_needed',
            'shipping_process_needed', 'clearance_stuck', 'eta_missing', 'settlement_create_needed', 'freight_confirm_pending',
            'has_sale', 'has_purchase'] as $a) {
            $queues[$a] = Vehicle::query()->action($a)->count();
        }

        return [
            'monthly' => MonthlySalesStats::monthly($year, null),
            'purchase_month' => MonthlySalesStats::purchaseKrwByMonth($year),
            'by_salesman' => MonthlySalesStats::bySalesman('sale_date', "$year-01-01", "$year-12-31", null),
            'by_buyer' => MonthlySalesStats::salesGrouped('buyer_id', "$year-01-01", "$year-12-31"),
            'progress' => $w->progressCounts(null),
            'active' => $w->teamTotals(null)['active_count'],
            'kanban' => collect($w->documentKanban(null))->map(fn ($c) => $c['count'])->all(),
            'doc_table' => $w->documentTable(null, 100)->pluck('id')->all(),
            'next' => $w->nextStepCounts(null),
            'stock' => [Vehicle::inStock()->count(), Vehicle::generalStock()->count(), Vehicle::preShippingStock()->count(),
                Vehicle::awaitingPurchasePayment()->count(), Vehicle::inventoryCompleted()->count()],
            'stage_gap' => [Vehicle::stageGap('shipping')->count(), Vehicle::stageGap('clearance')->count(), Vehicle::stageGap('bl')->count()],
            'queues' => $queues,
            'gauge' => $this->buyer->fresh()->receivableGauge(),
            'gate_candidates' => app(SettlementGateOverrideService::class)->candidates()->pluck('id')->all(),
            'daily_stock' => array_intersect_key($daily, array_flip(['stock_count', 'stock_krw', 'general_count', 'general_krw', 'progress'])),
            'portal_count' => Buyer::withCount(['vehicles' => fn ($q) => $q->cars()])->find($this->buyer->id)->vehicles_count,
        ];
    }

    public function test_an_item_changes_no_car_number(): void
    {
        $before = $this->carNumbers();
        $this->makeItem();

        $this->assertSame($before, $this->carNumbers());
    }

    public function test_an_item_is_counted_in_money_queues_and_capital(): void
    {
        $w = new WorkDashboardData;
        $cap = app(CapitalStatusService::class);
        $m0 = $w->moneyOverview(null);
        $p0 = $cap->payableKrw();
        $r0 = $cap->receivableFrozenKrw();
        $su0 = Vehicle::query()->action('sale_unpaid')->count();
        $pu0 = Vehicle::query()->action('purchase_unpaid')->count();

        $item = $this->makeItem();
        $m1 = $w->moneyOverview(null);

        $this->assertSame($m0['receivable_krw'] + 1_000_000, $m1['receivable_krw']);
        $this->assertSame($m0['payable_krw'] + 400_000, $m1['payable_krw']);
        $this->assertSame($r0 + 1_000_000, $cap->receivableFrozenKrw());
        $this->assertSame($p0 + 400_000, $cap->payableKrw());
        $this->assertSame($su0 + 1, Vehicle::query()->action('sale_unpaid')->count());
        $this->assertSame($pu0 + 1, Vehicle::query()->action('purchase_unpaid')->count());
        $this->assertTrue($w->blockedSales(null, 100)->contains('id', $item->id));
        $this->assertTrue($w->purchaseDue(null, 100)->contains('id', $item->id));
    }

    public function test_a_fully_received_item_stays_in_purchase_unpaid_until_the_supplier_is_paid(): void
    {
        // 차량은 거래완료가 되면 돈 큐에서 빠진다 — 품목의 「다 받음」은 판매 대금만 본 것이라 매입 미지급에는 남아야 한다.
        $item = $this->makeItem();
        FinalPayment::$skipCashGate = true;
        try {
            FinalPayment::create(['vehicle_id' => $item->id, 'type' => 'balance', 'amount' => 1_000_000, 'exchange_rate' => 1, 'payment_date' => now()->toDateString(), 'confirmed_at' => now()]);
        } finally {
            FinalPayment::$skipCashGate = false;
        }

        $this->assertSame('거래완료', $item->fresh()->progress_status_cache);
        $this->assertTrue(Vehicle::query()->action('purchase_unpaid')->whereKey($item->id)->exists());
        $this->assertFalse(Vehicle::query()->action('sale_unpaid')->whereKey($item->id)->exists());
        $this->assertFalse(Vehicle::query()->action('settlement_create_needed')->whereKey($item->id)->exists());
    }

    public function test_external_feeds_use_the_car_scope(): void
    {
        // 바이어 사이트 · board 로 나가는 조회는 「차량만」이어야 한다 — 소스에 스코프가 박혀 있는지 본다(빠지면 품목이 밖으로 샌다).
        $root = base_path();
        $must = [
            'app/Http/Controllers/Api/PortalVehicleController.php' => '->cars()',
            'app/Http/Controllers/Api/PortalBuyerController.php' => "withCount(['vehicles' => fn (\$q) => \$q->cars()])",
            'app/Http/Controllers/Api/Internal/InternalPortalController.php' => 'Vehicle::query()->cars()->whereNull(\'deleted_at\')->where(\'salesman_id\', $salesmanId)',
            'app/Http/Controllers/Api/Internal/ShippingRequestController.php' => 'Vehicle::query()->cars()->whereNull(\'deleted_at\')',
            'app/Console/Commands/AlimtalkDailySummary.php' => 'Vehicle::query()->cars()',
            'app/Console/Commands/AlimtalkWeeklySummary.php' => 'Vehicle::query()->cars()',
            'app/Console/Commands/AlimtalkMonthlyClosing.php' => 'Vehicle::query()->cars()',
            'app/Services/AiConnector/AnalysisQueries.php' => 'Vehicle::query()->cars()',
        ];
        foreach ($must as $file => $needle) {
            $this->assertStringContainsString($needle, file_get_contents($root.'/'.$file), $file.' 에 차량 한정이 빠졌다');
        }
    }
}
