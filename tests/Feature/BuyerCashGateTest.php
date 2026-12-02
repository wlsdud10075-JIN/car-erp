<?php

namespace Tests\Feature;

use App\Models\Buyer;
use App\Models\BuyerCashAllocation;
use App\Models\BuyerCashReceipt;
use App\Models\FinalPayment;
use App\Models\ReceivableHistory;
use App\Models\Salesman;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\BuyerCashService;
use App\Services\PaymentConfirmationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * 바이어 현금 원장 3단계 — 문지기 + 배분. 기획 = docs/design/buyer-cash-ledger.md
 *
 * 🔑 **소진 시점 = 재무 확정 시점**(미수가 주는 시점과 같다). 생성 시점에 빼면 Draft 구간에서
 *    「현금은 줄었는데 미수는 그대로」가 되어 두 숫자를 대조할 수 없다.
 *    실측 근거 = `test_receivable_deposit_creates_a_draft_that_does_not_move_either_number`.
 *
 * 🚫 제외 경로는 **이유와 함께** 박제한다 — 다음 사람이 「구멍」으로 오해하고 막지 않게.
 */
class BuyerCashGateTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function finance(): User
    {
        return User::factory()->create([
            'permission' => 'user', 'role' => '재무', 'email_verified_at' => now(),
        ]);
    }

    private function sales(): User
    {
        return User::factory()->create([
            'permission' => 'user', 'role' => '영업', 'email_verified_at' => now(),
        ]);
    }

    private function buyer(): Buyer
    {
        $s = Salesman::create(['name' => 'S'.++$this->n, 'is_active' => true]);

        return Buyer::create(['name' => 'B'.$this->n, 'is_active' => true, 'salesman_id' => $s->id]);
    }

    private function vehicle(?Buyer $buyer, string $currency = 'EUR'): Vehicle
    {
        return Vehicle::create([
            'vehicle_number' => '11가'.str_pad((string) (1000 + ++$this->n), 4, '0', STR_PAD_LEFT),
            'sales_channel' => 'export',
            'currency' => $currency,
            'exchange_rate' => 1400,
            'dhl_request' => false,
            'salesman_id' => $buyer?->salesman_id ?? Salesman::create(['name' => 'X'.$this->n, 'is_active' => true])->id,
            'buyer_id' => $buyer?->id,
            'sale_price' => 50000,
            'sale_date' => now()->toDateString(),
        ]);
    }

    private function enable(): void
    {
        Setting::updateOrCreate(
            ['key' => 'buyer_cash_enabled_'.Setting::companyTemplateSet()],
            ['value' => '1', 'type' => 'boolean'],
        );
    }

    private function cash(Buyer $buyer, float $amount, string $currency = 'EUR', string $date = '2026-09-01'): BuyerCashReceipt
    {
        return BuyerCashReceipt::create([
            'buyer_id' => $buyer->id, 'currency' => $currency,
            'received_date' => $date, 'amount' => $amount,
        ]);
    }

    private function confirmedBalance(Vehicle $v, float $amount): FinalPayment
    {
        return FinalPayment::create([
            'vehicle_id' => $v->id, 'type' => 'balance', 'amount' => $amount,
            'payment_date' => '2026-09-04', 'confirmed_at' => now(),
        ]);
    }

    // ── 문지기 ───────────────────────────────────────────────────

    /** 토글이 꺼진 회사는 종전 그대로 — 현금이 없어도 막히지 않는다. */
    public function test_gate_is_inert_while_the_toggle_is_off(): void
    {
        $this->actingAs($this->finance());
        $vehicle = $this->vehicle($this->buyer());

        $fp = $this->confirmedBalance($vehicle, 4000);

        $this->assertNotNull($fp->id);
        $this->assertSame(0, BuyerCashAllocation::count(), '토글 OFF 인데 배분이 생겼다');
    }

    public function test_confirmed_balance_is_blocked_without_cash(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $vehicle = $this->vehicle($this->buyer());

        try {
            $this->confirmedBalance($vehicle, 4000);
            $this->fail('현금이 없는데 판매잔금이 들어갔다');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('현금', $e->getMessage());
        }

        $this->assertSame(0, FinalPayment::count(), '막혔는데 잔금 행이 남았다');
    }

    public function test_confirmed_balance_consumes_cash_and_leaves_a_row(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $receipt = $this->cash($buyer, 10000);

        $fp = $this->confirmedBalance($vehicle, 4000);

        $this->assertSame(6000.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
        $allocation = BuyerCashAllocation::sole();
        $this->assertSame($receipt->id, $allocation->receipt_id);
        $this->assertSame($fp->id, $allocation->final_payment_id);
        $this->assertSame($vehicle->id, $allocation->vehicle_id);
        $this->assertSame('4000.00', (string) $allocation->amount);
    }

    /** FIFO — 오래 받은 돈부터. 한 잔금이 두 입금에 걸치므로 배분이 2줄이 된다. */
    public function test_one_balance_spans_two_receipts_oldest_first(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $early = $this->cash($buyer, 3000, 'EUR', '2026-09-01');
        $late = $this->cash($buyer, 7000, 'EUR', '2026-09-02');

        $fp = $this->confirmedBalance($vehicle, 10000);

        $rows = BuyerCashAllocation::where('final_payment_id', $fp->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame([$early->id, $late->id], $rows->pluck('receipt_id')->all(), '오래된 입금부터 안 썼다');
        $this->assertSame(['3000.00', '7000.00'], $rows->pluck('amount')->map(fn ($a) => (string) $a)->all());
        $this->assertSame(0.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
    }

    /** 있는 것보다 조금이라도 더 쓰려 하면 막힌다 — 「그만큼만 쓴다」가 이 테스트다. */
    public function test_cannot_spend_more_than_received(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $this->cash($buyer, 1000);

        $this->expectException(\DomainException::class);
        $this->confirmedBalance($vehicle, 1000.01);
    }

    // ── Draft — 확정 시점에만 소진한다 ────────────────────────────

    /**
     * 영업이 넣은 Draft 는 막지 않고 현금도 안 준다.
     * ⚠️ 이게 「생성 시점 소진」과 갈리는 지점이다 — Draft 는 미수도 안 줄이므로,
     *    현금만 빼면 두 숫자가 어긋난 채 남는다.
     */
    public function test_draft_neither_blocks_nor_consumes(): void
    {
        $this->enable();
        $this->actingAs($this->sales());
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);

        $fp = FinalPayment::create([
            'vehicle_id' => $vehicle->id, 'type' => 'balance',
            'amount' => 9999, 'payment_date' => '2026-09-04',
        ]);

        $this->assertNotNull($fp->id, '현금이 없어도 Draft 는 저장돼야 한다');
        $this->assertSame(0, BuyerCashAllocation::count());
        $this->assertSame(0.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
    }

    /** 그 Draft 를 재무가 확정하는 순간 현금이 빠진다. */
    public function test_confirming_a_draft_consumes_cash(): void
    {
        $this->enable();
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $this->cash($buyer, 5000);

        $this->actingAs($this->sales());
        $fp = FinalPayment::create([
            'vehicle_id' => $vehicle->id, 'type' => 'balance',
            'amount' => 2000, 'payment_date' => '2026-09-04',
        ]);

        $finance = $this->finance();
        $this->actingAs($finance);
        app(PaymentConfirmationService::class)->confirmPayment($fp, $finance);

        $this->assertSame(3000.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
        $this->assertSame(1, BuyerCashAllocation::where('final_payment_id', $fp->id)->count());
    }

    /** 현금이 모자라면 확정에서 막히고, Draft 는 그대로 남는다(적은 사실은 안 지운다). */
    public function test_confirming_without_cash_is_blocked(): void
    {
        $this->enable();
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);

        $this->actingAs($this->sales());
        $fp = FinalPayment::create([
            'vehicle_id' => $vehicle->id, 'type' => 'balance',
            'amount' => 2000, 'payment_date' => '2026-09-04',
        ]);

        $finance = $this->finance();
        $this->actingAs($finance);

        $this->expectException(\DomainException::class);
        try {
            app(PaymentConfirmationService::class)->confirmPayment($fp, $finance);
        } finally {
            $this->assertNull($fp->fresh()->confirmed_at, '막혔는데 확정이 남았다');
        }
    }

    /**
     * 🔎 **실측 박제** — 채권관리 「입금」이 만드는 미러 잔금은 Draft 다.
     *    그래서 그 시점엔 미수도 현금도 안 움직인다. 이 사실이 「확정 시점 소진」의 근거다.
     */
    public function test_receivable_deposit_creates_a_draft_that_does_not_move_either_number(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $this->cash($buyer, 10000);
        $before = $vehicle->sale_unpaid_amount;

        $rh = ReceivableHistory::create([
            'vehicle_id' => $vehicle->id, 'collected_at' => '2026-09-04',
            'method' => 'deposit', 'amount' => 1000,
        ]);

        $mirror = FinalPayment::find($rh->fresh()->final_payment_id);
        $this->assertNotNull($mirror, '미러 잔금이 안 생겼다');
        $this->assertNull($mirror->confirmed_at, '미러 잔금이 Draft 가 아니다 — 소진 시점 전제가 깨진다');
        $this->assertSame($before, $vehicle->fresh()->sale_unpaid_amount, '미수가 움직였다');
        $this->assertSame(10000.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'), '현금이 움직였다');
    }

    /** 그 미러 잔금을 재무가 확정하면 미수와 현금이 **같은 순간에** 움직인다. */
    public function test_confirming_the_receivable_mirror_moves_both_numbers_once(): void
    {
        $this->enable();
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $this->cash($buyer, 10000);

        $finance = $this->finance();
        $this->actingAs($finance);
        $rh = ReceivableHistory::create([
            'vehicle_id' => $vehicle->id, 'collected_at' => '2026-09-04',
            'method' => 'deposit', 'amount' => 1000,
        ]);
        $before = $vehicle->fresh()->sale_unpaid_amount;

        app(PaymentConfirmationService::class)->confirmPayment(
            FinalPayment::find($rh->fresh()->final_payment_id), $finance
        );

        // 미수 1,000 감소 · 현금 1,000 감소 — 각각 **한 번씩**만.
        $this->assertSame($before - 1000, $vehicle->fresh()->sale_unpaid_amount);
        $this->assertSame(9000.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
        $this->assertSame(1, BuyerCashAllocation::count(), '배분이 두 번 잡혔다(이중계상)');
    }

    // ── 정정·회수 ────────────────────────────────────────────────

    /** 확정분의 금액이 늘면 배분도 따라 늘어야 한다(안 그러면 현금과 잔금이 어긋난다). */
    public function test_raising_a_confirmed_amount_reallocates(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $this->cash($buyer, 10000);
        $fp = $this->confirmedBalance($vehicle, 3000);

        $fp->update(['amount' => 8000]);

        $this->assertSame(2000.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
        $this->assertSame(
            8000.0,
            (float) BuyerCashAllocation::where('final_payment_id', $fp->id)->sum('amount'),
        );
    }

    /** 늘리려는데 현금이 모자라면 막힌다 — 금액도 안 바뀐다. */
    public function test_raising_beyond_cash_is_blocked(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $this->cash($buyer, 5000);
        $fp = $this->confirmedBalance($vehicle, 3000);

        try {
            $fp->update(['amount' => 9000]);
            $this->fail('현금보다 큰 금액으로 늘어났다');
        } catch (\DomainException) {
            // 기대한 차단
        }

        $this->assertSame(3000.0, (float) $fp->fresh()->amount, '막혔는데 금액이 바뀌었다');
        $this->assertSame(2000.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
    }

    /** 회수 = 그 잔금 행을 지우는 것. 배분이 cascade 로 사라지고 현금이 돌아온다(jin 확정 #8). */
    public function test_deleting_the_balance_returns_the_cash(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $this->cash($buyer, 10000);
        $fp = $this->confirmedBalance($vehicle, 4000);
        $this->assertSame(6000.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));

        $fp->delete();

        $this->assertSame(0, BuyerCashAllocation::count());
        $this->assertSame(10000.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
    }

    /**
     * 🚨 채권관리에서 **확정된** 입금의 금액을 고치면 `syncFinalPayment` 가
     *    `FinalPayment::where(...)->update()` 로 바꾼다 — **query-builder 라 모델 훅이 안 뜬다**.
     *    그대로 두면 금액만 바뀌고 현금은 그대로라 둘이 조용히 어긋난다(SKILLS §8 #66 의 그 자리).
     */
    public function test_editing_a_confirmed_receivable_amount_resyncs_the_cash(): void
    {
        $this->enable();
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $this->cash($buyer, 10000);

        $finance = $this->finance();
        $this->actingAs($finance);
        $rh = ReceivableHistory::create([
            'vehicle_id' => $vehicle->id, 'collected_at' => '2026-09-04',
            'method' => 'deposit', 'amount' => 1000,
        ]);
        app(PaymentConfirmationService::class)->confirmPayment(
            FinalPayment::find($rh->fresh()->final_payment_id), $finance
        );
        $this->assertSame(9000.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));

        $rh->fresh()->update(['amount' => 2500]);

        $this->assertSame(7500.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'),
            '금액만 바뀌고 현금이 안 따라왔다 — raw update 경로의 재배분이 빠졌다');
        $this->assertSame(
            2500.0,
            (float) BuyerCashAllocation::where('final_payment_id', $rh->fresh()->final_payment_id)->sum('amount'),
        );
    }

    /**
     * 🧭 금액이 안 바뀐 수정(환율 · 날짜 · 비고)은 현금을 다시 검사하지 않는다 (jin 2026-12-02 «수정인데 왜 현금이 부족하다고 뜨지?»).
     *    현금 기재 없이 확정된 입금 줄(원장을 켜기 전 것 · 적재분)은 환율만 고쳐도 「필요 5,000 / 남은 현금 0」으로 막혔다.
     */
    public function test_editing_without_changing_the_amount_does_not_recheck_the_cash(): void
    {
        $this->enable();
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);   // 현금 기재 없음 = 남은 현금 0
        $finance = $this->finance();
        $this->actingAs($finance);

        // 원장 밖에서 확정된 입금 줄(게이트를 잠깐 꺼서 만든다 — 켜기 전에 있던 줄과 같은 모양)
        FinalPayment::$skipCashGate = true;
        try {
            $fp = FinalPayment::create(['vehicle_id' => $vehicle->id, 'type' => 'balance', 'amount' => 5000, 'payment_date' => '2026-09-04', 'exchange_rate' => 1400, 'confirmed_at' => now(), 'confirmed_by_user_id' => $finance->id]);
        } finally {
            FinalPayment::$skipCashGate = false;
        }
        $rh = ReceivableHistory::where('final_payment_id', $fp->id)->sole();

        $rh->update(['exchange_rate' => 1450, 'note' => '환율 정정']);   // 금액은 그대로 — 막히지 않는다

        $this->assertEqualsWithDelta(1450.0, (float) $fp->fresh()->exchange_rate, 0.001);
        $this->assertSame(0, BuyerCashAllocation::where('final_payment_id', $fp->id)->count(), '현금 배분은 건드리지 않는다');
    }

    /** 그 경로로도 현금보다 많이는 못 쓴다. */
    public function test_editing_a_confirmed_receivable_beyond_cash_is_blocked(): void
    {
        $this->enable();
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $this->cash($buyer, 2000);

        $finance = $this->finance();
        $this->actingAs($finance);
        $rh = ReceivableHistory::create([
            'vehicle_id' => $vehicle->id, 'collected_at' => '2026-09-04',
            'method' => 'deposit', 'amount' => 1000,
        ]);
        app(PaymentConfirmationService::class)->confirmPayment(
            FinalPayment::find($rh->fresh()->final_payment_id), $finance
        );

        $this->expectException(\DomainException::class);
        $rh->fresh()->update(['amount' => 5000]);
    }

    // ── 잘못 기재한 입금 지우기 ──────────────────────────────────

    /**
     * jin 2026-09-05 — «850 usd 를 잘못 기재했을 수도 있으니 지워지면 최근 10,000usd 이 나와야 할것같아»
     *
     * 배분된 입금을 지우면 그 몫을 **남은 다른 입금에서 FIFO 로 다시 채운다.**
     * 안 그러면 판매잔금은 남았는데 현금은 안 빠진 상태가 된다.
     */
    public function test_deleting_a_used_receipt_redraws_from_the_others(): void
    {
        $this->enable();
        $finance = $this->finance();
        $this->actingAs($finance);
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);

        $wrong = $this->cash($buyer, 850, 'EUR', '2026-09-01');     // 잘못 기재한 것(FIFO 상 먼저)
        $real = $this->cash($buyer, 10000, 'EUR', '2026-09-02');
        $fp = $this->confirmedBalance($vehicle, 850);

        // 처음엔 잘못 기재한 쪽에서 나간다(오래된 순).
        $this->assertSame($wrong->id, BuyerCashAllocation::sole()->receipt_id);

        Volt::actingAs($finance)->test('erp.buyers.index')
            ->call('openEdit', $buyer->id)
            ->call('deleteCashReceipt', $wrong->id);

        $this->assertSame(0, BuyerCashReceipt::whereKey($wrong->id)->count(), '잘못 기재한 입금이 안 지워졌다');
        $allocation = BuyerCashAllocation::sole();
        $this->assertSame($real->id, $allocation->receipt_id, '남은 입금에서 다시 안 채웠다');
        $this->assertSame(850.0, (float) $allocation->amount);
        $this->assertSame(9150.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
        // 잔금 자체는 건드리지 않는다 — 돈이 들어온 사실은 그대로다.
        $this->assertSame(850.0, (float) $fp->fresh()->amount);
    }

    /** 덮을 현금이 없으면 통째로 롤백된다 — 입금도 배분도 그대로 남는다. */
    public function test_deleting_a_used_receipt_is_blocked_when_nothing_covers_it(): void
    {
        $this->enable();
        $finance = $this->finance();
        $this->actingAs($finance);
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $only = $this->cash($buyer, 850, 'EUR', '2026-09-01');
        $this->confirmedBalance($vehicle, 850);

        Volt::actingAs($finance)->test('erp.buyers.index')
            ->call('openEdit', $buyer->id)
            ->call('deleteCashReceipt', $only->id);

        $this->assertSame(1, BuyerCashReceipt::count(), '덮을 현금이 없는데 지워졌다');
        $this->assertSame(1, BuyerCashAllocation::count(), '배분이 사라져 잔금이 무담보가 됐다');
        $this->assertSame(0.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
    }

    // ── 막히기 전에 보인다 ───────────────────────────────────────

    /**
     * 판매 탭에 바이어 현금 잔액이 **저장 전에** 보여야 한다 — 막히고 나서 알려주는 것보다 낫다.
     * 🚫 조건 판정은 화면이 따로 하지 않는다(BuyerCashService::gated 단일 출처) — 갈리면
     *    「안내는 없는데 저장이 막히는」 형태가 된다.
     */
    public function test_sale_tab_shows_the_buyer_cash_before_saving(): void
    {
        $this->enable();
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $this->cash($buyer, 6000);

        $html = Volt::actingAs($this->finance())->test('erp.vehicles.index')
            ->call('openEdit', $vehicle->id)
            ->html();

        $this->assertStringContainsString('6,000.00 EUR', $html, '현금 잔액이 판매 탭에 안 보인다');
    }

    /**
     * 역방향 추적 (jin 2026-09-05) — 현금 탭은 「입금 → 어느 차」를 보여주지만
     * 차량 판매 탭에서는 **이 잔금이 어느 입금에서 나왔는지 볼 데가 없었다.**
     * 🚫 비고 칸을 자동으로 채우지 않는다 — 그건 실무자 본인 칸이다. 읽기 전용 줄로 붙인다.
     */
    public function test_sale_balance_row_shows_which_receipt_funded_it(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        BuyerCashReceipt::create([
            'buyer_id' => $buyer->id, 'currency' => 'EUR',
            'received_date' => '2026-09-01', 'amount' => 10000, 'note' => '바이어 현금 테스트 #1',
        ]);
        $this->confirmedBalance($vehicle, 4000);

        $html = Volt::actingAs($this->finance())->test('erp.vehicles.index')
            ->call('openEdit', $vehicle->id)
            ->html();

        $this->assertStringContainsString('현금에서 차감', $html, '역방향 표시가 없다');
        $this->assertStringContainsString('2026-09-01', $html, '어느 입금인지 안 보인다');
        $this->assertStringContainsString('바이어 현금 테스트 #1', $html, '입금 메모가 안 보인다');

        // 🚨 **가져간 몫(4,000)과 입금 전체(10,000)를 구분해서 보여야 한다.**
        //    안 그러면 「4,000 짜리 입금」으로 읽힌다 — jin 2026-09-05 실제로 그렇게 읽었고,
        //    그래서 「지운 입금이 아직 남아 있다」는 오해가 났다.
        $this->assertStringContainsString('4,000.00 ← 2026-09-01 입금 10,000.00 EUR', $html,
            '가져간 몫과 출처 입금 총액이 구분되지 않는다');

        // 잘려도 읽히도록 호버 전문(여러 입금이면 ' / ' 로 이어 붙인다).
        $this->assertStringContainsString(
            'title="4,000.00 ← 2026-09-01 입금 10,000.00 EUR (바이어 현금 테스트 #1)"', $html);
    }

    /** 현금과 무관한 잔금엔 그 줄이 안 붙는다 — 안 쓰는 회사 화면을 어지럽히지 않는다. */
    public function test_sale_balance_row_shows_nothing_without_an_allocation(): void
    {
        $this->actingAs($this->finance());
        $vehicle = $this->vehicle($this->buyer());
        $this->confirmedBalance($vehicle, 4000);

        $html = Volt::actingAs($this->finance())->test('erp.vehicles.index')
            ->call('openEdit', $vehicle->id)
            ->html();

        $this->assertStringNotContainsString('현금에서 차감', $html);
    }

    /** 토글이 꺼져 있으면 아무것도 안 그린다 — 안 쓰는 회사 화면을 어지럽히지 않는다. */
    public function test_sale_tab_shows_nothing_while_the_toggle_is_off(): void
    {
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $this->cash($buyer, 6000);

        $html = Volt::actingAs($this->finance())->test('erp.vehicles.index')
            ->call('openEdit', $vehicle->id)
            ->html();

        $this->assertStringNotContainsString('6,000.00 EUR', $html);
    }

    // ── 제외 경로 (이유와 함께 박제) ──────────────────────────────

    /** 🚨 KRW 차량은 안 막는다 — 국내 거래·원화 판매가 첫날부터 막히면 안 된다. */
    public function test_krw_vehicle_is_not_gated(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $vehicle = $this->vehicle($this->buyer(), 'KRW');

        $fp = $this->confirmedBalance($vehicle, 5_000_000);

        $this->assertNotNull($fp->id);
        $this->assertSame(0, BuyerCashAllocation::count());
    }

    /**
     * 🔀 2026-11-13 (jin) — 원화 입금을 넣은 바이어는 원화 잔금도 원장에서 빠진다.
     * heymanerp 실사례: 원화 입금 2건을 넣었는데 원화 잔금이 원장을 안 타서 입금만 남았다.
     */
    public function test_krw_vehicle_uses_the_ledger_once_the_buyer_has_a_krw_receipt(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $buyer = $this->buyer();
        $this->cash($buyer, 250_000_000, 'KRW');
        $this->cash($buyer, 236_426_000, 'KRW', '2026-09-02');
        $a = $this->vehicle($buyer, 'KRW');
        $b = $this->vehicle($buyer, 'KRW');

        $this->confirmedBalance($a, 183_330_000);
        $this->confirmedBalance($b, 297_675_000);

        $this->assertSame(481_005_000.0, (float) BuyerCashAllocation::sum('amount'));
        $this->assertSame(5_421_000.0, BuyerCashReceipt::balanceFor($buyer->id, 'KRW'));
    }

    /** 원화도 원장을 타기 시작하면 남은 현금 안에서만 들어간다. */
    public function test_krw_balance_beyond_the_krw_cash_is_blocked(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $buyer = $this->buyer();
        $this->cash($buyer, 1_000_000, 'KRW');

        $this->expectException(\DomainException::class);
        $this->confirmedBalance($this->vehicle($buyer, 'KRW'), 5_000_000);
    }

    /** 외화 입금만 있는 바이어의 원화 차량은 종전대로 원장 밖이다(통화별로 본다). */
    public function test_krw_vehicle_stays_out_when_the_buyer_only_has_foreign_cash(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $buyer = $this->buyer();
        $this->cash($buyer, 9_000, 'EUR');

        $this->assertNotNull($this->confirmedBalance($this->vehicle($buyer, 'KRW'), 5_000_000)->id);
        $this->assertSame(0, BuyerCashAllocation::count());
    }

    /** 바이어가 없으면 뺄 지갑도 없다 — 막지 않는다. */
    public function test_vehicle_without_buyer_is_not_gated(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $vehicle = $this->vehicle(null);

        $this->assertNotNull($this->confirmedBalance($vehicle, 1000)->id);
    }

    /** 계약금·중도금·선수금·수수료는 jin 명시 제외 — type 이 balance 가 아니다. */
    /**
     * 🚫 계약금·중도금·선수금1 은 여전히 제외 — **이유가 유형마다 다르다**(`GATED_TYPES` 표).
     *    계약금은 회사가 대신 낸 것이 실재해 「바이어 현금」으로 단정할 수 없고(SKILLS §8 #49),
     *    중도금·선수금1 은 jin 명시 범위 밖이다(원장 바이어 실사용 0 건).
     *
     * ⚠️ 2026-09-09 에 `fee` 가 이 목록에서 **빠졌다** — 수수료는 정의상 바이어가 보낸 돈의
     *    일부라 현금을 쓴다. 근거는 아래 수수료 테스트들에 있다.
     */
    public function test_deposit_and_interim_and_advance_are_not_gated(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $vehicle = $this->vehicle($this->buyer());

        foreach (['deposit_down', 'interim', 'advance_1'] as $type) {
            $fp = FinalPayment::create([
                'vehicle_id' => $vehicle->id, 'type' => $type, 'amount' => 1000,
                'payment_date' => '2026-09-04', 'confirmed_at' => now(),
            ]);
            $this->assertNotNull($fp->id, "{$type} 이 막혔다");
        }
        $this->assertSame(0, BuyerCashAllocation::count());
    }

    /** 콘솔 적재·시드(auth 없음)는 통과 — 기존 마감 가드와 같은 관례. */
    public function test_console_import_is_not_gated(): void
    {
        $this->enable();
        $vehicle = $this->vehicle($this->buyer());   // actingAs 없음

        $this->assertNotNull($this->confirmedBalance($vehicle, 1000)->id);
        $this->assertSame(0, BuyerCashAllocation::count());
    }

    /** 명시 우회 플래그 — 이미 받은 돈을 사후에 적는 복구 스크립트용. */
    public function test_skip_flag_bypasses_the_gate(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $vehicle = $this->vehicle($this->buyer());

        FinalPayment::$skipCashGate = true;
        try {
            $fp = $this->confirmedBalance($vehicle, 1000);
        } finally {
            FinalPayment::$skipCashGate = false;
        }

        $this->assertNotNull($fp->id);
        $this->assertSame(0, BuyerCashAllocation::count());
    }

    /** 통화가 다른 입금은 안 쓰인다 — EUR 차량이 USD 현금을 끌어다 쓰면 안 된다(확정 #3). */
    public function test_other_currency_cash_is_not_usable(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer, 'EUR');
        $this->cash($buyer, 10000, 'USD');

        $this->expectException(\DomainException::class);
        $this->confirmedBalance($vehicle, 1000);
    }

    /** 다른 바이어의 현금도 못 쓴다. */
    public function test_another_buyers_cash_is_not_usable(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $mine = $this->buyer();
        $other = $this->buyer();
        $vehicle = $this->vehicle($mine);
        $this->cash($other, 10000);

        $this->expectException(\DomainException::class);
        $this->confirmedBalance($vehicle, 1000);
    }

    // ── type 을 안 넘기는 실제 경로 (jin 2026-09-07 실사고) ──────────────────

    /**
     * 🚨 **운영 두 경로는 `type` 을 안 넘긴다** — 판매탭 잔금 N행(`vehicles/index` :5209)과
     *    채권관리 「입금」 미러(`ReceivableHistory::syncFinalPayment` :154).
     *    DB 기본값 `balance` 는 INSERT 때만 적용돼서 **`created` 훅이 보는 메모리 모델은 NULL** 이었고,
     *    `gated()` 의 `type !== 'balance'` 가 참이 되어 **문지기와 차감이 통째로 꺼져 있었다.**
     *    (heymanerp 실사고: AUTO SCOUT 9,130 EUR 입금 → 잔금 2건 확정 → 배분 0건·잔액 그대로.)
     *
     * 🧭 이 스위트의 다른 테스트는 전부 `type => balance` 를 **명시**해서 만들기 때문에
     *    원리상 못 잡았다. 그래서 이 테스트는 **type 을 일부러 안 넘긴다.**
     */
    public function test_new_final_payment_defaults_to_balance_in_memory_not_only_in_the_database(): void
    {
        $this->assertSame('balance', (new FinalPayment)->type,
            'type 을 안 넘기고 만든 잔금은 메모리에서도 balance 여야 한다 — 훅이 보는 값이 그것이다');
    }

    /** 판매탭 경로 — type 없이 만든 확정 잔금이 현금을 실제로 소진한다. */
    public function test_cash_is_consumed_when_the_sale_tab_creates_a_balance_without_an_explicit_type(): void
    {
        $this->actingAs($this->finance());
        $this->enable();
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $receipt = $this->cash($buyer, 9130);

        // 판매탭(:5209)과 같은 모양 — type 을 넘기지 않는다.
        $fp = $vehicle->finalPayments()->create([
            'amount' => 6850, 'exchange_rate' => 1543.32,
            'payment_date' => '2026-09-07',
            'confirmed_at' => now(), 'confirmed_by_user_id' => auth()->id(),
        ]);

        $this->assertSame(6850.0,
            (float) BuyerCashAllocation::where('final_payment_id', $fp->id)->sum('amount'),
            '배분 행이 생겨야 한다');
        $this->assertSame(2280.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
        $this->assertSame(2280.0, $receipt->fresh()->remaining_amount);
    }

    /** 같은 경로에서 현금이 모자라면 막혀야 한다 — 문지기도 같이 꺼져 있었다. */
    public function test_gate_blocks_the_sale_tab_path_when_cash_is_short(): void
    {
        $this->actingAs($this->finance());
        $this->enable();
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $this->cash($buyer, 1000);

        // ⚠️ 예외 「종류」만 보면 안 된다 — 고치기 전에도 이 테스트는 통과했다.
        //    차단이 뒤늦게 채권 미러 경로(DB 에서 다시 읽어 type 이 balance 인 모델)에서 났기 때문이다.
        //    그래서 **행이 안 남는지**까지 본다 — 제자리(creating)에서 막혀야 INSERT 자체가 없다.
        try {
            $vehicle->finalPayments()->create([
                'amount' => 6850, 'payment_date' => '2026-09-07', 'confirmed_at' => now(),
            ]);
            $this->fail('현금이 모자라면 막혀야 한다');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('현금이 부족합니다', $e->getMessage());
        }
        $this->assertSame(0, FinalPayment::where('vehicle_id', $vehicle->id)->count(),
            '막혔으면 잔금 행이 남아서는 안 된다');
        $this->assertSame(1000.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
    }

    /** 채권관리 「입금」 미러 경로 — 확정되면 역시 현금을 소진한다. */
    public function test_cash_is_consumed_through_the_receivable_deposit_mirror(): void
    {
        $this->actingAs($this->finance());
        $this->enable();
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $this->cash($buyer, 9130);

        $history = ReceivableHistory::create([
            'vehicle_id' => $vehicle->id, 'method' => 'deposit',
            'amount' => 2280, 'collected_at' => '2026-09-07',
            'note' => '판매 잔금 자동 미러링',
        ]);
        $fp = FinalPayment::find($history->fresh()->final_payment_id);
        $this->assertNotNull($fp, '미러 잔금이 만들어져야 한다');
        $this->assertSame('balance', $fp->type);

        // 미러는 Draft 로 태어난다(소진 시점 = 재무 확정) → 확정하면 그때 빠진다.
        $this->assertSame(9130.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
        app(PaymentConfirmationService::class)->confirmPayment($fp, auth()->user(), null, null);
        $this->assertSame(6850.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
    }

    // ── 💸 송금 수수료(셀러부담) = 바이어가 보낸 돈의 일부 (jin 2026-09-09) ─────────
    //
    // 🚨 **실사고**: 판매탭 수수료가 미수만 줄이고 현금을 안 써서, 원장이 남은 현금을 부풀려
    //    표시했다(heymanerp 실측 수수료 4건 24 EUR 중 원장 반영 18 → 원장 2,280 ↔ 실제 2,274).
    //    그 6 은 다음 잔금에 조용히 쓰여 바이어에게 그만큼 더 크레딧이 된다.

    /** 못을 박는다 — 유형을 늘리려면 이 테스트를 고쳐야 하므로 「휩쓸려 들어가는」 일이 없다. */
    public function test_gated_types_are_exactly_balance_and_wire_fee(): void
    {
        $this->assertSame(['balance', 'fee'], BuyerCashService::GATED_TYPES,
            '유형을 늘렸다면 GATED_TYPES 표의 이유와 판매탭 sync 의 「원장 밖」 판정을 함께 볼 것');
    }

    public function test_wire_fee_consumes_cash_and_leaves_a_row(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $receipt = $this->cash($buyer, 10000);

        $fp = FinalPayment::create([
            'vehicle_id' => $vehicle->id, 'type' => 'fee', 'amount' => 6,
            'payment_date' => '2026-09-08', 'confirmed_at' => now(),
        ]);

        // 🚨 예외 없음만 보면 안 된다 — **배분 행**이 생겨야 현금이 실제로 준 것이다(SKILLS §8 #80).
        $allocation = BuyerCashAllocation::sole();
        $this->assertSame($fp->id, $allocation->final_payment_id);
        $this->assertSame('6.00', (string) $allocation->amount);
        $this->assertSame(9994.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
        $this->assertSame(9994.0, $receipt->fresh()->remaining_amount);
    }

    /**
     * jin 이 실제로 한 것 — 10,000 받아 수수료 6 + 잔금 9,994 로 나눠 적으면 **원장이 0** 이 된다.
     * 고치기 전엔 6 이 영영 남았고, 그래서 원장 수수료에 6 을 한 번 더 적어야 했다.
     */
    public function test_wire_fee_plus_balances_empty_the_ledger(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $buyer = $this->buyer();
        $feeVehicle = $this->vehicle($buyer);
        $balanceVehicle = $this->vehicle($buyer);
        $this->cash($buyer, 10000);

        FinalPayment::create([
            'vehicle_id' => $feeVehicle->id, 'type' => 'fee', 'amount' => 6,
            'payment_date' => '2026-09-08', 'confirmed_at' => now(),
        ]);
        $this->confirmedBalance($balanceVehicle, 9994);

        $this->assertSame(0.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'),
            '수수료까지 합쳐 정확히 다 쓰면 남은 현금이 0 이어야 한다');
    }

    /** 잔금과 같은 규칙 — 입금을 안 잡았으면 수수료도 못 적는다(의도된 마찰). */
    public function test_wire_fee_is_blocked_without_cash(): void
    {
        $this->enable();
        $this->actingAs($this->finance());
        $vehicle = $this->vehicle($this->buyer());

        try {
            FinalPayment::create([
                'vehicle_id' => $vehicle->id, 'type' => 'fee', 'amount' => 6,
                'payment_date' => '2026-09-08', 'confirmed_at' => now(),
            ]);
            $this->fail('현금이 없는데 수수료가 들어갔다');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('현금', $e->getMessage());
        }
        $this->assertSame(0, FinalPayment::count(), '막혔으면 행이 남아서는 안 된다');
    }

    /**
     * 🔑 **운영 경로**(판매탭 4항목 sync)로 확인한다 — 모델에 직접 넣는 테스트만 있으면
     *    「화면에서는 안 되는」 상태를 못 잡는다(SKILLS §8 #80 이 정확히 그 사고였다).
     */
    public function test_sale_tab_wire_fee_consumes_cash_end_to_end(): void
    {
        $this->enable();
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $this->cash($buyer, 10000);

        Volt::actingAs($this->finance())->test('erp.vehicles.index')
            ->call('openEdit', $vehicle->id)
            ->set('fee_str', '6')
            ->call('save');

        $fp = FinalPayment::where('vehicle_id', $vehicle->id)->where('type', 'fee')->sole();
        $this->assertSame(6.0, (float) BuyerCashAllocation::where('final_payment_id', $fp->id)->sum('amount'),
            '판매탭으로 넣은 수수료가 현금을 안 썼다');
        $this->assertSame(9994.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
    }

    /** 판매탭에서 수수료를 비우면 현금이 돌아온다(행 삭제 → cascade). */
    public function test_clearing_the_sale_tab_wire_fee_returns_the_cash(): void
    {
        $this->enable();
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $this->cash($buyer, 10000);

        $component = Volt::actingAs($this->finance())->test('erp.vehicles.index')
            ->call('openEdit', $vehicle->id)
            ->set('fee_str', '6')
            ->call('save');
        $this->assertSame(9994.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));

        $component->call('openEdit', $vehicle->id)->set('fee_str', '')->call('save');

        $this->assertSame(10000.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
        $this->assertSame(0, BuyerCashAllocation::count());
    }

    /** 원장에 물려 있는 수수료를 고치면 배분이 따라온다. */
    public function test_a_tracked_wire_fee_reallocates_when_the_amount_changes(): void
    {
        $this->enable();
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        $this->cash($buyer, 10000);

        $component = Volt::actingAs($this->finance())->test('erp.vehicles.index')
            ->call('openEdit', $vehicle->id)
            ->set('fee_str', '6')
            ->call('save');

        $component->call('openEdit', $vehicle->id)->set('fee_str', '10')->call('save');

        $this->assertSame(9990.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'));
        $this->assertSame(10.0, (float) BuyerCashAllocation::sum('amount'));
    }

    // ── 「지금까지 해놓은 건 그대로」 (jin 2026-09-09) ────────────────────────────
    //
    // 🔑 판매탭 4항목 sync 는 **지우고 다시 만들기**라 정정도 항상 신규 행이 된다 →
    //    `assertAvailable` 의 «줄이는 정정은 통과» 예외가 발동하지 않는다. 그래서 「그 타입 행에
    //    배분이 있었나」로 갈라, 원장 밖에서 확정된 옛 수수료는 계속 원장 밖에 둔다.

    /** 도입 전에 확정된 수수료를 **감액**하는데 막히면 안 된다(09-07 잔금에서 겪은 그 형태). */
    public function test_reducing_a_wire_fee_that_lives_outside_the_ledger_is_not_blocked(): void
    {
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        // 토글 전에 확정된 행 — 배분이 없다
        FinalPayment::create([
            'vehicle_id' => $vehicle->id, 'type' => 'fee', 'amount' => 6,
            'payment_date' => '2026-09-08', 'confirmed_at' => now(),
        ]);
        $this->assertSame(0, BuyerCashAllocation::count());
        $this->enable();                        // 현금은 한 푼도 없다

        Volt::actingAs($this->finance())->test('erp.vehicles.index')
            ->call('openEdit', $vehicle->id)
            ->set('fee_str', '5')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(5.0,
            (float) FinalPayment::where('vehicle_id', $vehicle->id)->where('type', 'fee')->sum('amount'),
            '감액이 반영돼야 한다');
        $this->assertSame(0, BuyerCashAllocation::count(), '원장 밖 돈은 원장 밖에 둔다');
    }

    /** 옛 수수료를 올려도 원장 밖에 그대로 둔다 — 소급으로 현금을 끌어오지 않는다. */
    public function test_raising_a_wire_fee_that_lives_outside_the_ledger_does_not_touch_the_cash(): void
    {
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);
        FinalPayment::create([
            'vehicle_id' => $vehicle->id, 'type' => 'fee', 'amount' => 6,
            'payment_date' => '2026-09-08', 'confirmed_at' => now(),
        ]);
        $this->enable();
        $this->cash($buyer, 10000);

        Volt::actingAs($this->finance())->test('erp.vehicles.index')
            ->call('openEdit', $vehicle->id)
            ->set('fee_str', '12')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(10000.0, BuyerCashReceipt::balanceFor($buyer->id, 'EUR'),
            '옛 수수료 정정이 소급으로 현금을 끌어왔다');
        $this->assertSame(0, BuyerCashAllocation::count());
    }

    /** 반대로 **처음 넣는** 수수료는 원장 밖 예외를 타지 않는다 — 현금이 없으면 막힌다. */
    public function test_a_brand_new_sale_tab_wire_fee_is_still_gated(): void
    {
        $this->enable();
        $buyer = $this->buyer();
        $vehicle = $this->vehicle($buyer);   // 현금 0

        Volt::actingAs($this->finance())->test('erp.vehicles.index')
            ->call('openEdit', $vehicle->id)
            ->set('fee_str', '6')
            ->call('save');

        $this->assertSame(0, FinalPayment::where('vehicle_id', $vehicle->id)->where('type', 'fee')->count(),
            '현금이 없는데 새 수수료가 들어갔다');
    }
}
