<?php

namespace App\Console\Commands;

use App\Services\Stats\DailyStats;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * 📅 그날의 재고 · 미수 · 진행 단계 숫자를 한 번 적는다 — 매일 05:30(캐시 재계산 05:00 뒤). 같은 날 다시 돌리면 덮어쓴다.
 * 보는 곳 = AI 커넥터 `history_trend`. 지난 날짜는 채울 수 없다(그날부터 쌓인다).
 */
class SnapshotDailyStats extends Command
{
    protected $signature = 'stats:snapshot-daily';

    protected $description = '그날의 재고 · 미수 · 진행 단계 숫자를 daily_stat_snapshots 에 기록';

    public function handle(): int
    {
        try {
            $this->info('stats:snapshot-daily — '.DailyStats::record().'개 지표 기록.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('stats:snapshot-daily 실패', ['error' => $e->getMessage()]);
            $this->error('실패: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
