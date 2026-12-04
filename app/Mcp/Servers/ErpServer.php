<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\CapitalStatusTool;
use App\Mcp\Tools\GuideSearchTool;
use App\Mcp\Tools\MyAccountTool;
use App\Mcp\Tools\PayoutBatchesTool;
use App\Mcp\Tools\ReceivablesChangesTool;
use App\Mcp\Tools\ReceivablesSummaryTool;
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
#[Version('0.1.0')]
#[Instructions('【사용 규칙】 사용자가 이 플러그인(커넥터)을 직접 지정했을 때만 — 메시지에서 @로 멘션했거나, 이 대화에서 이 커넥터를 골라 켰을 때만 — 이 서버의 도구를 쓰세요. 지정하지 않은 메시지는 ERP 얘기처럼 보여도 도구를 부르지 말고 평소처럼 답하세요 — 그때 ERP 자료가 필요해 보이면 「이 플러그인(커넥터)을 지정하면 ERP 에서 찾아볼 수 있다」고 한 줄만 안내합니다. 중고차 수출 ERP 의 읽기 전용 조회 도구입니다. 답은 로그인한 사람의 ERP 권한 범위로 제한됩니다. ERP 의 기능 · 메뉴 · 절차를 설명할 때는 guide_search 로 사내 가이드를 먼저 찾고 그 글대로만 답하세요. 금액은 도구가 돌려준 값만 쓰고 추정해서 만들지 마세요. 도구가 주는 caveats(한계)·basis(기준)는 사용자에게 같이 알려 주세요. 이 도구로 답한 내용에는 답 끝에 「출처: ERP 가이드」 또는 「출처: ERP 데이터(조회 시각 기준)」라고 한 줄로 밝혀, 일반 지식으로 한 답과 구분되게 하세요. 사용자가 엑셀 · 표 파일을 요청하면 도구 답에 들어 있는 excel 양식(파일 이름 · 시트 이름 · 열 순서와 머리글 · 서식)을 그대로 따라 만드세요 — 임의의 디자인 · 제목 줄 · 합계 줄을 넣지 않습니다. 수정 · 저장 · 발송은 할 수 없습니다 — 그런 요청은 ERP 화면에서 하도록 안내하세요.')]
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
    ];
}
