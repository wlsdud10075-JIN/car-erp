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

#[Name('sales_weekly')]
#[Title('주간 실적')]
#[Description('【ERP 관리자 대시보드를 볼 수 있는 사람 전용】 한 주(월~일)의 판매 대수 · 판매금액과 담당자별 실적, 그리고 지금의 선적 전 · 선적 후 미수. 금요일에 나가는 「주간현황」 알림톡과 같은 숫자입니다. 「이번 주 실적」·「지난주 몇 대 팔았어」·「주간현황 알림톡 기준이 뭐야」 같은 질문에 쓰세요. 한 해 · 월별은 sales_monthly 를 쓰세요. 답할 때 basis(무엇을 센 숫자인지)를 같이 알려 주세요. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class SalesWeeklyTool extends StatsTool
{
    protected function allowed(User $user, StatsQueries $queries): bool
    {
        return $queries->canSeeWeekly($user);
    }

    protected function data(Request $request, StatsQueries $queries): array
    {
        return $queries->weekly($request->user(), $this->intArg($request, 'weeks_ago') ?? 0);
    }

    protected function fields(JsonSchema $schema): array
    {
        return [
            'weeks_ago' => $schema->integer()->description('몇 주 전인지(0 = 이번 주, 1 = 지난주 … 최대 12). 비우면 이번 주.'),
        ];
    }
}
