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

    /**
     * 🪪 이 연결이 어느 ERP 계정으로 묶여 있나 (jin 2026-12-04 «챗GPT 에서는 내가 ERP 에 뭘로 로그인한지 모르잖아?»).
     * 연결은 처음 「허용」할 때 로그인돼 있던 계정에 묶인다 — 공용 PC 에서 남의 계정으로 묶이는 일을 사용자가 스스로 확인하게 한다.
     * 본인 정보라 이메일(로그인 아이디)을 보여 준다. 전화번호는 싣지 않는다.
     */
    public function me(User $user): array
    {
        $sids = $user->aiScopeSalesmanIds();
        $finance = app(FinanceQueries::class);
        $stats = app(StatsQueries::class);
        $audiences = ['staff' => '직원용', 'finance' => '재무용', 'executive' => '임원용', 'system' => '시스템관리자용'];

        return [
            'name' => $user->name,
            'login_email' => $user->email,
            'permission' => __('nav.permission.'.$user->permission, [], 'ko'),
            'role' => $user->permission === 'user' ? $user->role : null,
            'approval_title' => $user->permission === 'admin' ? $user->approval_title : null,
            'viewer' => $user->isViewer(),
            'vehicle_scope' => $sids === null ? '전체 차량'
                : ($user->role === '영업' ? '본인 담당 차량만' : '담당 영업 '.count($sids).'명의 차량(휴가 위임받은 팀 포함)'),
            'can_see' => array_values(array_filter([
                '업무 가이드('.implode(' · ', array_map(fn ($a) => $audiences[$a] ?? $a, $user->assistantAudiences())).')',
                $user->canViewReceivables() ? '미수 — 회사 전체(채권관리 화면과 같음)' : '미수 — 내 담당 범위',
                '차량 조회 — 위 차량 범위',
                $user->canManageUsers() ? '사용자 목록(사용자 관리 화면과 같은 범위)' : null,
                $finance->canSeeCapital($user) ? '자금 현황' : null,
                $finance->canSeePayouts($user) ? '월정산 내역' : null,
                $user->canSeeStaffPayout() ? '월정산 송금 구성 · 달별 비교'.($finance->canSeePayrollTotals($user) ? '(급여 합계 포함)' : '(급여 제외)') : null,
                app(SalesQueries::class)->canSee($user) ? '월별 판매 통계(관리자 대시보드와 같음)' : null,
                $stats->canSeeWeekly($user) ? '주간 실적(주간현황 알림톡과 같음)' : null,
                app(AlimtalkQueries::class)->canSee($user) ? '알림톡 구성 안내(언제 · 누구에게 · 숫자 기준)' : null,
                $stats->canSeeSettlements($user) ? '정산 현황 · 담당자별 정산(정산 처리 화면을 보는 사람)' : null,
                $stats->canSeeShipping($user) ? '선적 일정 — 위 차량 범위' : null,
                $stats->canSeeStock($user) ? '재고 현황 · 진행 단계 분포 · 판매 · 입금 분석표 — 위 차량 범위' : null,
                $finance->canSeeDomesticComposition($user) ? '내수직원 월정산 구성' : null,
                $stats->canSeeHistory($user) ? '과거 시점 값 · 추이(재고 · 진행 단계'.($stats->canSeeHistory($user, 'receivable') ? ' · 미수' : '').')' : null,
                $stats->canSeeSalesBreakdown($user) ? '바이어별 · 국가별 판매 통계 · 월별 매입 통계' : null,
            ])),
            'note' => '이 연결은 처음 「허용」을 누를 때 ERP 에 로그인돼 있던 계정에 묶입니다. 본인 계정이 아니면 AI 앱에서 이 플러그인(커넥터) 연결을 끊고, ERP 에 본인 계정으로 로그인한 뒤 다시 연결하세요. 조회만 할 수 있고 수정 · 저장 · 발송은 할 수 없습니다.',
        ];
    }
}
