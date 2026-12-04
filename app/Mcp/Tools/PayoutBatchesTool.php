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

#[Name('payout_batches')]
#[Title('월정산 내역')]
#[Description('【ERP 에서 월정산 화면을 볼 수 있는 사람 전용】 월정산 · 퇴사 정산 · 내수직원 월정산의 배치 내역 — 귀속월 · 종류 · 상태 · 총 지급액 · 정산 건수 · 제출/결재/확정일. 회사 순이익과 사람별 지급액은 제공하지 않습니다. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class PayoutBatchesTool extends Tool
{
    use AsksQuestion;

    /** ERP 에서 그 화면을 볼 수 있는 사람에게만 도구 목록에 보인다(그 밖의 사람에게는 이런 도구가 있다는 것도 알리지 않는다). */
    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && app(FinanceQueries::class)->canSeePayouts($user);
    }

    public function handle(Request $request, FinanceQueries $queries): ResponseFactory
    {
        $data = $queries->payoutBatches($request->user(), (int) $request->get('limit', 12));

        return Response::make(Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)))->withStructuredContent($data);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['limit' => $schema->integer()->default(12)->description('최근 몇 건까지 볼지(1~36).')] + $this->questionField($schema);
    }
}
