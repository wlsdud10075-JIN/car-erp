<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\AsksQuestion;
use App\Services\AiConnector\GuideQueries;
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

#[Name('guide_search')]
#[Title('업무 가이드 찾기')]
#[Description('ERP 사용법 · 메뉴 · 용어 · 절차 · 오류 대처를 사내 가이드에서 찾아 줍니다. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서 「이게 뭐야」·「어떻게 해」·「어디서 해」·「왜 안 돼」처럼 ERP 의 기능이나 화면을 물으면 **먼저 이 도구로 찾은 뒤** 그 글에 적힌 대로만 설명하세요. 일반 상식으로 짐작해 답하지 마세요. 지정하지 않은 메시지에서는 부르지 않습니다. 찾을 말은 한국어 핵심 단어로 넣습니다(예: 「선적요청」·「채권관리 미수」·「정산 예외」). 로그인한 사람의 등급에 맞는 자료만 나옵니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class GuideSearchTool extends Tool
{
    use AsksQuestion;

    public function handle(Request $request, GuideQueries $queries): ResponseFactory
    {
        $data = $queries->search($request->user(), (string) $request->get('query', ''), (int) $request->get('limit', 4));

        return Response::make(Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)))->withStructuredContent($data);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->required()->description('찾을 말 — 한국어 핵심 단어 1~4개. 비우면 볼 수 있는 자료 제목 목록을 줍니다.'),
            'limit' => $schema->integer()->default(4)->description('자료를 몇 건까지 받을지(1~8).'),
        ] + $this->questionField($schema);
    }
}
