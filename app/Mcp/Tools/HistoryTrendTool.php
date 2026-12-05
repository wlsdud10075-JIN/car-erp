<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\StatsTool;
use App\Models\User;
use App\Services\AiConnector\StatsQueries;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('history_trend')]
#[Title('과거 시점 값 · 추이(재고 · 미수 · 진행 단계)')]
#[Description('【회사 전체 범위를 보는 계정 전용 — 미수 · 미지급은 채권관리를 보는 사람만】 지난 날짜의 재고(대수 · 금액 · 3개월 넘은 대수) · 미수와 매입 미지급 · 진행 단계별 대수를 날짜별로. 매일 새벽 적어 둔 기록이라 기록을 시작한 날 이후만 있습니다. 「9월 말에 재고가 몇 대였어」·「한 달 전 미수 총액」·「지난달 이맘때 선적중 몇 대」·「재고 추이」 같은 질문에 쓰세요. 지금 값은 stock_status · receivables_summary · progress_distribution 을 쓰세요. 사용자가 기간을 말하지 않았으면 months 를 비워 두고(기본 3개월) 그 사실을 답에 밝히세요. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class HistoryTrendTool extends StatsTool
{
    protected function allowed(User $user, StatsQueries $queries): bool
    {
        return $queries->canSeeHistory($user);
    }

    protected function data(Request $request, StatsQueries $queries): array
    {
        return $queries->history($request->user(), is_string($request->get('topic')) ? $request->get('topic') : null, $this->intArg($request, 'months'));
    }

    protected function fields(JsonSchema $schema): array
    {
        return [
            'topic' => $schema->string()->enum(['stock', 'receivable', 'progress'])->description('무엇의 추이인지 — stock 재고(기본) · receivable 미수와 매입 미지급 · progress 진행 단계별 대수.'),
            'months' => $schema->integer()->description('최근 몇 개월(1~12). 사용자가 기간을 말하지 않았으면 비워 두세요(기본 3).'),
        ];
    }
}
