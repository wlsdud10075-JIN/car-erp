<?php

namespace App\Services\AiConnector;

use App\Models\Settlement;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * 🤖 AI 커넥터 — 판매 · 입금 분석표 (jin 2026-12-04 «바이어가 선적 락 · B/L 락 전에 잘 내는지, 어느 단계에서 입금률이 높은지, 바이어 신용도 …
 * 이걸 다 일일이 이어 줘야 하나» → «분석표로 하되 기본 기간은 3개월»).
 *
 * 질문마다 도구를 만들지 않는다 — **기간 · 묶는 기준 · 거르는 조건**을 받아 묶음별 지표를 돌려주는 한 도구다.
 * AI 는 이 표로 순위 · 비교 · 추이를 만든다. 차량 줄을 통째로 주지 않는 이유 = 3개월이면 천 대가 넘어 AI 가 다 읽지 못하고 눈대중으로 더한다.
 * (묶음이 좁아 차량이 `DETAIL_MAX` 대 이하면 차량 줄도 같이 준다.)
 *
 * 권한 = ERP 를 쓰는 계정 + 담당 범위(`User::aiScopeSalesmanIds()` — 차량 관리 목록과 같은 범위).
 * 🚫 마진 · 정산액 · 개인 식별 정보(연락처 · 주민번호 · 계좌 · 메모)는 싣지 않는다.
 *
 * ⚠️ 「그 시점까지 받은 돈」은 화면에 없는 숫자라 여기서 센다 — 재료는 미수 accessor(`Vehicle::sale_unpaid_amount`)와 **같다**:
 *   확정된 판매 입금 줄(입금일) + 회수 기록 중 미러 방식이 아닌 것(회수일) + 적립금 사용(날짜가 없어 처음부터 받은 것으로 본다).
 *   날짜 제한이 없을 때의 값은 accessor 와 같아야 한다(가드 `AiConnectorTest`). 입금일을 나중에 고친 차는 그만큼 어긋난다.
 */
class AnalysisQueries
{
    public const DEFAULT_MONTHS = 3;

    /** 한 번에 조회하는 상한 — 운영 실측(ssancarerp 12-04): 3개월 1,281대 0.8초 · 60MB / 6개월 3,155대 2.3초 · 96MB / 12개월 5,910대 4.3초 · 146MB(서버 한도 128MB 초과) */
    public const MAX_MONTHS = 6;

    /** 묶음이 이보다 많으면 받을 돈이 큰 순으로 자르고 나머지는 한 줄로 합친다 */
    public const GROUP_MAX = 60;

    /** 걸린 차량이 이 대수 이하면 차량 줄도 같이 준다 */
    public const DETAIL_MAX = 150;

    /** 이 대수를 넘으면 계산하지 않고 기간을 줄이라고 답한다 — 서버의 요청당 메모리 한도(128MB)를 넘기 전에 멈춘다(실측 3,155대 = 96MB) */
    public const VEHICLE_MAX = 3500;

    public const GROUPS = ['buyer' => '바이어', 'country' => '국가(판매 바이어의 국가)', 'salesman' => '담당자', 'progress' => '진행 단계', 'month' => '월', 'port' => '도착항', 'risk' => '채권 위험 등급', 'purchase_from' => '구입처',
        // 2026-12-05 (jin «같은 모델을 샀는지 · 매입가 판매가 차이») — 차 자체로 묶기
        'brand' => '브랜드', 'model' => '모델(브랜드 + 차종)'];

    public const DATE_BASIS = ['sale_date' => '판매일', 'purchase_date' => '매입일', 'shipping_date' => '선적일'];

    private const RISK_LABELS = ['none' => '판매 전', 'safe' => '완납', 'grace' => '결제대기', 'caution' => '주의', 'danger' => '위험', 'critical' => '심각'];

    public function canSee(User $u): bool
    {
        return $u->canAccessErp();
    }

