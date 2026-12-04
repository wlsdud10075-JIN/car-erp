<?php

namespace App\Services\AiConnector;

use App\Console\Commands\AlimtalkWeeklySummary;
use App\Models\Buyer;
use App\Models\Port;
use App\Models\Salesman;
use App\Models\Settlement;
use App\Models\SettlementPayoutBatch;
use App\Models\ShippingRequest;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Dashboard\MonthlySalesStats;
use App\Services\Dashboard\WorkDashboardData;
use Carbon\CarbonImmutable;

/**
 * 🤖 AI 커넥터 — 통계 도구 8개 (jin 2026-12-04 «원래 우리 역할대로 배정 … 6 · 7 · 8 은 업무관리자 이상»).
 *
 * 권한 = **그 숫자를 보여 주는 화면의 권한 함수 그대로**, 범위 = `User::aiScopeSalesmanIds()`(null = 전체 · [] = 아무것도 없음):
 *  1 정산 현황 `canSeeSettlementScreen` · 2 주간 실적 `canViewAdminDashboard`(주간현황 알림톡 = 대표용) · 3 선적 일정 `canAccessClearance` + 범위
 *  · 4 재고 현황 · 5 진행 단계 `canAccessErp` + 범위 · 6 바이어별 · 7 월별 매입 · 8 도착지별 판매 `canAccessAdmin`(같은 표가 있는 화면이 없어 jin 이 정했다).
 * 숫자는 화면 · 알림톡이 쓰는 함수 · 스코프를 부른다 — 🚫 조건을 여기 옮겨 적지 않는다. 🚫 마진 · 회사이익 · 사람별 지급액 · 급여는 싣지 않는다.
 */
class StatsQueries
{
    /** 진행 단계 표시 순서(실무 순서) — 판정은 캐시 칸(`progress_status_cache`)이 한다. 여기는 줄 세우는 용도뿐. */
    private const STAGE_ORDER = ['매입중', '매입완료', '말소완료', '판매중', '판매완료', '선적중', '선적완료', '통관중', '통관완료', '거래완료'];

    public function canSeeSettlements(User $u): bool
    {
        return $u->canSeeSettlementScreen();
    }

    public function canSeeWeekly(User $u): bool
    {
        return $u->canViewAdminDashboard();
    }

    public function canSeeShipping(User $u): bool
    {
        return $u->canAccessClearance();
    }

    public function canSeeStock(User $u): bool
    {
        return $u->canAccessErp();
    }

    public function canSeeSalesBreakdown(User $u): bool
    {
        return $u->canAccessAdmin();
    }

    private function scopeNote(User $u): string
    {
        $sids = $u->aiScopeSalesmanIds();

        return $sids === null ? '회사 전체' : ($u->role === '영업' ? '본인 담당 차량만' : '담당 영업 '.count($sids).'명의 차량');
    }

    private function scoped(User $u)
    {
        $sids = $u->aiScopeSalesmanIds();

        return Vehicle::query()->when($sids !== null, fn ($q) => $q->whereIn('salesman_id', $sids));
    }

