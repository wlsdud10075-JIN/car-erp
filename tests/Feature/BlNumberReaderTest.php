<?php

namespace Tests\Feature;

use App\Models\Salesman;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\BlNumberReader;
use App\Services\BulkVehicleDocumentService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * 🚢 B/L PDF 에서 B/L 번호 읽기 (jin 2026-11-30 «B/L 번호만 들어가면 돼»).
 *
 * 지키는 것: ①ONE·CIG 는 문서에 적힌 번호 그대로, 머스크는 선사 코드(MAEU) + 9자리 숫자를 붙인다
 *            ②번호가 두 종류면 고르지 않는다 · B/L 이 아니면 아무것도 안 한다
 *            ③차량 창: 빈 칸만 채운다 — 이미 적힌 번호는 안 바꾸고 다르다고 알린다 · 이 차 차대번호가 없으면 안 넣는다
 *            ④일괄 업로드: B/L 에 차대번호가 있고 번호 칸이 빈 차에만 넣는다 · 파일을 붙일지는 종전 그대로(가르지 않는다).
 *
 * 실제 B/L 은 레포에 넣지 않는다 — 선사 PDF 에서 본 글자 모양(smalot 추출)을 가짜 번호로 흉내 낸다.
 */
class BlNumberReaderTest extends TestCase
{
    use RefreshDatabase;

    private const VIN_A = 'KMHD351UBCU073590';

    private const VIN_B = 'WDC0G0FB7JF329307';

    private const ONE = 'ONEYSELAB1234500';

    private const CIG = 'CIGSINDU2699C001';

    /** @return list<string> */
    private function maerskLines(string $digits = '123456789', string $vin = self::VIN_A): array
    {
        return [
            'NON-NEGOTIABLE WAYBILL', 'MAEU ', 'SCAC', 'B/L No.', 'Booking No.', $digits, 'Shipper',
            'GCXU1234567 ML-KR0000000 40 DRY 5 UNITS', 'VIN. '.$vin, 'Page : 2', 'B/L: '.$digits,
        ];
    }

    private function pdfBytes(array $lines): string
    {
        return Pdf::loadHTML('<html><body>'.implode('', array_map(fn ($l) => '<div>'.e($l).'</div>', $lines)).'</body></html>')->output();
    }

    private function onePdf(string $vin = self::VIN_A, string $number = self::ONE): string
    {
        return $this->pdfBytes([substr($number, 4).'  '.$number, 'BOOKING NO.  BILL OF LADING NO.', 'HYUNDAI AVANTE', $vin, 'VESSEL VOYAGE: TEST EXPRESS 0001E  B/L NO.: '.$number]);
    }

    public function test_reads_each_carriers_number(): void
    {
        $one = BlNumberReader::fromText("SELAB1234500\t".self::ONE."\nBOOKING NO.\tBILL OF LADING NO.\n".self::VIN_A."\nB/L NO.: ".self::ONE);
        $this->assertSame([self::ONE, 'ONE'], [$one['number'], $one['carrier']]);

        $cig = BlNumberReader::fromText(self::CIG."\nMV TEST V.2699\n1. KIA K5 2019 ".self::VIN_A."\n( 1 UNITS )");
        $this->assertSame([self::CIG, 'CIG'], [$cig['number'], $cig['carrier']]);

        $maersk = BlNumberReader::fromText(implode("\n", $this->maerskLines()));
        $this->assertSame(['MAEU123456789', 'MAERSK'], [$maersk['number'], $maersk['carrier']], '선사 코드와 숫자를 붙인다');

        // 2쪽 머리줄(B/L: …)이 없어도 Booking No. 다음 줄의 숫자를 쓴다
        $onePage = BlNumberReader::fromText("MAEU \nSCAC\nB/L No.\nBooking No.\n987654321\nShipper");
        $this->assertSame('MAEU987654321', $onePage['number']);
    }

