<?php

namespace App\Services\AiConnector;

use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\CashSnapshot;
use App\Models\FinalPayment;
use App\Models\ReceivableHistory;
use App\Models\Salesman;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\ColumnLabel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * 🤖 AI 커넥터가 내보내는 「검증된 조회」 (jin 2026-12-04 시범) — 개인 AI 는 여기 함수를 고르기만 하고, 숫자는 이 클래스가 만든다.
 *
 * 지키는 것:
 *  - **권한은 ERP 화면과 같게**(jin «역할에 맞게 허용») — 범위는 `User::aiScopeSalesmanIds()`(= `canScopeVehicle` 과 같은 뜻),
 *    채권 전체 보기는 `canViewReceivables()`(채권관리 화면과 같은 사람). 화면에서 못 보는 것은 여기서도 안 나간다.
 *  - 🚫 미수를 SQL 로 다시 계산하지 않는다 — 캐시 칸(`sale_unpaid_amount_krw_cache`) · accessor · `action('sale_unpaid')`(업무 대시보드와 같은 스코프).
 *  - 🚫 주민번호 · 계좌 · 연락처 · 주소 · 서류 파일은 어떤 함수도 돌려주지 않는다. 자유 입력 글(메모)도 싣지 않는다(글 속 지시문이 AI 로 넘어가는 것을 줄인다).
 *  - 근거 없는 숫자를 만들지 않는다 — 과거 차량별 미수 기록이 없으므로 「변화」는 감사로그에 남은 것만 말한다.
 */
class ReceivableQueries
{
    /** 미수에 영향을 주는 차량 칸(감사로그 `column_name`). 받을 돈 = 총판매가 − 받은 돈 (`docs/core/money-3-receivable.md` §1·§2). */
    public const VEHICLE_COLUMNS = ['sale_price', 'exchange_rate', 'currency', 'transport_fee', 'sale_other_costs', 'commission', 'auto_loading', 'tax_dc', 'savings_used', 'buyer_id', 'salesman_id'];

    /** 엑셀로 만들 때의 차량 기본 열(순서 · 머리글) — `vehicleRow()` 의 키와 짝이다. */
    public const VEHICLE_COLUMNS_XLSX = [
        ['vehicle', '차량번호', 'text'], ['buyer', '바이어', 'text'], ['salesman', '담당자', 'text'], ['progress', '진행상태', 'text'],
        ['sale_date', '판매일', 'date'], ['unpaid_krw', '미수금액(원)', 'num'], ['risk', '채권 위험', 'text', ExcelSpec::RISK],
    ];

    /**
     * 보는 범위 — null = 전체 / 배열 = 그 담당자들만.
     * `mine` = 내 담당 범위(관리 = 담당 영업 · 영업 = 본인 · 그 밖 = 전체). `all` = 채권관리 화면을 볼 수 있는 사람에게만 전체.
     */
    public function scope(User $user, string $scope): ?array
    {
        if ($scope === 'all' && $user->canViewReceivables()) {
            return null;
        }

        return $user->aiScopeSalesmanIds();
    }

    private function unpaid(?array $sids): Builder
    {
        return Vehicle::query()->whereNull('vehicles.deleted_at')
            ->when($sids !== null, fn ($q) => $q->whereIn('salesman_id', $sids))
            ->action('sale_unpaid');
    }

