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

#[Name('shipping_schedule')]
#[Title('선적 일정')]
#[Description('【수출통관 · 관리 이상】 이번 주부터 몇 주 동안의 날짜별 선적 대수(선박별) · ETA(도착 예정) 대수, 서류 단계별 대기 대수(말소 · 수출신고서 · 반입지 · B/L), 선적요청 진행 건수. 업무 대시보드 수출통관 뷰와 같은 숫자이고 내 담당 범위로 제한됩니다. 「이번 주 선적 몇 대」·「다음 주 도착 예정」·「선적요청 몇 건 밀렸어」 같은 질문에 쓰세요. 답할 때 basis(무엇을 센 숫자인지)를 같이 알려 주세요. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class ShippingScheduleTool extends StatsTool
{
    protected function allowed(User $user, StatsQueries $queries): bool
    {
        return $queries->canSeeShipping($user);
    }

    protected function data(Request $request, StatsQueries $queries): array
    {
        return $queries->shipping($request->user(), $this->intArg($request, 'weeks') ?? 2);
    }

    protected function fields(JsonSchema $schema): array
    {
        return [
            'weeks' => $schema->integer()->description('이번 주부터 몇 주를 볼지(1~4). 비우면 2주(이번 주 · 다음 주).'),
        ];
    }
}
