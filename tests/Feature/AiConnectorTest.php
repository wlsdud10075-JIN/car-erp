<?php

namespace Tests\Feature;

use App\Exceptions\ViewerReadOnlyException;
use App\Http\Middleware\AiConnectorRequest;
use App\Mcp\Servers\ErpServer;
use App\Mcp\Tools\CapitalStatusTool;
use App\Mcp\Tools\GuideSearchTool;
use App\Mcp\Tools\MyAccountTool;
use App\Mcp\Tools\PayoutBatchesTool;
use App\Mcp\Tools\ReceivablesChangesTool;
use App\Mcp\Tools\ReceivablesSummaryTool;
use App\Mcp\Tools\UsersListTool;
use App\Mcp\Tools\VehicleLookupTool;
use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\CashSnapshot;
use App\Models\FinalPayment;
use App\Models\Salesman;
use App\Models\Setting;
use App\Models\SettlementPayoutBatch;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\AiConnector\FinanceQueries;
use App\Support\AiConnector;
use App\Support\ViewerGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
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
