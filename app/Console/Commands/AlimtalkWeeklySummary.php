<?php

namespace App\Console\Commands;

use App\Models\Vehicle;
use App\Services\BizmAlimtalkService;
use App\Support\AlimtalkRecipients;
use App\Support\AlimtalkTemplates;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * 대표 주간 현황 알림톡 (erp_weekly_summary) — 매주 금 18:00.
 * 이번 주 매출 + 현재 미수(선적 전/후) + 담당자별 실적(가변 여러 줄).
 */
class AlimtalkWeeklySummary extends Command
{
    protected $signature = 'alimtalk:weekly-summary';

    protected $description = '대표 주간 현황 알림톡 — 이번 주 매출 + 미수 + 담당자별 실적.';

    public function handle(): int
    {
        try {
            // 🔇 꺼진 알림은 대상을 모으지도 않는다 — 「건너뜀」 행도 안 남긴다 (jin 2026-10-19, BizmAlimtalkService::canSend).
            if (! BizmAlimtalkService::active()->canSend(AlimtalkTemplates::activeCode('erp_weekly_summary'))) {
                $this->info('weekly-summary: 꺼짐·미설정 — skip.');

                return self::SUCCESS;
            }

            $recipients = AlimtalkRecipients::forBroadcast('erp_weekly_summary');
            if (empty($recipients)) {
                $this->info('weekly-summary: 수신자(대표) 없음 — skip.');

                return self::SUCCESS;
            }

            $vars = self::buildVars();
            $svc = BizmAlimtalkService::active();
            // 링크 후속본(v2)이 승인·tmplId 입력됐으면 그 코드로, 버튼은 APP_URL + path (jin 2026-09-22, AlimtalkTemplates 참조).
            $code = AlimtalkTemplates::activeCode('erp_weekly_summary');
            $buttons = AlimtalkTemplates::linkButtons($code);
            foreach ($recipients as $phone) {
                $svc->send($code, $phone, $vars, [], $buttons);
            }
            $this->info('weekly-summary: '.count($recipients).'명 발송 시도.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('alimtalk:weekly-summary 실패', ['error' => $e->getMessage()]);
            $this->error('weekly-summary 실패: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * 🧾 기준을 바꾸면 `AlimtalkTemplates::BASIS['erp_weekly_summary']`(AI 가 답하는 설명)도 같이 고친다.
     * 주간 실적 숫자 — 알림톡(`buildVars`)과 AI 커넥터 도구(`sales_weekly`)가 같이 쓴다(2026-12-04, 조건을 옮겨 적지 않는다).
     * 판매 = 판매일이 그 주(월~일)이고 판매가 > 0 인 차(🔎 매입취소 차도 센다 — 월별 판매 통계의 금액과 다른 점). 미수는 언제나 「지금」 값이다.
     *
     * @return array{start:Carbon, end:Carbon, sale_count:int, revenue:int, per_salesman:array<string, array{cnt:int, krw:int}>, before_count:int, before_krw:int, after_count:int, after_krw:int}
     */
    public static function numbers(int $weeksAgo = 0): array
    {
        $start = now()->subWeeks($weeksAgo)->startOfWeek();
        $end = now()->subWeeks($weeksAgo)->endOfWeek();

        $saleRows = Vehicle::query()->cars()   // 품목은 매출 · 판매 대수에 넣지 않는다
            ->where('sale_price', '>', 0)
            ->whereBetween('sale_date', [$start->toDateString(), $end->toDateString()])
            ->with('salesman')
            ->get(['id', 'sale_price', 'currency', 'exchange_rate', 'salesman_id']);

        $krw = fn (Vehicle $v) => $v->currency === 'KRW'
            ? (int) $v->sale_price
            : (int) ((float) $v->sale_price * (float) ($v->exchange_rate ?? 0));

        $saleCount = $saleRows->count();
        $revenue = (int) $saleRows->sum($krw);

        // 담당자별 실적 (가변) — 이번 주 판매대수·매출. 담당자 없는 건은 '미지정'.
        $perSalesman = $saleRows->groupBy(fn (Vehicle $v) => $v->salesman?->name ?? '미지정')
            ->map(fn ($g) => ['cnt' => $g->count(), 'krw' => (int) $g->sum($krw)])
            ->sortByDesc('krw');

        $beforeQ = Vehicle::query()->action('receivable_before_shipping');
        $afterQ = Vehicle::query()->action('receivable_after_shipping');

        return [
            'start' => $start, 'end' => $end, 'sale_count' => $saleCount, 'revenue' => $revenue, 'per_salesman' => $perSalesman->all(),
            'before_count' => (clone $beforeQ)->count(), 'before_krw' => (int) (clone $beforeQ)->sum('sale_unpaid_amount_krw_cache'),
            'after_count' => (clone $afterQ)->count(), 'after_krw' => (int) (clone $afterQ)->sum('sale_unpaid_amount_krw_cache'),
        ];
    }

    public static function buildVars(): array
    {
        $n = self::numbers();
        $start = $n['start'];
        $end = $n['end'];
        $saleCount = $n['sale_count'];
        $revenue = $n['revenue'];
        $perSalesman = collect($n['per_salesman'])
            ->map(fn ($row, $name) => "▶ {$name}: {$row['cnt']}대 · ".number_format($row['krw']).'원')
            ->implode("\n");
        if ($perSalesman === '') {
            $perSalesman = '- 이번 주 판매 없음';
        }
        $beforeSum = $n['before_krw'];
        $afterSum = $n['after_krw'];

        // % 는 **채권 현황(erp_receivable_status)과 같은 분모**를 쓴다 (jin 2026-08-20).
        //   분모 = 미수로 잡힌 차의 판매총액. 각자 계산하면 금요일 % 와 매일 % 가 갈려서
        //   같은 항목인데 알림톡마다 다른 숫자가 찍힌다 → `shareBase()` 단일 출처(SKILLS §8 #45).
        //   본문은 원 단위, 카드는 억 단위 축약 — 카드 description 20자 컷 때문(SKILLS §8 #35).
        [$denomKrw] = AlimtalkReceivableStatus::shareBase();
        $pct = fn (int $part): string => AlimtalkReceivableStatus::sharePct($part, $denomKrw);

        return [
            '주간' => $start->format('Y-m-d').' ~ '.$end->format('m-d'),
            '판매건수' => number_format($saleCount),
            '매출액' => number_format($revenue).'원',
            '선적전건수' => number_format($n['before_count']),
            '선적전금액' => number_format($beforeSum).'원'.$pct($beforeSum),
            '선적후건수' => number_format($n['after_count']),
            '선적후금액' => number_format($afterSum).'원'.$pct($afterSum),
            '담당자실적' => $perSalesman,
            AlimtalkTemplates::CARD_VARS_KEY => [
                '선적전금액' => AlimtalkTemplates::cardMoney($beforeSum).$pct($beforeSum),
                '선적후금액' => AlimtalkTemplates::cardMoney($afterSum).$pct($afterSum),
            ],
        ];
    }
}
