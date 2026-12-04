<?php

namespace Tests\Feature;

use App\Console\Commands\AssistantHealthCheck;
use App\Http\Middleware\VerifyErpPeerHmac;
use App\Models\AlimtalkLog;
use App\Models\Buyer;
use App\Models\Consignee;
use App\Models\DailyExchangeRate;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Ops\OpsAnomalyMemory;
use App\Services\Ops\OpsHub;
use App\Services\Ops\OpsRoutines;
use App\Services\Ops\OpsSignature;
use App\Services\Ops\OpsSummary;
use App\Support\AlimtalkSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * 🛰️ 관제센터 2단계 (jin 11-12) — jin 단독(시스템관리자 + OPS_OWNER_EMAILS) · 서명 읽기 · 이상 감지 · 다른 서버가 죽어도 버팀 · 돈 숫자 없음.
 */
class OpsControlCenterTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'ops-test-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ops.hmac_secret' => self::SECRET, 'services.ops.owner_emails' => ['jin@example.com']]);
        config(['services.ops.sites' => json_encode([
            ['key' => 'ssancar-erp', 'name' => 'ssancarerp', 'kind' => 'erp', 'self' => true, 'host' => 'heymancar.com'],
            ['key' => 'heyman-erp', 'name' => 'heymanerp', 'kind' => 'erp', 'url' => 'https://heysellcar.test', 'host' => 'heysellcar.com'],
            ['key' => 'ssancar-board', 'name' => 'ssancarboard', 'kind' => 'board', 'url' => 'https://board.test', 'host' => 'board.heymancar.com'],
            ['key' => 'gpu', 'name' => '회사 GPU PC', 'kind' => 'etc', 'probe' => 'assistant', 'notes' => ['Tailscale 100.110.133.112'], 'ssh' => 'ssh SSANCAR@100.110.133.112'],
            ['key' => 'ssancar-web', 'name' => 'ssancar.com', 'kind' => 'etc', 'url' => 'https://ssancar.test', 'path' => '/_ops/summary.php', 'host' => 'ssancar.com'],
        ])]);
        Cache::flush();
        Storage::fake('local');   // 이 PC 의 brain.json(세컨드 브레인)이 끼어들지 않게
    }

    private function signed(string $path = '/api/internal/ops/summary', ?string $secret = null): array
    {
        return OpsSignature::headers('GET', $path, [], '', $secret ?? self::SECRET);
    }

    /** v1(nonce 밖) 서명 — 11-12 전환 뒤 거부돼야 한다 */
    private function signedV1(string $path = '/api/internal/ops/summary'): array
    {
        $ts = now()->timestamp;

        return ['X-Timestamp' => (string) $ts, 'X-Nonce' => (string) Str::uuid(),
            'X-Board-Signature' => 'sha256='.hash_hmac('sha256', VerifyErpPeerHmac::canonical('GET', $path, [], $ts), self::SECRET)];
    }

    public function test_only_the_owner_super_account_opens_it(): void
    {
        Http::fake(['*' => Http::response([], 404)]);
        $jin = User::factory()->create(['permission' => 'super', 'email' => 'JIN@example.com', 'email_verified_at' => now()]);
        $otherSuper = User::factory()->create(['permission' => 'super', 'email' => 'other@example.com', 'email_verified_at' => now()]);
        $adminWithEmail = User::factory()->create(['permission' => 'admin', 'email' => 'jin2@example.com', 'email_verified_at' => now()]);
        config(['services.ops.owner_emails' => ['jin@example.com', 'jin2@example.com']]);

        $this->actingAs($jin)->get('/admin/control')->assertOk()->assertSee('CONTROL CENTER');
        $this->actingAs($otherSuper)->get('/admin/control')->assertNotFound();       // super 라도 목록 밖이면 없는 페이지
        $this->actingAs($adminWithEmail)->get('/admin/control')->assertForbidden();  // super 가 아니면 라우트 단계에서 막힘

        $this->assertStringContainsString('admin/control', $this->actingAs($jin)->get('/admin/settings')->getContent());
        $this->assertStringNotContainsString('admin/control', $this->actingAs($otherSuper)->get('/admin/settings')->getContent());

        config(['services.ops.owner_emails' => []]);
        $this->assertFalse($jin->fresh()->isOpsOwner(), '목록이 비면 아무도 못 연다');
    }

    public function test_summary_api_needs_the_signature(): void
    {
        $this->getJson('/api/internal/ops/summary')->assertStatus(401);
        $this->withHeaders($this->signed(secret: 'wrong') + ['Accept' => 'application/json'])->get('/api/internal/ops/summary')->assertStatus(401);

        $res = $this->withHeaders($this->signed() + ['Accept' => 'application/json'])->get('/api/internal/ops/summary')->assertOk();
        $this->assertSame(['generated_at', 'company', 'server', 'routines', 'health', 'links', 'anomalies', 'marks', 'telegram', 'external'], array_keys($res->json()));
        $this->withHeaders($this->signedV1() + ['Accept' => 'application/json'])->get('/api/internal/ops/summary')->assertStatus(401);   // v1(nonce 밖)은 11-12 전환 뒤 거부

        // v2 = nonce 가 서명 안(jin 11-12) — nonce 만 바꾼 재전송은 서명이 안 맞아 401
        $h = $this->signed();
        $h['X-Nonce'] = (string) Str::uuid();
        $this->withHeaders($h + ['Accept' => 'application/json'])->get('/api/internal/ops/summary')->assertStatus(401);

        config(['services.ops.hmac_secret' => '']);
        $this->withHeaders($this->signed() + ['Accept' => 'application/json'])->get('/api/internal/ops/summary')->assertStatus(401);   // 시크릿 비면 fail-closed
    }

    public function test_summary_carries_no_money_figures(): void
    {
        $json = json_encode(OpsSummary::collect(), JSON_UNESCAPED_UNICODE);
        foreach (['receivable', 'unpaid', 'sale_price', 'purchase_price', 'payout', 'margin'] as $word) {
            $this->assertStringNotContainsString($word, $json, "요약에 돈 칸({$word})이 실리면 안 된다");
        }
    }

    public function test_alimtalk_failure_count_drops_when_acknowledged(): void
    {
        $failed = AlimtalkLog::create(['template_code' => 'erp_daily_summary', 'phone' => '01000000000', 'status' => 'failed', 'error' => 'K108']);
        $this->assertSame(1, OpsSummary::links()['alimtalk_failed_today']);

        $failed->forceFill(['acknowledged_at' => now()])->save();
        $this->assertSame(0, OpsSummary::links()['alimtalk_failed_today'], '확인 처리한 실패는 관제센터 숫자에서 빠진다(jin 11-13)');
    }

    public function test_dangling_consignee_skips_excel_imported_vehicles_but_dangling_buyer_does_not(): void
    {
        $buyer = Buyer::create(['name' => 'B', 'is_active' => true]);
        $con = Consignee::create(['buyer_id' => $buyer->id, 'name' => '0.5', 'is_active' => true]);
        $deadBuyer = Buyer::create(['name' => 'AP Bilar ehf.', 'is_active' => true]);
        $base = ['sales_channel' => 'export', 'currency' => 'USD', 'purchase_price' => 1_000_000, 'buyer_id' => $buyer->id, 'consignee_id' => $con->id];
        Vehicle::create(['vehicle_number' => '적재차', 'imported_at' => now()] + $base);
        Vehicle::create(['vehicle_number' => '손입력차'] + $base);
        $liveCon = Consignee::create(['buyer_id' => $buyer->id, 'name' => 'B Trading', 'is_active' => true]);
        Vehicle::create(['vehicle_number' => '수출칸정상차', 'export_consignee_id' => $liveCon->id] + $base);   // 판매 쪽만 끊김 — 서류에 쓰는 칸이 살아 있어 손볼 게 없다(jin 11-13)
        Vehicle::create(['vehicle_number' => '적재차바이어끊김', 'imported_at' => now(), 'buyer_id' => $deadBuyer->id] + $base);
        $con->delete();
        $deadBuyer->delete();

        $hits = collect(OpsSummary::anomalies())->where('kind', '끊긴 참조')->values();
        $byText = $hits->mapWithKeys(fn ($h) => [Str::contains($h['text'], '컨사이니') ? 'con' : 'buyer' => $h['count']]);
        $this->assertSame(1, $byText['con'], '적재 차(imported_at)는 끊긴 컨사이니에서 뺀다 — 손입력 차 1대만');
        $this->assertSame(1, $byText['buyer'], '끊긴 바이어는 적재 차여도 센다(돈에 걸린다)');
        $this->assertStringContainsString('엑셀 적재 차 · 수출 컨사이니가 정상인 차 제외', $hits->first(fn ($h) => Str::contains($h['text'], '컨사이니'))['text'] ?? '');
        // 어느 차인지 같이 보인다(jin 11-13 «주의 뜬 차량이 뭔지 알 수 있게») — 대수만 말하면 찾으러 갈 수가 없다.
        $this->assertStringContainsString('— 손입력차', $hits->first(fn ($h) => Str::contains($h['text'], '컨사이니'))['text']);
        $this->assertStringNotContainsString('수출칸정상차', $hits->first(fn ($h) => Str::contains($h['text'], '컨사이니'))['text']);
        $this->assertStringNotContainsString('적재차,', $hits->first(fn ($h) => Str::contains($h['text'], '컨사이니'))['text']);
        $this->assertStringContainsString('— 적재차바이어끊김', $hits->first(fn ($h) => Str::contains($h['text'], '바이어'))['text']);
    }

    /** 차종 빈 칸은 등록 후 15일이 지나도 비어 있을 때만 — 갓 등록한 차(바이어 미정·원부조회 전)는 정상이다 (jin 11-13). */
    /** 아침 점검 ✗ = 이상 감지에도 (jin 2026-11-14) — 기능설정에서 끈 항목은 빠진다(karabaerp 알림톡 발송처럼 회사별로 검사만 뺄 때). */
    public function test_failed_morning_checks_become_an_anomaly_unless_turned_off(): void
    {
        app()->setLocale('ko');
        // 마감환율이 열흘째 안 들어오면 ✗ (기록이 아예 없으면 O 라서 오래된 기록을 심는다)
        DailyExchangeRate::create(['currency' => 'USD', 'rate_date' => now()->subDays(10)->toDateString(), 'rate' => 1400, 'source' => 'naver']);
        $hit = collect(OpsSummary::anomalies())->firstWhere('kind', '아침 점검');
        $this->assertNotNull($hit, '점검 ✗ 가 있는데 이상 감지에 안 올라왔다');
        $this->assertStringContainsString('마감환율', $hit['text']);

        Setting::updateOrCreate(['key' => 'health_check_exchange_enabled'], ['value' => '0', 'type' => 'boolean']);
        $hit = collect(OpsSummary::anomalies())->firstWhere('kind', '아침 점검');
        $this->assertStringNotContainsString('마감환율', (string) ($hit['text'] ?? ''), '끈 항목은 빠져야 한다');
    }

    public function test_empty_model_is_flagged_only_after_fifteen_days(): void
    {
        $base = ['sales_channel' => 'export', 'currency' => 'USD', 'purchase_price' => 1_000_000];
        $buyer = Buyer::create(['name' => 'B', 'is_active' => true]);
        $base['buyer_id'] = $buyer->id;
        Vehicle::create(['vehicle_number' => '어제등록'] + $base);
        $old = Vehicle::create(['vehicle_number' => '오래빈차'] + $base);
        $stock = Vehicle::create(['vehicle_number' => '재고미정차', 'buyer_id' => null, 'buyer_undecided' => true] + $base);   // 바이어 미정 재고 — 찾지 않는다(jin 11-13)
        $noBuyer = Vehicle::create(['vehicle_number' => '바이어없는차', 'buyer_id' => null] + $base);
        DB::table('vehicles')->whereIn('id', [$old->id, $stock->id, $noBuyer->id])->update(['created_at' => now()->subDays(16)]);
        $filled = Vehicle::create(['vehicle_number' => '오래채운차', 'model_type' => 'E220d'] + $base);
        DB::table('vehicles')->where('id', $filled->id)->update(['created_at' => now()->subDays(40)]);

        $hit = collect(OpsSummary::anomalies())->firstWhere('kind', '빈 칸');
        $this->assertSame(1, $hit['count']);
        $this->assertStringContainsString('15일 넘도록', $hit['text']);
        $this->assertStringContainsString('오래빈차', $hit['text']);
        $this->assertStringNotContainsString('어제등록', $hit['text']);
        $this->assertStringNotContainsString('재고미정차', $hit['text']);
        $this->assertStringNotContainsString('바이어없는차', $hit['text']);
    }

    public function test_mark_imported_finds_minute_bursts_and_stamps_them_only_with_apply(): void
    {
        $base = ['sales_channel' => 'export', 'currency' => 'USD', 'purchase_price' => 1_000_000, 'buyer_undecided' => true];
        foreach (range(1, 3) as $i) {   // 같은 분에 3대 = 적재 묶음
            $v = Vehicle::create(['vehicle_number' => "적재{$i}"] + $base);
            DB::table('vehicles')->where('id', $v->id)->update(['created_at' => '2026-08-28 13:48:3'.$i]);
        }
        $hand = Vehicle::create(['vehicle_number' => '손입력'] + $base);
        DB::table('vehicles')->where('id', $hand->id)->update(['created_at' => '2026-09-17 10:00:00']);

        $this->artisan('vehicles:mark-imported', ['--min' => 3])->expectsOutputToContain('dry-run — 3대')->assertExitCode(0);
        $this->assertSame(0, Vehicle::whereNotNull('imported_at')->count(), 'dry-run 은 안 찍는다');

        $this->artisan('vehicles:mark-imported', ['--min' => 3, '--apply' => true])->expectsOutputToContain('3대 imported_at 표식')->assertExitCode(0);
        $this->assertSame(3, Vehicle::whereNotNull('imported_at')->count());
        $this->assertNull($hand->fresh()->imported_at, '혼자 만들어진 차는 안 찍는다');
        $this->assertSame('2026-08-28 13:48:31', Vehicle::where('vehicle_number', '적재1')->value('imported_at')?->format('Y-m-d H:i:s'), 'imported_at = created_at');
    }

    public function test_the_63bu3056_shape_is_flagged_as_a_unit_error(): void
    {
        Vehicle::create(['vehicle_number' => '63부3056', 'sales_channel' => 'export', 'currency' => 'EUR', 'exchange_rate' => 1530,
            'sale_price' => 13_798_204, 'sale_date' => '2026-11-09', 'buyer_undecided' => true, 'purchase_price' => 13_800_000]);
        Vehicle::create(['vehicle_number' => '정상차', 'sales_channel' => 'export', 'currency' => 'EUR', 'exchange_rate' => 1493,
            'sale_price' => 9_080, 'sale_date' => '2026-11-09', 'buyer_undecided' => true, 'purchase_price' => 13_800_000]);

        $hit = collect(OpsSummary::anomalies())->firstWhere('kind', '판매가 단위 의심');
        $this->assertNotNull($hit);
        $this->assertSame(3, $hit['level']);
        $this->assertSame(1, $hit['count']);
        $this->assertStringContainsString('63부3056', $hit['text']);
    }

    /** 🆕 jin 2026-12-03 «추가된 표시가 없으니 보기 어렵다» — 어제 0시 뒤에 등록·수정된 차에만 「(새로)」, 5대를 넘으면 「외 N대」. */
    public function test_unit_error_line_marks_recent_cars_and_counts_the_rest(): void
    {
        $base = ['sales_channel' => 'export', 'currency' => 'EUR', 'exchange_rate' => 1426, 'sale_price' => 5_000_000,
            'sale_date' => '2026-11-09', 'buyer_undecided' => true, 'purchase_price' => 5_000_000];
        foreach (['옛차1', '옛차2', '옛차3', '옛차4', '옛차5'] as $i => $no) {
            $id = Vehicle::create(['vehicle_number' => $no] + $base)->id;
            DB::table('vehicles')->where('id', $id)->update(['updated_at' => now()->subDays(20 + $i)]);
        }
        Vehicle::create(['vehicle_number' => '01버3412'] + $base);

        $hit = collect(OpsSummary::anomalies())->firstWhere('kind', '판매가 단위 의심');
        $this->assertSame(6, $hit['count']);
        $this->assertStringContainsString('01버3412(새로)', $hit['text']);
        $this->assertStringNotContainsString('옛차1(새로)', $hit['text'], '오래 그대로인 차에는 안 붙는다');
        $this->assertStringContainsString('외 1대', $hit['text']);
    }

    /** 🔎 jin 2026-12-03 «어떤 차량인지 정보가 없네?» — 미수가 늘어난 급변에는 그 뒤 등록·수정된 큰 미수 차를 후보로 싣는다. */
    public function test_receivable_jump_names_the_recently_changed_big_cars(): void
    {
        DB::table('cash_snapshots')->insert([
            ['snapshot_date' => now()->subDay()->toDateString(), 'receivable_krw' => 1_100_000_000, 'created_at' => now(), 'updated_at' => now()],
            ['snapshot_date' => now()->toDateString(), 'receivable_krw' => 8_200_000_000, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $mk = fn (string $no, int $krw, $updated) => DB::table('vehicles')->where('id', Vehicle::create(['vehicle_number' => $no, 'sales_channel' => 'export'])->id)
            ->update(['sale_unpaid_amount_krw_cache' => $krw, 'updated_at' => $updated]);
        $mk('01버3412', 7_130_000_000, now());
        $mk('옛큰미수', 9_000_000_000, now()->subDays(30));   // 크지만 오래 그대로 — 급변의 원인이 아니다
        $mk('작은미수', 30_000_000, now());                    // 방금 바뀌었지만 1억 미만

        $text = collect(OpsSummary::anomalies())->firstWhere('kind', '미수 하루 급변')['text'];
        $this->assertStringContainsString('+71.0억', $text);
        $this->assertStringContainsString('01버3412 71.3억', $text);
        $this->assertStringNotContainsString('옛큰미수', $text);
        $this->assertStringNotContainsString('작은미수', $text);

        // 줄어든 급변(정정·입금)에는 후보를 붙이지 않는다
        DB::table('cash_snapshots')->where('snapshot_date', now()->toDateString())->update(['receivable_krw' => 100_000_000]);
        DB::table('cash_snapshots')->where('snapshot_date', now()->subDay()->toDateString())->update(['receivable_krw' => 8_200_000_000]);
        $this->assertStringNotContainsString('01버3412', collect(OpsSummary::anomalies())->firstWhere('kind', '미수 하루 급변')['text']);
    }

    /** 🔁 jin 2026-12-04 «튄 금액이 변경됐다고 표시해 줘야» — 늘었다가 돌아온 감소는 긴급이 아니라 「참고 · 정정됨」. 앞에서 안 늘었는데 줄면 종전대로 긴급. */
    public function test_a_drop_right_after_a_spike_is_reported_as_corrected_not_urgent(): void
    {
        $snap = fn (int $daysAgo, int $krw) => ['snapshot_date' => now()->subDays($daysAgo)->toDateString(), 'receivable_krw' => $krw, 'created_at' => now(), 'updated_at' => now()];
        DB::table('cash_snapshots')->insert([$snap(2, 5_560_000_000), $snap(1, 22_670_000_000), $snap(0, 5_220_000_000)]);

        $all = collect(OpsSummary::anomalies());
        $this->assertNull($all->firstWhere('kind', '미수 하루 급변'), '정정으로 돌아온 것은 긴급으로 다시 띄우지 않는다');
        $hit = $all->firstWhere('kind', '미수 급변 정정됨');
        $this->assertSame(1, $hit['level']);
        $this->assertStringContainsString('+171.1억 튀었던', $hit['text']);
        $this->assertStringContainsString('−174.5억 줄어 52.2억으로 돌아옴', $hit['text']);
        $this->assertStringContainsString('튀기 전 55.6억', $hit['text']);

        // 앞에서 늘지 않았는데 크게 줄었다 — 큰 미수가 지워졌을 수도 있다. 긴급 그대로.
        DB::table('cash_snapshots')->where('snapshot_date', now()->subDays(2)->toDateString())->update(['receivable_krw' => 22_000_000_000]);
        $all = collect(OpsSummary::anomalies());
        $this->assertNull($all->firstWhere('kind', '미수 급변 정정됨'));
        $this->assertSame(3, $all->firstWhere('kind', '미수 하루 급변')['level']);
    }

    /** 🧠 jin 2026-12-04 «매일 떠 있으니 헷갈리네 … 해결되거나 어떻게 변경됐다 보여야» — 며칠째인지 · 사라지면 하루 동안 「해결됨」 · 응답 없는 사이트는 해결로 안 친다. */
    public function test_anomaly_memory_counts_days_and_reports_resolved_ones(): void
    {
        $crawl = ['level' => 2, 'kind' => '크롤 실패', 'text' => '경매장 1곳의 최근 크롤이 실패로 끝났습니다', 'site' => 'ssancar.com', 'site_key' => 'ssancar-com', 'site_kind' => 'etc'];
        $jump = ['level' => 3, 'kind' => '미수 하루 급변', 'text' => '미수 +71억', 'site' => 'heymanerp', 'site_key' => 'heyman-erp', 'site_kind' => 'erp'];
        $ok = ['ssancar-com', 'heyman-erp'];

        $this->travelTo('2026-12-01 09:00:00');
        [$now, $resolved] = OpsAnomalyMemory::track([$crawl, $jump], $ok);
        $this->assertSame('2026-12-01', $now[0]['since']);
        $this->assertSame([], $resolved);

        // 사흘 뒤 — 수집 경고는 그대로(처음 본 날 유지), 미수 경고는 사라짐 → 해결됨
        $this->travelTo('2026-12-04 10:00:00');
        [$now, $resolved] = OpsAnomalyMemory::track([$crawl], $ok);
        $this->assertSame('2026-12-01', $now[0]['since']);
        $this->assertCount(1, $resolved);
        $this->assertSame('미수 하루 급변', $resolved[0]['kind']);
        $this->assertSame('2026-12-04 10:00:00', $resolved[0]['resolved_at']);

        // 사이트가 응답하지 않으면 그 사이트 경고는 「해결」이 아니다
        [, $resolved] = OpsAnomalyMemory::track([], ['heyman-erp']);
        $this->assertSame(['미수 하루 급변'], array_column($resolved, 'kind'));
        // 응답이 돌아왔고 경고가 없다 → 그때 해결
        [, $resolved] = OpsAnomalyMemory::track([], $ok);
        $this->assertEqualsCanonicalizing(['미수 하루 급변', '크롤 실패'], array_column($resolved, 'kind'));

        // 하루가 지나면 「해결됨」에서 내려간다 · 다시 생기면 그날부터 새로 센다
        $this->travelTo('2026-12-05 10:30:00');
        [$now, $resolved] = OpsAnomalyMemory::track([$crawl], $ok);
        $this->assertSame('2026-12-05', $now[0]['since']);
        $this->assertSame([], $resolved);
    }

    public function test_crawl_anomaly_names_the_auction_house_from_health_rows(): void
    {
        $health = [
            ['key' => 'crawl:glovis', 'ok' => true, 'detail' => '마지막 완료 2026-12-03 18:30:04 · 최근 작업 done 1231대'],
            ['key' => 'crawl:skrent', 'ok' => false, 'detail' => '마지막 완료 2026-11-24 08:00:21 · 최근 작업 error 0대'],
            ['key' => 'publish_cron', 'ok' => false, 'detail' => '다른 종류'],
        ];
        $a = OpsAnomalyMemory::withCrawlDetail(['level' => 2, 'kind' => '크롤 멈춤', 'text' => '경매장 1곳이 8일 넘게 완료된 크롤이 없습니다'], $health);
        $this->assertStringContainsString('SK렌터카 — 마지막 완료 2026-11-24 08:00:21', $a['text']);
        $this->assertStringNotContainsString('글로비스', $a['text']);
        $this->assertStringNotContainsString('다른 종류', $a['text']);

        // 상대가 이미 이름을 실은 문구에는 덧붙이지 않는다
        $named = ['level' => 1, 'kind' => '크롤 실패', 'text' => 'SK렌터카 — 12-01(화) 08:00 실패(로그인실패) · 복구함 · 다음 수집 12-07(월) 10:00에 확인'];
        $this->assertSame($named, OpsAnomalyMemory::withCrawlDetail($named, $health));

        $other = ['level' => 3, 'kind' => '미수 하루 급변', 'text' => '그대로'];
        $this->assertSame($other, OpsAnomalyMemory::withCrawlDetail($other, $health));
    }

    /** 📊 jin 2026-12-03 «알림톡 얼마나 보내는지 회사별 숫자를» — 7일 날짜별(없는 날 0) · 오늘 많이 나간 알림(후속본은 원래 이름으로 합침) · 보낸 것만 센다. */
    public function test_links_carry_alimtalk_volume_by_day_and_top_templates(): void
    {
        $log = fn (string $code, $at, string $status = 'sent') => DB::table('alimtalk_logs')->insert([
            'template_code' => $code, 'phone' => '01000000000', 'message' => 'm', 'status' => $status, 'created_at' => $at, 'updated_at' => $at]);
        foreach (range(1, 5) as $i) {
            $log('erp_board_request', now());
        }
        $log('erp_purchase_paid_v2', now());
        $log('erp_purchase_paid_v3', now());
        $log('erp_board_request', now(), 'skipped');   // 안 나간 것은 안 센다
        $log('erp_board_request', now()->subDays(2));
        $log('erp_board_request', now()->subDays(9));  // 7일 밖

        $links = OpsSummary::links();
        $this->assertCount(7, $links['alimtalk_days']);
        $this->assertSame(now()->toDateString(), $links['alimtalk_days'][6]['date']);
        $this->assertSame([0, 0, 0, 0, 1, 0, 7], array_column($links['alimtalk_days'], 'count'));
        $this->assertSame(7, $links['alimtalk_sent_today']);
        $this->assertSame(5, $links['alimtalk_top_today'][0]['count']);
        $this->assertSame(2, $links['alimtalk_top_today'][1]['count'], '입금완료 v2 · v3 은 한 이름으로 합친다');
        $this->assertCount(2, $links['alimtalk_top_today']);
    }

    /** ⑪ 알림톡 급증 — 오늘이 최근 평일 평균의 1.5배를 넘고 50건도 넘을 때만. 평소 수준이거나 적은 회사는 조용하다. */
    public function test_alimtalk_surge_is_flagged_only_when_today_is_well_above_recent_weekdays(): void
    {
        $fill = function (int $n, $at): void {
            DB::table('alimtalk_logs')->insert(array_map(fn () => ['template_code' => 'erp_board_request', 'phone' => '01000000000',
                'message' => 'm', 'status' => 'sent', 'created_at' => $at, 'updated_at' => $at], range(1, $n)));
        };
        $weekdays = collect(range(1, 14))->map(fn ($i) => now()->subDays($i))->filter->isWeekday()->take(4);
        $weekdays->each(fn ($d) => $fill(40, $d));
        $surge = fn () => collect(OpsSummary::anomalies())->firstWhere('kind', '알림톡 급증');

        $fill(45, now());
        $this->assertNull($surge(), '50건 미만이면 배수와 무관하게 조용하다');
        $fill(10, now());   // 오늘 55 — 평균 40 의 1.375배
        $this->assertNull($surge(), '1.5배를 안 넘으면 조용하다');
        $fill(30, now());   // 오늘 85 — 2.1배
        $hit = $surge();
        $this->assertSame(2, $hit['level']);
        $this->assertSame(85, $hit['count']);
        $this->assertStringContainsString('평균 40건의 2.1배', $hit['text']);
        $this->assertStringContainsString('board 요청접수 85', $hit['text']);
    }

    public function test_hub_survives_dead_and_unconnected_sites(): void
    {
        Http::fake([
            'heysellcar.test/*' => fn () => throw new ConnectionException('timed out'),
            'board.test/*' => Http::response(['message' => 'Not Found'], 404),
            'ssancar.test/_ops/summary.php' => Http::response(['server' => ['version' => '2026-11-12'], 'anomalies' => []]),
        ]);
        $by = collect(OpsHub::collect())->keyBy('site.key');
        $this->assertTrue($by['ssancar-web']['ok'], '경로가 다른 사이트(그누보드)는 path 로 읽는다');
        $this->assertSame('2026-11-12', $by['ssancar-web']['data']['server']['version']);

        $this->assertTrue($by['ssancar-erp']['ok']);
        $this->assertArrayHasKey('server', $by['ssancar-erp']['data']);
        $this->assertFalse($by['heyman-erp']['ok']);
        $this->assertStringContainsString('응답 없음', $by['heyman-erp']['error']);
        $this->assertSame('미연결(요약 API 없음)', $by['ssancar-board']['error']);
        $this->assertStringContainsString('감시 기록 없음', $by['gpu']['error']);   // probe=assistant 인데 캐시가 없다

        Cache::put(AssistantHealthCheck::CACHE_KEY, ['checked_at' => time() - 60, 'ollama_ok' => false, 'ollama_down_since' => time() - 3600, 'index_mtime' => time() - 7200, 'problems' => []], 1800);
        $gpu = collect(OpsHub::collect(true))->keyBy('site.key')['gpu'];
        $this->assertTrue($gpu['ok']);
        $this->assertSame('GPU PC 응답 없음', $gpu['data']['anomalies'][0]['kind']);
        $this->assertFalse($gpu['data']['health'][0]['ok']);
    }

    public function test_hub_signature_is_accepted_by_the_receiving_side(): void
    {
        $sent = null;
        Http::fake(function ($request) use (&$sent) {
            $sent = $request;

            return Http::response(OpsSummary::collect());
        });
        config(['services.ops.sites' => json_encode([['key' => 'heyman-erp', 'name' => 'heymanerp', 'kind' => 'erp', 'url' => 'https://heysellcar.test']])]);
        $this->assertTrue(OpsHub::collect()[0]['ok']);

        // 허브가 붙인 헤더를 그대로 받는 쪽 라우트에 넣으면 통과해야 한다(두 쪽이 같은 정규 문자열)
        $headers = collect(['X-Timestamp', 'X-Nonce', 'X-Board-Signature'])->mapWithKeys(fn ($h) => [$h => $sent->header($h)[0]])->all();
        $this->withHeaders($headers + ['Accept' => 'application/json'])->get('/api/internal/ops/summary')->assertOk();   // getJson 은 빈 본문 [] 을 실어 서명 대상이 달라진다 — 허브처럼 본문 없이
    }

    public function test_page_shows_sites_anomalies_and_version_mismatch(): void
    {
        $peer = OpsSummary::collect();
        $peer['server']['version'] = 'deadbeef';   // 3사 버전이 어긋남
        Http::fake(['heysellcar.test/*' => Http::response($peer), 'board.test/*' => Http::response([], 404), 'ssancar.test/*' => Http::response([], 500)]);
        $jin = User::factory()->create(['permission' => 'super', 'email' => 'jin@example.com', 'email_verified_at' => now()]);
        Cache::put(AssistantHealthCheck::CACHE_KEY, ['checked_at' => time() - 60, 'ollama_ok' => true, 'ollama_down_since' => null, 'index_mtime' => time() - 7200, 'problems' => []], 1800);

        $html = Volt::actingAs($jin)->test('admin.control')->html();
        foreach (['ssancarerp', 'heymanerp', 'ssancarboard', '회사 GPU PC', 'ssancar.com', 'heymancar.com 열기', 'ssh SSANCAR@100.110.133.112', 'Tailscale 100.110.133.112', '버전 어긋남', '미연결', 'HTTP 500', 'data-ops-notes="gpu"', 'Ollama 응답 정상'] as $txt) {
            $this->assertStringContainsString($txt, $html);
        }
        $etc = substr($html, strpos($html, 'data-ops-row="ETC"'));   // ETC 줄 = 머리칸 하나 + GPU PC·ssancar.com 카드
        $this->assertStringContainsString('data-ops-site="gpu"', $etc, 'GPU PC 는 ETC 줄');
        $this->assertStringContainsString('data-ops-site="ssancar-web"', $etc, 'ssancar.com 도 ETC 줄');
        $this->assertSame(3, substr_count($html, 'data-ops-row='), '줄 = ERP · BOARD · ETC');
        $gpu = substr($etc, strpos($etc, 'data-ops-site="gpu"'));
        $this->assertLessThan(strpos($gpu, 'data-ops-notes="gpu"'), strpos($gpu, '<details'), 'GPU PC 메모·점검도 접힘 안 — 카드 높이 통일(jin 11-12)');
        $this->assertStringContainsString('Ollama 응답 정상 · 확인', substr($gpu, 0, strpos($gpu, '<details')), '접힌 머리줄엔 Ollama 응답·확인 시각 한 줄');
        $this->assertSame(2, substr_count($html, 'data-ops-chip="gpu"'), '칩 = 보드 접힘 줄 + ETC 줄 접힘 자리, 두 군데(jin 11-12 「접어도 다 보이게」)');
        $this->assertStringContainsString('data-ops-sites-toggle', $html);
        $this->assertSame(3, substr_count($html, 'data-ops-fold='), 'ERP·BOARD·ETC 줄마다 접기 버튼');
        $this->assertStringContainsString('Ollama 정상', substr($html, strpos($html, 'data-ops-board-strip')), 'GPU 칩은 Ollama 판정');
        $this->assertStringNotContainsString('요약 API 없음 — 메모만</span>', substr($html, strpos($html, 'data-ops-anomalies')), 'GPU PC(메모만)는 이상 감지에 안 오른다');

        $c = Volt::actingAs($jin)->test('admin.control')->call('pickSite', 'heyman-erp');
        $this->assertSame('heyman-erp', $c->get('siteFilter'));

        // 🧠 며칠째 · 해결됨 (jin 12-04) — 어제 처음 본 「버전 어긋남」은 「2일째」, 기억에만 있고 지금 없는 경고는 「해결됨」으로 보인다.
        $mem = Cache::get(OpsAnomalyMemory::CACHE_KEY);
        $sig = collect(array_keys($mem))->first(fn ($k) => str_ends_with($k, '|버전 어긋남'));
        $mem[$sig]['first'] = now()->subDay()->toDateString();
        $mem['|루틴|지나간 경고'] = ['first' => now()->subDays(3)->toDateString(), 'last' => now()->subDay()->toDateString(), 'site' => '루틴', 'site_key' => '', 'site_kind' => 'etc', 'kind' => '지나간 경고', 'level' => 2, 'text' => '어제까지 있던 문구'];
        Cache::forever(OpsAnomalyMemory::CACHE_KEY, $mem);
        $html = Volt::actingAs($jin)->test('admin.control')->html();
        $this->assertStringContainsString('부터 2일째', $html);
        $this->assertStringContainsString('data-ops-resolved', $html);
        $this->assertStringContainsString('어제까지 있던 문구', $html);
    }

    public function test_every_scheduled_command_has_a_korean_routine_label(): void
    {
        $src = (string) file_get_contents(base_path('routes/console.php'));
        preg_match_all("/Schedule::command\('([a-z0-9:_\-]+)'/", $src, $m);
        $commands = $m[1];
        if (preg_match("/foreach \(\[([^\]]+)\] as \\\$daily\)/", $src, $f)) {   // alimtalk:{$daily} 묶음
            foreach (array_map(fn ($x) => trim($x, " '"), explode(',', $f[1])) as $d) {
                $commands[] = 'alimtalk:'.$d;
            }
        }
        foreach (array_keys(AlimtalkSchedule::DAILY) as $d) {   // 11-16 — 일일 알림은 시각표 상수로 등록된다
            $commands[] = 'alimtalk:'.$d;
        }
        $known = array_merge(OpsRoutines::HIDDEN, ...array_map(fn ($g) => $g['commands'], array_values(OpsRoutines::GROUPS)));
        $missing = array_values(array_diff(array_unique($commands), $known));
        $this->assertSame([], $missing, 'routes/console.php 의 커맨드가 OpsRoutines::GROUPS 에 없다(한글 이름 없이 영어로 뜬다)');
        $this->assertNotEmpty($commands);
    }

    public function test_routine_table_groups_commands_in_korean(): void
    {
        $peer = OpsSummary::collect();
        $peer['routines'] = [
            ['command' => 'db:backup', 'expression' => '0 3 * * *', 'status' => 'ok', 'started_at' => '2026-11-12T03:00:00+09:00', 'finished_at' => '2026-11-12T03:00:40+09:00', 'duration_ms' => 40000, 'error' => null, 'last_ok_at' => '2026-11-12T03:00:40+09:00'],
            ['command' => 'alimtalk:pickup', 'expression' => '0 9 * * 1-5', 'status' => 'failed', 'started_at' => '2026-11-12T09:00:00+09:00', 'finished_at' => '2026-11-12T09:00:03+09:00', 'duration_ms' => 3000, 'error' => 'BizM 401', 'last_ok_at' => null],
            ['command' => 'alimtalk:daily-summary', 'expression' => '0 9 * * 1-5', 'status' => 'ok', 'started_at' => '2026-11-12T09:00:00+09:00', 'finished_at' => '2026-11-12T09:00:05+09:00', 'duration_ms' => 5000, 'error' => null, 'last_ok_at' => '2026-11-12T09:00:05+09:00'],
            ['command' => 'new:thing', 'expression' => '0 1 * * *', 'status' => 'ok', 'started_at' => '2026-11-12T01:00:00+09:00', 'finished_at' => '2026-11-12T01:00:01+09:00', 'duration_ms' => 1000, 'error' => null, 'last_ok_at' => null],
        ];
        Http::fake(['heysellcar.test/*' => Http::response($peer), 'board.test/*' => Http::response(['server' => ['version' => 'b1'], 'anomalies' => []]), 'ssancar.test/*' => Http::response([], 404)]);
        $jin = User::factory()->create(['permission' => 'super', 'email' => 'jin@example.com', 'email_verified_at' => now()]);

        $html = Volt::actingAs($jin)->test('admin.control')->html();
        $t = substr($html, strpos($html, 'data-ops-routines'));
        $this->assertStringContainsString('DB 백업', $t);
        $this->assertStringContainsString('알림톡 정기 발송 9종(평일)', $t);
        $this->assertStringContainsString('성공 11/12 03:00', $t);
        $this->assertStringContainsString('실패 1/2 · 11/12 09:00', $t, '묶음 안 하나라도 실패면 실패');
        $this->assertStringContainsString('BizM 401', $t, '이유는 title 로');
        $this->assertStringContainsString('new:thing (이름 미등록)', $t, '묶음에 없는 새 커맨드도 숨기지 않는다');
        $this->assertStringContainsString('세컨드 브레인 목록 올리기', $t);
        $this->assertStringNotContainsString('inspire', $t);
    }

    /** 🧰 SKILLS 칸 — 세션별 네 묶음(ERP·board·ssancar.com·공통), 접기/펼치기(jin 11-17 «씬 점검 스킬이라던가 표시만 되게»). */
    public function test_skills_board_lists_skills_by_session_in_collapsible_groups(): void
    {
        Http::fake(['*' => Http::response([], 404)]);
        $jin = User::factory()->create(['permission' => 'super', 'email' => 'jin@example.com', 'email_verified_at' => now()]);
        config(['services.ops.owner_emails' => ['jin@example.com']]);

        $html = $this->actingAs($jin)->get('/admin/control')->assertOk()->getContent();

        foreach (['erp', 'board', 'ssancar', 'common'] as $g) {
            $this->assertMatchesRegularExpression('/<details[^>]*data-ops-skill-group="'.$g.'"/', $html, "{$g} 묶음이 접기 요소로");
        }
        foreach (['씬 점검', '메모리·문서 정리', '동기화·배포', '포털 화면 규약', '심층 인터뷰'] as $skill) {
            $this->assertStringContainsString($skill, $html);
        }
    }
}
