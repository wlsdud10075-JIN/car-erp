<?php

namespace Tests\Feature;

use App\Exceptions\ViewerReadOnlyException;
use App\Http\Middleware\BlockViewerRequests;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\BizmAlimtalkService;
use App\Services\NiceApiService;
use App\Support\AlimtalkRecipients;
use App\Support\ViewerGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * 👁️ 뷰어(읽기 전용) 계정 (jin 2026-12-03 — 사외이사: «보여지는 메뉴는 최고관리자와 같지만 읽기용으로 삭제 수정 불가»).
 *
 * 지키는 것:
 *   - 최고관리자가 여는 화면은 뷰어도 전부 연다(메뉴 · 범위가 같다). 화면을 여는 것만으로 쓰기가 일어나는 곳이 있으면 여기서 깨진다.
 *   - 무엇을 바꾸는 것은 Eloquent 든 raw 쿼리든 막힌다. 로그인 유지 · 열람 기록 · 본인 비밀번호만 예외.
 *   - 내려받기(엑셀)는 막고, 표시가 꺼진 계정 · 최고관리자가 아닌 계정에는 아무 영향이 없다.
 */
class ViewerAccountTest extends TestCase
{
    use RefreshDatabase;

    private function admin(bool $viewer = false): User
    {
        $u = User::factory()->create(['permission' => 'admin', 'role' => '관리', 'email_verified_at' => now()]);
        if ($viewer) {
            DB::table('users')->where('id', $u->id)->update(['is_viewer' => true]);
        }

        return $u->fresh();
    }

    /** 내려받기 · 로그아웃처럼 「화면」이 아닌 GET 은 열람 대상이 아니다. */
    private const NOT_A_SCREEN = '#(export|download|logout|/up$|livewire|storage|_debug|sign/|a/payout|provide|template|guides/.+/asset|/print|excel)#i';

    public function test_every_screen_an_admin_opens_also_opens_for_a_viewer(): void
    {
        Vehicle::create(['vehicle_number' => 'VIEW-1', 'sales_channel' => 'export', 'purchase_price' => 1_000_000]);
        $admin = $this->admin();
        $viewer = $this->admin(viewer: true);

        $uris = collect(Route::getRoutes())
            ->filter(fn ($r) => in_array('GET', $r->methods(), true) && ! str_contains($r->uri(), '{')
                && in_array('web', $r->gatherMiddleware(), true) && ! preg_match(self::NOT_A_SCREEN, '/'.$r->uri()))
            ->map(fn ($r) => '/'.ltrim($r->uri(), '/'))->unique()->values();
        $this->assertGreaterThan(20, $uris->count());

        $broken = [];
        foreach ($uris as $uri) {
            $asAdmin = $this->actingAs($admin)->get($uri)->getStatusCode();
            if ($asAdmin !== 200) {
                continue;   // 최고관리자도 못 여는 주소(시스템관리자 전용 등)는 비교 대상이 아니다
            }
            $asViewer = $this->actingAs($viewer)->get($uri)->getStatusCode();
            if ($asViewer !== 200) {
                $broken[] = "{$uri} → {$asViewer}";
            }
        }
        $this->assertSame([], $broken, '최고관리자는 여는데 뷰어는 못 여는 화면 — 여는 것만으로 쓰기가 일어나는지 본다');
    }

