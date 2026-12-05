<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 🧩 품목 등록 1단계 — 칸만 추가 (jin 2026-12-02 기획 · 12-05 「만들자」).
 *
 * 차가 아닌 것(부품 · 기타 품목)을 차량 관리에서 등록해 **미수금만** 본다. 같은 `vehicles` 표에 두고 `kind` 로 가른다.
 *
 *   kind             'car'(기본) / 'item'. 🚫 enum 으로 만들지 않는다(값이 늘면 운영 MySQL 에서만 죽는다 — SKILLS §8 #36).
 *   item_name        품목명(예: 「현대차 미션」). 차량은 null.
 *   hold_vehicle_id  「홀딩」 묶음 — 품목이 묶인 차량의 id(jin 12-03: 차 1대 + 품목 여러 개 · 같은 바이어).
 *                    묶인 품목의 미수가 남아 있으면 그 차의 B/L 을 붙일 수 없다. 차량은 null.
 *
 * 기본값이 'car' 라 기존 행은 전부 차량 그대로다 — 이 마이그레이션만으로 화면 · 숫자는 아무것도 안 바뀐다.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->string('kind', 20)->default('car')->after('sales_channel')->index();
            $table->string('item_name', 100)->nullable()->after('kind');
            $table->unsignedBigInteger('hold_vehicle_id')->nullable()->after('item_name')->index();
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropIndex(['kind']);
            $table->dropIndex(['hold_vehicle_id']);
            $table->dropColumn(['kind', 'item_name', 'hold_vehicle_id']);
        });
    }
};
