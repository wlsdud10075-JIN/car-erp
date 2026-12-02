<?php

namespace Tests\Feature;

use App\Models\AlimtalkLog;
use App\Models\Setting;
use App\Models\User;
use App\Support\AlimtalkSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * 🗓️ 알림톡 발송 주기 — 회사별 「매일 / 2주에 한 번」 (jin 2026-12-02 «대표에게 가는 채권관리 현황은 2주에 한 번으로»).
 *
 * 지키는 것: ① 설정 전엔 종전대로 매일(배포만으로는 아무것도 안 바뀐다) ② 2주 주기 = 첫 발송일과 그 뒤 14일마다만
 *   ③ 기준일이 없으면 매일로 본다(아무도 안 받는 상태를 만들지 않는다) ④ 후속본(v2)은 구 코드 설정을 같이 본다
 *   ⑤ 안내 화면 저장 — 2주 주기는 첫 발송일이 있어야 한다 ⑥ 보내는 날이 아니면 커맨드는 조용히 끝난다.
 */
class AlimtalkSendIntervalTest extends TestCase
{
    use RefreshDatabase;

    private function set(string $interval, string $anchor = ''): void
    {
        $set = Setting::companyTemplateSet();
        Setting::updateOrCreate(['key' => "alimtalk_interval_erp_receivable_status_{$set}"], ['value' => $interval, 'type' => 'string']);
        Setting::updateOrCreate(['key' => "alimtalk_interval_anchor_erp_receivable_status_{$set}"], ['value' => $anchor, 'type' => 'string']);
    }

    public function test_without_a_setting_it_is_sent_every_day(): void
    {
        $this->assertSame('daily', AlimtalkSchedule::interval('erp_receivable_status'));
        $this->assertTrue(AlimtalkSchedule::dueOn('erp_receivable_status', Carbon::parse('2026-12-03')));
        $this->assertNull(AlimtalkSchedule::nextDue('erp_receivable_status'));
        $this->assertTrue(AlimtalkSchedule::dueOn('erp_daily_summary'), '주기를 고를 수 없는 알림은 항상 참');
    }

    public function test_biweekly_is_due_on_the_first_date_and_every_14_days_after(): void
    {
        $this->set('biweekly', '2026-12-07');   // 월요일

        $due = fn (string $d) => AlimtalkSchedule::dueOn('erp_receivable_status', Carbon::parse($d.' 09:00'));
        $this->assertFalse($due('2026-12-04'), '첫 발송일 전');
        $this->assertTrue($due('2026-12-07'));
        $this->assertFalse($due('2026-12-08'));
        $this->assertFalse($due('2026-12-14'), '한 주 뒤 같은 요일은 아니다');
        $this->assertTrue($due('2026-12-21'));
        $this->assertTrue($due('2027-01-04'), '해가 바뀌어도 14일마다');

        $this->assertTrue(AlimtalkSchedule::dueOn('erp_receivable_status_v2', Carbon::parse('2026-12-21')), '후속본은 구 코드 설정을 같이 본다');
        $this->assertFalse(AlimtalkSchedule::dueOn('erp_receivable_status_v2', Carbon::parse('2026-12-22')));

        $this->assertSame('2026-12-21', AlimtalkSchedule::nextDue('erp_receivable_status', Carbon::parse('2026-12-08'))->format('Y-m-d'));
        $this->assertSame('2026-12-07', AlimtalkSchedule::nextDue('erp_receivable_status', Carbon::parse('2026-12-02'))->format('Y-m-d'));
        $this->assertSame('2026-12-21', AlimtalkSchedule::nextDue('erp_receivable_status', Carbon::parse('2026-12-21'))->format('Y-m-d'), '보내는 날 당일은 오늘');
    }

    public function test_biweekly_without_a_first_date_falls_back_to_daily(): void
    {
        $this->set('biweekly', '');
        $this->assertTrue(AlimtalkSchedule::dueOn('erp_receivable_status', Carbon::parse('2026-12-03')));

        $this->set('이상한값', '2026-12-07');
        $this->assertSame('daily', AlimtalkSchedule::interval('erp_receivable_status'));
    }

    public function test_the_command_stays_quiet_on_a_day_that_is_not_due(): void
    {
        Carbon::setTestNow('2026-12-08 09:00:00');
        $set = Setting::companyTemplateSet();
        // 알림톡을 보낼 수 있는 상태로 — 그래야 「주기 때문에 안 나갔다」를 본다
        foreach (["alimtalk_enabled_{$set}" => '1', "alimtalk_userid_{$set}" => 'u', "alimtalk_profile_{$set}" => 'p', "alimtalk_tmpl_erp_receivable_status_{$set}" => 'T1'] as $k => $v) {
            Setting::updateOrCreate(['key' => $k], ['value' => $v, 'type' => 'string']);
        }
        User::factory()->create(['permission' => 'admin', 'phone' => '01000000000', 'email_verified_at' => now()]);
        $this->set('biweekly', '2026-12-07');

        $this->artisan('alimtalk:receivable-status')->expectsOutputToContain('보내는 날이 아님')->assertSuccessful();
        $this->assertSame(0, AlimtalkLog::count(), '건너뜀 행도 남기지 않는다');
        Carbon::setTestNow();
    }

    public function test_the_catalog_saves_the_interval_with_the_recipients(): void
    {
        $super = User::factory()->create(['permission' => 'super', 'email_verified_at' => now()]);
        $set = Setting::companyTemplateSet();

        $c = Volt::actingAs($super)->test('admin.alimtalk-catalog.index');
        $this->assertStringContainsString('data-send-interval="erp_receivable_status"', $c->html());
        $this->assertStringNotContainsString('data-send-interval="erp_daily_summary"', $c->html(), '주기를 고를 수 있는 알림만');

        // 첫 발송일 없이 2주 주기는 저장되지 않는다
        $c->set('sendInterval.erp_receivable_status', 'biweekly')->call('saveRoles', 'erp_receivable_status')
            ->assertHasErrors('sendIntervalAnchor.erp_receivable_status');
        $this->assertSame('daily', AlimtalkSchedule::interval('erp_receivable_status'));

        $c->set('sendIntervalAnchor.erp_receivable_status', '2026-12-07')->call('saveRoles', 'erp_receivable_status')->assertHasNoErrors();
        $this->assertSame('biweekly', Setting::where('key', "alimtalk_interval_erp_receivable_status_{$set}")->value('value'));
        $this->assertSame('2026-12-07', AlimtalkSchedule::intervalAnchor('erp_receivable_status')->format('Y-m-d'));
        $c->assertSet('sendInterval.erp_receivable_status_v2', 'biweekly');   // 후속본 칸도 같이 맞춰진다

        // 매일로 되돌리면 기준일을 비운다
        $c->set('sendInterval.erp_receivable_status', 'daily')->call('saveRoles', 'erp_receivable_status')->assertHasNoErrors();
        $this->assertSame('daily', AlimtalkSchedule::interval('erp_receivable_status'));
        $this->assertNull(AlimtalkSchedule::intervalAnchor('erp_receivable_status'));
    }
}