    public function test_viewer_cannot_change_anything_through_models_or_raw_queries(): void
    {
        $v = Vehicle::create(['vehicle_number' => 'VIEW-2', 'sales_channel' => 'export', 'purchase_price' => 1_000_000]);
        $this->actingAs($this->admin(viewer: true));

        foreach ([
            'model update' => fn () => $v->update(['purchase_price' => 2]),
            'model create' => fn () => Vehicle::create(['vehicle_number' => 'VIEW-3', 'sales_channel' => 'export']),
            'model delete' => fn () => $v->delete(),
            'raw update' => fn () => DB::table('vehicles')->where('id', $v->id)->update(['purchase_price' => 3]),
            'raw delete' => fn () => DB::table('vehicles')->where('id', $v->id)->delete(),
            'other user' => fn () => DB::table('users')->update(['permission' => 'super']),
            'own flag' => fn () => DB::table('users')->where('id', auth()->id())->update(['is_viewer' => false, 'updated_at' => now()]),
        ] as $label => $attempt) {
            try {
                $attempt();
                $this->fail("{$label}: 막히지 않았다");
            } catch (ViewerReadOnlyException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        $this->assertSame(1_000_000, (int) DB::table('vehicles')->where('id', $v->id)->value('purchase_price'));
        $this->assertSame(1, DB::table('vehicles')->count());
    }

    public function test_viewer_keeps_login_traces_and_own_password(): void
    {
        $viewer = $this->admin(viewer: true);
        $this->actingAs($viewer);

        DB::table('users')->where('id', $viewer->id)->update(['last_login_at' => now(), 'remember_token' => 'x', 'updated_at' => now()]);
        $viewer->forceFill(['password' => 'new-password-1234'])->save();
        $this->assertTrue(Hash::check('new-password-1234', $viewer->fresh()->password));
    }

    public function test_flag_is_ignored_unless_the_account_is_an_admin(): void
    {
        $manager = User::factory()->create(['permission' => 'manager', 'role' => '관리']);
        DB::table('users')->where('id', $manager->id)->update(['is_viewer' => true]);
        $manager = $manager->fresh();
        $this->assertFalse($manager->isViewer());

        $this->actingAs($manager);
        $v = Vehicle::create(['vehicle_number' => 'VIEW-4', 'sales_channel' => 'export']);
        $this->assertTrue($v->exists);

        $this->actingAs($this->admin());
        $this->assertFalse(ViewerGuard::active());
        $v->update(['purchase_price' => 5]);
        $this->assertSame(5, (int) $v->fresh()->purchase_price);
    }

    public function test_guard_is_quiet_when_nobody_is_logged_in(): void
    {
        $this->assertFalse(ViewerGuard::active());
        $this->assertTrue(Vehicle::create(['vehicle_number' => 'VIEW-5', 'sales_channel' => 'export'])->exists);
    }

    /** 실제 로그인 · 로그아웃이 된다 — 그때 쓰이는 것(세션 · 로그인 흔적)은 뷰어에게도 열려 있어야 한다. */
    public function test_viewer_can_log_in_and_out(): void
    {
        $viewer = $this->admin(viewer: true);
        DB::table('users')->where('id', $viewer->id)->update(['password' => Hash::make('viewer-pass-1234')]);

        Volt::test('auth.login')->set('email', $viewer->email)->set('password', 'viewer-pass-1234')->set('remember', true)
            ->call('login')->assertHasNoErrors();
        $this->assertAuthenticatedAs($viewer->fresh());

        $this->post('/logout')->assertRedirect();
        $this->assertGuest();
    }

    /** 엑셀 내려받기 · 파일 올리기는 요청 단계에서 막는다. 서류 열람은 된다(열람 기록이 남는다). */
    public function test_downloads_and_uploads_are_blocked_but_documents_open(): void
    {
        $v = Vehicle::create(['vehicle_number' => 'VIEW-6', 'sales_channel' => 'export', 'purchase_price' => 1_000_000]);
        $viewer = $this->admin(viewer: true);
        $admin = $this->admin();

        // 내보내기 라우트는 전부 막힌 목록에 있어야 한다 — 새로 만든 내보내기가 빠지면 여기서 잡힌다.
        $exports = collect(Route::getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'export') && in_array('GET', $r->methods(), true))
            ->map(fn ($r) => (string) $r->getName())->values()->all();
        $this->assertEqualsCanonicalizing($exports, BlockViewerRequests::BLOCKED_DOWNLOADS);

        foreach (['/erp/vehicles/export', '/erp/settlements/export', '/erp/buyer-account/export'] as $uri) {
            $this->actingAs($viewer)->get($uri)->assertForbidden();
        }
        $this->actingAs($viewer)->post('/erp/bank-remittances/merged', [])->assertForbidden();
        $this->assertSame(0, DB::table('export_logs')->count());

        // 서류 열람 — 최고관리자와 같은 응답(막히지 않는다)
        $uri = '/erp/vehicles/'.$v->id.'/documents/deregistration';
        $asAdmin = $this->actingAs($admin)->get($uri)->getStatusCode();
        $this->assertSame($asAdmin, $this->actingAs($viewer)->get($uri)->getStatusCode());
        $this->assertNotSame(403, $asAdmin);
    }

    /** 화면에서 「바꾸는 버튼」을 누르면 실행 전에 멈춘다 — 알림톡 · 메일 · NICE 처럼 DB 보다 먼저 나가는 것도 안 나간다. */
    public function test_mutating_actions_stop_before_side_effects(): void
    {
        Http::fake();
        Mail::fake();
        $viewer = $this->admin(viewer: true);
        $this->actingAs($viewer);

        $this->assertTrue(ViewerGuard::isMutatingCall('save'));
        $this->assertTrue(ViewerGuard::isMutatingCall('sendPaidNotice'));
        $this->assertTrue(ViewerGuard::isMutatingCall('applyWarehouseOut'));
        foreach (['openEdit', 'closePanel', 'searchNow', 'sortBy', 'setTab', 'payload', 'savedFilters'] as $safe) {
            $this->assertFalse(ViewerGuard::isMutatingCall($safe), $safe);
        }

        // 재고관리의 「적용」 — 화면은 그대로 열리고, 누르면 안내만 뜬다.
        Volt::test('erp.inventory.index')->call('applyWarehouseOut')->assertDispatched('notify', type: 'error');

        try {
            BizmAlimtalkService::active()->send('erp_daily_summary', '01000000000');
            $this->fail('알림톡 발송이 막히지 않았다');
        } catch (ViewerReadOnlyException) {
        }
        try {
            app(NiceApiService::class)->lookupVehicle('12가3456', '홍길동');
            $this->fail('NICE 조회가 막히지 않았다');
        } catch (ViewerReadOnlyException) {
        }
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('alimtalk_logs')->count());
    }

