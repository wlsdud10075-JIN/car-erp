<?php

use App\Http\Controllers\BuyerAccountExportController;
use App\Http\Controllers\BuyerDocumentController;
use App\Http\Controllers\CapitalReportController;
use App\Http\Controllers\DevUserSwitchController;
use App\Http\Controllers\GuideController;
use App\Http\Controllers\KakaoInstallerController;
use App\Http\Controllers\PayoutApprovalController;
use App\Http\Controllers\PayoutBatchExportController;
use App\Http\Controllers\ProvideNiceLookupController;
use App\Http\Controllers\PurchaseProofController;
use App\Http\Controllers\SettlementExportController;
use App\Http\Controllers\SignController;
use App\Http\Controllers\SignedContractController;
use App\Http\Controllers\VehicleDocumentController;
use App\Http\Controllers\VehicleExportController;
use App\Http\Controllers\VehicleTemplateController;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

// NICE 게이트웨이 (Django ssancar-erp 이식) — ssancarerp 박스(heymancar.com)에서 NICE 직접 2단계 호출.
// heymanerp 등 다른 박스는 NICE IP 화이트리스트 밖이라 이 경로를 그대로 경유. CSRF 제외=bootstrap/app.php.
// 🔐 2026-11-22 — 토큰 검사(X-SSANCAR-API-KEY, 컨트롤러) + IP별 분당 60회. 호출자는 3사 ERP 서버 3대뿐이다(동시 4건 상한은 컨트롤러).
Route::post('provide/api/nice-lookup', ProvideNiceLookupController::class)->middleware('throttle:60,1');

// 국내 바이어 말소등록증 전달 링크 (2026-07-04) — 알림톡으로 보낸 만료 서명 링크. 로그인 없음(signed 서명이 인가).
// 차량 id + 고정 문서(말소등록증)만 서명 → 파일 경로는 URL 에 안 실림(IDOR/traversal 차단). 3일 만료(발급측 지정).
Route::get('d/deregistration/{vehicle}', [BuyerDocumentController::class, 'deregistration'])
    ->middleware('signed')
    ->name('buyer.deregistration');

// 국내 딜러 사업자등록증 전달 링크 (2026-09-11) — 세금계산서 발행 요청 알림톡이 보낸 만료 서명 링크.
// 파일은 회사 단위(Setting biz_cert_{set})지만 **차량을 바인딩**한다 — 어느 차의 요청이었는지
// 접근 로그에 남기고, 링크마다 서명을 갈라 한 번 받은 링크가 영구히 열리지 않게 한다. 7일 만료(발급측).
Route::get('d/business-registration/{vehicle}', [BuyerDocumentController::class, 'businessRegistration'])
    ->middleware('signed')
    ->name('buyer.business-registration');

// 📎 매입 지급 이체확인증 (jin 2026-10-23) — 딜러 알림톡 「이체확인증 보기」 버튼. 로그인 없음, 7일 만료 서명(발급측).
//   🚨 경로 접두 `a/proof/` 는 BizM 등록 버튼 URL(`https://{도메인}/a/proof/#{url}`)과 같아야 한다 — 바꾸면 재승인.
Route::get('a/proof/{pbp}', [PurchaseProofController::class, 'show'])
    ->middleware('signed')
    ->name('purchase.proof');

// 대표 자금 보고 (2026-07-27, 안건4 3단계) — 로그인 없이 서명 링크로 열람. 주간·월간 공용(기준일만 다름).
//   ⚠️ 회사 재무 전부가 담긴 화면이라 발급측에서 만료(7일)를 걸고, 열람 시 감사 로그를 남긴다.
Route::get('a/capital/{date}', [CapitalReportController::class, 'show'])
    ->middleware('signed')
    ->name('capital.report');

// 월배치 정산지급 — 대표가 카톡 알림톡 버튼으로 바로 승인/반려 (2026-07-08). 로그인 없음(signed 서명이 인가).
//   서명 = 배치 id + 승인자 u(권한 바인딩) + 5일 만료. show(GET)=내역만 표시(자동처리 X, 카톡 프리페치 방어),
//   decide(POST)=실제 승인/반려(canDecide 재검증=1회용·계단·상태 가드). CSRF 제외=bootstrap/app.php(a/payout/*).
Route::get('a/payout/{batch}', [PayoutApprovalController::class, 'show'])
    ->middleware('signed')
    ->name('payout.approve.show');
Route::post('a/payout/{batch}/decide', [PayoutApprovalController::class, 'decide'])
    ->middleware('signed')
    ->name('payout.approve.decide');
