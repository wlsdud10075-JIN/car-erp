<?php

namespace App\Support;

use App\Models\BoardRequest;
use App\Models\Salesman;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\KoreanHolidayService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * 알림톡 수신자 해석 — 역할 기반 하이브리드 (users.phone) + 회사(set)별 기능설정 override.
 *
 * - 대표(admin)  = permission='admin' + phone. super(진)은 업무알림 제외.
 * - 관리         = role='관리' + phone.
 * - 픽업(영업)   = per-vehicle 담당 영업(Salesman.phone) — 전체 영업 아님, 그 차 담당자에게만.
 * - override     = Setting 'alimtalk_recipients_{group}_{set}'(콤마 구분 번호). 있으면 역할기반 대신 사용.
 *
 * 반환 = 숫자/하이픈 포함 번호 문자열 배열(중복 제거). BizmAlimtalkService 가 숫자만 정규화.
 * 전화 없는 사람은 자동 제외(빈 배열 → 호출측이 skip).
 */
class AlimtalkRecipients
{
    /**
     * 브로드캐스트 역할 그룹 (2026-07-23, jin) — 알림톡 안내 화면에서 알림별로 선택.
     * key => 화면 라벨. 선택된 그룹의 (전화 있는) 사용자가 받는다.
     */
    public const BROADCAST_GROUPS = [
        'admin' => '최고관리자',
        'manager' => '업무관리자',
        '관리' => '관리',
        '영업' => '영업',
        '수출통관' => '수출통관',
        '재무' => '재무',
        // 시스템관리자(super)는 평소 업무알림 대상이 아니지만, 개발자가 실제 발송물을 눈으로 봐야
        // 카드·문구 이상을 잡을 수 있어 **명시 선택 시에만** 수신한다(jin 2026-08-03).
        // ⚠️ DEFAULT_ROLES 에는 절대 넣지 말 것 — 넣으면 전 알림이 자동으로 super 에게도 간다.
        'super' => '시스템관리자',
    ];

    /**
     * 🪜 **결재선 전원** 의사 그룹 (jin 2026-10-15 «승인완료·반려도 최고관리자에서 역할 나누었듯이 — 체크한 역할에 알림톡»).
     *   사용자 집합이 아니라 **그 배치의 결재선**(steps 승인자 ∪ 실제 서명한 사람)이라 여기서는 번호로 못 푼다 —
     *   `resolveTarget` 은 빈 배열을 내고, `SettlementPayoutBatch::payoutNoticePhones()` 가 배치를 보고 채운다.
     *   제출자 본인은 체크와 무관하게 **항상** 받는다(AUTO_EXTRA).
     */
    public const APPROVAL_LINE = 'approval_line';

    /**
     * 알림별 **역할 선택지 재정의** — 없으면 BROADCAST_GROUPS 전부. 승인완료·반려는 「결재선 전원 / 재무 / 관리」만
     * (영업·수출통관에게 지급 결재 결과를 뿌릴 이유가 없고, 최고관리자·업무관리자는 결재선으로 받는다).
     */
    public const GROUP_OPTIONS = [
        'erp_payout_done' => [self::APPROVAL_LINE => '결재선 전원', '재무' => '재무', '관리' => '관리'],
        'erp_payout_rejected' => [self::APPROVAL_LINE => '결재선 전원', '재무' => '재무', '관리' => '관리'],
    ];

    /** 이 알림의 역할 선택지 (안내 화면 체크박스·저장 검증이 같은 표를 쓴다). */
    public static function groupsFor(string $code): array
    {
        return self::GROUP_OPTIONS[AlimtalkTemplates::baseCode($code)] ?? self::BROADCAST_GROUPS;
    }

    public static function hasCustomGroups(string $code): bool
    {
        return isset(self::GROUP_OPTIONS[AlimtalkTemplates::baseCode($code)]);
    }

    /** 「결재선 전원」이 켜져 있나 — 배치가 결재선 번호를 보탤지 정한다(의사 그룹이라 호출부가 직접 본다). */
    public static function wantsApprovalLine(string $code): bool
    {
        return in_array(self::APPROVAL_LINE, self::selectedRoles($code), true);
    }

