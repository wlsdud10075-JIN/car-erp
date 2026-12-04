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

#[Name('sales_by_destination')]
#[Title('국가 · 도착항별 판매 통계')]
#[Description('【업무관리자 이상】 한 해(또는 한 달)의 국가별(판매 바이어의 국가) · 도착항별 판매 대수 · 판매금액(원) · 비중. 「어느 나라로 제일 많이 나갔어」·「국가별 수출 대수」·「도착항별 판매」 같은 질문에 쓰세요. 답할 때 basis(무엇을 센 숫자인지)를 같이 알려 주세요. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class SalesByDestinationTool extends StatsTool
{
    protected function allowed(User $user, StatsQueries $queries): bool
    {
        return $queries->canSeeSalesBreakdown($user);
    }

    protected function data(Request $request, StatsQueries $queries): array
    {
        return $queries->salesByDestination($request->user(), $this->intArg($request, 'year'), $this->intArg($request, 'month'));
    }

    protected function fields(JsonSchema $schema): array
    {
        return [
            'year' => $schema->integer()->description('볼 연도(예: 2026). 비우면 올해.'),
            'month' => $schema->integer()->description('볼 달(1~12). 비우면 그 해 전체.'),
        ];
    }
}
