<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\AlimtalkGuideTool;
use App\Mcp\Tools\CapitalStatusTool;
use App\Mcp\Tools\DomesticPayoutCompositionTool;
use App\Mcp\Tools\GuideSearchTool;
use App\Mcp\Tools\HistoryTrendTool;
use App\Mcp\Tools\MyAccountTool;
use App\Mcp\Tools\PayoutBatchesTool;
use App\Mcp\Tools\PayoutCompositionTool;
use App\Mcp\Tools\ProgressDistributionTool;
use App\Mcp\Tools\PurchaseMonthlyTool;
use App\Mcp\Tools\ReceivablesChangesTool;
use App\Mcp\Tools\ReceivablesSummaryTool;
use App\Mcp\Tools\ReportUnansweredTool;
use App\Mcp\Tools\SalesByBuyerTool;
use App\Mcp\Tools\SalesByDestinationTool;
use App\Mcp\Tools\SalesMonthlyTool;
use App\Mcp\Tools\SalesPaymentAnalysisTool;
use App\Mcp\Tools\SalesWeeklyTool;
use App\Mcp\Tools\SettlementBySalesmanTool;
use App\Mcp\Tools\SettlementStatusTool;
use App\Mcp\Tools\ShippingScheduleTool;
use App\Mcp\Tools\StockStatusTool;
use App\Mcp\Tools\UsersListTool;
use App\Mcp\Tools\VehicleLookupTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * 🤖 ERP 커넥터 (jin 2026-12-04 시범) — 직원이 원래 쓰던 개인 AI(ChatGPT 등)가 **그 사람의 ERP 권한으로** 읽는 창구.
 *
 * 🙋 **@로 지정했을 때만 쓴다**(jin 2026-12-04 «MCP 를 지정해서 채팅할 때 사용, 그 외 일반적인 건 그냥 질문») — 안내문(Instructions)과 도구 설명에 적어 둔다.
 *    AI 앱이 따르는 「요청」이지 서버가 강제하는 것은 아니다(누가 불렀는지는 조회 기록에 남는다).
 * 도구는 전부 읽기 전용이고, 요청 자체가 DB 쓰기를 못 하게 강제된다(`AiConnectorRequest` → `ViewerGuard::$forceReadOnly`).
 * 🚫 도구를 추가할 땐: 권한은 `User::can*()` · 범위는 `User::aiScopeSalesmanIds()`/`canScopeVehicle()` 로, 개인 식별 · 금융 정보(주민번호 · 계좌 · 연락처 · 주소 · 서류)는 싣지 않는다.
 */
