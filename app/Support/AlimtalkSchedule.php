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
     * 🗓️ **발송 주기를 회사별로 고를 수 있는 알림** (jin 2026-12-02 «대표에게 가는 채권관리 현황은 2주에 한 번으로» →
     *    같은 날 «바로 넣어도 되는 것 4종 먼저» — 매입미지급 · 판매미입금 · 일일요약 · 보증금매입초과).
     *   매일(평일) 도는 예약은 그대로 두고, 커맨드가 「오늘이 보내는 날인가」를 여기에 묻는다(`claim`) — 회사마다 다르게 둘 수 있다.
     *   설정 = 알림톡 안내 화면(시스템관리자)의 그 알림 칸. 키: `alimtalk_interval_{code}_{set}`(daily · weekly · biweekly) ·
     *   `alimtalk_interval_anchor_{code}_{set}`(첫 발송일 Y-m-d — 그날부터 7일/14일마다) · `alimtalk_interval_last_{code}_{set}`(마지막으로 보낸 날).
     *   후속본(v2)은 구 코드 키를 같이 쓴다. 미설정 · 첫 발송일 없음 = 매일(종전 그대로 — 배포만으로는 아무것도 안 바뀐다).
     *
     * 🚫 여기 넣지 않는 알림(2026-12-02 분석): 선적임박미수(창 6일) · 보증금매입독촉(창 5일) — 주기가 창보다 길면 한 번도 안 실리는 차가 생긴다.
     *    말소필요(며칠째인지에 따라 받는 사람이 넓어진다) · ETA 잔금(창 11일 — 2주 불가) · 주간 3종 · 월결산도 지금 구조로는 안 된다.
     */
    public const INTERVAL_CODES = ['erp_receivable_status', 'erp_daily_summary', 'erp_sale_unpaid', 'erp_purchase_unpaid', 'erp_deposit_cash_overdue'];

    /** 주기 => 며칠마다. daily 는 주기 판정을 타지 않는다. */
    public const INTERVAL_DAYS = ['daily' => 1, 'weekly' => 7, 'biweekly' => 14];

    public const INTERVALS = ['daily', 'weekly', 'biweekly'];

    public static function supportsInterval(string $code): bool
    {
        return in_array(AlimtalkTemplates::baseCode($code), self::INTERVAL_CODES, true);
    }

    private static function intervalKey(string $kind, string $code): string
    {
        return 'alimtalk_interval_'.$kind.AlimtalkTemplates::baseCode($code).'_'.Setting::companyTemplateSet();
    }

    public static function interval(string $code): string
    {
        if (! self::supportsInterval($code)) {
            return 'daily';
        }
        $v = (string) Setting::get(self::intervalKey('', $code), 'daily');

        return in_array($v, self::INTERVALS, true) ? $v : 'daily';
    }

    /** 주기의 첫 발송일 — 비었거나 날짜가 아니면 null(그러면 매일로 본다). */
    public static function intervalAnchor(string $code): ?Carbon
    {
        return self::dateSetting(self::intervalKey('anchor_', $code));
    }

    /** 마지막으로 보낸 날(주기 알림만 적는다) — 놓친 날을 따라 보내는 판정에 쓴다. */
    public static function intervalLastSent(string $code): ?Carbon
    {
        return self::dateSetting(self::intervalKey('last_', $code));
    }

    private static function dateSetting(string $key): ?Carbon
    {
        $raw = trim((string) Setting::get($key, ''));

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) ? Carbon::createFromFormat('Y-m-d', $raw)->startOfDay() : null;
    }

    /** 첫 발송일로 쓸 수 있는 날인가 — 예약이 평일에만 돌아 주말을 고르면 그 요일에는 영영 안 나간다. */
    public static function validAnchor(string $ymd): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd) === 1 && Carbon::createFromFormat('Y-m-d', $ymd)->isWeekday();
    }

    /**
     * 오늘(또는 그날)이 보내는 날인가.
     *   매일 = 항상 참. 주 1회 · 2주 = 첫 발송일과 그 뒤 7일/14일마다.
     *   🩹 **놓친 날은 따라 보낸다** — 가장 최근 「보내는 날」 이후로 보낸 기록이 없으면 그 뒤 첫 실행 날이 보내는 날이 된다
     *      (서버가 그날 내내 멈춰 있었을 때 다음 주기까지 2~4주 비는 것을 막는다). 그날 안에서는 계속 참이다(+10분 따라잡기 실행).
     */
    public static function dueOn(string $code, ?Carbon $day = null): bool
    {
        $every = self::INTERVAL_DAYS[self::interval($code)] ?? 1;
        $anchor = self::intervalAnchor($code);
        if ($every <= 1 || $anchor === null) {
            return true;   // 매일, 또는 첫 발송일이 없으면 종전대로 매일 — 「아무도 안 받는」 상태를 만들지 않는다
        }
        $day = ($day ?? now())->copy()->startOfDay();
        if ($day->lt($anchor)) {
            return false;
        }
        $lastDue = $anchor->copy()->addDays(intdiv((int) $anchor->diffInDays($day), $every) * $every);   // 오늘 이전의 가장 최근 「보내는 날」
        $last = self::intervalLastSent($code);

        return $last === null ? $day->eq($lastDue) || $day->gt($lastDue)   // 한 번도 안 보냈다 — 첫 발송일(또는 그 뒤 첫 실행 날)
            : ($last->eq($day) || $last->lt($lastDue));                    // 오늘 이미 보냈다(따라잡기 실행) · 최근 보내는 날 몫을 아직 안 보냈다
    }

    /**
     * 커맨드용 — 오늘 보내는 날이면 참을 돌려주고 「보냈다」를 적는다(주기 알림만). 보낼 차가 없어 실제로 0통이어도 그 회차는 지나간 것이다.
     * 매일 주기는 아무것도 적지 않는다.
     */
    public static function claim(string $code): bool
    {
        if (! self::dueOn($code)) {
            return false;
        }
        if ((self::INTERVAL_DAYS[self::interval($code)] ?? 1) > 1 && self::intervalAnchor($code) !== null) {
            $today = now()->format('Y-m-d');
            if (self::intervalLastSent($code)?->format('Y-m-d') !== $today) {
                Setting::updateOrCreate(['key' => self::intervalKey('last_', $code)], ['value' => $today, 'type' => 'string', 'description' => '알림톡 주기 — 마지막으로 보낸 날']);
            }
        }

        return true;
    }

    /** 다음 보내는 날(오늘 포함) — 안내 화면 표시용. 매일이면 null. */
    public static function nextDue(string $code, ?Carbon $from = null): ?Carbon
    {
        $every = self::INTERVAL_DAYS[self::interval($code)] ?? 1;
        if ($every <= 1 || ($anchor = self::intervalAnchor($code)) === null) {
            return null;
        }
        $day = ($from ?? now())->copy()->startOfDay();
        if ($day->lte($anchor)) {
            return $anchor;
        }
        if (self::dueOn($code, $day)) {
            return $day;
        }

        return $anchor->copy()->addDays((int) (ceil(((int) $anchor->diffInDays($day)) / $every) * $every));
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
