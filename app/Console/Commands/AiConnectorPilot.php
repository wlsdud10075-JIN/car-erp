<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\User;
use App\Support\AiConnector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 🤖 AI 커넥터 시범 스위치 (jin 2026-12-04) — 켜고 끄기 · 쓸 사람 지정 · 연결 끊기 · 상태 보기.
 * 평소에는 기능설정 화면(스위치 + 「공개 범위」 표의 「AI 커넥터」 칸)에서 바꾼다 — 이 명령은 서버에서 상태를 보거나 급히 끊을 때 쓴다.
 *
 *   php artisan ai-connector:pilot                       상태
 *   php artisan ai-connector:pilot --on --allow=a@x.com  켜고 그 사람 지정(여러 번 가능 · 기존 지정에 더함)
 *   php artisan ai-connector:pilot --deny=a@x.com        지정에서 빼고 그 사람의 연결(토큰)도 끊음
 *   php artisan ai-connector:pilot --off                 끔(주소가 전부 404)
 */
class AiConnectorPilot extends Command
{
    protected $signature = 'ai-connector:pilot {--on} {--off} {--allow=* : 쓸 사람 이메일} {--deny=* : 지정에서 빼고 연결도 끊을 사람 이메일}';

    protected $description = 'AI 커넥터 시범 — 스위치 · 대상자 지정 · 연결 끊기 · 상태';

    public function handle(): int
    {
        $ids = AiConnector::allowedUserIds();

        foreach ((array) $this->option('allow') as $email) {
            $u = User::where('email', $email)->first();
            if (! $u) {
                $this->error("계정 없음: {$email}");

                return self::FAILURE;
            }
            $ids[] = (int) $u->id;
        }
        foreach ((array) $this->option('deny') as $email) {
            $u = User::where('email', $email)->first();
            if (! $u) {
                $this->error("계정 없음: {$email}");

                return self::FAILURE;
            }
            $ids = array_values(array_diff($ids, [(int) $u->id]));
            $this->line("연결 끊음: {$email} (토큰 ".AiConnector::revokeTokensOf([(int) $u->id]).'개)');
        }
        if ($this->option('allow') || $this->option('deny')) {
            Setting::updateOrCreate(['key' => AiConnector::KEY_VIEWERS], ['value' => json_encode(array_values(array_unique($ids))), 'type' => 'string', 'description' => '개인 AI 커넥터 쓰는 사람(user id)']);
        }
        if ($this->option('on') || $this->option('off')) {
            Setting::updateOrCreate(['key' => AiConnector::KEY_ENABLED], ['value' => $this->option('on') ? '1' : '0', 'type' => 'boolean', 'description' => '개인 AI 커넥터(MCP) 사용']);
        }

        $this->line('스위치: '.(AiConnector::enabled() ? '켜짐' : '꺼짐').' ('.AiConnector::KEY_ENABLED.')');
        $users = User::whereIn('id', AiConnector::allowedUserIds())->get(['id', 'email', 'permission', 'role']);
        $this->line('지정된 사람: '.($users->isEmpty() ? '없음' : $users->map(fn ($u) => "{$u->email}({$u->permission}/{$u->role})")->implode(', ')));
        $this->line('최근 조회 기록: '.DB::table('ai_connector_calls')->count().'건');

        return self::SUCCESS;
    }
}
