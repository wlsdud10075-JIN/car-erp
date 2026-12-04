<?php

namespace App\Services\AiConnector;

use App\Models\User;

/**
 * 🤖 AI 커넥터 — 「이게 뭐야 · 어떻게 해 · 어디서 해」에 답할 설명 자료 찾기 (jin 2026-12-04 시범).
 *
 * 재료 두 가지(둘 다 이 저장소가 원본이다 — Notion 은 발행물):
 *  ① 기능 카드(`scripts/notion-cards/cards.json` — 사내 챗봇 · Notion 에 올리는 것과 같은 원본). 카드마다 `audience`(staff · finance · executive · system)가 있고
 *     **그 사람의 등급(`User::assistantAudiences()`)에 드는 카드만** 내보낸다 — 꺼 둔 사내 챗봇과 같은 규칙.
 *  ② ERP 안 업무 가이드(`resources/guides/{slug}/index.html` · 목록 `config/guides.php`) — 로그인한 전 직원이 보는 것이라 전원에게.
 * AI 는 여기서 받은 글로만 설명한다(지어내지 않게 도구 설명에 적어 둔다).
 *
 * 카드는 사본(`resources/ai-connector/guide-cards.json`, 경로 = `config('mcp.guide_cards_path')`)을 읽는다 — 원본(`scripts/notion-*`)은 운영에 안 올라가서다.
 * 원본을 고치면 사본도 같이 고친다(가드 `AiConnectorTest::test_guide_cards_copy_matches_the_source`). 파일이 없으면 ②만 나간다.
 */
class GuideQueries
{
    /** @return array<int, array{kind:string, key:string, group:string, title:string, audience:string, text:string, questions:array<int,string>}> */
    public function documents(User $user): array
    {
        $allowed = $user->assistantAudiences();
        $docs = [];

        $path = (string) config('mcp.guide_cards_path');
        if ($path !== '' && is_file($path)) {
            foreach ((array) json_decode((string) file_get_contents($path), true) as $group) {
                foreach ((array) ($group['cards'] ?? []) as $card) {
                    $audience = (string) ($card['audience'] ?? '');
                    if ($audience === '' || ! in_array($audience, $allowed, true)) {
                        continue;   // 등급 표시가 없는 카드는 내보내지 않는다(누락 사고 방지 — 사내 챗봇 색인과 같은 규칙)
                    }
                    $rows = array_filter((array) ($card['rows'] ?? []), fn ($r) => ($r[0] ?? '') !== '질문 예시');
                    $docs[] = [
                        'kind' => '기능 카드', 'key' => 'card:'.md5((string) $card['title']), 'group' => (string) ($group['group'] ?? ''),
                        'title' => (string) $card['title'], 'audience' => $audience,
                        'questions' => array_values((array) ($card['ex'] ?? [])),
                        'text' => implode("\n", array_map(fn ($r) => '['.($r[0] ?? '').'] '.($r[1] ?? ''), $rows)),
                    ];
                }
            }
        }

        $groups = (array) config('guides.groups', []);
        foreach ((array) config('guides.scenes', []) as $slug => $scene) {
            $file = rtrim((string) config('guides.path'), '/\\').DIRECTORY_SEPARATOR.$slug.DIRECTORY_SEPARATOR.'index.html';
            if (! is_file($file)) {
                continue;   // 본문 없는 씬 = 준비 중
            }
            $body = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#is', ' ', (string) file_get_contents($file)))));
            $docs[] = [
                'kind' => '업무 가이드', 'key' => 'scene:'.$slug, 'group' => (string) ($groups[$scene[0] ?? ''] ?? ''),
                'title' => (string) ($scene[1] ?? $slug), 'audience' => 'staff',
                'questions' => [(string) ($scene[2] ?? '')],
                'text' => '(화면 순서 — ERP 「업무 가이드」 메뉴의 「'.($scene[1] ?? $slug).'」에 그림과 함께 있습니다) '.mb_substr(trim((string) $body), 0, 3500)
                    .' [찾는 말] '.(string) ($scene[4] ?? ''),
            ];
        }

        return $docs;
    }

    /** 질문에 맞는 자료 — 제목 · 질문 예시 · 본문에서 글자 두 개씩 겹치는 정도로 순위를 매긴다(조사가 붙어도 걸린다). */
    public function search(User $user, string $query, int $limit = 4): array
    {
        $docs = $this->documents($user);
        $limit = max(1, min(8, $limit));
        $query = trim(mb_strtolower($query));
        if (mb_strlen($query) < 2) {
            return ['query' => $query, 'note' => '찾을 말을 두 글자 이상 넣어 주세요. 볼 수 있는 자료 제목은 아래와 같습니다.', 'titles' => $this->titles($docs), 'results' => []];
        }
        $grams = [];
        foreach (preg_split('/\s+/u', $query) ?: [] as $word) {
            for ($i = 0; $i < mb_strlen($word) - 1; $i++) {
                $grams[mb_substr($word, $i, 2)] = true;
            }
        }
        $grams = array_keys($grams);

        $scored = [];
        foreach ($docs as $doc) {
            $title = mb_strtolower($doc['title']);
            $questions = mb_strtolower(implode(' ', $doc['questions']));
            $text = mb_strtolower($doc['text']);
            $score = 0;
            foreach ($grams as $g) {
                $score += (str_contains($title, $g) ? 6 : 0) + (str_contains($questions, $g) ? 3 : 0) + (str_contains($text, $g) ? 1 : 0);
            }
            if (str_contains($title, $query) || str_contains($questions, $query)) {
                $score += 20;
            }
            if ($score > 0) {
                $scored[] = [$score, $doc];
            }
        }
        usort($scored, fn ($a, $b) => $b[0] <=> $a[0]);
        $top = array_slice($scored, 0, $limit);
        $floor = $top === [] ? 0 : $top[0][0] * 0.35;   // 맨 위와 너무 차이 나는 것은 버린다

        return [
            'query' => $query,
            'results' => array_values(array_map(fn ($s) => ['kind' => $s[1]['kind'], 'group' => $s[1]['group'], 'title' => $s[1]['title'], 'text' => $s[1]['text']],
                array_filter($top, fn ($s) => $s[0] >= $floor))),
            'note' => $top === [] ? '맞는 자료를 찾지 못했습니다. 추측해서 답하지 말고, 자료가 없다고 알려 주세요.' : '위 자료에 적힌 내용으로만 설명하세요. 자료에 없는 것은 「자료에 없음」이라고 말하세요.',
            'searched' => count($docs),
        ];
    }

    private function titles(array $docs): array
    {
        $out = [];
        foreach ($docs as $d) {
            $out[$d['kind'].' · '.$d['group']][] = $d['title'];
        }

        return $out;
    }
}
