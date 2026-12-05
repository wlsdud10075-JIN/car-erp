<?php

namespace App\Http\Controllers;

use App\Models\BoardRequest;
use App\Models\ExportLog;
use App\Models\Setting;
use App\Models\Vehicle;
use App\Models\VehicleShipment;
use App\Services\VehicleExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 차량 데이터 export (고정 화이트리스트 + 마스킹) — 2026-06-29 라운드테이블 조건부 GO.
 *
 * GET /erp/vehicles/export  (admin 미들웨어 = super+admin, throttle:data-export)
 *
 * - 화이트리스트·마스킹·formula injection 방어 = VehicleExportService.
 * - canScopeVehicle 기준 쿼리 스코핑(영업 본인/관리 팀/그 외 전체). admin 라우트라 현재는 전체지만
 *   방어적으로 동일 스코프 적용(추후 라우트 개방 대비).
 * - export_logs 감사 기록(append-only).
 */
class VehicleExportController extends Controller
{
    public function download(Request $request, VehicleExportService $exporter): StreamedResponse
    {
        $user = $request->user();

        $restrictOwn = ! $user->isAdmin() && ! $user->isManager() && $user->role === '영업';
        $restrictMgr = ! $user->isAdmin() && ! $user->isManager() && $user->role === '관리';
        $subIds = $restrictMgr ? $user->getSubordinateSalesmanIds() : [];

        // 정산 그룹은 「정산 처리」 화면을 보는 사람에게만(jin 2026-11-28 — 기능설정 지정. 미저장이면 재무·관리·업무관리자 이상) — 영업·통관은 마진 export 불가.
        $allowSettlement = $user->canSeeSettlementScreen();

        // 컬럼 선택 — 화이트리스트 교집합만(보안: 알 수 없는 key·권한 밖 정산 컬럼 무시).
        $selected = array_values(array_filter(explode(',', (string) $request->query('cols', ''))));
        $selected = array_values(array_intersect($selected, $exporter->columnKeys($allowSettlement)));
        // 식별 열(차량번호·차대번호)은 클라이언트가 빼도 서버가 되돌린다 — 정산 열만 받아도 대조 가능하게.
        $selected = $exporter->pinIdentityColumns($selected, $allowSettlement);

        // 범위 — current(화면 필터 미러) / all(전 기간 전체, 필터 무시).
        $mirror = $request->query('scope', 'current') !== 'all';
        $progress = $mirror ? (string) $request->query('progress', '') : '';
        $exclude = $mirror ? array_values(array_filter(explode(',', (string) $request->query('exclude', '')))) : [];
        // 운항 필터 (jin 2026-08-09) — 화면 pill 과 정합. 화이트리스트 밖 값은 무시(필터 없음).
        $sailing = $mirror ? (string) $request->query('sailing', '') : '';
        $sailing = in_array($sailing, Vehicle::SAILING_PHASES, true) ? $sailing : '';
        // 발송 축(EMS·DHL) — 화면 필터와 같은 조건이어야 한다(SKILLS §9 「화면 필터 ↔ export 일치」).
        //   안 맞추면 「화면엔 3대인데 엑셀엔 300대」가 된다 — 에러 없이 조용히.
        // 🏷️ 거래 유형 DP/FD/none (B2B 파트너스, jin 2026-11-01) — 화면 필터와 같은 scope(Vehicle::scopeDealType).
        $deal = $mirror ? (string) $request->query('deal', '') : '';
        $deal = (Setting::b2bPartnersEnabled() && ($deal === 'none' || array_key_exists($deal, Vehicle::DEAL_TYPES))) ? $deal : '';
        $shipFilter = $mirror ? (string) $request->query('ship', '') : '';
        $shipFilter = in_array($shipFilter, ['ems', 'dhl', 'none'], true) ? $shipFilter : '';
        $shipMonth = $mirror ? (string) $request->query('shipmonth', '') : '';
        $shipMonth = preg_match('/^\d{4}-\d{2}$/', $shipMonth) === 1 ? $shipMonth : '';
        // board 요청 뱃지 필터 (jin 2026-08-12) — 화면 pill 과 정합. 안 받으면 화면은 6대인데 엑셀은 전체.
        //   ⚠️ 화이트리스트는 TYPES(수신 허용)가 아니라 **TYPE_META(그릴 수 있는 것)** 다 —
        //      폐기된 구 신호도 열린 행이 남아 있는 동안은 화면에서 고를 수 있어야 한다.
        $brq = $mirror
            ? array_values(array_intersect(
                array_filter(explode(',', (string) $request->query('brq', ''))),
                array_keys(BoardRequest::TYPE_META),
            ))
            : [];
        $search = $mirror ? trim((string) $request->query('q', '')) : '';
        $kind = $mirror && in_array($request->query('kind'), ['car', 'item'], true) ? (string) $request->query('kind') : '';   // 🧩 구분 필터(차량 / 품목)
        $salesmanId = $mirror ? (string) $request->query('salesmanId', '') : '';
        // 누적검색·선적요청 딥링크(?ids=) — 화면 목록과 같은 차만 (jin 2026-10-21).
        $ids = $mirror ? array_values(array_filter(array_map('intval', explode(',', (string) $request->query('ids', ''))))) : [];
        $dateFrom = $mirror ? (string) $request->query('dateFrom', '') : '';
        $dateTo = $mirror ? (string) $request->query('dateTo', '') : '';
        $dateType = (string) $request->query('dateType', 'purchase');
        $dateCol = match ($dateType) {
            'sale' => 'sale_date',
            'shipping' => 'shipping_date',
            'bl' => 'bl_issue_date',
            default => 'purchase_date',
        };
        // dateType='all' → 날짜 무관 전체조회 (화면 목록과 정합)
        // dateType='balance' → 잔금입금(final_payments.payment_date) whereHas 로 별도 처리 (화면과 정합)
        $applyDateFilter = $mirror && $dateType !== 'all' && $dateType !== 'balance';

        // 💾 대용량 export 는 PHP 기본 128M 을 넘는다 (2026-09-10 ssancarerp 실사고).
        //    ssancarerp 4,700대에서 0.65초 만에 `Allowed memory size ... exhausted` 로 500 이 났다
        //    — laravel.log 에는 안 남는다(예외가 아니라 fatal error). nginx error.log 에만 찍힌다.
        //    🚫 php.ini 를 올리지 않는다 — 그러면 **모든 요청**의 상한이 올라가 서버가 위험하다
        //       (karabaerp 는 RAM 1.9GB·워커 5개라 5×512M 이 물리 메모리를 넘는다). 이 요청만 올린다.
        //    📏 값은 **실측으로 정했다** — 0대 56MB(고정) / 76대 66MB ⇒ 대당 약 0.13MB.
        //       ssancarerp 4,700대 ≈ 670MB 라 512M 로는 모자란다. 1G 는 그 위의 여유다.
        //       ⚠️ 이건 상한이지 예약이 아니다 — 작은 회사(karaba 300대 미만)는 실제로 100MB 도 안 쓴다.
        //    🔀 2026-10-23 — **올리기만** 한다. 이미 더 크거나 무제한(-1)이면 그대로 둔다. 무조건 1024M 로 박으면
        //       한도를 **낮추는** 경우가 생긴다 — CI 는 한 프로세스로 전 스위트를 도는데, 엑셀 테스트 뒤 나머지가 1G 에 묶여
        //       96% 지점에서 메모리 초과로 배포 게이트가 멈췄다(run 39897412997).
        $limit = trim((string) ini_get('memory_limit'));
        $bytes = $limit === '-1' ? PHP_INT_MAX : (int) $limit * match (strtoupper(substr($limit, -1))) {
            'G' => 1024 ** 3, 'M' => 1024 ** 2, 'K' => 1024, default => 1,
        };
        if ($bytes < 1024 * 1024 ** 2) {
            @ini_set('memory_limit', '1024M');
        }

        // 🧩 조건에 걸린 줄 — 아래에서 홀딩(묶음)으로 따라오는 줄을 더한다(화면 목록과 같은 집합이어야 한다).
        $filtered = fn () => Vehicle::query()
            ->when($kind === 'item', fn ($q) => $q->items())
            ->when($kind === 'car', fn ($q) => $q->cars())
            ->when($restrictOwn, fn ($q) => $q->where('salesman_id', $user->ownSalesmanScopeId()))
            ->when($restrictMgr, fn ($q) => $q->whereIn('salesman_id', $subIds))
            //   ⚠️ `finalPayments`·`receivableHistories` 는 **회계실사 2시트가 쓴다**(2026-09-09 신설).
            //      빠지면 차량마다 따로 읽어 4,700대 = 9,400 쿼리가 되고 그 결과가 전부 메모리에 쌓인다.
            //      새 시트를 붙일 때 이 목록도 같이 볼 것 — 안 그러면 조용히 N+1 이 된다.
            ->when($salesmanId !== '', fn ($q) => $q->where('salesman_id', $salesmanId))
            ->when($ids !== [], fn ($q) => $q->whereIn('id', $ids))
            ->when($progress !== '', fn ($q) => $q->progressStage($progress))   // 화면과 같은 스코프 — 매입중·말소완료는 넓다
            ->when($exclude !== [], fn ($q) => $q->notProgressStages($exclude))
            // 화면 pill 과 같은 집합을 내보낸다 — 「거래완료 + 2차 마감」 제외 (jin 2026-09-10).
            //   화면은 580 인데 엑셀만 3,883 이 나오면 아무도 그 차이를 눈으로 못 잡는다.
            ->when($sailing !== '', fn ($q) => $q->sailing($sailing)->excludeClosedDeals())
            ->when($deal !== '', fn ($q) => $q->dealType($deal))
            ->when($shipFilter === 'ems', fn ($q) => $q->whereNotNull('ems_tracking_no_cache'))
            ->when($shipFilter === 'dhl', fn ($q) => $q->whereNotNull('dhl_tracking_no_cache'))
            ->when($shipFilter === 'none', fn ($q) => $q->whereNull('ems_tracking_no_cache')->whereNull('dhl_tracking_no_cache'))
            ->when($shipMonth !== '', fn ($q) => $q->whereBetween('shipping_sent_date_cache', [
                $shipMonth.'-01',
                Carbon::parse($shipMonth.'-01')->endOfMonth()->toDateString(),
            ]))
            ->when($brq !== [], fn ($q) => $q->whereHas('boardRequests', fn ($q2) => $q2->open()->whereIn('type', $brq)))
            // 성능(jin 2026-07-23): $dateCol(purchase/sale/shipping/bl_issue_date) 전부 인덱스 → whereDate(DATE())가
            //   인덱스 죽임. 시간경계 범위로 인덱스 유지 + 양쪽 DB(SQLite 'Y-m-d 00:00:00' 저장) 안전.
            ->when($applyDateFilter && $dateFrom !== '', fn ($q) => $q->where($dateCol, '>=', $dateFrom.' 00:00:00'))
            ->when($applyDateFilter && $dateTo !== '', fn ($q) => $q->where($dateCol, '<=', $dateTo.' 23:59:59'))
            ->when($mirror && $dateType === 'balance', fn ($q) => $q->whereHas('finalPayments', fn ($fp) => $fp
                ->when($dateFrom !== '', fn ($x) => $x->whereDate('payment_date', '>=', $dateFrom))
                ->when($dateTo !== '', fn ($x) => $x->whereDate('payment_date', '<=', $dateTo))))
            // 검색 정합 — vehicles/index 목록 검색과 동일 필드셋 유지(화면↔export 일치).
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('vehicle_number', 'like', "%{$search}%")
                ->orWhere('item_name', 'like', "%{$search}%")   // 🧩 품목명 — 화면 검색(scopeSearchAny)과 같게
                ->orWhere('brand', 'like', "%{$search}%")
                ->orWhere('model_type', 'like', "%{$search}%")
                ->orWhere('nice_reg_owner_name', 'like', "%{$search}%")
                ->orWhere('export_declaration_number', 'like', "%{$search}%")
                ->orWhere('nice_reg_vin', 'like', "%{$search}%")
                ->orWhere('vessel_name', 'like', "%{$search}%")
                ->orWhere('container_number', 'like', "%{$search}%")
                ->orWhere('purchase_from', 'like', "%{$search}%")
                ->orWhere('ems_tracking_no_cache', 'like', '%'.VehicleShipment::normalizeTrackingNo($search).'%')
                ->orWhere('dhl_tracking_no_cache', 'like', '%'.VehicleShipment::normalizeTrackingNo($search).'%')));

        // 🧩 홀딩 따라오기 (jin 2026-12-05 «엑셀에도») — 걸린 차에 묶인 품목 · 걸린 품목이 묶인 차를 같이 내보낸다. 묶음이 없으면 종전 조회 그대로.
        $base = Vehicle::query()->whereNotNull('hold_vehicle_id')->exists()
            ? Vehicle::query()
                ->when($restrictOwn, fn ($q) => $q->where('salesman_id', $user->ownSalesmanScopeId()))
                ->when($restrictMgr, fn ($q) => $q->whereIn('salesman_id', $subIds))
                ->where(fn ($w) => $w
                    ->whereIn('id', $filtered()->select('id'))
                    ->orWhereIn('hold_vehicle_id', $filtered()->select('id'))
                    ->orWhereIn('id', $filtered()->whereNotNull('hold_vehicle_id')->select('hold_vehicle_id')))
            : $filtered();
        $vehicles = $base
            // 컨사이니 3칸(통관·선적·판매) = effective_consignee 폴백용 eager load.
            //   ⚠️ `finalPayments`·`receivableHistories` 는 **회계실사 2시트가 쓴다**(2026-09-09 신설) — 빠지면 차량마다 따로 읽는다.
            ->with([
                'salesman', 'buyer', 'consignee', 'blConsignee', 'exportConsignee', 'settlements',
                'finalPayments', 'receivableHistories',
            ])
            ->orderBy('id')
            ->get();

        $rowCount = $vehicles->count();
        $spreadsheet = $exporter->build($vehicles, $selected, $allowSettlement);

        ExportLog::create([
            'user_id' => $user->id,
            'ip_address' => $request->ip(),
            'target' => 'vehicles',
            'scope' => $restrictOwn ? 'own' : ($restrictMgr ? 'team' : 'all'),
            'row_count' => $rowCount,
            'columns' => $selected !== [] ? $selected : $exporter->columnKeys($allowSettlement),
            'filters' => array_filter([
                'range' => $mirror ? 'current' : 'all',
                'progress' => $progress, 'exclude' => implode(',', $exclude), 'q' => $search, 'salesmanId' => $salesmanId,
                'sailing' => $sailing, 'deal' => $deal,
                'ship' => $shipFilter, 'shipmonth' => $shipMonth,
                'brq' => implode(',', $brq),
                'dateFrom' => $dateFrom, 'dateTo' => $dateTo,
            ]),
        ]);

        // 📏 실제 사용량을 남긴다 — 「얼마나 필요한가」를 추측하지 않으려고(다음 판단의 근거).
        //    상한(512M)에 근접하면 스트리밍으로 바꿔야 한다는 신호다.
        Log::info('vehicles export built', [
            'rows' => $rowCount,
            'cols' => count($selected),
            'peak_mb' => (int) round(memory_get_peak_usage(true) / 1048576),
        ]);

        $filename = '차량목록_'.now()->format('Ymd_His').'.xlsx';

        return response()->streamDownload(
            function () use ($spreadsheet) {
                (new Xlsx($spreadsheet))->save('php://output');
            },
            $filename,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }
}
