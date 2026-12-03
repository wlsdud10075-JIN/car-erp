<?php

use App\Models\Buyer;
use App\Models\ForwardingCompany;
use App\Models\Salesman;
use App\Models\Settlement;
use App\Models\SettlementPayoutAdjustment;
use App\Models\SettlementPayoutBatch;
use App\Models\Vehicle;
use App\Services\CapitalStatusService;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Layout('components.layouts.app')] class extends Component
{
    #[Url] public string $dateFrom = '';
    #[Url] public string $dateTo = '';

    // ⚡ 집계 캐시 (jin 2026-09-22) — 운영 ssancarerp 문서 요청 10초 · 30초 poll 마다 반복.
    //   정산 986행의 마진 사슬을 매 렌더마다 다시 계산하는 게 남은 비용이라, 집계 결과를 **사용자·스코프·기간별로**
    //   짧게(기본 60초) 캐시한다. poll 은 캐시를 읽고, [조회] 는 salt 를 올려 항상 새로 계산한다.
    //   숫자는 안 바뀐다 — 최대 TTL 만큼 늦게 보일 뿐. TTL = services.admin_dashboard.cache_seconds (테스트 0).
    public int $cacheSalt = 0;

    private function remembered(string $name, \Closure $fn): array
    {
        $ttl = (int) config('services.admin_dashboard.cache_seconds', 60);
        if ($ttl <= 0) {
            return $fn();
        }
        $key = 'admin-dash:'.$name.':'.md5(json_encode([
            config('company.template_set'), auth()->id(), $this->managerScopeSalesmanIds(),
            $this->dateFrom, $this->dateTo, $this->dateType, $this->cacheSalt,
        ]));

        return Cache::remember($key, $ttl, $fn);
    }

    // 큐 4 8-1 — 기준일 컬럼 전환. UI 라벨: 매입일/판매일/선적일/거래완료일.
    // 'completed'는 정식 거래완료일 컬럼이 없어 B/L 발행일(bl_issue_date)로 임시 매핑.
    // TODO: 추후 transaction_completed_at 컬럼 도입 시 매핑 변경.
    #[Url] public string $dateType = 'purchase';

    /**
     * 🔀 2026-10-17 (jin 「적용해줘」) — 기준일 선택기를 없애고 **탭이 기준일을 정한다**(목업 admin-dashboard-appcss.html).
     *   영업 = 판매일 · 수출통관 = 선적일(통관완료 날짜 컬럼이 없다 — 체크 플래그뿐) · 재무 = 정산 지급일(companyProfit 이 paid_at 으로 따로 센다,
     *   차량 기준 KPI 는 거래완료일) · 채권 = 기간 무관(receivableKpis). 기간 선택(이번달·전월·올해·직접)과 [조회]는 그대로.
     *   `dateType` 프로퍼티는 남긴다 — URL(`?dateType=`)·테스트가 직접 넣고, 탭을 바꾸면 여기서 덮는다.
     */
    #[Url] public string $tab = 'sales';

    public const TAB_DATE_TYPE = ['sales' => 'sale', 'clearance' => 'shipping', 'settlement' => 'completed', 'receivable' => 'purchase'];

    public function updatedTab(): void
    {
        if (! isset(self::TAB_DATE_TYPE[$this->tab])) {
            $this->tab = 'sales';
        }
        $this->dateType = self::TAB_DATE_TYPE[$this->tab];
        // 탭마다 기준일이 다르므로 다시 센다 — 단 **캐시 salt 는 안 올린다**(remembered 키에 dateType 이 들어 있어
        // 새 탭 = 새 키, 되돌아온 탭 = 히트). salt 를 올리면 탭 클릭마다 회사이익 10초(ssancarerp)를 다시 돈다.
        unset($this->kpis, $this->monthlyChartData, $this->salesmanPerformance, $this->settlementKpis, $this->receivableKpis, $this->clearanceKpis);
        $this->dispatch('charts-refresh', data: [
            'monthly' => $this->monthlyChartData,
            'salesman' => $this->salesmanPerformance,
            'settlement' => $this->settlementKpis,
        ]);
    }

    /** 자금추이 집계 단위 (jin 2026-07-25): day 일 / week 주 / month 월 / year 년. */
    #[Url] public string $trendGrain = 'day';

    public function setTrendGrain(string $grain): void
    {
        $this->trendGrain = in_array($grain, ['day', 'week', 'month', 'year'], true) ? $grain : 'day';
        unset($this->capitalTrend);
    }

    /** 기준일 코드 → DB 컬럼 매핑 (kpis·차트 공용) */
    private const DATE_COLUMN_MAP = [
        'purchase'  => 'purchase_date',
        'sale'      => 'sale_date',
        'shipping'  => 'shipping_date',
        'completed' => 'bl_issue_date',  // 임시 매핑
    ];

    public function mount(): void
    {
        $this->dateFrom = $this->dateFrom ?: now()->subMonths(2)->format('Y-m-d');
        $this->dateTo = $this->dateTo ?: now()->format('Y-m-d');
        // 탭이 기준일을 정한다(10-17). URL 에 dateType 을 직접 실은 경우(옛 링크·테스트)는 그 값을 존중한다.
        if (isset(self::TAB_DATE_TYPE[$this->tab]) && ! request()->has('dateType')) {
            $this->dateType = self::TAB_DATE_TYPE[$this->tab];
        }
    }

    private function dateColumn(): string
    {
        return self::DATE_COLUMN_MAP[$this->dateType] ?? 'purchase_date';
    }

    /**
     * 큐 4 8-1 — 빠른 범위 선택 (이번달/전월/올해/전년도).
     * 조회 버튼 패턴과 분리 — 빠른 선택 클릭 시 dateFrom/dateTo만 갱신하고,
     * 사용자가 다시 조회 버튼을 눌러야 kpis 재계산. (자동 fetch 시 풀스캔 부담 회피)
     */
    public function setQuickRange(string $range): void
    {
        $now = now();
        [$from, $to] = match ($range) {
            'this_month'  => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
            'last_month'  => [$now->copy()->subMonth()->startOfMonth(), $now->copy()->subMonth()->endOfMonth()],
            'this_year'   => [$now->copy()->startOfYear(), $now->copy()->endOfYear()],
            'last_year'   => [$now->copy()->subYear()->startOfYear(), $now->copy()->subYear()->endOfYear()],
            default       => [$now->copy()->subMonths(2), $now->copy()],
        };
        $this->dateFrom = $from->format('Y-m-d');
        $this->dateTo = $to->format('Y-m-d');
    }

    /**
     * 회의확장씬 #11 (2026-05-22) — [관리] 본인 담당 영업의 salesman.id 배열.
     * dashboard query 들이 manager scoping 적용 시 사용.
     *
     * @return array<int>|null  null = 분기 X (admin/super/일반 영업).
     *                          빈 배열 = subordinates 0명 → whereIn([]) 빈 결과 (의도).
     *                          배열 = subordinates 의 Salesman.id.
     */
    private function managerScopeSalesmanIds(): ?array
    {
        $user = auth()->user();
        // 업무관리자(manager)는 admin 등가 전체 스코프 → team 스코프 아님(null=전체).
        if (! $user || $user->isAdmin() || $user->isManager() || $user->role !== '관리') {
            return null;
        }

        return $user->getSubordinateSalesmanIds();
    }

    /** 대표에게 보낼 자금 보고 링크(서명·만료). 버튼 누르면 채워진다. */
    public string $reportLink = '';

    /**
     * 자금 보고 링크 발급 (안건4 3단계) — 로그인 없이 열리는 서명 링크.
     *   ⚠️ 회사 재무 전부가 담긴 화면이라 canViewCapital(super/대표)만 발급할 수 있고 만료를 건다.
     */
    /**
     * 통장잔액은 그대로 두고 ERP 값(재고·미수·미지급·가수금)만 다시 계산 (jin 2026-07-31).
     *
     * 스냅샷은 "그 시점 값을 박는" 구조라, 가수금 성격을 바꾸거나 차량을 고쳐도 자금현황이 그대로다.
     * 그때마다 잔액을 다시 치게 하면 번거롭고 잘못 치면 잔액이 틀어진다.
     * 잔고 기입은 업무 대시보드, **보는 건 여기**라서 버튼도 여기 둔다.
     */
    public function recaptureCash(): void
    {
        $user = auth()->user();
        abort_unless($user?->canEnterCashBalance(), 403);

        $svc = app(CapitalStatusService::class);
        $latest = $svc->latest();
        if (! $latest) {
            $this->dispatch('notify', message: __('cash.recapture_no_data'), type: 'error');

            return;
        }

        // 최신 스냅샷 날짜 기준으로 재계산 — 오늘 잔액을 아직 안 넣었어도 마지막 기록을 갱신한다.
        $svc->recapture($user, substr((string) $latest->snapshot_date, 0, 10));
        unset($this->capitalStatus, $this->capitalTrend);
        $this->dispatch('notify', message: __('cash.recapture_done'), type: 'success');
    }

    public function copyReportLink(): void
    {
        abort_unless(auth()->user()?->canViewCapital(), 403);

        $svc = app(CapitalStatusService::class);
        $snap = $svc->latest();
        if (! $snap) {
            return;
        }

        $this->reportLink = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'capital.report',
            now()->addDays(\App\Http\Controllers\CapitalReportController::LINK_TTL_DAYS),
            ['date' => $snap->snapshot_date->format('Y-m-d')],
        );
    }

    /**
     * 자금 현황 (jin 2026-07-23) — super/대표만. 통장현금(수동)+재고·미수·미지급(ERP)+원금 → 손익.
     *   최신 CashSnapshot 기준. 통장 미입력이면 has_data=false.
     */
    #[Computed]
    public function capitalStatus(): array
    {
        if (! auth()->user()->canViewCapital()) {
            return ['has_data' => false, 'denied' => true];
        }
        $svc = app(CapitalStatusService::class);

        return $svc->derive($svc->latest());
    }

    /** 자금 추이 (스냅샷 시계열) — 차트용. */
    #[Computed]
    public function capitalTrend(): array
    {
        if (! auth()->user()->canViewCapital()) {
            return [];
        }
        $svc = app(CapitalStatusService::class);
        $principal = $svc->principal();

        return $svc->history(120, $this->trendGrain)->map(function ($s) use ($svc, $principal) {
            // 공식을 여기에 다시 쓰지 말 것 — derive() 가 단일 출처다.
            //   (2026-07-31 이전엔 여기서 따로 계산해, 선수금 차감이 추가됐을 때 카드와 그래프가 어긋났다.)
            //   $principal 을 넘겨 Setting 조회가 스냅샷 수만큼 반복되지 않게 한다.
            $d = $svc->derive($s, $principal);
            $date = $s->snapshot_date;

            return [
                'date' => $date->format('Y-m-d'),
                'label' => match ($this->trendGrain) {   // 축·툴팁 표시용 라벨(집계 단위별)
                    'year'  => $date->format('Y'),
                    'month' => $date->format('Y-m'),
                    default => $date->format('Y-m-d'),
                },
                'cash' => $s->cash_krw,
                'liquidation' => $d['liquidation_krw'],
                'working' => $d['working_capital_krw'],
                'profit' => $d['profit_krw'],
            ];
        })->values()->all();
    }

    /**
     * 매출/KPI 전용 — 채권 위젯은 의도적으로 제외 (CLAUDE.md 9단계 결정사항 #4).
     * 채권 정보는 /erp/receivables에서 별도 관리.
     */
    #[Computed]
    public function kpis(): array
    {
        return $this->remembered('kpis', fn () => $this->computeKpis());
    }

    private function computeKpis(): array
    {
        $col = $this->dateColumn();
        $ids = $this->managerScopeSalesmanIds();
        $base = Vehicle::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('salesman_id', $ids))
            ->when($this->dateFrom, fn ($q) => $q->where($col, '>=', $this->dateFrom))
            ->when($this->dateTo, fn ($q) => $q->where($col, '<=', $this->dateTo));

        $vehiclesInRange = (clone $base)->count();
        $purchaseTotal = (int) (clone $base)->sum('purchase_price');

        // 판매가 KRW 환산 합계 (발생주의 — 판매 등록 총액)
        // 매입취소 제외 (jin 2026-07-18) — 취소차의 sale_price 는 위약금이라 판매실적(매출·판매량)에서 뺀다.
        //   (현금회수·미수·채권은 위약금도 실제 돈이라 포함 유지 — 아래 별도.)
        $salesBase = fn () => (clone $base)->where('sale_price', '>', 0)->where('cancel_status', Vehicle::CANCEL_NONE);
        $saleKrw = $salesBase()->get()->sum(function ($v) {
            return $v->currency === 'KRW' ? $v->sale_price : $v->sale_price * ($v->exchange_rate ?: 0);
        });
        $saleCount = $salesBase()->count();

        // 새회의.txt #7 + 3-B (2026-05-23) — 발생 매출 vs 현금 회수 분리.
        // 현금 회수 = sale_received_krw_accumulated accessor 합 (row 별 환율 합산, SKILLS §13)
        // 미수금 = sale_unpaid_amount_krw_cache 컬럼 합 (Vehicle saving 훅 자동 갱신)
        // 🚨 `sale_received_krw_accumulated` 는 차량마다 **잔금·회수이력을 읽는다** — 같이 싣지 않으면
        //    대상 차량 수만큼 쿼리가 붙는다. 실측(ssancarerp) 기본 2개월 321대 = 643쿼리/532ms,
        //    기간을 전체로 넓히면 3,837대 = 7,675쿼리/6.1초. 싣고 나면 각각 3쿼리/59ms · 3쿼리/677ms.
        $cashReceivedKrw = (clone $base)->where('sale_price', '>', 0)
            ->with(['finalPayments', 'receivableHistories'])
            ->get()->sum(function ($v) {
                return (int) $v->sale_received_krw_accumulated;
            });
        // 결제대기(grace) 제외 — 판매일+10일 미경과 선적전 미수는 아직 채권 아님 (jin 2026-07-06).
        //   발생 매출(saleKrw)·현금 회수는 grace 포함 유지(grace 도 실제 판매). 미수금 KPI 만 제외.
        $unpaidKrw = (int) (clone $base)->where('sale_price', '>', 0)->excludeReceivableGrace()->sum('sale_unpaid_amount_krw_cache');

        // 큐 16 — by_channel 집계 제거 (채널 단일).
        $byProgress = (clone $base)
            ->where('cancel_status', Vehicle::CANCEL_NONE)   // 매입취소 제외 — 파이프라인 오염 방지 (jin 2026-07-18)
            ->selectRaw('progress_status_cache, COUNT(*) as cnt')
            ->groupBy('progress_status_cache')
            ->pluck('cnt', 'progress_status_cache')
            ->toArray();

        return [
            'vehicles' => $vehiclesInRange,
            'purchase_total' => $purchaseTotal,
            'sale_total_krw' => (int) $saleKrw,
            'sale_count' => $saleCount,
            'cash_received_krw' => (int) $cashReceivedKrw,
            'unpaid_krw' => $unpaidKrw,
            'by_progress' => $byProgress,
        ];
    }

    /**
     * 조회 버튼 — deferred wire:model로 받은 dateFrom/dateTo를 적용해
     * Computed `kpis` 캐시를 무효화. wire:model.live였을 때 매 keystroke마다
     * Vehicle 풀스캔 + KRW 환산 SUM이 돌던 부담 제거.
     */
    public function applyFilters(): void
    {
        $this->cacheSalt++;   // [조회] 는 캐시를 안 탄다 — 새 salt = 새 키
        unset(
            $this->kpis,
            $this->monthlyChartData,
            $this->salesmanPerformance,
            $this->settlementKpis,
            $this->receivableKpis,
            $this->clearanceKpis,
        );
        // 차트는 Alpine 인스턴스라 Livewire reactivity로 자동 갱신 안 됨 — 이벤트로 데이터 푸시.
        $this->dispatch('charts-refresh', data: [
            'monthly' => $this->monthlyChartData,
            'salesman' => $this->salesmanPerformance,
            'settlement' => $this->settlementKpis,
        ]);
    }

    /**
     * 큐 4 8-2 — 연간 월별 차트 데이터.
     * X축: 1~12월 (dateFrom의 year 기준 — 사용자가 다른 해를 보려면 dateFrom 변경).
     * dateType 무관 — 매입/판매/거래완료(B/L 발행) 각 컬럼별로 월 분포 + 판매가 KRW 합계.
     *
     * SQLite/MySQL 양쪽에서 동작하도록 PHP-side 그룹핑 사용 (whereYear는 grammar
     * 자동 변환되지만 selectRaw MONTH()는 dialect 종속).
     */
    #[Computed]
    public function monthlyChartData(): array
    {
        return $this->remembered('monthlyChartData', fn () => $this->computeMonthlyChartData());
    }

    private function computeMonthlyChartData(): array
    {
        $year = $this->dateFrom ? (int) substr($this->dateFrom, 0, 4) : now()->year;
        $ids = $this->managerScopeSalesmanIds();

        $countByMonth = function (string $column) use ($year, $ids): array {
            $buckets = array_fill(1, 12, 0);
            // ⚡ 모델 청크 + Carbon 캐스팅 대신 날짜 문자열만 뽑는다 — 4,700대 × 3열이면 1.1초 → 수십 ms.
            //    드라이버 무관(SQLite 테스트 · MySQL 운영): 'YYYY-MM-DD…' 의 6~7번째 글자가 월이다.
            $dates = Vehicle::query()
                ->when($ids !== null, fn ($q) => $q->whereIn('salesman_id', $ids))
                ->whereYear($column, $year)
                ->whereNotNull($column)
                ->toBase()
                ->pluck($column);
            foreach ($dates as $d) {
                $m = (int) substr((string) $d, 5, 2);
                if ($m >= 1 && $m <= 12) {
                    $buckets[$m]++;
                }
            }

            return array_values($buckets);
        };

        // 판매가 KRW 환산 합계 — currency=KRW면 sale_price, 외화면 sale_price * exchange_rate.
        // 환율 NULL/0이면 KRW 환산 불가 → 합계에서 제외 (큐 2.5 C1과 동일 정책).
        $salesBuckets = array_fill(1, 12, 0);
        Vehicle::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('salesman_id', $ids))
            ->whereYear('sale_date', $year)
            ->whereNotNull('sale_date')
            ->where('sale_price', '>', 0)
            ->where('cancel_status', Vehicle::CANCEL_NONE)   // 매입취소 제외 — 판매실적 오염 방지 (jin 2026-07-18)
            ->select('sale_date', 'sale_price', 'currency', 'exchange_rate')
            ->toBase()
            ->orderBy('sale_date')
            ->chunk(1000, function ($rows) use (&$salesBuckets) {
                // ⚡ toBase() — 모델 hydration 과 Carbon 캐스팅 없이 월은 문자열에서 자른다(값은 같다).
                foreach ($rows as $r) {
                    $m = (int) substr((string) $r->sale_date, 5, 2);
                    if ($m < 1 || $m > 12) {
                        continue;
                    }
                    $krw = $r->currency === 'KRW'
                        ? (int) $r->sale_price
                        : ($r->exchange_rate > 0 ? (int) ($r->sale_price * $r->exchange_rate) : 0);
                    $salesBuckets[$m] += $krw;
                }
            });

        return [
            'year' => $year,
            'labels' => array_values(__('admin_dash.month_labels')),
            'counts' => [
                'purchase'  => $countByMonth('purchase_date'),
                'sale'      => $countByMonth('sale_date'),
                'completed' => $countByMonth('bl_issue_date'),  // TODO: 정식 거래완료일 컬럼 도입 시 교체
            ],
            'sales_krw' => array_values($salesBuckets),
        ];
    }

    /**
     * 큐 4 8-3 — 담당자별 판매 성과 (상위 10명).
     * dateType 컬럼 기준 in-range + sale_price > 0인 차량을 salesman_id로 집계.
     * salesman_id NULL은 제외 (담당자 미지정은 통계 노이즈).
     */
    #[Computed]
    public function salesmanPerformance(): array
    {
        return $this->remembered('salesmanPerformance', fn () => $this->computeSalesmanPerformance());
    }

    private function computeSalesmanPerformance(): array
    {
        $col = $this->dateColumn();
        $ids = $this->managerScopeSalesmanIds();
        $aggregates = [];  // salesman_id => ['count' => N, 'total_krw' => N]

        Vehicle::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('salesman_id', $ids))
            ->when($this->dateFrom, fn ($q) => $q->where($col, '>=', $this->dateFrom))
            ->when($this->dateTo, fn ($q) => $q->where($col, '<=', $this->dateTo))
            ->whereNotNull('salesman_id')
            ->where('sale_price', '>', 0)
            ->where('cancel_status', Vehicle::CANCEL_NONE)   // 매입취소 제외 — 인원별 판매실적 오염 방지 (jin 2026-07-18)
            ->select('salesman_id', 'sale_price', 'currency', 'exchange_rate')
            ->chunk(1000, function ($rows) use (&$aggregates) {
                foreach ($rows as $r) {
                    $krw = $r->currency === 'KRW'
                        ? (int) $r->sale_price
                        : ($r->exchange_rate > 0 ? (int) ($r->sale_price * $r->exchange_rate) : 0);
                    $id = $r->salesman_id;
                    if (! isset($aggregates[$id])) {
                        $aggregates[$id] = ['count' => 0, 'total_krw' => 0];
                    }
                    $aggregates[$id]['count']++;
                    $aggregates[$id]['total_krw'] += $krw;
                }
            });

        // 판매금액 기준 상위 10명
        uasort($aggregates, fn ($a, $b) => $b['total_krw'] <=> $a['total_krw']);
        $topIds = array_slice(array_keys($aggregates), 0, 10);
        $names = Salesman::whereIn('id', $topIds)->pluck('name', 'id')->toArray();

        $labels = [];
        $saleCount = [];
        $saleTotalKrw = [];
        $avgPerVehicle = [];
        foreach ($topIds as $id) {
            $labels[] = $names[$id] ?? __('admin_dash.salesman_fallback', ['id' => $id]);
            $saleCount[] = $aggregates[$id]['count'];
            $saleTotalKrw[] = $aggregates[$id]['total_krw'];
            $avgPerVehicle[] = $aggregates[$id]['count'] > 0
                ? (int) ($aggregates[$id]['total_krw'] / $aggregates[$id]['count'])
                : 0;
        }

        return [
            'labels' => $labels,
            'sale_count' => $saleCount,
            'sale_total_krw' => $saleTotalKrw,
            'avg_per_vehicle' => $avgPerVehicle,
        ];
    }

    /**
     * 큐 4 8-5 — 정산 탭 대표급 KPI.
     * 회의록 2026-05-13-admin-dashboard-kpi.md 4종:
     * 1) 인원별 정산지급액 월별 stacked bar (paid_at MONTH × salesman, dateFrom의 year)
     * 2) 정산 지급 대기 총액 (confirmed-not-paid actual_payout SUM, dateFrom~dateTo 기간)
     * 3) 정산 마진율 평균 (paid settlements의 total_margin / sales_amount_krw)
     * 4) [큐 16 제거] 채널별 평균 마진 (단일 채널로 의미 없음)
     */
    #[Computed]
    public function settlementKpis(): array
    {
        return $this->remembered('settlementKpis', fn () => $this->computeSettlementKpis());
    }

    private function computeSettlementKpis(): array
    {
        $year = $this->dateFrom ? (int) substr($this->dateFrom, 0, 4) : now()->year;
        $ids = $this->managerScopeSalesmanIds();

        // 1) 인원별 정산지급액 월별 stacked bar
        $monthlyBySalesman = [];
        $paidYearQuery = fn () => Settlement::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('salesman_id', $ids))
            ->where('settlement_status', 'paid')
            ->whereNotNull('paid_at')
            ->whereYear('paid_at', $year)
            ->whereNotNull('salesman_id');
        $addPayout = function ($s, int $payout) use (&$monthlyBySalesman) {
            $id = $s->salesman_id;
            if (! isset($monthlyBySalesman[$id])) {
                $monthlyBySalesman[$id] = array_fill(0, 12, 0);
            }
            $month = (int) $s->paid_at->format('n');
            $monthlyBySalesman[$id][$month - 1] += $payout;
        };
        // ⚡ 스냅샷이 있는 행(paid 대부분)은 **값만** 읽는다 — 차량·잔금·회수이력을 실을 이유가 없다.
        //    실측 2026-09-22 사본: 4,319행을 관계 3개까지 적재하니 2.7초, 갈라 읽으면 스냅샷 쪽은 수십 ms.
        //    paid 는 confirmed_snapshot 우선 (큐 10 H4 — retroactive drift 방지). 값은 종전과 같다.
        $paidYearQuery()->whereNotNull('confirmed_snapshot')
            ->select(['id', 'salesman_id', 'paid_at', 'confirmed_snapshot'])
            ->chunk(1000, function ($rows) use ($addPayout) {
                foreach ($rows as $s) {
                    $addPayout($s, (int) ($s->confirmed_snapshot['actual_payout'] ?? 0));
                }
            });
        // 스냅샷 없는 행(엑셀 적재분)만 accessor — 그래서 여기만 관계를 싣는다.
        // 🚨 마진·지급액 accessor 가 차량의 **잔금·회수이력**을 읽는다 — 같이 싣지 않으면 행마다 2쿼리.
        // 🚨 **salesman 도 같이 싣는다** — per_unit_amount 미지정 사내직원은 per_unit_tier_enabled 를 읽는다.
        // ⚠️ 컬럼을 제한하지 말 것('salesman:id,name') — per_unit_tier_enabled 가 안 실리면 금액이 통째로 틀린다.
        $paidYearQuery()->whereNull('confirmed_snapshot')
            ->with(['vehicle.finalPayments', 'vehicle.receivableHistories', 'salesman'])
            ->chunk(500, function ($rows) use ($addPayout) {
                foreach ($rows as $s) {
                    $addPayout($s, (int) ($s->actual_payout ?? 0));
                }
            });
        $totals = array_map('array_sum', $monthlyBySalesman);
        arsort($totals);
        $topIds = array_slice(array_keys($totals), 0, 8);
        $names = Salesman::whereIn('id', $topIds)->pluck('name', 'id')->toArray();
        $colors = ['#3b82f6', '#8b5cf6', '#10b981', '#f59e0b', '#ec4899', '#06b6d4', '#84cc16', '#f43f5e'];
        $datasets = [];
        foreach ($topIds as $idx => $id) {
            $datasets[] = [
                'label' => $names[$id] ?? __('admin_dash.salesman_fallback', ['id' => $id]),
                'data' => $monthlyBySalesman[$id],
                'backgroundColor' => $colors[$idx % count($colors)],
            ];
        }

        // 2) 정산 지급 대기 총액
        $payoutPending = 0;
        Settlement::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('salesman_id', $ids))
            ->where('settlement_status', 'confirmed')
            ->when($this->dateFrom, fn ($q) => $q->where('confirmed_at', '>=', $this->dateFrom))
            ->when($this->dateTo, fn ($q) => $q->where('confirmed_at', '<=', $this->dateTo.' 23:59:59'))
            // 🚨 마진·지급액 accessor 가 차량의 **잔금·회수이력**을 읽는다 — 같이 싣지 않으면
            //    행마다 2쿼리가 붙는다(정산 3,815건이면 7천 쿼리). 스냅샷이 있는 행은 안 타지만
            //    **엑셀 적재분은 스냅샷이 없어** 전부 여기로 온다.
            // 🚨 **salesman 도 같이 싣는다** — 사내직원(per_unit)이 per_unit_amount 를 명시하지 않으면
            //    effective_per_unit_amount 가 salesman->per_unit_tier_enabled 를 읽어 행마다 1쿼리가
            //    더 붙는다(실측 1,286쿼리 / 1.65초). 정산관리 합계는 같은 이유로 이미 싣고 있었다.
            // ⚠️ 컬럼을 제한하지 말 것('salesman:id,name') — per_unit_tier_enabled 가 안 실리면
            //    차등정산 담당자의 정산액이 10만 고정으로 계산돼 금액이 통째로 틀린다.
            ->with(['vehicle.finalPayments', 'vehicle.receivableHistories', 'salesman'])
            ->chunk(500, function ($rows) use (&$payoutPending) {
                foreach ($rows as $s) {
                    $payoutPending += (int) ($s->actual_payout ?? 0);
                }
            });

        // 3) 정산 마진율 평균 — 큐 16: 채널별 평균 마진 제거 (단일 채널).
        $marginRates = [];
        $paidWindowQuery = fn () => Settlement::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('salesman_id', $ids))
            ->where('settlement_status', 'paid')
            ->when($this->dateFrom, fn ($q) => $q->where('paid_at', '>=', $this->dateFrom))
            ->when($this->dateTo, fn ($q) => $q->where('paid_at', '<=', $this->dateTo.' 23:59:59'));
        $addRate = function (int $totalMargin, int $salesKrw) use (&$marginRates) {
            if ($salesKrw > 0) {
                $marginRates[] = $totalMargin / $salesKrw;
            }
        };
        // ⚡ 1) 과 같은 분리 — 스냅샷 있는 행은 값만, 없는 행(적재분)만 관계를 싣고 accessor. 값은 종전과 같다.
        $paidWindowQuery()->whereNotNull('confirmed_snapshot')
            ->select(['id', 'confirmed_snapshot'])
            ->chunk(1000, function ($rows) use ($addRate) {
                foreach ($rows as $s) {
                    $snap = $s->confirmed_snapshot;
                    $addRate((int) ($snap['total_margin'] ?? 0), (int) ($snap['sales_amount_krw'] ?? 0));
                }
            });
        // 🚨 스냅샷 없는 행이 `total_margin` 폴백을 타며 행마다 3쿼리(차량·잔금·회수이력)가 붙었다
        //    (실측 2026-09-22 사본: 1,331쿼리 5.3초 중 1,278쿼리가 이 자리). 관계를 싣는다.
        $paidWindowQuery()->whereNull('confirmed_snapshot')
            ->with(['vehicle.finalPayments', 'vehicle.receivableHistories', 'salesman'])
            ->chunk(500, function ($rows) use ($addRate) {
                foreach ($rows as $s) {
                    $addRate((int) ($s->total_margin ?? 0), (int) ($s->sales_amount_krw ?? 0));
                }
            });
        $avgMarginRate = $marginRates ? array_sum($marginRates) / count($marginRates) : 0;

        return [
            'year' => $year,
            'monthly' => [
                'labels' => array_values(__('admin_dash.month_labels')),
                'datasets' => $datasets,
            ],
            'payout_pending' => $payoutPending,
            'avg_margin_rate' => $avgMarginRate,
        ];
    }

    /**
     * 회사이익 (2026-07-06 재피벗 ④) — type별 환차귀속.
     *
     * 회사몫(per settlement) = total_margin − actual_payout
     *
     * 🚨 2026-08-06 (jin) — **`+ exchange_difference_krw` 항을 제거했다.**
     *   그 항은 구 모델에서 actual_payout 에 1:1 로 더해지던 환차를 **상쇄**하려고 있던 것이다.
     *   이제 환차는 총마진의 환율(실효 입금환율)을 통해 들어오고 payout 엔 안 더해지므로,
     *   그대로 두면 회사이익이 환차만큼 **부풀려진다**(있지도 않은 수익).
     *   총마진 − 실지급액 하나로 회사 몫이 정확히 나온다.
     *
     * 환차 귀속(신 모델):
     *   - 프리랜서(ratio): 환차가 총마진을 거쳐 ×0.9×비율 만큼만 담당자에게 간다.
     *     **나머지는 회사 몫** — 구 모델의 "환차 회사 무영향"은 더 이상 참이 아니다(company_net 에 자연 반영).
     *   - 사내직원(per_unit): 정산액이 건당 고정이라 환차가 통째로 회사에 남는다.
     *
     * paid 정산 대상(paid_at 기간). computed(total_margin·actual_payout) 라 SQL 집계 불가 → 컬렉션 chunk.
     */
    #[Computed]
    public function companyProfit(): array
    {
        return $this->remembered('companyProfit', fn () => $this->computeCompanyProfit());
    }

    /**
     * 리드 카드용 「이번 달 회사 순이익」 — 조회 기간과 무관하게 이번 달 1일~오늘(지급일 기준). 공식은 같다(computeCompanyProfit 재사용).
     * 브리프 2026-10-16 «리드는 「이번 달」 고정 표시, 필터는 상세에만».
     */
    #[Computed]
    public function companyProfitThisMonth(): array
    {
        // 조회 기간·기준일과 무관한 값이라 키도 그것들을 안 담는다(월 + 사용자 + salt — [조회]로는 새로 센다, 탭 전환으로는 안 센다).
        $ttl = (int) config('services.admin_dashboard.cache_seconds', 60);
        $fn = fn () => $this->computeCompanyProfit(now()->startOfMonth()->toDateString(), now()->toDateString());
        if ($ttl <= 0) {
            return $fn();
        }
        $key = 'admin-dash:companyProfitMonth:'.md5(json_encode([config('company.template_set'), auth()->id(), $this->managerScopeSalesmanIds(), now()->format('Y-m-d'), $this->cacheSalt]));

        return Cache::remember($key, $ttl, $fn);
    }

    private function computeCompanyProfit(?string $from = null, ?string $to = null): array
    {
        $from ??= $this->dateFrom;
        $to ??= $this->dateTo;
        $ids = $this->managerScopeSalesmanIds();

        $companyNet = 0;
        $marginSum = 0;
        $payoutSum = 0;
        $fxAbsorbed = 0;   // 사내직원 정산건의 실현 환차 — 전액 회사 귀속 (정보용. company_net 에 이미 포함)
        $companyFxSum = 0;   // 💱 환차를 정산에서 뺀 정산의 환차 — 회사 몫(2026-11-17). companyNet 에 이미 더해져 있다(표시용 합계)
        $shippingSum = 0;  // 서류 발송비(EMS·DHL) — 회사가 먼저 치르고 지급에서 되받는 돈
        $batchIds = [];    // 이 기간에 지급된 정산이 속한 월정산 — 아래에서 수동 조정을 마저 더한다.
        $byPerson = [];

        Settlement::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('salesman_id', $ids))
            ->where('settlement_status', 'paid')
            ->whereNotNull('paid_at')
            ->when($from, fn ($q) => $q->where('paid_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('paid_at', '<=', $to.' 23:59:59'))
            // 🚨 마진·지급액 accessor 가 차량의 **잔금·회수이력**을 읽는다 — 같이 싣지 않으면
            //    행마다 2쿼리가 붙는다(정산 3,815건이면 7천 쿼리). 스냅샷이 있는 행은 안 타지만
            //    **엑셀 적재분은 스냅샷이 없어** 전부 여기로 온다.
            // 🚨 **salesman 도 같이 싣는다** — 사내직원(per_unit)이 per_unit_amount 를 명시하지 않으면
            //    effective_per_unit_amount 가 salesman->per_unit_tier_enabled 를 읽어 행마다 1쿼리가
            //    더 붙는다(실측 1,286쿼리 / 1.65초). 정산관리 합계는 같은 이유로 이미 싣고 있었다.
            // ⚠️ 컬럼을 제한하지 말 것('salesman:id,name') — per_unit_tier_enabled 가 안 실리면
            //    차등정산 담당자의 정산액이 10만 고정으로 계산돼 금액이 통째로 틀린다.
            ->with(['vehicle.finalPayments', 'vehicle.receivableHistories', 'salesman'])
            ->chunk(500, function ($rows) use (&$companyNet, &$marginSum, &$payoutSum, &$fxAbsorbed, &$shippingSum, &$byPerson, &$batchIds, &$companyFxSum) {
                foreach ($rows as $s) {
                    if ($s->payout_batch_id) {
                        $batchIds[$s->payout_batch_id] = true;
                    }
                    $margin = (int) ($s->total_margin ?? 0);
                    $payout = (int) ($s->actual_payout ?? 0);
                    $fx = (int) ($s->exchange_difference_krw ?? 0);
                    // 회사 몫 = 총마진 − 실지급액 − 발송비. 단일 출처 = Settlement::company_net.
                    //   발송비는 지급에서 빼서 되받지만 회사가 먼저 치른 돈이라 순증이 0 이어야 한다.
                    $shipping = (int) $s->shipping_fee;
                    // ⚡ company_net accessor(= total_margin − actual_payout − shipping_fee)를 다시 부르면
                    //    방금 계산한 총마진·실지급액 체인을 한 번 더 돈다(행당 3.4ms × 986행 = 3.4초 중 절반).
                    //    같은 정의를 이미 손에 든 값으로 조립한다 — 단일 출처는 여전히 Settlement::company_net.
                    // 💱 환차를 정산에서 뺀 정산의 환차 = 회사 몫(Settlement::companyFxKrw, 2026-11-17) — company_net 과 같은 정의.
                    $companyFx = $s->companyFxKrw();
                    $share = $margin - $payout - $shipping + $companyFx;
                    $companyFxSum += $companyFx;

                    $companyNet += $share;
                    $marginSum += $margin;
                    $payoutSum += $payout;
                    $shippingSum += $shipping;
                    if ($s->settlement_type === 'per_unit') {
                        $fxAbsorbed += $fx;
                    }

                    if ($id = $s->salesman_id) {
                        if (! isset($byPerson[$id])) {
                            $byPerson[$id] = ['contribution' => 0, 'count' => 0, 'payout' => 0, 'payroll' => 0, 'adjust' => 0, 'employee' => false];
                        }
                        $byPerson[$id]['contribution'] += $share - $companyFx;   // 💱 사람별 기여엔 환율 사건(회사 환차)을 안 넣는다 — 합계에만
                        $byPerson[$id]['payout'] += $payout;
                        $byPerson[$id]['count']++;
                        if ($s->settlement_type !== 'ratio') {
                            $byPerson[$id]['employee'] = true;
                        }
                    }
                }
            });

        // 🚨 월정산 **수동 조정**을 마저 반영한다 (jin 2026-08-21).
        //
        // 조정은 `settlements` 행이 아니라 **배치**에 달려 있어서 위 루프가 못 본다. 안 더하면
        // 지급은 나갔는데 회사이익에선 빠진 채로 남아 **대표가 보는 숫자만 틀린다**
        // (배치 승인화면·월결산 알림톡은 batch.total_payout 을 쓰므로 그쪽은 맞다 — 화면끼리 갈린다).
        //
        // 실제로 이게 필요한 장면: 한 차를 딜러 둘이 같이 진행해 **반타작**할 때.
        //   A 정산에서 기타공제로 절반을 빼고 → B 에게 조정으로 절반을 준다.
        //   조정을 안 세면 A 의 차감분만큼 회사이익이 부풀고 B 의 지급은 어디에도 안 잡힌다.
        //
        // ⚠️ 부호는 그대로 쓴다 — 조정은 +지급뿐 아니라 매입취소 손실 차감(음수)도 담는다.
        // ⚠️ 담당자 스코프(`$ids`)를 조정에도 똑같이 건다. 안 걸면 업무관리자 화면에
        //    자기 팀 밖 지급이 섞인다.
        // 🧭 조정에는 기간 필터를 따로 안 건다 — 조정에는 날짜가 없고, 배치 승인이
        //    `execute()` 에서 소속 정산의 `paid_at` 을 **일괄로** 찍기 때문에 한 배치가
        //    두 달에 걸칠 수 없다. 배치가 잡히면 그 조정 전액이 그 기간의 지급이다.
        //    ⚠️ 그 전제가 깨지면(정산별로 paid_at 을 따로 찍게 되면) 같은 조정이 두 달에
        //       각각 전액 잡힌다 — 그때는 여기도 같이 고쳐야 한다.
        // 💰 예치금 반환(kind=deposit, 퇴사 정산)은 뺀다 — 그 사람 돈을 돌려주는 것이라 회사이익도 지급도 아니다(2026-10-15).
        if ($batchIds !== []) {
            SettlementPayoutAdjustment::query()
                ->whereIn('batch_id', array_keys($batchIds))
                // ⏸ 지급보류분(held_release)도 뺀다 — 원래 달에 이미 지급·인건비로 잡혔다(2026-11-06).
                ->whereNotIn('kind', [SettlementPayoutAdjustment::KIND_DEPOSIT, SettlementPayoutAdjustment::KIND_HELD_RELEASE])
                ->when($ids !== null, fn ($q) => $q->whereIn('salesman_id', $ids))
                ->get(['salesman_id', 'amount'])
                ->each(function (SettlementPayoutAdjustment $adj) use (&$companyNet, &$payoutSum, &$byPerson) {
                    $amount = (int) $adj->amount;
                    $payoutSum += $amount;
                    $companyNet -= $amount;

                    if ($id = $adj->salesman_id) {
                        if (! isset($byPerson[$id])) {
                            $byPerson[$id] = ['contribution' => 0, 'count' => 0, 'payout' => 0, 'payroll' => 0, 'adjust' => 0, 'employee' => false];
                        }
                        $byPerson[$id]['contribution'] -= $amount;
                        $byPerson[$id]['payout'] += $amount;
                        $byPerson[$id]['adjust'] += $amount;   // 인센티브·수기·이월 — 이익배수는 이걸 빼기 **전**으로 본다
                    }
                });
            // ➕ 「지급(월정산 밖)」으로 나간 추가금(jin 2026-11-06 (가)) — 조정 줄이 없으므로 장부에서 직접. 그 달 회사이익에서 뺀다.
            //    (다음 월정산 줄로 간 추가금은 그 배치의 extra_release 조정으로 위에서 이미 잡힌다.)
            foreach (SettlementPayoutBatch::extraPaidOutsideBySalesman(array_keys($batchIds), $ids) as $id => $amount) {
                $payoutSum += $amount;
                $companyNet -= $amount;
                if (! isset($byPerson[$id])) {
                    $byPerson[$id] = ['contribution' => 0, 'count' => 0, 'payout' => 0, 'payroll' => 0, 'adjust' => 0, 'employee' => false];
                }
                $byPerson[$id]['contribution'] -= $amount;
                $byPerson[$id]['payout'] += $amount;
                $byPerson[$id]['adjust'] += $amount;
            }
        }

        // 💴 급여(월정산 v3, jin 2026-10-08) — 이 기간에 지급된 배치의 귀속월 급여를 뺀다.
        //    사내직원 급여는 그 사람의 기여에서, 검차직원(차량 없음)은 「공통 인건비」로 회사 순이익에서만.
        //    🔑 숫자의 정의는 BatchPayoutBreakdown 과 같다(회사 기여 = 총마진 − 실지급(급여 포함) − 발송비).
        $payrollSum = 0;
        $commonLabor = 0;
        $payrollMonths = $batchIds !== []
            ? \App\Models\SettlementPayoutBatch::query()->whereIn('id', array_keys($batchIds))->pluck('month')->unique()->values()
            : collect();
        if ($payrollMonths->isNotEmpty()) {
            $splitDomestic = \App\Models\Setting::domesticPayoutEnabled();
            $payroll = \App\Models\PayrollEntry::query()->whereIn('month', $payrollMonths)->countedInPay()   // 판매수당 제외(2026-10-21)
                ->when($ids !== null, fn ($q) => $q->whereIn('salesman_id', $ids))
                // 🧾 내수직원 월정산이 켜진 회사(2026-11-03) — 내수직원 급여는 비용으로 안 뺀다. 아래 「총 회사수익」이 이미 평가사 지급 뒤 값이다.
                ->when($splitDomestic, fn ($q) => $q->whereNotIn('salesman_id', Salesman::query()->where('type', 'domestic_staff')->select('id')))
                ->selectRaw('salesman_id, SUM(amount) as t')->groupBy('salesman_id')->pluck('t', 'salesman_id');
            $inspectorIds = $payroll->isEmpty() ? collect() : Salesman::query()->whereIn('id', $payroll->keys())->whereIn('type', Salesman::PAYROLL_ONLY_TYPES)->pluck('id');   // 검차·직원 = 공통 인건비
            foreach ($payroll as $sid => $t) {
                $t = (int) $t;
                if ($inspectorIds->contains((int) $sid)) {
                    $commonLabor += $t;
                    $companyNet -= $t;

                    continue;
                }
                $payrollSum += $t;
                $payoutSum += $t;
                $companyNet -= $t;
                if (! isset($byPerson[$sid])) {
                    $byPerson[$sid] = ['contribution' => 0, 'count' => 0, 'payout' => 0, 'payroll' => 0, 'adjust' => 0, 'employee' => true];
                }
                $byPerson[$sid]['contribution'] -= $t;
                $byPerson[$sid]['payout'] += $t;
                $byPerson[$sid]['payroll'] = $t;
            }
        }
        // 🧾 내수직원 총 회사수익(jin 2026-11-03 (가)) — 이 기간에 지급된 월정산 귀속월마다. 월정산 카드와 같은 함수.
        $domesticProfit = 0;
        foreach ($payrollMonths as $m) {
            $domesticProfit += \App\Services\Payout\BatchPayoutBreakdown::domesticProfitForMonth($m, $ids);
        }
        $companyNet += $domesticProfit;

        // 💰 과입금 → 회사이익 전환 (jin 2026-10-16 B안) — 정산·급여 밖의 회사 수입. 기간은 전환일(collected_at), KRW 는 행 환율(없으면 차량 환율, KRW 는 그대로).
        //    담당자 스코프는 차량 담당자로 건다. 잡손실(misc_loss)은 종전대로 안 더한다(기록만). 사람별 기여엔 안 넣는다(누구의 성과가 아니다).
        $overpayIncome = 0;
        \App\Models\ReceivableHistory::query()
            ->where('method', 'company_income')
            ->when($from, fn ($q) => $q->where('collected_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('collected_at', '<=', $to))
            ->when($ids !== null, fn ($q) => $q->whereHas('vehicle', fn ($v) => $v->whereIn('salesman_id', $ids)))
            ->with('vehicle:id,currency,exchange_rate')
            ->get()
            ->each(function ($h) use (&$overpayIncome) {
                $rate = $h->vehicle?->currency === 'KRW' ? 1 : (float) ($h->exchange_rate ?: ($h->vehicle?->exchange_rate ?: 0));
                $overpayIncome += (int) round((float) $h->amount * $rate);
            });
        $companyNet += $overpayIncome;

        $contributionSum = (int) array_sum(array_column($byPerson, 'contribution'));
        $lastMonth = $payrollMonths->sort()->last();

        uasort($byPerson, fn ($a, $b) => $b['contribution'] <=> $a['contribution']);
        $topIds = array_slice(array_keys($byPerson), 0, 10);
        $names = Salesman::whereIn('id', $topIds)->pluck('name', 'id')->toArray();
        $ranking = [];
        foreach ($topIds as $id) {
            $ranking[] = [
                'salesman_id' => (int) $id,
                'name' => $names[$id] ?? __('admin_dash.salesman_fallback', ['id' => $id]),
                'contribution' => $byPerson[$id]['contribution'],
                'count' => $byPerson[$id]['count'],
                'payout' => (int) $byPerson[$id]['payout'],
                // 지분율 = 기여 ÷ |기여 합| (음수 그대로) — BatchPayoutBreakdown 과 같은 정의
                'share' => $contributionSum !== 0 ? round($byPerson[$id]['contribution'] / abs($contributionSum) * 100, 1) : null,
                // 이익배수(사내직원만) = 인센티브 전 회사이익 ÷ (급여 + 정산금) — 카드와 같은 식(PersonPayoutBreakdown::profitMultiple).
                //   받아 간 돈에서 조정(인센티브·수기·이월)을 되돌리면 급여+정산금이고, 기여에 조정을 되돌리면 인센티브 전 회사이익이다.
                //   🔀 2026-10-12 jin — 구 「급여 대비 초과 배율」(프리랜서 환산 기준)은 폐기. 프리랜서는 null.
                'profit_multiple' => ($byPerson[$id]['employee'] ?? false)
                    ? \App\Services\Payout\PersonPayoutBreakdown::profitMultiple(
                        (int) $byPerson[$id]['contribution'] + (int) $byPerson[$id]['adjust'],
                        (int) $byPerson[$id]['payout'] - (int) $byPerson[$id]['adjust'],
                    ) : null,
                // 🔗 이름 클릭 → 정산관리 그 담당자 카드(펼친 상태). 월 = 이 기간에 지급된 마지막 귀속월.
                'link' => auth()->user()?->canSeeSettlementScreen()   // 볼 사람 지정(2026-11-28) — 못 보면 이름만
                    ? route('erp.settlements.index', array_filter(['salesmanFilter' => (int) $id, 'monthFilter' => $lastMonth, 'focus' => (int) $id])) : null,
            ];
        }

        return [
            'company_net' => $companyNet,
            'margin_sum' => $marginSum,
            'payout_sum' => $payoutSum,
            'shipping_sum' => $shippingSum,
            'fx_absorbed' => $fxAbsorbed,
            'company_fx' => $companyFxSum,
            'payroll_sum' => $payrollSum,
            'common_labor' => $commonLabor,
            'overpay_income' => $overpayIncome,
            'domestic_profit' => $domesticProfit,
            'contribution_sum' => $contributionSum,
            'ranking' => $ranking,
        ];
    }

    /** 재고 2분류 (jin 2026-07-26) — 일반재고(투기·미판매) vs 선적전재고(판매·출고전). 원가(purchase_price) 기준. */
    #[Computed]
    public function inventorySplit(): array
    {
        return [
            'general_count' => Vehicle::query()->generalStock()->count(),
            'general_krw' => (int) Vehicle::query()->generalStock()->sum('purchase_price'),
            'preship_count' => Vehicle::query()->preShippingStock()->count(),
            'preship_krw' => (int) Vehicle::query()->preShippingStock()->sum('purchase_price'),
        ];
    }

    /** 2차 정산 현황 (jin 2026-07-26) — 마감 대기(secondary=pending) 건수 + 미소비 이월 순잔액. */
    #[Computed]
    public function secondarySettlement(): array
    {
        $out = (float) Settlement::where('secondary_status', 'closed')->whereNotNull('carryover_out_krw')->sum('carryover_out_krw');
        $in = (float) Settlement::whereNotNull('carryover_in_krw')->sum('carryover_in_krw');

        return [
            'pending' => Settlement::where('secondary_status', 'pending')->count(),
            'carryover_net' => (int) round($out - $in),
        ];
    }

    /**
     * 큐 4 8-6 — 채권 탭 KPI.
     * 회의록 결정:
     * - 미납률 = SUM(미수금 KRW) / SUM(총판매액 KRW). 환율 0 외화는 둘 다 제외.
     * - 담당자/바이어 TOP 10 테이블.
     * - 위험도(receivable_risk) 4단 카운트.
     *
     * SKILLS §13 단일 출처 정합:
     * - 분자 = sale_unpaid_amount_krw_cache (Vehicle saving 훅 자동 갱신)
     * - 분모 = sale_total_amount × exchange_rate (부대비용 포함, accessor 정의와 동일)
     * - sale_price만 사용하면 분자(부대비용 포함) ↔ 분모(미포함) 비대칭 → 의미 없는 비율 산출됨
     *
     * 🚫 **위험도 4카드는 기간을 안 탄다** (jin 2026-08-20) — 미수는 「지금 못 받고 있는 돈」(재고)이다.
     *    그래서 링크도 `vehiclesUrlAllTime()` 을 쓴다. ⚠️ `vehiclesUrl()` 로 되돌리지 말 것 —
     *    목록만 상단 조회기간에 잘려 **심각 207 → 145** 처럼 갈린다(2026-09-14 실측).
     * ⚠️ 「SQL 100% 일치」라고 적혀 있던 자리다 — 2026-09-14 까지 **사실이 아니었다**(§8 #97-B).
     *    지금은 맞지만, 맞다고 적어 두면 다음 사람이 확인을 건너뛴다. 가드는 `DashboardCardMatchesListTest`.
     */
    #[Computed]
    public function receivableKpis(): array
    {
        return $this->remembered('receivableKpis', fn () => $this->computeReceivableKpis());
    }

    private function computeReceivableKpis(): array
    {
        // 미수금 차량 — sale_unpaid_amount_krw_cache > 0 (NULL은 환율 미입력 외화 → 제외)
        $bySalesman = [];
        $byBuyer = [];
        $riskCounts = ['safe' => 0, 'caution' => 0, 'danger' => 0, 'critical' => 0, 'none' => 0];
        // 미수 분류 — pivot=출고일 (jin 2026-07-18, 구 pivot=progress_status).
        //   선적전 = 출고일 없음(항구 주차장 대기), 선적후 = 출고일 있음(출항). 진행단계·반입지 무관.
        $classification = [
            'before_shipping' => ['unpaid' => 0, 'count' => 0],
            'after_shipping' => ['unpaid' => 0, 'count' => 0],
        ];

        $ids = $this->managerScopeSalesmanIds();
        Vehicle::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('salesman_id', $ids))
            ->where('sale_unpaid_amount_krw_cache', '>', 0)
            // 결제대기(grace) 제외 — 채권 KPI(총미수·담당자별·바이어별·선적전/후 분류) 전부 grace 미포함 (jin 2026-07-06).
            ->excludeReceivableGrace()
            // 🚫 기간 필터를 걸지 않는다 (jin 2026-08-20). 미수는 "지금 못 받고 있는 돈"(재고)이라
            //    기간으로 자를 대상이 아니다. 기본값이 매입일 2개월이라 **대표가 아침에 받는 알림톡(23건 2.50억)과
            //    본인 화면(9건 1.74억)이 2.5배 어긋나 있었다** — jin 이 "아무리 조회해도 그 수치가 안 나온다" 고 한 원인.
            //    매출·판매 통계(kpis·차트)는 종전대로 기간을 탄다 — 그건 흐름이라 기간이 의미가 있다.
            ->select('id', 'salesman_id', 'buyer_id', 'sale_price', 'transport_fee',
                'sale_other_costs', 'commission', 'auto_loading', 'tax_dc',
                'currency', 'exchange_rate', 'sale_unpaid_amount_krw_cache',
                // ⚠️ bl_issue_date·shipping_date 를 빼지 말 것 — Vehicle::departedFrom 이 그걸 본다.
                //    빠지면 늘 null 이라 **조용히 전부 「선적전」**이 된다(§8 #83).
                'receivable_risk', 'warehouse_out_date', 'bl_document', 'bl_issue_date', 'shipping_date')
            ->chunk(1000, function ($rows) use (
                &$bySalesman, &$byBuyer, &$riskCounts, &$classification
            ) {
                foreach ($rows as $r) {
                    // SKILLS §13 — sale_total_amount accessor와 동일 공식 (부대비용 포함).
                    $saleTotal = $r->sale_price + $r->transport_fee + $r->sale_other_costs
                        + $r->commission + $r->auto_loading - $r->tax_dc;
                    $saleKrw = $r->currency === 'KRW'
                        ? (int) $saleTotal
                        : ($r->exchange_rate > 0 ? (int) ($saleTotal * $r->exchange_rate) : 0);
                    if ($saleKrw === 0) {
                        continue;  // 환율 0/외화 KRW 환산 불가 — 분모 측정 불가
                    }
                    $unpaid = (int) $r->sale_unpaid_amount_krw_cache;

                    if ($r->salesman_id) {
                        if (! isset($bySalesman[$r->salesman_id])) {
                            $bySalesman[$r->salesman_id] = ['unpaid' => 0, 'sale_total' => 0, 'vehicle_count' => 0];
                        }
                        $bySalesman[$r->salesman_id]['unpaid'] += $unpaid;
                        $bySalesman[$r->salesman_id]['sale_total'] += $saleKrw;
                        $bySalesman[$r->salesman_id]['vehicle_count']++;
                    }
                    if ($r->buyer_id) {
                        if (! isset($byBuyer[$r->buyer_id])) {
                            $byBuyer[$r->buyer_id] = ['unpaid' => 0, 'sale_total' => 0, 'vehicle_count' => 0];
                        }
                        $byBuyer[$r->buyer_id]['unpaid'] += $unpaid;
                        $byBuyer[$r->buyer_id]['sale_total'] += $saleKrw;
                        $byBuyer[$r->buyer_id]['vehicle_count']++;
                    }
                    $risk = $r->receivable_risk ?? 'none';
                    $riskCounts[$risk] = ($riskCounts[$risk] ?? 0) + 1;

                    // 미수 분류 — 「이미 떠났나」. 🚫 **조건을 여기 옮겨 적지 말 것**(§8 #45) —
                    //   예전엔 그렇게 적혀 있어서 판정이 바뀔 때마다 화면과 대시보드가 갈렸다.
                    //   판정은 Vehicle 단일 출처를 부른다(2026-09-14).
                    if (! \App\Models\Vehicle::departedFrom(
                        $r->warehouse_out_date, $r->bl_document, $r->bl_issue_date, $r->shipping_date
                    )) {
                        $classification['before_shipping']['unpaid'] += $unpaid;
                        $classification['before_shipping']['count']++;
                    } else {
                        $classification['after_shipping']['unpaid'] += $unpaid;
                        $classification['after_shipping']['count']++;
                    }
                }
            });

        // 선적전·선적후 **비중**(미수 총액 대비) — 대표 알림톡이 보내는 그 두 % (jin 2026-08-20).
        //   카드에 함께 찍어야 카톡을 받고 대시보드를 열었을 때 같은 숫자를 확인할 수 있다.
        $clsTotal = $classification['before_shipping']['unpaid'] + $classification['after_shipping']['unpaid'];
        foreach (['before_shipping', 'after_shipping'] as $k) {
            $classification[$k]['share_pct'] = $clsTotal > 0
                ? round($classification[$k]['unpaid'] / $clsTotal * 100, 1)
                : null;
        }

        // 결제대기(grace) — 위 메인 쿼리는 grace 제외본이라 별도 집계. 채권 총액에서 뺀 금액을 카드로 표시(정합, jin 2026-07-06).
        $graceStats = Vehicle::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('salesman_id', $ids))
            ->where('sale_unpaid_amount_krw_cache', '>', 0)
            ->onlyReceivableGrace()
            // 기간 필터 없음 — 총미수와 짝이 맞아야 "총미수 + 결제대기" 가 화면에서 닫힌다 (jin 2026-08-20).
            ->selectRaw('COUNT(*) as cnt, SUM(sale_unpaid_amount_krw_cache) as total_unpaid')
            ->first();

        // 큐 10 확장 — 디파짓(savings_used > 0)은 별도 query (sale_unpaid 무관, 적립금 사용 차량 모두).
        $depositStats = Vehicle::query()
            // 채권 탭은 통째로 '현재 상태' 라 기간을 안 탄다 — 채권관리 화면의 같은 탭과 숫자가 맞아야 한다.
            ->where('savings_used', '>', 0)
            ->selectRaw('COUNT(*) as cnt, SUM(savings_used) as total_used')
            ->first();
        $classification['deposit'] = [
            'unpaid' => (int) ($depositStats->total_used ?? 0),
            'count' => (int) ($depositStats->cnt ?? 0),
        ];

        // 매입취소 (jin 2026-07-18) — 진행(cancelled)·마감(cancelled_closed) 카운트. DB 3-tier 안전한 단순 count.
        $cancelBase = fn () => Vehicle::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('salesman_id', $ids));
        $cancelActive = (int) $cancelBase()->where('cancel_status', Vehicle::CANCEL_ACTIVE)->count();
        $cancelClosed = (int) $cancelBase()->where('cancel_status', Vehicle::CANCEL_CLOSED)->count();

        // 담당자/바이어 미수금 내림차순 TOP 10 + 이름 매핑
        $sortFn = fn ($a, $b) => $b['unpaid'] <=> $a['unpaid'];
        uasort($bySalesman, $sortFn);
        uasort($byBuyer, $sortFn);
        $topSalesmanIds = array_slice(array_keys($bySalesman), 0, 10);
        $topBuyerIds = array_slice(array_keys($byBuyer), 0, 10);
        $salesmanNames = Salesman::whereIn('id', $topSalesmanIds)->pluck('name', 'id')->toArray();
        $buyerNames = Buyer::whereIn('id', $topBuyerIds)->pluck('name', 'id')->toArray();

        $buildRows = function (array $ids, array $data, array $names): array {
            $rows = [];
            foreach ($ids as $id) {
                $unpaid = $data[$id]['unpaid'];
                $total = $data[$id]['sale_total'];
                $rows[] = [
                    'id' => $id,
                    'name' => $names[$id] ?? '#'.$id,
                    'unpaid' => $unpaid,
                    'sale_total' => $total,
                    'unpaid_rate' => $total > 0 ? round($unpaid / $total * 100, 1) : 0,
                    'vehicle_count' => $data[$id]['vehicle_count'],
                ];
            }
            return $rows;
        };

        return [
            'salesman_top' => $buildRows($topSalesmanIds, $bySalesman, $salesmanNames),
            'buyer_top' => $buildRows($topBuyerIds, $byBuyer, $buyerNames),
            /*
             * 🕳️ **「안전」은 여기서 영영 0 이었다** — 고쳤다 (jin 2026-09-14).
             *
             * 위 집계는 **미수가 남은 차**만 돈다(`sale_unpaid_amount_krw_cache > 0`). 그런데
             * `receivable_risk='safe'` 의 뜻은 **미수 ≤ 0**(완납)이라 **그 집합에 있을 수가 없다.**
             * ⇒ 카드가 늘 0 이라 자리만 차지했다. 이제 **완납된 판매차**를 따로 센다 —
             *    라벨(「안전」)이 약속하는 것과 같고, 눌렀을 때 나오는 목록과도 같다
             *    (`scopeAction('receivable_safe')` 도 같은 날 `> 0` 요구를 뺐다).
             * ⚠️ 담당자 스코프는 다른 카드와 같게 유지한다(`$ids`).
             */
            // 🗑️ 'safe' 는 **카드에서 내렸다**(jin 2026-09-14) — 채권 화면에 완납은 필요 없다.
            //    키는 남겨 둔다(0). 다른 소비자가 배열을 돌다 깨지지 않게 하기 위함이고,
            //    되살릴 거면 `scopeAction('receivable_safe')` 로 세면 된다(그쪽은 뜻이 맞게 고쳐 뒀다).
            'risk_counts' => $riskCounts,
            'total_unpaid' => array_sum(array_column($bySalesman, 'unpaid')),
            // 큐 10 확장 — G3 미수 분류 (회의록 v5 §G3, 사용자 결정 2026-05-18)
            'classification' => $classification,
            // 결제대기(grace) — 채권 총액 제외분 별도 표시 (jin 2026-07-06)
            'grace_unpaid' => (int) ($graceStats->total_unpaid ?? 0),
            'grace_count' => (int) ($graceStats->cnt ?? 0),
            // 매입취소 (jin 2026-07-18) — 진행/마감 카운트
            'cancel_active' => $cancelActive,
            'cancel_closed' => $cancelClosed,
        ];
    }

    /**
     * 큐 4 8-7 — 통관 탭 대표급 KPI.
     * 회의록 결정 3종 (평균 통관일수는 export_cleared_at 부재로 보류):
     * 1) 통관 정체 차량 수 — 판매완료(sale_price>0 AND unpaid<=0) +
     *    수출신고서 NULL + sale_date 30일 경과
     * 2) 수출신고서 미업로드 차량 수 — 통관중 단계 (export_buyer_id+shipping_date 있지만 문서 NULL)
     * 3) 포워딩사 TOP 5 진행 차량 수 — forwarding_company_id GROUP, 통관/선적 단계 한정
     *
     * 🔀 **2026-09-14 — 카운트가 scopeAction 을 직접 부른다.** 그 전엔 조건을 옮겨 적어서
     *    2026-09-09 매입취소 제외를 못 물려받았다(카드에만 취소 차가 남음, §8 #38·#45).
     * SKILLS.md §9 일치 원칙:
     * - activeOnly·매입취소 제외·30일 임계가 전부 scopeAction 한 곳에서 온다
     * - 안건 J 본격 (2026-05-20) — dhl_request 직접 참조 폐기. v2/v3 cascade 호환.
     * - dateColumn() 기준 dateFrom/dateTo 동일 적용 (vehicles/index와 동일 컨텍스트)
     */
    #[Computed]
    public function clearanceKpis(): array
    {
        return $this->remembered('clearanceKpis', fn () => $this->computeClearanceKpis());
    }

    private function computeClearanceKpis(): array
    {
        // 화면 문구용 — 실제 임계는 scopeAction('clearance_stuck') 안에 있다(같은 30일).
        $stuckThresholdDays = 30;
        $col = $this->dateColumn();

        // 공통: active 한정 + dateColumn 범위 (scopeAction과 일치)
        $applyCommonFilters = fn ($q) => $q
            ->where(fn ($q2) => $q2
                ->where('progress_status_cache', '!=', '거래완료')
                ->orWhereNull('progress_status_cache'))
            ->when($this->dateFrom, fn ($q2) => $q2->where($col, '>=', $this->dateFrom))
            ->when($this->dateTo, fn ($q2) => $q2->where($col, '<=', $this->dateTo));

        /*
         * 🔀 **2026-09-14 — 조건을 옮겨 적던 것을 scopeAction 경유로 바꿨다** (jin 「A~F 전부」).
         *
         * 여기 두 카운트는 목록(`action=clearance_stuck` 등)과 「동일」하다고 주석에 적혀 있었지만
         * **2026-09-09 매입취소 제외를 못 물려받아** 카드에만 취소 차가 남아 있었다(§8 #38·#45).
         * ⇒ 이제 같은 scope 를 부른다. active 한정·취소 제외·30일 임계가 전부 그 한 곳에서 온다.
         * 🚫 조건을 다시 여기 적지 말 것 — 적는 순간 또 갈린다.
         * ⚠️ `$applyCommonFilters` 의 active 한정은 scope 와 겹치지만 무해하다(같은 조건).
         */
        // 1) 통관 정체
        $stuckCount = $applyCommonFilters(Vehicle::query()->action('clearance_stuck'))->count();

        // 2) 수출신고서 미업로드
        $unfiledCount = $applyCommonFilters(Vehicle::query()->action('export_declaration_upload_needed'))->count();

        // 3) 포워딩사별 진행 차량 — 선적/통관 단계 (안건 1 v4 — 단계명 swap, v3 호환 포함)
        $clearanceStages = ['선적중', '선적완료', '통관중', '통관완료', '수출통관중', '수출통관완료'];
        $byForwarder = $applyCommonFilters(Vehicle::query())
            ->whereNotNull('forwarding_company_id')
            ->whereIn('progress_status_cache', $clearanceStages)
            ->selectRaw('forwarding_company_id, COUNT(*) as cnt')
            ->groupBy('forwarding_company_id')
            ->orderByDesc('cnt')
            ->limit(5)
            ->pluck('cnt', 'forwarding_company_id')
            ->toArray();
        $forwarderNames = ForwardingCompany::whereIn('id', array_keys($byForwarder))
            ->pluck('name', 'id')->toArray();
        $forwarderTop = [];
        foreach ($byForwarder as $id => $cnt) {
            $forwarderTop[] = ['name' => $forwarderNames[$id] ?? '#'.$id, 'count' => $cnt];
        }

        return [
            'stuck_count' => $stuckCount,
            'stuck_threshold_days' => $stuckThresholdDays,
            'unfiled_count' => $unfiledCount,
            'forwarder_top' => $forwarderTop,
        ];
    }

    /**
     * 카드/뱃지 클릭 시 vehicles 목록으로 이동할 URL 빌더.
     * 모든 링크가 같은 dateFrom/dateTo + dateType 컨텍스트를 공유.
     * admin 'completed'는 vehicles에 존재 안 함 → 'bl'로 매핑 (B/L 발행일).
     */
    public function vehiclesUrl(array $extra = []): string
    {
        $vehiclesDateType = $this->dateType === 'completed' ? 'bl' : $this->dateType;
        $params = array_merge([
            'dateType' => $vehiclesDateType,
            'dateFrom' => $this->dateFrom,
            'dateTo' => $this->dateTo,
        ], $extra);

        return route('erp.vehicles.index').'?'.http_build_query($params);
    }

    /**
     * 🚫 **기간을 안 실어 보내는 링크** — 카드가 기간을 안 세는 지표 전용 (jin 2026-09-14).
     *
     * 채권 위험도 4카드는 「미수는 기간으로 안 자른다」(jin 2026-08-20)라 **전 기간**을 센다.
     * 그런데 `vehiclesUrl()` 이 상단 조회기간을 같이 실어 보내서 **목록만 잘려 나왔다** —
     * 실측 2026-09-14 ssancarerp 심각 **207 → 145** · 위험 23 → 8 · heymanerp 심각 16 → 10.
     *
     * 🧭 **2026-08-20 에 고친 증상이 한 클릭 뒤로 옮겨가 있었다.** 그때는 카드에서만 기간을 뺐다.
     * ⚠️ 차량목록은 `dateType` 이 없으면 기본값 `'all'` 이라 기간을 아예 안 건다 — 그래서 셋 다 뺀다.
     * 🚫 다른 카드에 쓰지 말 것 — 매출·판매 통계는 **흐름**이라 기간이 의미가 있다.
     */
    public function vehiclesUrlAllTime(array $extra = []): string
    {
        return route('erp.vehicles.index').'?'.http_build_query($extra);
    }
}; ?>

