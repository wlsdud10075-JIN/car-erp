<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\AsksQuestion;
use App\Services\AiConnector\SalesQueries;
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

#[Name('sales_monthly')]
#[Title('월별 판매 통계')]
#[Description('【ERP 관리자 대시보드를 볼 수 있는 사람 전용】 한 해의 월별 판매 대수 · 판매금액(원) · 매입 대수 · B/L 발행 대수와 전년 같은 달, 담당자별 판매 상위 10명. 관리자 대시보드의 「월별 추이」·「담당자별 판매 성과」와 같은 숫자입니다. 「월별 매출」·「판매 통계」·「이번 달 몇 대 팔았어」·「작년 대비」 같은 질문에 쓰세요. 답할 때 basis(무엇을 센 숫자인지)를 같이 알려 주세요. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class SalesMonthlyTool extends Tool
{
    use AsksQuestion;

    /** ERP 에서 그 화면을 볼 수 있는 사람에게만 도구 목록에 보인다. */
    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && app(SalesQueries::class)->canSee($user);
    }

    public function handle(Request $request, SalesQueries $queries): ResponseFactory
    {
        $year = $request->get('year');
        $data = $queries->monthly($request->user(), is_numeric($year) ? (int) $year : null);

        return Response::make(Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)))->withStructuredContent($data);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['year' => $schema->integer()->description('볼 연도(예: 2026). 비우면 올해.')] + $this->questionField($schema);
    }
}