    /**
     * 브로드캐스트형 알림별 기본 수신 역할 (미설정 시 사용 — 현행 동작 보존).
     * 여기 없는 코드 = 자동(본인/기안자/계단) 대상 = 역할 선택 불가(TARGETED_LABELS).
     */
    public const DEFAULT_ROLES = [
        'erp_daily_summary' => ['admin'],
        // 🚨 여기 없으면 **영영 안 나간다.** isBroadcast=false → 안내 화면에 역할 체크박스가 안 뜨고
        //    (saveRoles 가 non-broadcast 를 hard-return 한다) selectedRoles=[] 라 09:00 스케줄이
        //    매일 "수신자 없음 — skip" 으로 끝난다. 예외도 로그도 없다.
        //    2026-08-24 실사고 — 채권현황이 BizM 승인·tmplId 입력까지 끝났는데 이 줄이 없어
        //    heymanerp 발송 0건이었다(운영 실측: 설정행 없음·수신자 0). 가드 = AlimtalkRecipientTableTest.
        'erp_receivable_status' => ['admin'],
        'erp_weekly_summary' => ['admin'],
        'erp_capital_weekly' => ['admin'],   // 자본·손익 기밀 — 대표(admin) 전용
        'erp_monthly_closing' => ['admin'],
        // 링크 버튼 후속본 4종(jin 2026-09-22) — 구 코드와 같은 대표 전용. 여기 없으면 승인 뒤에도 영영 안 나간다(위 실사고).
        'erp_receivable_status_v2' => ['admin'],
        'erp_daily_summary_v2' => ['admin'],
        'erp_weekly_summary_v2' => ['admin'],
        'erp_monthly_closing_v2' => ['admin'],
        'erp_vehicle_new' => ['관리', 'manager'],
        'erp_purchase_unpaid' => ['관리', 'manager'],
        'erp_sale_unpaid' => ['관리', 'manager'],
        'erp_settle_pending' => ['관리', 'manager'],
        'erp_eta_balance_due' => ['관리', 'manager'],
        'erp_shipping_due' => ['관리', 'manager'],
        'erp_arrived_unpaid_weekly' => ['관리', 'manager'],   // 도착 후 미수 요약(주 1회) — 도착 임박과 같은 사람 (jin 2026-10-26)
        // 🎯 스코프형 (jin 2026-08-24) — 체크 = 받을지, 역할 = 받을 범위(scopedFor).
        //   기본값은 **개편 전 동작을 그대로 보존**하도록 맞췄다. 배포 직후 조용해지면 안 된다:
        //   보증금독촉은 구 코드가 '담당 영업 본인'에게 자동 발송했으므로 '영업'을 켠 채로 시작한다.
        'erp_deposit_cash_due' => ['관리', 'manager', '영업'],
        //   픽업은 구 코드가 역할 선택 없이 담당자에게만 보냈다 → '영업'만 켠 채로 시작.
        'erp_pickup_reminder' => ['영업'],
        //   말소 재촉 (jin 2026-09-07) — 신설이라 보존할 구 동작이 없다. 기본 '영업'(본인 담당분만)이고,
        //   관리·업무관리자·최고관리자는 안내 화면에서 켜면 각자 범위대로 받는다(jin 요청).
        //   ⚠️ 담당자 없는 차는 영업 스코프 밖 → 그 셋 중 하나를 켜야 누군가 받는다(§8 #61 함정 4).
        'erp_deregistration_reminder' => ['영업'],
        'erp_deposit_cash_overdue' => ['admin'],
        // 딜러 입금완료 v2 (jin 2026-08-21) — **기본은 빈 배열**이다.
        //   딜러와 그 차 담당영업은 자동으로 받으므로(AUTO_EXTRA), 역할은 «더 받을 사람» 을
        //   고르는 자리다. 기본을 채워두면 배포하자마자 안 물어본 사람들에게 나간다.
        //   ⚠️ 여기 키가 있어야 안내 화면에 역할 체크박스가 뜬다(isBroadcast = isset).
        //   ⚠️ '영업' 을 켜면 **그 차 담당이 아닌 영업까지 전원** 받는다 — 담당자만 받는 건
        //      AUTO_EXTRA 쪽이다. 둘을 헷갈리면 남의 차 매입 금액이 전 영업에게 퍼진다.
        //   v2 는 구 코드가 '담당 영업'을 자동 발송했다 → '영업'을 켠 채로 시작(동작 보존).
        //   ⚠️ 딜러는 역할이 아니다 — 그건 버튼이 직접 보내고 AUTO_EXTRA 로만 안내한다.
        'erp_purchase_paid_v2' => ['영업'],
        // v3 = v2 와 같은 수신 설정(selectedRoles 가 baseCode 로 v2 키를 읽는다). 여기 키는 안내 화면의 역할형 판정용.
        'erp_purchase_paid_v3' => ['영업'],
        // 🪜 지급 결재 결과 (jin 2026-10-15) — 기본 「결재선 전원」. 제출자는 항상(AUTO_EXTRA). 체크를 다 풀면 종전처럼 제출자만.
        'erp_payout_done' => [self::APPROVAL_LINE],
        'erp_payout_rejected' => [self::APPROVAL_LINE],
    ];

    /** 자동 대상(역할 선택 불가) 알림 — 안내 화면 고정 라벨. */
    public const TARGETED_LABELS = [
        // 보증금 선지급 3종(request/done/rejected)은 2026-07-30 제거 — 승인 사다리 자체가
        // 2026-07-29 에 폐기돼 발송할 이벤트가 없어졌다. 안내 화면에 "절대 안 오는 알림"을 남기지 않는다.
        'erp_deregistration_notice' => '국내 딜러(수동 발송)',
        // v1. v2(erp_purchase_paid_v2)는 역할 선택형이지만 이건 딜러에게만 가는 수동 발송이다.
        'erp_purchase_paid' => '국내 딜러(수동 발송)',
        'erp_tax_invoice_request' => '국내 딜러(수동 발송)',
        'erp_payout_request' => '승인 계단 담당자',
    ];

    /** 브로드캐스트형이면서 자동 대상도 함께 가는 혼합 알림 — 안내 화면 부가 표시. */
    public const AUTO_EXTRA = [
        'erp_purchase_paid_v2' => '국내 딜러(버튼이 직접 발송)',
        'erp_purchase_paid_v3' => '국내 딜러(버튼이 직접 발송)',
        'erp_payout_done' => '제출자 본인(항상)',
        'erp_payout_rejected' => '제출자 본인(항상)',
    ];

    /**
     * 🎯 **차량 스코프형** — 체크한 역할이 「자기가 볼 수 있는 차만」 받는다(`scopedFor`).
     *
     * 나머지 역할 선택형(일일요약·채권현황·주간·월결산·자금보고)은 **회사 전체 집계**라
     * 차량 스코프가 의미 없다 — 그건 체크한 사람이 같은 내용을 받는다.
     * 안내 화면이 이 둘을 다르게 설명해야 「몇 명이 받는다」가 거짓말이 안 된다.
     */
    public const SCOPED_CODES = [
        'erp_vehicle_new', 'erp_purchase_unpaid', 'erp_sale_unpaid', 'erp_settle_pending',
        'erp_eta_balance_due', 'erp_shipping_due', 'erp_deposit_cash_due', 'erp_arrived_unpaid_weekly',
        'erp_pickup_reminder', 'erp_purchase_paid_v2', 'erp_purchase_paid_v3', 'erp_deregistration_reminder',
    ];

    /**
     * 🪜 **단계별 확대**(에스컬레이션, jin 2026-09-07) — 「체크 = 받을지 / 숫자 = 언제부터」.
     *
     * 값 = 그 역할이 받기 시작하는 **경과일**. 무엇의 경과인지는 **알림마다 다르므로 커맨드가 정한다**
     * (말소 재촉 = 매입 완납 후 며칠). 여기서는 「며칠부터인가」만 보관한다.
     *
     * 🚫 일수를 코드에 박지 말 것 — 화면에 안 보이는 규칙이 되어 「체크했는데 왜 안 와?」가 된다
     *    (§8 #60 의 그 실사고). 안내 화면에 숫자칸으로 노출하고 회사별로 저장한다.
     * 여기 키가 있는 알림만 안내 화면에 숫자칸이 뜬다. 없는 알림은 종전대로 즉시 발송.
     */
    public const ESCALATION_DEFAULTS = [
        // 말소 재촉 — 담당 영업·관리가 먼저, 사흘째 업무관리자, 나흘째 최고관리자까지 **누적**으로 확대.
        'erp_deregistration_reminder' => ['영업' => 2, '관리' => 2, 'manager' => 3, 'admin' => 4],
    ];

