<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\FinalPayment;
use App\Models\Salesman;
use App\Models\Settlement;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 2차 정산 일괄 마감 명령 `settlements:close-secondary` (jin 2026-12-03 «10월 것은 서버에 적용해 줘. 비용대기 → 최종마무리, 이월되게»).
 *
 * 지키는 것:
 *   - 기본은 미리보기 — `--apply` 없이는 아무것도 안 바뀐다.
 *   - 이월은 화면 마감과 **같은 값**(마감 실지급액 − 지급 때 박제값). 계산을 옮겨 적지 않았는지는 같은 서비스를 부르는 것으로 보장하고,
 *     여기서는 값이 그 식대로 나오는지 본다.
 *   - `--no-carryover` 는 닫기만 하고 이월을 만들지 않는다.
 *   - 귀속월 · 종류(비용 대기 / 2차 가능) 범위 밖은 건드리지 않는다. 환율이 없는 건은 건너뛰고 사유를 말한다.
 */
class CloseSecondarySettlementsCommandTest extends TestCase
{
    use RefreshDatabase;

    private Salesman $salesman;

    private Buyer $buyer;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->salesman = Salesman::create(['name' => 'CLOSE SM', 'type' => 'freelance', 'is_active' => true]);
        $this->buyer = Buyer::create(['name' => 'CLOSE BUYER', 'is_active' => true]);
        $this->actor = User::factory()->create(['permission' => 'super', 'email' => 'closer@example.com']);
    }

    /** 지급 완료 · 2차 대기 정산. $paidMore = 지급 때 「지금보다 더 준 금액」 → 마감하면 그만큼 마이너스 이월이 붙는다. */
    private function paidSettlement(string $plate, string $month, bool $ready = false, int $paidMore = 0): Settlement
    {
        $v = Vehicle::create([
            'vehicle_number' => $plate, 'sales_channel' => 'export', 'currency' => 'EUR', 'exchange_rate' => 1500, 'dhl_request' => false,
            'buyer_id' => $this->buyer->id, 'salesman_id' => $this->salesman->id,
            'sale_date' => '2026-10-02', 'sale_price' => 10000, 'purchase_price' => 10_000_000,
        ]);
        FinalPayment::create(['vehicle_id' => $v->id, 'amount' => 10000, 'type' => 'balance', 'payment_date' => '2026-10-02', 'exchange_rate' => 1500, 'confirmed_at' => now()]);
        $s = Settlement::create([
            'vehicle_id' => $v->id, 'salesman_id' => $this->salesman->id, 'settlement_type' => 'ratio', 'settlement_ratio' => 50,
            'settlement_status' => 'paid', 'confirmed_at' => now(), 'paid_at' => now(), 'secondary_status' => 'pending', 'attributed_month' => $month.'-01',
        ]);
        $s = $s->fresh();
        Settlement::whereKey($s->id)->update([
            'secondary_ready_at' => $ready ? now() : null,
            'confirmed_snapshot' => json_encode(['actual_payout' => (int) $s->actual_payout + $paidMore]),
        ]);

        return $s->fresh();
    }

    public function test_preview_changes_nothing_and_apply_needs_an_actor(): void
    {
        $s = $this->paidSettlement('CLS-1', '2026-10', paidMore: 30_000);

        $this->artisan('settlements:close-secondary', ['--month' => '2026-10', '--only' => 'waiting'])
            ->expectsOutputToContain('마감 예정 1건')->assertExitCode(0);
        $this->assertSame('pending', $s->fresh()->secondary_status);

        $this->artisan('settlements:close-secondary', ['--month' => '2026-10', '--apply' => true])->assertExitCode(1);
        $this->artisan('settlements:close-secondary', ['--apply' => true, '--by' => 'closer@example.com'])->assertExitCode(1);   // 달을 안 줌
        $this->assertSame('pending', $s->fresh()->secondary_status);
    }

    public function test_apply_closes_waiting_rows_of_that_month_with_carryover(): void
    {
        $oct = $this->paidSettlement('CLS-OCT', '2026-10', paidMore: 30_000);
        $octFlat = $this->paidSettlement('CLS-FLAT', '2026-10');
        $octReady = $this->paidSettlement('CLS-READY', '2026-10', ready: true, paidMore: 5_000);
        $nov = $this->paidSettlement('CLS-NOV', '2026-11', paidMore: 9_000);

        $this->artisan('settlements:close-secondary', ['--month' => '2026-10', '--only' => 'waiting', '--by' => 'closer@example.com', '--apply' => true])
            ->expectsOutputToContain('마감 2건')->assertExitCode(0);

        $this->assertSame('closed', $oct->fresh()->secondary_status);
        $this->assertSame(-30_000, (int) $oct->fresh()->carryover_out_krw, '이월 = 마감 실지급액 − 지급 때 박제값');
        $this->assertSame('closed', $octFlat->fresh()->secondary_status);
        $this->assertSame(0, (int) $octFlat->fresh()->carryover_out_krw);
        $this->assertSame('pending', $octReady->fresh()->secondary_status, '「2차 가능」은 --only=waiting 의 대상이 아니다');
        $this->assertSame('pending', $nov->fresh()->secondary_status, '다른 귀속월은 안 건드린다');
        $this->assertSame(-30_000, (int) $this->salesman->fresh()->unconsumed_carryover, '담당자의 미청산 이월로 잡힌다 — 다음 월정산이 가져간다');

        $log = AuditLog::where('action', 'secondary_bulk_closed')->first();
        $this->assertNotNull($log);
        $this->assertSame($this->actor->id, (int) $log->user_id);
    }

    public function test_no_carryover_closes_up_to_a_month_and_drops_the_difference(): void
    {
        $aug = $this->paidSettlement('CLS-AUG', '2026-08', paidMore: 40_000);
        $sep = $this->paidSettlement('CLS-SEP', '2026-09', ready: true, paidMore: -7_000);
        $oct = $this->paidSettlement('CLS-OCT2', '2026-10', paidMore: 1_000);

        $this->artisan('settlements:close-secondary', ['--until' => '2026-09', '--no-carryover' => true, '--by' => 'closer@example.com', '--apply' => true])
            ->expectsOutputToContain('마감 2건')->assertExitCode(0);

        foreach ([$aug, $sep] as $s) {
            $this->assertSame('closed', $s->fresh()->secondary_status);
            $this->assertSame(0, (int) $s->fresh()->carryover_out_krw, '이월 없이 — 차액을 버린다');
        }
        $this->assertSame('pending', $oct->fresh()->secondary_status);
        $this->assertSame(0, (int) $this->salesman->fresh()->unconsumed_carryover);
    }

    public function test_rows_without_a_rate_are_skipped_with_a_reason(): void
    {
        $ok = $this->paidSettlement('CLS-OK', '2026-10');
        $stuck = $this->paidSettlement('CLS-STUCK', '2026-10');
        Vehicle::whereKey($stuck->vehicle_id)->update(['exchange_rate' => 0]);

        $this->artisan('settlements:close-secondary', ['--month' => '2026-10', '--by' => 'closer@example.com', '--apply' => true])
            ->expectsOutputToContain('CLS-STUCK')->assertExitCode(0);

        $this->assertSame('closed', $ok->fresh()->secondary_status);
        $this->assertSame('pending', $stuck->fresh()->secondary_status);
    }
}
