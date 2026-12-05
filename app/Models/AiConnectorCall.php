<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 🤖 AI 커넥터 조회 기록 한 줄 — 쓰는 곳은 미들웨어(`AiConnectorRequest`) 하나, 읽는 곳은 시스템관리자 「AI 조회 로그」와 관제 요약.
 * 판정 · 「답 못 한 질문」 묶음 = `App\Services\AiConnector\CallLog`.
 */
class AiConnectorCall extends Model
{
    use MassPrunable;

    /** 조회 기록 보관 기한(일) — 넘은 줄은 매일 04:50 `model:prune` 이 지운다(2026-12-05). */
    public const KEEP_DAYS = 180;

    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['created_at' => 'datetime', 'handled_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
