<?php

use App\Http\Middleware\AiConnectorRequest;
use App\Http\Middleware\EnsureAiConnectorEnabled;
use App\Mcp\Servers\ErpServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

/*
 * 🤖 AI 커넥터 (jin 2026-12-04 시범) — 개인 AI(ChatGPT 등)가 ERP 를 읽는 창구.
 *
 * 스위치(`App\Support\AiConnector::enabled()`, 회사별)가 꺼져 있으면 아래 주소가 **전부 404** 다.
 * Passport 의 OAuth 주소도 여기서 등록한다 — 자동 등록은 꺼 두었다(`AppServiceProvider::register` 의 `Passport::ignoreRoutes()`),
 * 그래야 스위치 안쪽에 둘 수 있다.
 */
Route::middleware([EnsureAiConnectorEnabled::class, 'throttle:240,1'])->group(function () {
    // OAuth 로그인 · 토큰 (Passport) — /oauth/authorize · /oauth/token …
    Route::group(['as' => 'passport.', 'prefix' => 'oauth', 'namespace' => 'Laravel\Passport\Http\Controllers'],
        base_path('vendor/laravel/passport/routes/web.php'));

    // OAuth 안내(.well-known) · 클라이언트 등록(/oauth/register)
    Mcp::oauthRoutes();
    // 연결 등록은 로그인 없이 열린 주소다 — IP 당 분당 10회(이름 찾기는 라우트 등록이 끝나야 되므로 주소로 찾는다)
    collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'oauth/register')?->middleware('throttle:ai-register');

    // 커넥터 본체
    Mcp::web('/mcp/erp', ErpServer::class)->middleware(['auth:api', 'throttle:ai-connector', AiConnectorRequest::class]);   // 사람당 분당 30회
});
