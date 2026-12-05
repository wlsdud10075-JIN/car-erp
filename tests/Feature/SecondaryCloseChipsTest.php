<?php

namespace Tests\Feature;

use App\Models\Salesman;
use App\Models\Settlement;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\SecondaryCloseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * 🏷️ 정산 처리 — 2차 필터 축(비용 대기 · 2차 가능 · 게이트 예외) + 비용 대기 일괄 마감 + 이월 미리보기 (jin 2026-12-03 · 12-05).
 *
 * jin: «비용대기, 2차가능, 게이트예외 필터축 및 필터줄 추가. 비용대기도 일괄처리 가능하도록. 필터축으로만 가능.»
 *   - 칩을 안 켠 일괄 마감은 종전대로 「2차 가능」만 닫는다(`SecondaryReadyFilterTest`). 「비용 대기」 칩을 켰을 때만 비용 대기를 닫는다.
 *   - 비용 대기는 한 달에 수백 건이다(ssancarerp 귀속 10월 430건) → 한 요청에 CLOSE_CHUNK 건씩 끊어 닫는다.
 *   - 미리보기의 이월 예상 = 실행 결과(12-03: 미리보기 6건 −162,646 ↔ 실행 7건 −212,646 — 사내직원 건당 재평가를 못 봤다).
 */
class SecondaryCloseChipsTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function finance(): User
    {
        return User::factory()->create(['permission' => 'user', 'role' => '재무', 'email_verified_at' => now()]);
    }

    /** KRW 차(매입 1천만 · 판매가 $sale · 전액 확정 입금) + 지급된 정산 = 2차 대기(비용 대기). */
    private function paid(Salesman $sm, int $sale = 12_000_000, string $type = 'per_unit'): array
    {
        $v = Vehicle::create([
            'vehicle_number' => 'SC'.++$this->n, 'sales_channel' => 'export', 'currency' => 'KRW', 'exchange_rate' => 1,
            'salesman_id' => $sm->id, 'purchase_price' => 10_000_000, 'purchase_date' => '2026-10-01',
            'sale_price' => $sale, 'sale_date' => '2026-10-02',
        ]);
        $v->finalPayments()->create(['type' => 'balance', 'amount' => $sale, 'payment_date' => '2026-10-05', 'confirmed_at' => now()]);

        Settlement::$allowBatchPayout = true;
        $s = Settlement::create([
            'vehicle_id' => $v->id, 'salesman_id' => $sm->id, 'settlement_type' => $type,
            'settlement_ratio' => $type === 'ratio' ? 50 : null,
            'settlement_status' => 'confirmed', 'confirmed_at' => '2026-10-15', 'attributed_month' => '2026-10-01',
        ]);
        $s->forceFill(['settlement_status' => 'paid', 'paid_at' => now()])->save();
        Settlement::$allowBatchPayout = false;

        return [$v->fresh(), $s->fresh()];
    }

    private function employee(): Salesman
    {
        return Salesman::create(['name' => '사내', 'type' => 'employee', 'is_active' => true, 'per_unit_tier_enabled' => true]);
    }

    private function chip(array $axes, string $axis, string $value): array
    {
        foreach ($axes as $a) {
            foreach ($a['chips'] as $c) {
                if ($a['axis'] === $axis && $c['value'] === $value) {
                    return $c;
                }
            }
        }
        $this->fail("칩이 없다: {$axis}:{$value}");
    }

    /** 칩 세 개가 건수와 함께 그려지고, 누르면 걸리고 다시 누르면 풀린다. 게이트 예외 칩은 귀속월을 풀지 않는다. */
    public function test_three_chips_show_counts_and_toggle_without_clearing_the_month(): void
    {
        $sm = $this->employee();
        [$v1] = $this->paid($sm);
        [, $waiting] = $this->paid($sm);
        [, $gated] = $this->paid($sm);
        $v1->update(['cost_towing' => 50_000]);                                   // → 2차 가능
        $gated->forceFill(['gate_override_at' => now()])->saveQuietly();          // 비용 대기 + 게이트 예외
        $this->actingAs($this->finance());

        $c = Volt::test('erp.settlements.index')->set('monthFilter', '2026-10');
        $axes = $c->get('secondaryChipAxes');
        $this->assertSame(2, $this->chip($axes, 'secondary', 'waiting')['count']);
        $this->assertSame(1, $this->chip($axes, 'secondary', 'ready')['count']);
        $this->assertSame(1, $this->chip($axes, 'gate', '1')['count']);
        $c->assertSeeHtml('data-filter-chip="secondary:waiting"')->assertSeeHtml('data-filter-chip="gate:1"');

        $c->call('chipClick', 'secondary', 'waiting')->assertSet('secondaryFilter', 'waiting');
        $c->call('chipClick', 'gate', '1')->assertSet('overrideOnly', true)->assertSet('monthFilter', '2026-10');
        $this->assertSame(1, $this->chip($c->get('secondaryChipAxes'), 'secondary', 'waiting')['count'], '게이트 예외 안의 비용 대기만');
        $this->assertSame([$gated->id], $c->get('settlements')->pluck('id')->all());

        $c->call('chipClick', 'secondary', 'ready')->assertSet('secondaryFilter', 'ready');     // 하나만 켜진다
        $c->call('chipClick', 'secondary', 'ready')->assertSet('secondaryFilter', '');          // 다시 누르면 해제
        $c->call('chipClick', 'secondary', 'closed')->assertSet('secondaryFilter', '');         // 칩에 없는 값은 무시
        $c->call('chipClick', 'domestic')->assertSet('chipFilters', ['domestic' => '1']);       // 다른 축은 공용 그대로
        $this->assertSame('pending', $waiting->fresh()->secondary_status);
    }

    /** 🔑 「비용 대기」 칩을 켰을 때만 일괄 마감이 비용 대기를 닫는다 — 그때 「2차 가능」은 건드리지 않는다. */
    public function test_waiting_chip_makes_the_bulk_close_take_waiting_rows_only(): void
    {
        $sm = $this->employee();
        [$v1, $ready] = $this->paid($sm);
        [, $w1] = $this->paid($sm);
        [, $w2] = $this->paid($sm);
        $v1->update(['cost_towing' => 50_000]);
        $this->actingAs($this->finance());

        $c = Volt::test('erp.settlements.index')->set('monthFilter', '2026-10')->call('chipClick', 'secondary', 'waiting');
        $c->assertSet('secondaryPendingCount', 2)
            ->assertSee(__('settlement.batch.close_secondary_waiting', ['count' => 2]))
            ->call('openCloseSecondaryModal')
            ->assertSet('showCloseSecondaryModal', true)
            ->assertSee(__('settlement.batch.close_waiting_warning'));
        $preview = $c->get('closeSecondaryPreview');
        $this->assertSame('waiting', $preview['which']);
        $this->assertEqualsCanonicalizing([$w1->id, $w2->id], array_column($preview['ready'], 'id'));

        $c->call('closeSecondaryMonth')->assertSet('showCloseSecondaryModal', false);
        $this->assertSame('closed', $w1->fresh()->secondary_status);
        $this->assertSame('closed', $w2->fresh()->secondary_status);
        $this->assertSame('pending', $ready->fresh()->secondary_status, '비용 대기 일괄이 2차 가능까지 닫았다');
    }

    /** 귀속월 없이는 비용 대기 일괄 버튼이 안 뜬다(jin 12-03 «귀속월을 고른 상태에서만»). */
    public function test_waiting_bulk_needs_a_month(): void
    {
        [, $w] = $this->paid($this->employee());
        $this->actingAs($this->finance());

        Volt::test('erp.settlements.index')->set('monthFilter', '')->call('chipClick', 'secondary', 'waiting')
            ->assertSet('secondaryPendingCount', 0)
            ->call('openCloseSecondaryModal')
            ->assertSet('showCloseSecondaryModal', false);
        $this->assertSame('pending', $w->fresh()->secondary_status);
    }

    /** 💸 미리보기의 이월 · 건당 재평가 = 실행 결과. 지급 때 20만 → 지급 뒤 판매가가 내려 10만. */
    public function test_preview_shows_the_retier_and_carryover_that_the_close_will_write(): void
    {
        $sm = $this->employee();
        [$v, $s] = $this->paid($sm, 12_000_000);
        [, $plain] = $this->paid($sm, 12_000_000);
        $this->assertSame(200_000, (int) $s->per_unit_amount);
        $v->update(['sale_price' => 10_000_000]);                                  // 총마진 81만 → 10만 등급

        $fresh = Settlement::with(['vehicle.finalPayments', 'vehicle.receivableHistories', 'salesman'])->find($s->id);
        $this->assertSame(['carry' => -100_000, 'per_unit_from' => 200_000, 'per_unit_to' => 100_000], SecondaryCloseService::previewClose($fresh));
        $this->assertSame(['carry' => 0, 'per_unit_from' => null, 'per_unit_to' => null], SecondaryCloseService::previewClose($fresh, false), '이월 없이 마감은 재평가도 없다');
        $this->assertSame(200_000, (int) $s->fresh()->per_unit_amount, '미리보기가 값을 썼다');

        $this->actingAs($this->finance());
        $c = Volt::test('erp.settlements.index')->set('monthFilter', '2026-10')->call('chipClick', 'secondary', 'waiting')->call('openCloseSecondaryModal');
        $preview = $c->get('closeSecondaryPreview');
        $rows = array_column($preview['ready'], null, 'id');
        $this->assertSame(-100_000, $rows[$s->id]['carry']);
        $this->assertSame(0, $rows[$plain->id]['carry']);
        $this->assertSame(['count' => 1, 'plus' => 0, 'minus' => -100_000], $preview['carry']);
        $c->assertSee(__('settlement.batch.close_row_retier', ['from' => '200,000', 'to' => '100,000']))
            ->assertSee(__('settlement.batch.close_carry_summary', ['count' => 1, 'plus' => '0', 'minus' => '100,000']));

        $c->call('closeSecondaryMonth');
        $this->assertSame(-100_000, (int) $s->fresh()->carryover_out_krw, '미리보기와 실행이 다르다');
        $this->assertSame(100_000, (int) $s->fresh()->per_unit_amount);

        // 콘솔 미리보기도 같은 값을 말한다
        [$v2] = $this->paid($sm, 12_000_000);
        $v2->update(['sale_price' => 10_000_000]);
        $this->artisan('settlements:close-secondary', ['--month' => '2026-10'])
            ->expectsOutputToContain('건당 재평가 200,000 → 100,000')
            ->expectsOutputToContain('이월 1건 (+0 / -100,000)')
            ->assertSuccessful();
    }

    /** 🐢 수백 건을 한 요청에 닫지 않는다 — CLOSE_CHUNK 건씩, 남으면 다음 묶음을 부른다. */
    public function test_bulk_close_runs_in_chunks(): void
    {
        $sm = Salesman::create(['name' => '프리', 'type' => 'freelance', 'is_active' => true]);
        $ids = [];
        for ($i = 0; $i < 32; $i++) {
            $ids[] = $this->paid($sm, 12_000_000, 'ratio')[1]->id;
        }
        $this->actingAs($this->finance());

        $c = Volt::test('erp.settlements.index')->set('monthFilter', '2026-10')->call('chipClick', 'secondary', 'waiting')
            ->call('openCloseSecondaryModal')->call('closeSecondaryMonth');
        $this->assertSame(30, Settlement::whereIn('id', $ids)->where('secondary_status', 'closed')->count(), '첫 요청은 한 묶음만');
        $run = $c->get('closeRun');
        $this->assertTrue($run['active']);
        $this->assertSame([30, 32], [$run['ok'], $run['total']]);
        $c->assertSet('showCloseSecondaryModal', true)->assertSeeHtml('data-close-running');

        $c->call('closeSecondaryChunk')->assertSet('showCloseSecondaryModal', false);
        $this->assertSame(32, Settlement::whereIn('id', $ids)->where('secondary_status', 'closed')->count());
        $this->assertFalse($c->get('closeRun')['active']);

        $c->call('closeSecondaryChunk');   // 끝난 뒤의 호출은 아무것도 하지 않는다
        $this->assertSame(32, $c->get('closeRun')['ok']);
    }

    /** 영업은 묶음 호출로도 닫지 못한다. */
    public function test_chunk_call_is_forbidden_without_close_permission(): void
    {
        [, $w] = $this->paid($this->employee());
        $this->actingAs(User::factory()->create(['permission' => 'user', 'role' => '영업', 'email_verified_at' => now()]));

        try {
            Volt::test('erp.settlements.index')->set('closeRun', ['active' => true, 'which' => 'waiting', 'cursor' => 0, 'ok' => 0, 'skip' => 0, 'fail' => 0, 'total' => 1])
                ->call('closeSecondaryChunk');
        } catch (\Throwable) {
        }
        $this->assertSame('pending', $w->fresh()->secondary_status);
    }
}
