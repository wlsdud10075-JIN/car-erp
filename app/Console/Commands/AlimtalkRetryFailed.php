<?php

namespace App\Console\Commands;

use App\Models\AlimtalkLog;
use App\Services\BizmAlimtalkService;
use App\Support\AlimtalkConfig;
use Illuminate\Console\Command;

/**
 * 🔁 알림톡 자동 재발송 (2026-12-01 jin) — BizM 에 닿지 못해 실패한 발송(연결 시간 초과 · 5xx)을 몇 분 뒤 다시 보낸다.
 *   대상·중복 방지·횟수 상한은 전부 `BizmAlimtalkService::retryFailed()` 에 있다 — 여기는 최근 실패 행을 넘겨 줄 뿐이다.
 *   보관본이 없는 실패(BizM 이 거부한 것 · 30분이 지난 것)는 서비스가 건드리지 않는다.
 */
class AlimtalkRetryFailed extends Command
{
    protected $signature = 'alimtalk:retry-failed';

    protected $description = '연결 문제로 실패한 알림톡을 다시 보낸다(최근 30분 · 최대 2회)';

    public function handle(): int
    {
        $config = AlimtalkConfig::active();
        if (! $config->isConfigured()) {
            return self::SUCCESS;
        }
        $service = new BizmAlimtalkService($config);
        $counts = [];
        AlimtalkLog::query()
            ->where('status', 'failed')
            ->where('created_at', '>=', now()->subMinutes(BizmAlimtalkService::RETRY_WINDOW_MINUTES))
            ->orderBy('id')
            ->get()
            ->each(function (AlimtalkLog $log) use ($service, &$counts) {
                $outcome = $service->retryFailed($log);
                $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
            });
        unset($counts['none']);
        $this->info($counts === [] ? '재발송 대상 없음' : '재발송 — '.json_encode($counts));

        return self::SUCCESS;
    }
}