    /** 단계별 확대를 쓰는 알림인가 (안내 화면 숫자칸 노출 조건). */
    public static function supportsEscalation(string $code): bool
    {
        return isset(self::ESCALATION_DEFAULTS[$code]);
    }

    /**
     * 그 역할이 받기 시작하는 경과일 (회사별). 미설정 = 기본값, 기본값도 없으면 0(즉시).
     * ⚠️ 저장값이 빈 문자열이면 «0 을 명시» 가 아니라 미설정으로 본다 — 숫자칸을 비우면 기본값으로 돌아간다.
     */
    public static function escalationDays(string $code, string $group): int
    {
        $default = (int) (self::ESCALATION_DEFAULTS[$code][$group] ?? 0);
        if (! self::supportsEscalation($code)) {
            return $default;
        }
        $set = Setting::companyTemplateSet();
        $raw = Setting::get("alimtalk_escalate_{$code}_{$group}_{$set}");

        return ($raw === null || $raw === '') ? $default : max(0, (int) $raw);
    }

    /**
     * 🔨 경매 차량(구입처에 「경매」) 단계별 일수 기본값 (jin 2026-11-05 «영업/관리 10일, 업무관리자/대표 12일 — 지금처럼 개별로»).
     * 받을 역할(체크)은 일반 차와 같고 **날짜만** 따로다. 경매장 차는 말소를 경매장이 처리해 늦게 온다(일찍 재촉하면 헛알림).
     * 목록·대시보드 「말소 필요」는 그대로(jin «알림톡만»).
     */
    public const AUCTION_ESCALATION_DEFAULTS = [
        'erp_deregistration_reminder' => ['영업' => 10, '관리' => 10, 'manager' => 12, 'admin' => 12],
    ];

    /** 경매 차량 일수를 따로 두는 알림인가 (안내 화면 「🔨 경매 차량」 줄 노출 조건). */
    public static function supportsAuctionEscalation(string $code): bool
    {
        return isset(self::AUCTION_ESCALATION_DEFAULTS[$code]);
    }

    /** 경매 차량의 그 역할 시작 경과일 (회사별). 비우면 기본값 — escalationDays 와 같은 규칙. */
    public static function auctionEscalationDays(string $code, string $group): int
    {
        $default = (int) (self::AUCTION_ESCALATION_DEFAULTS[$code][$group] ?? self::escalationDays($code, $group));
        if (! self::supportsAuctionEscalation($code)) {
            return self::escalationDays($code, $group);
        }
        $raw = Setting::get("alimtalk_escalate_auction_{$code}_{$group}_".Setting::companyTemplateSet());

        return ($raw === null || $raw === '') ? $default : max(0, (int) $raw);
    }

    /** 이 알림이 차량 스코프형인가. */
    public static function isScoped(string $code): bool
    {
        return in_array($code, self::SCOPED_CODES, true);
    }

    /** 역할 선택형 알림인가 (DEFAULT_ROLES 에 있으면). */
    public static function isBroadcast(string $code): bool
    {
        return isset(self::DEFAULT_ROLES[$code]);
    }

    /**
     * 이 알림의 현재 수신자 토큰 (회사별). 미설정 = 기본값 / 명시 저장 = 그 값(빈=아무도 안 받음).
     *
     * 🔀 2026-09-12 — 역할 키뿐 아니라 **`user:{id}`(개별 지정)**·전화번호도 들어올 수 있다.
     *    해석은 `resolveTarget()`(번호) / `tokenTargets()`(스코프) 두 곳이 단일 출처다.
     *    🚫 호출부에서 `in_array('영업', …)` 처럼 **역할 이름을 직접 확인하는 코드**를 새로 만들지 말 것 —
     *       개별 지정으로 바꾸는 순간 그 판정이 조용히 false 가 된다. 기존 2곳은 그게 의도다(전체일 때만).
     *
     * @return string[] 토큰 배열 (역할 key | `user:{id}` | 전화번호)
     */
    public static function selectedRoles(string $code): array
    {
        // 🔁 링크 후속본(v2)은 **구 코드의 수신자 설정을 그대로 쓴다** — jin 이 구 코드 행에서 고른
        //    역할·개별 지정(`user:{id}`)이 승인 순간 그대로 이어져야 한다. v2 행에 따로 저장하면
        //    「체크했는데 안 온다」(§8 #60)가 된다. 저장(`saveRoles`)도 같은 키다.
        $code = AlimtalkTemplates::baseCode($code);
        $set = Setting::companyTemplateSet();
        $raw = Setting::get("alimtalk_roles_{$code}_{$set}", '__unset__');
        if ($raw === '__unset__') {
            return self::DEFAULT_ROLES[$code] ?? [];
        }

        return collect(explode(',', (string) $raw))->map(fn ($g) => trim($g))->filter()->unique()->values()->all();
    }

    // ── 시각 규칙 라우팅 (jin 2026-08-11, board 요청 신호) ────────────────────────────────
    //
    // jin: "평시엔 알림톡이 없지만 지정한 담당자 1~2명은 알림톡을 받는거지. 그 알림톡은 시간대를
    //       지정할 수 있거나 요일을 지정할 수 있고.. 하이브리드적인?"
    //
    // 🧭 **"17:30 이후엔 대표" 를 예외 분기로 박지 않는다.** 규칙 테이블 한 장으로 두면 그게
    //    예외가 아니라 규칙의 자연스러운 결과가 되고, 시간대를 바꿀 때 코드를 안 고쳐도 된다.

    /** 시각 규칙으로 수신자가 갈리는 알림 — 역할 체크박스 대신 규칙 편집기를 쓴다. */
    public const TIME_RULE_CODES = ['erp_board_request'];