    /** 그 날짜까지 받은 돈(차량 통화) — $until 이 null 이면 전부(= 미수 accessor 가 세는 것과 같다). */
    public static function receivedUntil(Vehicle $v, ?string $until): float
    {
        $fp = $v->finalPayments->whereNotNull('confirmed_at')
            ->filter(fn ($p) => $until === null || ($p->payment_date && $p->payment_date->toDateString() <= $until))->sum('amount');
        $rh = $v->receivableHistories->whereNotIn('method', Vehicle::MIRRORED_RECEIVABLE_METHODS)
            ->filter(fn ($h) => $until === null || ($h->collected_at && $h->collected_at->toDateString() <= $until))->sum('amount');

        return (float) $fp + (float) $rh + (float) ($v->savings_used ?? 0);
    }

    /** 다 받은 날(받은 돈 누계가 총판매가에 닿은 날) — 아직이면 null. 1단위 미만 잔차는 받은 것으로 본다(미수 accessor 와 같다). */
    public static function fullPaidDate(Vehicle $v): ?string
    {
        $total = (float) $v->sale_total_amount;
        if ($total <= 0) {
            return null;
        }
        $events = [];
        foreach ($v->finalPayments->whereNotNull('confirmed_at') as $p) {
            $events[] = [$p->payment_date?->toDateString() ?? '0000-00-00', (float) $p->amount];
        }
        foreach ($v->receivableHistories->whereNotIn('method', Vehicle::MIRRORED_RECEIVABLE_METHODS) as $h) {
            $events[] = [$h->collected_at?->toDateString() ?? '0000-00-00', (float) $h->amount];
        }
        usort($events, fn ($a, $b) => strcmp($a[0], $b[0]));
        $sum = (float) ($v->savings_used ?? 0);
        $last = $v->sale_date?->toDateString();
        if ($total - $sum < 1) {
            return $last;
        }
        foreach ($events as [$date, $amount]) {
            $sum += $amount;
            if ($total - $sum < 1) {
                return $date === '0000-00-00' ? $last : $date;
            }
        }

        return null;
    }

    private static function pct(float $received, float $total): ?float
    {
        return $total <= 0 ? null : round(max(0.0, min(1.0, $received / $total)) * 100, 1);
    }

    /**
     * 차량 한 대의 분석 값.
     *
     * @return array<string, mixed>
     */
    public static function metricsOf(Vehicle $v, string $today): array
    {
        $total = (float) $v->sale_total_amount;
        $rate = $v->currency === 'KRW' ? 1.0 : (float) ($v->exchange_rate ?? 0);
        $ship = $v->shipping_date?->toDateString();
        $shipped = $ship !== null && $ship <= $today;
        // 🔎 B/L 은 「발행일」 칸이 운영에 거의 비어 있다(12-04 ssancarerp: 1년 판매분 중 2대) → 날짜가 아니라 **B/L 파일이 붙었나**로 본다.
        $blIssued = ! empty($v->bl_document);
        $full = self::fullPaidDate($v);
        $stages = $v->unpaidExportOverrides->pluck('stage');

        return [
            'vehicle' => (string) $v->vehicle_number,
            'buyer' => (string) ($v->buyer?->name ?? '(바이어 미지정)'),
            'country' => (string) ($v->buyer?->country?->name ?? '(국가 미입력)'),
            'salesman' => (string) ($v->salesman?->name ?? '(담당자 없음)'),
            'progress' => (string) ($v->progress_status_cache ?: '(단계 미계산)'),
            'risk' => self::RISK_LABELS[$v->receivable_risk] ?? (string) ($v->receivable_risk ?: '-'),
            'port' => (string) ($v->dischargePort?->name ?? '(도착항 미입력)'),
            'purchase_from' => (string) (trim((string) $v->purchase_from) ?: '(구입처 미입력)'),
            'brand' => (string) (trim((string) $v->brand) ?: '(브랜드 미입력)'),
            'model' => (string) (trim(trim((string) $v->brand).' '.trim((string) $v->model_type)) ?: '(차종 미입력)'),
            'year' => $v->year !== null ? (int) $v->year : null,
            // 순수 판매가 = 판매가(sale_price)만 × 판매환율 — 운임 · 기타판매비용 · 커미션은 뺀 「차 값」. 환율 없는 외화 차 · 안 판 차는 null(최저 · 평균에서 뺀다).
            'sale_price_krw' => (float) $v->sale_price > 0 && $rate > 0 ? (int) round((float) $v->sale_price * $rate) : null,
            'purchase_date' => $v->purchase_date?->toDateString(),
            'purchase_krw' => (int) round((float) $v->purchase_price),
            'sold' => (float) $v->sale_price > 0,
            'days_purchase_to_sale' => (float) $v->sale_price > 0 && $v->purchase_date && $v->sale_date ? max(0, (int) CarbonImmutable::parse($v->purchase_date->toDateString())->diffInDays(CarbonImmutable::parse($v->sale_date->toDateString()), false)) : null,
            'sale_date' => $v->sale_date?->toDateString(),
            'shipping_date' => $ship,
            'bl_attached' => $blIssued,
            'receivable_total_krw' => (int) round($total * $rate),
            'unpaid_now_krw' => (int) round(max(0.0, (float) $v->sale_unpaid_amount) * $rate),
            'paid_pct_now' => self::pct(self::receivedUntil($v, null), $total),
            'paid_pct_at_shipping' => $shipped ? self::pct(self::receivedUntil($v, $ship), $total) : null,
            'full_paid_date' => $full,
            'days_sale_to_full_paid' => $full !== null && $v->sale_date ? max(0, (int) CarbonImmutable::parse($v->sale_date->toDateString())->diffInDays(CarbonImmutable::parse($full), false)) : null,
            'entry_override' => $stages->intersect(['clearance', 'shipping'])->isNotEmpty(),
            'bl_override' => $stages->contains('bl'),
            '_shipped' => $shipped, '_bl' => $blIssued, '_rate_ok' => $rate > 0, '_id' => (int) $v->id,
            '_month' => null,
        ];
    }

