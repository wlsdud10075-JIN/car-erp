<?php

namespace Tests\Feature;

use App\Console\Commands\AlimtalkArrivedUnpaidWeekly;
use App\Models\AlimtalkLog;
use App\Models\Buyer;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\AlimtalkTemplates;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 「도착 후 미수 요약」 (jin 2026-10-26 C안) — 도착예정일 지남 & 미수, 바이어별 묶음, 매주 월 09:00, 관리·업무관리자.
 */
class AlimtalkArrivedUnpaidWeeklyTest extends TestCase
{
    use RefreshDatabase;

    private int $counter = 0;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('PRAGMA foreign_keys = OFF');
        Http::fake(['*bizmsg.kr*' => Http::response([['code' => 'success', 'data' => ['msgid' => 'MSG-T'], 'message' => 'K000']], 200)]);
        $set = Setting::companyTemplateSet();
        Setting::updateOrCreate(['key' => "alimtalk_enabled_{$set}"], ['value' => '1', 'type' => 'boolean']);
        Setting::updateOrCreate(['key' => "alimtalk_userid_{$set}"], ['value' => 'uid', 'type' => 'string']);
        Setting::updateOrCreate(['key' => "alimtalk_profile_{$set}"], ['value' => 'prof', 'type' => 'string']);
        Setting::updateOrCreate(['key' => "alimtalk_tmpl_erp_arrived_unpaid_weekly_{$set}"], ['value' => 'T_arr', 'type' => 'string']);
        User::factory()->create(['permission' => 'manager', 'role' => '관리', 'phone' => '010-2222-0000', 'email_verified_at' => now()]);
    }

    private function car(Buyer $buyer, array $extra = []): Vehicle
    {
        $v = Vehicle::create(array_merge([
            'vehicle_number' => 'ARR-'.++$this->counter, 'sales_channel' => 'export', 'currency' => 'KRW', 'exchange_rate' => 1,
            'dhl_request' => false, 'purchase_date' => '2026-01-01', 'purchase_price' => 100, 'buyer_id' => $buyer->id,
            'sale_date' => '2026-01-10', 'sale_price' => 1_000_000, 'shipping_date' => now()->subDays(40),
        ], $extra));
        $v->refreshCaches();

        return $v->refresh();
    }

    public function test_groups_arrived_unpaid_by_buyer_largest_first(): void
    {
        $mck = Buyer::create(['name' => 'MCK', 'is_active' => true]);
        $troy = Buyer::create(['name' => 'AUTO TROY', 'is_active' => true]);
        $this->car($mck, ['eta_date' => now()->subDays(20)->toDateString()]);
        $this->car($mck, ['eta_date' => now()->subDays(5)->toDateString(), 'sale_price' => 3_000_000]);
        $this->car($troy, ['eta_date' => now()->subDays(2)->toDateString(), 'sale_price' => 500_000]);
        $this->car($troy, ['eta_date' => now()->addDays(3)->toDateString(), 'sale_price' => 9_000_000]);   // 아직 운항중 → 제외
        $paid = $this->car($mck, ['eta_date' => now()->subDays(9)->toDateString()]);
        $paid->finalPayments()->create(['amount' => 1_000_000, 'payment_date' => '2026-02-01', 'confirmed_at' => now(), 'type' => 'balance']);
        $paid->refreshCaches();   // 완납 → 제외

        $this->artisan('alimtalk:arrived-unpaid-weekly')->assertSuccessful();

        $log = AlimtalkLog::where('template_code', 'erp_arrived_unpaid_weekly')->where('status', 'sent')->first();
        $this->assertNotNull($log);
        $m = $log->message;
        $this->assertStringContainsString("[사내 업무용] 도착 후 미수 요약\n\n채권 담당 임직원에게 매주 보내는 사내 알림입니다. 도착 후 미수 차량입니다.", $m, '등록 고정 문구 — 2차 반려 뒤 수신자·주기 명시판(jin 안 3)');
        $this->assertStringContainsString('★ MCK · ETA '.now()->subDays(20)->format('m/d')."\n  2대 · 400만 · 20일 지남\n  ARR-2, ARR-1\n", $m, '차량번호 줄 — 미수 큰 차부터');
        $this->assertStringContainsString('★ AUTO TROY · ETA '.now()->subDays(2)->format('m/d')."\n  1대 · 50만 · 2일 지남\n  ARR-3\n", $m);
        $this->assertLessThan(strpos($m, 'AUTO TROY'), strpos($m, 'MCK'), '합계 큰 바이어 먼저');
        $this->assertStringNotContainsString('900만', $m, '아직 운항중인 차는 안 들어간다');
    }

    public function test_skips_when_nothing_arrived_unpaid_and_caps_long_lists(): void
    {
        $this->artisan('alimtalk:arrived-unpaid-weekly')->assertSuccessful();
        $this->assertSame(0, AlimtalkLog::where('template_code', 'erp_arrived_unpaid_weekly')->count());

        $rows = collect();
        for ($i = 0; $i < 18; $i++) {
            $b = Buyer::create(['name' => 'B'.$i, 'is_active' => true]);
            $rows->push($this->car($b, ['eta_date' => now()->subDays(3)->toDateString(), 'sale_price' => 100_000 * ($i + 1)]));
        }
        $text = AlimtalkArrivedUnpaidWeekly::buildList(Vehicle::with('buyer')->get());
        $this->assertSame(AlimtalkArrivedUnpaidWeekly::MAX_BUYER_LINES, substr_count($text, '★ '));
        $this->assertStringEndsWith('외 3곳 3대 → 채권관리', $text);
    }

    public function test_vehicle_numbers_are_capped_per_buyer_and_the_list_stays_within_the_body_limit(): void
    {
        $many = Buyer::create(['name' => 'MANY CARS', 'is_active' => true]);
        foreach ([100_000, 900_000, 500_000, 300_000] as $i => $price) {
            $this->car($many, ['vehicle_number' => '12가345'.$i, 'eta_date' => now()->subDays(3)->toDateString(), 'sale_price' => $price]);
        }
        $text = AlimtalkArrivedUnpaidWeekly::buildList(Vehicle::with('buyer')->get());
        $this->assertStringContainsString("  4대 · 180만 · 3일 지남\n  12가3451, 12가3452 외 2대", $text, '미수 큰 2대 + 외 N대');

        for ($i = 0; $i < 15; $i++) {
            $b = Buyer::create(['name' => 'LONG BUYER NAME'.$i.' TRADING', 'is_active' => true]);
            foreach ([1, 2, 3] as $k) {
                $this->car($b, ['vehicle_number' => "1{$i}{$k}나4567", 'eta_date' => now()->subDays(130)->toDateString(), 'sale_price' => 120_000_000 + $i]);
            }
        }
        $text = AlimtalkArrivedUnpaidWeekly::buildList(Vehicle::with('buyer')->get());
        $body = AlimtalkTemplates::TEMPLATES['erp_arrived_unpaid_weekly']['body'];
        $this->assertLessThanOrEqual(1000, mb_strlen(str_replace('#{요약목록}', $text, $body)), '본문 1000자 — 넘으면 발송이 반려된다');
        $this->assertMatchesRegularExpression('/외 \d+곳 \d+대 → 채권관리$/u', $text, '못 실은 바이어는 「외 N곳」');
        $shown = substr_count($text, '★ ');
        preg_match('/외 (\d+)곳 (\d+)대/u', $text, $mm);
        $this->assertSame(16, $shown + (int) $mm[1], '빠진 바이어가 없다');
    }

    public function test_scheduled_weekly_on_monday_morning(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command, 'alimtalk:arrived-unpaid-weekly'));
        $this->assertCount(1, $events);
        // 🔀 2026-11-16 — 월 09:00 → 11:50(시간대 나누기, AlimtalkSchedule::ARRIVED_UNPAID_WEEKLY)
        $this->assertSame('50 11 * * 1', $events->first()->expression);
    }
}
