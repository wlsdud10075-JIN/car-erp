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

#[Name('domestic_payout_composition')]
#[Title('내수직원 월정산 구성(월별 비교)')]
#[Description('【내수직원 월정산을 볼 사람으로 지정된 사람 · 최고관리자 이상 전용】 최근 여러 달의 내수직원 월정산을 나란히: 결재 상태 · 지급 총액 · 인원수 · 평가수수료 표의 합계 항목 · 총 회사수익. 「내수직원 월정산 지난달과 비교」·「내수직원 몇 명이야」·「내수 회사수익 추이」 같은 질문에 쓰세요. 사내직원 월정산과 인원 · 금액을 비교하려면 payout_composition 과 같이 부릅니다. 사람별 금액은 없습니다. 답할 때 basis 를 같이 알려 주세요. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class DomesticPayoutCompositionTool extends Tool
{
    use AsksQuestion;

    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && app(FinanceQueries::class)->canSeeDomesticComposition($user);
    }

    public function handle(Request $request, FinanceQueries $queries): ResponseFactory
    {
        $months = $request->get('months');
        $data = $queries->domesticComposition($request->user(), is_numeric($months) ? (int) $months : 3);

        return Response::make(Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)))->withStructuredContent($data);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['months' => $schema->integer()->description('최근 몇 달을 볼지(1~12). 비우면 3.')] + $this->questionField($schema);
    }
}