// 이 배치의 정산 엑셀 (jin 2026-08-04) — 알림톡 카드엔 규격상 상세를 못 실어, 승인 페이지에서 받게 한다.
//   show 와 같은 서명 인가. 배치가 URL 에 바인딩돼 다른 배치는 못 받는다.
Route::get('a/payout/{batch}/export', [PayoutApprovalController::class, 'export'])
    ->middleware('signed')
    ->name('payout.approve.export');

// 판매계약서 전자서명 (2026-07-10 풀회의, ERP 직접호스팅). 로그인 없음(signed 서명이 인가 — 만료·변조불가).
//   sign_token(추측불가 DB 핸들) + signed 미들웨어 병행. show(GET)=계약 PDF 미리보기 + 서명패드 + 이메일칸,
//   preview(GET)=발급시 캐시한 PDF inline(iframe src), submit(POST)=서명 확정(멱등). CSRF 제외=bootstrap/app.php(sign/*).
Route::get('sign/{token}', [SignController::class, 'show'])->middleware('signed')->name('sign.show');
Route::get('sign/{token}/preview', [SignController::class, 'preview'])->middleware('signed')->name('sign.preview');
Route::post('sign/{token}/submit', [SignController::class, 'submit'])->middleware('signed')->name('sign.submit');

// 사내 ERP — 별도 소개(랜딩) 화면 없이 첫 접속은 로그인으로. 로그인 상태면 대시보드로.
Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('dashboard')
        : redirect()->route('login');
})->name('home');

// 로그인 후 진입점 — 모두 ERP 대시보드로 (관리자 대시보드는 사이드바 기타관리에서 접근)
Route::get('dashboard', function () {
    return redirect()->route('erp.dashboard');
})->middleware(['auth', 'verified'])->name('dashboard');

