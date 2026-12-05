<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 📅 그날의 숫자 기록 (jin 2026-12-04 «9월 말에 재고가 몇 대였어 · 한 달 전 미수 총액 · 지난달 이맘때 선적중 몇 대 — 궁금해할 수 있다»).
 * 재고 · 미수 · 진행 단계는 저장된 값이 아니라 지금 데이터로 계산하는 값이라 지난 날짜의 상태가 남지 않는다 → 매일 새벽 한 번 적는다.
 * 한 줄 = (날짜, 지표 이름, 값). 지표가 늘어도 칸을 더하지 않는다.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_stat_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('snapshot_date');
            $table->string('metric', 80);
            $table->bigInteger('value')->default(0);
            $table->timestamps();
            $table->unique(['snapshot_date', 'metric']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_stat_snapshots');
    }
};