    public function test_reads_carriers_added_from_the_second_sample_set(): void
    {
        $hapag = BlNumberReader::fromText("Carrier's Reference:SWB-No.:\tPage:\n  97599200  HLCUSEL260000001   2 / 3\nSWB-No. HLCUSEL260000001");
        $this->assertSame(['HLCUSEL260000001', 'HAPAG'], [$hapag['number'], $hapag['carrier']]);

        $eukor = BlNumberReader::fromText("Bill of Lading No.\nEUKOKRDE2100001\nEUKOR Car Carriers Inc. as Carrier");
        $this->assertSame(['EUKOKRDE2100001', 'EUKOR'], [$eukor['number'], $eukor['carrier']]);

        // CMA — 번호에 선사 코드가 없다. 문서에 「CMA CGM」이 있어야 번호로 본다. 컨테이너 번호(영문 4 + 숫자 7)는 번호가 아니다.
        $cma = BlNumberReader::fromText("SEL2000001\nWAYBILL NUMBER\nCMAU1234567 40HC\nas agents for the carrier CMA CGM S. A.");
        $this->assertSame(['SEL2000001', 'CMA'], [$cma['number'], $cma['carrier']]);
        $this->assertNull(BlNumberReader::fromText("SEL2000001\nWAYBILL NUMBER"), '선사 표시가 없으면 넣지 않는다');

        // HMM — 문서엔 `B/L No. HDMU` 와 번호가 따로 찍힌다. 붙여서 넣는다(jin 2026-11-30 «HDMUSELE 가 맞대»).
        $hmm = BlNumberReader::fromText("SEA WAYBILL\nBooking No.\tB/L No. HDMU\nSELE90000001\tSELE90000001\nHDMU\nSELE90000001\nTCLU1234567");
        $this->assertSame(['HDMUSELE90000001', 'HMM'], [$hmm['number'], $hmm['carrier']]);
        $this->assertSame('HDMUSELE90000001', BlNumberReader::fromText("B/L No. HDMUSELE90000001\nTCLU1234567")['number'], '붙어서 찍힌 문서도 같은 번호');
    }

    public function test_ambiguous_or_non_bl_text_fills_nothing(): void
    {
        $two = BlNumberReader::fromText(self::ONE."\nONEYSELAB9999900");
        $this->assertNull($two['number'], '번호가 두 종류면 고르지 않는다');
        $this->assertCount(2, $two['numbers']);

        $this->assertNull(BlNumberReader::fromText("Booking No.\n123456789\nNo carrier code here"), '선사 코드가 없으면 숫자만으로 번호를 만들지 않는다');
        $this->assertNull(BlNumberReader::fromText('사업자등록증 123-45-67890'));
        $this->assertNull(BlNumberReader::fromBytes('not a pdf'));
    }

    public function test_check_looks_for_the_vehicles_vin(): void
    {
        $read = BlNumberReader::fromText(self::CIG."\n1. KIA K5 2019 KMHD351U BCU073590");
        $this->assertSame('match', BlNumberReader::check($read, self::VIN_A)['status'], 'B/L 안에서 띄어 쓴 차대번호도 찾는다');
        $this->assertSame('other_vehicle', BlNumberReader::check($read, self::VIN_B)['status']);
        $this->assertSame('no_vin', BlNumberReader::check($read, '')['status']);
    }

    public function test_reads_a_real_pdf(): void
    {
        $this->assertSame('MAEU123456789', BlNumberReader::fromBytes($this->pdfBytes($this->maerskLines()))['number']);
        $this->assertSame(self::ONE, BlNumberReader::fromBytes($this->onePdf())['number']);
    }

    private function vehicle(array $attrs = []): Vehicle
    {
        $sm = Salesman::firstOrCreate(['name' => 'TESTMAN'], ['type' => 'employee', 'is_active' => true]);

        return Vehicle::create(array_merge([
            'vehicle_number' => '11가'.random_int(1000, 9999), 'sales_channel' => 'export', 'currency' => 'EUR', 'exchange_rate' => 1500,
            'dhl_request' => false, 'salesman_id' => $sm->id, 'purchase_price' => 5_000_000, 'purchase_date' => now()->toDateString(),
            'nice_reg_vin' => self::VIN_A, 'bl_loading_location' => '인천항',
        ], $attrs));
    }

    private function blLockOff(): void
    {
        Setting::updateOrCreate(['key' => 'lock_bl_issue_'.Setting::companyTemplateSet()], ['value' => '0', 'type' => 'boolean']);
        Setting::flushRiskParamMemo();
    }

