<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 🤖 AI 커넥터(개인 AI 가 ERP 를 읽는 창구)의 스위치와 대상자 — 단일 출처 (jin 2026-12-04 시범).
 *
 * - 스위치가 꺼져 있으면 커넥터 주소 · OAuth 주소 · 안내 주소가 전부 404 다(`EnsureAiConnectorEnabled`).
 * - 켜져 있어도 **지정된 사람만** 쓴다(기능설정 「공개 범위」 표의 「AI 커넥터」 칸 · 시스템관리자는 지정 없이). 지정이 비어 있으면 시스템관리자 말고는 아무도 못 쓴다.
 * - 설정은 그 서버(= 그 회사)의 DB 에 있다 — 3사가 같은 코드를 쓰지만 회사마다 따로 켠다.
 * 🚫 여기 밖에서 설정 키를 직접 읽지 않는다.
 */
class AiConnector
{
    /** 스위치(기능설정 「개인 AI 커넥터」). 서버 1개 = 회사 1개라 회사 꼬리표를 붙이지 않는다(`kakao_viewers` 와 같은 모양). */
    public const KEY_ENABLED = 'ai_connector_enabled';

    /** 쓸 사람(user id JSON) — 기능설정 「공개 범위」 표의 「AI 커넥터」 칸. */
    public const KEY_VIEWERS = 'ai_connector_viewers';

    public static function enabled(): bool
    {
        return (bool) Setting::get(self::KEY_ENABLED, false);
    }

    /**
     * 지정된 사용자 id. 🚨 한 번도 저장하지 않았으면 **아무도 없다**(다른 공개 범위 칸의 「저장 전 = 전원」과 반대 — 밖으로 나가는 기능이라 고른 사람만).
     *
     * @return array<int, int>
     */
    public static function allowedUserIds(): array
    {
        $raw = Setting::get(self::KEY_VIEWERS);
        $ids = is_array($raw) ? $raw : json_decode((string) $raw, true);

        return is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids)))) : [];
    }

    /**
     * 이 사용자가 커넥터를 쓸 수 있나 — 스위치 ON · ERP 를 쓸 수 있는 계정 · (시스템관리자이거나 지정된 사람).
     * 시스템관리자는 다른 공개 범위와 같이 지정 없이 쓴다. 스위치가 꺼져 있으면 시스템관리자도 못 쓴다.
     */
    public static function allows(?User $user): bool
    {
        return $user !== null
            && self::enabled()
            && $user->canAccessErp()
            && ($user->isSuperAdmin() || in_array((int) $user->id, self::allowedUserIds(), true));
    }

    /** 그 사람들의 연결(토큰)을 끊는다 — 지정에서 뺄 때. 다시 지정해도 AI 앱에서 새로 로그인해야 한다. */
    public static function revokeTokensOf(array $userIds): int
    {
        if ($userIds === []) {
            return 0;
        }
        $tokens = DB::table('oauth_access_tokens')->whereIn('user_id', $userIds)->where('revoked', false)->pluck('id');
        DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokens)->update(['revoked' => true]);
        DB::table('oauth_access_tokens')->whereIn('id', $tokens)->update(['revoked' => true]);

        return $tokens->count();
    }
}
