<?php

namespace App\Services\Ops;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * 🧠 관제센터 이상 감지의 「기억」 (jin 2026-12-04 «매일 떠 있으니 헷갈리네. 조치되고 갱신되면 해결되거나 어떻게 변경됐다 보여야»).
 *
 * 이상 감지는 열 때마다 새로 계산하고 결과를 저장하지 않았다 — 그래서 ①같은 경고가 며칠째인지 ②어제 있던 경고가 사라졌는지를 알 길이 없었다.
 * 여기서 「사이트 × 종류」 단위로 처음 본 날 · 마지막 문구를 캐시에 적어 두고:
 *   - 떠 있는 경고에는 `since`(처음 본 날)를 붙인다 → 화면이 「12-01부터 4일째」로 보여 준다.
 *   - 사라진 경고는 `RESOLVED_HOURS` 동안 「해결됨」으로 돌려준다.
 * 사이트가 응답하지 않을 때는 그 사이트의 경고를 「해결」로 치지 않는다(안 보이는 것이지 없어진 것이 아니다).
 * 저장은 캐시 한 칸(운영 = database 캐시). 날짜가 바뀌거나 목록이 바뀔 때만 쓴다 — 30초 poll 마다 쓰지 않는다.
 */
class OpsAnomalyMemory
{
    public const CACHE_KEY = 'ops_anomaly_memory_v1';

    /** 사라진 경고를 「해결됨」으로 보여 주는 시간 */
    public const RESOLVED_HOURS = 24;

    /** ssancar.com 요약의 경매장 키 → 화면 이름 (모르는 키는 키 그대로) */
    public const CRAWL_HOUSES = ['glovis' => '글로비스', 'kcar' => 'K카', 'lotte' => '롯데', 'skrent' => 'SK렌터카'];

    /**
     * 「경매장 1곳이 …」처럼 어디인지 없는 수집 경고에, 같은 응답의 상태 줄(`crawl:<경매장>` 중 정상이 아닌 것)을 붙인다.
     * 상대 사이트를 고치지 않고도 어느 경매장인지 · 마지막 완료가 언제인지 보이게 한다.
     */
    public static function withCrawlDetail(array $anomaly, array $health): array
    {
        if (! str_starts_with((string) ($anomaly['kind'] ?? ''), '크롤')) {
            return $anomaly;
        }
        $bad = [];
        foreach ($health as $h) {
            $key = (string) ($h['key'] ?? '');
            if (is_array($h) && str_starts_with($key, 'crawl:') && empty($h['ok'])) {
                $house = substr($key, 6);
                $name = self::CRAWL_HOUSES[$house] ?? $house;
                // 상대가 문구에 이름을 이미 실었으면 덧붙이지 않는다 — ssancar.com 이 이름을 싣도록 바뀌어도 배포 순서와 무관하게 두 번 안 나온다.
                if (str_contains((string) $anomaly['text'], $name) || str_contains((string) $anomaly['text'], $house)) {
                    continue;
                }
                $bad[] = $name.' — '.(string) ($h['detail'] ?? '');
            }
        }
        if ($bad !== []) {
            $anomaly['text'] = rtrim((string) $anomaly['text']).' · '.implode(' / ', $bad);
        }

        return $anomaly;
    }

    /**
     * @param  array<int, array>  $anomalies  화면에 올릴 경고(site · site_key · kind · text · level)
     * @param  array<int, string>  $okSiteKeys  이번에 응답한 사이트 키
     * @return array{0: array<int, array>, 1: array<int, array>} [since 가 붙은 경고, 해결됨 목록(최근 것부터)]
     */
    public static function track(array $anomalies, array $okSiteKeys): array
    {
        $now = Carbon::now();
        $today = $now->toDateString();
        $mem = (array) Cache::get(self::CACHE_KEY, []);
        $before = $mem;

        $seen = [];
        foreach ($anomalies as $i => $a) {
            $sig = self::signature($a);
            $seen[$sig] = true;
            $row = $mem[$sig] ?? null;
            if ($row === null || ! empty($row['resolved_at'])) {   // 처음이거나, 해결됐다가 다시 생김 → 오늘부터 다시 센다
                $row = ['first' => $today];
            }
            $mem[$sig] = [
                'first' => $row['first'], 'last' => $today,
                'site' => (string) ($a['site'] ?? ''), 'site_key' => (string) ($a['site_key'] ?? ''), 'site_kind' => (string) ($a['site_kind'] ?? 'etc'),
                'kind' => (string) ($a['kind'] ?? ''), 'level' => (int) ($a['level'] ?? 1), 'text' => (string) ($a['text'] ?? ''),
            ];
            $anomalies[$i]['since'] = $row['first'];
        }

        foreach ($mem as $sig => $row) {
            if (isset($seen[$sig])) {
                continue;
            }
            if (empty($row['resolved_at'])) {
                // 응답이 없는 사이트의 경고는 그대로 둔다. site_key 가 빈 것(여러 사이트를 묶은 줄 · 루틴)은 언제나 판정한다.
                if (($row['site_key'] ?? '') === '' || in_array($row['site_key'], $okSiteKeys, true)) {
                    $mem[$sig]['resolved_at'] = $now->toDateTimeString();
                }
            } elseif (Carbon::parse($row['resolved_at'])->lt($now->copy()->subHours(self::RESOLVED_HOURS))) {
                unset($mem[$sig]);
            }
        }

        if ($mem !== $before) {
            Cache::forever(self::CACHE_KEY, $mem);
        }

        $resolved = array_values(array_filter($mem, fn ($r) => ! empty($r['resolved_at'])));
        usort($resolved, fn ($x, $y) => strcmp($y['resolved_at'], $x['resolved_at']));

        return [$anomalies, $resolved];
    }

    private static function signature(array $a): string
    {
        return (string) ($a['site_key'] ?? '').'|'.(string) ($a['site'] ?? '').'|'.(string) ($a['kind'] ?? '');
    }
}
