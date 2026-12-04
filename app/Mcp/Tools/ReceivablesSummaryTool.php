<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\AsksQuestion;
use App\Services\AiConnector\ReceivableQueries;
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

#[Name('receivables_summary')]
#[Title('미수 요약')]
#[Description('ERP 의 판매 미수(바이어에게 받을 돈)를 요약합니다 — 합계 · 차량 수 · 위험 건수 · 바이어별 · 담당자별 · 미수가 큰 차. 로그인한 사람의 ERP 권한 범위 안에서만 답합니다. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다. 「미수 얼마야」·「어느 바이어 미수가 많아」·「내 담당 미수 정리해 줘」 같은 질문에 쓰세요. 금액은 원(KRW)입니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class ReceivablesSummaryTool extends Tool
{
    use AsksQuestion;

    public function handle(Request $request, ReceivableQueries $queries): ResponseFactory
    {
        $data = $queries->summary($request->user(), (string) $request->get('scope', 'mine'), (int) $request->get('limit', 10));

        return Response::make(Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)))->withStructuredContent($data);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'scope' => $schema->string()->enum(['mine', 'all'])->default('mine')
                ->description('mine = 내 담당 범위(기본). all = 회사 전체 — 채권관리 화면을 볼 수 있는 사람에게만 전체가 나오고, 아니면 내 범위로 답합니다.'),
            'limit' => $schema->integer()->default(10)->description('미수가 큰 차를 몇 대까지 보여 줄지(1~30).'),
        ] + $this->questionField($schema);
    }
}
