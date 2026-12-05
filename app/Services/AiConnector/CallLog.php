<?php

namespace App\Services\AiConnector;

use App\Models\AiConnectorCall;
use App\Support\AiConnector;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * 🤖 AI 조회 기록의 판정 · 「답 못 한 질문」 묶음 — 단일 출처 (jin 2026-12-04 «답변이 잘 되었는지 볼 수 있게 … 도구를 넣어야 하는 사항이 생기면 컨트롤센터에서 캐치»).
 *
 * ⚠️ ERP 는 AI 가 사용자에게 쓴 답 글을 볼 수 없다. 여기서 「답이 됐나」는 **ERP 가 돌려준 결과**로 본다:
 *   ok(자료를 돌려줌 — 🔎 「AI 가 답했다」가 아니다. 받은 자료로 답을 못 한 경우도 ok 다. 화면 라벨도 「자료 돌려줌」, jin 2026-12-04 실례) · empty(0건) · denied(권한 없음) · error(오류 · 잘못된 인자) · gap(AI 가 「이 플러그인으로는 답할 수 없다」고 신고 — `report_unanswered`).
 * 「답 못 한 질문」 = ①gap 신고 ②같은 사람이 짧은 시간에 가이드 찾기만 연달아 부른 묶음(답을 못 찾아 헤맨 모양 — 12-04 실례: 월별 매출을 물었는데 도구가 없어 7번 연속).
 * 🚫 결과 데이터(금액 · 이름)는 기록에 남기지 않는다 — 요약은 도구별로 정한 것만(가이드 = 찾은 제목, 그 밖 = 건수, 거절 = 우리가 쓴 사유 문구).
 */
class CallLog
{
    /** 도구 이름 → 화면에 보일 이름 */
    public const TOOL_LABELS = [
        'my_account' => '내 연결 계정', 'guide_search' => '가이드 찾기', 'receivables_summary' => '미수 요약', 'receivables_changes' => '미수 변동',
        'vehicle_lookup' => '차량 조회', 'users_list' => '사용자 목록', 'capital_status' => '자금 현황', 'payout_batches' => '월정산 내역',
        'sales_monthly' => '월별 판매 통계', 'report_unanswered' => '답 못 함 신고',
        'settlement_status' => '정산 현황', 'sales_weekly' => '주간 실적', 'shipping_schedule' => '선적 일정', 'stock_status' => '재고 현황',
        'progress_distribution' => '진행 단계 분포', 'sales_by_buyer' => '바이어별 판매', 'purchase_monthly' => '월별 매입 통계', 'sales_by_destination' => '국가 · 도착항별 판매',
        'alimtalk_guide' => '알림톡 구성 안내', 'payout_composition' => '월정산 송금 구성', 'settlement_by_salesman' => '담당자별 정산',
        'sales_payment_analysis' => '판매 · 입금 분석표', 'domestic_payout_composition' => '내수직원 월정산 구성', 'history_trend' => '과거 시점 값 · 추이',
    ];

    public const STATUS_LABELS = ['ok' => '자료 돌려줌', 'empty' => '빈 결과', 'denied' => '권한 없음', 'error' => '오류', 'gap' => '답 못 함'];

    /** 도구별 「건수」가 들어 있는 키 — 값이 배열이면 개수, 숫자면 그 값. 표에 없는 도구는 건수를 세지 않는다. */
    public const COUNT_KEYS = [
        'guide_search' => 'results', 'vehicle_lookup' => 'vehicles', 'users_list' => 'users', 'payout_batches' => 'batches',
        'receivables_changes' => 'event_count', 'receivables_summary' => 'vehicle_count',
    ];

    /** 가이드 찾기 연타 — 같은 사람이 **같은 질문으로** 이 간격(초) 안에 이어 부른 것을 한 묶음으로, 이 횟수 이상이면 「헤맨 것」 */
    public const THRASH_GAP_SECONDS = 180;

    public const THRASH_MIN_CALLS = 3;