    /**
     * @param  array{months?:?int, from?:?string, to?:?string, date_basis?:?string, group_by?:?string, then_by?:?string, buyer?:?string, country?:?string, salesman?:?string, model?:?string, progress?:?string}  $opt
     */
    public function analyze(User $u, array $opt = []): array
    {
        if (! $this->canSee($u)) {
            return ['error' => '판매 · 입금 분석표를 볼 권한이 없습니다(ERP 를 쓰는 계정만 봅니다).'];
        }
        $today = now()->toDateString();
        $basis = isset(self::DATE_BASIS[$opt['date_basis'] ?? '']) ? $opt['date_basis'] : 'sale_date';
        $groupBy = isset(self::GROUPS[$opt['group_by'] ?? '']) ? $opt['group_by'] : 'buyer';
        $thenBy = isset(self::GROUPS[$opt['then_by'] ?? '']) && $opt['then_by'] !== $groupBy ? $opt['then_by'] : null;
        [$from, $to, $periodNote] = $this->period($opt, $today);

        $sids = $u->aiScopeSalesmanIds();
        $like = fn (?string $s) => ($s = trim((string) $s)) === '' ? null : '%'.str_replace(['%', '_'], ['\%', '\_'], $s).'%';
        // 여러 이름을 쉼표로 — 「이용빈, 무사백」처럼 두 사람(두 모델)을 한 번에 비교할 수 있게(사람마다 따로 부르면 호출이 배로 는다).
        $likes = fn (?string $s) => array_values(array_filter(array_map($like, array_slice(explode(',', (string) $s), 0, 10))));
        $anyLike = fn ($q, array $ls, string $col) => $q->where(function ($w) use ($ls, $col) {
            foreach ($ls as $l) {
                $w->orWhere($col, 'like', $l);
            }
        });
        $base = Vehicle::query()->cars()   // 차량 분석표 — 품목(부품 · 기타)은 넣지 않는다
            ->when($sids !== null, fn ($q) => $q->whereIn('salesman_id', $sids))
            ->where($basis, '>=', $from)->where($basis, '<=', $to.' 23:59:59')
            // 매입일로 자르면 「산 차」가 대상이다 — 아직 안 판 차도 넣는다(unsold_count). 그 밖의 날짜는 판매가가 있는 차만.
            ->when($basis !== 'purchase_date', fn ($q) => $q->where('sale_price', '>', 0))->where('cancel_status', Vehicle::CANCEL_NONE)
            ->when($likes($opt['buyer'] ?? null), fn ($q, $ls) => $q->whereHas('buyer', fn ($b) => $anyLike($b, $ls, 'name')))
            ->when($like($opt['country'] ?? null), fn ($q, $l) => $q->whereHas('buyer.country', fn ($c) => $c->where('name', 'like', $l)))
            ->when($likes($opt['salesman'] ?? null), fn ($q, $ls) => $q->whereHas('salesman', fn ($s) => $anyLike($s, $ls, 'name')))
            // 모델 — 차종 또는 브랜드에 그 글자가 들어 있는 차(쉼표로 여러 개)
            ->when($likes($opt['model'] ?? null), fn ($q, $ls) => $q->where(fn ($w) => $anyLike($w, $ls, 'model_type')->orWhere(fn ($b) => $anyLike($b, $ls, 'brand'))))
            ->when(trim((string) ($opt['progress'] ?? '')) !== '', fn ($q) => $q->where('progress_status_cache', trim((string) $opt['progress'])));
        if (($found = (clone $base)->count()) > self::VEHICLE_MAX) {
            return ['error' => '조건에 맞는 차량이 '.number_format($found).'대라 한 번에 계산할 수 없습니다(상한 '.number_format(self::VEHICLE_MAX).'대) — 기간을 줄이거나(예: 3개월) 바이어 · 국가 · 담당자로 좁혀 다시 조회하세요.', 'period' => $from.' ~ '.$to];
        }
        $vehicles = $base
            // ⚡ 쓰는 칸만 읽는다 — 차량 한 줄에는 NICE 원본 같은 큰 칸이 있어 통째로 읽으면 6개월(3천 대)에 138MB 를 쓴다(운영 실측 12-04).
            ->select(['id', 'vehicle_number', 'buyer_id', 'salesman_id', 'discharge_port_id', 'progress_status_cache', 'receivable_risk', 'sale_date', 'purchase_date', 'shipping_date', 'bl_document', 'purchase_from', 'purchase_price', 'brand', 'model_type', 'year',
                'sale_price', 'transport_fee', 'sale_other_costs', 'commission', 'auto_loading', 'tax_dc', 'currency', 'exchange_rate', 'savings_used', 'cancel_status'])
            ->with(['finalPayments:id,vehicle_id,amount,payment_date,confirmed_at', 'receivableHistories:id,vehicle_id,method,amount,collected_at', 'unpaidExportOverrides:id,vehicle_id,stage',
                'buyer:id,name,country_id', 'buyer.country:id,name', 'salesman:id,name', 'dischargePort:id,name'])
            ->orderBy('id')->get();

        $rows = $vehicles->map(function (Vehicle $v) use ($today, $basis) {
            $m = self::metricsOf($v, $today);
            $m['month'] = substr((string) $v->{$basis}?->toDateString(), 0, 7);

            return $m;
        });

        // 💰 마진 · 회사이익 — **정산 처리 화면을 보는 사람에게만**(jin 2026-12-05 «권한 -> 화면권한대로 여는것»). 값은 그 화면과 같은 accessor 다.
        //    정산이 있는 차만 값이 있다(완납 전이라 정산이 아직 없는 차는 null — 화면에도 없다). 🚫 판매가 − 매입가로 어림하지 않는다.
        $withMargin = $u->canSeeSettlementScreen();
        if ($withMargin) {
            $money = [];
            foreach ($rows->pluck('_id')->chunk(500) as $ids) {
                Settlement::query()->whereIn('vehicle_id', $ids->all())
                    ->with(['vehicle.finalPayments', 'vehicle.purchaseBalancePayments', 'vehicle.receivableHistories', 'salesman'])
                    ->chunkById(200, function ($chunk) use (&$money) {
                        foreach ($chunk as $s) {
                            // 한 차에 정산이 여럿이면(드묾) 더한다
                            $money[$s->vehicle_id]['margin'] = ($money[$s->vehicle_id]['margin'] ?? 0) + (int) $s->display_margin;
                            $money[$s->vehicle_id]['net'] = ($money[$s->vehicle_id]['net'] ?? 0) + (int) $s->company_net;
                            $money[$s->vehicle_id]['payout'] = ($money[$s->vehicle_id]['payout'] ?? 0) + (int) $s->actual_payout;
                        }
                    });
            }
            $rows = $rows->map(fn (array $m) => $m + [
                'margin_krw' => $money[$m['_id']]['margin'] ?? null,
                'settlement_payout_krw' => $money[$m['_id']]['payout'] ?? null,
                'company_net_krw' => $money[$m['_id']]['net'] ?? null,
            ]);
        }

        $key = fn (array $m) => $thenBy === null ? $m[$groupBy] : $m[$groupBy].' | '.$m[$thenBy];
        $groups = $rows->groupBy($key)->map(function (Collection $g, $name) use ($groupBy, $thenBy) {
            $first = $g->first();

            return [$groupBy => $first[$groupBy]] + ($thenBy ? [$thenBy => $first[$thenBy]] : []) + self::summarize($g);
        })->values()->sortByDesc('receivable_total_krw')->values();

        $shown = $groups->take(self::GROUP_MAX)->values();
        $rest = $groups->slice(self::GROUP_MAX);
        $out = [
            'period' => $from.' ~ '.$to,
            'period_note' => $periodNote,
            'date_basis' => self::DATE_BASIS[$basis],
            'scope' => $sids === null ? '회사 전체' : ($u->role === '영업' ? '본인 담당 차량만' : '담당 영업 '.count($sids).'명의 차량'),
            'filter' => array_filter(['buyer' => $opt['buyer'] ?? null, 'country' => $opt['country'] ?? null, 'salesman' => $opt['salesman'] ?? null, 'model' => $opt['model'] ?? null, 'progress' => $opt['progress'] ?? null], fn ($v) => trim((string) $v) !== '') ?: null,
            'grouped_by' => self::GROUPS[$groupBy].($thenBy ? ' → '.self::GROUPS[$thenBy] : ''),
            'basis' => [
                'population' => $basis === 'purchase_date' ? '매입일이 기간 안인 차량(매입취소 제외) — 아직 안 판 차도 들어 있습니다(unsold_count). 받을 돈 · 입금률은 판 차만의 값입니다.' : self::DATE_BASIS[$basis].'이 기간 안이고 판매가가 있는 차량(매입취소 제외).',
                'purchase' => 'purchase_total_krw = 매입가 합(매도비 · 부대 비용 제외), avg_days_purchase_to_sale = 판 차량의 매입일 → 판매일 평균 일수, unsold_count = 아직 판매가가 없는 차량. 매입 쪽 질문은 date_basis=purchase_date 로, 구입처별은 group_by=purchase_from 으로 부르세요.',
                'price_stats' => 'purchase_min/avg/max_krw = 묶음 안 차량의 매입가 최저 · 평균 · 최고(매입가가 있는 차만). sale_price_total_krw · sale_price_min/avg/max_krw = 순수 판매가(판매가만 × 판매환율 — 운임 · 기타판매비용 · 커미션 제외)의 합 · 최저 · 평균 · 최고(판 차 중 환율이 있는 차만, sale_price_count 대). 판매가에서 매입가를 뺀 값은 **마진이 아닙니다**(비용 · 부가세 · 정산이 빠져 있다) — 「차 값 차이」라고만 부르고, 마진은 아래 margin 설명을 따르세요.',
                'model' => '모델 = 브랜드 + 차종 칸을 이은 글자입니다. 직원이 적은 그대로라 같은 차가 다른 이름(띄어쓰기 · 트림)으로 갈릴 수 있습니다 — 비슷한 이름은 묶어서 설명하고 그렇게 했다고 밝히세요.',
                'margin' => $withMargin
                    ? 'margin_* = 정산 처리 화면의 총마진(karaba 는 영업이익), settlement_payout_total_krw = 담당자 실지급액 합, company_net_total_krw = 회사이익(총마진 − 실지급액 − 발송비 + 회사 몫 환차). **정산이 있는 차만**(settled_count 대) 값이 있습니다 — 아직 다 못 받아 정산이 없는 차는 빠져 있으니 「정산된 차 기준」이라고 밝히세요. 월정산의 수동 조정 · 급여는 들어 있지 않아 월정산 카드의 회사 순이익과는 다른 숫자입니다.'
                    : '이 계정은 정산 처리 화면을 보지 않아 마진 · 회사이익은 싣지 않았습니다.',
                'receivable_total_krw' => '받을 돈 = 총판매가(판매가 + 운임 + 기타판매비용 + 커미션 + AL − TAX D/C) × 판매환율. 환율이 없는 외화 차는 0 원으로 들어갑니다(no_rate_count).',
                'unpaid_now_krw · paid_pct_now' => '지금의 미수와 입금률(= 1 − 미수 합 ÷ 받을 돈 합). ERP 미수와 같은 기준입니다(확정된 입금만 셉니다).',
                'at_shipping' => '선적일이 지난 차량만 대상(shipped_count). avg_paid_pct_at_shipping = 선적일까지 받은 비율의 차량 평균, full_paid_before_shipping_pct = 선적일 전에 다 받은 차량의 비율.',
                'bl' => 'bl_count = B/L 파일이 붙은 차량, paid_pct_now_of_bl = 그 차량들의 지금 입금률, unpaid_with_bl_count = B/L 이 붙었는데 미수가 남은 차량. B/L 을 붙인 **날짜**는 기록이 없어 「B/L 시점 입금률」은 낼 수 없습니다 — B/L 전에 덜 받고 내보낸 정도는 bl_override_count(미달인데 승인해 붙인 차량)로 봅니다.',
                'avg_days_to_full_paid' => '다 받은 차량(full_paid_count)의 판매일 → 완납일 평균 일수.',
                'override' => 'entry_override_count = 입금 기준 미달인데 관리 이상이 승인해 통관 · 선적에 들어간 차량, bl_override_count = 미달인데 승인해 B/L 을 붙인 차량.',
                'limits' => '그 시점 입금률은 입금 줄의 입금일로 셉니다 — 입금일을 나중에 고친 차는 그만큼 어긋나고, 적립금 사용은 날짜가 없어 처음부터 받은 것으로 봅니다. 「신용도」 점수는 ERP 에 없습니다 — 이 지표들을 근거로 설명하되 점수를 지어내지 마세요.',
            ],
            'total' => self::summarize($rows),
            'group_count' => $groups->count(),
            'groups' => $shown->all(),
        ];
        if ($rest->isNotEmpty()) {
            $restRows = $rows->filter(fn ($m) => ! $shown->contains(fn ($s) => $s[$groupBy] === $m[$groupBy] && ($thenBy === null || $s[$thenBy] === $m[$thenBy])));
            $out['groups_not_shown'] = ['count' => $rest->count()] + self::summarize($restRows);
        }
        if ($rows->count() <= self::DETAIL_MAX) {
            $out['vehicles'] = $rows->map(fn ($m) => array_filter($m, fn ($k) => ! str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_KEY))->values()->all();
        } else {
            $out['vehicles_note'] = '차량이 '.$rows->count().'대라 차량별 줄은 싣지 않았습니다 — 바이어 · 국가 · 담당자로 좁히거나 기간을 줄이면 '.self::DETAIL_MAX.'대 이하일 때 차량별 줄이 같이 나옵니다.';
        }
        $cols = array_merge([[$groupBy, self::GROUPS[$groupBy], 'text']], $thenBy ? [[$thenBy, self::GROUPS[$thenBy], 'text']] : [], [
            ['vehicle_count', '차량 대수', 'num'], ['receivable_total_krw', '받을 돈(원)', 'num'], ['unpaid_now_krw', '지금 미수(원)', 'num'], ['paid_pct_now', '지금 입금률(%)', 'num'],
            ['shipped_count', '선적된 대수', 'num'], ['avg_paid_pct_at_shipping', '선적일 시점 평균 입금률(%)', 'num'], ['full_paid_before_shipping_pct', '선적 전 완납 비율(%)', 'num'],
            ['bl_count', 'B/L 붙은 대수', 'num'], ['paid_pct_now_of_bl', 'B/L 붙은 차의 지금 입금률(%)', 'num'], ['unpaid_with_bl_count', 'B/L 붙었는데 미수 남은 대수', 'num'],
            ['purchase_total_krw', '매입가 합(원)', 'num'], ['purchase_min_krw', '매입가 최저(원)', 'num'], ['purchase_avg_krw', '매입가 평균(원)', 'num'], ['purchase_max_krw', '매입가 최고(원)', 'num'],
            ['sale_price_count', '판매가 있는 대수', 'num'], ['sale_price_total_krw', '순수 판매가 합(원)', 'num'], ['sale_price_min_krw', '순수 판매가 최저(원)', 'num'], ['sale_price_avg_krw', '순수 판매가 평균(원)', 'num'], ['sale_price_max_krw', '순수 판매가 최고(원)', 'num'],
            ...($withMargin ? [['settled_count', '정산 있는 대수', 'num'], ['margin_total_krw', '총마진 합(원)', 'num'], ['margin_min_krw', '총마진 최저(원)', 'num'], ['margin_avg_krw', '총마진 평균(원)', 'num'], ['margin_max_krw', '총마진 최고(원)', 'num'],
                ['settlement_payout_total_krw', '담당자 실지급 합(원)', 'num'], ['company_net_total_krw', '회사이익 합(원)', 'num']] : []),
            ['avg_days_purchase_to_sale', '매입 → 판매 평균 일수', 'num'], ['unsold_count', '아직 안 판 대수', 'num'],
            ['full_paid_count', '완납 대수', 'num'], ['avg_days_to_full_paid', '완납까지 평균 일수', 'num'], ['entry_override_count', '진입 우회 승인', 'num'], ['bl_override_count', 'B/L 우회 승인', 'num'],
        ]);
        $out['excel'] = ExcelSpec::sheet('판매입금분석', '판매입금분석', 'groups', $cols);
        $out['how_to_use'] = '순위 · 비교 · 추이는 groups 의 값으로 직접 만들어 표로 보여 주세요. 두 담당자가 같은 모델을 샀는지는 date_basis=purchase_date, salesman=「이름1, 이름2」, group_by=model, then_by=salesman 한 번으로 봅니다(같은 모델에 두 사람 줄이 다 있으면 공통 모델). 모델별 매입가 · 판매가 최저 · 평균 · 최고는 group_by=model. 차량을 한 대씩 따로 조회하지 마세요 — 조건을 좁히면 vehicles 에 차량별 줄이 같이 나옵니다. 달별 추이는 group_by 를 month 로, 한 바이어의 달별 추이는 buyer 로 거르고 group_by=month, 바이어 × 달은 group_by=buyer + then_by=month 로 부릅니다. 합계는 total 과 맞춰 확인하세요.';

        return $out;
    }

