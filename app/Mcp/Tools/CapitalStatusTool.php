<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\AsksQuestion;
use App\Services\AiConnector\FinanceQueries;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('capital_status')]
#[Title('자금 현황')]
#[Description('【ERP 에서 자금 손익을 볼 수 있는 사람 전용】 회사 자금 현황 — 통장 현금 · 재고 · 미수 · 미지급 · 가수금 · 총자산 · 부채 · 순자산 · 청산가치 · 투입 원금 대비 손익. 가장 최근에 통장 마감잔액을 입력한 날 기준입니다. 「자금 현황」·「순자산」·「지금 회사 돈 얼마야」 같은 질문에 쓰세요. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class CapitalStatusTool extends Tool
{
    use AsksQuestion;

    /** ERP 에서 그 화면을 볼 수 있는 사람에게만 도구 목록에 보인다(그 밖의 사람에게는 이런 도구가 있다는 것도 알리지 않는다). */
    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && app(FinanceQueries::class)->canSeeCapital($user);
    }

    public function handle(Request $request, FinanceQueries $queries): ResponseFactory
    {
        $data = $queries->capital($request->user());

        return Response::make(Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)))->withStructuredContent($data);
    }

    public function schema(JsonSchema $schema): array
    {
        return [] + $this->questionField($schema);
    }
}