    /** 답 못 한 질문을 며칠 전 것까지 보나 */
    public const OPEN_DAYS = 30;

    /**
     * 도구 호출 한 건의 결과 판정. `$rpc` = 커넥터가 돌려준 JSON-RPC 응답(해석 못 했으면 null).
     *
     * @return array{status:string, result_count:?int, result_summary:?string}
     */
    public static function judge(string $tool, ?array $rpc): array
    {
        $cut = fn (?string $s) => $s === null || $s === '' ? null : mb_substr($s, 0, 250);
        if ($rpc === null) {
            return ['status' => 'error', 'result_count' => null, 'result_summary' => '응답을 해석하지 못함'];
        }
        if (is_array($rpc['error'] ?? null)) {
            return ['status' => 'error', 'result_count' => null, 'result_summary' => $cut((string) ($rpc['error']['message'] ?? '오류'))];
        }
        $result = (array) ($rpc['result'] ?? []);
        if (! empty($result['isError'])) {
            return ['status' => 'error', 'result_count' => null, 'result_summary' => '도구 실행 오류'];
        }
        if ($tool === 'report_unanswered') {
            return ['status' => 'gap', 'result_count' => null, 'result_summary' => null];
        }
        $sc = (array) ($result['structuredContent'] ?? []);
        if (isset($sc['error'])) {   // 우리 조회 서비스가 쓴 고정 문구 — 「권한」이 들어 있으면 거절, 아니면 잘못된 인자
            return ['status' => str_contains((string) $sc['error'], '권한') ? 'denied' : 'error', 'result_count' => null, 'result_summary' => $cut((string) $sc['error'])];
        }
        $count = null;
        if (isset(self::COUNT_KEYS[$tool]) && array_key_exists(self::COUNT_KEYS[$tool], $sc)) {
            $v = $sc[self::COUNT_KEYS[$tool]];
            $count = is_array($v) ? count($v) : (is_numeric($v) ? (int) $v : null);
        }
        // 「자료가 없다」는 안내만 돌려준 경우(예: 통장 마감잔액 미입력)
        $onlyNote = $count === null && array_keys($sc) === ['note'];
        $summary = match (true) {
            $tool === 'guide_search' && $count > 0 => '찾은 자료: '.implode(' · ', array_map(fn ($r) => (string) ($r['title'] ?? ''), (array) $sc['results'])),
            $tool === 'guide_search' => '맞는 자료 없음',
            $onlyNote => (string) $sc['note'],
            $count !== null => $count.'건',
            default => null,
        };

        return ['status' => $count === 0 || $onlyNote ? 'empty' : 'ok', 'result_count' => $count, 'result_summary' => $cut($summary)];
    }

    /** 기록 표에 결과 칸이 있고 커넥터가 켜져 있나 — 꺼진 회사 · 옛 서버에서는 아무것도 세지 않는다. */
    public static function available(): bool
    {
        return AiConnector::enabled() && Schema::hasColumn('ai_connector_calls', 'status');
    }

