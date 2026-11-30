<?php

namespace App\Console\Commands;

use App\Models\Vehicle;
use App\Services\BizmAlimtalkService;
use App\Support\AlimtalkRecipients;
use App\Support\AlimtalkText;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * 도착 후 미수 요약 알림톡 (erp_arrived_unpaid_weekly) — 매주 월 09:00, 관리에게 바이어별 묶음 1건 (jin 2026-10-26 C안).
 *
 * 도착예정일이 지나면 「도착 임박 잔금 안내」가 끊기고 채권 등급 「심각」으로만 남는다 — 그 뒤에도 남은 미수를 매주 한 번 보여 준다.
 * 조건 = 운항 「도착예정」(선적일+ETA, ETA ≤ 오늘 — `Vehicle::scopeSailing('arrived')` 단일 출처) & 잔금 미완납.
 *   B/L 을 올렸든 안 올렸든 넣는다(우회로 B/L 까지 나간 미수는 더 급하다). 거래완료(완납)는 미수 0 이라 저절로 빠진다.
 * 묶음 = 바이어별(대수·합계·가장 오래된 도착일), 합계 큰 순. 차량 한 대씩 보내면 수십 줄이라 한 통에 안 들어간다.
 */
class AlimtalkArrivedUnpaidWeekly extends Command
{
    protected $signature = 'alimtalk:arrived-unpaid-weekly';

    protected $description = '도착예정일이 지났는데 잔금이 남은 차량을 바이어별로 묶어 알림톡 — 관리, 주 1회.';

    /** 본문 1000자 — 바이어 줄 상한. 초과분은 "외 N곳 · M대". */
    public const MAX_BUYER_LINES = 15;

    /** 바이어 한 곳에 적는 차량번호 수 — 넘으면 「외 N대」(미수 큰 차부터). */
    public const MAX_NUMBERS_PER_BUYER = 2;

    /** 목록 글자 상한 — 알림톡 본문 1000자에서 고정 문구(약 110자)와 맺음 줄 여유를 뺀 값. */
    public const MAX_LIST_CHARS = 840;

    public function handle(): int
    {
        try {
            if (! BizmAlimtalkService::active()->canSend('erp_arrived_unpaid_weekly')) {
                $this->info('arrived-unpaid-weekly: 꺼짐·미설정 — skip.');

                return self::SUCCESS;
            }

            $rows = Vehicle::query()
                ->where('sales_channel', 'export')
                ->sailing('arrived')
                ->where('sale_unpaid_amount_krw_cache', '>', 0)
                ->with('buyer')
                ->get();

            if ($rows->isEmpty()) {
                $this->info('arrived-unpaid-weekly: 대상 0건 — skip.');

                return self::SUCCESS;
            }

            $targets = AlimtalkRecipients::scopedFor('erp_arrived_unpaid_weekly', $rows);
            if (empty($targets)) {
                $this->info('arrived-unpaid-weekly: 수신자 없음 — skip.');

                return self::SUCCESS;
            }

            $svc = BizmAlimtalkService::active();
            foreach ($targets as $phone => $mine) {
                $svc->send('erp_arrived_unpaid_weekly', $phone, ['요약목록' => self::buildList(collect($mine))], ['once_per_day' => true]);
            }
            $this->info("arrived-unpaid-weekly: {$rows->count()}대 → ".count($targets).'명 발송 시도.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('alimtalk:arrived-unpaid-weekly 실패', ['error' => $e->getMessage()]);
            $this->error('arrived-unpaid-weekly 실패: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * 바이어별 묶음 — 합계 큰 순. 🔀 2026-10-27 (jin, 폰 가독성) — 「최장」 대신 바이어명 옆에 ETA(그 바이어 차 중 가장 먼저 도착한 날),
     *   줄 바꿔 대수·금액·며칠 지났는지. 변수 안쪽만 바뀐다(승인 본문 무변경). 미리보기 = 2026-10-27 아티팩트 「알림톡 모바일 미리보기」.
     *
     *   ★ {바이어} · ETA {월/일}
     *     {n}대 · {만} · {N}일 지남
     *     {차량번호}, {차량번호} 외 N대
     *
     * 🔢 2026-11-30 (jin «차량번호를 넣어줘야 1대가 뭔지 알 수 있다») — 차량번호 줄 추가. 채권관리 검색칸은 바이어 이름을 안 찾는다
     *   (차량번호·선박·컨테이너·차대번호만) — 번호가 없으면 받은 사람이 그 차를 찾을 길이 없었다. 미수 큰 차부터 2대, 나머지는 「외 N대」.
     *   번호 줄만큼 길어지므로 바이어 수 상한(15)에 글자 상한을 같이 건다 — 넘는 바이어는 「외 N곳」으로 간다.
     *
     * @param  Collection<int, Vehicle>  $rows
     */
    public static function buildList(Collection $rows): string
    {
        $today = now()->startOfDay();
        $groups = $rows->groupBy(fn (Vehicle $v) => (int) ($v->buyer_id ?? 0))
            ->map(fn (Collection $g) => [
                'name' => AlimtalkText::buyerShort($g->first()->buyer?->name ?? '바이어 미지정'),
                'n' => $g->count(),
                'sum' => (int) $g->sum('sale_unpaid_amount_krw_cache'),
                'oldest' => $g->min('eta_date'),
                'numbers' => $g->sortByDesc('sale_unpaid_amount_krw_cache')->pluck('vehicle_number')->filter()->values()->all(),
            ])
            ->sortByDesc('sum')
            ->values();

        $lines = [];
        $used = 0;
        foreach ($groups->take(self::MAX_BUYER_LINES) as $g) {
            $oldest = $g['oldest'];
            $since = $oldest ? max(0, (int) $oldest->copy()->startOfDay()->diffInDays($today)) : 0;
            $line = sprintf("★ %s · ETA %s\n  %d대 · %s · %d일 지남",
                $g['name'], $oldest ? $oldest->format('m/d') : '-', $g['n'], AlimtalkText::man($g['sum']), $since);
            $shown = array_slice($g['numbers'], 0, self::MAX_NUMBERS_PER_BUYER);
            if ($shown !== []) {
                $more = $g['n'] - count($shown);
                $line .= "\n  ".implode(', ', $shown).($more > 0 ? " 외 {$more}대" : '');
            }
            if ($lines !== [] && $used + mb_strlen($line) + 1 > self::MAX_LIST_CHARS) {
                break;
            }
            $lines[] = $line;
            $used += mb_strlen($line) + 1;
        }
        $shownBuyers = count($lines);
        if ($groups->count() > $shownBuyers) {
            $rest = $groups->slice($shownBuyers);
            $lines[] = '';
            $lines[] = '외 '.$rest->count().'곳 '.$rest->sum('n').'대 → 채권관리';
        }

        return implode("\n", $lines);
    }
}