// ERP — canAccessErp() (super/admin ∪ role 전체/영업/통관/정산/관리)
Route::middleware(['auth', 'verified', 'erp'])->prefix('erp')->name('erp.')->group(function () {
    Volt::route('dashboard', 'erp.dashboard')->name('dashboard');
    Volt::route('vehicles', 'erp.vehicles.index')->name('vehicles.index');
    Volt::route('buyers', 'erp.buyers.index')->name('buyers.index');
    Volt::route('consignees', 'erp.consignees.index')->name('consignees.index');
    // 회의확장씬 큐 15 / G5 (2026-05-23) — 영업담당자별 재고관리.
    Volt::route('inventory', 'erp.inventory.index')->name('inventory.index');

    // 예치·가수금 (jin 2026-07-27, 안건4 1단계) — mount 에서 canEnterCashBalance 가드.
    Volt::route('deposits', 'erp.deposits.index')->name('deposits.index');
    // 📱 카톡자동화 「내 카톡 할 일」 — 회사 토글(Setting::kakaoAssistantEnabled) 은 페이지 mount 가 본다 (docs/design/kakao-automation.md §10)
    Volt::route('kakao', 'erp.kakao.index')->name('kakao.index');
    // §11 「이 PC 연결하기」 — 사용자별 1회용 설치 .bat(토큰·local_secret 포함) 다운로드. 게이트 = canUseKakaoAssistant(컨트롤러)
    Route::post('kakao/installer', [KakaoInstallerController::class, 'download'])->name('kakao.installer');
    Route::post('kakao/rebind', [KakaoInstallerController::class, 'rebind'])->name('kakao.rebind');   // 떠 있는 에이전트를 지금 계정으로(.bat 없이)

    // ETA 통관서류 알림함 (2026-06-18) — 컴포넌트 mount 에서 canAccessClearance 가드.
    Volt::route('alarms', 'erp.alarms.index')->name('alarms.index');

    // board 영업포털 선적요청 목록 (2026-06-19) — 배치별 묶음·상태추적. mount/transition 에서 canAccessClearance 가드.
    Volt::route('shipping-requests', 'erp.shipping-requests.index')->name('shipping-requests.index');

    // 차량 일괄적재 빈 양식 다운로드 (super/admin 마이그레이션 도구). 'import-template' 리터럴이라
    // 아래 {id}(whereNumber) 라우트와 충돌 없음. 데이터 없는 빈 양식이라 PII·회계 노출 0.
    Route::get('vehicles/import-template', [VehicleTemplateController::class, 'download'])
        ->name('vehicles.import-template')
        ->middleware('admin');

    // 차량 데이터 export (고정 화이트리스트 + PII 마스킹) — 2026-06-29 라운드테이블 조건부 GO.
    // 'export' 리터럴이라 {id}(whereNumber) 라우트와 충돌 없음. 전 ERP role(canScopeVehicle 스코핑:
    // 영업 본인/관리 팀/통관·재무·admin 전체) + rate limit(분3/일100). 정산 컬럼은 컨트롤러에서
    // canAccessSettlement role 만 허용. (erp 그룹 미들웨어로 auth·verified·erp 이미 적용)
    Route::get('vehicles/export', [VehicleExportController::class, 'download'])
        ->name('vehicles.export')
        ->middleware('throttle:data-export');

    // 차량별 서류 자동 생성 (단계 11)
    Route::get('vehicles/{id}/documents/{type}', [VehicleDocumentController::class, 'show'])
        ->name('vehicles.documents.show')
        ->middleware('throttle:vehicle-docs')   // claudereview A — 대량열람 억제
        ->whereNumber('id');

    // 다중차량 선적 서류 (#3) — ?ids=1,2,3. 'documents' 리터럴이라 위 {id} 라우트와 충돌 없음.
    // 1요청=최대 30대라 단일보다 빡빡한 limiter 적용.
    Route::get('vehicles/documents/{type}', [VehicleDocumentController::class, 'showMulti'])
        ->name('vehicles.documents.multi')
        ->middleware('throttle:vehicle-docs-multi');

    // 전자서명 서명본 열람 (ERP 내부, canScopeVehicle 가드). 바이어용 공개 signed URL 과 별개.
    Route::get('signed-contracts/{signedContract}/pdf', [SignedContractController::class, 'pdf'])
        ->name('signed-contracts.pdf')
        ->whereNumber('signedContract');

    // 업로드된 말소신청서 원본 파일 개별 다운로드 (선적요청 묶음 다운로드용)
    Route::get('vehicles/{id}/deregistration-file', [VehicleDocumentController::class, 'deregistrationFile'])
        ->name('vehicles.deregistration-file')
        ->middleware('throttle:vehicle-docs')
        ->whereNumber('id');

    // 🏦 은행 서류 파일(전신문 원본 · 은행용 Proforma) 받기 — 재무 + 관리 이상 · 이어진 차를 볼 수 있어야(jin 2026-11-24)
    Route::get('bank-remittances/{remittance}/{kind}', [VehicleDocumentController::class, 'bankRemittanceFile'])
        ->name('bank-remittances.file')
        ->middleware('throttle:vehicle-docs')
        ->whereNumber('remittance')
        ->whereIn('kind', ['remittance', 'invoice', 'bundle']);
    // 합치기용(화면이 건마다 전신문 + Proforma PDF 를 받아 이어 붙인다, 2026-11-27) — 30건이면 60번이라 전용 한도
    Route::get('bank-remittances/{remittance}/merge/{kind}', [VehicleDocumentController::class, 'bankRemittanceFile'])
        ->name('bank-remittances.merge-part')
        ->middleware('throttle:bank-merge')
        ->whereNumber('remittance')
        ->whereIn('kind', ['remittance', 'invoice-pdf']);
    // 화면이 합친 PDF 를 올리는 곳 — Livewire 파일 올리기를 쓰지 않는다(차량 창의 주기 갱신과 겹치면 마무리가 안 끝났다, 2026-11-27)
    Route::post('bank-remittances/merged', [VehicleDocumentController::class, 'bankMergedUpload'])
        ->name('bank-remittances.merged')
        ->middleware('throttle:vehicle-docs');
});

// 캐시플로우 — sales role + 컴포넌트 mount()에서 본인 ID 검증
Route::middleware(['auth', 'verified', 'sales'])->prefix('erp')->name('erp.')->group(function () {
    Volt::route('salesmen/{id}/cashflow', 'erp.salesmen.cashflow')->name('salesmen.cashflow');
});

// 승인 큐 — canApprove() (super/admin/관리/업무관리자)
Route::middleware(['auth', 'verified', 'approve'])->prefix('erp')->name('erp.')->group(function () {
    Volt::route('approvals', 'erp.approvals.index')->name('approvals.index');
});

