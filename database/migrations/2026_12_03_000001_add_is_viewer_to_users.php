<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 👁️ 뷰어(읽기 전용) 계정 표시 (jin 2026-12-03 — 사외이사처럼 「최고관리자와 같은 메뉴를 읽기만」 하는 사람).
 *
 * 권한 단계(`permission` enum)를 늘리지 않는다 — 메뉴 · 보이는 범위는 최고관리자 그대로 두고 이 표시 하나로 쓰기만 막는다
 * (`App\Support\ViewerGuard`). 기본 false 라 기존 계정은 아무것도 안 바뀐다.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_viewer')->default(false)->after('permission');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_viewer');
        });
    }
};
