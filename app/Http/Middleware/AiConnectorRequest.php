<?php

namespace App\Http\Middleware;

use App\Support\AiConnector;
use App\Support\ViewerGuard;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🤖 AI 커넥터 요청 한 건 — ①지정된 사용자인지 ②조회 기록 ③읽기 전용 강제 (jin 2026-12-04 시범).
 * `auth:api`(Passport 토큰) 뒤에 둔다. 토큰이 있어도 지정에서 빠졌으면 403 — 관리자가 지정을 빼면 그 순간부터 못 쓴다.
 */
class AiConnectorRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! AiConnector::allows($user)) {
            return response()->json(['jsonrpc' => '2.0', 'error' => ['code' => -32001, 'message' => 'This ERP account is not allowed to use the AI connector.'], 'id' => $request->input('id')], 403);
        }

        // 조회 기록 — 읽기 전용 강제가 걸리기 **전에** 쓴다. 결과(데이터)는 남기지 않고 「무엇을 물었나」만.
        $method = (string) $request->input('method', '');
        if ($method !== '' && ! str_starts_with($method, 'notifications/')) {
            DB::table('ai_connector_calls')->insert([
                'user_id' => $user->id,
                'client' => mb_substr((string) (rescue(fn () => $user->token()?->client?->name, null, false) ?? ''), 0, 120) ?: null,
                'method' => mb_substr($method, 0, 60),
                'tool' => $method === 'tools/call' ? mb_substr((string) $request->input('params.name', ''), 0, 80) : null,
                'arguments' => $method === 'tools/call' ? json_encode($request->input('params.arguments', []), JSON_UNESCAPED_UNICODE) : null,
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
        }

        // 🔒 이 요청이 끝날 때까지 DB 쓰기를 막는다(뷰어 가드 재사용) — 도구에 버그가 있어도 저장 · 삭제로 번지지 않는다.
        ViewerGuard::$forceReadOnly = true;
        try {
            return $next($request);
        } finally {
            ViewerGuard::$forceReadOnly = false;
        }
    }
}
