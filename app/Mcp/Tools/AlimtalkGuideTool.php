<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\AsksQuestion;
use App\Services\AiConnector\AlimtalkQueries;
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

#[Name('alimtalk_guide')]
#[Title('알림톡 구성 안내')]
#[Description('【최고관리자 · 시스템관리자 전용】 ERP 가 보내는 알림톡(카카오톡)마다 언제 나가는지 · 누가 받는지 · 지금 켜져 있는지 · 주기 · 문구 · 알림에 찍히는 숫자의 기준(판매일 기준인지 완납 기준인지 등). 「주간현황 알림톡 실적 기준이 뭐야」·「채권현황은 누가 받아」·「월결산 알림톡 회사이익은 어떻게 계산돼」·「알림톡 뭐뭐 나가」 같은 질문에 쓰세요 — guide_search 보다 이 도구가 먼저입니다. 실제 발송 내역은 없습니다. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class AlimtalkGuideTool extends Tool
{
    use AsksQuestion;

    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && app(AlimtalkQueries::class)->canSee($user);
    }

    public function handle(Request $request, AlimtalkQueries $queries): ResponseFactory
    {
        $name = $request->get('name');
        $data = $queries->guide($request->user(), is_string($name) ? $name : null);

        return Response::make(Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)))->withStructuredContent($data);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['name' => $schema->string()->description('알림 이름의 일부(예: 주간, 채권, 월결산, 말소). 비우면 전체 목록.')] + $this->questionField($schema);
    }
}
