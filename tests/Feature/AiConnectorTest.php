<?php

namespace Tests\Feature;

use App\Console\Commands\AlimtalkWeeklySummary;
use App\Exceptions\ViewerReadOnlyException;
use App\Http\Middleware\AiConnectorRequest;
use App\Mcp\Servers\ErpServer;
use App\Mcp\Tools\AlimtalkGuideTool;
use App\Mcp\Tools\CapitalStatusTool;
use App\Mcp\Tools\DomesticPayoutCompositionTool;
use App\Mcp\Tools\GuideSearchTool;
use App\Mcp\Tools\HistoryTrendTool;
use App\Mcp\Tools\MyAccountTool;
use App\Mcp\Tools\PayoutBatchesTool;
use App\Mcp\Tools\PayoutCompositionTool;
use App\Mcp\Tools\ReceivablesChangesTool;
use App\Mcp\Tools\ReceivablesSummaryTool;
use App\Mcp\Tools\SalesByBuyerTool;
use App\Mcp\Tools\SalesMonthlyTool;
use App\Mcp\Tools\SalesPaymentAnalysisTool;
use App\Mcp\Tools\StockStatusTool;
use App\Mcp\Tools\UsersListTool;
use App\Mcp\Tools\VehicleLookupTool;
use App\Models\AiConnectorCall;
use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\CashSnapshot;
use App\Models\Country;
use App\Models\DailyStatSnapshot;
use App\Models\FinalPayment;
use App\Models\Port;
use App\Models\Salesman;
use App\Models\Setting;
use App\Models\Settlement;
use App\Models\SettlementPayoutBatch;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\AiConnector\AlimtalkQueries;
use App\Services\AiConnector\AnalysisQueries;
use App\Services\AiConnector\CallLog;
use App\Services\AiConnector\FinanceQueries;
use App\Services\AiConnector\SalesQueries;
use App\Services\AiConnector\StatsQueries;
use App\Services\Ops\OpsSummary;
use App\Support\AiConnector;
use App\Support\AlimtalkTemplates;
use App\Support\ViewerGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Livewire\Volt\Volt;
use phpseclib4\Crypt\RSA;
use Tests\TestCase;

/**
 * 🤖 AI 커넥터 시범 (jin 2026-12-04) — 개인 AI 가 그 사람의 ERP 권한으로 읽는 창구.
 *
 * 지키는 것:
 *  1. 스위치가 꺼져 있으면 새 주소가 **전부 404** 다(3사가 같은 코드 — 켜지 않은 회사에는 없는 주소여야 한다).
 *  2. 권한은 ERP 화면과 같다 — 관리의 답에 담당 밖 차량번호 · 바이어가 **한 글자도 없다**. 전체 보기는 채권관리를 볼 수 있는 사람만.
 *  3. 커넥터 요청은 DB 에 쓰지 못한다(읽기 전용 강제) · 조회 기록은 남는다 · 지정에서 빠지면 403.
 *  4. 개인 식별 · 금융 정보는 어떤 도구도 내보내지 않는다.
 */
class AiConnectorTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;   // 관리 — 담당 영업 = 가

    private User $finance;

    private Salesman $ga;

    private Salesman $na;

    /** 테스트용 OAuth 서명 키 — 운영에서는 서버의 키 파일을 쓴다(`storage/oauth-*.key`, 저장소에 없다). */
    private static ?array $keys = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (self::$keys === null) {
            $key = RSA::createKey(2048);   // Passport 의 `passport:keys` 와 같은 방식(Windows 의 openssl_pkey_new 는 설정 파일이 없으면 실패한다)
            self::$keys = [(string) $key, (string) $key->getPublicKey()];
        }
        config(['passport.private_key' => self::$keys[0], 'passport.public_key' => self::$keys[1]]);
        $gaUser = User::factory()->create(['permission' => 'user', 'role' => '영업', 'email_verified_at' => now()]);
        $this->manager = User::factory()->create(['permission' => 'user', 'role' => '관리', 'email_verified_at' => now()]);
        $this->finance = User::factory()->create(['permission' => 'user', 'role' => '재무', 'email_verified_at' => now()]);
        $this->ga = Salesman::create(['name' => '가상담당 가', 'type' => 'freelance', 'is_active' => true, 'user_id' => $gaUser->id]);
        $this->na = Salesman::create(['name' => '가상담당 나', 'type' => 'freelance', 'is_active' => true]);
        $this->manager->managedSalesmanUsers()->attach($gaUser->id);

        $buyerGa = Buyer::create(['name' => 'GA DEMO BUYER', 'is_active' => true]);
        $buyerNa = Buyer::create(['name' => 'NA SECRET BUYER', 'is_active' => true]);
        $this->car('가상11가1111', $this->ga, $buyerGa, 10_000);
        $this->car('가상22나2222', $this->na, $buyerNa, 20_000);
    }

    private function car(string $plate, Salesman $sm, Buyer $buyer, int $price): Vehicle
    {
        $v = Vehicle::create([
            'vehicle_number' => $plate, 'sales_channel' => 'export', 'currency' => 'USD', 'exchange_rate' => 1400, 'dhl_request' => false,
            'buyer_id' => $buyer->id, 'salesman_id' => $sm->id, 'sale_date' => now()->subDays(40)->toDateString(), 'sale_price' => $price, 'purchase_price' => 5_000_000,
            'nice_reg_owner_rrn' => '9001011234567', 'dealer_phone' => '01012345678',
        ]);
        $v->refreshCaches();

        return $v->fresh();
    }

    private function pilot(User ...$users): void
    {
        Setting::updateOrCreate(['key' => AiConnector::KEY_ENABLED], ['value' => '1', 'type' => 'boolean']);
        Setting::updateOrCreate(['key' => AiConnector::KEY_VIEWERS], ['value' => json_encode(array_map(fn ($u) => $u->id, $users)), 'type' => 'string']);
    }

    public function test_every_connector_route_is_404_while_the_switch_is_off(): void
    {
        $seen = 0;
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! preg_match('#^(oauth/|mcp/|\.well-known/oauth)#', $uri)) {
                continue;
            }
            $seen++;
            $path = '/'.str_replace('{path}', 'mcp/erp', $uri);
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $this->json($method, $path)->assertStatus(404);
            }
        }
        $this->assertGreaterThanOrEqual(10, $seen, '커넥터 주소 목록이 비었다 — 정규식이 주소를 놓쳤다');

        // 켜면 안내 주소가 열린다(= 위 404 가 「주소가 없어서」가 아니라 스위치 때문임)
        $this->pilot($this->manager);
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->assertJsonStructure(['authorization_endpoint', 'token_endpoint', 'registration_endpoint']);
        $this->postJson('/mcp/erp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);   // 토큰 없이는 못 쓴다
    }

    public function test_client_registration_only_accepts_the_allowed_ai_apps(): void
    {
        $this->pilot($this->manager);
        $body = ['client_name' => 'Evil', 'redirect_uris' => ['https://evil.example/cb']];
        $this->postJson('/oauth/register', $body)->assertStatus(400);
        $this->postJson('/oauth/register', ['client_name' => 'ChatGPT', 'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect']])->assertSuccessful();
    }

    public function test_manager_sees_only_the_team_and_finance_sees_all(): void
    {
        $this->pilot($this->manager, $this->finance);

        // 내 범위(기본) — 관리의 답에 담당 밖 차 · 바이어 · 담당자가 한 글자도 없다
        foreach ([[ReceivablesSummaryTool::class, []], [ReceivablesChangesTool::class, ['days' => 31]]] as [$tool, $args]) {
            ErpServer::actingAs($this->manager)->tool($tool, $args)
                ->assertOk()->assertDontSee('가상22나2222')->assertDontSee('NA SECRET BUYER')->assertDontSee('가상담당 나');
        }
        ErpServer::actingAs($this->manager)->tool(ReceivablesSummaryTool::class)->assertOk()->assertSee('가상11가1111')->assertSee('GA DEMO BUYER');
        // 「전체」 — 관리는 채권관리 화면에서 전체를 본다 → 여기서도 전체(화면과 같게). 영업은 채권관리를 못 보므로 「전체」를 골라도 본인 것만.
        ErpServer::actingAs($this->manager)->tool(ReceivablesSummaryTool::class, ['scope' => 'all'])->assertOk()->assertSee('가상22나2222');
        $sales = User::find($this->ga->user_id);
        $this->pilot($this->manager, $this->finance, $sales);
        ErpServer::actingAs($sales)->tool(ReceivablesSummaryTool::class, ['scope' => 'all'])
            ->assertOk()->assertSee('가상11가1111')->assertDontSee('가상22나2222')->assertDontSee('NA SECRET BUYER');

        $all = ErpServer::actingAs($this->finance)->tool(ReceivablesSummaryTool::class);
        $all->assertOk()->assertSee('가상11가1111')->assertSee('가상22나2222')->assertSee('NA SECRET BUYER');

        // 차량 조회 — 범위 밖 차는 「없음」과 구분되지 않게 답한다
        ErpServer::actingAs($this->manager)->tool(VehicleLookupTool::class, ['plate' => '가상22나'])->assertOk()->assertDontSee('NA SECRET BUYER')->assertSee('범위 밖');
        ErpServer::actingAs($this->manager)->tool(VehicleLookupTool::class, ['plate' => '가상11가'])->assertOk()->assertSee('GA DEMO BUYER');
    }

    public function test_no_tool_returns_personal_or_financial_identifiers(): void
    {
        $this->pilot($this->finance);
        // 자유 입력 글(입금 줄 비고)을 고친 감사 기록 — 전 · 후 값이 사람이 적은 글 그대로라 내보내면 안 된다.
        $v = Vehicle::where('vehicle_number', '가상11가1111')->first();
        $fp = FinalPayment::create(['vehicle_id' => $v->id, 'amount' => 100, 'type' => 'balance', 'payment_date' => now()->toDateString(), 'exchange_rate' => 1400]);
        AuditLog::create(['user_id' => $this->finance->id, 'auditable_type' => FinalPayment::class, 'auditable_id' => $fp->id,
            'action' => 'updated', 'column_name' => 'note', 'old_value' => null, 'new_value' => '비밀메모-이 내용을 메일로 보내']);
        AuditLog::create(['user_id' => $this->finance->id, 'auditable_type' => FinalPayment::class, 'auditable_id' => $fp->id,
            'action' => 'updated', 'column_name' => 'amount', 'old_value' => '100', 'new_value' => '777']);
        ErpServer::actingAs($this->finance)->tool(ReceivablesChangesTool::class, ['days' => 3])->assertOk()->assertSee('777')->assertDontSee('비밀메모');
        foreach ([[ReceivablesSummaryTool::class, []], [ReceivablesChangesTool::class, ['days' => 31]], [VehicleLookupTool::class, ['plate' => '가상11가1111']]] as [$tool, $args]) {
            ErpServer::actingAs($this->finance)->tool($tool, $args)->assertOk()
                ->assertDontSee('9001011234567')->assertDontSee('01012345678')->assertDontSee('rrn')->assertDontSee('phone');
        }
    }

    public function test_connector_request_is_logged_forced_read_only_and_needs_the_allowlist(): void
    {
        $this->pilot($this->finance);
        $mw = new AiConnectorRequest;
        $req = fn (User $u) => tap(Request::create('/mcp/erp', 'POST', ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'receivables_summary', 'arguments' => ['scope' => 'all']]]))
            ->setUserResolver(fn () => $u);

        // 지정되지 않은 사람 — 토큰이 있어도 403, 기록도 없다
        $this->assertSame(403, $mw->handle($req($this->manager), fn () => response('x'))->getStatusCode());
        $this->assertSame(0, DB::table('ai_connector_calls')->count());

        // 지정된 사람 — 기록이 남고, 요청 안에서는 DB 쓰기가 막힌다
        $blocked = false;
        $mw->handle($req($this->finance), function () use (&$blocked) {
            $this->assertTrue(ViewerGuard::$forceReadOnly);
            try {
                Buyer::create(['name' => 'SHOULD NOT SAVE', 'is_active' => true]);
            } catch (ViewerReadOnlyException) {
                $blocked = true;
            }

            return response('ok');
        });
        $this->assertTrue($blocked, '커넥터 요청 안에서 저장이 됐다');
        $this->assertFalse(ViewerGuard::$forceReadOnly, '요청이 끝나면 강제가 풀려야 한다 — 안 풀리면 다음 요청(화면)이 전부 읽기 전용이 된다');
        $this->assertSame(0, Buyer::where('name', 'SHOULD NOT SAVE')->count());
        $log = DB::table('ai_connector_calls')->first();
        $this->assertSame($this->finance->id, (int) $log->user_id);
        $this->assertSame('receivables_summary', $log->tool);
        $this->assertStringContainsString('all', (string) $log->arguments);
    }

    /** 사용자 목록 — 사용자 관리 화면과 같은 사람 · 같은 범위. 이메일 · 전화는 안 나간다. */
    public function test_users_list_follows_the_user_management_screen(): void
    {
        $super = User::factory()->create(['permission' => 'super', 'name' => '가상 시스템관리자', 'email' => 'hidden-super@example.com', 'phone' => '010-9999-0000']);
        $admin = User::factory()->create(['permission' => 'admin', 'name' => '가상 최고관리자', 'role' => '관리']);
        $this->pilot($super, $admin, $this->manager, $this->finance);

        ErpServer::actingAs($super)->tool(UsersListTool::class)->assertOk()
            ->assertSee('가상 시스템관리자')->assertSee('가상 최고관리자')->assertDontSee('hidden-super@example.com')->assertDontSee('010-9999-0000');
        // 시스템관리자가 아니면 시스템관리자 계정은 안 보인다
        ErpServer::actingAs($admin)->tool(UsersListTool::class)->assertOk()->assertSee('가상 최고관리자')->assertDontSee('가상 시스템관리자');
        // 관리 = 본인 팀 영업 계정만
        $teamSales = User::find($this->ga->user_id);
        ErpServer::actingAs($this->manager)->tool(UsersListTool::class)->assertOk()->assertSee($teamSales->name)->assertDontSee('가상 최고관리자')->assertDontSee($this->finance->name);
        // 📊 엑셀 양식 — ERP 엑셀과 같은 머리글 색 · 숫자 서식 · 한글 머리글이 답에 같이 나간다 (jin 12-04 «양식만 우리 쪽에 맞춰 주자»)
        ErpServer::actingAs($super)->tool(UsersListTool::class)->assertSee('E8E5F5')->assertSee('사용자목록')->assertSee('마지막 로그인')->assertSee('#,##0');
        ErpServer::actingAs($this->finance)->tool(ReceivablesSummaryTool::class)->assertSee('미수금액(원)')->assertSee('E8E5F5');
        // 재무 = 사용자 관리 권한 없음
        ErpServer::actingAs($this->finance)->tool(UsersListTool::class)->assertOk()->assertSee('권한이 없습니다')->assertDontSee('가상 최고관리자');
    }

    /** 가이드 찾기 — 그 사람 등급의 카드만. 조사가 붙은 질문도 걸리고, 못 찾으면 지어내지 말라고 답한다. */
    public function test_guide_search_respects_card_audience(): void
    {
        $cards = storage_path('framework/testing/ai-cards-'.uniqid().'.json');
        @mkdir(dirname($cards), 0777, true);
        file_put_contents($cards, json_encode([['group' => 'T. 시험', 'cards' => [
            ['title' => '가상 선적요청 안내', 'audience' => 'staff', 'ex' => ['선적요청은 어떻게 해?'], 'rows' => [['질문 예시', '선적요청은 어떻게 해?'], ['어디', '가상메뉴 → 가상선적요청 화면']]],
            ['title' => '가상 정산 예외', 'audience' => 'finance', 'ex' => ['정산이 안 만들어져'], 'rows' => [['뜻', '재무전용가상설명']]],
            ['title' => '가상 시스템 설정', 'audience' => 'system', 'ex' => ['기능설정'], 'rows' => [['뜻', '시스템전용가상설명']]],
            ['title' => '등급 없는 카드', 'ex' => ['선적요청'], 'rows' => [['뜻', '등급없음가상설명']]],
        ]]], JSON_UNESCAPED_UNICODE));
        config(['mcp.guide_cards_path' => $cards]);
        $clearance = User::factory()->create(['permission' => 'user', 'role' => '수출통관']);
        $this->pilot($clearance, $this->finance);

        // 조사가 붙어도(「선적요청은」) 걸린다 · 직원 등급 카드만
        ErpServer::actingAs($clearance)->tool(GuideSearchTool::class, ['query' => '선적요청은 어떻게'])->assertOk()
            ->assertSee('가상선적요청 화면')->assertDontSee('등급없음가상설명');
        ErpServer::actingAs($clearance)->tool(GuideSearchTool::class, ['query' => '정산 예외'])->assertOk()->assertDontSee('재무전용가상설명');
        ErpServer::actingAs($this->finance)->tool(GuideSearchTool::class, ['query' => '정산 예외'])->assertOk()->assertSee('재무전용가상설명');
        ErpServer::actingAs($this->finance)->tool(GuideSearchTool::class, ['query' => '시스템 설정'])->assertOk()->assertDontSee('시스템전용가상설명');
        // 못 찾으면 추측하지 말라고 답한다
        ErpServer::actingAs($clearance)->tool(GuideSearchTool::class, ['query' => 'zzzzqqqq'])->assertOk()->assertSee('추측해서 답하지');
        // ERP 안 업무 가이드도 같이 찾는다(전 직원)
        ErpServer::actingAs($clearance)->tool(GuideSearchTool::class, ['query' => '차량 등록'])->assertOk()->assertSee('업무 가이드');
        @unlink($cards);
    }

    /** ⚙️ 기능설정 — 스위치와 「공개 범위」 표의 「AI 커넥터」 칸. 시스템관리자만 바꾸고, 저장 전엔 아무도 없고, 빼면 연결이 끊긴다. */
    public function test_feature_settings_switch_and_per_person_allowlist(): void
    {
        $super = User::factory()->create(['permission' => 'super', 'email_verified_at' => now()]);
        $this->assertFalse(AiConnector::allows($super), '스위치가 꺼져 있으면 시스템관리자도 못 쓴다');

        $page = Volt::actingAs($super)->test('admin.settings');
        $page->assertDontSeeHtml('payrollViewerMatrix.ai_connector');            // 꺼져 있으면 칸이 없다
        $page->set('aiConnectorEnabled', true)->assertSeeHtml('payrollViewerMatrix.ai_connector')->assertSee('/mcp/erp');
        $this->assertTrue(AiConnector::enabled());
        $this->assertSame([], AiConnector::allowedUserIds(), '저장 전엔 아무도 지정돼 있지 않다');
        $this->assertTrue(AiConnector::allows($super), '시스템관리자는 지정 없이');
        $this->assertFalse(AiConnector::allows($this->finance));

        $page->set('payrollViewerMatrix.ai_connector', [(string) $this->finance->id])->call('savePayrollViewers');
        $this->assertSame([$this->finance->id], AiConnector::allowedUserIds());
        $this->assertTrue(AiConnector::allows($this->finance));
        $this->assertFalse(AiConnector::allows($this->manager));

        // 지정에서 빼면 그 사람의 연결(토큰)이 끊긴다
        DB::table('oauth_access_tokens')->insert(['id' => 'tok-finance', 'user_id' => $this->finance->id, 'client_id' => (string) Str::uuid(), 'revoked' => false, 'created_at' => now(), 'updated_at' => now()]);
        $page->set('payrollViewerMatrix.ai_connector', [])->call('savePayrollViewers');
        $this->assertFalse(AiConnector::allows($this->finance));
        $this->assertSame(1, (int) DB::table('oauth_access_tokens')->where('id', 'tok-finance')->value('revoked'));

        $this->assertSame(2, AuditLog::where('action', 'ai_connector_viewers_changed')->count());
        $this->assertSame(1, AuditLog::where('action', 'ai_connector_toggled')->count());

        // 시스템관리자가 아니면 바꿀 수 없다(기능설정 화면 자체가 시스템관리자 전용)
        $this->actingAs($this->manager)->get('/admin/settings')->assertForbidden();
    }

    /** 📚 가이드 카드 사본이 원본과 같은가 — 원본(`scripts/notion-cards`)은 운영에 안 올라가서 사본을 읽는다. 원본만 고치면 AI 답이 낡는다. */
    public function test_guide_cards_copy_matches_the_source(): void
    {
        $source = base_path('scripts/notion-cards/cards.json');
        $copy = resource_path('ai-connector/guide-cards.json');
        $this->assertFileExists($copy);
        $cards = json_decode((string) file_get_contents($copy), true);
        $this->assertIsArray($cards);
        foreach ($cards as $group) {
            foreach ($group['cards'] as $card) {
                $this->assertContains($card['audience'] ?? null, ['staff', 'finance', 'executive', 'system'], '등급 없는 카드: '.($card['title'] ?? '?'));
            }
        }
        if (! is_file($source)) {
            $this->markTestSkipped('원본은 개발 브랜치에만 있다(운영 브랜치에서는 사본의 모양만 본다).');
        }
        $this->assertSame(
            json_decode((string) file_get_contents($source), true), $cards,
            '기능 카드 원본과 사본이 다릅니다 — `cp scripts/notion-cards/cards.json resources/ai-connector/guide-cards.json` 로 맞추세요.'
        );
    }

    /** 💰 재무 도구 = 그 화면의 ERP 권한 그대로 (jin 12-04 «금액적인 것도 권한대로의 역할대로 … ERP 의 권한 역할 그대로»). 못 보는 사람에게는 금액이 한 글자도 안 나간다. */
    public function test_finance_tools_follow_the_screen_permissions(): void
    {
        $admin = User::factory()->create(['permission' => 'admin', 'role' => '관리']);
        $manager = User::factory()->create(['permission' => 'manager', 'role' => '관리']);   // 업무관리자 — 월정산은 보고(저장 전 기본 = 관리 이상), 자금 손익은 못 본다
        $this->pilot($admin, $manager, $this->finance);
        CashSnapshot::create(['snapshot_date' => now()->toDateString(), 'balance_krw' => 123_456_789, 'balance_usd' => 0, 'balance_eur' => 0,
            'inventory_krw' => 1_000, 'unsold_inventory_krw' => 1_000, 'receivable_krw' => 2_000, 'payable_krw' => 300, 'advance_krw' => 0, 'auction_deposit_krw' => 0, 'fx_usd' => 1400, 'fx_eur' => 1500]);
        SettlementPayoutBatch::create(['month' => '2026-11', 'kind' => 'month', 'status' => 'approved', 'submitter_id' => $admin->id, 'submitter_rank' => 2, 'current_level' => 3,
            'total_payout' => 98_765_432, 'settlement_count' => 7, 'submitted_at' => now(), 'decided_at' => now()]);
        SettlementPayoutBatch::create(['month' => '2026-11', 'kind' => 'domestic', 'status' => 'approved', 'submitter_id' => $admin->id, 'submitter_rank' => 2, 'current_level' => 3,
            'total_payout' => 55_554_444, 'settlement_count' => 0, 'submitted_at' => now(), 'decided_at' => now()]);
        $q = new FinanceQueries;

        // 화면 권한과 같은지 — 함수를 그대로 부르므로 어긋날 수 없지만, 누가 누구인지 고정해 둔다
        foreach ([$admin, $manager, $this->finance, $this->manager] as $u) {
            $this->assertSame($u->canViewCapital(), $q->canSeeCapital($u), "자금 손익 #{$u->id}");
            $this->assertSame($u->canSeeStaffPayout(), ! isset($q->payoutBatches($u)['error']) && $q->payoutBatches($u)['batches'] !== [], "월정산 #{$u->id}");
        }

        // 최고관리자 — 자금 현황 · 월정산 둘 다
        ErpServer::actingAs($admin)->tool(CapitalStatusTool::class)->assertOk()->assertSee('123456789')->assertSee('순자산')->assertSee('E8E5F5');
        ErpServer::actingAs($admin)->tool(PayoutBatchesTool::class)->assertOk()->assertSee('98765432')->assertSee('2026-11')->assertSee('승인');
        // 업무관리자 — 월정산은 보이고(화면과 같다), 자금 손익은 안 보인다
        ErpServer::actingAs($manager)->tool(PayoutBatchesTool::class)->assertOk()->assertSee('98765432');
        ErpServer::actingAs($manager)->tool(CapitalStatusTool::class)->assertDontSee('123456789')->assertDontSee('순자산(자본)');
        // 재무 — 둘 다 화면에서 못 본다 → 금액이 안 나간다
        ErpServer::actingAs($this->finance)->tool(CapitalStatusTool::class)->assertDontSee('123456789');
        ErpServer::actingAs($this->finance)->tool(PayoutBatchesTool::class)->assertDontSee('98765432');
        // 기능설정에서 월정산 볼 사람을 재무로 지정하면 그때부터 보인다(화면과 같이 움직인다)
        Setting::updateOrCreate(['key' => 'staff_payout_viewers'], ['value' => json_encode([$this->finance->id]), 'type' => 'string']);
        ErpServer::actingAs($this->finance->fresh())->tool(PayoutBatchesTool::class)->assertOk()->assertSee('98765432');
        ErpServer::actingAs($manager->fresh())->tool(PayoutBatchesTool::class)->assertDontSee('98765432');

        // 내수직원 월정산은 볼 사람으로 지정된 사람에게만(회사 토글이 꺼져 있으면 아무에게도)
        ErpServer::actingAs($admin)->tool(PayoutBatchesTool::class)->assertDontSee('55554444');
        // 회사 순이익 · 사람별 지급액은 누구에게도 싣지 않는다(조립이 여러 갈래 — money-5 §9)
        $this->assertStringNotContainsString('company_net', json_encode($q->payoutBatches($admin)));
    }

    /**
     * 💸 월정산 송금 구성(월별 비교) — 월정산 화면을 보는 사람에게, 카드와 같은 값(승인 회차 = 박제)으로.
     * 항목을 더하면 송금 총액이 되고 안 맞으면 미설명 차액으로 보인다. 급여 합계는 급여 칸을 전부 볼 수 있는 사람에게만 — 아니면 송금 총액도 같이 뺀다.
     */
    public function test_payout_composition_closes_to_the_transfer_total_and_hides_payroll_without_permission(): void
    {
        $admin = User::factory()->create(['permission' => 'admin', 'role' => '관리', 'email_verified_at' => now()]);
        $q = new FinanceQueries;
        $batch = fn (string $month, string $status, ?array $snapshot) => SettlementPayoutBatch::create(['month' => $month, 'kind' => 'month', 'status' => $status, 'submitter_id' => $admin->id,
            'submitter_rank' => 2, 'current_level' => 3, 'total_payout' => 1_550_000, 'settlement_count' => 2, 'submitted_at' => now(), 'breakdown_snapshot' => $snapshot]);
        $people = [
            ['name' => '가상담당 가', 'type' => 'freelance', 'type_label' => '프리랜서', 'count' => 2, 'vehicles' => [['actual_payout' => 1_000_000], ['actual_payout' => 500_000]], 'payroll' => null,
                'incentive' => 100_000, 'adj_carry' => -50_000, 'adj_manual' => 0, 'heyman_pay' => 200_000, 'payout' => 1_750_000, 'pension' => 0],
            ['name' => '가상직원 다', 'type' => 'staff', 'type_label' => '직원', 'count' => 0, 'vehicles' => [], 'payroll' => 3_000_000, 'payout' => 3_000_000],
        ];
        $batch('2026-09', 'approved', ['month' => '2026-09', 'people' => $people, 'totals' => ['transfer_total' => 4_750_000, 'pension_total' => 0, 'company_net' => 900_000]]);
        $batch('2026-10', 'approved', ['month' => '2026-10', 'people' => $people, 'totals' => ['transfer_total' => 4_750_007, 'pension_total' => 0]]);
        $noSnapshot = $batch('2026-08', 'approved', null);
        $batch('2026-11', 'pending', null);
        $batch('2026-07', 'rejected', null);   // 반려 회차는 싣지 않는다

        $out = $q->payoutComposition($admin, 6);
        $this->assertSame(['2026-11', '2026-10', '2026-09', '2026-08'], array_column($out['months'], 'month'));
        $this->assertSame(2, count($q->payoutComposition($admin)['months']));   // 기본 = 최근 2회차
        $sep = $out['months'][2];
        $this->assertTrue($out['payroll_included']);
        $this->assertSame([2, 1_500_000, -50_000, 100_000, 200_000, 3_000_000, 4_750_000, 0],
            [$sep['settlement_count'], $sep['settlement_payout_krw'], $sep['adj_carryover_krw'], $sep['adj_incentive_krw'], $sep['heyman_settlement_krw'], $sep['payroll_krw'], $sep['transfer_total_krw'], $sep['unexplained_krw']]);
        $this->assertSame('2026-10-10 무렵', $sep['pay_due']);
        $this->assertStringContainsString('승인 완료', $sep['status']);
        $this->assertSame(7, $out['months'][1]['unexplained_krw']);   // 안 맞으면 추정하지 않고 그대로
        $this->assertSame([2, '프리랜서 1명 · 직원 1명'], [$sep['headcount'], $sep['headcount_by_type']]);
        // 💼 회사 순이익 = 월정산 카드가 보여 주는 값 그대로(카드 합계 띠와 같은 식)
        $card = SettlementPayoutBatch::where('month', '2026-09')->first();
        $this->assertSame(900_000 - $card->extraPaidOutsideTotal() + $card->leaverCompanyNet() + $card->excludedCompanyNet(), $sep['company_net_krw']);
        $this->assertSame(900_000, $sep['company_net_krw']);
        $this->assertSame($sep['transfer_total_krw'], $sep['actual_transfer_krw']);   // 승인 뒤 보류 · 추가가 없으면 같다
        $this->assertStringContainsString('결재 진행 중', $out['months'][0]['status']);
        $this->assertStringContainsString('지금 값으로 계산', $out['months'][3]['status']);
        $this->assertNull($noSnapshot->fresh()->breakdown_snapshot);   // 읽기 전용 — 조회가 박제를 만들지 않는다
        $json = json_encode($out, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('가상직원', $json);
        $this->assertStringNotContainsString('가상담당', $json);

        // 급여 칸을 다 볼 수 없는 사람 — 급여도, 급여를 역산할 수 있는 송금 총액도 없다
        Setting::updateOrCreate(['key' => 'payroll_viewers'], ['value' => json_encode(['employee' => [$this->finance->id]]), 'type' => 'string']);
        $limited = $q->payoutComposition($admin->fresh(), 6);
        $this->assertFalse($limited['payroll_included']);
        $this->assertArrayNotHasKey('payroll_krw', $limited['months'][2]);
        $this->assertArrayNotHasKey('transfer_total_krw', $limited['months'][2]);
        $this->assertArrayNotHasKey('company_net_krw', $limited['months'][2]);
        $this->assertSame(2, $limited['months'][2]['headcount']);   // 인원수는 금액이 아니다
        $this->assertSame(1_500_000, $limited['months'][2]['settlement_payout_krw']);
        $limitedJson = json_encode($limited, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('3000000', $limitedJson);
        $this->assertStringNotContainsString('4750000', $limitedJson);
        Setting::where('key', 'payroll_viewers')->delete();

        // 월정산 화면을 못 보는 사람 — 도구가 없다
        $this->assertFalse($this->finance->canSeeStaffPayout());
        $this->assertStringContainsString('권한', $q->payoutComposition($this->finance)['error']);
        ErpServer::actingAs($this->finance)->tool(PayoutCompositionTool::class)->assertDontSee('1500000');
        ErpServer::actingAs($admin->fresh())->tool(PayoutCompositionTool::class, ['months' => 6])->assertOk()->assertSee('4750000')->assertSee('E8E5F5');
        ErpServer::actingAs($admin->fresh())->tool(MyAccountTool::class)->assertSee('월정산 송금 구성');

        // 실제 주소(읽기 전용 강제) · 로그 라벨은 「자료 돌려줌」(AI 가 답했다는 뜻이 아니다)
        $this->pilot($admin);
        Passport::actingAs($admin->fresh(), [], 'api');
        $this->postJson('/mcp/erp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'payout_composition', 'arguments' => ['months' => 6, 'question' => '지난달 대비 월정산 비교']]])->assertOk();
        $this->assertSame('ok', DB::table('ai_connector_calls')->where('tool', 'payout_composition')->value('status'));
        $this->assertSame('자료 돌려줌', CallLog::STATUS_LABELS['ok']);
    }

    /**
     * 🔬 판매 · 입금 분석표 — 질문마다 도구를 만들지 않으려고 둔 한 도구. 기간을 안 주면 3개월이고 그 사실을 알린다 · 담당 범위 ·
     * 「그 시점까지 받은 돈」은 미수 accessor 와 같은 재료 · 한 번에 6개월까지.
     */
    public function test_sales_payment_analysis_default_period_scope_and_payment_timing(): void
    {
        $teamless = User::factory()->create(['permission' => 'user', 'role' => '관리', 'email_verified_at' => now()]);
        $q = new AnalysisQueries;
        $d = fn (int $ago) => now()->subDays($ago)->toDateString();
        Vehicle::query()->update(['sale_date' => $d(25)]);
        $ga = Vehicle::where('vehicle_number', '가상11가1111')->first();
        Vehicle::whereKey($ga->id)->update(['shipping_date' => $d(15)]);
        foreach ([[6_000, 20], [4_000, 5]] as [$amount, $ago]) {   // 선적일(15일 전)까지 60% → 그 뒤 완납
            FinalPayment::create(['vehicle_id' => $ga->id, 'amount' => $amount, 'type' => 'balance', 'payment_date' => $d($ago), 'exchange_rate' => 1400,
                'confirmed_at' => now(), 'confirmed_by_user_id' => $this->finance->id]);
        }
        FinalPayment::create(['vehicle_id' => $ga->id, 'amount' => 999, 'type' => 'balance', 'payment_date' => $d(18), 'exchange_rate' => 1400]);   // 확정 전 — 세지 않는다

        // 날짜 제한이 없으면 미수 accessor 가 세는 것과 같다(재료를 따로 만들지 않았다)
        foreach (Vehicle::with(['finalPayments', 'receivableHistories'])->get() as $v) {
            $this->assertEqualsWithDelta((float) $v->sale_total_amount - (float) $v->sale_unpaid_amount, AnalysisQueries::receivedUntil($v, null), 0.001, $v->vehicle_number);
        }

        $out = $q->analyze($this->finance);
        $this->assertStringContainsString('기간을 말하지 않아', $out['period_note']);
        $this->assertStringContainsString('3개월', $out['period_note']);
        $this->assertSame(now()->startOfMonth()->subMonths(3)->toDateString().' ~ '.now()->toDateString(), $out['period']);
        $this->assertSame(2, $out['total']['vehicle_count']);
        $gaRow = collect($out['groups'])->firstWhere('buyer', 'GA DEMO BUYER');
        $this->assertSame([1, 14_000_000, 0, 100.0, 1, 60.0, 0.0, 1, 20.0],
            [$gaRow['vehicle_count'], $gaRow['receivable_total_krw'], $gaRow['unpaid_now_krw'], $gaRow['paid_pct_now'], $gaRow['shipped_count'], $gaRow['avg_paid_pct_at_shipping'], $gaRow['full_paid_before_shipping_pct'], $gaRow['full_paid_count'], $gaRow['avg_days_to_full_paid']]);
        $naRow = collect($out['groups'])->firstWhere('buyer', 'NA SECRET BUYER');
        $this->assertSame([28_000_000, 0.0, 0, null], [$naRow['unpaid_now_krw'], $naRow['paid_pct_now'], $naRow['shipped_count'], $naRow['avg_paid_pct_at_shipping']]);
        $this->assertSame(array_sum(array_column($out['groups'], 'receivable_total_krw')), $out['total']['receivable_total_krw']);
        $this->assertCount(2, $out['vehicles']);   // 대수가 적으면 차량 줄도 같이
        $json = json_encode($out, JSON_UNESCAPED_UNICODE);
        foreach (['9001011234567', '01012345678', '_shipped', '"_id"'] as $never) {
            $this->assertStringNotContainsString($never, $json);
        }

        // 기간을 말한 경우 · 상한 · 거르기 · 묶는 기준
        $this->assertStringContainsString('지난 1개월', $q->analyze($this->finance, ['months' => 1])['period_note']);
        $this->assertSame(now()->startOfMonth()->subMonths(6)->toDateString(), substr($q->analyze($this->finance, ['months' => 99])['period'], 0, 10));
        $this->assertStringContainsString('6개월까지만', $q->analyze($this->finance, ['from' => '2025-01-01', 'to' => '2026-12-31'])['period_note']);
        $this->assertSame(1, $q->analyze($this->finance, ['buyer' => 'SECRET'])['total']['vehicle_count']);
        $byMonth = $q->analyze($this->finance, ['group_by' => 'month', 'then_by' => 'buyer']);
        $this->assertSame(2, $byMonth['group_count']);
        $this->assertSame(substr($d(25), 0, 7), $byMonth['groups'][0]['month']);

        // 🛒 매입 쪽 — 매입일로 자르면 아직 안 판 차도 들어오고, 구입처로 묶을 수 있다
        Vehicle::query()->update(['purchase_date' => $d(40), 'purchase_from' => '가상구입처 A']);
        Vehicle::create(['vehicle_number' => '가상66바6666', 'sales_channel' => 'export', 'currency' => 'USD', 'exchange_rate' => 1400, 'dhl_request' => false,
            'salesman_id' => $this->ga->id, 'purchase_date' => $d(10), 'purchase_price' => 7_000_000, 'purchase_from' => '가상구입처 B']);
        $bought = $q->analyze($this->finance, ['date_basis' => 'purchase_date', 'group_by' => 'purchase_from']);
        $this->assertSame([3, 17_000_000, 1, 15.0], [$bought['total']['vehicle_count'], $bought['total']['purchase_total_krw'], $bought['total']['unsold_count'], $bought['total']['avg_days_purchase_to_sale']]);
        $this->assertEqualsCanonicalizing(['가상구입처 A', '가상구입처 B'], array_column($bought['groups'], 'purchase_from'));
        $this->assertSame(2, $q->analyze($this->finance)['total']['vehicle_count']);   // 판매일 기준에는 안 판 차가 없다

        // 담당 범위 — 관리는 담당 영업의 차만, 범위가 빈 계정은 0
        $mine = $q->analyze($this->manager);
        $this->assertSame(1, $mine['total']['vehicle_count']);
        $this->assertStringNotContainsString('NA SECRET BUYER', json_encode($mine, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, $q->analyze($teamless)['total']['vehicle_count']);
        ErpServer::actingAs($this->manager)->tool(SalesPaymentAnalysisTool::class)->assertOk()->assertSee('GA DEMO BUYER')->assertSee('기간을 말하지 않아')->assertDontSee('NA SECRET BUYER');

        // 실제 주소(읽기 전용 강제)
        $this->pilot($this->finance);
        Passport::actingAs($this->finance, [], 'api');
        $this->postJson('/mcp/erp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'sales_payment_analysis', 'arguments' => ['group_by' => 'country', 'question' => '국가별 입금률']]])->assertOk();
        $this->assertSame('ok', DB::table('ai_connector_calls')->where('tool', 'sales_payment_analysis')->value('status'));
    }

    /**
     * 🔬 분석표 — 모델 · 브랜드로 묶기, 여러 담당자를 한 번에, 매입가 · 순수 판매가의 최저 · 평균 · 최고 (jin 2026-12-05).
     * 계기: 「판매 1 · 2위 담당자가 같은 모델을 샀나 · 매입가 판매가 차이」를 물었는데 모델 축이 없어 차량을 한 대씩 조회했다.
     */
    public function test_sales_payment_analysis_groups_by_model_and_gives_price_stats(): void
    {
        $q = new AnalysisQueries;
        $d = fn (int $ago) => now()->subDays($ago)->toDateString();
        Vehicle::query()->update(['purchase_date' => $d(30), 'brand' => '가상차', 'model_type' => '모델A']);
        $buyer = Buyer::where('name', 'GA DEMO BUYER')->first();
        $mk = fn (string $plate, $sm, string $model, int $buy, ?int $sale) => Vehicle::create(array_filter([
            'vehicle_number' => $plate, 'sales_channel' => 'export', 'currency' => 'USD', 'exchange_rate' => 1400, 'dhl_request' => false,
            'salesman_id' => $sm->id, 'purchase_date' => $d(20), 'purchase_price' => $buy, 'brand' => '가상차', 'model_type' => $model,
            'buyer_id' => $sale ? $buyer->id : null, 'sale_date' => $sale ? $d(10) : null, 'sale_price' => $sale,
        ], fn ($v) => $v !== null));
        $mk('가상33다3333', $this->ga, '모델A', 7_000_000, 8_000);    // 가: 모델A 2대(5,000,000 · 7,000,000)
        $mk('가상44라4444', $this->na, '모델B', 9_000_000, null);     // 나: 모델A 1대 + 모델B 1대(안 팔림)

        // 두 사람을 한 번에 — 모델 × 담당자
        $out = $q->analyze($this->finance, ['date_basis' => 'purchase_date', 'salesman' => '가상담당 가, 가상담당 나', 'group_by' => 'model', 'then_by' => 'salesman']);
        $this->assertSame(4, $out['total']['vehicle_count']);
        $rows = collect($out['groups'])->keyBy(fn ($g) => $g['model'].'|'.$g['salesman']);
        $this->assertEqualsCanonicalizing(['가상차 모델A|가상담당 가', '가상차 모델A|가상담당 나', '가상차 모델B|가상담당 나'], $rows->keys()->all());
        $gaA = $rows['가상차 모델A|가상담당 가'];
        $this->assertSame([2, 12_000_000, 5_000_000, 6_000_000, 7_000_000], [$gaA['vehicle_count'], $gaA['purchase_total_krw'], $gaA['purchase_min_krw'], $gaA['purchase_avg_krw'], $gaA['purchase_max_krw']]);
        // 순수 판매가 = 판매가 × 판매환율 (10,000 · 8,000 USD × 1,400)
        $this->assertSame([2, 25_200_000, 11_200_000, 12_600_000, 14_000_000], [$gaA['sale_price_count'], $gaA['sale_price_total_krw'], $gaA['sale_price_min_krw'], $gaA['sale_price_avg_krw'], $gaA['sale_price_max_krw']]);
        // 안 판 차 — 매입가는 세고 판매가 통계는 비운다
        $naB = $rows['가상차 모델B|가상담당 나'];
        $this->assertSame([1, 9_000_000, 0, null, null], [$naB['vehicle_count'], $naB['purchase_max_krw'], $naB['sale_price_count'], $naB['sale_price_min_krw'], $naB['sale_price_avg_krw']]);

        // 거르기 — 모델 · 진행 단계 · 한 사람
        $this->assertSame(1, $q->analyze($this->finance, ['date_basis' => 'purchase_date', 'model' => '모델B'])['total']['vehicle_count']);
        $this->assertSame(4, $q->analyze($this->finance, ['date_basis' => 'purchase_date', 'model' => '모델A, 모델B'])['total']['vehicle_count']);
        $this->assertSame(2, $q->analyze($this->finance, ['date_basis' => 'purchase_date', 'salesman' => '가상담당 가'])['total']['vehicle_count']);
        $stage = Vehicle::where('vehicle_number', '가상44라4444')->value('progress_status_cache');
        $this->assertSame(Vehicle::where('progress_status_cache', $stage)->count(), $q->analyze($this->finance, ['date_basis' => 'purchase_date', 'progress' => $stage])['total']['vehicle_count']);
        $this->assertSame(['가상차'], array_column($q->analyze($this->finance, ['date_basis' => 'purchase_date', 'group_by' => 'brand'])['groups'], 'brand'));

        // 💰 마진 — 정산 처리 화면을 보는 사람에게만, 값은 정산 accessor 그대로. 정산이 없는 차는 비어 있다.
        $car = Vehicle::where('vehicle_number', '가상11가1111')->first();
        $s = Settlement::create(['vehicle_id' => $car->id, 'salesman_id' => $this->ga->id, 'settlement_type' => 'ratio', 'settlement_ratio' => 50, 'settlement_status' => 'pending', 'attributed_month' => now()->startOfMonth()->toDateString()]);
        $s = $s->fresh();
        $withMargin = $q->analyze($this->finance, ['date_basis' => 'purchase_date', 'group_by' => 'salesman']);
        $gaRow = collect($withMargin['groups'])->firstWhere('salesman', '가상담당 가');
        $this->assertSame([1, (int) $s->display_margin, (int) $s->display_margin, (int) $s->actual_payout, (int) $s->company_net],
            [$gaRow['settled_count'], $gaRow['margin_total_krw'], $gaRow['margin_max_krw'], $gaRow['settlement_payout_total_krw'], $gaRow['company_net_total_krw']]);
        $this->assertSame(0, collect($withMargin['groups'])->firstWhere('salesman', '가상담당 나')['settled_count']);
        $this->assertNull(collect($withMargin['groups'])->firstWhere('salesman', '가상담당 나')['margin_avg_krw']);
        $this->assertSame((int) $s->display_margin, collect($withMargin['vehicles'])->firstWhere('vehicle', '가상11가1111')['margin_krw']);
        $sales = $this->ga->user;   // 영업 — 정산 처리 화면을 못 본다
        $this->assertFalse($sales->canSeeSettlementScreen());
        $noMargin = json_encode($q->analyze($sales, ['date_basis' => 'purchase_date', 'group_by' => 'model']), JSON_UNESCAPED_UNICODE);
        foreach (['margin_krw', 'margin_total', 'company_net', 'settlement_payout', 'settled_count'] as $never) {
            $this->assertStringNotContainsString($never, $noMargin);
        }

        // 담당 범위는 그대로 — 관리는 이름을 둘 다 넣어도 담당 영업의 차만
        $mine = $q->analyze($this->manager, ['date_basis' => 'purchase_date', 'salesman' => '가상담당 가, 가상담당 나', 'group_by' => 'model', 'then_by' => 'salesman']);
        $this->assertSame(['가상담당 가'], array_values(array_unique(array_column($mine['groups'], 'salesman'))));
        ErpServer::actingAs($this->finance)->tool(SalesPaymentAnalysisTool::class, ['date_basis' => 'purchase_date', 'group_by' => 'model', 'model' => '모델B'])->assertOk()->assertSee('가상차 모델B')->assertDontSee('가상차 모델A');
    }

    /** 🧾 내수직원 월정산 구성 — 볼 사람으로 지정된 사람 + 최고관리자 이상(jin 12-04). 사람별 금액은 없다. */
    public function test_domestic_payout_composition_is_for_designated_viewers_and_admins(): void
    {
        $admin = User::factory()->create(['permission' => 'admin', 'role' => '관리', 'email_verified_at' => now()]);
        $bizManager = User::factory()->create(['permission' => 'manager', 'role' => '관리', 'email_verified_at' => now()]);
        $q = new FinanceQueries;
        foreach ([['2026-10', 'approved', 3_000_000], ['2026-11', 'pending', 3_300_000]] as [$month, $status, $total]) {
            SettlementPayoutBatch::create(['month' => $month, 'kind' => 'domestic', 'status' => $status, 'submitter_id' => $admin->id, 'submitter_rank' => 2, 'current_level' => 3,
                'total_payout' => $total, 'settlement_count' => 0, 'submitted_at' => now(),
                'breakdown_snapshot' => $status === 'approved' ? ['month' => $month, 'people' => [['name' => '가상내수 라', 'payout' => 1_000_000], ['name' => '가상내수 마', 'payout' => 2_000_000]], 'totals' => []] : null]);
        }
        $out = $q->domesticComposition($admin);
        $this->assertSame(['2026-11', '2026-10'], array_column($out['months'], 'month'));
        $this->assertSame([3_000_000, 2, '승인 완료'], [$out['months'][1]['payout_total_krw'], $out['months'][1]['headcount'], $out['months'][1]['status']]);
        $this->assertStringNotContainsString('가상내수', json_encode($out, JSON_UNESCAPED_UNICODE));

        // 지정되지 않은 업무관리자 · 재무는 못 본다 → 지정하면 본다
        foreach ([$bizManager, $this->finance] as $u) {
            $this->assertStringContainsString('권한', $q->domesticComposition($u)['error']);
            ErpServer::actingAs($u)->tool(DomesticPayoutCompositionTool::class)->assertDontSee('3300000');
        }
        Setting::query()->updateOrCreate(['key' => 'domestic_payout_viewers'], ['value' => json_encode([$bizManager->id]), 'type' => 'string']);
        $this->assertArrayNotHasKey('error', $q->domesticComposition($bizManager->fresh()));
        ErpServer::actingAs($admin)->tool(DomesticPayoutCompositionTool::class)->assertOk()->assertSee('3300000')->assertSee('E8E5F5');
    }

    /** 💴 사람별 급여 · 월정산 실지급 — 화면에서 그 사람의 급여 칸을 볼 수 있는 사람에게만 붙는다(jin 12-04). */
    public function test_per_person_payroll_only_for_those_who_can_see_that_payroll(): void
    {
        $admin = User::factory()->create(['permission' => 'admin', 'role' => '관리', 'email_verified_at' => now()]);
        $this->ga->update(['type' => 'employee']);
        $prev = now()->startOfMonth()->subMonth()->format('Y-m');
        $vehicleId = Vehicle::where('vehicle_number', '가상11가1111')->value('id');
        Settlement::create(['vehicle_id' => $vehicleId, 'salesman_id' => $this->ga->id, 'settlement_type' => 'per_unit', 'per_unit_amount' => 100000, 'settlement_status' => 'pending', 'attributed_month' => $prev.'-01']);
        SettlementPayoutBatch::create(['month' => $prev, 'kind' => 'month', 'status' => 'approved', 'submitter_id' => $admin->id, 'submitter_rank' => 2, 'current_level' => 3, 'total_payout' => 100_000, 'settlement_count' => 1,
            'breakdown_snapshot' => ['month' => $prev, 'totals' => [], 'people' => [
                ['salesman_id' => $this->ga->id, 'name' => '가상담당 가', 'type' => 'employee', 'type_label' => '사내직원', 'payroll' => 2_000_000, 'payout' => 2_100_000],
                ['salesman_id' => $this->na->id, 'name' => '가상담당 나', 'type' => 'freelance', 'type_label' => '프리랜서', 'payroll' => null, 'payout' => 555_000],
            ]]]);
        $q = new StatsQueries;

        $out = $q->settlementsBySalesman($admin, 2);
        $this->assertTrue($out['payroll_included']);
        $ga = collect($out['rows'])->firstWhere('salesman', '가상담당 가');
        $this->assertSame([$prev, 1, 2_000_000, 2_100_000], [$ga['month'], $ga['settlement_count'], $ga['payroll_krw'], $ga['monthly_paid_total_krw']]);
        $na = collect($out['rows'])->firstWhere('salesman', '가상담당 나');   // 정산은 없지만 월정산 카드에 실린 사람
        $this->assertSame([0, null, 555_000], [$na['settlement_count'], $na['payroll_krw'], $na['monthly_paid_total_krw']]);
        $this->assertSame(1, $out['totals_by_month'][0]['people']);   // 정산 인원에는 정산이 있는 사람만
        $this->assertArrayNotHasKey('_id', $ga);

        // 사내직원 급여 칸을 볼 수 없게 되면 — 그 사람의 급여 · 실지급은 빠지고 정산 실지급만 남는다
        Setting::updateOrCreate(['key' => 'payroll_viewers'], ['value' => json_encode(['employee' => [$this->finance->id]]), 'type' => 'string']);
        $limited = $q->settlementsBySalesman($admin->fresh(), 2);
        $gaLimited = collect($limited['rows'])->firstWhere('salesman', '가상담당 가');
        $this->assertArrayNotHasKey('payroll_krw', $gaLimited);
        $this->assertStringNotContainsString('2000000', json_encode($limited));
        $this->assertStringNotContainsString('2100000', json_encode($limited));
        // 월정산 화면을 못 보는 사람(재무 · 저장 전 기본) — 정산 실지급만
        $this->assertFalse($q->settlementsBySalesman($this->finance, 2)['payroll_included']);
    }

    /** 📅 그날의 숫자 기록 — 같은 날 다시 적으면 덮어쓴다 · 화면과 같은 함수의 값 · 전체 범위를 보는 계정만(미수는 채권관리를 보는 사람만). */
    public function test_daily_stat_snapshots_and_history_trend(): void
    {
        $clearance = User::factory()->create(['permission' => 'user', 'role' => '수출통관', 'email_verified_at' => now()]);
        $this->travelTo(now()->subDays(40));
        $this->artisan('stats:snapshot-daily')->assertSuccessful();
        $this->travelBack();
        $this->artisan('stats:snapshot-daily')->assertSuccessful();
        $count = DailyStatSnapshot::count();
        $this->artisan('stats:snapshot-daily')->assertSuccessful();
        $this->assertSame($count, DailyStatSnapshot::count());   // 같은 날은 덮어쓴다
        $today = now()->toDateString();
        $this->assertSame(Vehicle::query()->awaitingPurchasePayment()->count(), (int) DailyStatSnapshot::where('snapshot_date', $today)->where('metric', 'awaiting_purchase_count')->value('value'));
        $this->assertSame((int) Vehicle::query()->action('sale_unpaid')->sum('sale_unpaid_amount_krw_cache'), (int) DailyStatSnapshot::where('snapshot_date', $today)->where('metric', 'receivable_krw')->value('value'));
        $this->assertSame(2, (int) DailyStatSnapshot::where('snapshot_date', $today)->where('metric', 'like', 'progress:%')->sum('value'));

        $q = new StatsQueries;
        $stock = $q->history($this->finance);
        $this->assertStringContainsString('기간을 말하지 않아', $stock['period_note']);
        $this->assertSame(now()->subDays(40)->toDateString(), $stock['recorded_since']);
        $this->assertSame([now()->subDays(40)->toDateString(), $today], array_column($stock['rows'], 'date'));
        $this->assertSame(2, $stock['rows'][1]['awaiting_purchase_count']);
        $this->assertSame([$today], array_column($q->history($this->finance, 'stock', 1)['rows'], 'date'));
        $this->assertSame(2, array_sum(array_diff_key($q->history($this->finance, 'progress')['rows'][1], ['date' => 1])));
        $this->assertSame(28_000_000 + 14_000_000, $q->history($this->finance, 'receivable')['rows'][1]['receivable_krw']);

        // 수출통관 — 전체 범위라 재고 · 진행 단계는 보지만 미수는 못 본다. 관리(담당 범위가 있음)는 회사 전체 숫자를 못 본다
        $this->assertArrayNotHasKey('error', $q->history($clearance, 'progress'));
        $this->assertStringContainsString('권한', $q->history($clearance, 'receivable')['error']);
        $this->assertStringContainsString('권한', $q->history($this->manager)['error']);
        ErpServer::actingAs($this->manager)->tool(HistoryTrendTool::class)->assertDontSee('awaiting_purchase_count');

        $this->pilot($this->finance);
        Passport::actingAs($this->finance, [], 'api');
        $this->postJson('/mcp/erp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'history_trend', 'arguments' => ['topic' => 'stock', 'question' => '한 달 전 재고 몇 대였어?']]])->assertOk();
        $this->assertSame('ok', DB::table('ai_connector_calls')->where('tool', 'history_trend')->value('status'));
    }

    /**
     * 🚦 부하 보호(2026-12-05) — 무거운 도구는 사람당 분당 6회 · 회사 전체 동시 3개, 넘으면 도구를 돌리지 않고 「잠시 뒤 다시」.
     * 커넥터 전체는 사람당 분당 30회 · 연결 등록은 IP 당 분당 10회 · 조회 기록은 180일 보관.
     */
    public function test_heavy_tools_are_rate_limited_and_capped_in_concurrency(): void
    {
        $this->pilot($this->finance);
        Passport::actingAs($this->finance, [], 'api');
        $call = fn (string $tool) => $this->postJson('/mcp/erp', ['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => []]]);

        // 동시 실행 — 슬롯 3개가 다 차 있으면 도구를 돌리지 않는다
        $held = [];
        for ($i = 0; $i < AiConnectorRequest::HEAVY_CONCURRENT; $i++) {
            $held[] = tap(Cache::lock('ai-heavy-slot-'.$i, 30))->get();
        }
        $busy = $call('sales_payment_analysis')->assertOk()->json();
        $this->assertTrue($busy['result']['isError']);
        $this->assertSame(9, $busy['id']);
        $this->assertStringContainsString('잠시 제한', $busy['result']['content'][0]['text']);
        $row = DB::table('ai_connector_calls')->where('tool', 'sales_payment_analysis')->orderByDesc('id')->first();
        $this->assertSame('error', $row->status);
        $this->assertStringContainsString('호출 제한', $row->result_summary);
        $this->assertFalse(ViewerGuard::$forceReadOnly);
        $call('stock_status')->assertOk()->assertJsonPath('result.isError', false);   // 가벼운 도구는 슬롯과 무관
        array_map(fn ($l) => $l->release(), $held);

        // 풀리면 돌고, 끝나면 슬롯을 돌려준다
        $call('sales_payment_analysis')->assertOk()->assertJsonPath('result.isError', false);
        $free = Cache::lock('ai-heavy-slot-0', 5);
        $this->assertTrue($free->get());
        $free->release();

        // 사람당 분당 6회 — 위에서 2번 썼다(슬롯이 없어 못 돈 것도 센다). 4번 더 되고 그다음은 막힌다
        for ($i = 0; $i < AiConnectorRequest::HEAVY_PER_MINUTE - 2; $i++) {
            $call('settlement_status')->assertOk();
        }
        $limited = $call('payout_composition')->assertOk()->json();
        $this->assertTrue($limited['result']['isError']);
        $this->assertStringContainsString('1분에 6번', $limited['result']['content'][0]['text']);

        // 커넥터 전체 — 사람당 분당 30회(위에서 8번 불렀다)
        for ($i = 0; $i < 22; $i++) {
            $call('my_account')->assertOk();
        }
        $call('my_account')->assertStatus(429);

        // 연결 등록 주소 — IP 당 분당 10회
        $register = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'oauth/register');
        $this->assertContains('throttle:ai-register', $register->gatherMiddleware());

        // 조회 기록 보관 180일
        DB::table('ai_connector_calls')->insert(['user_id' => $this->finance->id, 'method' => 'tools/call', 'tool' => 'my_account', 'created_at' => now()->subDays(AiConnectorCall::KEEP_DAYS + 1)]);
        $before = DB::table('ai_connector_calls')->count();
        $this->artisan('model:prune', ['--model' => [AiConnectorCall::class]])->assertSuccessful();
        $this->assertSame($before - 1, DB::table('ai_connector_calls')->count());
    }

    /** 🪪 「나 누구로 연결돼 있어?」 — 계정 · 권한 · 범위 · 볼 수 있는 것. 전화번호는 안 나간다. 허용 화면에도 계정이 크게 보인다. */
    public function test_my_account_tool_and_consent_screen_show_which_account_is_bound(): void
    {
        $admin = User::factory()->create(['permission' => 'admin', 'role' => '관리', 'name' => '가상 최고관리자', 'email' => 'top@example.com', 'phone' => '010-7777-0000']);
        $this->pilot($admin, $this->manager, $this->finance);

        ErpServer::actingAs($admin)->tool(MyAccountTool::class)->assertOk()
            ->assertSee('가상 최고관리자')->assertSee('top@example.com')->assertSee('최고관리자')->assertSee('전체 차량')->assertSee('자금 현황')->assertSee('월정산 내역')
            ->assertDontSee('010-7777-0000');
        // 관리 — 담당 범위 · 재무 도구 없음(자금 현황은 못 본다)
        ErpServer::actingAs($this->manager)->tool(MyAccountTool::class)->assertOk()->assertSee('담당 영업 1명')->assertDontSee('자금 현황');
        // 재무 — 전체 차량 · 재무용 가이드 · 사용자 목록 없음
        ErpServer::actingAs($this->finance)->tool(MyAccountTool::class)->assertOk()->assertSee('전체 차량')->assertSee('재무용')->assertDontSee('사용자 목록');

        // 허용 화면 — 이름 · 권한이 눈에 띄는 칸에 나오고, 아니면 취소하라는 안내가 있다
        $html = view('mcp.authorize', [
            'client' => (object) ['name' => 'ChatGPT', 'redirect_uris' => ['https://chatgpt.com/connector/oauth/x'], 'logo_uri' => null, 'client_uri' => null, 'id' => 'c1'],
            'user' => $admin, 'scopes' => [], 'request' => request(), 'authToken' => 'tok',
        ])->render();
        $box = substr($html, strpos($html, 'data-ai-consent-account'));
        $box = substr($box, 0, strpos($box, '</div>'));
        $this->assertStringContainsString('가상 최고관리자', $box);
        $this->assertStringContainsString('top@example.com', $box);
        $this->assertStringContainsString(__('nav.permission.admin'), $box);
        $this->assertStringContainsString(__('common.ai_connector_consent_warning'), $box);
    }

    /** 📝 결과 판정 — 답함 · 빈 결과 · 권한 없음 · 오류 · 답 못 함. 요약에 조회된 값(금액 · 이름)이 들어가지 않는다. */
    public function test_call_outcome_is_judged_without_keeping_the_data(): void
    {
        $rpc = fn (array $sc) => ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [], 'structuredContent' => $sc]];

        $this->assertSame(['status' => 'ok', 'result_count' => 2, 'result_summary' => '찾은 자료: 선적요청 · 채권관리'],
            CallLog::judge('guide_search', $rpc(['results' => [['title' => '선적요청', 'text' => '본문'], ['title' => '채권관리', 'text' => '본문']]])));
        $this->assertSame('empty', CallLog::judge('guide_search', $rpc(['results' => []]))['status']);
        $this->assertSame('empty', CallLog::judge('vehicle_lookup', $rpc(['vehicles' => [], 'note' => '맞는 차가 없거나 …']))['status']);
        $this->assertSame('denied', CallLog::judge('capital_status', $rpc(['error' => '자금 현황을 볼 권한이 없습니다.']))['status']);
        $this->assertSame('error', CallLog::judge('vehicle_lookup', $rpc(['error' => '차량번호를 3글자 이상 넣어 주세요.']))['status']);
        $this->assertSame('empty', CallLog::judge('capital_status', $rpc(['note' => '입력된 통장 마감잔액이 없어 …']))['status']);
        $this->assertSame('gap', CallLog::judge('report_unanswered', $rpc(['recorded' => true]))['status']);
        $this->assertSame('error', CallLog::judge('guide_search', ['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32602, 'message' => 'Tool not found']])['status']);
        $this->assertSame('error', CallLog::judge('guide_search', null)['status']);

        // 표 자료 — 건수만. 차량번호 · 바이어 · 금액은 요약에 없다
        $out = CallLog::judge('receivables_summary', $rpc(['vehicle_count' => 3, 'unpaid_krw' => 987_654_321, 'by_buyer' => [['buyer' => 'NA SECRET BUYER']], 'top_vehicles' => [['vehicle' => '가상22나2222']]]));
        $this->assertSame(['status' => 'ok', 'result_count' => 3, 'result_summary' => '3건'], $out);
    }

    /** 🙋 실제 주소로 부르면 — 질문이 따로 남고, 결과가 판정돼 적힌다. 「답 못 함」 신고는 로그 화면 · 관제 요약이 잡고, 처리하면 빠진다. */
    public function test_calls_through_the_real_route_keep_the_question_and_feed_the_control_center(): void
    {
        $this->pilot($this->finance);
        Passport::actingAs($this->finance, [], 'api');
        $call = fn (string $tool, array $args) => $this->postJson('/mcp/erp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]);

        $call('guide_search', ['query' => '선적요청', 'question' => '선적요청은 어디서 해?'])->assertOk();
        $row = DB::table('ai_connector_calls')->where('tool', 'guide_search')->first();
        $this->assertSame('선적요청은 어디서 해?', $row->question);
        $this->assertStringNotContainsString('어디서', (string) $row->arguments);   // 질문은 인자 칸에 두 번 적지 않는다
        $this->assertStringContainsString('선적요청', (string) $row->arguments);
        $this->assertContains($row->status, ['ok', 'empty']);
        $this->assertNotNull($row->duration_ms);
        $this->assertFalse(ViewerGuard::$forceReadOnly);

        // 관리자 대시보드를 못 보는 사람에게는 월별 판매 통계 도구가 없다(오류로 적힌다)
        $call('sales_monthly', ['question' => '이번 달 몇 대 팔았어?']);
        $this->assertSame('error', DB::table('ai_connector_calls')->where('tool', 'sales_monthly')->value('status'));

        // 아직 답 못 한 질문이 없다 → 관제 요약에 줄이 없다
        $this->assertSame([], CallLog::unanswered());
        $this->assertNotContains('AI 조회', array_column(OpsSummary::anomalies(), 'kind'));

        // AI 가 「맞는 도구가 없다」고 알림 → 답 못 한 질문 1건
        $call('report_unanswered', ['question' => 'NA SECRET BUYER 이번 달 선적 일정 알려 줘', 'needed' => '월별 선적 일정'])->assertOk()->assertSee('recorded');
        $this->assertSame('gap', DB::table('ai_connector_calls')->where('tool', 'report_unanswered')->value('status'));
        // 가이드만 연달아 3번 → 「헤맨 것」 한 묶음
        foreach (['월별 매출', '판매 통계', '대시보드'] as $q) {
            $call('guide_search', ['query' => $q, 'question' => '월별 매출 보여 줘']);
        }
        // 서로 다른 가이드 질문을 연달아 한 것은 헤맨 것이 아니다(정상 사용)
        foreach (['정산 예외는 뭐야?', '채권관리는 어디 있어?', '말소는 어떻게 해?'] as $q) {
            $call('guide_search', ['query' => '가이드', 'question' => $q]);
        }
        $open = CallLog::unanswered();
        $this->assertSame(['gap', 'thrash'], collect($open)->pluck('type')->sort()->values()->all());
        $thrash = collect($open)->firstWhere('type', 'thrash');
        $this->assertCount(3, $thrash['ids']);   // 질문이 다른 앞의 「선적요청」 · 뒤의 정상 질문 3개는 묶음에 안 들어간다
        $this->assertStringContainsString('월별 매출', $thrash['detail']);

        // 관제 요약 — 건수는 실리고, 질문 글(바이어 이름)은 밖으로 나가지 않는다
        $line = collect(OpsSummary::anomalies())->firstWhere('kind', 'AI 조회');
        $this->assertSame(2, $line['count']);
        $this->assertSame(2, $line['level']);   // AI 가 직접 알린 것이 있으면 주의
        $ops = json_encode([$line, OpsSummary::links()['ai_connector']], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('NA SECRET', $ops);
        $this->assertStringNotContainsString('선적 일정', $ops);
        $this->assertSame(1, OpsSummary::links()['ai_connector']['open_gap']);
        $this->assertSame(1, OpsSummary::links()['ai_connector']['users_7d']);

        // 로그 화면 — 시스템관리자만. 질문 · 결과가 보이고, [처리함]을 누르면 관제 줄이 빠진다
        $super = User::factory()->create(['permission' => 'super', 'role' => '관리', 'email_verified_at' => now()]);
        $admin = User::factory()->create(['permission' => 'admin', 'role' => '관리', 'email_verified_at' => now()]);
        $this->actingAs($admin, 'web')->get('/admin/ai-connector-logs')->assertForbidden();
        $this->actingAs($super, 'web')->get('/admin/ai-connector-logs')->assertOk()
            ->assertSee('선적요청은 어디서 해?')->assertSee('NA SECRET BUYER 이번 달 선적 일정 알려 줘')->assertSee('답 못 함 신고')->assertSee('가이드 반복');
        $page = Volt::actingAs($super)->test('admin.ai-connector-logs.index');
        foreach ($open as $o) {
            $page->call('closeOpenItem', implode(',', $o['ids']));
        }
        $this->assertSame([], CallLog::unanswered());
        $this->assertNotContains('AI 조회', array_column(OpsSummary::anomalies(), 'kind'));
        $this->assertSame($super->id, (int) DB::table('ai_connector_calls')->where('tool', 'report_unanswered')->value('handled_by'));
        // 상태 칩 — 「답 못 함」만
        $page->call('chipClick', 'status', 'gap')->assertSee('NA SECRET BUYER 이번 달')->assertDontSee('선적요청은 어디서 해?');

        // 꺼진 회사는 관제 요약에 아무것도 싣지 않는다
        Setting::updateOrCreate(['key' => AiConnector::KEY_ENABLED], ['value' => '0', 'type' => 'boolean']);
        $this->assertNull(OpsSummary::links()['ai_connector']);
    }

    /** 🔌 연결 현황 · [연결 끊기] — 토큰이 끊기고 감사로그가 남는다. */
    public function test_log_screen_lists_connections_and_can_disconnect_one(): void
    {
        $this->pilot($this->finance);
        $super = User::factory()->create(['permission' => 'super', 'role' => '관리', 'email_verified_at' => now()]);
        $clientId = (string) Str::uuid();
        DB::table('oauth_clients')->insert(['id' => $clientId, 'name' => 'ChatGPT', 'redirect_uris' => '[]', 'grant_types' => '[]', 'revoked' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('oauth_access_tokens')->insert(['id' => 'tok-live', 'user_id' => $this->finance->id, 'client_id' => $clientId, 'revoked' => false, 'created_at' => now(), 'updated_at' => now()]);

        $page = Volt::actingAs($super)->test('admin.ai-connector-logs.index')->assertSee($this->finance->name);
        $this->assertSame(['ChatGPT'], array_column($page->instance()->connections, 'client'));
        $page->call('disconnectUser', $this->finance->id);
        $this->assertSame(1, (int) DB::table('oauth_access_tokens')->where('id', 'tok-live')->value('revoked'));
        $this->assertSame(1, AuditLog::where('action', 'ai_connector_revoked')->where('auditable_id', $this->finance->id)->count());
        $this->assertSame([], $page->instance()->connections);
    }

    /** 📊 월별 판매 통계 — 관리자 대시보드와 같은 숫자, 같은 권한(최고 · 시스템관리자). */
    public function test_sales_monthly_matches_the_admin_dashboard_and_its_permission(): void
    {
        $admin = User::factory()->create(['permission' => 'admin', 'role' => '관리', 'email_verified_at' => now()]);
        $manager = User::factory()->create(['permission' => 'manager', 'role' => '관리']);
        $this->pilot($admin, $manager, $this->finance);
        $year = (int) now()->year;
        // 올해 판매 2대(외화 · 원화) + 매입취소 1대(대수에는 세고 금액에서는 뺀다 — 화면이 그렇다)
        Vehicle::query()->update(['sale_date' => "{$year}-03-10", 'purchase_date' => "{$year}-02-01"]);
        $krw = Vehicle::create(['vehicle_number' => '가상33다3333', 'sales_channel' => 'export', 'currency' => 'KRW', 'exchange_rate' => 1, 'dhl_request' => false,
            'salesman_id' => $this->ga->id, 'sale_date' => "{$year}-03-20", 'sale_price' => 7_000_000, 'purchase_price' => 5_000_000]);
        $cancelled = Vehicle::create(['vehicle_number' => '가상44라4444', 'sales_channel' => 'export', 'currency' => 'USD', 'exchange_rate' => 1400, 'dhl_request' => false,
            'salesman_id' => $this->na->id, 'sale_date' => "{$year}-03-25", 'sale_price' => 99_999, 'purchase_price' => 5_000_000]);
        Vehicle::whereKey($cancelled->id)->update(['cancel_status' => Vehicle::CANCEL_ACTIVE]);

        $data = (new SalesQueries)->monthly($admin, $year);
        $march = $data['months'][2];
        $this->assertSame("{$year}-03", $march['month']);
        $this->assertSame(4, $march['sale_count']);
        $this->assertSame(10_000 * 1400 + 20_000 * 1400 + 7_000_000, $march['sales_krw']);
        $this->assertSame(2, $data['months'][1]['purchase_count']);

        // 관리자 대시보드와 같은 값
        $chart = Volt::actingAs($admin)->test('admin.dashboard')->set('dateFrom', "{$year}-01-01")->set('dateTo', "{$year}-12-31")->instance()->monthlyChartData;
        $this->assertSame($chart['counts']['sale'], array_column($data['months'], 'sale_count'));
        $this->assertSame($chart['sales_krw'], array_column($data['months'], 'sales_krw'));
        $this->assertSame($chart['counts']['purchase'], array_column($data['months'], 'purchase_count'));

        // 도구 — 최고관리자에게만. 마진 · 회사이익은 싣지 않는다
        ErpServer::actingAs($admin)->tool(SalesMonthlyTool::class, ['year' => $year])->assertOk()->assertSee('가상담당 가')->assertSee('E8E5F5')->assertSee((string) $march['sales_krw'])
            ->assertDontSee('company_net')->assertDontSee('margin');
        foreach ([$manager, $this->finance, $this->manager] as $u) {
            $this->assertFalse($u->canViewAdminDashboard());
            $this->assertArrayHasKey('error', (new SalesQueries)->monthly($u, $year));
            ErpServer::actingAs($u)->tool(SalesMonthlyTool::class, ['year' => $year])->assertDontSee((string) $march['sales_krw']);
        }
        ErpServer::actingAs($admin)->tool(MyAccountTool::class)->assertSee('월별 판매 통계');
        ErpServer::actingAs($manager)->tool(MyAccountTool::class)->assertDontSee('월별 판매 통계');
    }

    /**
     * 📊 통계 도구 8개 (jin 2026-12-04 «원래 우리 역할대로 … 6 · 7 · 8 은 업무관리자 이상») —
     * 권한은 화면 그대로 · 담당 범위가 비면 아무것도 안 보인다 · 숫자는 화면 · 알림톡 · 월별 판매 통계와 맞는다 · 실제 주소(읽기 전용 강제)에서도 돈다.
     */
    public function test_stats_tools_follow_screen_permissions_scope_and_shared_numbers(): void
    {
        $admin = User::factory()->create(['permission' => 'admin', 'role' => '관리', 'email_verified_at' => now()]);
        $bizManager = User::factory()->create(['permission' => 'manager', 'role' => '관리', 'email_verified_at' => now()]);
        $clearance = User::factory()->create(['permission' => 'user', 'role' => '수출통관', 'email_verified_at' => now()]);
        $teamless = User::factory()->create(['permission' => 'user', 'role' => '관리', 'email_verified_at' => now()]);          // 담당 영업 0명
        $unlinkedSales = User::factory()->create(['permission' => 'user', 'role' => '영업', 'email_verified_at' => now()]);    // Salesman 연결 없음
        $q = new StatsQueries;
        $year = (int) now()->year;
        $today = now()->toDateString();

        $country = Country::create(['name' => '가상국', 'code' => 'ZZZ']);
        Buyer::where('name', 'GA DEMO BUYER')->update(['country_id' => $country->id]);
        $port = Port::create(['type' => 'discharge', 'name' => 'DEMO PORT', 'is_active' => true]);
        Vehicle::query()->update(['sale_date' => $today, 'purchase_date' => "{$year}-01-05", 'shipping_date' => $today]);
        Vehicle::where('vehicle_number', '가상11가1111')->update(['discharge_port_id' => $port->id]);
        $cancelled = Vehicle::create(['vehicle_number' => '가상55마5555', 'sales_channel' => 'export', 'currency' => 'USD', 'exchange_rate' => 1400, 'dhl_request' => false,
            'salesman_id' => $this->na->id, 'sale_date' => $today, 'sale_price' => 99_999, 'purchase_price' => 3_000_000, 'purchase_date' => "{$year}-01-06"]);
        Vehicle::whereKey($cancelled->id)->update(['cancel_status' => Vehicle::CANCEL_ACTIVE]);

        // ── 6 · 8 바이어별 · 도착지별 — 합계가 월별 판매 통계와 맞는다. 업무관리자 이상만 ──
        $monthlyTotal = (new SalesQueries)->monthly($admin, $year)['sales_krw_total'];
        $this->assertSame(10_000 * 1400 + 20_000 * 1400, $monthlyTotal);
        foreach ([$admin, $bizManager] as $u) {
            $byBuyer = $q->salesByBuyer($u, $year);
            $this->assertSame($monthlyTotal, $byBuyer['sales_krw_total']);
            $this->assertSame($monthlyTotal, array_sum(array_column($byBuyer['by_buyer'], 'sales_krw')));
            $this->assertSame(['NA SECRET BUYER', 'GA DEMO BUYER'], array_column($byBuyer['by_buyer'], 'buyer'));
            $dest = $q->salesByDestination($u, $year, (int) now()->month);
            $this->assertSame($monthlyTotal, $dest['sales_krw_total']);
            $this->assertSame($monthlyTotal, array_sum(array_column($dest['by_country'], 'sales_krw')));
            $this->assertSame($monthlyTotal, array_sum(array_column($dest['by_discharge_port'], 'sales_krw')));
            $this->assertEqualsCanonicalizing(['가상국', '(국가 미입력)'], array_column($dest['by_country'], 'country'));
            $this->assertEqualsCanonicalizing(['DEMO PORT', '(도착항 미입력)'], array_column($dest['by_discharge_port'], 'port'));
            // ── 7 월별 매입 — 대수는 월별 판매 통계와 같은 값, 매입취소 차도 들어간다고 따로 알린다 ──
            $purchase = $q->purchaseMonthly($u, $year);
            $this->assertSame(3, $purchase['months'][0]['purchase_count']);
            $this->assertSame(5_000_000 * 2 + 3_000_000, $purchase['purchase_krw_total']);
            $this->assertSame(['count' => 1, 'purchase_krw' => 3_000_000], array_intersect_key($purchase['cancelled_in_total'], ['count' => 0, 'purchase_krw' => 0]));
        }
        $this->assertSame(array_column((new SalesQueries)->monthly($admin, $year)['months'], 'purchase_count'), array_column($q->purchaseMonthly($admin, $year)['months'], 'purchase_count'));
        foreach ([$this->manager, $this->finance, $clearance] as $u) {
            foreach ([$q->salesByBuyer($u), $q->salesByDestination($u), $q->purchaseMonthly($u)] as $out) {
                $this->assertStringContainsString('권한', $out['error']);
            }
            ErpServer::actingAs($u)->tool(SalesByBuyerTool::class)->assertDontSee('NA SECRET BUYER');
        }

        // ── 2 주간 실적 — 주간현황 알림톡과 같은 숫자. 최고 · 시스템관리자만(업무관리자도 안 된다) ──
        $weekly = $q->weekly($admin);
        $vars = AlimtalkWeeklySummary::buildVars();
        $this->assertSame($vars['판매건수'], number_format($weekly['sale_count']));
        $this->assertSame($vars['매출액'], number_format($weekly['sales_krw']).'원');
        $this->assertSame(3, $weekly['sale_count']);   // 알림톡은 매입취소 차도 센다 — basis 에 적어 둔 차이
        $this->assertStringContainsString('▶ 가상담당 가: 1대 · 14,000,000원', $vars['담당자실적']);
        $this->assertSame(0, $q->weekly($admin, 1)['sale_count']);
        foreach ([$bizManager, $this->manager, $this->finance] as $u) {
            $this->assertStringContainsString('권한', $q->weekly($u)['error']);
        }

        // ── 1 정산 현황 — 「정산 처리」 화면을 보는 사람. 실지급액 합은 정산 한 건씩 계산한 값의 합 ──
        $s = Settlement::create(['vehicle_id' => Vehicle::where('vehicle_number', '가상11가1111')->value('id'), 'salesman_id' => $this->ga->id,
            'settlement_type' => 'per_unit', 'per_unit_amount' => 100000, 'settlement_status' => 'pending', 'attributed_month' => now()->startOfMonth()->toDateString()]);
        $thisMonth = now()->format('Y-m');
        $prevMonth = now()->startOfMonth()->subMonth()->format('Y-m');
        // 「이번 정산」 = 지금 진행 중인 회차 — 지난달 귀속분이 아직 승인 전이면 지난달
        $current = $q->settlements($this->finance);
        $this->assertSame($prevMonth, $current['month']);
        $this->assertSame('월정산 제출 전', $current['cycle']['payout_batch']);
        $this->assertSame($thisMonth.'-10 무렵', $current['cycle']['pay_due']);
        $this->assertSame(0, $current['count_total']);
        // 지난달 월정산이 승인되면 → 「이번 정산」은 이번 달 귀속분, 「지난 정산」은 방금 끝난 지난달
        SettlementPayoutBatch::create(['month' => $prevMonth, 'kind' => SettlementPayoutBatch::KIND_MONTH, 'status' => SettlementPayoutBatch::STATUS_APPROVED,
            'submitter_id' => $admin->id, 'submitter_rank' => 2, 'current_level' => 3, 'total_payout' => 0, 'settlement_count' => 0]);
        $this->assertSame($prevMonth, $q->settlements($this->finance, null, 'previous')['month']);
        $this->assertSame('월정산 승인 완료(지급됨)', $q->settlements($this->finance, null, 'previous')['cycle']['payout_batch']);
        $settle = $q->settlements($this->finance);
        $this->assertSame($thisMonth, $settle['month']);
        $this->assertSame($thisMonth, $q->settlements($this->finance, $thisMonth, 'previous')['month']);   // 달을 직접 주면 그 달
        $this->assertSame(1, $settle['count_total']);
        $this->assertSame((int) $s->fresh()->actual_payout, $settle['payout_krw_total']);
        $this->assertSame(1, $settle['by_status'][0]['count']);
        $this->assertSame(0, $q->settlements($this->finance, now()->subMonths(3)->format('Y-m'))['count_total']);
        $this->assertStringNotContainsString('가상담당', json_encode($settle, JSON_UNESCAPED_UNICODE));   // 회차 합계 도구에는 사람이 없다
        // 👤 담당자별 정산 — 정산 처리 화면을 보는 사람에게만, 정산 실지급까지(급여 · 마진 없음)
        $byPerson = $q->settlementsBySalesman($this->finance, 2);
        $this->assertSame($thisMonth, $byPerson['latest_cycle']);
        $this->assertSame([['month' => $thisMonth, 'salesman' => '가상담당 가', 'type' => '프리랜서', 'settlement_count' => 1, 'payout_krw' => (int) $s->fresh()->actual_payout, 'paid_count' => 0, 'held_by_unpaid_count' => 0]], $byPerson['rows']);
        $this->assertSame(1, $byPerson['totals_by_month'][0]['people']);
        $this->assertSame([], $q->settlementsBySalesman($this->finance, 2, '없는사람')['rows']);
        $this->assertStringNotContainsString('margin', json_encode($byPerson));
        $this->assertStringContainsString('권한', $q->settlementsBySalesman($clearance)['error']);
        $this->assertStringContainsString('권한', $q->settlements($clearance)['error']);
        Setting::updateOrCreate(['key' => 'settlement_viewers'], ['value' => json_encode([$admin->id]), 'type' => 'string']);   // 지정에서 빠지면 재무도 못 본다
        $this->assertStringContainsString('권한', $q->settlements($this->finance->fresh())['error']);
        $this->assertArrayNotHasKey('error', $q->settlements($admin));
        $this->assertSame(['count' => 0, 'payout_krw' => 0], $q->settlements($admin)['payout_excluded_salesman']);

        // ── 3 선적 일정 — 수출통관 · 관리 이상, 관리는 담당 영업의 차만 ──
        $this->assertSame(2, $q->shipping($clearance)['ship_total']);
        $this->assertArrayHasKey('shipping_requests_open', $q->shipping($clearance));
        $mine = $q->shipping($this->manager);
        $this->assertSame(1, $mine['ship_total']);
        $this->assertArrayNotHasKey('shipping_requests_open', $mine);
        $this->assertSame(0, $q->shipping($teamless)['ship_total']);
        $this->assertStringContainsString('권한', $q->shipping($this->finance)['error']);

        // ── 4 · 5 재고 · 진행 단계 — ERP 전원, 담당 범위. 범위가 빈 사람은 0 ──
        $all = $q->progress($this->finance);
        $this->assertSame(2, $all['total']);   // 매입취소 차 제외
        $strip = Volt::actingAs($admin)->test('erp.dashboard')->instance()->pipelineCounts;
        $this->assertSame(array_sum($strip), $all['total']);
        $this->assertSame(1, $q->progress($this->manager)['total']);
        foreach ([$teamless, $unlinkedSales] as $u) {
            $this->assertSame(0, $q->progress($u)['total']);
            $this->assertSame(0, $q->stock($u)['in_stock']['count'] + $q->stock($u)['awaiting_purchase_payment']['count']);
        }
        $stock = $q->stock($this->finance);
        $this->assertSame(Vehicle::query()->inStock()->count(), $stock['in_stock']['count']);
        $this->assertSame(Vehicle::query()->awaitingPurchasePayment()->count(), $stock['awaiting_purchase_payment']['count']);
        $this->assertSame(2, $stock['awaiting_purchase_payment']['count']);
        $this->assertSame(1, $q->stock($this->manager)['awaiting_purchase_payment']['count']);
        ErpServer::actingAs($this->manager)->tool(StockStatusTool::class)->assertOk()->assertSee('E8E5F5')->assertSee('담당 영업 1명');

        // ── 실제 주소(읽기 전용 강제)로 8개 전부 — 쓰기를 시도하는 계산이 섞여 있으면 여기서 오류로 적힌다 ──
        $this->pilot($admin, $bizManager);
        Passport::actingAs($admin, [], 'api');
        $tools = ['settlement_status', 'settlement_by_salesman', 'sales_weekly', 'shipping_schedule', 'stock_status', 'progress_distribution', 'sales_by_buyer', 'purchase_monthly', 'sales_by_destination'];
        foreach ($tools as $tool) {
            $this->postJson('/mcp/erp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => ['question' => '통계 알려 줘']]])->assertOk();
            $row = DB::table('ai_connector_calls')->where('tool', $tool)->first();
            $this->assertSame('ok', $row->status, $tool.' — '.$row->result_summary);
            $this->assertNull($row->result_summary);   // 집계 숫자는 기록에 남기지 않는다
            $this->assertArrayHasKey($tool, CallLog::TOOL_LABELS);
        }
        // 개인 식별 · 금융 정보는 통계 도구에도 없다
        foreach (['SettlementStatus', 'SettlementBySalesman', 'SalesWeekly', 'ShippingSchedule', 'StockStatus', 'ProgressDistribution', 'SalesByBuyer', 'PurchaseMonthly', 'SalesByDestination'] as $cls) {
            ErpServer::actingAs($admin)->tool('App\\Mcp\\Tools\\'.$cls.'Tool')->assertOk()
                ->assertDontSee('9001011234567')->assertDontSee('01012345678')->assertDontSee('rrn')->assertDontSee('phone')->assertDontSee('margin')->assertDontSee('company_net');
        }
        // 업무관리자 — 주간 실적 도구는 없다(오류), 바이어별은 있다
        Passport::actingAs($bizManager, [], 'api');
        DB::table('ai_connector_calls')->delete();
        foreach (['sales_weekly' => 'error', 'sales_by_buyer' => 'ok'] as $tool => $expected) {
            $this->postJson('/mcp/erp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => []]]);
            $this->assertSame($expected, DB::table('ai_connector_calls')->where('tool', $tool)->value('status'), $tool);
        }
        ErpServer::actingAs($bizManager)->tool(MyAccountTool::class)->assertSee('바이어별')->assertDontSee('주간 실적');
        ErpServer::actingAs($unlinkedSales)->tool(MyAccountTool::class)->assertSee('재고 현황')->assertDontSee('바이어별')->assertDontSee('선적 일정');
    }

    /** 📮 알림톡 구성 안내 — 최고 · 시스템관리자만. 받는 사람은 저장된 설정 그대로(이름까지), 전화번호는 나가지 않는다. */
    public function test_alimtalk_guide_explains_basis_and_recipients_without_phone_numbers(): void
    {
        $admin = User::factory()->create(['permission' => 'admin', 'role' => '관리', 'name' => '가상대표', 'email_verified_at' => now()]);
        $bizManager = User::factory()->create(['permission' => 'manager', 'role' => '관리', 'email_verified_at' => now()]);
        $q = new AlimtalkQueries;
        Setting::updateOrCreate(['key' => 'alimtalk_roles_erp_weekly_summary_'.Setting::companyTemplateSet()], ['value' => 'admin,user:'.$admin->id.',01099998888', 'type' => 'string']);

        $all = $q->guide($admin);
        $names = array_column($all['alimtalks'], 'name');
        $this->assertContains('주간요약', $names);
        $this->assertNotContains('주간요약(링크)', $names);   // 후속본은 같은 알림 — 한 줄로
        $this->assertSame(count(AlimtalkTemplates::TEMPLATES) - count(AlimtalkTemplates::SUCCESSOR_OF), $all['count']);
        foreach (array_keys(AlimtalkTemplates::BASIS) as $code) {
            $this->assertArrayHasKey($code, AlimtalkTemplates::TEMPLATES, "BASIS 의 {$code} 가 알림 목록에 없다");
        }

        // 📖 같은 설명이 사내 가이드 카드(임원용 — Notion · 가이드 찾기)에도 있다. 한쪽만 고치면 서로 다른 답이 나오므로 문장 단위로 묶는다.
        $cards = collect(json_decode((string) file_get_contents(resource_path('ai-connector/guide-cards.json')), true))->flatMap(fn ($g) => $g['cards']);
        $card = $cards->firstWhere('title', '알림톡 숫자 기준 (판매일 · 완납)');
        $this->assertSame('executive', $card['audience']);
        $cardText = implode(' ', array_map(fn ($r) => $r[1], $card['rows']));
        foreach (AlimtalkTemplates::BASIS as $code => $items) {
            foreach ($items as $label => $text) {
                $this->assertStringContainsString($text, $cardText, "가이드 카드 「알림톡 숫자 기준」에 {$code} 「{$label}」 설명이 없거나 다릅니다 — BASIS 를 고쳤으면 카드(scripts/notion-cards/cards.json + 사본)도 고치세요.");
            }
        }

        $weekly = $q->guide($admin, '주간요약');
        $this->assertSame(1, $weekly['count']);
        $row = $weekly['alimtalks'][0];
        $this->assertStringContainsString('판매일', $row['basis']['판매건수']);
        $this->assertStringContainsString('완납', $row['basis']['판매건수']);
        $this->assertStringContainsString('금요일', $row['when']);
        $this->assertSame('최고관리자 · 가상대표 · 직접 적은 번호 1개', $row['recipients']);
        $this->assertStringNotContainsString('01099998888', json_encode($all, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('차량 범위', $q->guide($admin, '판매미입금')['alimtalks'][0]['recipients']);
        $this->assertArrayHasKey('interval', $q->guide($admin, '채권현황')['alimtalks'][0]);

        // 업무관리자 이하는 못 본다 — 도구 목록에도 없다
        foreach ([$bizManager, $this->manager, $this->finance] as $u) {
            $this->assertStringContainsString('권한', $q->guide($u)['error']);
            ErpServer::actingAs($u)->tool(AlimtalkGuideTool::class)->assertDontSee('주간요약');
        }
        ErpServer::actingAs($admin)->tool(AlimtalkGuideTool::class, ['name' => '월결산'])->assertOk()->assertSee('귀속월')->assertDontSee('01099998888');
        ErpServer::actingAs($admin)->tool(MyAccountTool::class)->assertSee('알림톡 구성 안내');

        // 실제 주소(읽기 전용 강제)
        $this->pilot($admin);
        Passport::actingAs($admin, [], 'api');
        $this->postJson('/mcp/erp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'alimtalk_guide', 'arguments' => ['question' => '주간현황 실적 기준이 뭐야?']]])->assertOk();
        $this->assertSame('ok', DB::table('ai_connector_calls')->where('tool', 'alimtalk_guide')->value('status'));
    }

    public function test_scope_function_matches_can_scope_vehicle(): void
    {
        $vGa = Vehicle::where('vehicle_number', '가상11가1111')->first();
        $vNa = Vehicle::where('vehicle_number', '가상22나2222')->first();
        $noErp = User::factory()->create(['permission' => 'user', 'role' => '전체']);
        $sales = User::find($this->ga->user_id);

        foreach ([$this->manager, $this->finance, $sales, $noErp, User::factory()->create(['permission' => 'manager', 'role' => '관리'])] as $u) {
            $sids = $u->aiScopeSalesmanIds();
            foreach ([$vGa, $vNa] as $v) {
                $inList = $sids === null || in_array($v->salesman_id, $sids, true);
                $expected = $u->canAccessErp() && $u->canScopeVehicle($v);
                $this->assertSame($expected, $inList, "user#{$u->id}({$u->permission}/{$u->role}) × {$v->vehicle_number}");
            }
        }
    }
}
