<?php

namespace Tests\Feature;

use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 품목 등록 1단계 — `vehicles.kind` (차량 / 품목).
 */
class VehicleKindTest extends TestCase
{
    use RefreshDatabase;

    private function car(string $plate = '00가9001'): Vehicle
    {
        return Vehicle::create(['vehicle_number' => $plate, 'sales_channel' => 'export']);
    }

    private function item(string $no = 'P-2612-001', string $name = '미션'): Vehicle
    {
        $v = new Vehicle(['vehicle_number' => $no, 'sales_channel' => 'export', 'item_name' => $name]);
        $v->kind = Vehicle::KIND_ITEM;
        $v->save();

        return $v;
    }

    public function test_existing_and_new_vehicles_are_cars_by_default(): void
    {
        $car = $this->car();

        $this->assertFalse($car->isItem());                 // 새 인스턴스(kind 속성 없음)도 차량
        $this->assertSame('car', $car->fresh()->kind);       // DB 기본값
        $this->assertFalse((new Vehicle)->isItem());
    }

    public function test_scopes_split_cars_and_items(): void
    {
        $car = $this->car();
        $item = $this->item();

        $this->assertTrue($item->fresh()->isItem());
        $this->assertSame([$car->id], Vehicle::cars()->pluck('id')->all());
        $this->assertSame([$item->id], Vehicle::items()->pluck('id')->all());
        $this->assertSame(2, Vehicle::count());             // 전역 스코프 없음 — 명시해야 갈린다
    }

    public function test_kind_is_not_mass_assignable(): void
    {
        $v = Vehicle::create(['vehicle_number' => '00가9002', 'sales_channel' => 'export', 'kind' => 'item']);

        $this->assertSame('car', $v->fresh()->kind);
    }

    public function test_kind_cannot_change_after_create(): void
    {
        $car = $this->car();
        $car->kind = Vehicle::KIND_ITEM;

        $this->expectException(\LogicException::class);
        $car->save();
    }

    public function test_item_can_be_held_to_a_car(): void
    {
        $car = $this->car();
        $item = $this->item();
        $item->update(['hold_vehicle_id' => $car->id]);

        $this->assertSame($car->id, $item->fresh()->hold_vehicle_id);
    }
}
