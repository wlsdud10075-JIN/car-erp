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

#[Name('payout_composition')]
#[Title('월정산 송금 구성(월별 비교)')]
#[Description('【ERP 「월정산」 화면을 볼 수 있는 사람 전용】 최근 여러 회차(귀속월)의 월정산을 항목별로 나란히: 정산 건수 · 정산 실지급 · 조정(이월 · 수기 · 인센티브 등) · 헤이맨 정산금, 그리고 급여 칸을 볼 수 있는 사람에게는 급여 합계 · 급여 포함 송금 총액까지. 「직원 월급 · 조정 다 포함한 월정산 금액」·「지난달과 이번 달 월정산 비교」·「정산 건수는 줄었는데 송금액은 왜 비슷해」·「최근 6개월 월정산 추이」 같은 질문에 쓰세요. 증감 · 증감률은 돌려받은 달별 값으로 직접 계산해 표로 보여 주세요. 사람별 금액은 없습니다. 답할 때 basis(무엇을 센 숫자인지)와 status(고정값인지 진행 중인 값인지)를 같이 알려 주세요. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class PayoutCompositionTool extends Tool
{
    use AsksQuestion;

    public function shouldRegister(Request $request): bool
    {
        return (bool) $request->user()?->canSeeStaffPayout();
    }

    public function handle(Request $request, FinanceQueries $queries): ResponseFactory
    {
        $months = $request->get('months');
        $data = $queries->payoutComposition($request->user(), is_numeric($months) ? (int) $months : 2);

        return Response::make(Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)))->withStructuredContent($data);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['months' => $schema->integer()->description('최근 몇 회차를 볼지(1~6). 비우면 2(가장 최근 회차와 그 앞 회차). 6개월 추이는 6.')] + $this->questionField($schema);
    }
}
