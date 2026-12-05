<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\Salesman;
use App\Models\Settlement;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\ColumnLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 차등정산 on/off · 승계 바이어 — 화면 배선 + 권한 (jin 2026-08-04).
 * 둘 다 정산 금액을 바꾸므로 canApprove() — [관리] 이상(role 관리 · 업무관리자 · 최고관리자 · 시스템관리자) — 만 수정 가능해야 한다.
 */
class SettlementTierScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('PRAGMA foreign_keys = OFF');
        // 🚨 Settlement::$paramMemo 는 static 이라 RefreshDatabase 로도 안 지워진다.
        //    앞 테스트 클래스가 Setting 을 바꿔놓으면(예: 승계액 70,000) 그 값이 그대로 새어들어와
        //    이 클래스의 기대값(50,000)이 깨진다 — 실제로 CI 에서만 터졌다(로컬 --filter 로는 재현 안 됨).
        Settlement::flushParamMemo();
    }

    private function admin(): User
    {
        return User::create([
            'name' => '대표', 'email' => 'boss@t.test', 'password' => bcrypt('x'),
            'permission' => 'admin', 'role' => '관리', 'email_verified_at' => now(),
        ]);
    }

    private function salesUser(): User
    {
        return User::create([
            'name' => '영업', 'email' => 'sales@t.test', 'password' => bcrypt('x'),
            'permission' => 'user', 'role' => '영업', 'email_verified_at' => now(),
        ]);
    }

    /**
     * 「[관리] 이상」 = role 관리 · 업무관리자(manager) · 최고관리자(admin) · 시스템관리자(super).
     * jin 2026-08-04 지적 — 최고관리자는 당연히 되고 업무관리자도 포함이다. 넷 다 되는지 박제한다.
     */
    public static function approverProvider(): array
    {
        return [
            '시스템관리자(super)' => ['super', null],
            '최고관리자(admin)' => ['admin', null],
            '업무관리자(manager)' => ['manager', null],
            'role 관리' => ['user', '관리'],
        ];
    }

    #[DataProvider('approverProvider')]
    public function test_every_management_level_can_toggle_tier(string $permission, ?string $role): void
    {
        $u = User::create([
            'name' => '관리자'.$permission, 'email' => $permission.'@t.test', 'password' => bcrypt('x'),
            'permission' => $permission, 'role' => $role ?? '관리', 'email_verified_at' => now(),
        ]);
        $sm = Salesman::create(['name' => '무사백', 'type' => 'employee', 'is_active' => true]);

        Volt::actingAs($u)->test('erp.salesmen.index')
            ->call('openEdit', $sm->id)
            ->set('per_unit_tier_enabled', true)
            ->call('save');

        $this->assertTrue((bool) $sm->fresh()->per_unit_tier_enabled, $permission.' 은 tier 를 켤 수 있어야 한다');
    }

    public function test_admin_can_toggle_tier_and_change_is_audited(): void
    {
        $sm = Salesman::create(['name' => '무사백', 'type' => 'employee', 'is_active' => true]);
        $this->assertFalse((bool) $sm->per_unit_tier_enabled);

        Volt::actingAs($this->admin())->test('erp.salesmen.index')
            ->call('openEdit', $sm->id)
            ->assertSet('per_unit_tier_enabled', false)
            ->set('per_unit_tier_enabled', true)
            ->call('save');

        $this->assertTrue((bool) $sm->fresh()->per_unit_tier_enabled);
        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => Salesman::class,
            'auditable_id' => $sm->id,
            'column_name' => 'per_unit_tier_enabled',
            'new_value' => '1',
        ]);
    }

    /** 🚨 영업이 프로퍼티를 직접 주입해도 tier 가 켜지면 안 된다 (화면 비노출 ≠ 방어). */
    public function test_sales_user_cannot_toggle_tier_by_injecting_property(): void
    {
        $sm = Salesman::create(['name' => '무사백', 'type' => 'employee', 'is_active' => true]);

        Volt::actingAs($this->salesUser())->test('erp.salesmen.index')
            ->call('openEdit', $sm->id)
            ->set('per_unit_tier_enabled', true)
            ->call('save');

        $this->assertFalse((bool) $sm->fresh()->per_unit_tier_enabled, '영업은 tier 를 못 켠다');
        $this->assertDatabaseMissing('audit_logs', [
            'auditable_type' => Salesman::class, 'column_name' => 'per_unit_tier_enabled',
        ]);
    }

    public function test_admin_can_mark_buyer_inherited(): void
    {
        $prev = Salesman::create(['name' => '퇴사자', 'type' => 'employee', 'is_active' => false]);
        $buyer = Buyer::create(['name' => 'VILLA KOHA']);

        $admin = $this->admin();
        Volt::actingAs($admin)->test('erp.buyers.index')
            ->call('openEdit', $buyer->id)
            ->assertSet('is_inherited', false)
            ->set('is_inherited', true)
            ->set('inherited_from_salesman_id_str', (string) $prev->id)
            ->set('inherited_at', '2026-08-04')
            ->call('save');

        $fresh = $buyer->fresh();
        $this->assertTrue((bool) $fresh->is_inherited);
        $this->assertSame($prev->id, $fresh->inherited_from_salesman_id);
        $this->assertSame('2026-08-04', $fresh->inherited_at?->format('Y-m-d'));
        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => Buyer::class, 'column_name' => 'is_inherited', 'new_value' => '1',
        ]);
        // 「승계 전 담당자」도 남는다(2026-12-05) — 이 칸이 그 사람 정산의 건당액(10만 ↔ 5만)을 가른다.
        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => Buyer::class, 'column_name' => 'inherited_from_salesman_id', 'new_value' => (string) $prev->id,
        ]);

        // 사람만 바꿔도 남고, 안 바꾼 저장은 줄을 늘리지 않는다
        $next = Salesman::create(['name' => '다른 퇴사자', 'type' => 'employee', 'is_active' => false]);
        Volt::actingAs($admin)->test('erp.buyers.index')->call('openEdit', $buyer->id)
            ->set('inherited_from_salesman_id_str', (string) $next->id)->call('save');
        Volt::actingAs($admin)->test('erp.buyers.index')->call('openEdit', $buyer->id)->call('save');
        $rows = AuditLog::where('auditable_type', Buyer::class)->where('column_name', 'inherited_from_salesman_id')->orderBy('id')->get();
        $this->assertSame([[null, (string) $prev->id], [(string) $prev->id, (string) $next->id]], $rows->map(fn ($r) => [$r->old_value, $r->new_value])->all());
    }

    /**
     * 🚨 승계 전 담당자·승계일 없이 **체크만** 해도 5만원이 적용돼야 한다 (jin 2026-08-04).
     * 퇴사자가 salesmen 에 아예 없거나(등록 전 퇴사) 누군지 모르는 경우가 실제로 있다.
     * 이 둘을 필수로 바꾸면 그런 바이어를 등록할 수 없게 되므로 nullable 을 테스트로 고정한다.
     */
    public function test_checkbox_alone_is_enough_without_previous_salesman_or_date(): void
    {
        $buyer = Buyer::create(['name' => '퇴사정보없는승계']);

        Volt::actingAs($this->admin())->test('erp.buyers.index')
            ->call('openEdit', $buyer->id)
            ->set('is_inherited', true)
            ->call('save')
            ->assertHasNoErrors();

        $fresh = $buyer->fresh();
        $this->assertTrue((bool) $fresh->is_inherited, '체크만으로 저장돼야 한다');
        $this->assertNull($fresh->inherited_from_salesman_id);
        $this->assertNull($fresh->inherited_at);

        // 그리고 실제로 5만원이 적용되는지 — 체크 하나가 금액을 결정한다.
        $sm = Salesman::create([
            'name' => '사내직원', 'type' => 'employee',
            'per_unit_tier_enabled' => true, 'is_active' => true,
        ]);
        $v = Vehicle::create([
            'vehicle_number' => 'INH-ONLY-1',
            'sales_channel' => 'export', 'currency' => 'KRW', 'exchange_rate' => 1, 'dhl_request' => false,
            'purchase_price' => 20_000_000, 'selling_fee' => 0,
            'sale_price' => 22_000_000, 'sale_date' => '2026-05-01', 'purchase_date' => '2026-04-01',
            'buyer_id' => $buyer->id,
        ]);
        $s = Settlement::create([
            'vehicle_id' => $v->id, 'salesman_id' => $sm->id,
            'settlement_type' => 'per_unit', 'per_unit_amount' => null, 'settlement_status' => 'pending',
        ]);
        $this->assertSame(50_000, $s->effective_per_unit_amount);
    }

    /** 승계 해제 시 원담당자·승계일도 함께 비워진다 — "ON 일 때만 부속 정보 존재" 불변식. */
    public function test_unmarking_inherited_clears_companion_fields(): void
    {
        $prev = Salesman::create(['name' => '퇴사자', 'type' => 'employee', 'is_active' => false]);
        $buyer = Buyer::create([
            'name' => 'KOHA', 'is_inherited' => true,
            'inherited_from_salesman_id' => $prev->id, 'inherited_at' => '2026-08-04',
        ]);

        Volt::actingAs($this->admin())->test('erp.buyers.index')
            ->call('openEdit', $buyer->id)
            ->set('is_inherited', false)
            ->call('save');

        $fresh = $buyer->fresh();
        $this->assertFalse((bool) $fresh->is_inherited);
        $this->assertNull($fresh->inherited_from_salesman_id);
        $this->assertNull($fresh->inherited_at);
    }

    public function test_sales_user_cannot_mark_buyer_inherited(): void
    {
        $buyer = Buyer::create(['name' => 'KOHA2']);

        Volt::actingAs($this->salesUser())->test('erp.buyers.index')
            ->call('openEdit', $buyer->id)
            ->set('is_inherited', true)
            ->call('save');

        $this->assertFalse((bool) $buyer->fresh()->is_inherited);
    }

    /** 감사로그 화면이 영문 컬럼명을 그대로 뱉지 않아야 한다 (SKILLS §8 #41). */
    public function test_new_columns_have_korean_labels(): void
    {
        $this->assertSame('차등 정산(tier) 적용', ColumnLabel::column(Salesman::class, 'per_unit_tier_enabled'));
        $this->assertSame('승계받은 바이어', ColumnLabel::column(Buyer::class, 'is_inherited'));
    }
}
