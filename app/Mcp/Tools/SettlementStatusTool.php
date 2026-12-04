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

#[Name('settlement_status')]
#[Title('정산 현황')]
#[Description('【ERP 「정산 처리」 화면을 볼 수 있는 사람 전용】 정산 한 회차(귀속월)의 건수와 실지급액 합을 상태별(확정 전 · 확정 · 지급 완료)로, 그 회차의 월정산 진행 상태(제출 전 · 결재 중 · 승인 완료)와 지금 쌓여 있는 정산 대기 건수. 정산은 귀속월의 다음 달 10일 무렵 지급됩니다. 「이번 정산 총액」·「지금 진행 중인 정산」·「정산 얼마나 남았어」 = which 를 비우거나 current, 「지난 정산」·「지난달에 지급된 정산」 = which 에 previous, 특정 달을 말하면 month 에 그 귀속월을 넣으세요(「11월 10일에 지급된 정산」은 귀속월 10월). 월정산으로 제출 · 승인된 총액은 payout_batches 를 쓰세요. 사람별 지급액은 없습니다. 답할 때 basis(무엇을 센 숫자인지)를 같이 알려 주세요. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class SettlementStatusTool extends StatsTool
{
    protected function allowed(User $user, StatsQueries $queries): bool
    {
        return $queries->canSeeSettlements($user);
    }

    protected function data(Request $request, StatsQueries $queries): array
    {
        return $queries->settlements($request->user(), is_string($request->get('month')) ? $request->get('month') : null, is_string($request->get('which')) ? $request->get('which') : null);
    }

    protected function fields(JsonSchema $schema): array
    {
        return [
            'which' => $schema->string()->enum(['current', 'previous'])->description('어느 회차인지. current = 지금 진행 중인 회차(기본), previous = 직전에 지급이 끝난 회차. month 를 넣으면 무시됩니다.'),
            'month' => $schema->string()->description('귀속월 YYYY-MM 을 직접 지정할 때만(예: 2026-10 = 11월 10일 지급분). 비우면 which 로 고릅니다.'),
        ];
    }
}
