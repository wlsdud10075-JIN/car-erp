<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\DailyExchangeRate;
use App\Models\FinalPayment;
use App\Models\PurchaseBalancePayment;
use App\Models\Salesman;
use App\Models\Settlement;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehiclePhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * 품목 등록 4단계 — 품목 창(등록 · 잔금 줄 · 홀딩)과 차량 관리 목록(구분 열 · 따라오기 · 건수).
 */
class VehicleItemScreenTest extends TestCase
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
        $this->buyer = Buyer::create(['name' => 'SCREEN BUYER', 'is_active' => true]);
        $this->salesman = Salesman::create(['name' => '화면담당', 'type' => 'freelance', 'is_active' => true]);
    }

    private function car(string $plate, array $over = []): Vehicle
    {
        return Vehicle::create(array_merge([
            'vehicle_number' => $plate, 'sales_channel' => 'export', 'currency' => 'KRW', 'exchange_rate' => 1,
            'buyer_id' => $this->buyer->id, 'salesman_id' => $this->salesman->id, 'sale_price' => 3_000_000, 'sale_date' => now()->subDays(20)->toDateString(),
        ], $over))->fresh();
    }

    private function panel()
    {
        return Volt::actingAs($this->admin)->test('erp.vehicles.item-panel');
    }

    private function fill($c, array $over = [])
    {
        foreach (array_merge([
            'item_name' => '미션', 'buyer_id_str' => (string) $this->buyer->id, 'salesman_id_str' => (string) $this->salesman->id,
            'sale_date' => now()->subDays(15)->toDateString(), 'currency' => 'KRW', 'sale_price_str' => '1,000,000', 'other_costs_str' => '50,000',
            'purchase_date' => now()->subDays(16)->toDateString(), 'purchase_price_str' => '400,000', 'purchase_from' => '가상부품상',
        ], $over) as $k => $v) {
            $c->set($k, $v);
        }

        return $c;
    }

    public function test_registering_an_item_numbers_it_and_shows_money_only(): void
    {
        $c = $this->fill($this->panel()->call('openItem'))->call('save')->assertHasNoErrors();

        $item = Vehicle::query()->items()->sole();
        $this->assertSame('P-'.now()->format('ym').'-001', $item->vehicle_number);
        $this->assertSame(['미션', $this->buyer->id, $this->salesman->id, '판매중'], [$item->item_name, $item->buyer_id, $item->salesman_id, $item->progress_status_cache]);
        $this->assertSame(1_050_000.0, (float) $item->sale_total_amount);       // 판매가 + 운송비 · 발송비
        $this->assertSame(1_050_000.0, (float) $item->sale_unpaid_amount_krw_cache);
        $this->assertSame(400_000.0, (float) $item->purchase_unpaid_amount);
        $c->assertSet('itemOpen', false)->assertSet('itemId', null);   // 저장하면 창이 닫힌다
        $this->panel()->call('openItem', $item->id)->assertSee('P-'.now()->format('ym').'-001')->assertSee(__('item.status_receiving'));

        // 두 번째 품목은 다음 번호 · 지운 번호는 다시 쓰지 않는다
        $this->fill($this->panel()->call('openItem'), ['item_name' => '도어'])->call('save');
        $second = Vehicle::query()->items()->orderByDesc('id')->first();
        $this->assertSame('P-'.now()->format('ym').'-002', $second->vehicle_number);
        $second->delete();
        $this->fill($this->panel()->call('openItem'), ['item_name' => '램프'])->call('save');
        $this->assertSame('P-'.now()->format('ym').'-003', Vehicle::query()->items()->orderByDesc('id')->value('vehicle_number'));
    }

    public function test_required_fields_and_foreign_currency_rate(): void
    {
        $this->panel()->call('openItem')->call('save')->assertHasErrors(['item_name', 'buyer_id_str', 'salesman_id_str', 'sale_date']);
        $this->assertSame(0, Vehicle::query()->items()->count());

        // 외화인데 마감환율이 없고 직접 적지도 않았다 → 저장 전에 막는다(운영 MySQL 의 chk_sale_required 가 죽이기 전에)
        $this->fill($this->panel()->call('openItem'), ['currency' => 'EUR', 'sale_price_str' => '500'])->call('save')->assertHasErrors(['rate_str']);
        $this->assertSame(0, Vehicle::query()->items()->count());

        // 직접 적으면 그 값
        $this->fill($this->panel()->call('openItem'), ['currency' => 'EUR', 'sale_price_str' => '500', 'other_costs_str' => '', 'rate_str' => '1,500'])->call('save')->assertHasNoErrors();
        $item = Vehicle::query()->items()->sole();
        $this->assertSame([1500.0, 750_000.0], [(float) $item->exchange_rate, (float) $item->sale_unpaid_amount_krw_cache]);

        // 전날 마감환율이 있으면 비워 둬도 자동(소수점 버림)
        DailyExchangeRate::create(['currency' => 'USD', 'rate_date' => now()->subDays(16)->toDateString(), 'rate' => 1474.64, 'base_rate' => 1480.10]);
        $this->fill($this->panel()->call('openItem'), ['item_name' => '달러품목', 'currency' => 'USD', 'sale_price_str' => '100', 'other_costs_str' => ''])->call('save')->assertHasNoErrors();
        $usd = Vehicle::query()->items()->where('item_name', '달러품목')->sole();
        $this->assertSame(floor((float) $usd->exchange_rate), (float) $usd->exchange_rate);
        $this->assertGreaterThan(1000, (float) $usd->exchange_rate);
    }

    public function test_sales_rows_wait_for_finance_but_finance_rows_confirm_at_once(): void
    {
        // 영업이 넣으면 「확정 대기」 — 재무 처리에서 확정해야 미수가 준다
        $salesUser = User::factory()->create(['permission' => 'user', 'role' => '영업']);
        $this->salesman->update(['user_id' => $salesUser->id]);
        $this->fill(Volt::actingAs($salesUser)->test('erp.vehicles.item-panel')->call('openItem'))->call('save')->assertHasNoErrors();
        $item = Vehicle::query()->items()->sole();
        $c = Volt::actingAs($salesUser)->test('erp.vehicles.item-panel')->call('openItem', $item->id);

        $c->set('sp_date', now()->subDays(3)->toDateString())->set('sp_amount_str', '300,000')->call('saveSalePayment')->assertHasNoErrors();
        $row = FinalPayment::where('vehicle_id', $item->id)->sole();
        $this->assertNull($row->confirmed_at);
        $this->assertSame(1_050_000.0, (float) $item->fresh()->sale_unpaid_amount_krw_cache, '확정 전에는 미수가 줄지 않는다');
        $c->call('deleteSalePayment', $row->id);   // 확정 전 줄은 지울 수 있다
        $this->assertSame(0, FinalPayment::where('vehicle_id', $item->id)->count());

        // 재무 이상(여기서는 최고관리자)이 넣으면 바로 확정 — 차량 창 판매 탭과 같은 규칙
        $admin = $this->panel()->call('openItem', $item->id);
        $admin->set('sp_date', now()->subDays(2)->toDateString())->set('sp_amount_str', '1,050,000')->call('saveSalePayment')->assertHasNoErrors();
        $paid = FinalPayment::where('vehicle_id', $item->id)->sole();
        $this->assertNotNull($paid->confirmed_at);
        $this->assertSame($this->admin->id, $paid->confirmed_by_user_id);
        $item = $item->fresh();
        $this->assertSame(['거래완료', 0.0], [$item->progress_status_cache, (float) $item->sale_unpaid_amount_krw_cache]);
        $this->assertSame(0, Settlement::where('vehicle_id', $item->id)->count(), '품목은 다 받아도 정산이 생기지 않는다');
        $this->panel()->call('openItem', $item->id)->assertSee(__('item.status_done'));

        // 매입 잔금 줄도 같다
        $admin->set('pp_date', now()->toDateString())->set('pp_amount_str', '400,000')->call('savePurchasePayment')->assertHasNoErrors();
        $this->assertSame(1, PurchaseBalancePayment::where('vehicle_id', $item->id)->whereNotNull('confirmed_at')->count());
        $this->assertSame(0.0, (float) $item->fresh()->purchase_unpaid_amount);
    }

    public function test_photos_and_files_upload_at_once_and_can_be_deleted(): void
    {
        Storage::fake(config('filesystems.vehicle_docs_disk'));
        $this->fill($this->panel()->call('openItem'))->call('save');
        $item = Vehicle::query()->items()->sole();
        $c = $this->panel()->call('openItem', $item->id);

        $c->set('itemUploads', [UploadedFile::fake()->image('mission.jpg'), UploadedFile::fake()->create('invoice.pdf', 120, 'application/pdf')])->assertHasNoErrors();
        $photos = VehiclePhoto::where('vehicle_id', $item->id)->get();
        $this->assertCount(2, $photos);
        foreach ($photos as $ph) {
            Storage::disk(config('filesystems.vehicle_docs_disk'))->assertExists($ph->path);
        }

        $c->call('deleteItemFile', $photos->first()->id);
        $this->assertSame(1, VehiclePhoto::where('vehicle_id', $item->id)->count());
        Storage::disk(config('filesystems.vehicle_docs_disk'))->assertMissing($photos->first()->path);

        // 허용하지 않는 형식은 거절
        $c->set('itemUploads', [UploadedFile::fake()->create('run.exe', 10)])->assertHasErrors(['itemUploads.0']);
        $this->assertSame(1, VehiclePhoto::where('vehicle_id', $item->id)->count());
    }

    public function test_files_picked_while_registering_upload_with_the_first_save(): void
    {
        Storage::fake(config('filesystems.vehicle_docs_disk'));
        $c = $this->fill($this->panel()->call('openItem'))
            ->set('itemUploads', [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')])
            ->assertCount('pendingFiles', 2)
            ->call('removePendingFile', 0)
            ->assertCount('pendingFiles', 1);
        $this->assertSame(0, VehiclePhoto::count(), '저장 전에는 아무것도 올라가지 않는다');

        $c->call('save')->assertHasNoErrors()->assertCount('pendingFiles', 0);
        $item = Vehicle::query()->items()->sole();
        $photo = VehiclePhoto::where('vehicle_id', $item->id)->sole();
        Storage::disk(config('filesystems.vehicle_docs_disk'))->assertExists($photo->path);
    }

    public function test_items_can_be_held_from_the_list_by_checking_one_car(): void
    {
        $car = $this->car('00가9601');
        $car2 = $this->car('00가9602');
        $stranger = $this->car('00가9603', ['buyer_id' => Buyer::create(['name' => 'STRANGER', 'is_active' => true])->id]);
        $this->fill($this->panel()->call('openItem'), ['item_name' => '나중에 묶을 미션'])->call('save');
        $this->fill($this->panel()->call('openItem'), ['item_name' => '같이 묶을 도어'])->call('save');
        $ids = Vehicle::query()->items()->orderBy('id')->pluck('id')->all();
        $list = fn () => Volt::actingAs($this->admin)->test('erp.vehicles.index')->set('dateType', 'all');

        // 차량을 안 고르거나 두 대를 고르면 안 묶인다
        $list()->set('holdItemIds', $ids)->call('holdSelected');
        $list()->set('holdItemIds', $ids)->set('shipDocIds', [$car->id, $car2->id])->call('holdSelected');
        // 다른 바이어의 차에도 안 묶인다
        $list()->set('holdItemIds', $ids)->set('shipDocIds', [$stranger->id])->call('holdSelected');
        $this->assertSame(0, Vehicle::query()->items()->whereNotNull('hold_vehicle_id')->count());

        // 차량 1대 + 품목 2건
        $list()->set('holdItemIds', $ids)->set('shipDocIds', [$car->id])->call('holdSelected')->assertSet('holdItemIds', []);
        $this->assertSame([$car->id, $car->id], Vehicle::query()->items()->orderBy('id')->pluck('hold_vehicle_id')->all());
        $this->assertSame(Vehicle::BL_BLOCK_HOLD_UNPAID, $car->fresh()->blHoldBlocker());
    }

    public function test_hold_needs_a_car_of_the_same_buyer_and_can_be_released(): void
    {
        $car = $this->car('00가9301');
        $other = $this->car('00가9302', ['buyer_id' => Buyer::create(['name' => 'OTHER BUYER', 'is_active' => true])->id]);

        $this->fill($this->panel()->call('openItem'), ['hold_plate' => '없는번호'])->call('save')->assertHasErrors(['hold_plate']);
        $this->fill($this->panel()->call('openItem'), ['hold_plate' => $other->vehicle_number])->call('save')->assertHasErrors(['hold_plate']);
        $this->assertSame(0, Vehicle::query()->items()->count());

        $this->fill($this->panel()->call('openItem'), ['hold_plate' => $car->vehicle_number])->call('save')->assertHasNoErrors();
        $item = Vehicle::query()->items()->sole();
        $c = $this->panel()->call('openItem', $item->id);
        $this->assertSame($car->id, $item->hold_vehicle_id);
        $this->assertSame(Vehicle::BL_BLOCK_HOLD_UNPAID, $car->fresh()->blHoldBlocker());

        // 품목 창에서 칸을 비우면 풀린다
        $c->set('hold_plate', '')->call('save');
        $this->assertNull($item->fresh()->hold_vehicle_id);

        // 차량 창의 [묶음 풀기]
        $item->fresh()->update(['hold_vehicle_id' => $car->id]);   // 메모리의 $item 은 옛 값이라 fresh 로
        $panel = Volt::actingAs($this->admin)->test('erp.vehicles.index')->call('openEdit', $car->id);
        $held = $panel->instance()->heldOfEditing;   // 차량 창은 섬이라 본문 글자 대신 띠의 재료를 본다
        $this->assertSame([[$item->id], false], [$held['items']->pluck('id')->all(), $held['all_paid']]);
        $panel->call('releaseHold', $item->id);
        $this->assertNull($item->fresh()->hold_vehicle_id);
    }

    public function test_list_shows_kind_and_held_items_follow_any_search(): void
    {
        $car = $this->car('00가9401', ['vessel_name' => 'SAMPLE VESSEL V.2612']);
        $this->car('00가9402', ['vessel_name' => 'SAMPLE VESSEL V.2612']);
        $this->car('00가9403', ['vessel_name' => 'OTHER SHIP']);
        $this->fill($this->panel()->call('openItem'), ['item_name' => '따라오는 미션', 'hold_plate' => $car->vehicle_number])->call('save');
        $this->fill($this->panel()->call('openItem'), ['item_name' => '혼자 있는 도어'])->call('save');
        $held = Vehicle::query()->items()->where('item_name', '따라오는 미션')->sole();

        // 전체 — 차 3 · 품목 2
        $list = Volt::actingAs($this->admin)->test('erp.vehicles.index')->set('dateType', 'all');
        $list->assertSee('따라오는 미션')->assertSee('혼자 있는 도어')->assertSee(__('item.count', ['cars' => 3, 'items' => 2]))
            ->assertSee(__('item.held_badge', ['count' => 1]))->assertSee(__('item.held_child', ['plate' => '00가9401']));
        // 묶인 품목은 그 차 바로 아래 줄
        $ids = $list->instance()->vehicles->getCollection()->pluck('id')->all();
        $this->assertSame(array_search($car->id, $ids, true) + 1, array_search($held->id, $ids, true));

        // 선박명으로 찾으면 — 차 2대 + 묶인 품목 1건(품목에는 선박명이 없다)
        $byVessel = Volt::actingAs($this->admin)->test('erp.vehicles.index')->set('dateType', 'all')->set('search', 'SAMPLE VESSEL');
        $this->assertSame(3, $byVessel->instance()->vehicles->total());
        $byVessel->assertSee('따라오는 미션')->assertDontSee('혼자 있는 도어')->assertSee(__('item.count', ['cars' => 2, 'items' => 1]));

        // 품목명으로 찾으면 — 묶인 차가 같이
        $byName = Volt::actingAs($this->admin)->test('erp.vehicles.index')->set('dateType', 'all')->set('search', $held->vehicle_number);
        $this->assertEqualsCanonicalizing([$car->id, $held->id], $byName->instance()->vehicles->getCollection()->pluck('id')->all());

        // 품목명으로도 찾는다(통합검색에 품목명 포함) — 묶이지 않은 품목은 혼자 나온다
        $alone = Volt::actingAs($this->admin)->test('erp.vehicles.index')->set('dateType', 'all')->set('search', '혼자 있는');
        $this->assertSame(['혼자 있는 도어'], $alone->instance()->vehicles->getCollection()->pluck('item_name')->all());

        // 구분 = 품목 — 품목 2건 + 묶인 차 1대(한쪽만 걸려도 둘 다)
        $onlyItems = Volt::actingAs($this->admin)->test('erp.vehicles.index')->set('dateType', 'all')->set('kindFilter', 'item');
        $this->assertSame(3, $onlyItems->instance()->vehicles->total());

        // 줄을 누르면 품목은 품목 창으로
        Volt::actingAs($this->admin)->test('erp.vehicles.index')->call('openEdit', $held->id)->assertDispatched('open-item-panel', id: $held->id)->assertSet('showPanel', false);
    }

    public function test_items_never_enter_the_document_selection_and_hold_changes_are_audited(): void
    {
        $car = $this->car('00가9701');
        $this->fill($this->panel()->call('openItem'))->call('save');
        $item = Vehicle::query()->items()->sole();
        $list = Volt::actingAs($this->admin)->test('erp.vehicles.index')->set('dateType', 'all');

        // 머리글 「전체 선택」 — 차량만
        $list->call('toggleAllShipDocs')->assertSet('shipDocIds', [(string) $car->id]);
        // 값이 직접 들어와도 품목은 빠진다(선적요청 묶기 · 서류 일괄 · 통관 체크가 이 목록을 쓴다)
        $list->set('shipDocIds', [(string) $car->id, (string) $item->id])->assertSet('shipDocIds', [(string) $car->id]);

        // 묶기 · 풀기는 감사로그에 남는다
        $list->set('holdItemIds', [$item->id])->call('holdSelected');
        $list->call('releaseHold', $item->id);
        $logs = AuditLog::where('auditable_type', Vehicle::class)->where('auditable_id', $item->id)->where('column_name', 'hold_vehicle_id')->orderBy('id')->get();
        $this->assertSame([[null, (string) $car->id], [(string) $car->id, null]], $logs->map(fn ($l) => [$l->old_value, $l->new_value])->all());
    }

    public function test_no_holds_means_the_list_query_is_untouched(): void
    {
        $this->car('00가9501');
        $list = Volt::actingAs($this->admin)->test('erp.vehicles.index')->set('dateType', 'all');

        $this->assertSame(1, $list->instance()->vehicles->total());
        $list->assertSee(__('vehicle.total', ['count' => 1]))->assertDontSee(__('item.kind_item').'</span>', false);
    }
}