<div wire:poll.30s x-data="adminDashboard()" class="flex h-full w-full flex-1 flex-col gap-4 p-3 md:p-6">
    {{-- 헤더 — 모바일 세로 스택, 데스크탑 좌우 분리 --}}
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-800">{{ __('admin_dash.title') }}</h1>
            <p class="mt-1 text-sm text-gray-500">{{ __('admin_dash.subtitle') }}</p>
            {{-- 🔀 10-17 — 기준일 선택기 제거, 탭이 기준일을 정한다(TAB_DATE_TYPE). 지금 무슨 기준인지는 이 한 줄로. --}}
            <p class="mt-1 text-[11px] text-gray-400" data-period-basis>{{ __('admin_dash.period_basis') }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <input type="date" wire:model="dateFrom" class="input-filter" />
            <span class="text-xs text-gray-400">~</span>
            <input type="date" wire:model="dateTo" class="input-filter" />
            <button wire:click="applyFilters" type="button"
                class="inline-flex shrink-0 items-center gap-1 whitespace-nowrap rounded-md bg-violet-600 px-3 py-1.5 text-xs font-medium text-white transition hover:bg-violet-700">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                {{ __('admin_dash.search') }}
            </button>
            <button @click="settingsOpen = true" type="button"
                class="inline-flex shrink-0 items-center gap-1 whitespace-nowrap rounded-md border border-gray-200 bg-white px-3 py-1.5 text-xs text-gray-600 hover:bg-gray-50">
                <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                {{ __('admin_dash.widget_settings') }}
            </button>
        </div>
    </div>

    {{-- 큐 4 8-1 — 빠른 범위 선택 (클릭 시 dateFrom/dateTo만 갱신, 조회 버튼으로 재계산) --}}
    <div class="flex flex-wrap items-center gap-1.5 text-xs">
        <span class="mr-1 text-gray-400">{{ __('admin_dash.quick_select') }}</span>
        @foreach ([
            'this_month' => __('admin_dash.quick.this_month'),
            'last_month' => __('admin_dash.quick.last_month'),
            'this_year'  => __('admin_dash.quick.this_year'),
            'last_year'  => __('admin_dash.quick.last_year'),
        ] as $key => $label)
        <button type="button" wire:click="setQuickRange('{{ $key }}')"
            class="rounded-md border border-gray-200 bg-white px-2.5 py-1 text-gray-600 transition hover:border-violet-300 hover:bg-violet-50 hover:text-violet-700">
            {{ $label }}
        </button>
        @endforeach
        <span class="ml-2 text-gray-400">{{ __('admin_dash.quick_hint') }}</span>
    </div>

    {{-- 🔀 10-17 리드 2카드 (브리프 §1) — 첫 화면에 숫자 둘: ① 이번 달 회사 순이익 ② 받을 돈(총 미수, 기간 무관).
         둘 다 누르면 근거 화면(정산관리·채권관리). 미수 KPI 가 KPI 줄과 채권 탭에 두 번 있던 것을 여기로 합쳤다. --}}
    @php
        $leadProfit = $this->companyProfitThisMonth;
        $leadRecv = $this->receivableKpis;
        $leadCls = $leadRecv['classification'] ?? [];
        $leadRisk = (int) ($leadRecv['risk_counts']['danger'] ?? 0) + (int) ($leadRecv['risk_counts']['critical'] ?? 0);
    @endphp
    <div class="grid grid-cols-1 gap-3 lg:grid-cols-2" data-lead-cards>
        <div class="card border-violet-200 bg-violet-50/30">
            <div class="flex items-center justify-between">
                <span class="text-xs font-semibold text-violet-700">{{ __('admin_dash.lead_profit') }} <span class="font-normal text-gray-400">{{ __('admin_dash.lead_profit_sub', ['month' => now()->format('n')]) }}</span></span>
                @if(auth()->user()?->canSeeSettlementScreen())<a href="{{ route('erp.settlements.index') }}" wire:navigate class="text-xs text-violet-600 hover:underline">{{ __('admin_dash.lead_profit_link') }}</a>@endif
            </div>
            <div class="mt-1 text-3xl font-bold {{ $leadProfit['company_net'] < 0 ? 'text-red-600' : 'text-gray-900' }}" data-lead-profit>₩@krw($leadProfit['company_net'])</div>
            <p class="mt-1 text-[11px] text-gray-500">{{ __('admin_dash.lead_profit_formula', ['margin' => \App\Support\Money::krw($leadProfit['margin_sum']), 'payout' => \App\Support\Money::krw($leadProfit['payout_sum']), 'ship' => \App\Support\Money::krw($leadProfit['shipping_sum'] + $leadProfit['common_labor'])]) }}@if(($leadProfit['domestic_profit'] ?? 0) !== 0) · {{ __('admin_dash.lead_profit_domestic', ['amount' => \App\Support\Money::krw($leadProfit['domestic_profit'])]) }}@endif@if($leadProfit['overpay_income'] > 0) · {{ __('admin_dash.lead_profit_overpay', ['amount' => \App\Support\Money::krw($leadProfit['overpay_income'])]) }}@endif</p>
        </div>
        <div class="card border-amber-200 bg-amber-50/30">
            <div class="flex items-center justify-between">
                <span class="text-xs font-semibold text-amber-700">{{ __('admin_dash.lead_recv') }} <span class="font-normal text-gray-400">{{ __('admin_dash.lead_recv_sub') }}</span></span>
                <a href="{{ route('erp.receivables.index') }}" wire:navigate class="text-xs text-violet-600 hover:underline">{{ __('admin_dash.kpi_receivable_link') }}</a>
            </div>
            <div class="mt-1 flex flex-wrap items-baseline gap-x-4 gap-y-1">
                <span class="text-3xl font-bold text-amber-600" data-lead-recv>₩@krw($leadRecv['total_unpaid'])</span>
                <a href="{{ route('erp.receivables.index', ['riskFilter' => 'danger']) }}" wire:navigate class="rounded-full bg-red-100 px-2.5 py-0.5 text-xs font-semibold text-red-700 hover:bg-red-200">{{ __('admin_dash.lead_recv_risk', ['count' => $leadRisk]) }}</a>
            </div>
            <p class="mt-1 text-[11px] text-gray-500">
                {{ __('admin_dash.recv_after') }} <b>₩@krw($leadCls['after_shipping']['unpaid'] ?? 0)</b> ({{ $leadCls['after_shipping']['count'] ?? 0 }}) ·
                {{ __('admin_dash.recv_before') }} ₩@krw($leadCls['before_shipping']['unpaid'] ?? 0) ({{ $leadCls['before_shipping']['count'] ?? 0 }}) ·
                {{ __('admin_dash.recv_grace') }} ₩@krw($leadRecv['grace_unpaid']) ({{ $leadRecv['grace_count'] }}) ·
                <a href="{{ route('erp.receivables.index').'?cancelFilter=cancelled&classification=cancelled_all' }}" wire:navigate class="hover:underline">{{ __('admin_dash.recv_cancel') }} {{ $leadRecv['cancel_active'] }}{{ __('admin_dash.recv_cancel_unit') }}</a>
            </p>
            {{-- 등급별 대수 — 카운트 SQL = Vehicle::scopeAction receivable_{key}. 🚫 기간을 실어 보내지 않는다(jin 2026-09-14) — vehiclesUrlAllTime. 「안전」은 없다(jin 09-14). --}}
            <div class="mt-2 flex flex-wrap gap-1.5">
                @foreach (['caution' => [__('receivable.risk.caution'), 'amber'], 'danger' => [__('receivable.risk.danger'), 'amber'], 'critical' => [__('receivable.risk.critical'), 'red']] as $key => [$label, $badge])
                <a href="{{ $this->vehiclesUrlAllTime(['action' => 'receivable_'.$key]) }}" wire:navigate class="badge badge-{{ $badge }} hover:opacity-80">{{ $label }} {{ number_format($leadRecv['risk_counts'][$key] ?? 0) }}</a>
                @endforeach
            </div>
        </div>
    </div>

    {{-- 큐 4 8-4 — role 탭. 🔀 10-17 탭이 기준일을 정한다 — Livewire `tab` 과 entangle, 바꾸면 updatedTab() 이 dateType 을 덮고 다시 센다. --}}
    <div class="flex flex-wrap gap-1 border-b border-gray-200">
        @foreach ([
            'sales'      => __('admin_dash.tab.sales'),
            'clearance'  => __('admin_dash.tab.clearance'),
            'settlement' => __('admin_dash.tab.settlement'),
            'receivable' => __('admin_dash.tab.receivable'),
        ] as $key => $label)
        <button type="button" @click="setActiveTab('{{ $key }}')"
            :class="activeTab === '{{ $key }}'
                ? 'border-violet-500 text-violet-700 bg-violet-50/50'
                : 'border-transparent text-gray-500 hover:text-gray-800 hover:bg-gray-50'"
            class="border-b-2 px-3 py-2 text-sm font-medium transition">
            {{ $label }}
        </button>
        @endforeach
    </div>

    {{-- 자금 현황 (jin 2026-07-23) — super/대표 전용. 관리자 대시보드는 이미 super/admin gated. --}}
    @if(auth()->user()->canViewCapital())
    @php
        $cap = $this->capitalStatus;
        $eok = function ($n) {
            if ($n === null) { return '—'; }
            $v = $n / 1e8;
            return (abs($v) >= 10 ? number_format($v, 1) : number_format($v, 2)).'억';
        };
    @endphp
    <div class="card">
        {{-- flex-wrap — 폰에서 「자금 현/황」·「보고서 링/크」로 쪼개졌다(2026-10-13). 넓은 화면은 종전과 같다. --}}
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2 whitespace-nowrap">
            <div class="flex items-center gap-2">
                <span class="section-dot bg-violet-500"></span>
                <span class="text-sm font-bold text-gray-800">{{ __('cash.widget_title') }}</span>
                @if($cap['has_data'] ?? false)<span class="text-xs text-gray-400">{{ __('cash.as_of') }} {{ \Illuminate\Support\Carbon::parse($cap['date'])->format('Y-m-d') }}</span>@endif
            </div>
            {{-- 대표에게 보낼 보고서 링크 (안건4 3단계) — 로그인 없이 열리는 서명 링크, 7일 만료. --}}
            @if($cap['has_data'] ?? false)
                <div class="flex items-center gap-3">
                    {{-- 잔액은 그대로 두고 ERP 값만 다시 계산 — 가수금 성격·차량 데이터를 고친 뒤 쓴다.
                         업무 대시보드는 잔고 기입만 담당하고, 보는 건 여기라서 버튼도 여기 둔다(jin 2026-07-31). --}}
                    @if(auth()->user()->canEnterCashBalance())
                        <button type="button" wire:click="recaptureCash"
                                wire:confirm="{{ __('cash.recapture_confirm') }}"
                                class="rounded border border-gray-300 px-2.5 py-1 text-[11px] text-gray-600 hover:bg-gray-50">
                            {{ __('cash.recapture') }}
                        </button>
                    @endif
                    <button type="button" wire:click="copyReportLink"
                            class="text-xs text-violet-600 hover:underline">{{ __('cash.report_link') }}</button>
                </div>
            @endif
        </div>
        @if($reportLink !== '')
            <div class="mb-3 rounded border border-violet-200 bg-violet-50 px-3 py-2">
                <p class="mb-1 text-[11px] text-violet-700">{{ __('cash.report_link_hint', ['days' => \App\Http\Controllers\CapitalReportController::LINK_TTL_DAYS]) }}</p>
                <input type="text" readonly value="{{ $reportLink }}" onclick="this.select()"
                       class="w-full rounded border border-violet-200 bg-white px-2 py-1 font-mono text-[11px] text-gray-700">
            </div>
        @endif
        @if(! ($cap['has_data'] ?? false))
            <p class="text-sm text-gray-400">{{ __('cash.no_data') }}</p>
        @else
        {{-- 자금 카드 3종 — 큰 숫자 아래에 구성 내역을 라벨/값 정렬로 편다(jin 2026-07-31).
             한 줄로 붙이면 길어서 안 읽힌다. 숫자는 tabular-nums 로 자릿수를 맞춘다. --}}
        @php
            // 내역 한 줄. $sign: '+'|'-'|null(중립)
            $capRow = function (string $label, string $value, ?string $sign = null) {
                $color = $sign === '-' ? 'text-red-500' : ($sign === '+' ? 'text-gray-700' : 'text-gray-700');
                return '<div class="flex items-baseline justify-between gap-2"><span class="text-gray-400">'.e($label).'</span>'
                    .'<span class="tabular-nums font-medium '.$color.'">'.($sign === '-' ? '−' : '').e($value).'</span></div>';
            };
        @endphp
        <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
            {{-- ① 통장 현금 --}}
            <div class="rounded-xl border border-gray-200 p-4">
                <p class="text-xs text-gray-500">{{ __('cash.cash') }}</p>
                <p class="mt-1 text-2xl font-extrabold text-gray-800">{{ $eok($cap['cash_krw']) }}</p>
                <div class="mt-3 space-y-1 border-t border-gray-100 pt-2 text-[11px]">
                    {!! $capRow('KRW', number_format($cap['balance_krw'])) !!}
                    {!! $capRow('USD', number_format($cap['balance_usd'], 2)) !!}
                    {!! $capRow('EUR', number_format($cap['balance_eur'], 2)) !!}
                </div>
                {{-- 🏦 마이너스 통장 (jin 2026-08-12) — 한도를 설정한 회사에서만 뜬다. 표시 전용.
                     "지금 얼마나 당겨 썼고 얼마 남았나" 가 가용 자금 판단의 핵심이라 통장 카드에 붙인다. --}}
                @php $od = $cap['overdraft'] ?? null; @endphp
                @if($od)
                    @php
                        $pct = $od['limit'] > 0 ? min(100, round($od['used'] / $od['limit'] * 100)) : 0;
                        $barColor = $od['over'] ? 'bg-red-600' : ($pct >= 80 ? 'bg-red-500' : ($pct >= 50 ? 'bg-amber-500' : 'bg-emerald-500'));
                    @endphp
                    <div class="mt-3 border-t border-gray-100 pt-2">
                        <div class="flex items-baseline justify-between text-[11px]">
                            <span class="text-gray-500">{{ __('cash.overdraft') }}</span>
                            <span class="tabular-nums {{ $od['used'] > 0 ? 'font-semibold text-gray-700' : 'text-gray-400' }}">
                                {{ __('cash.overdraft_used', ['used' => $eok($od['used']), 'limit' => $eok($od['limit'])]) }}
                            </span>
                        </div>
                        <div class="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-gray-100">
                            <div class="h-full rounded-full {{ $barColor }}" style="width: {{ $pct }}%"></div>
                        </div>
                        <div class="mt-1 text-right text-[11px]">
                            @if($od['over'])
                                <span class="font-semibold text-red-600">{{ __('cash.overdraft_over') }}</span>
                            @else
                                <span class="text-gray-500">{{ __('cash.overdraft_headroom', ['n' => $eok($od['headroom'])]) }}</span>
                            @endif
                        </div>
                    </div>
                @endif
            </div>

            {{-- ② 굴리는 총 자금(순자산) — 미판매 재고 + 미수 기준.
                 ⚠️ 계산은 unsold_inventory 인데 화면에 inventory(선적 전)를 찍고 있었다(2026-07-31 수정). --}}
            <div class="rounded-xl border border-gray-200 p-4">
                <p class="text-xs text-gray-500">{{ __('cash.working_capital') }}</p>
                <p class="mt-1 text-2xl font-extrabold text-gray-800">{{ $eok($cap['working_capital_krw']) }}</p>
                <div class="mt-3 space-y-1 border-t border-gray-100 pt-2 text-[11px]">
                    {!! $capRow(__('cash.cash'), $eok($cap['cash_krw'])) !!}
                    {!! $capRow(__('cash.inventory'), $eok($cap['unsold_inventory_krw'] ?? $cap['inventory_krw'])) !!}
                    {!! $capRow(__('cash.receivable'), $eok($cap['receivable_krw'])) !!}
                    @if(($cap['auction_deposit_krw'] ?? 0) > 0)
                        {!! $capRow(__('cash.auction_deposit'), $eok($cap['auction_deposit_krw'])) !!}
                    @endif
                    {!! $capRow(__('cash.payable'), $eok($cap['payable_krw']), '-') !!}
                    @if(($cap['advance_krw'] ?? 0) > 0)
                        {!! $capRow(__('cash.advance'), $eok($cap['advance_krw']), '-') !!}
                    @endif
                </div>
            </div>

            {{-- ③ 원금 대비 손익 --}}
            <div class="rounded-xl border p-4 {{ ($cap['profit_krw'] ?? null) === null ? 'border-gray-200' : (($cap['profit_krw'] >= 0) ? 'border-emerald-200 bg-emerald-50/40' : 'border-red-200 bg-red-50/40') }}">
                {{-- "자산(청산) 관점" 꼬리표는 제거 — 주 지표가 정상 회수 기준으로 바뀌어 모순됐다(jin 2026-07-31). --}}
                <p class="text-xs text-gray-500">{{ __('cash.profit') }}</p>
                @if(($cap['profit_krw'] ?? null) === null)
                    <p class="mt-1 text-lg font-bold text-gray-400">—</p>
                    <p class="mt-1 text-[11px] text-gray-400">{{ __('cash.no_principal') }}</p>
                @else
                    {{-- 주 지표 = 받을 돈을 정상 회수했을 때(jin 2026-07-31).
                         청산 기준만 보여주면 "미수 전액 손실" 가정이라 실제보다 훨씬 나쁘게 읽힌다. --}}
                    @php $netProfit = $cap['net_profit_krw'] ?? $cap['profit_krw']; @endphp
                    <p class="mt-1 text-2xl font-extrabold {{ $netProfit >= 0 ? 'text-emerald-600' : 'text-red-600' }}">{{ $netProfit >= 0 ? '+' : '−' }}{{ $eok(abs($netProfit)) }}</p>
                    <p class="text-[10px] text-gray-400">{{ __('cash.profit_normal') }}</p>
                    <div class="mt-2 rounded-md bg-gray-50 px-2 py-1.5">
                        <div class="flex items-baseline justify-between gap-2 text-[11px]">
                            <span class="text-gray-400">{{ __('cash.profit_worst') }}</span>
                            <span class="tabular-nums font-medium {{ $cap['profit_krw'] >= 0 ? 'text-gray-700' : 'text-red-500' }}">{{ $cap['profit_krw'] >= 0 ? '+' : '−' }}{{ $eok(abs($cap['profit_krw'])) }}</span>
                        </div>
                        <p class="mt-0.5 text-[10px] leading-tight text-gray-400">{{ __('cash.profit_worst_note') }}</p>
                    </div>
                    <div class="mt-3 space-y-1 border-t border-gray-100 pt-2 text-[11px]">
                        {!! $capRow(__('cash.working_capital'), $eok($cap['working_capital_krw'])) !!}
                        {!! $capRow(__('cash.liquidation'), $eok($cap['liquidation_krw'])) !!}
                        {!! $capRow(__('cash.principal'), $eok($cap['principal_krw']), '-') !!}
                        {{-- 대표 자산성 가수금은 원금에 합산된다 — 안 보여주면 "설정값과 다르다"고 오해한다. --}}
                        @if(($cap['principal_breakdown']['owner_advance_krw'] ?? 0) > 0)
                            <div class="flex items-baseline justify-between gap-2 pl-2 text-[10px] text-gray-400">
                                <span>{{ __('cash.principal_base') }}</span>
                                <span class="tabular-nums">{{ $eok($cap['principal_breakdown']['base_krw']) }}</span>
                            </div>
                            <div class="flex items-baseline justify-between gap-2 pl-2 text-[10px] text-gray-400">
                                <span>{{ __('cash.principal_owner') }}</span>
                                <span class="tabular-nums">{{ $eok($cap['principal_breakdown']['owner_advance_krw']) }}</span>
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        </div>
        {{-- 청산가치 구성은 카드가 길어져 아래 한 줄로 — 선수금은 이중계상 제거 항목이라 보여야 한다. --}}
        <p class="mt-2 text-[10px] text-gray-400">
            {{ __('cash.liquidation') }} = {{ __('cash.cash') }} {{ $eok($cap['cash_krw']) }}
            + {{ __('cash.inventory') }} {{ $eok($cap['inventory_krw']) }}
            @if(($cap['advance_payment_krw'] ?? 0) > 0) − {{ __('cash.advance_payment') }} {{ $eok($cap['advance_payment_krw']) }}@endif
            @if(($cap['auction_deposit_krw'] ?? 0) > 0) + {{ __('cash.auction_deposit') }} {{ $eok($cap['auction_deposit_krw']) }}@endif
            − {{ __('cash.payable') }} {{ $eok($cap['payable_krw']) }}
            @if(($cap['advance_krw'] ?? 0) > 0) − {{ __('cash.advance') }} {{ $eok($cap['advance_krw']) }}@endif
        </p>
        @php
            $trend = $this->capitalTrend;
            $liqVals = array_column($trend, 'liquidation');
            $latest = count($liqVals) ? end($liqVals) : null;
            $minV = count($liqVals) ? min($liqVals) : null;
            $maxV = count($liqVals) ? max($liqVals) : null;
            $firstLabel = count($trend) ? $trend[0]['label'] : null;
            $lastLabel = count($trend) ? $trend[count($trend) - 1]['label'] : null;
        @endphp
        <div class="mt-4">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                <p class="text-xs text-gray-500">{{ __('cash.trend_title') }}</p>
                {{-- 집계 단위 토글 (일/주/월/년). 잔액 시점값이라 기간 말 스냅샷만 표시. --}}
                <div class="inline-flex rounded-md border border-gray-200 p-0.5">
                    @foreach(['day', 'week', 'month', 'year'] as $g)
                    <button type="button" wire:click="setTrendGrain('{{ $g }}')"
                        class="rounded px-2 py-0.5 text-[11px] font-medium transition-colors {{ $trendGrain === $g ? 'bg-violet-100 text-violet-700' : 'text-gray-500 hover:text-gray-700' }}">
                        {{ __('cash.grain_'.$g) }}
                    </button>
                    @endforeach
                </div>
            </div>
            @if(count($trend) >= 2)
                {{-- block w-full — CSS 폭을 카드에 고정. 그리기(app.js drawCapitalTrend)는 부모 폭으로 재고 백킹만 dpr 배. --}}
                <canvas id="capitalTrendChart" height="90" class="block w-full" data-trend='@json($trend)'></canvas>
                <p class="mt-1 text-[11px] text-gray-500">
                    {{ __('cash.liquidation') }} <span class="font-semibold text-gray-700">{{ $eok($latest) }}</span>
                    <span class="text-gray-400">· {{ __('cash.trend_range') }} {{ $eok($minV) }}~{{ $eok($maxV) }} · {{ $firstLabel }}~{{ $lastLabel }} ({{ count($trend) }})</span>
                </p>
            @elseif(count($trend) === 1)
                <p class="text-sm font-bold text-gray-700">{{ __('cash.liquidation') }} {{ $eok($latest) }}
                    <span class="text-[11px] font-normal text-gray-400">· {{ $lastLabel }}</span></p>
                <p class="mt-1 text-[11px] text-gray-400">{{ __('cash.trend_accumulating') }}</p>
            @else
                <p class="text-[11px] text-gray-400">{{ __('cash.trend_accumulating') }}</p>
            @endif
        </div>
        @endif
    </div>
    @endif

    @php
        $dateTypeLabel = ['purchase' => __('admin_dash.date_type_short.purchase'), 'sale' => __('admin_dash.date_type_short.sale'), 'shipping' => __('admin_dash.date_type_short.shipping'), 'completed' => __('admin_dash.date_type_short.completed')][$dateType] ?? __('admin_dash.date_type_short.purchase');
    @endphp
    {{-- 매출 KPI — 새회의.txt #7 + 3-B (2026-05-23) — 매출 vs 현금흐름 분리 (회계 표준). --}}
    {{-- 🔀 10-17 — KPI 카드 5장 → 「이 기간의 근거」 한 줄(차량 수·매입합·발생매출·현금회수). 미수 카드는 리드로 올라갔다(기간 무관이라 여기 있으면 두 번 센다). --}}
    <div id="w-kpi" x-show="isWidgetVisible('w-kpi')" class="card flex flex-wrap items-center gap-x-6 gap-y-1 text-sm text-gray-700" data-period-line>
        <span class="text-xs text-gray-400">{{ $dateTypeLabel }} {{ $dateFrom }} ~ {{ $dateTo }}</span>
        <a href="{{ $this->vehiclesUrl() }}" wire:navigate class="hover:underline">{{ __('admin_dash.kpi_vehicles') }} <b class="text-gray-900">{{ number_format($this->kpis['vehicles']) }}{{ __('admin_dash.unit_count') }}</b></a>
        <a href="{{ $this->vehiclesUrl(['action' => 'has_purchase']) }}" wire:navigate class="hover:underline">{{ __('admin_dash.kpi_purchase_total') }} <b class="text-gray-900">₩@krw($this->kpis['purchase_total'])</b></a>
        <a href="{{ $this->vehiclesUrl(['action' => 'has_sale']) }}" wire:navigate class="hover:underline">{{ __('admin_dash.kpi_sale_accrual') }} <b class="text-blue-700">₩@krw($this->kpis['sale_total_krw'])</b> <span class="text-xs text-gray-400">{{ __('admin_dash.kpi_sale_count_link', ['count' => $this->kpis['sale_count']]) }}</span></a>
        <a href="{{ $this->vehiclesUrl(['action' => 'has_sale']) }}" wire:navigate class="hover:underline">{{ __('admin_dash.kpi_cash') }} <b class="text-emerald-700">₩@krw($this->kpis['cash_received_krw'])</b></a>
    </div>

    {{-- 채널별 분포 --}}
    {{-- 큐 16 — w-channel 위젯 제거 (채널 단일화). --}}

    {{-- 진행 단계별 분포 — 큐 2번 파이프라인 카운트 스트립 (탭이 정한 기준일 기준) --}}
    <div id="w-progress" x-show="isWidgetVisible('w-progress')">
        <x-erp.pipeline-strip
            :counts="$this->kpis['by_progress']"
            :url-builder="fn (string $s) => $this->vehiclesUrl(['progressFilter' => $s])"
            :title="__('admin_dash.progress_title')"
            :subtitle="$dateTypeLabel.' '.$dateFrom.' ~ '.$dateTo.' '.__('admin_dash.range_limited')" />
    </div>

    {{-- 큐 4 8-7 — 통관 탭 KPI (clearance 탭에서만 노출) --}}
    <div id="w-clearance" x-show="isWidgetVisible('w-clearance')" class="space-y-4">
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
            {{-- 카운트 SQL과 action SQL 100% 일치 (Vehicle::scopeAction clearance_stuck) --}}
            <a href="{{ $this->vehiclesUrl(['action' => 'clearance_stuck']) }}" wire:navigate
               class="card border-red-200 bg-red-50/30 transition hover:bg-red-50">
                <div class="flex items-center justify-between">
                    <span class="text-xs text-gray-500">{{ __('admin_dash.clearance_stuck') }}</span>
                    <span class="text-xs text-red-600">{{ __('admin_dash.clearance_stuck_days', ['days' => $this->clearanceKpis['stuck_threshold_days']]) }}</span>
                </div>
                <div class="mt-1 text-2xl font-bold text-red-600">
                    {{ number_format($this->clearanceKpis['stuck_count']) }}<span class="ml-1 text-sm font-normal text-gray-500">{{ __('admin_dash.unit_count') }}</span>
                </div>
                <p class="mt-1 text-[11px] text-gray-400">{{ __('admin_dash.clearance_stuck_note') }}</p>
            </a>
            {{-- 카운트 SQL = Vehicle::scopeAction export_declaration_upload_needed --}}
            <a href="{{ $this->vehiclesUrl(['action' => 'export_declaration_upload_needed']) }}" wire:navigate
               class="card transition hover:bg-gray-50">
                <div class="flex items-center justify-between">
                    <span class="text-xs text-gray-500">{{ __('admin_dash.clearance_unfiled') }}</span>
                    <span class="text-xs text-amber-500">{{ __('admin_dash.clearance_unfiled_badge') }}</span>
                </div>
                <div class="mt-1 text-2xl font-bold text-amber-600">
                    {{ number_format($this->clearanceKpis['unfiled_count']) }}<span class="ml-1 text-sm font-normal text-gray-500">{{ __('admin_dash.unit_count') }}</span>
                </div>
                <p class="mt-1 text-[11px] text-gray-400">{{ __('admin_dash.clearance_unfiled_note') }}</p>
            </a>
            <div class="card">
                <div class="section-header">
                    <span class="section-dot bg-blue-500"></span>
                    <span class="section-title">{{ __('admin_dash.forwarder_top') }}</span>
                </div>
                @if (empty($this->clearanceKpis['forwarder_top']))
                <p class="mt-3 text-sm text-gray-400">{{ __('admin_dash.forwarder_empty') }}</p>
                @else
                <ul class="mt-2 space-y-1 text-xs">
                @foreach ($this->clearanceKpis['forwarder_top'] as $row)
                    <li class="flex items-center justify-between">
                        <span class="text-gray-700">{{ $row['name'] }}</span>
                        <span class="font-mono font-semibold text-blue-600">{{ $row['count'] }}{{ __('admin_dash.unit_count') }}</span>
                    </li>
                @endforeach
                </ul>
                @endif
            </div>
        </div>
    </div>

    {{-- 큐 4 8-5 — 정산 탭 KPI (settlement 탭에서만 노출) --}}
    <div id="w-settlement" x-show="isWidgetVisible('w-settlement')" class="space-y-4">
        {{-- 정산 KPI 카드 3종 — flex-wrap으로 가로 배치 --}}
        <div class="flex flex-wrap gap-3">
            <div class="card min-w-[260px] flex-1">
                <div class="flex items-center justify-between">
                    <span class="text-xs text-gray-500">{{ __('admin_dash.settle_payout_pending') }}</span>
                    <span class="text-xs text-amber-500">{{ __('admin_dash.settle_payout_badge') }}</span>
                </div>
                <div class="mt-1 text-2xl font-bold text-amber-600">
                    @krw($this->settlementKpis['payout_pending'])<span class="ml-1 text-sm font-normal text-gray-500">{{ __('admin_dash.unit_won') }}</span>
                </div>
                <p class="mt-1 text-[11px] text-gray-400">{{ __('admin_dash.settle_payout_note') }}</p>
            </div>
            <div class="card min-w-[260px] flex-1">
                <div class="flex items-center justify-between">
                    <span class="text-xs text-gray-500">{{ __('admin_dash.settle_margin_rate') }}</span>
                    <span class="text-xs text-violet-500">{{ __('admin_dash.settle_margin_badge') }}</span>
                </div>
                <div class="mt-1 text-2xl font-bold text-violet-600">
                    {{ number_format($this->settlementKpis['avg_margin_rate'] * 100, 1) }}<span class="ml-1 text-sm font-normal text-gray-500">%</span>
                </div>
                <p class="mt-1 text-[11px] text-gray-400">{{ __('admin_dash.settle_margin_note') }}</p>
            </div>
            {{-- 큐 16 — '채널별 평균 마진' 카드 제거 (채널 단일화). --}}
        </div>

        {{-- 인원별 정산지급액 월별 stacked bar --}}
        <div class="card">
            <div class="section-header">
                <span class="section-dot bg-emerald-500"></span>
                <span class="section-title">{{ __('admin_dash.settle_monthly_title_pre') }}<span x-text="chartData.settlement.year"></span>{{ __('admin_dash.settle_monthly_title_post') }}</span>
            </div>
            <div wire:ignore class="mt-3 h-72">
                <canvas x-ref="settlementMonthlyCanvas"></canvas>
            </div>
            <p class="mt-2 text-[11px] text-gray-400">{{ __('admin_dash.settle_monthly_note') }}</p>
        </div>

        {{-- 회사이익 (2026-07-06 재피벗 ④) — 회사순이익 + type별 환차귀속 --}}
        @php $cp = $this->companyProfit; @endphp
        <div class="flex flex-wrap gap-3">
            <div class="card min-w-[260px] flex-1">
                <div class="flex items-center justify-between">
                    <span class="text-xs text-gray-500">{{ __('admin_dash.company_net') }} <span class="text-[10px] text-gray-400">· {{ __('admin_dash.company_net_lens') }}</span></span>
                    <span class="text-xs text-emerald-500">{{ __('admin_dash.company_net_badge') }}</span>
                </div>
                <div class="mt-1 text-2xl font-bold {{ $cp['company_net'] >= 0 ? 'text-emerald-600' : 'text-red-600' }}">
                    @krw($cp['company_net'])<span class="ml-1 text-sm font-normal text-gray-500">{{ __('admin_dash.unit_won') }}</span>
                </div>
                <p class="mt-1 text-[11px] text-gray-400">
                    {{ __('admin_dash.company_net_breakdown', ['margin' => number_format($cp['margin_sum']), 'payout' => number_format($cp['payout_sum']), 'shipping' => number_format($cp['shipping_sum']), 'labor' => number_format($cp['common_labor'] ?? 0)]) }}
                </p>
                @if($cp['fx_absorbed'] !== 0)
                <p class="mt-0.5 text-[11px] text-gray-400">{{ __('admin_dash.company_fx_absorbed', ['fx' => number_format($cp['fx_absorbed'])]) }}</p>
                @endif
                @if(($cp['company_fx'] ?? 0) !== 0)
                {{-- 💱 환차손익(회사) — 환차를 정산에서 뺀 정산분(2026-11-17). 회사 순이익에 이미 더해져 있다 --}}
                <p class="mt-0.5 text-[11px] {{ $cp['company_fx'] >= 0 ? 'text-emerald-600' : 'text-red-600' }}" data-company-fx>{{ __('admin_dash.company_fx_line', ['fx' => ($cp['company_fx'] >= 0 ? '+' : '').number_format($cp['company_fx'])]) }}</p>
                @endif
                @if(($cp['domestic_profit'] ?? 0) !== 0)
                <p class="mt-0.5 text-[11px] text-emerald-600" data-domestic-profit>{{ __('admin_dash.company_domestic_profit', ['amount' => number_format($cp['domestic_profit'])]) }}</p>
                @endif
                @if(($cp['overpay_income'] ?? 0) !== 0)
                <p class="mt-0.5 text-[11px] text-emerald-600" data-overpay-income>{{ __('admin_dash.company_overpay_income', ['amount' => number_format($cp['overpay_income'])]) }}</p>
                @endif
            </div>
        </div>

        {{-- 2차 정산 마감 대기 + 재고 2분류 (jin 2026-07-26) — 회계 마감 지연·자본 묶임 가시성 --}}
        @php $sec = $this->secondarySettlement; $inv = $this->inventorySplit; @endphp
        <div class="flex flex-wrap gap-3">
            <div class="card min-w-[240px] flex-1">
                <span class="text-xs text-gray-500">{{ __('admin_dash.secondary_pending') }}</span>
                <div class="mt-1 text-2xl font-bold text-violet-600">{{ $sec['pending'] }}<span class="ml-1 text-sm font-normal text-gray-500">{{ __('admin_dash.unit_count') }}</span></div>
                <p class="mt-1 text-[11px] text-gray-400">{{ __('admin_dash.secondary_carryover', ['amount' => number_format($sec['carryover_net'])]) }}</p>
            </div>
            <div class="card min-w-[240px] flex-1">
                <span class="text-xs text-gray-500">{{ __('admin_dash.inventory_split') }}</span>
                <div class="mt-1 flex gap-6">
                    <div>
                        <div class="text-lg font-bold text-amber-600">{{ $inv['general_count'] }}<span class="ml-0.5 text-xs font-normal text-gray-500">{{ __('admin_dash.unit_count') }}</span></div>
                        <p class="text-[11px] text-gray-400">{{ __('admin_dash.inv_general') }} @krw($inv['general_krw']){{ __('admin_dash.unit_won') }}</p>
                    </div>
                    <div>
                        <div class="text-lg font-bold text-blue-600">{{ $inv['preship_count'] }}<span class="ml-0.5 text-xs font-normal text-gray-500">{{ __('admin_dash.unit_count') }}</span></div>
                        <p class="text-[11px] text-gray-400">{{ __('admin_dash.inv_preship') }} @krw($inv['preship_krw']){{ __('admin_dash.unit_won') }}</p>
                    </div>
                </div>
            </div>
        </div>

        {{-- 인원별 회사기여 랭킹 (회사 기여 = 총마진 − 실지급(급여·인센티브 포함) − 발송비 · 지분율 = 기여 ÷ |기여 합|, 월정산 v3) --}}
        <div class="card">
            <div class="section-header">
                <span class="section-dot bg-teal-500"></span>
                <span class="section-title">{{ __('admin_dash.company_contrib_title') }}</span>
            </div>
            @if(count($cp['ranking']) === 0)
            <p class="mt-3 text-sm text-gray-400">{{ __('admin_dash.company_contrib_empty') }}</p>
            @else
            {{-- 표 머리 (jin 2026-10-09 「항목이 뭘 뜻하는지 TH 가 있어야」) · 게이지 없음 --}}
            {{-- 폰: 열 7개가 390px 에 눌려 「프리랜서」가 세로로 쪼개졌다 → 최소폭을 주고 가로 스크롤(2026-10-13). --}}
            <div class="mt-3 overflow-x-auto">
            <table class="w-full min-w-[560px] whitespace-nowrap text-sm">
                <thead>
                    <tr class="text-[11px] text-gray-500">
                        <th class="py-1 pr-2 text-left font-medium">{{ __('admin_dash.contrib_th_rank') }}</th>
                        <th class="py-1 pr-2 text-left font-medium">{{ __('admin_dash.contrib_th_name') }}</th>
                        <th class="py-1 pr-2 text-right font-medium">{{ __('admin_dash.contrib_th_count') }}</th>
                        <th class="py-1 pr-2 text-right font-medium">{{ __('admin_dash.contrib_payout') }}</th>
                        <th class="py-1 pr-2 text-right font-medium">{{ __('admin_dash.contrib_th_contribution') }}</th>
                        <th class="py-1 pr-2 text-right font-medium">{{ __('admin_dash.contrib_th_ratio') }}</th>
                        <th class="py-1 text-right font-medium">{{ __('admin_dash.contrib_th_share') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                @foreach($cp['ranking'] as $i => $row)
                <tr data-contrib-row="{{ $row['salesman_id'] ?? '' }}">
                    <td class="py-2 pr-2"><span class="inline-flex h-5 w-5 items-center justify-center rounded-full bg-teal-50 text-[11px] font-semibold text-teal-700">{{ $i + 1 }}</span></td>
                    {{-- 🔗 이름 → 정산관리 그 담당자 카드 (jin 2026-10-08 「앵커를 달아달란거지」) --}}
                    <td class="py-2 pr-2 text-gray-700">@if(!empty($row['link']))<a href="{{ $row['link'] }}" wire:navigate class="font-medium hover:text-violet-700 hover:underline">{{ $row['name'] }}</a>@else{{ $row['name'] }}@endif</td>
                    <td class="py-2 pr-2 text-right text-[11px] text-gray-400">{{ $row['count'] }}{{ __('admin_dash.unit_count') }}</td>
                    <td class="py-2 pr-2 text-right font-mono text-gray-700">@krw($row['payout'] ?? 0)</td>
                    <td class="py-2 pr-2 text-right font-mono font-semibold {{ $row['contribution'] >= 0 ? 'text-emerald-600' : 'text-red-600' }}">@krw($row['contribution'])</td>
                    <td class="py-2 pr-2 text-right font-mono {{ ($row['profit_multiple'] ?? 0) < 0 ? 'text-red-600' : 'text-gray-700' }}" data-profit-multiple>@if(($row['profit_multiple'] ?? null) !== null){{ $row['profit_multiple'] < 0 ? '−' : '+' }}{{ number_format(abs($row['profit_multiple']), 1) }}{{ __('payout_card.times') }}@else<span class="text-[10px] text-gray-400">{{ __('admin_dash.contrib_ratio_na') }}</span>@endif</td>
                    <td class="py-2 text-right font-mono {{ ($row['share'] ?? 0) < 0 ? 'text-red-600' : 'text-gray-700' }}" data-share>@if(($row['share'] ?? null) !== null){{ $row['share'] < 0 ? '−' : '' }}{{ number_format(abs($row['share']), 1) }}%@else—@endif</td>
                </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            @endif
            @if(($cp['common_labor'] ?? 0) !== 0)
            <p class="mt-2 text-[11px] text-gray-500" data-common-labor>{{ __('admin_dash.common_labor', ['amount' => number_format($cp['common_labor'])]) }}</p>
            @endif
            <p class="mt-2 text-[11px] text-gray-400">{{ __('admin_dash.company_contrib_note') }}</p>
        </div>
    </div>

    {{-- 큐 4 8-3 — 담당자별 성과 차트 (상위 10명, dateType 기준) --}}
    <div id="w-salesman" x-show="isWidgetVisible('w-salesman')" class="grid grid-cols-1 gap-4 xl:grid-cols-2">
        <div class="card">
            <div class="section-header">
                <span class="section-dot bg-purple-500"></span>
                <span class="section-title">{{ __('admin_dash.salesman_count_title') }}</span>
            </div>
            <div wire:ignore class="mt-3 h-64">
                <canvas x-ref="salesmanCountCanvas"></canvas>
            </div>
            <p class="mt-2 text-[11px] text-gray-400">{{ $dateTypeLabel }} {{ $dateFrom }} ~ {{ $dateTo }} {{ __('admin_dash.salesman_count_note') }}</p>
        </div>
        <div class="card">
            <div class="section-header">
                <span class="section-dot bg-emerald-500"></span>
                <span class="section-title">{{ __('admin_dash.salesman_krw_title') }}</span>
            </div>
            <div wire:ignore class="mt-3 h-64">
                <canvas x-ref="salesmanKrwCanvas"></canvas>
            </div>
            <p class="mt-2 text-[11px] text-gray-400">{{ __('admin_dash.salesman_krw_note') }}</p>
        </div>
    </div>

    {{-- 큐 4 8-2 — 연간 월별 차트 2개 (X축: 1~12월, 기준 연도: dateFrom의 year) --}}
    <div id="w-monthly" x-show="isWidgetVisible('w-monthly')" class="grid grid-cols-1 gap-4 xl:grid-cols-2">
        <div class="card">
            <div class="section-header">
                <span class="section-dot bg-violet-500"></span>
                <span class="section-title">{{ __('admin_dash.monthly_count_title_pre') }}<span x-text="chartData.year"></span>{{ __('admin_dash.monthly_count_title_post') }}</span>
            </div>
            <div wire:ignore class="mt-3 h-64">
                <canvas x-ref="monthlyCountsCanvas"></canvas>
            </div>
            <p class="mt-2 text-[11px] text-gray-400">{{ __('admin_dash.monthly_count_note') }}</p>
        </div>
        <div class="card">
            <div class="section-header">
                <span class="section-dot bg-blue-500"></span>
                <span class="section-title">{{ __('admin_dash.monthly_sales_title_pre') }}<span x-text="chartData.year"></span>{{ __('admin_dash.monthly_sales_title_post') }}</span>
            </div>
            <div wire:ignore class="mt-3 h-64">
                <canvas x-ref="monthlySalesCanvas"></canvas>
            </div>
            <p class="mt-2 text-[11px] text-gray-400">{{ __('admin_dash.monthly_sales_note') }}</p>
        </div>
    </div>

    {{-- 큐 4 8-6 — 채권 탭. 위험도 카운트 + 담당자/바이어 TOP 10 + receivables 화면 링크 --}}
    <div x-show="activeTab === 'receivable'" class="space-y-4">
        {{-- 화면 위 날짜 필터가 채권 탭엔 안 걸린다는 걸 명시 (jin 2026-08-20).
             안 적으면 "기간을 바꿔도 숫자가 그대로" 를 버그로 읽는다 — 반대로 예전엔 기간이 걸려서
             대표 알림톡과 2.5배 어긋나 있었다. --}}
        <p class="text-[11px] text-gray-400">{{ __('admin_dash.recv_period_note') }}</p>

        {{-- 🔀 10-17 — 총 미수·결제대기·매입취소·등급 카드 줄은 **리드 카드(받을 돈)로 올라갔다**(같은 숫자 두 번 금지).
             등급 링크는 거기서도 vehiclesUrlAllTime 이다(jin 2026-09-14 기간 안 실음). 「안전」 카드는 09-14 에 내렸고 🚫 다시 넣지 말 것. --}}

        {{-- 큐 10 확장 — G3 미수 분류 카드 3개 (회의록 v5 §G3, 사용자 결정 2026-05-18) --}}
        @php $cls = $this->receivableKpis['classification'] ?? []; @endphp
        <div class="flex flex-wrap gap-3">
            <a href="{{ route('erp.receivables.index', ['classification' => 'before_shipping']) }}" wire:navigate
               class="card min-w-[200px] flex-1 transition hover:bg-gray-50">
                <div class="text-xs text-gray-500">{{ __('admin_dash.recv_before') }}</div>
                <div class="mt-1 text-2xl font-bold text-blue-700">@krw($cls['before_shipping']['unpaid'] ?? 0)<span class="ml-1 text-sm font-normal text-gray-500">{{ __('admin_dash.unit_won') }}</span></div>
                <p class="mt-1 text-[11px] text-gray-400">{{ __('admin_dash.recv_before_note', ['count' => $cls['before_shipping']['count'] ?? 0]) }}@if(($cls['before_shipping']['share_pct'] ?? null) !== null) · {{ __('admin_dash.recv_share', ['pct' => $cls['before_shipping']['share_pct']]) }}@endif</p>
            </a>
            <a href="{{ route('erp.receivables.index', ['classification' => 'after_shipping']) }}" wire:navigate
               class="card min-w-[200px] flex-1 transition hover:bg-gray-50">
                <div class="text-xs text-gray-500">{{ __('admin_dash.recv_after') }}</div>
                <div class="mt-1 text-2xl font-bold text-amber-700">@krw($cls['after_shipping']['unpaid'] ?? 0)<span class="ml-1 text-sm font-normal text-gray-500">{{ __('admin_dash.unit_won') }}</span></div>
                <p class="mt-1 text-[11px] text-gray-400">{{ __('admin_dash.recv_after_note', ['count' => $cls['after_shipping']['count'] ?? 0]) }}@if(($cls['after_shipping']['share_pct'] ?? null) !== null) · {{ __('admin_dash.recv_share', ['pct' => $cls['after_shipping']['share_pct']]) }}@endif</p>
            </a>
            <a href="{{ route('erp.receivables.index', ['classification' => 'deposit']) }}" wire:navigate
               class="card min-w-[200px] flex-1 transition hover:bg-gray-50">
                <div class="text-xs text-gray-500">{{ __('admin_dash.recv_deposit') }}</div>
                <div class="mt-1 text-2xl font-bold text-violet-700">@krw($cls['deposit']['unpaid'] ?? 0)<span class="ml-1 text-sm font-normal text-gray-500">{{ __('admin_dash.unit_won') }}</span></div>
                <p class="mt-1 text-[11px] text-gray-400">{{ __('admin_dash.recv_deposit_note', ['count' => $cls['deposit']['count'] ?? 0]) }}</p>
            </a>
        </div>

        {{-- 담당자 TOP 10 / 바이어 TOP 10 테이블 2개 --}}
        <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">
            <div class="card">
                <div class="section-header">
                    <span class="section-dot bg-violet-500"></span>
                    <span class="section-title">{{ __('admin_dash.recv_salesman_top') }}</span>
                </div>
                @if (empty($this->receivableKpis['salesman_top']))
                <p class="mt-3 text-sm text-gray-400">{{ __('admin_dash.recv_empty') }}</p>
                @else
                <table class="mt-3 w-full text-xs">
                    <thead>
                        <tr class="border-b border-gray-200 text-gray-500">
                            <th class="py-1.5 text-left">{{ __('admin_dash.recv_col_salesman') }}</th>
                            <th class="py-1.5 text-right">{{ __('admin_dash.recv_col_unpaid') }}</th>
                            <th class="py-1.5 text-right">{{ __('admin_dash.recv_col_rate') }}</th>
                            <th class="py-1.5 text-right">{{ __('admin_dash.recv_col_vehicle') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach ($this->receivableKpis['salesman_top'] as $row)
                        <tr class="{{ $row['unpaid_rate'] >= 50 ? 'bg-amber-50' : '' }}">
                            <td class="py-1.5">{{ $row['name'] }}</td>
                            <td class="py-1.5 text-right font-mono">@krw($row['unpaid'])</td>
                            <td class="py-1.5 text-right font-semibold {{ $row['unpaid_rate'] >= 50 ? 'text-amber-700' : 'text-gray-700' }}">{{ $row['unpaid_rate'] }}%</td>
                            <td class="py-1.5 text-right text-gray-500">{{ $row['vehicle_count'] }}{{ __('admin_dash.unit_count') }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                @endif
            </div>
            <div class="card">
                <div class="section-header">
                    <span class="section-dot bg-blue-500"></span>
                    <span class="section-title">{{ __('admin_dash.recv_buyer_top') }}</span>
                </div>
                @if (empty($this->receivableKpis['buyer_top']))
                <p class="mt-3 text-sm text-gray-400">{{ __('admin_dash.recv_empty') }}</p>
                @else
                <table class="mt-3 w-full text-xs">
                    <thead>
                        <tr class="border-b border-gray-200 text-gray-500">
                            <th class="py-1.5 text-left">{{ __('admin_dash.recv_col_buyer') }}</th>
                            <th class="py-1.5 text-right">{{ __('admin_dash.recv_col_unpaid') }}</th>
                            <th class="py-1.5 text-right">{{ __('admin_dash.recv_col_rate') }}</th>
                            <th class="py-1.5 text-right">{{ __('admin_dash.recv_col_vehicle') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach ($this->receivableKpis['buyer_top'] as $row)
                        <tr class="{{ $row['unpaid_rate'] >= 50 ? 'bg-amber-50' : '' }}">
                            <td class="py-1.5">{{ $row['name'] }}</td>
                            <td class="py-1.5 text-right font-mono">@krw($row['unpaid'])</td>
                            <td class="py-1.5 text-right font-semibold {{ $row['unpaid_rate'] >= 50 ? 'text-amber-700' : 'text-gray-700' }}">{{ $row['unpaid_rate'] }}%</td>
                            <td class="py-1.5 text-right text-gray-500">{{ $row['vehicle_count'] }}{{ __('admin_dash.unit_count') }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                @endif
            </div>
        </div>

        {{-- 채권관리 상세 링크 --}}
        <div class="card border-violet-200 bg-violet-50/30">
            <p class="text-sm text-gray-700">{{ __('admin_dash.recv_link_card') }}</p>
            <a href="{{ route('erp.receivables.index') }}" wire:navigate
               class="mt-2 inline-flex items-center gap-1.5 rounded-md bg-violet-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-violet-700">
                {{ __('admin_dash.recv_link_btn') }}
            </a>
        </div>
    </div>

    <p class="text-xs text-gray-400" x-show="activeTab !== 'receivable'">
        {{ __('admin_dash.footer_pre') }}<a href="{{ route('erp.receivables.index') }}" wire:navigate class="text-violet-600 hover:underline">{{ __('admin_dash.footer_link') }}</a>{{ __('admin_dash.footer_post') }}
    </p>

    {{-- 위젯 설정 슬라이드 패널 --}}
    <div x-show="settingsOpen" x-cloak class="fixed inset-0 z-50 flex justify-end">
        <div class="absolute inset-0 bg-black/30" @click="settingsOpen = false"></div>
        <div
            x-show="settingsOpen"
            x-transition:enter="transition ease-out duration-300"
            x-transition:enter-start="translate-x-full"
            x-transition:enter-end="translate-x-0"
            x-transition:leave="transition ease-in duration-200"
            x-transition:leave-start="translate-x-0"
            x-transition:leave-end="translate-x-full"
            class="relative z-10 h-full w-80 overflow-y-auto bg-white p-6 shadow-xl">

            <div class="mb-6 flex items-center justify-between">
                <h3 class="font-bold text-gray-800">{{ __('admin_dash.widget_settings') }}</h3>
                <x-erp.modal-close @click="settingsOpen = false" />
            </div>

            <p class="mb-4 text-xs text-gray-500">{{ __('admin_dash.widget_panel_hint') }}</p>

            <div class="space-y-4">
                <template x-for="w in widgetList" :key="w.key">
                    <label class="flex items-center justify-between">
                        <span class="text-sm text-gray-700" x-text="w.label"></span>
                        <button @click="toggleWidget(w.key)" type="button"
                            :class="widgets[w.key] ? 'bg-[var(--color-primary)]' : 'bg-gray-300'"
                            class="relative inline-flex h-5 w-9 items-center rounded-full transition-colors">
                            <span :class="widgets[w.key] ? 'translate-x-5' : 'translate-x-1'"
                                class="inline-block h-3 w-3 transform rounded-full bg-white transition-transform"></span>
                        </button>
                    </label>
                </template>
            </div>
        </div>
    </div>

    {{-- Chart.js v4 (my-crm 패턴과 동일 CDN) --}}
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
    <script>
        // 차트 금액 축약 포맷 — 로케일별 (ko: 억/만 / en: K/M/B). krw 헬퍼·formatKrw 와 동일 규칙.
        // 🐛 2026-12-03 (jin «전월 누르면 위젯 설정이 뜨고 화면이 멈춘다 — 새로고침하면 정상») — 이 스크립트는 **다시 실행돼도 안전해야 한다.**
        //    다른 메뉴에 갔다가 돌아오면(wire:navigate) 본문 스크립트가 한 번 더 실행되는데, 맨 위 `const` 는 두 번째에
        //    「이미 선언됨」 오류로 스크립트 전체를 죽인다 → 옛 adminDashboard(옛 컴포넌트 id 가 박힘)가 남아 x-data 가 빈 채로 뜨고,
        //    첫 서버 요청 뒤 위젯 설정 패널의 숨김이 풀려 화면을 덮는다(닫히지도 않는다). 그래서 맨 위 선언은 `var` 만 쓴다.
        //    가드 = AdminDashboardChartReadyTest::test_inline_script_survives_being_run_twice.
        var krwLocale = '{{ app()->getLocale() }}';
        var axisKrwFmt = krwLocale === 'en'
            ? (v) => v >= 1e9 ? (v / 1e9).toFixed(1).replace(/\.0$/, '') + 'B' : v >= 1e6 ? (v / 1e6).toFixed(1).replace(/\.0$/, '') + 'M' : v >= 1e3 ? Math.round(v / 1e3).toLocaleString() + 'K' : Math.round(v).toLocaleString()
            : (v) => v >= 1e8 ? (v / 1e8).toFixed(1) + '억' : Math.round(v / 1e4).toLocaleString() + '만';

        function adminDashboard() {
            return {
                settingsOpen: false,
                widgets: {},
                widgetList: [
                    { key: 'w-kpi',        label: '{{ __('admin_dash.widget.kpi') }}' },
                    // 큐 16 — w-channel 제거
                    { key: 'w-progress',   label: '{{ __('admin_dash.widget.progress') }}' },
                    { key: 'w-monthly',    label: '{{ __('admin_dash.widget.monthly') }}' },
                    { key: 'w-salesman',   label: '{{ __('admin_dash.widget.salesman') }}' },
                    { key: 'w-settlement', label: '{{ __('admin_dash.widget.settlement') }}' },
                    { key: 'w-clearance',  label: '{{ __('admin_dash.widget.clearance') }}' },
                ],
                // 큐 4 8-4·8-5·8-7·8-8 — 탭별 노출 위젯 매핑
                // 점검 — 전체↔영업 통합 (영업이 회사 전체 흐름을 다 포함). 활성 탭 기본=영업.
                activeTab: @entangle('tab').live,   // 🔀 10-17 — 서버 `tab` 과 묶는다(탭 = 기준일). localStorage 는 다음 방문의 첫 탭.
                tabWidgets: {
                    sales:      ['w-kpi', 'w-progress', 'w-monthly', 'w-salesman'],
                    clearance:  ['w-kpi', 'w-progress', 'w-clearance'],
                    settlement: ['w-kpi', 'w-settlement'],
                    receivable: [],  // 채권 탭은 기간 무관 — 기간 근거 줄도 안 보인다(10-17). 총 미수는 리드 카드.
                },
                chartData: {
                    monthly: @js($this->monthlyChartData),
                    salesman: @js($this->salesmanPerformance),
                    settlement: @js($this->settlementKpis),
                },
                charts: { monthlyCounts: null, monthlySales: null, salesmanCount: null, salesmanKrw: null, settlementMonthly: null },
                init() {
                    const saved = localStorage.getItem('car_erp_admin_dashboard_widgets');
                    const parsed = saved ? JSON.parse(saved) : {};
                    this.widgetList.forEach(w => {
                        this.widgets[w.key] = parsed[w.key] !== undefined ? parsed[w.key] : true;
                    });

                    const savedTab = localStorage.getItem('car_erp_admin_dashboard_tab');
                    // 'all' 탭 폐기 (전체↔영업 통합) — 옛 사용자는 sales로 마이그레이션
                    if (savedTab === 'all') {
                        this.activeTab = 'sales';
                        localStorage.setItem('car_erp_admin_dashboard_tab', 'sales');
                    } else if (savedTab && this.tabWidgets[savedTab] && savedTab !== this.activeTab && ! window.location.search.includes('tab=')) {
                        this.activeTab = savedTab;   // entangle 이 서버로 밀어 updatedTab() → 기준일·숫자 재계산
                    }

                    // 초기 차트 렌더 — DOM 안착 후 (월별 차트 위젯이 꺼져 있어도 ref는 존재)
                    this.whenChartReady(() => this.renderCharts());

                    // 큐 4 8-2 — 조회 버튼 적용 시 charts-refresh 이벤트로 데이터 푸시
                    Livewire.on('charts-refresh', (event) => {
                        this.chartData = event.data;
                        this.whenChartReady(() => this.renderCharts());
                    });
                },
                isWidgetVisible(key) {
                    return (this.widgets[key] ?? true) && (this.tabWidgets[this.activeTab] || []).includes(key);
                },
                setActiveTab(tab) {
                    this.activeTab = tab;
                    localStorage.setItem('car_erp_admin_dashboard_tab', tab);
                    // 탭 전환으로 새로 visible 된 canvas의 0x0 → 재렌더링
                    this.whenChartReady(() => this.renderCharts());
                },
                toggleWidget(key) {
                    this.widgets[key] = !this.widgets[key];
                    localStorage.setItem('car_erp_admin_dashboard_widgets', JSON.stringify(this.widgets));
                    // 차트 위젯이 켜질 때 canvas가 0x0이었던 경우 재렌더링
                    if (['w-monthly', 'w-salesman', 'w-settlement'].includes(key) && this.widgets[key]) {
                        this.whenChartReady(() => this.renderCharts());
                    }
                },
                // 🔑 Chart.js 는 이 컴포넌트 안의 <script src> 로 온다. wire:navigate 로 들어오면 Livewire 가
                //    body 의 script 태그를 복제해 **비동기로** 로드하고 Alpine 은 그걸 기다리지 않는다 →
                //    init() 시점에 `Chart` 가 없어 renderCharts() 가 조용히 return → «새로고침해야 그래프가 뜬다»
                //    (jin 2026-09-22, ssancarerp 상시 재현). F5 는 script 가 동기라 멀쩡했다.
                //    ⇒ Chart 가 정의될 때까지 100ms 간격으로 기다렸다가 그린다(최대 10초). 가드 = AdminDashboardChartReadyTest.
                whenChartReady(cb) {
                    if (typeof Chart !== 'undefined') { this.$nextTick(cb); return; }
                    let tries = 0;
                    const timer = setInterval(() => {
                        if (typeof Chart !== 'undefined') {
                            clearInterval(timer);
                            this.$nextTick(cb);
                        } else if (++tries >= 100) {
                            clearInterval(timer);
                        }
                    }, 100);
                },
                renderCharts() {
                    if (typeof Chart === 'undefined') return;
                    this.renderMonthlyCharts();
                    this.renderSalesmanCharts();
                    this.renderSettlementChart();
                },
                renderMonthlyCharts() {
                    const m = this.chartData.monthly;

                    // 월별 차량 대수 — bar 3색
                    const c1 = this.$refs.monthlyCountsCanvas;
                    if (c1) {
                        if (this.charts.monthlyCounts) this.charts.monthlyCounts.destroy();
                        this.charts.monthlyCounts = new Chart(c1, {
                            type: 'bar',
                            data: {
                                labels: m.labels,
                                datasets: [
                                    { label: '{{ __('admin_dash.chart.purchase') }}',    data: m.counts.purchase,  backgroundColor: 'rgba(59, 130, 246, 0.7)',  maxBarThickness: 20 },
                                    { label: '{{ __('admin_dash.chart.sale') }}',    data: m.counts.sale,      backgroundColor: 'rgba(139, 92, 246, 0.7)',  maxBarThickness: 20 },
                                    { label: '{{ __('admin_dash.chart.completed') }}', data: m.counts.completed, backgroundColor: 'rgba(16, 185, 129, 0.7)',  maxBarThickness: 20 },
                                ],
                            },
                            options: {
                                responsive: true, maintainAspectRatio: false,
                                plugins: { legend: { position: 'bottom', labels: { font: { size: 11 } } } },
                                scales: { y: { beginAtZero: true, ticks: { precision: 0 } } },
                            },
                        });
                    }

                    // 월별 판매가 KRW — line
                    const c2 = this.$refs.monthlySalesCanvas;
                    if (c2) {
                        if (this.charts.monthlySales) this.charts.monthlySales.destroy();
                        this.charts.monthlySales = new Chart(c2, {
                            type: 'line',
                            data: {
                                labels: m.labels,
                                datasets: [{
                                    label: '{{ __('admin_dash.chart.sales_krw') }}',
                                    data: m.sales_krw,
                                    borderColor: 'rgba(59, 130, 246, 1)',
                                    backgroundColor: 'rgba(59, 130, 246, 0.1)',
                                    fill: true,
                                    tension: 0.3,
                                }],
                            },
                            options: {
                                responsive: true, maintainAspectRatio: false,
                                plugins: {
                                    legend: { display: false },
                                    tooltip: { callbacks: { label: (ctx) => '₩ ' + ctx.parsed.y.toLocaleString() } },
                                },
                                scales: {
                                    y: { beginAtZero: true, ticks: { callback: axisKrwFmt } },
                                },
                            },
                        });
                    }
                },
                renderSettlementChart() {
                    const s = this.chartData.settlement;
                    if (!s || !s.monthly) return;

                    const c = this.$refs.settlementMonthlyCanvas;
                    if (!c) return;
                    if (this.charts.settlementMonthly) this.charts.settlementMonthly.destroy();
                    // stacked bar의 각 dataset에 maxBarThickness 주입 (서버에서 못 보내므로 client에서)
                    const stackedDatasets = s.monthly.datasets.map(d => ({ ...d, maxBarThickness: 32 }));
                    this.charts.settlementMonthly = new Chart(c, {
                        type: 'bar',
                        data: { labels: s.monthly.labels, datasets: stackedDatasets },
                        options: {
                            responsive: true, maintainAspectRatio: false,
                            plugins: {
                                legend: { position: 'bottom', labels: { font: { size: 11 }, boxWidth: 12 } },
                                tooltip: { callbacks: { label: (ctx) => `${ctx.dataset.label}: ₩ ${ctx.parsed.y.toLocaleString()}` } },
                            },
                            scales: {
                                x: { stacked: true },
                                y: { stacked: true, beginAtZero: true, ticks: { callback: axisKrwFmt } },
                            },
                        },
                    });
                },
                renderSalesmanCharts() {
                    const s = this.chartData.salesman;
                    if (!s || !s.labels || s.labels.length === 0) return;

                    // 담당자별 판매 대수 — horizontal bar (maxBarThickness로 두께 제한)
                    const c1 = this.$refs.salesmanCountCanvas;
                    if (c1) {
                        if (this.charts.salesmanCount) this.charts.salesmanCount.destroy();
                        this.charts.salesmanCount = new Chart(c1, {
                            type: 'bar',
                            data: {
                                labels: s.labels,
                                datasets: [{
                                    label: '{{ __('admin_dash.chart.sale_count') }}',
                                    data: s.sale_count,
                                    backgroundColor: 'rgba(139, 92, 246, 0.7)',
                                    maxBarThickness: 28,
                                }],
                            },
                            options: {
                                indexAxis: 'y',
                                responsive: true, maintainAspectRatio: false,
                                plugins: { legend: { display: false } },
                                scales: { x: { beginAtZero: true, ticks: { precision: 0 } } },
                            },
                        });
                    }

                    // 담당자별 판매 금액 KRW — horizontal bar + 평균 tooltip
                    const c2 = this.$refs.salesmanKrwCanvas;
                    if (c2) {
                        if (this.charts.salesmanKrw) this.charts.salesmanKrw.destroy();
                        this.charts.salesmanKrw = new Chart(c2, {
                            type: 'bar',
                            data: {
                                labels: s.labels,
                                datasets: [{
                                    label: '{{ __('admin_dash.chart.sale_amount_krw') }}',
                                    data: s.sale_total_krw,
                                    backgroundColor: 'rgba(16, 185, 129, 0.7)',
                                    maxBarThickness: 28,
                                }],
                            },
                            options: {
                                indexAxis: 'y',
                                responsive: true, maintainAspectRatio: false,
                                plugins: {
                                    legend: { display: false },
                                    tooltip: {
                                        callbacks: {
                                            label: (ctx) => '{{ __('admin_dash.chart.tip_total') }}' + ctx.parsed.x.toLocaleString(),
                                            afterLabel: (ctx) => {
                                                const avg = s.avg_per_vehicle[ctx.dataIndex] || 0;
                                                return '{{ __('admin_dash.chart.tip_avg') }}' + avg.toLocaleString();
                                            },
                                        },
                                    },
                                },
                                scales: { x: { beginAtZero: true, ticks: { callback: axisKrwFmt } } },
                            },
                        });
                    }
                },
            };
        }
    </script>

    {{-- 자금 추이 스파크라인: 그리기·재렌더는 resources/js/app.js 의 공용 registerChart('capitalTrendChart', …) 로 이관.
         (구 인라인 <script> 는 livewire:init 안에 morph 훅을 넣었는데, 이 스크립트가 컴포넌트 인라인이라
          SPA 이동마다 재실행되지만 livewire:init 은 세션당 1회뿐 → 훅 미등록 → poll 후 canvas 영구 소멸. SKILLS §8 #21.) --}}
</div>