#[Name('SSANCAR ERP')]
#[Version('0.6.0')]
#[Instructions('【사용 규칙】 사용자가 이 플러그인(커넥터)을 직접 지정했을 때만 — 메시지에서 @로 멘션했거나, 이 대화에서 이 커넥터를 골라 켰을 때만 — 이 서버의 도구를 쓰세요. 지정하지 않은 메시지는 ERP 얘기처럼 보여도 도구를 부르지 말고 평소처럼 답하세요 — 그때 ERP 자료가 필요해 보이면 「이 플러그인(커넥터)을 지정하면 ERP 에서 찾아볼 수 있다」고 한 줄만 안내합니다. 중고차 수출 ERP 의 읽기 전용 조회 도구입니다. 답은 로그인한 사람의 ERP 권한 범위로 제한됩니다. ERP 의 기능 · 메뉴 · 절차를 설명할 때는 guide_search 로 사내 가이드를 먼저 찾고 그 글대로만 답하세요. 금액은 도구가 돌려준 값만 쓰고 추정해서 만들지 마세요. 도구가 주는 caveats(한계)·basis(기준)는 사용자에게 같이 알려 주세요. 이 도구로 답한 내용에는 답 끝에 「출처: ERP 가이드」 또는 「출처: ERP 데이터(조회 시각 기준)」라고 한 줄로 밝혀, 일반 지식으로 한 답과 구분되게 하세요. 사용자가 엑셀 · 표 파일을 요청하면 도구 답에 들어 있는 excel 양식(파일 이름 · 시트 이름 · 열 순서와 머리글 · 서식)을 그대로 따라 만드세요 — 임의의 디자인 · 제목 줄 · 합계 줄을 넣지 않습니다. 수정 · 저장 · 발송은 할 수 없습니다 — 그런 요청은 ERP 화면에서 하도록 안내하세요. 【기록】 도구를 부를 때마다 question 인자에 사용자가 방금 한 질문을 한 줄로 그대로 넣으세요. 사용자가 ERP 자료를 물었는데 맞는 도구가 없으면 guide_search 를 여러 번 바꿔 부르지 말고 report_unanswered 를 한 번 부른 뒤, 아직 지원하지 않는 조회라고 알려 주세요. 도구를 불러 자료는 받았지만 그 자료로는 사용자의 질문에 답할 수 없을 때도(필요한 항목이 없을 때) report_unanswered 를 한 번 부르세요 — 무엇이 없어서 못 답했는지 needed 에 적습니다. 【비교 · 추이】 「지난달 대비」·「최근 6개월」·「증감률」·「비교표」·「분석」을 물으면, 여러 달 값을 주는 도구(sales_monthly · purchase_monthly · payout_composition · settlement_by_salesman · sales_payment_analysis 등)를 필요한 만큼 불러 받은 값으로 증감과 증감률을 직접 계산해 표로 보여 주세요. 해가 걸치면 두 해를 각각 부르고, 주 단위는 weeks_ago 를 바꿔 여러 번 부릅니다. 계산은 도구가 준 값으로만 하고, 원인을 말할 때는 값으로 확인되는 것과 추정을 구분하세요. 【기간】 기간을 받는 도구는 사용자가 기간을 말했으면 그대로 넣고, 말하지 않았으면 비워서 도구의 기본 기간으로 조회한 뒤 「기간을 말씀하지 않아 최근 ○개월로 조회했습니다 — 다른 기간이 필요하면 말씀해 주세요」라고 답에 밝히세요.')]
class ErpServer extends Server
{
    protected array $tools = [
        MyAccountTool::class,
        GuideSearchTool::class,
        ReceivablesSummaryTool::class,
        ReceivablesChangesTool::class,
        VehicleLookupTool::class,
        UsersListTool::class,
        // 💰 재무 — 그 화면을 ERP 에서 볼 수 있는 사람에게만 목록에 보인다(`shouldRegister`). jin 2026-12-04 «금액적인 것도 … ERP 의 권한 역할 그대로»
        CapitalStatusTool::class,
        PayoutBatchesTool::class,
        DomesticPayoutCompositionTool::class,   // 내수직원 월정산 — 지정자 + 최고관리자 이상(jin 12-04)
        PayoutCompositionTool::class,   // 급여 합계는 급여 칸을 전부 볼 수 있는 사람에게만(FinanceQueries::canSeePayrollTotals)
        // 📊 판매 통계 — 관리자 대시보드를 볼 수 있는 사람에게만(`shouldRegister`)
        SalesMonthlyTool::class,
        // 📊 통계 8종 (jin 2026-12-04 «원래 우리 역할대로 … 6 · 7 · 8 은 업무관리자 이상») — 권한 · 범위 = `StatsQueries`
        SettlementStatusTool::class,
        SettlementBySalesmanTool::class,   // 사람별 정산 실지급 — 정산 처리 화면을 보는 사람에게만(급여 제외), jin 12-04
        SalesWeeklyTool::class,
        ShippingScheduleTool::class,
        StockStatusTool::class,
        ProgressDistributionTool::class,
        SalesByBuyerTool::class,
        PurchaseMonthlyTool::class,
        SalesByDestinationTool::class,
        // 🔬 분석표 — 질문마다 도구를 만들지 않는다. 기간(기본 3개월) · 묶는 기준 · 거르는 조건을 받아 묶음별 지표를 준다(`AnalysisQueries`)
        SalesPaymentAnalysisTool::class,
        HistoryTrendTool::class,   // 📅 그날의 숫자 기록(`stats:snapshot-daily` 05:30) — 지난 날짜의 재고 · 미수 · 진행 단계
        // 📮 알림톡 구성 안내 — 언제 · 누구에게 · 무슨 기준의 숫자로(최고 · 시스템관리자)
        AlimtalkGuideTool::class,
        // 🚩 맞는 도구가 없을 때 AI 가 알리는 통로 — 시스템관리자 「AI 조회 로그」 · 관제센터가 잡는다
        ReportUnansweredTool::class,
    ];
}
