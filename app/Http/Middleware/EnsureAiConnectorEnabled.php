<?php

namespace App\Http\Middleware;

use App\Support\AiConnector;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🤖 AI 커넥터 스위치 — 꺼져 있으면 커넥터 · OAuth · 안내(.well-known) 주소가 **전부 404** 다 (jin 2026-12-04 시범).
 * 3사가 같은 코드를 쓰므로, 켜지 않은 회사에서는 이 주소들이 「없는 주소」여야 한다(가드 `AiConnectorTest`).
 */
class EnsureAiConnectorEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(AiConnector::enabled(), 404);

        // 커넥터 본체는 사람이 아니라 AI 앱이 부른다 — 토큰이 없을 때 로그인 화면으로 넘기지(302) 않고 401 로 답하게 한다.
        //    (Accept 가 없으면 Laravel 이 「브라우저」로 보고 로그인 화면으로 보낸다. 401 + 안내 머리글이 있어야 AI 앱이 로그인 절차를 시작한다.)
        if ($request->is('mcp/*') && ! $request->expectsJson()) {
            $request->headers->set('Accept', 'application/json, text/event-stream');
        }

        return $next($request);
    }
}
