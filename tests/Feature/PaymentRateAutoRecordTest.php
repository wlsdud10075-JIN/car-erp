<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\DailyExchangeRate;
use App\Models\FinalPayment;
use App\Models\ReceivableHistory;
use App\Models\Setting;
use App\Models\Settlement;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\PaymentConfirmationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * 💱 판매잔금 환율 자동 기록 + 환차손익(회사) (jin 2026-11-17).
 *   «12월 1일부터 환율 기입란이 없어진다 — 전날 마감한 금액으로 넣자 · 종류는 기능설정에서 바꿀 수 있게»
 *   «회사이익 화면에는 환차손익 결과값» — 환차를 정산에서 뺀 정산의 실현 환차가 회사 몫.
 *
 * 지키는 것: ① 설정 전엔 종전(칸 보임·사람 값 저장) ② 시작일부터 칸이 숨고 서버가 입금일 전날 마감을 적는다(출처 날짜·종류도)
 *   ③ 확정 잔금·시작 전에 사람이 적은 환율은 안 덮는다 ④ 채권관리 입금도 같은 규칙 ⑤ 환차 제외 정산의 환차는 회사이익에 더해진다
 */
class PaymentRateAutoRecordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 10:00:00');
        Cache::put('exchange_rates', ['USD' => 1400.0], 3600);   // 실시간 조회 네트워크 회피
        DailyExchangeRate::create(['currency' => 'USD', 'rate_date' => '2026-11-27', 'rate' => 1320.5, 'base_rate' => 1333.0, 'source' => 'naver']);   // 금
        DailyExchangeRate::create(['currency' => 'USD', 'rate_date' => '2026-12-01', 'rate' => 1324.4, 'base_rate' => 1337.5, 'source' => 'naver']);   // 화
    }

    private function settings(string $autoFrom, string $kind = 'receive', string $fxFrom = ''): void
    {
        $set = Setting::companyTemplateSet();
        foreach (['payment_rate_auto_from_' => $autoFrom, 'payment_rate_kind_' => $kind, 'settlement_fx_excluded_from_' => $fxFrom] as $k => $v) {
            Setting::updateOrCreate(['key' => $k.$set], ['value' => $v, 'type' => 'string']);
        }
        Setting::flushRiskParamMemo();
    }

    private function vehicle(): Vehicle
    {
        $b = Buyer::firstOrCreate(['name' => 'FX BUYER'], ['is_active' => true]);

        return Vehicle::create([
            'vehicle_number' => '55오5555', 'sales_channel' => 'export', 'currency' => 'USD', 'dhl_request' => false, 'buyer_id' => $b->id,
            'exchange_rate' => 1300, 'sale_date' => '2026-11-01', 'sale_price' => 5000, 'purchase_date' => '2026-11-01',
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['permission' => 'admin', 'email_verified_at' => now()]);
    }

    public function test_before_the_start_date_the_field_shows_and_people_type_the_rate(): void
    {
        $this->settings('2026-12-15');
        $this->actingAs($this->admin());
        $v = $this->vehicle();

        $c = Volt::test('erp.vehicles.index')->call('openEdit', $v->id)->call('addFinalPayment')
            ->set('finalPayments.0.amount', '1000')->set('finalPayments.0.exchange_rate', '1350');
        $this->assertStringNotContainsString('data-fp-rate-auto', $c->html());
        $c->call('save')->assertHasNoErrors();

        $fp = FinalPayment::where('vehicle_id', $v->id)->sole();
        $this->assertEqualsWithDelta(1350.0, (float) $fp->exchange_rate, 0.001);
        $this->assertNull($fp->rate_source_date);
    }

    public function test_from_the_start_date_the_server_records_the_previous_day_close(): void
    {
        $this->settings('2026-12-01');
        $this->actingAs($this->admin());
        $v = $this->vehicle();

        $c = Volt::test('erp.vehicles.index')->call('openEdit', $v->id)->call('addFinalPayment');
        $this->assertStringContainsString('data-fp-rate-auto', $c->html(), '칸이 숨는다');
        $c->set('finalPayments.0.amount', '1000')
            ->set('finalPayments.0.exchange_rate', '9999')   // 클라이언트가 값을 밀어 넣어도
            ->call('save')->assertHasNoErrors();

        $fp = FinalPayment::where('vehicle_id', $v->id)->sole();
        $this->assertEqualsWithDelta(1324.0, (float) $fp->exchange_rate, 0.001, '입금일(12-02) 전날 12-01 마감 1324.4 의 소수점을 버린 값 · 송금 받으실 때');
        $this->assertSame('2026-12-01', $fp->rate_source_date->toDateString());
        $this->assertSame('receive', $fp->rate_kind);
        $this->assertEqualsWithDelta(1_324_000.0, (float) $fp->amount_krw, 0.01);
    }

    public function test_kind_setting_switches_to_the_base_rate_and_monday_uses_friday(): void
    {
        $this->settings('2026-12-01', 'base');

        $this->assertSame(['exchange_rate' => 1333.0, 'rate_source_date' => '2026-11-27', 'rate_kind' => 'base'], FinalPayment::autoRateFields('USD', '2026-11-30'), '월요일 입금 = 금요일 마감 매매기준율');
    }

    // ✂️ 자동으로 적히는 환율은 소수점 아래를 버린다 (jin 2026-11-27) — 반올림 아님, 수집 원본은 그대로
    public function test_the_recorded_rate_drops_the_decimals_but_the_collected_rate_stays(): void
    {
        DailyExchangeRate::create(['currency' => 'EUR', 'rate_date' => '2026-12-03', 'rate' => 1459.90, 'base_rate' => 1474.64, 'source' => 'test']);
        $set = Setting::companyTemplateSet();

        Setting::updateOrCreate(['key' => "payment_rate_kind_{$set}"], ['value' => 'base', 'type' => 'string']);
        Setting::flushRiskParamMemo();
        $this->assertSame(['exchange_rate' => 1474.0, 'rate_source_date' => '2026-12-03', 'rate_kind' => 'base'], FinalPayment::autoRateFields('EUR', '2026-12-04'), '1474.64 → 1474 (반올림이면 1475)');

        Setting::updateOrCreate(['key' => "payment_rate_kind_{$set}"], ['value' => 'receive', 'type' => 'string']);
        Setting::flushRiskParamMemo();
        $this->assertSame(1459.0, FinalPayment::autoRateFields('EUR', '2026-12-04')['exchange_rate'], '종류와 무관하게 버린다 — 1459.90 → 1459');

        $row = DailyExchangeRate::where('currency', 'EUR')->whereDate('rate_date', '2026-12-03')->firstOrFail();
        $this->assertSame('1474.6400', (string) $row->base_rate, '수집해 둔 마감환율은 건드리지 않는다');
        $this->assertSame(1474.64, DailyExchangeRate::closingSummary('2026-12-03')['rows']['base']['EUR'], '대시보드·board 표시는 원래 값');
    }

    public function test_confirmed_rows_and_earlier_human_rates_are_not_overwritten(): void
    {
        $v = $this->vehicle();
        $old = FinalPayment::create(['vehicle_id' => $v->id, 'type' => 'balance', 'amount' => 1000, 'exchange_rate' => 1310, 'payment_date' => '2026-11-20', 'confirmed_at' => now()]);
        $this->settings('2026-12-01');
        $this->actingAs($this->admin());

        Volt::test('erp.vehicles.index')->call('openEdit', $v->id)->set('finalPayments.0.note', '메모만')->call('save');

        $this->assertEqualsWithDelta(1310.0, (float) $old->fresh()->exchange_rate, 0.001, '확정 잔금 환율은 그대로');
        $this->assertNull($old->fresh()->rate_source_date);
    }

    public function test_receivables_deposit_follows_the_same_rule(): void
    {
        $this->settings('2026-12-01');
        $user = $this->admin();
        $this->actingAs($user);
        $v = $this->vehicle();

        $h = ReceivableHistory::create(['vehicle_id' => $v->id, 'collected_at' => '2026-12-02', 'collector_id' => $user->id, 'method' => 'deposit', 'amount' => 500, 'exchange_rate' => 1399]);

        $fp = FinalPayment::find($h->fresh()->final_payment_id);
        $this->assertEqualsWithDelta(1324.0, (float) $fp->exchange_rate, 0.001, '사람이 적은 1399 대신 전날 마감');
        $this->assertSame('2026-12-01', $fp->rate_source_date->toDateString());
        $this->assertEqualsWithDelta(1324.0, (float) $h->fresh()->exchange_rate, 0.001, '회수 줄도 같은 값');
    }

    // ── 2026-12-02 점검에서 나온 5가지 ─────────────────────────────

    /** 💴 엔화 수집값은 100엔당 — 100엔당 값의 소수점을 버리고 100 으로 나눠 1엔당으로 적는다. */
    public function test_yen_is_recorded_per_one_yen(): void
    {
        DailyExchangeRate::create(['currency' => 'JPY', 'rate_date' => '2026-12-01', 'rate' => 823.21, 'base_rate' => 831.35, 'source' => 'test']);
        $this->settings('2026-12-01', 'base');

        $f = FinalPayment::autoRateFields('JPY', '2026-12-02');
        $this->assertEqualsWithDelta(8.31, $f['exchange_rate'], 0.00001, '831.35 → 831 → 8.31 (그냥 버리면 8, 안 나누면 831)');
        $this->assertSame('2026-12-01', $f['rate_source_date']);
        $this->assertSame(1337.0, FinalPayment::autoRateFields('USD', '2026-12-02')['exchange_rate'], '다른 통화는 종전대로 1단위당');
    }

    /** 🔇 입금일을 치는 도중의 미완성 값은 조회도 경고도 하지 않는다. */
    public function test_an_unfinished_date_is_ignored_without_a_warning(): void
    {
        $this->settings('2026-12-01');
        Log::spy();

        foreach (['2', '2026', '2026112', '2026-13-40'] as $typing) {
            $this->assertSame([], FinalPayment::autoRateFields('USD', $typing), $typing);
        }
        Log::shouldNotHaveReceived('warning');

        // 날짜는 맞는데 마감값이 없을 때만 경고가 남는다
        $this->assertSame([], FinalPayment::autoRateFields('USD', '2026-01-05'));
        Log::shouldHaveReceived('warning')->once();
    }

    /** 재무처리 「수정」 — 미확정 줄의 입금일을 바꾸면 환율도 그 날짜 전날 마감으로 다시 적힌다. 확정 줄은 그대로. */
    public function test_editing_the_date_in_finance_refreshes_the_rate_of_an_unconfirmed_row(): void
    {
        $this->settings('2026-12-01');
        $this->actingAs($this->admin());
        $v = $this->vehicle();
        $fp = FinalPayment::create(['vehicle_id' => $v->id, 'type' => 'balance', 'amount' => 1000, 'payment_date' => '2026-12-02',
            'exchange_rate' => 1324, 'rate_source_date' => '2026-12-01', 'rate_kind' => 'receive']);

        Volt::test('erp.transfers.index')->set('tabType', 'sale_payment')
            ->call('openEditPaymentModal', $fp->id)->set('editDate', '2026-11-30')->call('saveEditedPayment')->assertHasNoErrors();

        $fp->refresh();
        $this->assertSame('2026-11-30', $fp->payment_date->toDateString());
        $this->assertEqualsWithDelta(1320.0, (float) $fp->exchange_rate, 0.001, '월요일 입금 = 금요일(11-27) 마감 1320.5 → 1320');
        $this->assertSame('2026-11-27', $fp->rate_source_date->toDateString());
        $this->assertEqualsWithDelta(1_320_000.0, (float) $fp->amount_krw, 0.01);
    }

    /** 환율이 빈 미확정 줄은 확정하는 순간 채워진다 — 빈 채 확정되면 그 뒤엔 고칠 길이 없다. */
    public function test_confirming_a_row_with_no_rate_fills_it(): void
    {
        $this->settings('2026-12-01');
        $admin = $this->admin();
        $this->actingAs($admin);
        $v = $this->vehicle();
        $fp = FinalPayment::create(['vehicle_id' => $v->id, 'type' => 'balance', 'amount' => 1000, 'payment_date' => '2026-12-02']);
        $this->assertNull($fp->fresh()->exchange_rate);

        app(PaymentConfirmationService::class)->confirmPayment($fp, $admin);

        $fp->refresh();
        $this->assertNotNull($fp->confirmed_at);
        $this->assertEqualsWithDelta(1324.0, (float) $fp->exchange_rate, 0.001);
        $this->assertSame('2026-12-01', $fp->rate_source_date->toDateString());
        $this->assertEqualsWithDelta(1_324_000.0, (float) $fp->amount_krw, 0.01);
    }

    /** 채권관리에서 금액만 고쳐도 입금 줄의 원화 환산이 따라온다(환율은 그대로). */
    public function test_changing_only_the_amount_in_receivables_keeps_the_won_value_in_step(): void
    {
        $this->settings('2026-12-01');
        $user = $this->admin();
        $this->actingAs($user);
        $v = $this->vehicle();
        $h = ReceivableHistory::create(['vehicle_id' => $v->id, 'collected_at' => '2026-12-02', 'collector_id' => $user->id, 'method' => 'deposit', 'amount' => 500]);
        $fpId = $h->fresh()->final_payment_id;
        $this->assertEqualsWithDelta(662_000.0, (float) FinalPayment::find($fpId)->amount_krw, 0.01);

        $h = $h->fresh();
        $h->amount = 700;
        $h->save();

        $fp = FinalPayment::find($fpId);
        $this->assertEqualsWithDelta(700.0, (float) $fp->amount, 0.001);
        $this->assertEqualsWithDelta(1324.0, (float) $fp->exchange_rate, 0.001, '환율은 그대로');
        $this->assertEqualsWithDelta(926_800.0, (float) $fp->amount_krw, 0.01, '700 × 1324');
    }

    /** ✍️ 자동 기록 기간에도 채권관리 「수정」에서 이미 있는 「입금」 줄의 환율은 사람이 고칠 수 있다 (jin 2026-12-02). 확정 줄도. */
    public function test_receivables_edit_lets_a_person_change_the_rate_of_an_existing_deposit(): void
    {
        $this->settings('2026-12-01');
        $admin = $this->admin();
        $this->actingAs($admin);
        $v = $this->vehicle();
        // 판매 탭에서 넣은 것처럼 — 입금 줄이 먼저 생기고(자동 환율 · 즉시 확정) 회수 줄이 거울로 따라온다(회수 줄 환율은 빈칸)
        $fp = FinalPayment::create(['vehicle_id' => $v->id, 'type' => 'balance', 'amount' => 2000, 'payment_date' => '2026-12-02', 'confirmed_at' => now(), 'confirmed_by_user_id' => $admin->id]
            + FinalPayment::autoRateFields('USD', '2026-12-02'));
        $rh = ReceivableHistory::where('final_payment_id', $fp->id)->sole();
        $this->assertEqualsWithDelta(1324.0, (float) $fp->fresh()->exchange_rate, 0.001);

        $c = Volt::test('erp.receivables.index')->call('openPanel', $v->id)->call('editHistory', $rh->id);
        $c->assertSet('hExchangeRate', '1324');   // 입금 줄에 적힌 값이 칸에 뜬다
        $this->assertStringContainsString('data-rh-rate-manual', $c->html());

        // 비고만 고치면 환율 · 출처는 그대로
        $c->set('hCollectorId', (string) $admin->id)->set('hNote', '메모만')->call('saveHistory')->assertHasNoErrors();
        $this->assertSame('2026-12-01', $fp->fresh()->rate_source_date->toDateString());
        $this->assertEqualsWithDelta(1324.0, (float) $fp->fresh()->exchange_rate, 0.001);

        // 환율을 판매환율(1300)로 고친다 — 다른 칸은 안 바꾼다
        Volt::test('erp.receivables.index')->call('openPanel', $v->id)->call('editHistory', $rh->id)
            ->set('hCollectorId', (string) $admin->id)->set('hExchangeRate', '1300')->call('saveHistory')->assertHasNoErrors();

        $fp->refresh();
        $this->assertEqualsWithDelta(1300.0, (float) $fp->exchange_rate, 0.001);
        $this->assertNull($fp->rate_source_date, '출처가 비면 사람이 적은 값');
        $this->assertNull($fp->rate_kind);
        $this->assertEqualsWithDelta(2_600_000.0, (float) $fp->amount_krw, 0.01);
        $this->assertNotNull($fp->confirmed_at, '확정은 그대로');
        $this->assertEqualsWithDelta(1300.0, (float) $rh->fresh()->exchange_rate, 0.001);
        $this->assertNull(ReceivableHistory::$manualDepositRate, '그 저장 한 번만');

        // 새 줄은 종전대로 자동 — 고치는 칸이 없다
        $new = Volt::test('erp.receivables.index')->call('openPanel', $v->id);
        $this->assertStringNotContainsString('data-rh-rate-manual', $new->html());
    }

    public function test_company_profit_gets_the_fx_of_settlements_that_excluded_it(): void
    {
        DB::statement('PRAGMA foreign_keys = OFF');
        $this->settings('2026-12-01', 'receive', '2026-12');
        $v = $this->vehicle();
        FinalPayment::create(['vehicle_id' => $v->id, 'type' => 'balance', 'amount' => 5000, 'exchange_rate' => 1324.4, 'payment_date' => '2026-12-01', 'confirmed_at' => now()]);
        $mk = fn (string $month) => Settlement::create(['vehicle_id' => $v->id, 'settlement_type' => 'ratio', 'settlement_ratio' => 50,
            'settlement_status' => 'pending', 'attributed_month' => $month])->fresh();

        $dec = $mk('2026-12-01');
        $fx = (int) round(5000 * (1324.4 - 1300));   // 실현 환차 = 실입금 − 받은외화 × 판매환율 = 122,000
        $this->assertSame($fx, $dec->companyFxKrw());
        $this->assertSame($dec->total_margin - $dec->actual_payout - $dec->shipping_fee + $fx, $dec->company_net, '회사 몫에 더해진다');

        $nov = $mk('2026-11-01');
        $this->assertSame(0, $nov->companyFxKrw(), '환차 포함 정산은 총마진에 이미 들어 있어 0');
    }

    public function test_fx_settings_are_saved_by_super_admin_only_and_audited(): void
    {
        $this->actingAs(User::factory()->create(['permission' => 'super', 'email_verified_at' => now()]));

        Volt::test('admin.settings')->set('fxExcludedFrom', '2026-12')->set('paymentRateAutoFrom', '2026-12-01')->set('paymentRateKind', 'base')
            ->call('saveFxSettings')->assertHasNoErrors();
        Setting::flushRiskParamMemo();

        $this->assertSame('2026-12', Setting::settlementFxExcludedFrom());
        $this->assertSame('2026-12-01', Setting::paymentRateAutoFrom());
        $this->assertSame('base', Setting::paymentRateKind());
        $this->assertSame(1, AuditLog::where('action', 'fx_settings_changed')->count());
    }
}