    /**
     * 규칙 미설정 시 기본값. 인계문서 §5-1 표 그대로.
     *   `to`    = 콤마 구분. BROADCAST_GROUPS 키(역할) 또는 전화번호를 직접 적어도 된다.
     *   `days`  = ISO 요일(월=1 … 일=7).
     *   `from`/`till` = 'HH:MM'. **till < from 이면 자정을 넘긴 구간**(17:30–09:00).
     *                   두 행으로 쪼개는 것보다 설정 실수가 적다.
     */
    public const DEFAULT_TIME_RULES = [
        ['to' => '관리,manager', 'days' => [1, 2, 3, 4, 5], 'from' => '09:00', 'till' => '17:30'],
        ['to' => 'admin', 'days' => [1, 2, 3, 4, 5], 'from' => '17:30', 'till' => '09:00'],
        ['to' => 'admin', 'days' => [6, 7], 'from' => '00:00', 'till' => '24:00'],
    ];

    /**
     * 규칙의 수신자 토큰이 쓸 수 있는 값인가 — **역할 키** 또는 **전화번호**.
     *
     * ⚠️ 이 검사가 없으면 오타가 **조용한 사고**가 된다. `관리자`(→`관리`) 처럼 잘못 적으면
     *    역할 키가 아니라 **전화번호로 간주**돼 수신자 1명으로 잡히고, 그 바람에
     *    "매칭 0명 → 대표 폴백" 도 안 걸린다. 결과: 아무에게도 안 가는데 화면엔 1명으로 보인다.
     */
    public static function isValidTarget(string $target): bool
    {
        $target = trim($target);

        return isset(self::BROADCAST_GROUPS[$target])
            || $target === self::APPROVAL_LINE
            || self::userIdOf($target) !== null
            || strlen(preg_replace('/[^0-9]/', '', $target) ?? '') >= 8;   // 전화번호로 볼 최소 자릿수
    }

    /**
     * `user:12` 토큰이면 그 id — 아니면 null. (2026-09-12 신설)
     *
     * 🔑 **번호를 적어 두지 않고 사람을 가리키는 이유** — 번호를 박아 두면 그 사람이 퇴사해
     *    계정이 없어져도 **계속 발송된다**. id 로 가리키면 계정이 사라진 순간 자동으로 빠진다.
     */
    public static function userIdOf(string $target): ?int
    {
        return preg_match('/^user:(\d+)$/', trim($target), $m) ? (int) $m[1] : null;
    }

    /** 수신자 토큰을 실제 번호로 — 역할이면 그 그룹 전원, `user:12` 면 그 사람, 번호면 그대로. */
    private static function resolveTarget(string $target): array
    {
        $target = trim($target);
        if (! self::isValidTarget($target)) {
            return [];
        }
        if (isset(self::BROADCAST_GROUPS[$target])) {
            return self::groupPhones($target);
        }
        if ($target === self::APPROVAL_LINE) {
            return [];   // 배치마다 다르다 — SettlementPayoutBatch::payoutNoticePhones() 가 채운다
        }
        if (($id = self::userIdOf($target)) !== null) {
            // 번호가 비어 있으면 빈 배열 — 화면의 ⚠️ 표시와 같은 판정이다(조용히 빠지지 않게).
            $phone = trim((string) (User::query()->whereKey($id)->value('phone') ?? ''));

            return $phone === '' ? [] : [$phone];
        }

        return [$target];
    }

    /**
     * 이 수신자 문구(`관리,manager`)가 지금 몇 명인가 — 화면이 오타를 **즉시** 보게 한다.
     * 0명으로 뜨면 잘못 적었거나 그 역할에 전화번호가 없다는 뜻이다.
     */
    public static function countTargets(string $to): int
    {
        $phones = [];
        foreach (explode(',', $to) as $t) {
            $phones = array_merge($phones, self::resolveTarget($t));
        }

        return count(array_unique(array_filter(array_map('trim', $phones))));
    }

    /** 이 알림이 시각 규칙형인가. */
    public static function isTimeRouted(string $code): bool
    {
        return in_array($code, self::TIME_RULE_CODES, true);
    }

    /** 저장된 규칙(회사별). 미설정·깨진 JSON 이면 기본값. */
    public static function timeRules(string $code): array
    {
        $set = Setting::companyTemplateSet();
        $raw = (string) (Setting::get("alimtalk_timerules_{$code}_{$set}", '') ?: '');
        if (trim($raw) === '') {
            return self::DEFAULT_TIME_RULES;
        }

        $rules = json_decode($raw, true);

        // ⚠️ 깨진 설정으로 **아무도 안 받는 상태**가 되는 게 최악이다(조용히 0명 = 카톡보다 나쁨).
        //    파싱 실패나 빈 배열이면 기본값으로 되돌린다.
        return is_array($rules) && $rules !== [] ? $rules : self::DEFAULT_TIME_RULES;
    }

    /**
     * 해마다 날짜가 같은 **양력 고정 공휴일** — 코드에 내장한다(jin 2026-08-11).
     *
     * ⚠️ 이건 **바닥(fallback)** 이지 주 출처가 아니다. 주 출처 = `KoreanHolidayService`(자동 수집)로,
     *    음력 공휴일·대체공휴일·임시공휴일·선거일까지 전부 가져온다. 여기 목록은 API 키가 없거나
     *    수집이 실패했을 때 **최소한 이 8일은 지켜지게** 하려고 남긴다.
     *
     * @var array<string, string> 'MM-DD' => 이름
     */
    public const FIXED_HOLIDAYS = [
        '01-01' => '신정',
        '03-01' => '삼일절',
        '05-05' => '어린이날',
        '06-06' => '현충일',
        '08-15' => '광복절',
        '10-03' => '개천절',
        '10-09' => '한글날',
        '12-25' => '성탄절',
    ];

    /**
     * 이 날이 공휴일인가 — **고정 공휴일 + 회사별 수기 등록분**.
     * 공휴일이면 요일 판정이 일요일로 바뀐다(주말과 동일 취급, jin 확정).
     */
    public static function isHoliday(\DateTimeInterface $date): bool
    {
        $ymd = $date->format('Y-m-d');

        // 세 출처의 **합집합**. 하나가 비어도 나머지가 받친다 — 빠뜨리는 쪽이 사고이므로 넓게 잡는다.
        //   ① 자동 수집(한국천문연구원) — 음력·대체·임시공휴일·선거일까지 여기서 온다
        //   ② 내장 고정 공휴일        — API 미설정·장애 시의 바닥
        //   ③ 회사 수기 등록          — 창립기념일·단체휴가 등 공휴일이 아닌 휴무일
        return isset(KoreanHolidayService::cached((int) $date->format('Y'))[$ymd])
            || isset(self::FIXED_HOLIDAYS[$date->format('m-d')])
            || in_array($ymd, self::holidays(), true);
    }

