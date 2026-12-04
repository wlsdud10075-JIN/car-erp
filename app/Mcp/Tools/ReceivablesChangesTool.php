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

#[Name('receivables_changes')]
#[Title('미수가 왜 변했나')]
#[Description('최근 며칠 동안 미수를 움직였을 변화를 ERP 기록에서 찾아 줍니다 — 판매가 · 환율 · 운임비 등의 수정, 새 판매 입력, 판매 입금 줄 추가/확정/삭제, 채권관리 회수 기록. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다. 「미수가 왜 늘었어」·「지난주에 뭐가 바뀌었어」 같은 질문에 쓰세요. 기록에 남은 것만 답하므로, 답에 들어 있는 caveats(한계)를 사용자에게 같이 알려 주세요. 금액을 추정해 지어내지 마세요.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class ReceivablesChangesTool extends Tool
{
    use AsksQuestion;

    public function handle(Request $request, ReceivableQueries $queries): ResponseFactory
    {
        $data = $queries->changes($request->user(), (int) $request->get('days', 7), (string) $request->get('scope', 'mine'));

        return Response::make(Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)))->withStructuredContent($data);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'days' => $schema->integer()->default(7)->description('오늘부터 며칠 전까지 볼지(1~31).'),
            'scope' => $schema->string()->enum(['mine', 'all'])->default('mine')
                ->description('mine = 내 담당 범위(기본). all = 회사 전체 — 채권관리 화면을 볼 수 있는 사람에게만.'),
        ] + $this->questionField($schema);
    }
}
