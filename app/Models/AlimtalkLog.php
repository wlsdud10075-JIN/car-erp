<?php

namespace App\Models;

use App\Support\BizmResultCodes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 카카오 알림톡(BizM) 발송 감사 로그 — 어떤 템플릿을·누구에게·언제 보냈고 성공/실패/도달했는지.
 *
 * status: sent(발송 접수 성공, msgid 있음) / failed(BizM 오류·예외) / skipped(게이트 off·미설정 등 발송 안 함).
 * report_status: delivered(실제 도달) / undelivered(미도달) / null(미확인) — alimtalk:poll-report 가 채움.
 *   🔀 2026-10-27 (jin) — 알림톡이 실패해 **대체문자가 성공(M000)** 한 건도 delivered 다(받는 사람에겐 도달했다).
 *   「알림톡은 실패했다」는 report_raw.originMessage 에 남고 smsFallbackLabel() 이 로그 사유 칸에 회색으로 보여 준다.
 *   ⚠️ status=sent 은 "BizM 접수 성공"까지만 의미. 실제 카톡 도달은 report_status 로만 확정된다.
 * vehicle_id·user_id 는 트리거 맥락이 있으면 채우고, 없으면(일일요약 등) null.
 */
class AlimtalkLog extends Model
{
    protected $fillable = [
        'vehicle_id', 'user_id', 'template_code', 'phone',
        'message', 'msgid', 'status', 'error',
        'report_status', 'report_checked_at', 'report_raw',
        'acknowledged_at', 'acknowledged_by',
    ];

    protected $casts = [
        'report_checked_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'report_raw' => 'array',
    ];

    /**
     * 내부 skip 사유 코드 → 한글 (2026-07-31).
     * error 컬럼은 로그 화면에 **원문 그대로** 찍히므로, 코드로 넣던 것들을 사람 말로 바꿔 보여준다.
     * (신규 코드는 처음부터 한글 문장으로 넣는다 — 여기 표는 옛 코드 호환용.)
     */
    private const SKIP_REASONS = [
        'disabled_or_unconfigured' => '알림톡이 꺼져 있거나 설정이 안 되어 있어 보내지 않음',
        'no_phone' => '수신자 전화번호가 없어 보내지 않음',
        'unknown_template' => '알 수 없는 템플릿이라 보내지 않음',
        'unconfigured' => 'BizM 계정 설정이 없어 보내지 않음',
        'no_test_tmplid' => '테스트용 템플릿 ID가 없어 보내지 않음',
    ];

    /**
     * 로그 화면에 보여줄 사유 — 영문 코드를 한글로, BizM 오류는 코드 + 뜻으로.
     * 매핑이 없으면 원문 그대로(진단 정보를 삼키지 않는다).
     */
    public function errorLabel(): ?string
    {
        $raw = $this->error;
        // 발송된 행의 error 칸은 사유가 아니라 「자동 재발송으로 갔다」는 메모다(retryNote) — 빨간 사유로 보이지 않게.
        if ($raw === null || $raw === '' || $this->status === 'sent') {
            return null;
        }
        if (isset(self::SKIP_REASONS[$raw])) {
            return self::SKIP_REASONS[$raw];
        }
        // BizM 에 닿지 못한 실패(cURL · 5xx) — 영문 원문 대신 사람 말로. 원문은 칸에 마우스를 올리면 보인다(title).
        if ($connection = self::connectionReason($raw)) {
            return $connection.self::retrySuffix($raw);
        }
        // 'bizmsg fail — K140:InvalidItemSummaryDescriptionException — [{...}]' 형태에서 코드만 뽑아 설명 부착.
        if ($described = BizmResultCodes::describe($raw)) {
            return '발송 거부 '.$described;
        }

        return $raw;
    }

    /**
     * BizM 서버에 닿지 못한 실패를 한글로 (2026-12-01 jin «못 알아볼 영어로 남았다») — 해당 없으면 null.
     * 예: 'cURL error 28: SSL connection timeout (see https://curl.se/…)' → 「알림톡 서버(BizM) 연결 시간 초과」.
     */
    public static function connectionReason(?string $raw): ?string
    {
        $raw = (string) $raw;
        if (preg_match('/cURL error (\d+)/', $raw, $m)) {
            return match ((int) $m[1]) {
                28 => str_contains($raw, 'Operation timed out')
                    ? '알림톡 서버(BizM)가 응답하지 않음(시간 초과)'
                    : '알림톡 서버(BizM) 연결 시간 초과',
                6 => '알림톡 서버(BizM) 주소를 찾지 못함',
                7 => '알림톡 서버(BizM)에 연결하지 못함',
                35, 60 => '알림톡 서버(BizM) 보안 연결 실패',
                default => '알림톡 서버(BizM) 연결 오류(cURL '.$m[1].')',
            };
        }
        if (preg_match('/^HTTP (5\d\d)\b|status code (5\d\d)\b/', $raw, $m)) {
            return '알림톡 서버(BizM) 오류(HTTP '.($m[1] ?: $m[2]).')';
        }

        return null;
    }

    /** error 칸 끝에 붙은 자동 재발송 메모(「 — 자동 재발송 2회 실패(09:15)」·「 — 그 뒤 같은 알림이 발송됨」) — 없으면 빈 문자열. */
    private static function retrySuffix(string $raw): string
    {
        return preg_match('/ — (자동 재발송 \d+회 실패.*|그 뒤 같은 알림이 발송됨)$/u', $raw, $m) ? ' — '.$m[1] : '';
    }

