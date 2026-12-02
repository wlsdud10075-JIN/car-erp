<?php

use App\Models\AuditLog;
use App\Models\Settlement;
use App\Models\Vehicle;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// 씬 점검 되돌리기(로컬 전용 · 쓰기) — settlement-gate-candidates 씬이 만든 정산만 지운다.
// 찾는 조건 = 그 차번호 + 씬 전용 사유 표식(gate_override_reason 완전 일치) + pending + 배치 미편입. 다른 정산·다른 차는 안 건드린다.
// 입력 = stdin JSON {"plate":"00가1604","reason":"…"}. 시더(GuideSceneFixtureSeeder)에 넣을 조각 = restore_snippet.php (같은 조건).
//
// 🔀 레포로 옮길 때: 아래 두 줄을 상대경로로 바꾼다(gate-probe.php 와 같음).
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
if ($plate === '' || mb_strlen($reason) < 10) {
    echo json_encode(['error' => 'plate·reason 필요']);
    exit(1);
}

$v = Vehicle::where('vehicle_number', $plate)->first();
if (! $v) {
    echo json_encode(['deleted' => 0, 'audit' => 0, 'note' => 'no vehicle']);
    exit(0);
}

$rows = Settlement::withTrashed()
    ->where('vehicle_id', $v->id)
    ->where('gate_override_reason', $reason)
    ->where('settlement_status', 'pending')
    ->whereNull('payout_batch_id')
    ->get();

$audit = 0;
DB::transaction(function () use ($rows, &$audit) {
    foreach ($rows as $s) {
        $audit += AuditLog::where('auditable_type', Settlement::class)->where('auditable_id', $s->id)->delete();
        $s->forceDelete();   // SoftDeletes — 그냥 delete 면 행이 쌓인다. 콘솔(로그인 없음)이라 deleting 가드는 통과(pending 이기도 하다).
    }
});

echo json_encode(['deleted' => $rows->count(), 'audit' => $audit]);
