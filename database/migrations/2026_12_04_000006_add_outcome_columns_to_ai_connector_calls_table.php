<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 🤖 AI 조회 기록에 「무엇을 물었고 · 어떻게 됐나」 칸 추가 (jin 2026-12-04 «어떤 걸 요청했고, 답변이 잘 되었는지 볼 수 있게»).
 * ERP 는 AI 가 쓴 답 글을 볼 수 없다 — 볼 수 있는 것(사용자의 질문 한 줄 · ERP 가 돌려준 결과의 판정)만 남긴다.
 * 결과 데이터 자체(금액 · 이름)는 남기지 않는다 — 상태 · 건수 · 짧은 요약만.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_connector_calls', function (Blueprint $table) {
            $table->text('question')->nullable();                 // AI 가 넘긴 사용자의 원래 질문(도구 인자 question)
            $table->string('status', 20)->nullable()->index();    // ok · empty · denied · error · gap(도구가 없다고 AI 가 신고)
            $table->integer('result_count')->nullable();
            $table->string('result_summary', 255)->nullable();    // 가이드 = 찾은 제목 / 표 자료 = 건수 / 거절 = 사유
            $table->integer('duration_ms')->nullable();
            $table->timestamp('handled_at')->nullable();          // 「답 못 한 질문」을 시스템관리자가 처리함으로 넘긴 시각
            $table->unsignedBigInteger('handled_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_connector_calls', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn(['question', 'status', 'result_count', 'result_summary', 'duration_ms', 'handled_at', 'handled_by']);
        });
    }
};