    /** 🔁 처음엔 연결 문제로 실패했다가 자동 재발송으로 나간 건(2026-12-01) — 로그 화면 사유 칸(회색). */
    public function retryNote(): ?string
    {
        return $this->status === 'sent' && (string) $this->error !== '' ? $this->error : null;
    }

    /**
     * 미도달 사유 — 발송은 접수됐는데 결과조회(report)가 실패 코드를 준 건.
     * originMessage 가 있으면 알림톡이 실패해 대체문자로 넘어간 것이고, message 는 그 문자의 결과다.
     */
    public function reportLabel(): ?string
    {
        if ($this->report_status !== 'undelivered' || ! is_array($this->report_raw)) {
            return null;
        }
        $message = (string) ($this->report_raw['message'] ?? '');
        $origin = (string) ($this->report_raw['originMessage'] ?? '');
        $label = fn (string $raw) => BizmResultCodes::describe($raw) ?? $raw;

        if ($origin !== '') {
            return '알림톡 실패 '.$label($origin).($message !== '' ? ' · 대체문자 '.$label($message) : '');
        }

        return $message !== '' ? '미도달 '.$label($message) : null;
    }

    /**
     * 알림톡은 실패했지만 대체문자로 도달한 건(2026-10-27) — 「도달」이라 주의 목록엔 안 들지만,
     * 문자 요금이 나갔고 그 번호는 알림톡을 못 받는다는 사실은 로그에 남겨야 한다. 로그 화면 사유 칸(회색).
     */
    public function smsFallbackLabel(): ?string
    {
        if ($this->report_status !== 'delivered' || ! is_array($this->report_raw)) {
            return null;
        }
        $origin = (string) ($this->report_raw['originMessage'] ?? '');
        if ($origin === '') {
            return null;
        }

        return '알림톡 실패 '.(BizmResultCodes::describe($origin) ?? $origin).' → 문자로 도달';
    }

    /** 로그 화면 「사유」 칸 — 발송 거부·skip 사유가 먼저, 없으면 미도달 사유. */
    public function reasonLabel(): ?string
    {
        return $this->errorLabel() ?? $this->reportLabel();
    }

    /**
     * BizM /v2/sender/report 응답 1건을 도달 상태로 분류한다.
     *
     * @return string|null 'delivered' | 'undelivered' | null(미확정 — 재조회)
     *
     * code 는 "조회 성공 여부"이지 "발송 성공 여부"가 아니다(중요).
     *   - code != 'success' (예 E110:RequestMsgIdNotFound) → report 미준비/msgid 미발견 → 미확정(재조회).
     *   - code == 'success':
     *       · originMessage 존재 → 알림톡 실패(대체문자 전환 시점) → undelivered.
     *       · message 에 ':' 포함(M101:… E104:… 등 에러코드) → undelivered.
     *       · 순수 성공코드(K000/M000/R000 등, ':' 없음) → delivered.
     * (BizM 명세 예제 실측: 성공코드엔 ':' 가 없고 실패코드엔 항상 ':ErrorName' 이 붙는다.)
     */
    /**
     * 🔁 오늘 이미 처리됐나 — 09:10 따라잡기(`once_per_day`)의 중복 방지 키 = 코드 + 번호 + 차량(픽업형은 차량마다 1통).
     *   「처리됨」 = sent, 또는 토글 off 로 skipped(그걸 빼면 따라잡기마다 skipped 행이 또 쌓인다).
     *   failed 는 처리 안 된 것 — 따라잡기에서 한 번 더 간다. (2026-10-13)
     */
    public static function alreadyHandledToday(string $code, string $phone, ?int $vehicleId = null): bool
    {
        return static::query()
            ->where('template_code', $code)
            ->where('phone', $phone)
            ->when($vehicleId !== null, fn (Builder $q) => $q->where('vehicle_id', $vehicleId), fn (Builder $q) => $q->whereNull('vehicle_id'))
            ->whereDate('created_at', now()->toDateString())
            ->where(fn (Builder $q) => $q->where('status', 'sent')
                ->orWhere(fn (Builder $q2) => $q2->where('status', 'skipped')->where('error', 'disabled_or_unconfigured')))
            ->exists();
    }

    public static function classifyReport(?array $body): ?string
    {
        if (! is_array($body) || ($body['code'] ?? null) !== 'success') {
            return null;
        }

        $message = (string) ($body['message'] ?? '');
        $origin = (string) ($body['originMessage'] ?? '');

        if ($origin !== '') {
            // 알림톡 실패 → 대체문자 전환. 🔀 2026-10-27 (jin «문자 발송 성공이면 제외해야») — 문자가 성공(M000)이면 도달.
            return str_starts_with($message, 'M000') ? 'delivered' : 'undelivered';
        }
        if (str_contains($message, ':')) {
            return 'undelivered';
        }
        if ($message === '') {
            return null;   // 결과코드 없음 = 확정 불가
        }

        return 'delivered';
    }

    /** 관리자 주의 필요 — 발송 실패 또는 미도달인데 아직 확인(acknowledge) 안 한 건. 사이드바 배지/필터용. */
    public function scopeNeedsAttention(Builder $query): Builder
    {
        return $query->whereNull('acknowledged_at')
            ->where(fn ($q) => $q->where('status', 'failed')->orWhere('report_status', 'undelivered'));
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }
}
