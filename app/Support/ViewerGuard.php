<?php

namespace App\Support;

use App\Exceptions\ViewerReadOnlyException;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Auth;

/**
 * 👁️ 뷰어(읽기 전용) 계정의 쓰기를 **한 곳에서** 막는다 (jin 2026-12-03).
 *
 * 뷰어 = 최고관리자와 같은 메뉴 · 같은 범위를 보되 수정 · 삭제를 못 하는 계정(`users.is_viewer`, 사외이사 등).
 * 화면마다 버튼을 숨기는 것으로는 빠지는 곳이 생긴다 — 그래서 DB 에 쓰기 직전(`Connection::beforeExecuting`)에 막는다.
 * Eloquent · raw 쿼리 · bulk update 가 전부 이 문을 지난다.
 *
 * ⚠️ DB 밖으로 나가는 것(알림톡 · 메일 · NICE 조회 · 파일 저장소)은 **DB 쓰기보다 먼저** 일어난다 — 그런 서비스의 입구에서
 *    `ViewerGuard::deny()` 를 따로 부른다. 새 외부 연동을 만들면 같이 넣는다.
 */
class ViewerGuard
{
    /**
     * 뷰어도 쓸 수 있는 표 — 로그인 유지와 「무엇을 봤나」 기록뿐이다.
     * (실측으로 정했다: `ViewerAccountTest` 가 뷰어로 전 화면을 열어 여기 없는 표에 쓰는 화면이 있으면 실패한다.)
     */
    public const ALLOWED_TABLES = ['sessions', 'cache', 'cache_locks', 'document_access_logs', 'ai_connector_calls'];   // ai_connector_calls = AI 커넥터 조회 기록(2026-12-04 — 뷰어 계정이 써도 기록은 남는다)

    /** `users` 는 본인 로그인 흔적 · 비밀번호 · 언어만(로그인 · 로그아웃 · 내 설정). 그 밖의 칸이 섞이면 막는다. */
    public const ALLOWED_USER_COLUMNS = ['remember_token', 'last_login_at', 'updated_at', 'password', 'locale'];

    /**
     * 🤖 이 요청을 읽기 전용으로 강제한다 — AI 커넥터 요청(`AiConnectorRequest`)이 켠다 (2026-12-04).
     * 사용자가 뷰어가 아니어도 DB 쓰기가 막힌다(허용 표는 뷰어와 같다). 켠 쪽이 try/finally 로 반드시 끈다.
     */
    public static bool $forceReadOnly = false;

    public static function attach(Connection $connection): void
    {
        $connection->beforeExecuting(function (string $sql) {
            self::check($sql);
        });
    }

    /** 지금 로그인한 사람이 뷰어인가. 로그인 사용자가 아직 풀리지 않았으면 false(여기서 사용자를 조회하지 않는다 — 조회가 다시 이 훅을 부른다). */
    public static function active(): bool
    {
        if (self::$forceReadOnly) {
            return true;
        }
        if (! Auth::hasUser()) {
            return false;
        }
        $user = Auth::user();

        return $user instanceof User && $user->isViewer();
    }

    /** DB 밖으로 나가는 동작의 입구에서 부른다 — 뷰어면 403. */
    public static function deny(): void
    {
        if (self::active()) {
            throw new ViewerReadOnlyException;
        }
    }

    /**
     * Livewire 메서드 이름이 「바꾸는 동작」인가 — 뷰어면 실행 전에 멈춘다.
     * 보기 · 열기 · 닫기 · 검색 · 정렬 · 필터는 지나간다(`close…` 는 창 닫기와 섞여 있어 넣지 않는다 — 2차 마감은 DB 가드가 막는다).
     */
    public const MUTATING_PREFIXES = [
        'save', 'store', 'delete', 'destroy', 'remove', 'send', 'resend', 'apply', 'approve', 'reject', 'submit', 'upload', 'import',
        'create', 'confirm', 'convert', 'transfer', 'lookup', 'fetch', 'execute', 'pay', 'register', 'issue', 'finalize', 'acknowledge',
        'handover', 'recapture', 'unlock', 'decide', 'merge', 'request', 'retry', 'restore', 'revert', 'void', 'hold', 'release',
        'assign', 'grant', 'sync', 'run', 'generate', 'mark',
    ];

    public static function isMutatingCall(string $method): bool
    {
        foreach (self::MUTATING_PREFIXES as $prefix) {
            // 접두어 뒤가 대문자거나 끝일 때만(예: save · saveVehicle — `payload…` 같은 우연한 일치는 제외).
            if (preg_match('/^'.$prefix.'(?:[A-Z_]|$)/', $method)) {
                return true;
            }
        }

        return false;
    }

    public static function check(string $sql): void
    {
        // 읽기는 바로 통과 — 동사부터 본다(이 훅은 모든 쿼리에서 불린다).
        if (! preg_match('/^\s*(insert|update|delete|replace|truncate|alter|drop|create)\b/i', $sql, $verb)) {
            return;
        }
        if (! self::active()) {
            return;
        }
        $table = preg_match('/^\s*(?:insert\s+(?:or\s+\w+\s+)?(?:ignore\s+)?into|replace\s+into|update|delete\s+from)\s+[`"\[]?([\w]+)/i', $sql, $m)
            ? strtolower($m[1]) : '';

        if (in_array($table, self::ALLOWED_TABLES, true)) {
            return;
        }
        if ($table === 'users' && strtolower($verb[1]) === 'update' && self::onlyTouchesOwnLoginColumns($sql)) {
            return;
        }

        throw new ViewerReadOnlyException;
    }

    /** `update users set a = ?, b = ? where …` 의 a · b 가 전부 허용 칸인가. */
    private static function onlyTouchesOwnLoginColumns(string $sql): bool
    {
        if (! preg_match('/\bset\b(.+?)\bwhere\b/is', $sql, $m)) {
            return false;
        }
        preg_match_all('/[`"\[]?(\w+)[`"\]]?\s*=/', $m[1], $cols);
        $cols = array_map('strtolower', $cols[1]);

        return $cols !== [] && array_diff($cols, self::ALLOWED_USER_COLUMNS) === [];
    }
}
