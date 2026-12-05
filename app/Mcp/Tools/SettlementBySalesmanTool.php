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

#[Name('settlement_by_salesman')]
#[Title('담당자별 정산(월별)')]
#[Description('【ERP 「정산 처리」 화면을 볼 수 있는 사람 전용】 최근 여러 회차(귀속월)의 담당자별 정산 건수 · 실지급액 합을 달 × 담당자 표로. 「담당자별 정산 금액」·「○○ 최근 3개월 정산 추이」·「이번 달 정산 받는 사람 몇 명이야」·「지난달 대비 누가 늘고 줄었어」 같은 질문에 쓰세요. 한 사람만 보려면 name 에 이름을 넣습니다. 급여 · 월정산 조정 · 마진은 없습니다(급여 포함 회사 합계는 payout_composition). 답할 때 basis(무엇을 센 숫자인지)를 같이 알려 주세요. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class SettlementBySalesmanTool extends StatsTool
{
    protected function allowed(User $user, StatsQueries $queries): bool
    {
        return $queries->canSeeSettlements($user);
    }

    protected function data(Request $request, StatsQueries $queries): array
    {
        return $queries->settlementsBySalesman($request->user(), $this->intArg($request, 'months') ?? 3, is_string($request->get('name')) ? $request->get('name') : null);
    }

    protected function fields(JsonSchema $schema): array
    {
        return [
            'months' => $schema->integer()->description('최근 몇 회차를 볼지(1~6). 비우면 3. 가장 최근 = 지금 진행 중인 회차.'),
            'name' => $schema->string()->description('담당자 이름의 일부(한 사람의 추이를 볼 때). 비우면 전원.'),
        ];
    }
}
