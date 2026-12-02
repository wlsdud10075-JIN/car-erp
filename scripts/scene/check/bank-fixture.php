<?php

/**
 * 씬 점검 bank-documents — 점검용 은행 기록 준비·되돌리기 (로컬 전용 · dev 전용).
 * 제안 위치 = scripts/scene/check/bank-fixture.php
 *
 * 사용: php bank-fixture.php prep | restore | state
 *   prep    = 표식 기록을 지우고(앞 실행이 남긴 것) → 안 보낸 가짜 기록 2건을 만든다. 만들기 전 「안 보낸 건수」를 같이 돌려준다.
 *             A = JOHN SAMPLE · 00가1151 + 00가1152 (× 로 지울 건 — 감사로그가 차마다 한 줄인지 보려고 두 대)
 *             B = MARY SAMPLE · 00가1152 (남는 건 — 서류 탭 「은행」 영역 확인)
 *   restore = 표식 기록만 지운다(차 연결 · 행 · 파일). 몇 번 돌려도 같다.
 *   state   = 표식 **밖** 기록의 지문(이름 없이) — 점검 전후가 같은지 비교용.
 *
 * 🔐 로컬 DB 에는 실제 이름이 든 은행 기록이 있다 — 이 파일은 **표식이 둘 다 맞는 행만** 건드린다:
 *      remitter_name ∈ NAMES  AND  remittance_path 가 `bank-remittances/scene-check/` 로 시작.
 *    출력에 송금인 이름을 찍지 않는다.
 * 🚫 BankRemittanceService::create() 를 쓰지 않는다 — 차의 기본정보 송금인 칸을 덮어쓰고 실제 Proforma 를 만든다.
 *    BankRemittanceTest::pendingRecord() 처럼 행 + 더미 파일만 만든다(전신문 = 작은 PDF, 그림 판독·GPU PC 호출 없음).
 */

// ▼▼ 레포로 옮길 때: 아래 한 줄을 `$root = getenv('CAR_ERP_ROOT') ?: dirname(__DIR__, 3);` 로 (db.php·unlock.php 와 같게)
$root = getenv('CAR_ERP_ROOT') ?: dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';
$app = require_once $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use App\Models\BankRemittance;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\BankRemittanceService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

$out = function (array $j, int $code = 0): void {
    fwrite(STDOUT, json_encode($j, JSON_UNESCAPED_UNICODE));
    exit($code);
};

if (! app()->environment('local')) {
    $out(['error' => 'local only (APP_ENV='.app()->environment().')'], 1);
}
$diskName = (string) config('filesystems.vehicle_docs_disk');
if (config("filesystems.disks.{$diskName}.driver") !== 'local') {
    $out(['error' => "서류 디스크가 local 이 아니다({$diskName}) — 점검용 파일을 만들지 않는다"], 1);
}
$disk = Storage::disk($diskName);

const NAMES = ['JOHN SAMPLE', 'MARY SAMPLE'];
const DIR = 'bank-remittances/scene-check';
const PLATES = ['00가1151', '00가1152'];
const FINANCE = 'finance@car-erp.test';

$marked = fn () => BankRemittance::whereIn('remitter_name', NAMES)->where('remittance_path', 'like', DIR.'/%');

$restore = function () use ($marked, $disk): int {
    $n = 0;
    foreach ($marked()->get() as $rec) {
        DB::transaction(function () use ($rec) {
            $rec->vehicles()->detach();
            $rec->delete();
        });
        // 경로가 전용 폴더 안일 때만 지운다(수정본을 올리면 invoice_path 가 폴더 밖으로 바뀔 수 있다 — 이 씬은 수정본을 안 올린다).
        foreach ([$rec->remittance_path, $rec->invoice_path] as $p) {
            if (is_string($p) && str_starts_with($p, DIR.'/')) {
                $disk->delete($p);
            }
        }
        $n++;
    }
    if ($disk->exists(DIR) && $disk->allFiles(DIR) === []) {
        $disk->deleteDirectory(DIR);
    }

    return $n;
};

/** 표식 밖 기록의 지문 — id · 보냄 여부 · 경로 · 파일 존재 · 이어진 차 id. 이름은 넣지 않는다. */
$state = function () use ($marked, $disk): array {
    $ids = $marked()->pluck('id')->all();
    $rows = BankRemittance::whereNotIn('id', $ids)->orderBy('id')->get()->map(fn ($r) => implode('|', [
        $r->id, (string) $r->mailed_at, $r->remittance_path, (int) $disk->exists((string) $r->remittance_path),
        (string) $r->invoice_path, (int) ($r->invoice_path && $disk->exists($r->invoice_path)), (string) $r->updated_at,
        DB::table('bank_remittance_vehicle')->where('bank_remittance_id', $r->id)->orderBy('vehicle_id')->pluck('vehicle_id')->implode(','),
    ]));

    return ['others' => $rows->count(), 'fingerprint' => md5($rows->implode("\n"))];
};

$mode = $argv[1] ?? '';

if ($mode === 'restore') {
    $out(['removed' => $restore()] + $state());
}
if ($mode === 'state') {
    $out($state());
}
if ($mode !== 'prep') {
    $out(['error' => 'usage: php bank-fixture.php prep|restore|state'], 1);
}

// ── prep ──
$finance = User::where('email', FINANCE)->first();
$cars = Vehicle::whereIn('vehicle_number', PLATES)->get()->keyBy('vehicle_number');
if (! $finance || $cars->count() !== count(PLATES)) {
    $out(['error' => '예시 계정('.FINANCE.') 또는 예시 차(00가1151·00가1152)가 없다'], 1);
}
$cleared = $restore();
$before = $state();
$pendingBefore = BankRemittanceService::pending($finance)->count();   // 화면 숫자와 같은 함수(볼 수 있는 차의 건만)

$make = function (string $name, string $tag, array $plates) use ($disk, $finance, $cars): array {
    $rem = DIR."/{$tag}.pdf";
    $inv = DIR."/BANK_{$tag}.xlsx";
    // 1쪽짜리 빈 PDF · xlsx 는 머리 두 글자만(내려받기·합치기를 누르지 않는다 — 존재·삭제만 본다)
    $disk->put($rem, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
    $disk->put($inv, 'PK'.$tag);
    if (! $disk->exists($rem) || ! $disk->exists($inv)) {
        throw new RuntimeException('점검용 파일 쓰기 실패');
    }
    $rec = BankRemittance::create([
        'remittance_path' => $rem, 'remittance_name' => "scene-check-{$tag}.pdf", 'remitter_name' => $name,
        'invoice_path' => $inv, 'invoice_name' => "BANK_scene-check-{$tag}.xlsx", 'created_by' => $finance->id,
    ]);
    $rec->vehicles()->attach(collect($plates)->map(fn ($p) => $cars[$p]->id)->all());

    return ['id' => $rec->id, 'name' => $name, 'plates' => $plates, 'files' => [$disk->path($rem), $disk->path($inv)]];
};

$a = $make('JOHN SAMPLE', 'a', ['00가1151', '00가1152']);
$b = $make('MARY SAMPLE', 'b', ['00가1152']);

$out([
    'cleared' => $cleared,
    'pending_before' => $pendingBefore,
    'batch_max' => BankRemittanceService::BATCH_MAX,
    'a' => $a, 'b' => $b,
    'others' => $before['others'], 'fingerprint' => $before['fingerprint'],
]);