    /**
     * 가이드 찾기 연타 묶음(아직 처리 안 한 것).
     *
     * @return list<array{type:string, user_id:int, at:string, ids:list<int>, question:?string, detail:string}>
     */
    public static function thrashClusters(?Carbon $since = null): array
    {
        $rows = AiConnectorCall::query()->where('method', 'tools/call')->where('tool', 'guide_search')->whereNull('handled_at')
            ->where('created_at', '>=', $since ?? now()->subDays(self::OPEN_DAYS))
            ->orderBy('user_id')->orderBy('created_at')->orderBy('id')->get(['id', 'user_id', 'created_at', 'question', 'arguments']);

        $clusters = [];
        $cur = [];
        $flush = function () use (&$cur, &$clusters) {
            if (count($cur) >= self::THRASH_MIN_CALLS) {
                $queries = array_values(array_filter(array_map(fn ($r) => (string) (json_decode((string) $r->arguments, true)['query'] ?? ''), $cur)));
                $clusters[] = [
                    'type' => 'thrash', 'user_id' => (int) $cur[0]->user_id, 'at' => $cur[0]->created_at->toDateTimeString(),
                    'ids' => array_map(fn ($r) => (int) $r->id, $cur),
                    'question' => collect($cur)->pluck('question')->filter()->first(),
                    'detail' => '가이드 찾기 '.count($cur).'번 연속 — '.implode(' → ', array_map(fn ($q) => '「'.$q.'」', $queries)),
                ];
            }
            $cur = [];
        };
        foreach ($rows as $r) {
            $last = end($cur);
            // 질문이 달라지면 다른 묶음이다 — 가이드 질문을 연달아 여러 개 하는 정상 사용을 「헤맨 것」으로 잡지 않는다(질문이 빈 옛 기록끼리는 이어 본다).
            if ($last !== false && ((int) $last->user_id !== (int) $r->user_id || (string) $last->question !== (string) $r->question
                || $last->created_at->diffInSeconds($r->created_at, true) > self::THRASH_GAP_SECONDS)) {
                $flush();
            }
            $cur[] = $r;
        }
        $flush();

        return $clusters;
    }

    /**
     * 답 못 한 질문(아직 처리 안 한 것) — 신고(gap) + 가이드 연타 묶음, 최근 것부터. = 다음에 만들 도구 후보.
     *
     * @return list<array{type:string, user_id:int, at:string, ids:list<int>, question:?string, detail:string}>
     */
    public static function unanswered(): array
    {
        $since = now()->subDays(self::OPEN_DAYS);
        $gaps = AiConnectorCall::query()->where('status', 'gap')->whereNull('handled_at')->where('created_at', '>=', $since)->orderByDesc('id')->limit(200)->get()
            ->map(fn (AiConnectorCall $c) => [
                'type' => 'gap', 'user_id' => (int) $c->user_id, 'at' => $c->created_at->toDateTimeString(), 'ids' => [(int) $c->id], 'question' => $c->question,
                'detail' => 'AI 가 신고 — 필요한 자료: '.((string) (json_decode((string) $c->arguments, true)['needed'] ?? '') ?: '(적지 않음)'),
            ])->all();
        $all = array_merge($gaps, self::thrashClusters($since));
        usort($all, fn ($a, $b) => strcmp($b['at'], $a['at']));

        return $all;
    }

    /** 처리함 — 그 줄들을 「답 못 한 질문」에서 뺀다(관제센터 경고도 같이 빠진다). */
    public static function markHandled(array $ids, int $byUserId): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        return $ids === [] ? 0 : AiConnectorCall::query()->whereIn('id', $ids)->whereNull('handled_at')->update(['handled_at' => now(), 'handled_by' => $byUserId]);
    }

    /**
     * 관제 요약용 숫자 — 🚫 질문 글 · 사람 이름은 싣지 않는다(다른 서버로 나가는 응답이다). 건수만.
     *
     * @return array{today:int, users_7d:int, open_gap:int, open_thrash:int, days:list<array{date:string, count:int}>}|null
     */
    public static function opsNumbers(int $days = 7): ?array
    {
        if (! self::available()) {
            return null;
        }
        $from = now()->subDays($days - 1)->startOfDay();
        $calls = AiConnectorCall::query()->where('method', 'tools/call')->where('created_at', '>=', $from);
        $byDay = (clone $calls)->selectRaw('date(created_at) d, count(*) c')->groupBy('d')->pluck('c', 'd');
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $d = $from->copy()->addDays($i)->toDateString();
            $out[] = ['date' => $d, 'count' => (int) ($byDay[$d] ?? 0)];
        }
        $open = self::unanswered();

        return [
            'today' => (int) end($out)['count'],
            'users_7d' => (int) (clone $calls)->distinct()->count('user_id'),
            'open_gap' => count(array_filter($open, fn ($o) => $o['type'] === 'gap')),
            'open_thrash' => count(array_filter($open, fn ($o) => $o['type'] === 'thrash')),
            'days' => $out,
        ];
    }
}
