<?php

namespace App\Mcp\Tools\Concerns;

use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * 🙋 모든 도구의 선택 인자 `question` — AI 가 사용자의 원래 질문을 같이 넘기게 한다 (jin 2026-12-04 «어떤 걸 요청했는지 볼 수 있게»).
 * ERP 는 도구 호출만 보이고 사용자가 무엇을 물었는지는 모른다 — 이 칸이 「AI 조회 로그」의 「질문」이다.
 * 도구의 답에는 쓰지 않는다(기록만 — `AiConnectorRequest` 가 떼어 `ai_connector_calls.question` 에 적는다).
 */
trait AsksQuestion
{
    protected function questionField(JsonSchema $schema): array
    {
        return ['question' => $schema->string()->description('사용자가 방금 한 질문을 한 줄로 그대로 적습니다(조회 기록용 — 답에는 영향이 없습니다). 도구를 부를 때마다 넣어 주세요.')];
    }
}