    /** 내 범위 미수 요약 — 합계 · 위험 · 바이어별 · 담당자별 · 큰 차. */
    public function summary(User $user, string $scope = 'mine', int $limit = 10): array
    {
        $sids = $this->scope($user, $scope);
        $limit = max(1, min(30, $limit));
        $q = $this->unpaid($sids);

        $byBuyer = (clone $q)->reorder()->selectRaw('buyer_id, SUM(sale_unpaid_amount_krw_cache) as krw, COUNT(*) as cnt')
            ->groupBy('buyer_id')->orderByDesc('krw')->limit(8)->get();
        $buyerNames = Buyer::whereIn('id', $byBuyer->pluck('buyer_id')->filter())->pluck('name', 'id');
        $bySalesman = (clone $q)->reorder()->selectRaw('salesman_id, SUM(sale_unpaid_amount_krw_cache) as krw, COUNT(*) as cnt')
            ->groupBy('salesman_id')->orderByDesc('krw')->limit(8)->get();
        $salesmanNames = Salesman::whereIn('id', $bySalesman->pluck('salesman_id')->filter())->pluck('name', 'id');

        return [
            'scope' => $this->scopeLabel($user, $sids),
            'basis' => '업무 대시보드와 같은 기준 — 판매가가 있고 미수가 남은 차(결제대기 유예 중인 선적 전 차는 제외). 원화 환산은 판매환율 기준.',
            'unpaid_krw' => (int) (clone $q)->sum('sale_unpaid_amount_krw_cache'),
            'vehicle_count' => (clone $q)->count(),
            'danger_count' => (clone $q)->whereIn('receivable_risk', ['danger', 'critical'])->count(),
            'no_rate_count' => (clone $q)->whereNull('sale_unpaid_amount_krw_cache')->count(),
            'by_buyer' => $byBuyer->map(fn ($r) => ['buyer' => $r->buyer_id ? ($buyerNames[$r->buyer_id] ?? '(삭제된 바이어)') : '(바이어 미지정)', 'unpaid_krw' => (int) $r->krw, 'vehicles' => (int) $r->cnt])->all(),
            'by_salesman' => $bySalesman->map(fn ($r) => ['salesman' => $r->salesman_id ? ($salesmanNames[$r->salesman_id] ?? '(삭제된 담당자)') : '(담당자 없음)', 'unpaid_krw' => (int) $r->krw, 'vehicles' => (int) $r->cnt])->all(),
            'top_vehicles' => (clone $q)->with(['buyer:id,name', 'salesman:id,name'])->orderByDesc('sale_unpaid_amount_krw_cache')->limit($limit)->get()
                ->map(fn (Vehicle $v) => $this->vehicleRow($v))->all(),
            'excel' => [
                'vehicles' => ExcelSpec::sheet('미수차량', '미수차량', 'top_vehicles', self::VEHICLE_COLUMNS_XLSX),
                'by_buyer' => ExcelSpec::sheet('바이어별미수', '바이어별미수', 'by_buyer', [['buyer', '바이어', 'text'], ['vehicles', '차량 수', 'num'], ['unpaid_krw', '미수금액(원)', 'num']]),
                'by_salesman' => ExcelSpec::sheet('담당자별미수', '담당자별미수', 'by_salesman', [['salesman', '담당자', 'text'], ['vehicles', '차량 수', 'num'], ['unpaid_krw', '미수금액(원)', 'num']]),
            ],
        ];
    }