    /**
     * **수기 등록** 휴무일(회사별) — 'YYYY-MM-DD' 를 줄바꿈·콤마로 구분.
     *
     * 자동 수집이 켜져 있으면 여기 적을 것은 **공휴일이 아닌 회사 휴무일**뿐이다
     * (창립기념일·단체휴가 등). 공휴일을 또 적어도 무해하다(합집합).
     *
     * @return array<int, string>
     */
    public static function holidays(): array
    {
        $set = Setting::companyTemplateSet();
        $raw = (string) (Setting::get("alimtalk_holidays_{$set}", '') ?: '');

        return collect(preg_split('/[\s,]+/', $raw))
            ->map(fn ($d) => trim((string) $d))
            ->filter(fn ($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1)
            ->unique()->values()->all();
    }

    /**
     * 시각 규칙 수신자 — **현재 시각에 매칭되는 모든 행**의 수신자 합집합.
     *
     * ⚠️ **공휴일은 일요일(7)로 취급한다** (jin: "공휴일 = 주말과 동일 취급").
     *    행마다 '공휴일 포함' 체크를 두는 대신 요일을 갈아끼우면, "토·일 종일 대표" 한 줄이
     *    공휴일까지 자동으로 덮고 "월~금 담당자" 줄은 자동으로 빠진다 — 설정 실수가 줄어든다.
     *    공휴일 판정 = 고정 공휴일(내장) + 수기 등록분. `self::isHoliday()`.
     * ⚠️ **매칭 0명이면 대표에게 강제 발송한다.** 조용히 0명에게 가는 게 최악이다.
     *
     * 🔀 2026-09-12 (jin) — `$type`(신호 종류)을 받는다. 계약금과 매입잔금의 수신자를 다르게
     *    가져가려는 것인데, board 요청 3종이 **템플릿 하나를 공유**해서 코드만으로는 못 가른다.
     *    ⇒ 규칙 행의 `types` 로 가른다. **null 이거나 빈 배열이면 전 신호에 적용**(하위호환).
     */
    public static function forTimeRules(string $code, ?\DateTimeInterface $at = null, ?string $type = null): array
    {
        // 👔 **대표 직행 신호는 표를 아예 안 본다** (jin 2026-09-17).
        //    「대표 번호는 한 곳에서만 관리」(jin 결정)라 `admins()` 를 그대로 쓴다 — 기능설정의
        //    대표 번호 override 가 이미 그 한 곳이다.
        //    🚫 시각 규칙 행으로 처리하지 않은 이유: 기존 행들은 `types` 가 비어 **전 신호에 적용**된다
        //       (하위호환). 그 표에 이 신호를 얹으면 평일 낮엔 「담당자」 행이 걸려 **대표에게 안 가는**
        //       정반대 결과가 되고, 반대로 요일을 넓히면 기존 3종이 평일에도 대표에게 가기 시작한다.
        if (self::isCeoDirect($type)) {
            return self::ceoDirectEnabled($type) ? self::admins() : [];
        }

        $phones = [];
        foreach (self::matchingRules($code, $at, $type) as $rule) {
            foreach (explode(',', (string) ($rule['to'] ?? '')) as $target) {
                // 역할 그룹이면 그 그룹 사용자 번호, 번호면 그대로. **잘못된 토큰은 버린다** —
                // 남겨두면 "수신자는 있는데 아무에게도 안 가는" 상태가 되고 대표 폴백도 안 걸린다.
                $phones = array_merge($phones, self::resolveTarget($target));
            }
        }

        $phones = collect($phones)->map(fn ($p) => trim((string) $p))->filter()->unique()->values()->all();

        return $phones !== [] ? $phones : self::admins();
    }

    /**
     * 👔 **대표 직행 신호** — 시각·요일을 안 보고 대표(`admins()`)에게만 간다 (jin 2026-09-17).
     *
     * ⚠️ 문자열을 쓰지 않고 모델 상수를 가리킨다 — 두 곳에 적으면 오타가 **조용히** 「직행 아님」이 된다.
     *    가드 = `BoardCeoDepositTest::test_ceo_direct_list_matches_the_model_constant`.
     */
    public const CEO_DIRECT_TYPES = [BoardRequest::TYPE_PURCHASE_DEPOSIT_CEO];

    /**
     * 대표 번호가 **기능설정 override 로 직접 지정**돼 있나 — 화면 안내를 사실에 맞추는 단일 판정.
     *
     * ⚠️ `alimtalk_recipients_admin_{set}` 는 **쓰는 UI 가 없다**(코드가 읽기만 한다. 넣으려면 DB 직접).
     *    그래서 실무의 실질 출처는 **사용자관리의 최고관리자(`permission='admin'`) 휴대폰번호**다.
     *    실측 2026-09-17 heymanerp: override 0건 · 최고관리자 1명(번호 있음).
     *    🚫 안내 문구에 「기능설정에서 바꾸세요」라고 쓰지 말 것 — **없는 화면을 가리키게 된다**(jin 지적).
     */
    public static function adminOverrideSet(): bool
    {
        return self::override('admin') !== null;
    }

    public static function isCeoDirect(?string $type): bool
    {
        return $type !== null && in_array($type, self::CEO_DIRECT_TYPES, true);
    }

    /**
     * 그 신호의 알림톡을 보낼지 — 「알림톡 안내」 화면의 체크 1개 (기본 ON).
     *
     * ⚠️ 끄면 **알림톡만** 안 간다. 요청 행·뱃지·할일은 그대로 남는다 — 돈 요청을 화면에서까지
     *    없애면 board 가 누른 버튼이 어디에도 안 보이게 된다.
     */
    public static function ceoDirectEnabled(?string $type): bool
    {
        if ($type === null) {
            return false;
        }
        $set = Setting::companyTemplateSet();

        return (string) Setting::get("alimtalk_ceo_direct_{$type}_{$set}", '1') !== '0';
    }

    /**
     * 지금(또는 지정 시각)에 걸리는 규칙 행들 — 발송과 화면이 **같은 판정**을 쓰게 하는 단일 지점.
     *
     * ⚠️ **요일은 "그 시각의 요일"로 본다.** 자정을 넘긴 구간(17:30~09:00)은 시작 요일이 아니라
     *    **끝나는 쪽 요일에도 체크가 있어야** 그 새벽이 덮인다. 예: 월요일 새벽 02:00 은 일요일 밤의
     *    연장이지만 요일은 **월**이라, 「월~금 17:30~익일 09:00」 행이 잡는다(주말 행이 아니다).
     *    그래서 기본값의 야간 행은 월~금 다섯 개가 다 켜져 있다 — 하나라도 빼면 그 새벽이 빈다.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function matchingRules(string $code, ?\DateTimeInterface $at = null, ?string $type = null): array
    {
        $now = $at ? Carbon::instance($at) : now();
        $dow = self::isHoliday($now) ? 7 : (int) $now->isoWeekday();
        $mins = $now->hour * 60 + $now->minute;

        return array_values(array_filter(
            self::timeRules($code),
            fn (array $rule) => self::ruleMatches($rule, $dow, $mins, $type),
        ));
    }

    /**
     * 규칙 행이 이 신호(type)에 적용되는가 — **표시와 발송이 같은 판정을 쓰게** 하는 단일 지점.
     *
     * 🔑 `types` 가 없거나 비어 있으면 **전 신호에 적용**한다. 이 폴백이 하위호환의 전부다 —
     *    2026-09-12 이전에 저장된 규칙과 `DEFAULT_TIME_RULES` 에는 이 키가 없다.
     *    ⚠️ 「빈 배열 = 아무 신호에도 안 감」으로 바꾸지 말 것. 배포 순간 기존 설정이 전부 죽는다.
     */
    public static function ruleCoversType(array $rule, ?string $type): bool
    {
        if ($type === null) {
            return true;
        }
        $types = array_values(array_filter(array_map('strval', (array) ($rule['types'] ?? []))));

        return $types === [] || in_array($type, $types, true);
    }

    /**
     * 규칙 한 행이 지금 걸려 있는가 — **저장 전 편집 중인 행**에도 쓸 수 있게 공개한다.
     * 화면이 자체 판정을 만들지 않고 이걸 부르므로 발송과 표시가 갈리지 않는다.
     */
    public static function ruleAppliesNow(array $rule, ?\DateTimeInterface $at = null): bool
    {
        $now = $at ? Carbon::instance($at) : now();
        $dow = self::isHoliday($now) ? 7 : (int) $now->isoWeekday();

        return self::ruleMatches($rule, $dow, $now->hour * 60 + $now->minute);
    }

    /** 한 규칙 행이 지금 시각에 걸리는가. till < from 이면 자정 넘김 구간. */
    private static function ruleMatches(array $rule, int $dow, int $mins, ?string $type = null): bool
    {
        if (($rule['active'] ?? true) === false) {
            return false;
        }
        if (! self::ruleCoversType($rule, $type)) {
            return false;
        }
        $days = array_map('intval', (array) ($rule['days'] ?? []));
        if (! in_array($dow, $days, true)) {
            return false;
        }

        $from = self::minutes((string) ($rule['from'] ?? '00:00'));
        $till = self::minutes((string) ($rule['till'] ?? '24:00'));

        return $till > $from
            ? ($mins >= $from && $mins < $till)
            : ($mins >= $from || $mins < $till);   // 자정 넘김
    }

    /** 'HH:MM' → 자정부터의 분. '24:00' = 1440(하루 끝). */
    private static function minutes(string $hhmm): int
    {
        [$h, $m] = array_pad(array_map('intval', explode(':', $hhmm)), 2, 0);

        return max(0, min(1440, $h * 60 + $m));
    }

    /** 브로드캐스트형 알림 수신자 번호 — 선택된 역할 그룹 사용자 phone (중복 제거). */
    public static function forBroadcast(string $code): array
    {
        $phones = [];
        // 🔀 2026-09-12 — 저장값이 역할 키만이 아니라 `user:{id}`(개별 지정)일 수도 있다.
        //    resolveTarget 이 셋(역할·사람·번호)을 다 안다 — 여기서 분기하면 갈린다.
        foreach (self::selectedRoles($code) as $token) {
            $phones = array_merge($phones, self::resolveTarget($token));
        }

        return collect($phones)->map(fn ($p) => trim((string) $p))->filter()->unique()->values()->all();
    }

    /**
     * 토큰 하나가 가리키는 **(사용자, 역할그룹)** 쌍들 — 스코프 발송이 쓰는 단일 출처 (2026-09-12).
     *
     * 역할 키면 그 그룹 전원. `user:{id}` 면 그 사람 하나인데, **그 사람이 속한 역할마다** 한 쌍씩 낸다 —
     * 단계별 확대(며칠째부터)가 역할 단위라, 개별로 골라도 그 사람 역할의 기준을 그대로 따라야 한다.
     * 어느 역할에도 안 걸리는 계정(레거시 role='전체' 등)은 빈 배열 — 애초에 피커에도 안 뜬다.
     *
     * @return array<int, array{0: User, 1: string}>
     */
    private static function tokenTargets(string $token): array
    {
        if (isset(self::BROADCAST_GROUPS[$token])) {
            return self::groupUsers($token)->map(fn (User $u) => [$u, $token])->all();
        }
        $id = self::userIdOf($token);
        if ($id === null) {
            return [];   // 직접 적은 번호는 차량 스코프를 못 매긴다 — 스코프형에서는 제외된다
        }
        $user = User::query()->whereKey($id)->first();
        if (! $user) {
            return [];   // 퇴사(계정 삭제) → 자동으로 빠진다
        }
        $out = [];
        foreach (array_keys(self::BROADCAST_GROUPS) as $g) {
            $q = self::groupQuery($g);
            if ($q && (clone $q)->whereKey($user->getKey())->exists()) {
                $out[] = [$user, $g];
            }
        }

        return $out;
    }

    /** 한 역할 그룹의 (전화 있는) 사용자 번호. */
    private static function groupPhones(string $group): array
    {
        $q = self::groupQuery($group);

        return $q ? self::phones($q) : [];
    }

    /**
     * 이 사용자를 수신자로 고를 수 있나 — **어느 역할 그룹에든 속해야** 한다 (2026-09-12).
     *
     * 저장 검증용. 피커에 뜨지 않는 계정(레거시 `role='전체'` 등)이 토큰으로 들어오면 영영 안 걸리는
     * 수신자가 되므로 저장 단계에서 버린다. 클라이언트 주입 방어도 겸한다(§8 #26).
     */
    public static function userIsPickable(int $id): bool
    {
        foreach (array_keys(self::BROADCAST_GROUPS) as $g) {
            $q = self::groupQuery($g);
            if ($q && (clone $q)->whereKey($id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * 역할 그룹의 사람들 — **수신자 피커 전용**(2026-09-12).
     *
     * 🚨 `phone` 이 비어 있어도 **버리지 않고 그대로 돌려준다.** 화면이 `⚠️ 번호 없음` 을 보여줘야
     *    「관리 3명 중 2명만 받는다」가 눈에 띈다. 발송 경로는 `users.phone` 만 보므로(폴백 없음)
     *    번호 없는 사람은 실제로 안 받는다 — 그 사실을 **숨기지 않는 것**이 이 메서드의 목적이다.
     *
     * @return array<int, array{id:int, name:string, phone:string}>
     */
    public static function groupMembers(string $group): array
    {
        return self::groupUsers($group)
            ->map(fn (User $u) => [
                'id' => (int) $u->id,
                'name' => (string) ($u->name ?: $u->email),
                'phone' => trim((string) ($u->phone ?? '')),
            ])
            ->sortBy('name')
            ->values()
            ->all();
    }

    /**
     * 한 역할 그룹의 사용자 — 전화 유무는 호출자가 거른다(폴백을 쓰기 위해).
     *
     * @return Collection<int, User>
     */
    private static function groupUsers(string $group): Collection
    {
        $q = self::groupQuery($group);

        return $q ? $q->get() : collect();
    }

    /** 역할 그룹 → 사용자 쿼리 단일 출처. */
    private static function groupQuery(string $group)
    {
        $query = match ($group) {
            'admin' => User::query()->where('permission', 'admin')->where('is_viewer', false),   // 👁️ 뷰어(읽기 전용)는 대표 알림을 받지 않는다
            'manager' => User::query()->where('permission', 'manager'),
            'super' => User::query()->where('permission', 'super'),
            '관리' => User::query()->where('permission', 'user')->where('role', '관리'),
            '영업' => User::query()->where('permission', 'user')->where('role', '영업'),
            '수출통관' => User::query()->where('permission', 'user')->where('role', '수출통관'),
            '재무' => User::query()->where('permission', 'user')->where('role', '재무'),
            default => null,
        };
        if ($query === null) {
            return [];
        }
        // super 는 'super' 그룹을 직접 고른 경우에만 받는다 — 다른 그룹(role='관리' 겸직 등)으로
        // 딸려 들어오면 안 된다(2026-07-08 대표 오수신 fix 와 같은 취지).
        if ($group !== 'super') {
            $query->whereNotIn('permission', ['super']);
        }

        return $query;
    }

    /**
     * 🎯 **체크박스는 「받을지」, 역할은 「무엇을 받을지」** (jin 2026-08-24).
     *
     * 이전에는 두 갈래가 섞여 있었다 — 역할 체크는 **그룹 전원에게 전량**을 뿌리고,
     * 담당자 발송은 **코드에 박혀** 화면에 안 보였다. 그래서 화면만 보고 「영업이 안 받네」 하고
     * 체크하면, 자동 발송과 겹쳐 **중복 + 남의 차 유출**이 났다(2026-08-24 보증금독촉 실사고).
     * 이제 스위치는 체크박스 하나뿐이고, 범위는 `User::canScopeVehicle()` 이 정한다:
     *   admin·업무관리자·수출통관·재무 = 전체 / 관리 = 본인 팀(+위임) / 영업 = 본인 담당
     *
     * ⚠️ 담당자 없는 차량은 영업·관리 스코프에 안 들어간다 — 그대로 두면 **조용히 아무도 안 받는다**.
     *    admin·업무관리자가 `canScopeVehicle()` 에서 항상 true 라 그 몫이 자동으로 덮인다.
     *    ⇒ 그 두 그룹이 **하나도 안 켜져 있으면** 누락이 생길 수 있다(§안내 화면에서 확인).
     * ⚠️ 전화는 `users.phone` 우선, 비면 `salesmen.phone` 폴백 — 구 픽업 발송이 후자를 썼다.
     *    heymanerp 는 8명 전부 동일(2026-08-24 실측)이지만 회사별로 갈릴 수 있다.
     *
     * @param  iterable<Vehicle>  $vehicles
     * @return array<string, Collection<int, Vehicle>> [전화 => 그 사람이 볼 수 있는 차량들]
     */
    public static function scopedFor(string $code, iterable $vehicles): array
    {
        return self::scopedForTiered($code, $vehicles, fn () => true);
    }

    /**
     * 역할마다 **다른 차량 집합**을 주는 스코프 해석 — 단계별 확대용 (jin 2026-09-07).
     *
     * @param  callable(string, Vehicle): bool  $eligible  (역할그룹, 차량) → 그 역할이 이 차를 받나
     *
     * 🔑 **한 사람이 여러 역할에 걸리는 경우가 정상이다** — 운영 최고관리자는 permission='admin' 이면서
     *    role='관리' 를 겸한다. 티어별로 따로 보내면 같은 사람에게 두 통이 간다. 아래 합집합이 그걸 막고,
     *    **더 이른 티어에서 이미 받은 차량**과 늦은 티어의 차량이 한 통으로 합쳐진다.
     */
    public static function scopedForTiered(string $code, iterable $vehicles, callable $eligible): array
    {
        $rows = collect($vehicles)->filter()->values();
        if ($rows->isEmpty()) {
            return [];
        }

        /** @var array<string, Collection<int, Vehicle>> $out */
        $out = [];
        foreach (self::selectedRoles($code) as $token) {
            // 🔀 2026-09-12 — 역할 키든 `user:{id}`(개별 지정)든 여기서 (사람, 역할) 쌍으로 펼친다.
            //    개별로 골라도 **그 사람 역할의 단계·자격 판정**을 그대로 탄다.
            foreach (self::tokenTargets($token) as [$user, $group]) {
                $phone = self::userPhone($user);
                if ($phone === '') {
                    continue;
                }
                $mine = $rows
                    ->filter(fn (Vehicle $v) => $user->canScopeVehicle($v) && $eligible($group, $v))
                    ->values();
                if ($mine->isEmpty()) {
                    continue;
                }
                // 한 사람이 두 그룹에 걸릴 수 있다(예: role='관리' 이면서 업무관리자) — 합집합.
                $out[$phone] = isset($out[$phone])
                    ? $out[$phone]->concat($mine)->unique('id')->values()
                    : $mine;
            }
        }

        // 🚨 **ERP 계정 없는 영업담당자** — `salesmen` 행만 있고 `users` 가 없는 사람이 있다.
        //    역할 그룹은 User 를 도는 구조라 이 사람들이 통째로 빠진다(구 픽업 발송은 salesmen.phone 을
        //    직접 읽어서 받고 있었다). 그대로 두면 **새 영업을 계정 없이 추가한 날부터 조용히 끊긴다**.
        //    체크박스 안에 있으므로 숨은 경로가 아니다 — '영업' 을 켰을 때만 동작한다.
        //
        // ⚠️ **개별 지정(2026-09-12)에는 일부러 안 붙인다.** 「영업 중 이 사람들만」을 고른 순간
        //    계정 없는 영업담당자는 **고를 수 있는 대상이 아니다**(users 행이 없어 목록에 안 뜬다).
        //    그래도 끼워 넣으면 「고른 적 없는 사람이 받는」 상태가 된다. 그래서 조건은 **역할 전체**일 때만.
        //    화면이 이 차이를 적어 준다(alimtalk_catalog.rule_sales_orphan_hint).
        if (in_array('영업', self::selectedRoles($code), true)) {
            $orphans = Salesman::query()->sales()   // 검차직원(계정 없음) 제외 — 월정산 v3
                ->whereNull('user_id')
                ->whereNotNull('phone')->where('phone', '!=', '')
                ->pluck('phone', 'id');
            foreach ($orphans as $salesmanId => $phone) {
                $mine = $rows->where('salesman_id', $salesmanId)
                    ->filter(fn (Vehicle $v) => $eligible('영업', $v))
                    ->values();
                if ($mine->isEmpty()) {
                    continue;
                }
                $phone = trim((string) $phone);
                $out[$phone] = isset($out[$phone])
                    ? $out[$phone]->concat($mine)->unique('id')->values()
                    : $mine;
            }
        }

        return $out;
    }

    /** 알림톡 수신 번호 — users.phone 우선, 비면 연결된 salesmen.phone. */
    private static function userPhone(User $user): string
    {
        $p = trim((string) $user->phone);

        return $p !== '' ? $p : trim((string) ($user->salesman?->phone ?? ''));
    }

    /** 대표(회사 최고관리자) 번호들. */
    public static function admins(): array
    {
        return self::override('admin') ?? self::phones(
            User::query()->where('permission', 'admin')->where('is_viewer', false)
        );
    }

    /**
     * 관리 알림 수신자 — role='관리'(rank1) + 업무관리자(permission='manager', rank2).
     * (jin 2026-07-07: 업무관리자도 대표에 준하는 운영 권한이라 관리 6종 알림을 함께 받는다.)
     * ⚠️ 대표(admin)·super 는 제외 — 대표는 요약(admins())만, super(진)는 업무알림 제외.
     *    (jin 2026-07-08: 최고관리자가 role='관리'도 겸해 관리 알림을 오수신하던 버그 fix.)
     */
    public static function managers(): array
    {
        return self::override('manager') ?? self::phones(
            User::query()
                ->where(fn ($q) => $q->where('role', '관리')->orWhere('permission', 'manager'))
                ->whereNotIn('permission', ['admin', 'super'])
        );
    }

    // financeConfirmers() 제거 (2026-07-30) — 유일한 호출처였던 보증금 선지급 알림이
    // 승인 사다리와 함께 폐기돼 호출처 0인 죽은 코드로 남아 있었다.

    /**
     * 월정산 정산지급 승인 사다리 — 특정 계단(current_level)의 승인자 번호.
     * level 2 = 업무관리자(manager) / level 3 = 대표(admin). super(4)는 업무알림 제외.
     */
    public static function payoutApprovers(int $level): array
    {
        return match ($level) {
            2 => self::phones(User::query()->where('permission', 'manager')),
            3 => self::phones(User::query()->where('permission', 'admin')),
            default => [],
        };
    }

    /**
     * 승인 사다리 계단별 승인자 User 목록(전화 있는 사람만) — 정산 승인 알림톡 버튼을
     * 사용자별 서명 링크로 바인딩하려고 phone 이 아닌 User 를 반환.
     *
     * @return Collection<int, User>
     */
    public static function payoutApproverUsers(int $level): Collection
    {
        $query = match ($level) {
            2 => User::query()->where('permission', 'manager'),
            3 => User::query()->where('permission', 'admin'),
            default => null,
        };
        if ($query === null) {
            return collect();
        }

        return $query->whereNotNull('phone')->where('phone', '!=', '')->get();
    }

    /** phone 있는 사용자만 뽑아 중복 제거. */
    private static function phones($query): array
    {
        return $query->whereNotNull('phone')->where('phone', '!=', '')
            ->pluck('phone')->map(fn ($p) => trim((string) $p))
            ->filter()->unique()->values()->all();
    }

    /** 회사(set)별 기능설정 override — 콤마 구분 번호. 없으면 null(역할기반 fallback). */
    private static function override(string $group): ?array
    {
        $set = Setting::companyTemplateSet();
        $raw = (string) (Setting::get("alimtalk_recipients_{$group}_{$set}", '') ?: '');
        if (trim($raw) === '') {
            return null;
        }

        return collect(explode(',', $raw))
            ->map(fn ($p) => trim($p))->filter()->unique()->values()->all();
    }
}
