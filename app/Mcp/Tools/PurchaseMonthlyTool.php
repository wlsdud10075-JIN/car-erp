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

#[Name('purchase_monthly')]
#[Title('월별 매입 통계')]
#[Description('【업무관리자 이상】 한 해의 월별 매입 대수 · 매입금액(원)과 지금의 매입 미지급(건수 · 금액 · 이번 주 지급 예정). 「이번 달 몇 대 샀어」·「월별 매입 금액」·「매입 미지급 얼마야」 같은 질문에 쓰세요. 답할 때 basis(무엇을 센 숫자인지)를 같이 알려 주세요. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class PurchaseMonthlyTool extends StatsTool
{
    protected function allowed(User $user, StatsQueries $queries): bool
    {
        return $queries->canSeeSalesBreakdown($user);
    }

    protected function data(Request $request, StatsQueries $queries): array
    {
        return $queries->purchaseMonthly($request->user(), $this->intArg($request, 'year'));
    }

    protected function fields(JsonSchema $schema): array
    {
        return [
            'year' => $schema->integer()->description('볼 연도(예: 2026). 비우면 올해.'),
        ];
    }
}
