<?php

namespace App\Http\Middleware;

use App\Services\AiConnector\CallLog;
use App\Support\AiConnector;
use App\Support\ViewerGuard;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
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

        // 🚦 무거운 도구(2026-12-05 부하 조사) — 한 번에 PHP 워커 1개를 몇 초 · 수십 MB 쓴다. 화면을 쓰는 직원이 밀리지 않게
        //    ①사람당 분당 HEAVY_PER_MINUTE 회 ②회사 전체 동시 HEAVY_CONCURRENT 개(NICE 조회와 같은 슬롯 락 — 다 차면 붙잡지 않고 바로 돌려보낸다).
        $slot = null;
        if ($isCall && in_array($tool, self::HEAVY_TOOLS, true)) {
            $rateKey = 'ai-heavy:'.$user->id;
            if (RateLimiter::tooManyAttempts($rateKey, self::HEAVY_PER_MINUTE)) {
                return $this->busy($request, $callId, '분석 · 정산 조회는 한 사람당 1분에 '.self::HEAVY_PER_MINUTE.'번까지입니다');
            }
            RateLimiter::hit($rateKey, 60);
            for ($i = 0; $i < self::HEAVY_CONCURRENT; $i++) {
                $candidate = Cache::lock('ai-heavy-slot-'.$i, self::HEAVY_SLOT_SECONDS);
                if ($candidate->get()) {
                    $slot = $candidate;
                    break;
                }
            }
            if ($slot === null) {
                return $this->busy($request, $callId, '지금 다른 분석 · 정산 조회가 '.self::HEAVY_CONCURRENT.'건 돌고 있습니다');
            }
        }

        // 🔒 이 요청이 끝날 때까지 DB 쓰기를 막는다(뷰어 가드 재사용) — 도구에 버그가 있어도 저장 · 삭제로 번지지 않는다.
        ViewerGuard::$forceReadOnly = true;
        try {
            $response = $next($request);
        } finally {
            ViewerGuard::$forceReadOnly = false;
            $slot?->release();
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

    /** 무거운 도구 — 차량 · 정산을 수백~수천 줄 읽어 계산한다(운영 실측 12-04: 분석표 6개월 2.3초 · 96MB). 새 도구가 이만큼 무거우면 여기 넣는다. */
    public const HEAVY_TOOLS = ['sales_payment_analysis', 'settlement_status', 'settlement_by_salesman', 'payout_composition'];

    public const HEAVY_PER_MINUTE = 6;

    public const HEAVY_CONCURRENT = 3;

    /** 슬롯 락 수명 — 요청 실행 한도(30초)보다 길게. 메모리 초과로 죽은 요청의 슬롯은 이 시간이 지나면 풀린다. */
    public const HEAVY_SLOT_SECONDS = 45;

    /** 제한에 걸린 호출 — 도구를 돌리지 않고 「잠시 뒤 다시」를 도구 답 모양으로 돌려준다(AI 가 사용자에게 그대로 전한다). 기록에는 오류로 남는다. */
    private function busy(Request $request, ?int $callId, string $why): JsonResponse
    {
        if ($callId !== null) {
            rescue(fn () => DB::table('ai_connector_calls')->where('id', $callId)->update(['status' => 'error', 'result_summary' => '호출 제한 — '.$why]), null, false);
        }
        $text = 'ERP 조회가 잠시 제한됐습니다('.$why.'). 같은 도구를 바로 다시 부르지 말고, 사용자에게 30초쯤 뒤 다시 물어 달라고 안내하세요.';

        return response()->json(['jsonrpc' => '2.0', 'id' => $request->input('id'), 'result' => ['content' => [['type' => 'text', 'text' => $text]], 'isError' => true]]);
    }
}
