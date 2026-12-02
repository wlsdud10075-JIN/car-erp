<?php

namespace App\Support;

use App\Models\Setting;
use Carbon\Carbon;

/**
 * 🕘 정기 알림톡 발송 시각 — 단일 출처 (jin 2026-11-16 «09시~11시50분까지 나눠서 보내면 한 번에 보는 것보단 낫지 않을까»).
 *
 * 구: 일일 알림 전부 평일 09:00 → 관리 담당이 09:00대에 4~6통을 한꺼번에 받아(11-13·11-16 실측) 앞의 것이 위로 밀려 안 읽혔다.
 * 지금: 관리가 받는 것은 급한 순으로 30분 간격, 대표용(일일 요약·채권 현황)은 2~3통이라 09:00 그대로.
 * 따라잡기(서버 정지·BizM 순간 장애) = 각자 시각 +10분에 한 번 더(발송은 once_per_day 가 오늘 보낸 건을 건너뛴다).
 * 쓰는 곳 = routes/console.php · 관제 루틴 표(OpsRoutines) · 알림톡 안내 설명 · 테스트.
 */
class AlimtalkSchedule
{
    /** 평일 일일 알림 — 커맨드(alimtalk: 뒤) => 시각 */
    public const DAILY = [
        'daily-summary' => '09:00',       // 대표
        'receivable-status' => '09:00',   // 대표
        'sale-unpaid' => '09:00',         // 관리 — 받을 돈이 제일 급하다
        'shipping-due' => '09:30',        // 관리 — 선적 전에 막아야
        'eta-balance' => '10:00',         // 관리 — 도착 전 잔금
        'purchase-unpaid' => '10:30',     // 관리 — 줄 돈
        'deposit-cash' => '11:00',        // 관리·영업 — 보증금 입금 재촉
        'deregistration' => '11:30',      // 영업(늦으면 관리)
        'pickup' => '11:30',              // 영업
    ];

    /** 주간 — 월요일 */
    public const ARRIVED_UNPAID_WEEKLY = '11:50';   // 관리 — 도착 후 미수 요약(구: 월 09:00)

    public const CAPITAL_WEEKLY = '09:00';          // 대표 — 자금 보고

    public const CATCHUP_MINUTES = 10;

    /**
     * 🗓️ **발송 주기를 회사별로 고를 수 있는 알림** (jin 2026-12-02 «대표에게 가는 채권관리 현황은 2주에 한 번으로»).
     *   매일(평일) 도는 예약은 그대로 두고, 커맨드가 「오늘이 보내는 날인가」를 여기에 묻는다 — 회사마다 다르게 둘 수 있다.
     *   설정 = 알림톡 안내 화면(시스템관리자)의 그 알림 칸. 키: `alimtalk_interval_{code}_{set}`(daily·biweekly) ·
     *   `alimtalk_interval_anchor_{code}_{set}`(첫 발송일 Y-m-d — 그날부터 14일마다). 후속본(v2)은 구 코드 키를 같이 쓴다.
     *   미설정·기준일 없음 = 매일(종전 그대로 — 배포만으로는 아무것도 안 바뀐다).
     */
    public const INTERVAL_CODES = ['erp_receivable_status'];

    public const INTERVALS = ['daily', 'biweekly'];

    public static function supportsInterval(string $code): bool
    {
        return in_array(AlimtalkTemplates::baseCode($code), self::INTERVAL_CODES, true);
    }

    public static function interval(string $code): string
    {
        if (! self::supportsInterval($code)) {
            return 'daily';
        }
        $v = (string) Setting::get('alimtalk_interval_'.AlimtalkTemplates::baseCode($code).'_'.Setting::companyTemplateSet(), 'daily');

        return in_array($v, self::INTERVALS, true) ? $v : 'daily';
    }

    /** 2주 주기의 첫 발송일 — 비었거나 날짜가 아니면 null(그러면 매일로 본다). */
    public static function intervalAnchor(string $code): ?Carbon
    {
        $raw = trim((string) Setting::get('alimtalk_interval_anchor_'.AlimtalkTemplates::baseCode($code).'_'.Setting::companyTemplateSet(), ''));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d', $raw)->startOfDay();
    }

    /** 오늘(또는 그날)이 보내는 날인가 — 매일이면 항상 참, 2주 주기면 기준일과 그 뒤 14일마다. */
    public static function dueOn(string $code, ?Carbon $day = null): bool
    {
        if (self::interval($code) !== 'biweekly') {
            return true;
        }
        $anchor = self::intervalAnchor($code);
        if ($anchor === null) {
            return true;   // 기준일이 없으면 종전대로 매일 — 「아무도 안 받는」 상태를 만들지 않는다
        }
        $day = ($day ?? now())->copy()->startOfDay();
        if ($day->lt($anchor)) {
            return false;
        }

        return ((int) $anchor->diffInDays($day)) % 14 === 0;
    }

    /** 다음 보내는 날(오늘 포함) — 안내 화면 표시용. 매일이면 null. */
    public static function nextDue(string $code, ?Carbon $from = null): ?Carbon
    {
        if (self::interval($code) !== 'biweekly' || ($anchor = self::intervalAnchor($code)) === null) {
            return null;
        }
        $day = ($from ?? now())->copy()->startOfDay();
        if ($day->lte($anchor)) {
            return $anchor;
        }
        $passed = (int) $anchor->diffInDays($day);

        return $anchor->copy()->addDays((int) (ceil($passed / 14) * 14));
    }

    public static function catchupAt(string $at): string
    {
        return Carbon::createFromFormat('H:i', $at)->addMinutes(self::CATCHUP_MINUTES)->format('H:i');
    }

    /** 「평일 10:30」 — 알림톡 안내 화면 설명용 */
    public static function label(string $command): string
    {
        return '평일 '.(self::DAILY[$command] ?? '09:00');
    }
}