    /** 'YYYY-MM' 이 아니면 이번 달. */
    private function month(?string $ym): string
    {
        return is_string($ym) && preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $ym) ? $ym : now()->format('Y-m');
    }

    private function year(?int $year): int
    {
        $thisYear = (int) now()->year;

        return $year === null || $year < 2000 || $year > $thisYear + 1 ? $thisYear : $year;
    }

    // ───────────────────────── 1. 정산 현황 ─────────────────────────

    /**
     * 어느 회차(귀속월)를 볼지 — 사람은 귀속월이 아니라 **지급 회차**로 묻는다(jin 2026-12-04 «이번 정산 = 지금 진행 중인 것, 지난 정산 = 지난달 10일에 지급된 것»).
     * 귀속월 M 의 정산은 M+1 월 10일 무렵 월정산으로 나간다. 달 마감 = 그 달 월정산 승인(`SettlementPayoutBatch::isMonthClosed`).
     *   current(기본) = 지금 진행 중인 회차: 지난달 귀속분이 아직 마감 전이면 지난달, 마감됐으면 이번 달(쌓이는 중).
     *   previous      = 직전에 끝난 회차: 월정산이 승인된 달 중 가장 최근.
     *
     * @return array{0:string, 1:string} [귀속월 'Y-m', 고른 이유]
     */
    private function settlementCycle(?string $ym, ?string $which): array
    {
        if (is_string($ym) && preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $ym)) {
            return [$ym, '귀속월을 직접 지정'];
        }
        $prev = now()->startOfMonth()->subMonth()->format('Y-m');
        if ($which === 'previous') {
            $closed = SettlementPayoutBatch::query()->monthly()->where('status', SettlementPayoutBatch::STATUS_APPROVED)->max('month');

            return $closed ? [(string) $closed, '직전에 끝난 회차(월정산이 승인된 가장 최근 달)'] : [$prev, '승인된 월정산이 아직 없어 지난달 귀속분을 보여 줍니다'];
        }

        return SettlementPayoutBatch::isMonthClosed($prev)
            ? [now()->format('Y-m'), '지금 진행 중인 회차 — 지난달 귀속분은 월정산 승인이 끝났고, 이번 달 귀속분이 쌓이는 중']
            : [$prev, '지금 진행 중인 회차 — 지난달 귀속분(아직 월정산 승인 전)'];
    }

    public function settlements(User $u, ?string $ym = null, ?string $which = null): array
    {
        if (! $this->canSeeSettlements($u)) {
            return ['error' => '정산 현황을 볼 권한이 없습니다(ERP 「정산 처리」 화면을 볼 수 있는 사람만 봅니다).'];
        }
        [$ym, $picked] = $this->settlementCycle($ym, $which);
        $batch = SettlementPayoutBatch::query()->monthly()->where('month', $ym)->whereIn('status', [SettlementPayoutBatch::STATUS_PENDING, SettlementPayoutBatch::STATUS_APPROVED])->orderByDesc('id')->first();
        $batchStatus = match ($batch?->status) {
            SettlementPayoutBatch::STATUS_APPROVED => '월정산 승인 완료(지급됨)',
            SettlementPayoutBatch::STATUS_PENDING => '월정산 제출됨 — 결재 진행 중',
            default => '월정산 제출 전',
        };
        // 실지급액은 저장된 칸이 아니라 정산마다 계산하는 값이다 → 한 달치만 불러 더한다(화면과 같은 eager load).
        $rows = Settlement::query()->attributedMonth($ym)->with(['vehicle.finalPayments', 'vehicle.receivableHistories', 'salesman'])->get();
        $groups = ['before_confirm' => ['확정 전(대기 · 계산 중)', ['pending', 'calculating']], 'confirmed' => ['확정(지급 전)', ['confirmed']], 'paid' => ['지급 완료', ['paid']]];
        $byStatus = [];
        foreach ($groups as $key => [$label, $statuses]) {
            $set = $rows->whereIn('settlement_status', $statuses);
            $byStatus[] = ['status' => $label, 'count' => $set->count(), 'payout_krw' => (int) $set->sum(fn (Settlement $s) => (int) $s->actual_payout)];
        }
        $steps = app(WorkDashboardData::class)->settlementSteps();
        $part = fn ($set) => ['count' => $set->count(), 'payout_krw' => (int) $set->sum(fn (Settlement $s) => (int) $s->actual_payout)];

        return [
            'month' => $ym,
            'cycle' => [
                'attributed_month' => $ym,
                'pay_due' => CarbonImmutable::parse($ym.'-01')->addMonth()->format('Y-m').'-10 무렵',
                'payout_batch' => $batchStatus,
                'picked' => $picked,
            ],
            'basis' => [
                'month' => '귀속월(완납한 달) 기준이고, 그 달 정산은 다음 달 10일 무렵 월정산으로 지급됩니다. 답할 때 cycle 을 같이 알려 주세요 — 예: 「11월 귀속분(12월 10일 지급 예정 · 결재 진행 중)」. 「이번 정산」 = 지금 진행 중인 회차, 「지난 정산」 = 직전에 지급이 끝난 회차입니다.',
                'payout_krw' => '그 달 정산 전부의 실지급액(정산액 − 서류비 − 발송비 차감 − 기타공제 + 전월 이월) 합입니다. 확정 전 금액은 값이 바뀔 수 있습니다.',
                'vs_payout_batch' => '월정산으로 실제 제출 · 승인된 총액과는 다릅니다 — 월정산에는 미수 보류 정산(held_by_unpaid)과 지급 대상이 아닌 담당자의 정산(payout_excluded_salesman)이 빠지고, ±조정(이월 · 인센티브 등)이 더해집니다. 제출된 총액은 payout_batches(월정산 내역) 도구로 보세요.',
            ],
            'count_total' => $rows->count(),
            'payout_krw_total' => (int) array_sum(array_column($byStatus, 'payout_krw')),
            'by_status' => $byStatus,
            'in_payout_batch_count' => $rows->whereNotNull('payout_batch_id')->count(),
            'held_by_unpaid' => $part($rows->filter(fn (Settlement $s) => $s->isPayoutHeldByUnpaid())),
            'payout_excluded_salesman' => $part($rows->filter(fn (Settlement $s) => $s->isPayoutExcludedBySalesman())),
            'secondary' => ['waiting_count' => $rows->where('secondary_status', 'pending')->count(), 'closed_count' => $rows->where('secondary_status', 'closed')->count()],
            'backlog_all_months' => [
                'before_confirm_count' => $steps['pending'], 'confirmed_not_submitted_count' => $steps['confirmed'],
                'held_by_unpaid_count' => $steps['held'], 'secondary_waiting_count' => $steps['secondary'],
                'note' => '귀속월과 무관하게 지금 쌓여 있는 건수입니다(업무 대시보드 재무 뷰의 정산 진행줄과 같음). held_by_unpaid = 확정됐지만 차량 미수가 남아 월정산에서 빠지는 것.',
            ],
            'excel' => ExcelSpec::sheet('정산현황', '정산현황', 'by_status', [['status', '상태', 'text'], ['count', '건수', 'num'], ['payout_krw', '실지급액 합(원)', 'num']]),
            'caveats' => ['사람별 지급액 · 마진 · 회사이익은 이 도구에 없습니다 — ERP 정산 처리 · 월정산 화면에서 확인하세요.'],
        ];
    }

    // ───────────────────────── 2. 주간 실적 ─────────────────────────

    public function weekly(User $u, int $weeksAgo = 0): array
    {
        if (! $this->canSeeWeekly($u)) {
            return ['error' => '주간 실적을 볼 권한이 없습니다(대표 주간현황 알림톡 · 관리자 대시보드와 같은 권한입니다).'];
        }
        $weeksAgo = max(0, min(12, $weeksAgo));
        $n = AlimtalkWeeklySummary::numbers($weeksAgo);
        $bySalesman = [];
        foreach ($n['per_salesman'] as $name => $row) {
            $bySalesman[] = ['salesman' => (string) $name, 'sale_count' => $row['cnt'], 'sales_krw' => $row['krw']];
        }

        return [
            'week' => $n['start']->toDateString().' ~ '.$n['end']->toDateString(),
            'basis' => [
                'sales' => '금요일 18시에 나가는 「주간현황」 알림톡과 같은 숫자입니다. 판매일이 그 주(월~일)이고 판매가가 있는 차량의 대수와 판매가 × 판매환율의 합(원화 차는 판매가 그대로). 등록일 · 완납 여부는 보지 않습니다. 매입취소 차도 판매일 · 판매가가 있으면 들어갑니다(월별 판매 통계의 금액과 다른 점). 운임 등 부대 금액은 포함하지 않습니다.',
                'receivable' => '미수는 그 주가 아니라 조회한 지금의 값입니다. 선적 전 미수는 결제대기(유예) 중인 차를 뺀 것입니다.',
            ],
            'sale_count' => $n['sale_count'],
            'sales_krw' => $n['revenue'],
            'by_salesman' => $bySalesman,
            'receivable_now' => ['before_shipping_count' => $n['before_count'], 'before_shipping_krw' => $n['before_krw'], 'after_shipping_count' => $n['after_count'], 'after_shipping_krw' => $n['after_krw']],
            'excel' => ExcelSpec::sheet('주간실적', '주간실적', 'by_salesman', [['salesman', '담당자', 'text'], ['sale_count', '판매 대수', 'num'], ['sales_krw', '판매금액(원)', 'num']]),
            'caveats' => ['이번 주는 오늘까지 입력된 값입니다. 마진 · 정산액은 이 도구에 없습니다.'],
        ];
    }

    // ───────────────────────── 3. 선적 일정 ─────────────────────────

    public function shipping(User $u, int $weeks = 2): array
    {
        if (! $this->canSeeShipping($u)) {
            return ['error' => '선적 일정을 볼 권한이 없습니다(수출통관 · 관리 이상이 봅니다).'];
        }
        $weeks = max(1, min(4, $weeks));
        $sids = $u->aiScopeSalesmanIds();
        $data = app(WorkDashboardData::class);
        $days = [];
        $shipTotal = $etaTotal = 0;
        for ($w = 0; $w < $weeks; $w++) {
            $cal = $data->weekCalendar($sids, CarbonImmutable::now()->addWeeks($w));
            $shipTotal += $cal['ship_total'];
            $etaTotal += $cal['eta_total'];
            foreach ($cal['days'] as $d) {
                $ships = collect($d['ships'])->map(fn ($s) => ['vessel' => (string) ($s['vessel'] ?: '(선박명 없음)'), 'count' => (int) $s['count']])->values()->all();
                if ($ships === [] && $d['eta'] === 0) {
                    continue;
                }
                $days[] = [
                    'date' => $d['date']->toDateString(),
                    'ship_count' => (int) array_sum(array_column($ships, 'count')),
                    'vessels' => implode(' · ', array_map(fn ($s) => $s['vessel'].' '.$s['count'].'대', $ships)),
                    'eta_count' => (int) $d['eta'],
                ];
            }
        }
        $queueLabels = ['deregistration_needed' => '말소 대기', 'export_declaration_upload_needed' => '수출신고서 올릴 차', 'shipping_process_needed' => '반입지 없는 차', 'bl_upload_needed' => 'B/L 올릴 차'];
        $queues = [];
        foreach ($data->documentKanban($sids) as $key => $col) {
            $queues[] = ['queue' => $queueLabels[$key] ?? $key, 'count' => (int) $col['count'], 'oldest_days' => $col['oldest_days']];
        }
        $out = [
            'scope' => $this->scopeNote($u),
            'period' => CarbonImmutable::now()->startOfWeek()->toDateString().' ~ '.CarbonImmutable::now()->addWeeks($weeks - 1)->endOfWeek()->toDateString(),
            'basis' => '업무 대시보드 수출통관 뷰의 「이번 주 선적 · ETA 달력」과 같은 숫자입니다(매입취소 차 제외). ship_count = 선적일이 그 날인 차, eta_count = 도착 예정일이 그 날인 차. 일정이 없는 날은 줄이 없습니다.',
            'ship_total' => $shipTotal,
            'eta_total' => $etaTotal,
            'days' => $days,
            'document_queues' => $queues,
            'excel' => ExcelSpec::sheet('선적일정', '선적일정', 'days', [['date', '날짜', 'date'], ['ship_count', '선적 대수', 'num'], ['vessels', '선박', 'text'], ['eta_count', 'ETA 대수', 'num']]),
            'caveats' => ['차량별 목록은 ERP 차량 관리에서 선적일로 걸러 보세요. 차 한 대는 「차량 조회」 도구로 볼 수 있습니다.'],
        ];
        if ($sids === null) {   // 선적요청 화면은 담당 범위로 거르지 않는다 → 전체를 보는 사람에게만 싣는다
            $out['shipping_requests_open'] = [
                'requested_count' => ShippingRequest::query()->where('status', ShippingRequest::STATUS_REQUESTED)->count(),
                'in_progress_count' => ShippingRequest::query()->where('status', ShippingRequest::STATUS_IN_PROGRESS)->count(),
                'note' => '선적요청 묶음 수(요청 · 진행중). 완료 · 취소는 뺐습니다.',
            ];
        }

        return $out;
    }

    // ───────────────────────── 4. 재고 현황 ─────────────────────────

    public function stock(User $u): array
    {
        if (! $this->canSeeStock($u)) {
            return ['error' => '재고 현황을 볼 권한이 없습니다(ERP 를 쓰는 계정만 봅니다).'];
        }
        $sum = fn ($q) => ['count' => (clone $q)->count(), 'purchase_krw' => (int) round((float) (clone $q)->sum('purchase_price'))];
        $general = $this->scoped($u)->generalStock();
        $byLocation = $this->scoped($u)->inStock()->selectRaw('stock_location, COUNT(*) as cnt, COALESCE(SUM(purchase_price), 0) as amount')->groupBy('stock_location')->toBase()->get()
            ->map(fn ($r) => ['location' => (string) ($r->stock_location ?: '(미지정)'), 'count' => (int) $r->cnt, 'purchase_krw' => (int) round((float) $r->amount)])
            ->sortByDesc('count')->values()->all();
        $perSalesman = (clone $general)->selectRaw('salesman_id, COUNT(*) as cnt, COALESCE(SUM(purchase_price), 0) as amount')->groupBy('salesman_id')->toBase()->get();
        $names = Salesman::whereIn('id', $perSalesman->pluck('salesman_id')->filter()->all())->pluck('name', 'id');
        $generalBySalesman = $perSalesman->map(fn ($r) => ['salesman' => $r->salesman_id ? (string) ($names[$r->salesman_id] ?? '(삭제된 담당자)') : '(미배정)',
            'count' => (int) $r->cnt, 'purchase_krw' => (int) round((float) $r->amount)])->sortByDesc('purchase_krw')->values()->all();

        return [
            'scope' => $this->scopeNote($u),
            'basis' => '재고관리 화면과 같은 기준입니다. 재고 = 매입 대금을 다 치렀고 아직 나가지 않은 차(매입취소 · 거래완료 제외). 일반재고 = 재고 중 바이어도 판매가도 없는 차, 선적 전 재고 = 바이어가 있거나 판매가가 있는 차. 지급대기 = 매입 대금이 남은 차(재고에 안 들어갑니다). 금액 = 매입가 합.',
            'in_stock' => $sum($this->scoped($u)->inStock()),
            'general_stock' => $sum($general),
            'pre_shipping_stock' => $sum($this->scoped($u)->preShippingStock()),
            'general_stock_over_'.Vehicle::GENERAL_STOCK_SELL_MONTHS.'_months_count' => $this->scoped($u)->generalStockOverAge()->count(),
            'awaiting_purchase_payment' => $sum($this->scoped($u)->awaitingPurchasePayment()),
            'by_location' => $byLocation,
            'general_stock_by_salesman' => $generalBySalesman,
            'general_stock_cap_per_person_krw' => Vehicle::GENERAL_STOCK_PRICE_CAP,
            'excel' => [
                'by_location' => ExcelSpec::sheet('재고_보관위치별', '재고현황', 'by_location', [['location', '보관위치', 'text'], ['count', '대수', 'num'], ['purchase_krw', '매입가 합(원)', 'num']]),
                'general_stock_by_salesman' => ExcelSpec::sheet('일반재고_담당자별', '일반재고', 'general_stock_by_salesman', [['salesman', '담당자', 'text'], ['count', '대수', 'num'], ['purchase_krw', '매입가 합(원)', 'num']]),
            ],
        ];
    }

    // ───────────────────────── 5. 진행 단계 분포 ─────────────────────────

    public function progress(User $u): array
    {
        if (! $this->canSeeStock($u)) {
            return ['error' => '진행 단계 분포를 볼 권한이 없습니다(ERP 를 쓰는 계정만 봅니다).'];
        }
        $sids = $u->aiScopeSalesmanIds();
        $data = app(WorkDashboardData::class);
        $counts = $data->progressCounts($sids);
        $stages = [];
        foreach (self::STAGE_ORDER as $stage) {
            $stages[] = ['stage' => $stage, 'count' => (int) ($counts[$stage] ?? 0)];
            unset($counts[$stage]);
        }
        foreach ($counts as $stage => $cnt) {   // 목록 밖 값(빈 값 등)도 빼지 않는다 — 합이 총 대수와 맞아야 한다
            $stages[] = ['stage' => (string) $stage === '' ? '(단계 미계산)' : (string) $stage, 'count' => (int) $cnt];
        }
        $total = (int) array_sum(array_column($stages, 'count'));
        $done = (int) (collect($stages)->firstWhere('stage', '거래완료')['count'] ?? 0);

        return [
            'scope' => $this->scopeNote($u),
            'basis' => '업무 대시보드 맨 아래 「진행 단계」 줄과 같은 숫자입니다(매입취소 차 제외). 한 차는 한 단계에만 셉니다 — 차량 관리 목록의 「매입중」 필터는 매입 잔금이 남은 차를 전부 보여 주어 이 숫자보다 많습니다.',
            'total' => $total,
            'in_progress' => $total - $done,
            'stages' => $stages,
            'stuck_count' => $data->stuckCount($sids),
            'stuck_basis' => '오래 멈춘 차 줄 수(통관 정체 · 말소 기한 · 오래된 미수 · ETA 없음 — 업무 대시보드 업무관리자 뷰와 같은 기준). 한 차가 두 곳에 걸리면 두 줄로 셉니다.',
            'excel' => ExcelSpec::sheet('진행단계', '진행단계', 'stages', [['stage', '진행 단계', 'text'], ['count', '대수', 'num']]),
        ];
    }

    // ───────────────────────── 6 · 8. 바이어별 · 도착지별 판매 ─────────────────────────

    /** @return array{0:string, 1:string, 2:string} [from, to, 표시] */
    private function period(?int $year, ?int $month): array
    {
        $year = $this->year($year);
        if ($month !== null && $month >= 1 && $month <= 12) {
            $from = CarbonImmutable::create($year, $month, 1);

            return [$from->toDateString(), $from->endOfMonth()->toDateString(), $from->format('Y-m')];
        }

        return ["{$year}-01-01", "{$year}-12-31", (string) $year];
    }

    private const SALES_BASIS = '판매일이 기간 안이고 판매가가 있는 차량(매입취소 제외)의 대수와 판매가 × 판매환율의 합(원화 차는 판매가 그대로 · 환율이 없는 외화 차는 0 원). 「월별 판매 통계」의 판매금액과 같은 기준이라 합계가 서로 맞습니다. 운임 · 커미션 등 부대 금액은 포함하지 않습니다.';

    /**
     * @param  array<int|string, array{count:int, total_krw:int}>  $agg  이름 => 집계
     * @return array{0: list<array{name:string, sale_count:int, sales_krw:int, share_pct:float}>, 1: array{count:int, total_krw:int}}
     */
    private function ranked(array $agg, int $limit): array
    {
        uasort($agg, fn ($a, $b) => $b['total_krw'] <=> $a['total_krw']);
        $total = ['count' => (int) array_sum(array_column($agg, 'count')), 'total_krw' => (int) array_sum(array_column($agg, 'total_krw'))];
        $rows = [];
        foreach (array_slice($agg, 0, $limit, true) as $name => $a) {
            $rows[] = ['name' => (string) $name, 'sale_count' => $a['count'], 'sales_krw' => $a['total_krw'],
                'share_pct' => $total['total_krw'] > 0 ? round($a['total_krw'] / $total['total_krw'] * 100, 1) : 0.0];
        }

        return [$rows, $total];
    }

    public function salesByBuyer(User $u, ?int $year = null, ?int $month = null, int $limit = 20): array
    {
        if (! $this->canSeeSalesBreakdown($u)) {
            return ['error' => '바이어별 판매 통계를 볼 권한이 없습니다(업무관리자 이상이 봅니다).'];
        }
        [$from, $to, $label] = $this->period($year, $month);
        $limit = max(1, min(50, $limit));
        $raw = MonthlySalesStats::salesGrouped('buyer_id', $from, $to);
        $names = Buyer::withTrashed()->whereIn('id', array_keys($raw))->pluck('name', 'id');
        $agg = [];
        foreach ($raw as $id => $a) {
            $name = $id === 0 ? '(바이어 미지정)' : (string) ($names[$id] ?? '(삭제된 바이어 #'.$id.')');
            $agg[$name] = ['count' => ($agg[$name]['count'] ?? 0) + $a['count'], 'total_krw' => ($agg[$name]['total_krw'] ?? 0) + $a['total_krw']];
        }
        [$rows, $total] = $this->ranked($agg, $limit);

        return [
            'period' => $label,
            'basis' => self::SALES_BASIS.' 바이어 = 차량의 판매 바이어.',
            'buyer_count' => count($agg),
            'sale_count_total' => $total['count'],
            'sales_krw_total' => $total['total_krw'],
            'shown' => count($rows),
            'by_buyer' => array_map(fn ($r) => ['buyer' => $r['name'], 'sale_count' => $r['sale_count'], 'sales_krw' => $r['sales_krw'], 'share_pct' => $r['share_pct']], $rows),
            'excel' => ExcelSpec::sheet('바이어별판매', '바이어별판매', 'by_buyer', [['buyer', '바이어', 'text'], ['sale_count', '판매 대수', 'num'], ['sales_krw', '판매금액(원)', 'num'], ['share_pct', '비중(%)', 'num']]),
            'caveats' => ['합계(sale_count_total · sales_krw_total)는 보여 준 줄만이 아니라 기간 전체입니다. 미수 금액은 「미수 요약」 도구에 있습니다. 마진은 이 도구에 없습니다.'],
        ];
    }

    public function salesByDestination(User $u, ?int $year = null, ?int $month = null): array
    {
        if (! $this->canSeeSalesBreakdown($u)) {
            return ['error' => '도착지별 판매 통계를 볼 권한이 없습니다(업무관리자 이상이 봅니다).'];
        }
        [$from, $to, $label] = $this->period($year, $month);

        $byPortRaw = MonthlySalesStats::salesGrouped('discharge_port_id', $from, $to);
        $ports = Port::whereIn('id', array_keys($byPortRaw))->pluck('name', 'id');
        $portAgg = [];
        foreach ($byPortRaw as $id => $a) {
            $name = $id === 0 ? '(도착항 미입력)' : (string) ($ports[$id] ?? '(삭제된 항구 #'.$id.')');
            $portAgg[$name] = ['count' => ($portAgg[$name]['count'] ?? 0) + $a['count'], 'total_krw' => ($portAgg[$name]['total_krw'] ?? 0) + $a['total_krw']];
        }
        [$portRows, $total] = $this->ranked($portAgg, 100);

        $byBuyerRaw = MonthlySalesStats::salesGrouped('buyer_id', $from, $to);
        $buyerCountry = Buyer::withTrashed()->with('country:id,name')->whereIn('id', array_keys($byBuyerRaw))->get(['id', 'country_id'])
            ->mapWithKeys(fn (Buyer $b) => [$b->id => $b->country?->name]);
        $countryAgg = [];
        foreach ($byBuyerRaw as $id => $a) {
            $name = $id === 0 ? '(바이어 미지정)' : (string) (($buyerCountry[$id] ?? null) ?: '(국가 미입력)');
            $countryAgg[$name] = ['count' => ($countryAgg[$name]['count'] ?? 0) + $a['count'], 'total_krw' => ($countryAgg[$name]['total_krw'] ?? 0) + $a['total_krw']];
        }
        [$countryRows] = $this->ranked($countryAgg, 100);
        $shape = fn (string $key) => fn ($r) => [$key => $r['name'], 'sale_count' => $r['sale_count'], 'sales_krw' => $r['sales_krw'], 'share_pct' => $r['share_pct']];

        return [
            'period' => $label,
            'basis' => self::SALES_BASIS.' by_country = 판매 바이어의 국가, by_discharge_port = 차량에 입력한 도착항(안 넣은 차는 「도착항 미입력」으로 모읍니다). 두 표의 합계는 같습니다.',
            'sale_count_total' => $total['count'],
            'sales_krw_total' => $total['total_krw'],
            'by_country' => array_map($shape('country'), $countryRows),
            'by_discharge_port' => array_map($shape('port'), $portRows),
            'excel' => [
                'by_country' => ExcelSpec::sheet('국가별판매', '국가별판매', 'by_country', [['country', '국가', 'text'], ['sale_count', '판매 대수', 'num'], ['sales_krw', '판매금액(원)', 'num'], ['share_pct', '비중(%)', 'num']]),
                'by_discharge_port' => ExcelSpec::sheet('도착항별판매', '도착항별판매', 'by_discharge_port', [['port', '도착항', 'text'], ['sale_count', '판매 대수', 'num'], ['sales_krw', '판매금액(원)', 'num'], ['share_pct', '비중(%)', 'num']]),
            ],
            'caveats' => ['마진은 이 도구에 없습니다.'],
        ];
    }

    // ───────────────────────── 7. 월별 매입 통계 ─────────────────────────

    public function purchaseMonthly(User $u, ?int $year = null): array
    {
        if (! $this->canSeeSalesBreakdown($u)) {
            return ['error' => '월별 매입 통계를 볼 권한이 없습니다(업무관리자 이상이 봅니다).'];
        }
        $year = $this->year($year);
        $counts = MonthlySalesStats::monthly($year, null)['counts']['purchase'];
        $krw = MonthlySalesStats::purchaseKrwByMonth($year);
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $months[] = ['month' => sprintf('%04d-%02d', $year, $i + 1), 'purchase_count' => $counts[$i], 'purchase_krw' => $krw['krw'][$i]];
        }
        $money = app(WorkDashboardData::class)->moneyOverview(null);

        return [
            'year' => $year,
            'basis' => [
                'purchase' => '매입일이 그 달인 차량의 대수와 매입가 합입니다(「월별 판매 통계」의 매입 대수와 같은 기준 — 매입취소 차도 들어갑니다). 매도비 · 부대 비용은 포함하지 않습니다.',
                'unpaid_now' => '매입 미지급은 그 해가 아니라 조회한 지금의 값입니다(매입가 + 매도비 − 오늘까지 확정된 지급). 업무 대시보드 재무 뷰의 「줄 돈」과 같습니다.',
            ],
            'months' => $months,
            'purchase_count_total' => (int) array_sum($counts),
            'purchase_krw_total' => (int) array_sum($krw['krw']),
            'cancelled_in_total' => ['count' => $krw['cancelled_count'], 'purchase_krw' => $krw['cancelled_krw'], 'note' => '위 합계에 들어 있는 매입취소 차'],
            'unpaid_now' => ['count' => $money['payable_count'], 'unpaid_krw' => $money['payable_krw'], 'due_this_week_count' => $money['payable_week_count']],
            'excel' => ExcelSpec::sheet('월별매입통계', '월별매입통계', 'months', [['month', '월', 'text'], ['purchase_count', '매입 대수', 'num'], ['purchase_krw', '매입금액(원)', 'num']]),
            'caveats' => ['아직 오지 않은 달은 0 입니다. 이번 달은 오늘까지 입력된 값입니다.'],
        ];
    }
}