// 정산 — settlement role 이상
Route::middleware(['auth', 'verified', 'settlement'])->prefix('erp')->name('erp.')->group(function () {
    // 사내직원관리(구 영업담당자) — 관리 이상 + 재무(급여 입력). 재무의 권한은 컴포넌트가 다시 좁힌다(월정산 v3, 2026-10-09).
    Volt::route('salesmen', 'erp.salesmen.index')->name('salesmen.index');
    // 🧾 내수직원 월정산 (2026-11-03) — 같은 화면, 내수 배치만 + 제출 칸. 볼 사람은 컴포넌트 mount 가 다시 좁힌다(지정자·자기 차례 결재자).
    //    🔀 11-04 approve → settlement 그룹 — 지정 후보에 재무가 들어왔다(jin «볼 사람은 시스템관리자가 설정»).
    Volt::route('domestic-payouts', 'erp.payout-batches.index')->name('domestic-payouts.index');
    // Phase 2 — 월정산 지급 승인큐. 🔀 2026-11-05 approve → settlement 그룹 — 볼 사람을 기능설정에서 지정(재무 포함, jin «내수처럼»).
    //   좁히기는 컴포넌트 mount(User::canSeeStaffPayout + 자기 차례 결재자).
    Volt::route('payout-batches', 'erp.payout-batches.index')->name('payout-batches.index');
    Volt::route('settlements', 'erp.settlements.index')->name('settlements.index');

    // 정산 export (귀속월 기준·영업담당자별 시트) — 화면 필터 그대로 미러. 'export' 리터럴이라 충돌 없음.
    //   회계 민감값이라 컬럼은 전량 고정(선택 UI 없음), 권한은 화면과 동일(settlement 미들웨어) + rate limit.
    Route::get('settlements/export', [SettlementExportController::class, 'download'])
        ->name('settlements.export')
        ->middleware('throttle:data-export');
});

// 큐 19-F — 자금 이체 재무 확정 (settlement 미들웨어 통과 후 컴포넌트 mount 에서
// canConfirmFinanceTransfer() 추가 검증 — 관리 role 제외, 정산 + admin/super 만 허용).
Route::middleware(['auth', 'verified', 'settlement'])->prefix('erp')->name('erp.')->group(function () {
    Volt::route('transfers', 'erp.transfers.index')->name('transfers.index');
});

// 관리자 — super/admin만 (영업담당자)

// 포워딩사(선적현황) — admin + [관리] (canManageForwarding). mount 가드로 검증 (2026-07-08 jin, 항구와 동일).
Route::middleware(['auth', 'verified'])->prefix('erp')->name('erp.')->group(function () {
    Volt::route('forwarding-companies', 'erp.forwarding-companies.index')->name('forwarding-companies.index');
});

// 채권관리 — admin + 정산/관리 role (큐 14-2 보강: 채권 위험 모니터링 광범위 허용)
Route::middleware(['auth', 'verified', 'receivable'])->prefix('erp')->name('erp.')->group(function () {
    Volt::route('receivables', 'erp.receivables.index')->name('receivables.index');

    // 바이어 정산현황 (jin 2026-09-05) — 기획 docs/design/buyer-cash-ledger.md
    //   채권관리와 같은 게이트(canViewReceivables). 「현금 원장」 토글이 꺼진 회사는 컴포넌트가 404.
    //   'export' 리터럴이 앞서야 {id} 류와 안 부딪힌다(여기엔 {id} 라우트가 없지만 관례 유지).
    Route::get('buyer-account/export', [BuyerAccountExportController::class, 'download'])
        ->name('buyer-account.export')
        ->middleware('throttle:data-export');
    Volt::route('buyer-account', 'erp.buyer-account.index')->name('buyer-account.index');
});

// 관리자 대시보드 — '관리' role 포함 read-only 접근 (큐 14-2)
Route::middleware(['auth', 'verified', 'admin-dashboard'])->prefix('admin')->name('admin.')->group(function () {
    Volt::route('dashboard', 'admin.dashboard')->name('dashboard');
});

// 사용자 관리 — super/admin + 관리(본인 팀 영업만, 컴포넌트 가드). 2026-06-30 jin.
Route::middleware(['auth', 'verified', 'manage-users'])->prefix('admin')->name('admin.')->group(function () {
    Volt::route('users', 'admin.users.index')->name('users.index');
});

// 운영 로그 — [관리] 이상 (시스템관리자·최고관리자·업무관리자·role='관리'). jin 2026-07-28.
Route::middleware(['auth', 'verified', 'operation-logs'])->prefix('admin')->name('admin.')->group(function () {
    Volt::route('document-access-logs', 'admin.document-access-logs.index')->name('document-access-logs.index');
    // 회의확장씬 Phase 3-1 (d-2) (2026-05-23) — 별건3 흡수: 감사 로그 UI.
    Volt::route('audit-logs', 'admin.audit-logs.index')->name('audit-logs.index');
    // 바이어 문서 메일전달 로그 (2026-07-15) — 누가·언제·어떤 문서를 누구에게 보냈는지.
    Volt::route('mail-delivery-logs', 'admin.mail-delivery-logs.index')->name('mail-delivery-logs.index');
});

