<?php

namespace App\Http\Middleware;

use App\Exceptions\ViewerReadOnlyException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 👁️ 뷰어(읽기 전용) 계정 — 요청 단계에서 먼저 막는 것들 (jin 2026-12-03).
 *
 * DB 쓰기는 `ViewerGuard` 가 막지만, **DB 에 닿기 전에 끝나는 일**은 여기서 막아야 한다:
 *   - 파일 올리기(Livewire 임시 업로드 · 은행 서류 합본 업로드) — 저장소에 파일이 먼저 생긴다
 *   - 엑셀 내려받기 — jin «화면 보기와 서류 열람은 허용, 엑셀 내려받기는 막기»
 * 화면 조작(Livewire update) · 로그아웃 · 언어 바꾸기는 지나간다. 서류 열람(GET, 문서접근로그가 남는다)도 지나간다.
 */
class BlockViewerRequests
{
    /** 뷰어도 보낼 수 있는 GET 아닌 요청 — 라우트 이름(화면 조작 · 로그아웃 · 언어). */
    private const ALLOWED_POST = ['default-livewire.update', 'livewire.update', 'logout', 'locale.update'];

    /** 내려받기(GET) — 라우트 이름. 새 내보내기를 만들면 여기에 넣는다(`ViewerAccountTest` 가 export 라우트를 훑어 빠진 것을 잡는다). */
    public const BLOCKED_DOWNLOADS = [
        'erp.vehicles.export', 'erp.settlements.export', 'erp.buyer-account.export', 'erp.payout-batches.export', 'payout.approve.export',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        // 여기서 로그인 사용자를 **직접 푼다** — 이 미들웨어는 라우트의 `auth` 보다 먼저 돈다. 풀어 두면 뒤의 DB 가드 ·
        // Livewire 호출 훅(`ViewerGuard::active()` = 이미 풀린 사용자만 본다)도 같은 사용자를 본다.
        if (! $request->user()?->isViewer()) {
            return $next($request);
        }
        if (! $request->isMethodSafe()) {
            if (in_array((string) $request->route()?->getName(), self::ALLOWED_POST, true)) {
                return $next($request);
            }
            throw new ViewerReadOnlyException;
        }
        if (in_array((string) $request->route()?->getName(), self::BLOCKED_DOWNLOADS, true)) {
            throw new ViewerReadOnlyException;
        }

        return $next($request);
    }
}