    /**
     * 최근 N일 동안 미수를 움직였을 변화 — 감사로그 · 입금 줄 · 회수 기록에 **남은 것만**.
     * 차량별 과거 미수 기록이 없어 「정확히 얼마 움직였나」는 계산할 수 있는 줄에만 적는다.
     */
    public function changes(User $user, int $days = 7, string $scope = 'mine'): array
    {
        $sids = $this->scope($user, $scope);
        $days = max(1, min(31, $days));
        $since = Carbon::now()->subDays($days)->startOfDay();
        $inScope = fn ($q) => $q->whereNull('vehicles.deleted_at')->when($sids !== null, fn ($q2) => $q2->whereIn('vehicles.salesman_id', $sids));

        // ① 차량 칸 변경 · 새로 들어온 판매가
        $vehicleLogs = AuditLog::query()->where('auditable_type', Vehicle::class)
            ->whereIn('column_name', self::VEHICLE_COLUMNS)->where('created_at', '>=', $since)
            ->whereIn('auditable_id', Vehicle::query()->select('id')->tap($inScope))
            ->with('user:id,name')->orderByDesc('id')->limit(200)->get();
        // ② 입금 줄(추가 · 수정 · 삭제 · 재무 확정)
        //    🚫 「비고」를 고친 줄은 뺀다 — 그 줄의 전 · 후 값이 사람이 적은 글 그대로다(자유 입력 글은 내보내지 않는다). 미수도 안 움직인다.
        //    범위는 **조회에서** 건다(먼저 300줄을 자르고 거르면 범위가 좁은 사람은 자기 줄을 잃는다). 지워진 입금 줄은 차를 알 수 없어 빠진다.
        $paymentLogs = AuditLog::query()->where('auditable_type', FinalPayment::class)->where('created_at', '>=', $since)
            ->where('column_name', '!=', 'note')
            ->whereIn('auditable_id', FinalPayment::query()->select('id')->whereIn('vehicle_id', Vehicle::query()->select('id')->tap($inScope)))
            ->with('user:id,name')->orderByDesc('id')->limit(300)->get();
        $paymentVehicle = FinalPayment::query()->whereIn('id', $paymentLogs->pluck('auditable_id')->unique())->pluck('vehicle_id', 'id');
        // ③ 채권관리 회수 기록
        $histories = ReceivableHistory::query()->where('created_at', '>=', $since)
            ->whereIn('vehicle_id', Vehicle::query()->select('id')->tap($inScope))->orderByDesc('id')->limit(200)->get();

        $vehicleIds = $vehicleLogs->pluck('auditable_id')->merge($paymentVehicle->values())->merge($histories->pluck('vehicle_id'))->unique()->filter();
        $vehicles = Vehicle::query()->whereIn('id', $vehicleIds)->tap($inScope)->with(['buyer:id,name', 'salesman:id,name'])->get()->keyBy('id');

        $events = [];
        foreach ($vehicleLogs as $l) {
            if (! ($v = $vehicles[$l->auditable_id] ?? null)) {
                continue;
            }
            $delta = null;
            if ($l->column_name === 'sale_price' && is_numeric($l->new_value)) {   // 판매가 변경분 × 그 차의 판매환율 — 계산할 수 있는 유일한 경우
                $rate = $v->currency === 'KRW' ? 1 : (float) $v->exchange_rate;
                $delta = $rate > 0 ? (int) round(((float) $l->new_value - (float) ($l->old_value ?: 0)) * $rate) : null;
            }
            $events[] = [
                'at' => (string) $l->created_at, 'vehicle' => $v->vehicle_number, 'buyer' => $v->buyer?->name, 'salesman' => $v->salesman?->name,
                'kind' => $l->action === 'created' ? '새로 입력' : '수정',
                'what' => ColumnLabel::column(Vehicle::class, $l->column_name),
                'from' => in_array($l->column_name, ['buyer_id', 'salesman_id'], true) ? null : $l->old_value,
                'to' => in_array($l->column_name, ['buyer_id', 'salesman_id'], true) ? null : $l->new_value,
                'estimated_delta_krw' => $delta, 'by' => $l->user?->name,
                'current_unpaid_krw' => $v->sale_unpaid_amount_krw_cache === null ? null : (int) $v->sale_unpaid_amount_krw_cache,
            ];
        }
        foreach ($paymentLogs as $l) {
            $v = $vehicles[$paymentVehicle[$l->auditable_id] ?? 0] ?? null;
            if (! $v) {
                continue;   // 범위 밖 차의 입금 줄
            }
            $events[] = [
                'at' => (string) $l->created_at, 'vehicle' => $v->vehicle_number, 'buyer' => $v->buyer?->name, 'salesman' => $v->salesman?->name,
                'kind' => '판매 입금 줄 — '.ColumnLabel::action($l->action),
                'what' => ColumnLabel::column(FinalPayment::class, $l->column_name), 'from' => $l->old_value, 'to' => $l->new_value,
                'estimated_delta_krw' => null, 'by' => $l->user?->name,
                'current_unpaid_krw' => $v->sale_unpaid_amount_krw_cache === null ? null : (int) $v->sale_unpaid_amount_krw_cache,
            ];
        }
        foreach ($histories as $h) {
            if (! ($v = $vehicles[$h->vehicle_id] ?? null)) {
                continue;
            }
            $events[] = [
                'at' => (string) $h->created_at, 'vehicle' => $v->vehicle_number, 'buyer' => $v->buyer?->name, 'salesman' => $v->salesman?->name,
                'kind' => '채권관리 회수 기록', 'what' => (string) $h->method, 'from' => null, 'to' => (string) $h->amount.' '.$v->currency,
                'estimated_delta_krw' => null, 'by' => null,
                'current_unpaid_krw' => $v->sale_unpaid_amount_krw_cache === null ? null : (int) $v->sale_unpaid_amount_krw_cache,
            ];
        }
        usort($events, fn ($a, $b) => strcmp($b['at'], $a['at']));

        $out = [
            'scope' => $this->scopeLabel($user, $sids),
            'period' => $since->toDateString().' ~ '.Carbon::now()->toDateString().' ('.$days.'일)',
            'events' => array_slice($events, 0, 80),
            'event_count' => count($events),
            'current_unpaid_krw' => (int) $this->unpaid($sids)->sum('sale_unpaid_amount_krw_cache'),
            'excel' => ExcelSpec::sheet('미수변동기록', '미수변동기록', 'events', [
                ['at', '일시', 'text'], ['vehicle', '차량번호', 'text'], ['buyer', '바이어', 'text'], ['salesman', '담당자', 'text'], ['kind', '구분', 'text'], ['what', '항목', 'text'],
                ['from', '변경 전', 'text'], ['to', '변경 후', 'text'], ['estimated_delta_krw', '추정 증감(원)', 'num'], ['by', '처리자', 'text'], ['current_unpaid_krw', '현재 미수(원)', 'num'],
            ]),
            'caveats' => [
                '차량별 과거 미수 기록이 없어, 여기 목록은 「기록으로 남은 변화」입니다. 금액(estimated_delta_krw)은 판매가 변경에만 적었고 나머지는 비워 두었습니다.',
                '연동 · 일괄 경로로 바뀐 값은 기록이 없을 수 있습니다. 목록에 없다고 변화가 없었다는 뜻은 아닙니다.',
            ],
        ];
        // 회사 전체 미수 기록(통장 마감잔액을 입력할 때 찍힌다)은 범위가 전체인 사람에게만.
        if ($sids === null) {
            $out['company_snapshots'] = CashSnapshot::query()->where('snapshot_date', '>=', $since->copy()->subDays(7)->toDateString())
                ->orderByDesc('snapshot_date')->limit(6)->get(['snapshot_date', 'receivable_krw'])
                ->map(fn ($s) => ['date' => Carbon::parse($s->snapshot_date)->toDateString(), 'receivable_krw' => (int) $s->receivable_krw])->all();
            $out['caveats'][] = '회사 전체 미수 기록(company_snapshots)은 통장 마감잔액을 입력한 날에만 있고 입력 시점 환율로 환산합니다 — 위 차량별 금액의 합과 정확히 맞지 않습니다.';
        }

        return $out;
    }

