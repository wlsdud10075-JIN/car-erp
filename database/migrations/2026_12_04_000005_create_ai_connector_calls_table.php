<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 🤖 AI 커넥터 조회 기록 (jin 2026-12-04) — 개인 AI(ChatGPT 등)가 ERP 도구를 부른 것을 「누가 · 언제 · 무엇을」 남긴다.
 * 커넥터 요청은 읽기 전용으로 강제되므로, 이 표는 그 강제가 걸리기 **전에** 쓴다(App\Http\Middleware\AiConnectorRequest).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_connector_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index();
            $table->string('client', 120)->nullable();      // 연결한 AI 앱 이름(OAuth 클라이언트)
            $table->string('method', 60);                    // tools/call · tools/list · initialize …
            $table->string('tool', 80)->nullable();
            $table->text('arguments')->nullable();           // JSON — 사용자가 고른 인자만(결과는 남기지 않는다)
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_connector_calls');
    }
};
