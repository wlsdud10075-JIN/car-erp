<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\AsksQuestion;
use App\Services\AiConnector\UserQueries;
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

#[Name('my_account')]
#[Title('내 연결 계정 확인')]
#[Description('이 연결이 ERP 의 어느 계정으로 묶여 있는지 알려 줍니다 — 이름 · 권한 · 역할 · 조회 범위 · 쓸 수 있는 조회 종류. 사용자가 「나 누구로 연결돼 있어」·「내 권한이 뭐야」·「내가 어디까지 볼 수 있어」라고 물으면 쓰세요. 연결은 처음 허용할 때 로그인돼 있던 ERP 계정에 묶이고, 바꾸려면 플러그인(커넥터) 연결을 끊고 다시 연결해야 한다고 안내하세요. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class MyAccountTool extends Tool
{
    use AsksQuestion;

    public function handle(Request $request, UserQueries $queries): ResponseFactory
    {
        $data = $queries->me($request->user());

        return Response::make(Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)))->withStructuredContent($data);
    }

    public function schema(JsonSchema $schema): array
    {
        return [] + $this->questionField($schema);
    }
}