    /** 뷰어는 대표 알림을 받지 않고 결재선에도 없다. */
    public function test_viewer_gets_no_admin_alimtalk_and_is_not_an_approver(): void
    {
        $viewer = $this->admin(viewer: true);
        $ceo = $this->admin();
        DB::table('users')->where('id', $viewer->id)->update(['phone' => '010-1111-2222', 'approval_title' => '대표']);
        DB::table('users')->where('id', $ceo->id)->update(['phone' => '010-3333-4444', 'approval_title' => '대표']);

        $phones = AlimtalkRecipients::admins();
        $this->assertContains('01033334444', array_map(fn ($p) => preg_replace('/\D/', '', $p), $phones));
        $this->assertNotContains('01011112222', array_map(fn ($p) => preg_replace('/\D/', '', $p), $phones));

        $this->assertSame(0, $viewer->fresh()->approvalRank());
        $this->assertSame(3, $ceo->fresh()->approvalRank());
    }

    /** 표시는 시스템관리자만 바꾼다 — 다른 사람이 같은 계정을 저장해도 그대로다. 켜면 결재 직급이 비워진다. */
    public function test_only_super_can_toggle_the_flag_in_user_management(): void
    {
        $super = User::factory()->create(['permission' => 'super', 'role' => '관리']);
        $manager = User::factory()->create(['permission' => 'manager', 'role' => '관리']);
        $target = $this->admin();
        DB::table('users')->where('id', $target->id)->update(['approval_title' => '상무']);

        Volt::actingAs($manager)->test('admin.users.index')->call('openEdit', $target->id)->assertForbidden();

        $c = Volt::actingAs($super)->test('admin.users.index')->call('openEdit', $target->id)
            ->assertSee(__('user.field.viewer'))->set('is_viewer', true)->call('save')->assertHasNoErrors();
        $this->assertTrue($target->fresh()->isViewer());
        $this->assertNull($target->fresh()->approval_title, '뷰어는 결재선에 못 들어간다');
        $this->assertSame(1, AuditLog::where('action', 'viewer_flag_changed')->count());

        // 권한을 바꾸면 꺼진다
        $c->call('openEdit', $target->id)->set('permission', 'manager')->call('save')->assertHasNoErrors();
        $this->assertFalse((bool) $target->fresh()->is_viewer);
    }

    public function test_banner_is_shown_only_to_viewers(): void
    {
        $viewer = $this->admin(viewer: true);
        $admin = $this->admin();   // 뷰어로 로그인한 뒤에는 계정을 만들 수 없다 — 먼저 만든다
        $this->actingAs($viewer)->get('/erp/dashboard')->assertOk()->assertSee(__('common.viewer_badge'));
        $this->actingAs($admin)->get('/erp/dashboard')->assertOk()->assertDontSee(__('common.viewer_badge'));
    }
}
