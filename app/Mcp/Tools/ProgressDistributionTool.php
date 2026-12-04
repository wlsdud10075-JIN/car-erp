<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\StatsTool;
use App\Models\User;
use App\Services\AiConnector\StatsQueries;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('progress_distribution')]
#[Title('진행 단계 분포')]
#[Description('지금 차량이 진행 단계 10개(매입중 → 거래완료) 각각에 몇 대 있는지와 오래 멈춘 차 줄 수. 업무 대시보드 맨 아래 「진행 단계」 줄과 같은 숫자이고 내 담당 범위로 제한됩니다. 「진행중인 차 몇 대야」·「선적완료 단계 몇 대」·「단계별 현황」 같은 질문에 쓰세요. 답할 때 basis(무엇을 센 숫자인지)를 같이 알려 주세요. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class ProgressDistributionTool extends StatsTool
{
    protected function allowed(User $user, StatsQueries $queries): bool
    {
        return $queries->canSeeStock($user);
    }

    protected function data(Request $request, StatsQueries $queries): array
    {
        return $queries->progress($request->user());
    }
}
