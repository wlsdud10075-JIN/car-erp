<?php

return [
    /*
     * 🤖 AI 커넥터 — OAuth 로그인 뒤 되돌아갈 수 있는 주소(클라이언트 등록 때 검사).
     * 허용한 AI 앱의 주소만 적는다. 🚫 '*' 로 열지 않는다(아무 사이트나 로그인 창구를 쓸 수 있게 된다).
     */
    'redirect_domains' => array_values(array_filter(array_map('trim', explode(',', (string) env('MCP_REDIRECT_DOMAINS', 'https://chatgpt.com,https://claude.ai,https://claude.com'))))),

    'custom_schemes' => [],

    /*
     * 「가이드 찾기」 도구가 읽는 기능 카드(JSON).
     * 원본은 `scripts/notion-cards/cards.json`(사내 챗봇 · Notion 에 올리는 것)인데 `scripts/notion-*` 는 운영에 올라가지 않는다 →
     * 운영이 읽을 **사본**을 `resources/ai-connector/guide-cards.json` 에 둔다(jin 2026-12-04 «응 두자»).
     * 원본을 고치면 사본도 같이 고친다 — 어긋나면 `AiConnectorTest::test_guide_cards_copy_matches_the_source` 가 빨개진다.
     */
    'guide_cards_path' => env('MCP_GUIDE_CARDS_PATH', resource_path('ai-connector/guide-cards.json')),

    /*
     * (개발 PC 전용) 임시 터널 뒤에서 시험할 때, 터널이 붙여 주는 주소 정보(https · 원래 주소)를 믿을 접속 원점.
     * 운영은 비워 둔다 — 비어 있으면 아무것도 바뀌지 않는다. 예: MCP_TRUSTED_PROXIES=127.0.0.1
     */
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('MCP_TRUSTED_PROXIES', ''))))),

    'authorization_server' => null,

    'tool_search' => ['max_tool_calls' => 10, 'max_output_bytes' => 65_536],

    // 이 ERP 는 다른 MCP 서버에 접속하지 않는다.
    'clients' => [],
];
