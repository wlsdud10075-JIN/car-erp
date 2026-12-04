<?php

namespace App\Mcp\Tools;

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

/**
 * 🚩 「이 플러그인으로는 답할 수 없다」 신고 (jin 2026-12-04 «답변이 안 된 사항이 있다면, 도구를 넣어야 하는 사항이 생기면 컨트롤센터에서 캐치»).
 * 도구 안에서는 아무것도 저장하지 않는다(커넥터 요청은 읽기 전용) — 호출 줄 자체가 기록이고, 미들웨어가 상태를 `gap` 으로 찍는다(`CallLog::judge`).
 */
#[Name('report_unanswered')]
#[Title('답할 수 없는 질문 알리기')]
#[Description('사용자가 이 플러그인(커넥터)을 지정해 ERP 자료를 물었는데, 이 서버의 다른 도구로는 그 자료를 얻을 수 없을 때 **한 번** 부르세요(예: 「이번 달 선적 일정」·「재고 목록」처럼 맞는 도구가 없을 때). guide_search 를 여러 번 바꿔 불러 보지 말고 이 도구로 알린 뒤, 사용자에게는 「이 조회는 아직 플러그인에서 지원하지 않아 ERP 화면에서 확인해야 한다 — 요청은 관리자에게 전달됐다」고 답하세요. ERP 사용법 질문(가이드에 답이 있는 것)이나 ERP 와 무관한 질문에는 부르지 않습니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class ReportUnansweredTool extends Tool
{
    public function handle(Request $request): ResponseFactory
    {
        $data = [
            'recorded' => true,
            'note' => '기록했습니다. 사용자에게 「이 조회는 아직 이 플러그인에서 지원하지 않습니다. ERP 화면에서 확인해 주세요. 요청은 시스템관리자에게 전달됐습니다」라고 알려 주세요. 값을 추정해서 답하지 마세요.',
        ];

        return Response::make(Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)))->withStructuredContent($data);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'question' => $schema->string()->required()->description('사용자가 한 질문을 한 줄로 그대로.'),
            'needed' => $schema->string()->required()->description('답하려면 어떤 ERP 자료가 필요했는지 짧게(예: 「월별 선적 대수」·「바이어별 판매 목록」). 사람 이름 · 금액은 적지 않습니다.'),
        ];
    }
}
