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

#[Name('users_list')]
#[Title('사용자 목록')]
#[Description('ERP 사용자(직원 계정) 목록 — 이름 · 권한 · 역할 · 결재 직급 · 뷰어 여부 · 담당 관리 · 퇴사 여부 · 마지막 로그인. ERP 의 사용자 관리 화면을 볼 수 있는 사람(관리 이상)에게만 답하고, 관리는 본인 팀만 봅니다. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다. 이메일 · 전화번호는 제공하지 않습니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class UsersListTool extends Tool
{
    use AsksQuestion;

    public function handle(Request $request, UserQueries $queries): ResponseFactory
    {
        $data = $queries->list($request->user());

        return Response::make(Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)))->withStructuredContent($data);
    }

    public function schema(JsonSchema $schema): array
    {
        return [] + $this->questionField($schema);
    }
}