// 알림톡 발송·도달 로그 (2026-07-13) — 전송결과 폴링 결과 + 미도달 확인.
//   🔀 2026-12-03 (jin «최고관리자와 업무관리자까지는 열어야 — 나만 보니까 오류 난지 모른다») — 업무관리자 이상(`canAccessAdmin`).
//   본문은 시스템관리자에게만 보인다(대표용 자금보고·월결산 본문이 로그에 그대로 남는다).
Route::middleware(['auth', 'verified', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Volt::route('alimtalk-logs', 'admin.alimtalk-logs.index')->name('alimtalk-logs.index');
});

// 알림톡 안내(수신자 · 주기 설정) — 시스템관리자 전용 (jin 2026-07-28). 위 운영 로그와 게이트가 다르다.
Route::middleware(['auth', 'verified', 'super-admin'])->prefix('admin')->name('admin.')->group(function () {
    // 알림톡 안내 카탈로그 (2026-07-23) — 누가·언제·어떤 내용을 받는지 한눈에 (읽기 전용).
    Volt::route('alimtalk-catalog', 'admin.alimtalk-catalog.index')->name('alimtalk-catalog.index');
});

// 📖 업무 가이드 (jin 2026-11-13) — 로그인한 전 직원. 본문·그림은 resources/guides 에서 컨트롤러가 내보낸다(public 아님).
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('guides', [GuideController::class, 'index'])->name('guides.index');
    Route::get('guides/{slug}', [GuideController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('guides.show');
    Route::get('guides/{slug}/{file}', [GuideController::class, 'asset'])->where('slug', '[a-z0-9-]+')->name('guides.asset');
});

// 회의확장씬 2026-05-22 — 항구 마스터는 admin + [관리] (canManagePorts).
// 라우트 'auth, verified' 만 — Volt mount() 가드로 권한 검증.
Route::middleware(['auth', 'verified'])->prefix('admin')->name('admin.')->group(function () {
    Volt::route('ports', 'admin.ports.index')->name('ports.index');
});

// 기능 설정 — super만
Route::middleware(['auth', 'verified', 'super-admin'])->prefix('admin')->name('admin.')->group(function () {
    Volt::route('settings', 'admin.settings')->name('settings');
    // 🛰️ 관제센터 (jin 2026-11-12) — super 중에서도 OPS_OWNER_EMAILS 만(화면 mount 가 404). 메뉴도 그 사람에게만.
    Volt::route('control', 'admin.control')->name('control');
});

// 월정산 엑셀 (2026-11-04) — 사내직원·내수직원 두 화면이 같이 쓰므로 그룹 밖. 받을 사람 판정은 컨트롤러(화면과 같은 게이트).
Route::get('erp/payout-batches/{batch}/export', PayoutBatchExportController::class)
    ->middleware(['auth', 'verified'])
    ->name('erp.payout-batches.export');

Route::middleware(['auth'])->group(function () {
    // 로컬 전용 사용자 전환 — 꺼져 있으면 컨트롤러가 404(config app.dev_user_switch = APP_ENV local 기본)
    Route::post('dev/switch-user', [DevUserSwitchController::class, 'switch'])->name('dev.switch-user');
    Route::post('dev/switch-back', [DevUserSwitchController::class, 'back'])->name('dev.switch-back');

    Route::redirect('settings', 'settings/profile');

    Volt::route('settings/profile', 'settings.profile')->name('settings.profile');
    Volt::route('settings/password', 'settings.password')->name('settings.password');
    Volt::route('settings/appearance', 'settings.appearance')->name('settings.appearance');

    // i18n Phase 0 — 언어 전환 (영어는 기능설정에서 켜진 경우만 허용)
    Route::post('locale', function (Request $request) {
        $locale = $request->input('locale');
        if (in_array($locale, User::LOCALES, true)) {
            if ($locale === 'en' && ! Setting::get('locale_en_enabled', false)) {
                $locale = 'ko';
            }
            $user = $request->user();
            $user->locale = $locale;
            $user->save();
        }

        return back();
    })->name('locale.update');
});

require __DIR__.'/auth.php';
