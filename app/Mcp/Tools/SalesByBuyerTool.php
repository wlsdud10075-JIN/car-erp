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

#[Name('sales_by_buyer')]
#[Title('바이어별 판매 통계')]
#[Description('【업무관리자 이상】 한 해(또는 한 달)의 바이어별 판매 대수 · 판매금액(원) · 비중, 금액 큰 순. 「어느 바이어가 제일 많이 샀어」·「바이어별 매출 순위」 같은 질문에 쓰세요. 미수 순위는 receivables_summary 를 쓰세요. 답할 때 basis(무엇을 센 숫자인지)를 같이 알려 주세요. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class SalesByBuyerTool extends StatsTool
{
    protected function allowed(User $user, StatsQueries $queries): bool
    {
        return $queries->canSeeSalesBreakdown($user);
    }

    protected function data(Request $request, StatsQueries $queries): array
    {
        return $queries->salesByBuyer($request->user(), $this->intArg($request, 'year'), $this->intArg($request, 'month'), $this->intArg($request, 'limit') ?? 20);
    }

    protected function fields(JsonSchema $schema): array
    {
        return [
            'year' => $schema->integer()->description('볼 연도(예: 2026). 비우면 올해.'),
            'month' => $schema->integer()->description('볼 달(1~12). 비우면 그 해 전체.'),
            'limit' => $schema->integer()->description('몇 위까지 볼지(1~50). 비우면 20.'),
        ];
    }
}