    /** @return array{0:string, 1:string, 2:string} [from, to, 기간 안내] */
    private function period(array $opt, string $today): array
    {
        $valid = fn ($d) => is_string($d) && preg_match('/^20\d\d-\d\d-\d\d$/', $d) && strtotime($d) !== false;
        if ($valid($opt['from'] ?? null) && $valid($opt['to'] ?? null) && $opt['from'] <= $opt['to']) {
            $from = $opt['from'];
            $cap = CarbonImmutable::parse($from)->addMonths(self::MAX_MONTHS)->subDay()->toDateString();
            $to = min($opt['to'], $cap);

            return [$from, $to, $to < $opt['to'] ? '한 번에 '.self::MAX_MONTHS.'개월까지만 조회합니다 — '.$to.' 까지로 줄였습니다.' : '요청한 기간'];
        }
        $given = isset($opt['months']) && is_numeric($opt['months']);
        $months = $given ? max(1, min(self::MAX_MONTHS, (int) $opt['months'])) : self::DEFAULT_MONTHS;
        $from = CarbonImmutable::parse($today)->startOfMonth()->subMonths($months)->toDateString();   // 지난 N 달 전체 + 이번 달(오늘까지) — 월초에도 N 달치가 온전히 들어온다

        return [$from, $today, $given
            ? '지난 '.$months.'개월 + 이번 달(오늘까지)'
            : '기간을 말하지 않아 기본값인 최근 '.self::DEFAULT_MONTHS.'개월(지난 '.self::DEFAULT_MONTHS.'개월 + 이번 달)로 조회했습니다 — 사용자에게 이 점을 알리고, 다른 기간이 필요하면 말해 달라고 안내하세요.'];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $g
     * @return array<string, mixed>
     */
    private static function summarize(Collection $g): array
    {
        $total = (int) $g->sum('receivable_total_krw');
        $unpaid = (int) $g->sum('unpaid_now_krw');
        $shipped = $g->where('_shipped', true);
        $bl = $g->where('_bl', true);
        $full = $g->whereNotNull('full_paid_date');
        $avg = fn (Collection $c, string $k) => ($vals = $c->pluck($k)->filter(fn ($v) => $v !== null))->isEmpty() ? null : round($vals->avg(), 1);
        $share = fn (Collection $c, string $k) => $c->isEmpty() ? null : round($c->filter(fn ($m) => $m[$k] !== null && $m[$k] >= 100)->count() / $c->count() * 100, 1);

        // 마진 칸은 볼 수 있는 사람의 줄에만 붙어 있다(analyze 의 $withMargin)
        $margin = [];
        if ($g->isNotEmpty() && array_key_exists('margin_krw', $g->first())) {
            $ms = $g->pluck('margin_krw')->filter(fn ($v) => $v !== null);
            $margin = [
                'settled_count' => $ms->count(),
                'margin_total_krw' => (int) $ms->sum(),
                'margin_min_krw' => $ms->isEmpty() ? null : (int) $ms->min(),
                'margin_avg_krw' => $ms->isEmpty() ? null : (int) round($ms->avg()),
                'margin_max_krw' => $ms->isEmpty() ? null : (int) $ms->max(),
                'settlement_payout_total_krw' => (int) $g->sum('settlement_payout_krw'),
                'company_net_total_krw' => (int) $g->sum('company_net_krw'),
            ];
        }

        return $margin + [
            'vehicle_count' => $g->count(),
            'receivable_total_krw' => $total,
            'unpaid_now_krw' => $unpaid,
            'paid_pct_now' => $total > 0 ? round((1 - $unpaid / $total) * 100, 1) : null,
            'shipped_count' => $shipped->count(),
            'avg_paid_pct_at_shipping' => $avg($shipped, 'paid_pct_at_shipping'),
            'full_paid_before_shipping_pct' => $share($shipped, 'paid_pct_at_shipping'),
            'bl_count' => $bl->count(),
            'paid_pct_now_of_bl' => ($blTotal = (int) $bl->sum('receivable_total_krw')) > 0 ? round((1 - (int) $bl->sum('unpaid_now_krw') / $blTotal) * 100, 1) : null,
            'unpaid_with_bl_count' => $bl->where('unpaid_now_krw', '>', 0)->count(),
            'purchase_total_krw' => (int) $g->sum('purchase_krw'),
            'purchase_min_krw' => ($buy = $g->pluck('purchase_krw')->filter(fn ($v) => $v > 0))->isEmpty() ? null : (int) $buy->min(),
            'purchase_avg_krw' => $buy->isEmpty() ? null : (int) round($buy->avg()),
            'purchase_max_krw' => $buy->isEmpty() ? null : (int) $buy->max(),
            'sale_price_count' => ($sale = $g->pluck('sale_price_krw')->filter(fn ($v) => $v !== null))->count(),
            'sale_price_total_krw' => (int) $sale->sum(),
            'sale_price_min_krw' => $sale->isEmpty() ? null : (int) $sale->min(),
            'sale_price_avg_krw' => $sale->isEmpty() ? null : (int) round($sale->avg()),
            'sale_price_max_krw' => $sale->isEmpty() ? null : (int) $sale->max(),
            'avg_days_purchase_to_sale' => $avg($g, 'days_purchase_to_sale'),
            'unsold_count' => $g->where('sold', false)->count(),
            'full_paid_count' => $full->count(),
            'avg_days_to_full_paid' => $avg($full, 'days_sale_to_full_paid'),
            'entry_override_count' => $g->where('entry_override', true)->count(),
            'bl_override_count' => $g->where('bl_override', true)->count(),
            'no_rate_count' => $g->where('_rate_ok', false)->count(),
        ];
    }
}
