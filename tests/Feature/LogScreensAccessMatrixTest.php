<?php

namespace Tests\Feature;

use App\Models\AlimtalkLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * 로그 화면 접근 권한 매트릭스 (jin 2026-07-28 확정).
 *
 *   운영 로그 3종 (문서접근·감사·메일발송) = **[관리] 이상**
 *      시스템관리자(super) · 최고관리자(admin) · 업무관리자(manager) · role='관리'
 *   알림톡 로그 = **업무관리자 이상**(super · admin · manager — jin 2026-12-03 «나만 보니까 오류 난지 모른다»). 본문은 super 만.
 *   알림톡 안내(수신자 · 주기 설정) = **시스템관리자 전용**
 *
 * 라우트 미들웨어(operation-logs / super-admin)와 컴포넌트 mount 가드 이중으로 막는다.
 */
class LogScreensAccessMatrixTest extends TestCase
{
    use RefreshDatabase;

    private const OPERATION_LOG_ROUTES = [
        '/admin/document-access-logs',
        '/admin/audit-logs',
        '/admin/mail-delivery-logs',
    ];

    private const SUPER_ONLY_ROUTES = [
        '/admin/alimtalk-catalog',
    ];

    private function user(string $permission, ?string $role = null): User
    {
        return User::factory()->create([
            'permission' => $permission,
            'role' => $role ?? '관리',
            'email_verified_at' => now(),
        ]);
    }

    public function test_operation_logs_allowed_for_manage_level_and_above(): void
    {
        $allowed = [
            'super' => $this->user('super'),
            'admin' => $this->user('admin'),
            'manager' => $this->user('manager'),
            'role=관리' => $this->user('user', '관리'),
        ];

        foreach ($allowed as $label => $user) {
            foreach (self::OPERATION_LOG_ROUTES as $route) {
                $this->actingAs($user)->get($route)->assertOk("{$label} 이 {$route} 접근 불가");
            }
        }
    }

    public function test_operation_logs_blocked_for_other_roles(): void
    {
        foreach (['영업', '수출통관', '재무'] as $role) {
            $user = $this->user('user', $role);
            foreach (self::OPERATION_LOG_ROUTES as $route) {
                $this->actingAs($user)->get($route)->assertForbidden("role={$role} 이 {$route} 에 뚫림");
            }
        }
    }

    public function test_alimtalk_screens_are_super_only(): void
    {
        foreach (self::SUPER_ONLY_ROUTES as $route) {
            $this->actingAs($this->user('super'))->get($route)->assertOk("super 가 {$route} 접근 불가");

            // 최고관리자·업무관리자·관리 전부 차단 (jin: 알림톡은 super 만)
            foreach (['admin', 'manager'] as $permission) {
                $this->actingAs($this->user($permission))->get($route)
                    ->assertForbidden("{$permission} 이 {$route} 에 뚫림");
            }
            $this->actingAs($this->user('user', '관리'))->get($route)
                ->assertForbidden("role=관리 가 {$route} 에 뚫림");
        }
    }

    /** 알림톡 로그 = 업무관리자 이상. 관리 · 그 밖의 역할은 못 연다. 확인 처리도 같은 범위. */
    public function test_alimtalk_logs_open_to_manager_and_above(): void
    {
        foreach (['super', 'admin', 'manager'] as $permission) {
            $this->actingAs($this->user($permission))->get('/admin/alimtalk-logs')->assertOk("{$permission} 이 알림톡 로그 접근 불가");
        }
        foreach (['관리', '재무', '수출통관', '영업'] as $role) {
            $this->actingAs($this->user('user', $role))->get('/admin/alimtalk-logs')->assertForbidden("role={$role} 이 알림톡 로그에 뚫림");
        }

        $failed = AlimtalkLog::create(['template_code' => 'erp_sale_unpaid', 'phone' => '01000000000', 'message' => 'm', 'status' => 'failed', 'error' => 'K101']);
        Volt::actingAs($this->user('manager'))->test('admin.alimtalk-logs.index')->call('acknowledge', $failed->id);
        $this->assertNotNull($failed->fresh()->acknowledged_at, '업무관리자도 확인 처리를 한다');
        Volt::actingAs($this->user('user', '관리'))->test('admin.alimtalk-logs.index')->assertForbidden();
    }

    /** 본문은 시스템관리자에게만 — 대표용 자금보고 · 월결산 본문이 로그에 그대로 남는다. 실패 사유는 누구에게나 보인다. */
    public function test_alimtalk_log_body_is_shown_to_super_only(): void
    {
        AlimtalkLog::create(['template_code' => 'erp_capital_weekly', 'phone' => '01000000000', 'message' => '통장잔액비밀문구 1,234,567,890원', 'status' => 'sent']);
        AlimtalkLog::create(['template_code' => 'erp_sale_unpaid', 'phone' => '01000000001', 'message' => '본문', 'status' => 'failed', 'error' => 'K101']);

        foreach (['admin', 'manager'] as $permission) {
            $this->actingAs($this->user($permission))->get('/admin/alimtalk-logs')
                ->assertOk()->assertDontSee('통장잔액비밀문구')->assertSee('K101');
        }
        $this->actingAs($this->user('super'))->get('/admin/alimtalk-logs')->assertSee('통장잔액비밀문구');
    }

    /** 권한 헬퍼 자체도 고정 — 미들웨어·컴포넌트·사이드바가 전부 이걸 본다. */
    public function test_can_view_operation_logs_helper(): void
    {
        $this->assertTrue($this->user('super')->canViewOperationLogs());
        $this->assertTrue($this->user('admin')->canViewOperationLogs());
        $this->assertTrue($this->user('manager')->canViewOperationLogs());
        $this->assertTrue($this->user('user', '관리')->canViewOperationLogs());
        $this->assertFalse($this->user('user', '영업')->canViewOperationLogs());
        $this->assertFalse($this->user('user', '재무')->canViewOperationLogs());
    }
}