    public function test_vehicle_panel_fills_an_empty_number_and_never_overwrites(): void
    {
        Storage::fake((string) config('filesystems.vehicle_docs_disk'));
        $this->actingAs(User::factory()->create(['permission' => 'admin', 'role' => '관리', 'email_verified_at' => now()]));

        $empty = $this->vehicle();
        $c = Volt::test('erp.vehicles.index')->call('openEdit', $empty->id)
            ->set('blDocFile', UploadedFile::fake()->createWithContent('bl.pdf', $this->onePdf()))
            ->assertSet('bl_number', self::ONE);
        $this->assertSame('filled', $c->get('blCheck')['note']);
        $c->assertSee('B/L 번호 '.self::ONE.' 를 넣었습니다.');

        $typed = $this->vehicle(['bl_number' => 'HAND-TYPED-1']);
        $c = Volt::test('erp.vehicles.index')->call('openEdit', $typed->id)
            ->set('blDocFile', UploadedFile::fake()->createWithContent('bl.pdf', $this->onePdf()))
            ->assertSet('bl_number', 'HAND-TYPED-1');
        $this->assertSame('different', $c->get('blCheck')['note'], '이미 적힌 번호는 안 바꾸고 다르다고 알린다');
        $c->assertSee('바꾸지 않았습니다');

        $other = $this->vehicle(['nice_reg_vin' => self::VIN_B]);
        $c = Volt::test('erp.vehicles.index')->call('openEdit', $other->id)
            ->set('blDocFile', UploadedFile::fake()->createWithContent('bl.pdf', $this->onePdf()))
            ->assertSet('bl_number', '');
        $this->assertSame('other_vehicle', $c->get('blCheck')['note']);
        $c->assertSee('다른 차의 B/L 일 수 있습니다');

        // B/L 이 아닌 PDF — 아무것도 안 한다
        $c = Volt::test('erp.vehicles.index')->call('openEdit', $empty->id)
            ->set('blDocFile', UploadedFile::fake()->createWithContent('etc.pdf', $this->pdfBytes(['Just a memo', 'no number'])))
            ->assertSet('bl_number', '');
        $this->assertSame([], $c->get('blCheck'));
    }

    public function test_bulk_upload_fills_only_vehicles_on_the_bl_with_an_empty_number(): void
    {
        Storage::fake((string) config('filesystems.vehicle_docs_disk'));
        $this->blLockOff();
        $user = User::factory()->create(['permission' => 'user', 'role' => '수출통관', 'email_verified_at' => now()]);
        $this->actingAs($user);
        $empty = $this->vehicle();
        $kept = $this->vehicle(['bl_number' => 'KEEP-1']);
        $other = $this->vehicle(['nice_reg_vin' => self::VIN_B]);

        $c = Volt::test('erp.vehicles.index')
            ->set('shipDocIds', [(string) $empty->id, (string) $kept->id, (string) $other->id])
            ->call('openBulkDoc')
            ->set('bulkDocType', 'bl')
            ->set('bulkDocFile', UploadedFile::fake()->createWithContent('bl.pdf', $this->pdfBytes($this->maerskLines())));
        $check = $c->get('bulkBlCheck');
        $this->assertSame('MAEU123456789', $check['number']);
        $this->assertSame(['fill' => 1, 'same' => 0, 'other_vehicle' => 1, 'different' => 1, 'no_vin' => 0], $check['counts']);
        $c->assertSee('B/L 번호 확인 (저장 전)');

        $c->set('bulkDocMixedAck', true)->call('applyBulkDoc')->assertSet('bulkDocOpen', false);
        $this->assertSame('MAEU123456789', $empty->fresh()->bl_number, '빈 칸은 채운다');
        $this->assertSame('KEEP-1', $kept->fresh()->bl_number, '있는 번호는 안 바꾼다');
        $this->assertTrue(blank($other->fresh()->bl_number), 'B/L 에 없는 차에는 번호를 안 넣는다');
        $this->assertNotNull($empty->fresh()->bl_document);
        $this->assertNotNull($other->fresh()->bl_document, '파일을 붙일지는 종전 그대로 — 번호만 가른다');
    }

    public function test_service_alone_fills_the_number_and_leaves_unreadable_files_alone(): void
    {
        Storage::fake((string) config('filesystems.vehicle_docs_disk'));
        $this->blLockOff();
        $user = User::factory()->create(['permission' => 'user', 'role' => '수출통관', 'email_verified_at' => now()]);
        $a = $this->vehicle();
        $b = $this->vehicle();

        app(BulkVehicleDocumentService::class)->applyShared([$a->id], 'bl',
            UploadedFile::fake()->createWithContent('bl.pdf', $this->pdfBytes([self::CIG, 'MV TEST V.2699', '1. KIA K5 2019 '.self::VIN_A])), $user, false, 'test');
        $this->assertSame(self::CIG, $a->fresh()->bl_number);

        $r = app(BulkVehicleDocumentService::class)->applyShared([$b->id], 'bl', UploadedFile::fake()->create('scan.jpg', 200, 'image/jpeg'), $user, false, 'test');
        $this->assertSame(1, $r['applied'], '읽지 못하는 파일도 종전처럼 올라간다');
        $this->assertTrue(blank($b->fresh()->bl_number));
    }
}
