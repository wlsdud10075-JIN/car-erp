<?php

namespace App\Services\AiConnector;

use App\Models\User;

/**
 * 🤖 AI 커넥터 — 사용자 목록 (jin 2026-12-04 시범). 사용자 관리 화면과 **같은 사람에게 같은 범위**로.
 *  - 볼 수 있는 사람 = `canManageUsers()`(관리 이상). 시스템관리자가 아니면 시스템관리자 계정은 안 보인다.
 *    관리는 본인 팀 영업 계정만(화면 `admin/users` 의 목록 조건과 같다).
 *  - 🚫 이메일 · 전화번호는 싣지 않는다(연락처 — jin «개인식별 금융정보는 동의»).
 */
class UserQueries
{
    public function list(User $actor): array
    {
        if (! $actor->canManageUsers()) {
            return ['error' => '사용자 목록을 볼 권한이 없습니다(사용자 관리 화면과 같은 권한입니다).', 'users' => []];
        }
        $teamOnly = ! $actor->isAdmin() && ! $actor->isManager() && $actor->role === '관리';

        $users = User::query()->with(['salesman:id,user_id,name,left_at', 'managers:id,name'])
            ->when(! $actor->isSuperAdmin(), fn ($q) => $q->where('permission', '!=', 'super'))
            ->when($teamOnly, fn ($q) => $q->whereIn('id', $actor->getManagedSalesmanUserIds())->where('role', '영업')->where('permission', 'user'))
            ->orderByRaw("CASE permission WHEN 'super' THEN 0 WHEN 'admin' THEN 1 WHEN 'manager' THEN 2 ELSE 3 END")->orderBy('name')
            ->limit(300)->get();

        return [
            'scope' => $teamOnly ? '본인 팀 영업 계정' : ($actor->isSuperAdmin() ? '전체' : '전체(시스템관리자 계정 제외)'),
            'count' => $users->count(),
            'users' => $users->map(fn (User $u) => [
                'name' => $u->name,
                'permission' => __('nav.permission.'.$u->permission, [], 'ko'),
                'role' => $u->permission === 'user' ? $u->role : null,
                'approval_title' => $u->permission === 'admin' ? $u->approval_title : null,
                'viewer' => $u->isViewer(),
                'managers' => $u->managers->pluck('name')->implode(', '),
                'resigned' => (bool) $u->salesman?->hasLeft(),
                'last_login' => optional($u->last_login_at)->toDateString(),
                'created' => optional($u->created_at)->toDateString(),
            ])->all(),
            'excel' => ExcelSpec::sheet('사용자목록', '사용자목록', 'users', [
                ['name', '이름', 'text'], ['permission', '권한', 'text'], ['role', '역할', 'text'], ['approval_title', '결재 직급', 'text'],
                ['viewer', '뷰어', 'bool', ExcelSpec::YES], ['managers', '담당 관리', 'text'], ['resigned', '퇴사', 'bool', ExcelSpec::YES],
                ['last_login', '마지막 로그인', 'date'], ['created', '등록일', 'date'],
            ]),
            'note' => '이메일 · 전화번호는 제공하지 않습니다. 계정을 고치거나 만드는 것은 ERP 사용자 관리 화면에서 합니다.',
        ];
    }
}