    /** 차량 한 대(또는 번호 일부가 맞는 몇 대) — 볼 수 있는 차만. */
    public function vehicles(User $user, string $plate): array
    {
        $plate = trim($plate);
        if (mb_strlen($plate) < 3) {
            return ['error' => '차량번호를 3글자 이상 넣어 주세요.'];
        }
        $found = Vehicle::query()->whereNull('deleted_at')->where('vehicle_number', 'like', '%'.addcslashes($plate, '%_\\').'%')
            ->with(['buyer:id,name', 'salesman:id,name', 'finalPayments', 'receivableHistories'])->orderByDesc('id')->limit(12)->get()
            ->filter(fn (Vehicle $v) => $user->canScopeVehicle($v))->take(5)->values();

        return [
            'query' => $plate,
            'vehicles' => $found->map(fn (Vehicle $v) => $this->vehicleRow($v) + [
                'model' => trim(($v->brand ?? '').' '.($v->model ?? '')) ?: null,
                'currency' => $v->currency, 'sale_price' => (float) $v->sale_price, 'sale_exchange_rate' => (float) $v->exchange_rate,
                'sale_total' => (float) $v->sale_total_amount, 'sale_unpaid' => (float) $v->sale_unpaid_amount,
                'unpaid_ratio_pct' => $v->unpaid_ratio === null ? null : round($v->unpaid_ratio * 100, 1),
                'shipping_date' => optional($v->shipping_date)->toDateString(), 'eta_date' => optional($v->eta_date)->toDateString(),
                'vessel' => $v->vessel_name, 'has_bl_file' => filled($v->bl_document),
            ])->all(),
            'excel' => ExcelSpec::sheet('차량조회', '차량조회', 'vehicles', array_merge(self::VEHICLE_COLUMNS_XLSX, [
                ['model', '차종', 'text'], ['currency', '통화', 'text'], ['sale_price', '판매가', 'num'], ['sale_exchange_rate', '판매환율', 'num'], ['sale_total', '총판매가', 'num'],
                ['sale_unpaid', '미수(외화)', 'num'], ['unpaid_ratio_pct', '미수율(%)', 'num'], ['shipping_date', '선적일', 'date'], ['eta_date', 'ETA', 'date'], ['vessel', '선박', 'text'], ['has_bl_file', 'B/L 파일', 'bool', ExcelSpec::YES],
            ])),
            'note' => $found->isEmpty() ? '맞는 차가 없거나, 볼 수 있는 범위 밖의 차입니다.' : null,
        ];
    }

    private function vehicleRow(Vehicle $v): array
    {
        return [
            'vehicle' => $v->vehicle_number, 'buyer' => $v->buyer?->name, 'salesman' => $v->salesman?->name,
            'progress' => $v->progress_status_cache, 'sale_date' => optional($v->sale_date)->toDateString(),
            'unpaid_krw' => $v->sale_unpaid_amount_krw_cache === null ? null : (int) $v->sale_unpaid_amount_krw_cache,
            'risk' => $v->receivable_risk,
        ];
    }

    private function scopeLabel(User $user, ?array $sids): string
    {
        return $sids === null ? '전체' : ($user->role === '영업' ? '본인 담당 차' : '담당 영업 '.count($sids).'명의 차');
    }
}
