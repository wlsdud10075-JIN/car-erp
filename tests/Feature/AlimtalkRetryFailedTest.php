<?php

namespace Tests\Feature;

use App\Models\AlimtalkLog;
use App\Models\Setting;
use App\Services\BizmAlimtalkService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 🔁 알림톡 자동 재발송 (2026-12-01 jin «알림 실패하면 재발송은 하게»).
 *
 * 12-01 09:00~09:03 BizM 에 연결이 안 돼 ssancarerp 10건·heymanerp 5건이 실패했다. 정기 알림은 +10분 따라잡기로 갔지만
 * board 요청 접수 5건은 다시 갈 길이 없었다. → BizM 에 닿지 못한 실패만 보낸 내용을 보관했다가 5분마다 다시 보낸다.
 */
class AlimtalkRetryFailedTest extends TestCase
{
    use RefreshDatabase;

    private const CODE = 'erp_daily_summary';

    protected function setUp(): void
    {
        parent::setUp();
        $set = Setting::companyTemplateSet();
        Setting::updateOrCreate(['key' => "alimtalk_enabled_{$set}"], ['value' => '1', 'type' => 'boolean']);
        Setting::updateOrCreate(['key' => "alimtalk_userid_{$set}"], ['value' => 'heyman', 'type' => 'string']);
        Setting::updateOrCreate(['key' => "alimtalk_profile_{$set}"], ['value' => 'PROFILE_KEY', 'type' => 'string']);
        Setting::updateOrCreate(['key' => 'alimtalk_tmpl_'.self::CODE."_{$set}"], ['value' => 'TMPL', 'type' => 'string']);
    }

    private function bizmDown(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: SSL connection timeout'));
    }

    private function bizmUp(): void
    {
        Http::fake(['*' => Http::response([['code' => 'success', 'data' => ['msgid' => 'WEB1'], 'message' => 'K000']])]);
    }

    private function swapFake(callable $fake): void
    {
        // Http::fake 는 쌓인다 — 앞의 「연결 불가」를 걷어 내고 새로 건다.
        Http::swap(new Factory);
        $fake();
    }

    private function failOnce(array $context = []): AlimtalkLog
    {
        $this->bizmDown();
        $log = BizmAlimtalkService::active()->send(self::CODE, '010-1111-2222', ['날짜' => '2026-12-01'], $context);
        $this->assertSame('failed', $log->status);
        $this->assertSame('알림톡 서버(BizM) 연결 시간 초과', $log->errorLabel(), '영문 cURL 원문이 아니라 한글 사유');

        return $log;
    }

    public function test_connection_failure_is_resent_and_the_same_row_becomes_sent(): void
    {
        $log = $this->failOnce();
        $this->swapFake(fn () => $this->bizmUp());

        $this->artisan('alimtalk:retry-failed')->assertSuccessful();

        $log->refresh();
        $this->assertSame('sent', $log->status);
        $this->assertSame('WEB1', $log->msgid);
        $this->assertSame(1, AlimtalkLog::count(), '새 행을 만들지 않는다 — 실패 행이 발송으로 바뀐다');
        $this->assertNull($log->errorLabel(), '발송된 행에 빨간 사유가 남으면 안 된다');
        $this->assertSame('알림톡 서버(BizM) 연결 시간 초과 → '.now()->format('H:i').' 자동 재발송(1회째)', $log->retryNote(), '처음 사유 + 다시 나간 시각');
        $this->assertSame(0, AlimtalkLog::needsAttention()->count());

        // 보낸 내용은 처음 것과 같다(로그 본문으로 다시 만들지 않는다).
        Http::assertSent(fn ($r) => ($r->data()[0]['phn'] ?? null) === '01011112222' && str_contains($r->data()[0]['msg'] ?? '', '2026-12-01'));

        // 한 번 간 것은 다시 안 간다.
        $this->artisan('alimtalk:retry-failed')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_bizm_rejection_is_not_resent(): void
    {
        Http::fake(['*' => Http::response([['code' => 'fail', 'data' => ['msgid' => 'X'], 'message' => 'K108:NoMatchedTemplateButtonException']])]);
        $log = BizmAlimtalkService::active()->send(self::CODE, '010-1111-2222', ['날짜' => '2026-12-01']);
        $this->assertSame('failed', $log->status);

        $this->swapFake(fn () => $this->bizmUp());
        $this->artisan('alimtalk:retry-failed')->assertSuccessful();

        $this->assertSame('failed', $log->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_gives_up_after_max_attempts(): void
    {
        $log = $this->failOnce();

        for ($i = 0; $i < BizmAlimtalkService::RETRY_MAX + 2; $i++) {
            $this->artisan('alimtalk:retry-failed')->assertSuccessful();
        }
        $log->refresh();
        $this->assertSame('failed', $log->status);
        $this->assertSame('알림톡 서버(BizM) 연결 시간 초과 — 자동 재발송 '.BizmAlimtalkService::RETRY_MAX.'회 실패('.now()->format('H:i').')', $log->errorLabel());

        // 포기한 뒤엔 BizM 이 살아나도 보내지 않는다.
        $this->swapFake(fn () => $this->bizmUp());
        $this->artisan('alimtalk:retry-failed')->assertSuccessful();
        $this->assertSame('failed', $log->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_old_failure_is_left_alone(): void
    {
        $log = $this->failOnce();
        $this->swapFake(fn () => $this->bizmUp());

        $this->travel(BizmAlimtalkService::RETRY_WINDOW_MINUTES + 1)->minutes();
        $this->artisan('alimtalk:retry-failed')->assertSuccessful();

        $this->assertSame('failed', $log->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_daily_catchup_already_sent_means_no_second_message(): void
    {
        $log = $this->failOnce(['once_per_day' => true]);
        $this->swapFake(fn () => $this->bizmUp());

        // +10분 따라잡기가 먼저 보냈다.
        $again = BizmAlimtalkService::active()->send(self::CODE, '010-1111-2222', ['날짜' => '2026-12-01'], ['once_per_day' => true]);
        $this->assertSame('sent', $again->status);

        $this->artisan('alimtalk:retry-failed')->assertSuccessful();

        Http::assertSentCount(1);
        $log->refresh();
        $this->assertSame('failed', $log->status);
        $this->assertNotNull($log->acknowledged_at, '이미 간 알림의 실패 행은 주의 목록에서 빠진다');
    }

    public function test_person_resent_by_button_means_no_second_message(): void
    {
        $log = $this->failOnce();
        $this->swapFake(fn () => $this->bizmUp());

        // 화면에서 「실패」를 보고 사람이 다시 눌렀다(같은 본문).
        BizmAlimtalkService::active()->send(self::CODE, '010-1111-2222', ['날짜' => '2026-12-01']);
        $this->artisan('alimtalk:retry-failed')->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertNotNull($log->refresh()->acknowledged_at);
    }

    public function test_turned_off_alimtalk_is_not_resent(): void
    {
        $log = $this->failOnce();
        $this->swapFake(fn () => $this->bizmUp());
        Setting::where('key', 'alimtalk_enabled_'.Setting::companyTemplateSet())->update(['value' => '0']);

        $this->artisan('alimtalk:retry-failed')->assertSuccessful();

        $this->assertSame('failed', $log->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_retry_is_scheduled_every_five_minutes(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command ?? '', 'alimtalk:retry-failed'));
        $this->assertCount(1, $events);
        $this->assertSame('*/5 * * * *', $events->first()->expression);
    }
}
