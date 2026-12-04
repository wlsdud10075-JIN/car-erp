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

#[Name('stock_status')]
#[Title('재고 현황')]
#[Description('지금의 재고 대수와 매입가 합 — 재고 전체 · 일반재고(바이어도 판매가도 없는 차) · 선적 전 재고 · 지급대기, 일반재고 중 오래된 차 대수, 보관위치별, 일반재고 담당자별. 재고관리 화면과 같은 기준이고 내 담당 범위로 제한됩니다. 「재고 몇 대야」·「일반재고 금액」·「야드에 몇 대 있어」 같은 질문에 쓰세요. 답할 때 basis(무엇을 센 숫자인지)를 같이 알려 주세요. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class StockStatusTool extends StatsTool
{
    protected function allowed(User $user, StatsQueries $queries): bool
    {
        return $queries->canSeeStock($user);
    }

    protected function data(Request $request, StatsQueries $queries): array
    {
        return $queries->stock($request->user());
    }
}
