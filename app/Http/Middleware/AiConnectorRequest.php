<?php

namespace App\Http\Middleware;

use App\Services\AiConnector\CallLog;
use App\Support\AiConnector;
use App\Support\ViewerGuard;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 🤖 AI 커넥터 요청 한 건 — ①지정된 사용자인지 ②조회 기록 ③읽기 전용 강제 ④결과 판정 (jin 2026-12-04 시범).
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

        // 조회 기록 — 결과(데이터)는 남기지 않고 「누가 · 무엇을 물었나」만. 기록 표는 읽기 전용 강제의 예외다(`ViewerGuard::ALLOWED_TABLES`).
        $method = (string) $request->input('method', '');
        $isCall = $method === 'tools/call';
        $tool = $isCall ? mb_substr((string) $request->input('params.name', ''), 0, 80) : null;
        $callId = null;
        $started = microtime(true);
        if ($method !== '' && ! str_starts_with($method, 'notifications/')) {
            // 🙋 question = AI 가 넘긴 사용자의 원래 질문(모든 도구의 선택 인자). 인자 칸에는 두 번 적지 않는다.
            $args = $isCall ? (array) $request->input('params.arguments', []) : [];
            $question = is_scalar($args['question'] ?? null) ? mb_substr(trim((string) $args['question']), 0, 500) : '';
            unset($args['question']);
            $callId = DB::table('ai_connector_calls')->insertGetId([
                'user_id' => $user->id,
                'client' => mb_substr((string) (rescue(fn () => $user->token()?->client?->name, null, false) ?? ''), 0, 120) ?: null,
                'method' => mb_substr($method, 0, 60),
                'tool' => $tool,
                'question' => $question !== '' ? $question : null,
                'arguments' => $isCall ? json_encode($args, JSON_UNESCAPED_UNICODE) : null,
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
        }

        // 🔒 이 요청이 끝날 때까지 DB 쓰기를 막는다(뷰어 가드 재사용) — 도구에 버그가 있어도 저장 · 삭제로 번지지 않는다.
        ViewerGuard::$forceReadOnly = true;
        try {
            $response = $next($request);
        } finally {
            ViewerGuard::$forceReadOnly = false;
        }

        // 📝 결과 판정(답함 · 빈 결과 · 권한 없음 · 오류 · 답 못 함) — 기록이 실패해도 응답은 그대로 나간다.
        if ($callId !== null && $isCall) {
            rescue(function () use ($callId, $tool, $response, $started) {
                $rpc = $response instanceof StreamedResponse ? null : json_decode((string) $response->getContent(), true);
                DB::table('ai_connector_calls')->where('id', $callId)
                    ->update(CallLog::judge((string) $tool, is_array($rpc) ? $rpc : null) + ['duration_ms' => (int) round((microtime(true) - $started) * 1000)]);
            }, null, false);
        }

        return $response;
    }
}
