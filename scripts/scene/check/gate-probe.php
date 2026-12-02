<?php

use App\Models\Settlement;
use App\Models\Vehicle;
use App\Services\SettlementGateOverrideService;
use Illuminate\Contracts\Console\Kernel;

// 씬 점검 보조(읽기만) — 「예외 대상」 후보 수와 예시 차 한 대의 상태를 JSON 으로.
// 후보 판정은 미수 accessor 라 db.php(SELECT 만)로는 못 센다 → 화면과 같은 서비스(candidates())를 부른다. 쓰기 없음.
// 입력 = stdin JSON {"plate":"00가1604","reason":"…"} (한글을 argv 로 넘기지 않는다).
//
// 🔀 레포로 옮길 때: 아래 두 줄을 alimtalk-guard.php 처럼 상대경로로 바꾼다.
//      require __DIR__.'/../../../vendor/autoload.php';
//      $app = require __DIR__.'/../../../bootstrap/app.php';
require __DIR__.'/../../../vendor/autoload.php';
$app = require_once __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('local')) {
    echo json_encode(['error' => 'local only']);
    exit(1);
}

$in = json_decode((string) stream_get_contents(STDIN), true) ?: [];
$plate = (string) ($in['plate'] ?? '');
$reason = (string) ($in['reason'] ?? '');

$all = app(SettlementGateOverrideService::class)->candidates();
$v = $plate !== '' ? Vehicle::where('vehicle_number', $plate)->first() : null;
$hit = $v ? $all->firstWhere('id', $v->id) : null;

echo json_encode([
    'total' => $all->count(),
    'plate' => [
        'exists' => (bool) $v,
        'id' => $v?->id,
        'candidate' => (bool) $hit,
        'blockers' => $hit ? array_values($hit->gateBlockers ?? []) : [],
        // 살아 있는 정산 수(0 이어야 후보) · 씬 표식이 붙은 정산 수(삭제분 포함 — 되돌리기 뒤 0 이어야 한다)
        'settlements' => $v ? Settlement::where('vehicle_id', $v->id)->count() : 0,
        'scene_settlements' => ($v && $reason !== '')
            ? Settlement::withTrashed()->where('vehicle_id', $v->id)->where('gate_override_reason', $reason)->count() : 0,
    ],
]);
