<?php

namespace App\Services;

use App\Console\Commands\AlimtalkCapitalWeekly;
use App\Models\AlimtalkLog;
use App\Support\AlimtalkConfig;
use App\Support\AlimtalkTemplates;
use App\Support\AlimtalkTestVars;
use App\Support\ViewerGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 카카오 알림톡(BizM/스윗트래커) 발송 — 스윗트래커+비즈엠 게이트웨이 경유.
 *
 * ⚠️ fire-and-forget: 이 서비스는 호출측(차량 저장·정산 확정 훅 등)으로 **절대 예외를 던지지 않는다**.
 *    알림톡 실패(네트워크·미설정·BizM 오류)가 업무 저장을 깨면 안 되므로, 모든 결과를 AlimtalkLog 로만 남긴다.
 *    게이트(enabled)·미설정·개별 off 는 status='skipped' 로 기록하고 발송하지 않는다(배포 ≠ 작동, ScanTaskAlarms 패턴).
 *
 * BizM v2 발송: POST /v2/sender/send, 헤더 userid, 바디 = 배열[ {profile,tmplId,phn,msg,(title)} ].
 *   응답 배열의 msgid 를 성공 신호 겸 결과조회 키로 저장. (message_type='AT'·title 은 BizM v2 관례 —
 *   확정 코어 필드는 profile/tmplId/phn/msg, 나머지는 테스트 발송으로 검증 후 조정.)
 */
class BizmAlimtalkService
{
    private const SEND_URL = 'https://alimtalk-api.bizmsg.kr/v2/sender/send';

    private const REPORT_URL = 'https://alimtalk-api.bizmsg.kr/v2/sender/report';

    /**
     * 🔁 자동 재발송(2026-12-01 jin «알림 실패하면 재발송은 하게») — BizM 에 **닿지 못한** 실패(연결 시간 초과 · 5xx)만
     *    보낸 내용을 잠시 보관했다가 `alimtalk:retry-failed`(5분마다)가 그대로 다시 보낸다.
     *    배경: 12-01 09:00~09:03 BizM 연결 불가 — 정기 알림은 +10분 따라잡기로 갔지만 board 요청 접수 5건은 다시 갈 길이 없었다.
     *    🚫 로그의 본문으로 다시 만들지 않는다 — 로그 본문은 계좌가 가려져 있고 버튼·카드가 없다(§8 #128). 보관본은 암호화한다.
     *    BizM 이 거부한 실패(K101·K108 등)는 대상이 아니다 — 같은 반려를 다시 받을 뿐이다.
     */
    public const RETRY_MAX = 2;

    /** 처음 실패한 뒤 이 시간 안에서만 다시 보낸다(늦게 도착한 알림은 오히려 헷갈린다). */
    public const RETRY_WINDOW_MINUTES = 30;

    public function __construct(private AlimtalkConfig $config) {}

    public static function active(): self
    {
        return new self(AlimtalkConfig::active());
    }

    /**
     * 이 알림이 지금 실제로 나갈 수 있나 — 마스터 on + 계정 설정 + 개별 토글 on + tmplId (send() 안의 게이트와 같은 판정).
     * 🔇 2026-10-19 (jin) — 매일 도는 명령·정산 생성 훅은 **대상을 모으기 전에** 이걸 먼저 본다. 구: 꺼진 알림도 대상을
     *    전부 모아 사람×차마다 send() 를 불러 「건너뜀」 행만 쌓았다(ssancarerp 30일 21,821행 = 로그의 93%).
     *    버튼으로 한 번 보내는 알림(지급 결재·말소 안내 등)은 종전대로 send() 가 「건너뜀」을 남긴다 — 누른 사람이 왜 안 갔는지 봐야 한다.
     */
    public function canSend(string $code): bool
    {
        return $this->config->canSend($code);
    }

    /**
     * 알림톡 1건 발송.
     *
     * @param  string  $code  템플릿 코드(erp_*)
     * @param  string  $phone  수신 번호(하이픈 무관 — 숫자만 정규화)
     * @param  array  $vars  `#{변수}` 치환값 (예: ['차량번호' => '19더9065'])
     * @param  array  $context  ['vehicle_id'=>, 'user_id'=>] 로그 맥락(선택)
     * @param  array  $buttons  웹링크 버튼(선택) — [['name'=>'라벨','url'=>'https://...'], ...].
     *                          bizmsg 등록 버튼 스키마(ordering/name/linkType/linkMo/linkPc)로 자동 변환된다.
     * @return AlimtalkLog status: sent|failed|skipped
     */
    public function send(string $code, string $phone, array $vars = [], array $context = [], array $buttons = []): AlimtalkLog
    {
        ViewerGuard::deny();   // 👁️ 뷰어(읽기 전용)는 알림톡을 보내지 못한다 — 로그가 쓰이기 전에 실제 발송이 먼저 나간다

        $phone = $this->normalizePhone($phone);

        // 🚨 로컬 테스트 안전장치 (jin 2026-07-10) — local 환경에서 ALIMTALK_TEST_PHONE 설정 시 모든
        //   발송 수신자를 그 번호로 강제. 운영 크리덴셜을 로컬에서 쓰는 구조라, 로컬 테스트(시더·배치 등)가
        //   실수신자에게 실제 카톡을 보내는 사고를 원천 차단한다. ⚠️ production 은 절대 override 안 함.
        if (app()->environment('local')) {
            $override = preg_replace('/[^0-9]/', '', (string) config('services.alimtalk.test_phone', ''));
            if ($override !== '') {
                $phone = $override;
            }
        }
        $base = [
            'vehicle_id' => $context['vehicle_id'] ?? null,
            'user_id' => $context['user_id'] ?? null,
            'template_code' => $code,
            'phone' => $phone,
        ];

        if (! isset(AlimtalkTemplates::TEMPLATES[$code])) {
            return AlimtalkLog::create($base + ['status' => 'skipped', 'error' => 'unknown_template']);
        }
        if ($phone === '') {
            return AlimtalkLog::create($base + ['status' => 'skipped', 'error' => 'no_phone']);
        }
        // 🔁 하루 한 번(2026-10-13) — 09:00 일간 발송의 09:10 따라잡기용. 같은 코드·번호(·차량)로 오늘 이미
        //    sent 이거나 토글 off 로 skipped 됐으면 다시 보내지 않는다. failed 는 제외 → 따라잡기에서 한 번 더.
        //    🚫 로그를 남기지 않는다 — 따라잡기마다 수신자 수만큼 skipped 행이 쌓인다(ssancarerp 30일 skipped 15,662행).
        //    실측 배경: heymanerp 09-23 09:00 서버 정지로 일간 5종 결손, ssancarerp 10-01 09:00 BizM 타임아웃 17건.
        if (($context['once_per_day'] ?? false) && AlimtalkLog::alreadyHandledToday($code, $phone, $base['vehicle_id'])) {
            return new AlimtalkLog($base + ['status' => 'skipped', 'error' => '오늘 이미 발송됨 — 따라잡기 생략']);
        }
        if (! $this->config->canSend($code)) {
            // 🔇 꺼진 알림은 줄을 남기지 않는다 (jin 2026-12-03 «건너뜀은 쌓일 필요는 없을 것 같은데»).
            //    정기 알림은 10-19 부터 커맨드가 먼저 걸러 줄이 없었지만, 그 자리에서 보내는 알림(board 로 차가 들어올 때의
            //    신규 차량 등록 · 월정산 완료 등)은 여기까지 와서 받는 사람 수만큼 skipped 가 쌓였다
            //    (ssancarerp 30일 767줄 · 전 기간 skipped 22,933줄 / 전체 31,214줄). 돌려주는 값은 종전과 같다(저장만 안 한다).
            return new AlimtalkLog($base + ['status' => 'skipped', 'error' => 'disabled_or_unconfigured']);
        }

        $message = AlimtalkTemplates::render($code, $vars);
        // 🔒 **보낼 본문은 그대로, 로그만 가린다.** `purchase_seller_account` 는 DB 에 암호화 저장되고
        //    감사로그에서도 마스킹되는 컬럼이다 — 그걸 alimtalk_logs.message 에 평문으로 박으면
        //    한쪽 문만 잠근 셈이 된다. 받는 사람은 카톡으로 실제 번호를 봐야 송금할 수 있으므로
        //    발송본은 손대지 않는다. 호출측이 `$context['mask']` 로 가릴 문자열을 명시한다.
        $base['message'] = self::maskForLog($message, (array) ($context['mask'] ?? []));

        try {
            // 1차 롤아웃 = 전부 기본형(선택안함)으로 BizM 등록 → emphasis title 은 안 보낸다.
            // (강조표기형은 강조문구+보조문구 필수라 검수 마찰. 추후 특정 알림만 승격 시 title 재도입.)
            $item = [
                'message_type' => 'AT',
                'phn' => $phone,
                'profile' => $this->config->profile,
                'tmplId' => $this->config->tmplId($code),
                'msg' => $message,
            ];
            // 🟦 아이템리스트형 9종 — msg 는 짧은 승인본, 숫자 데이터는 header+items 카드로 함께 발송.
            //    (등록형식과 안 맞으면 형식불일치 반려 → AlimtalkTemplates::ITEMLIST 가 승인 등록본과 일치해야 함)
            //    회사 게이트(config->itemlist) 필수 — 아이템리스트 프로필로 교체된 회사만 payload 전송.
            if ($this->config->itemlist) {
                $itemList = AlimtalkTemplates::itemListPayload($code, $vars);
                if ($itemList !== null) {
                    $item['header'] = $itemList['header'];
                    $item['items'] = $itemList['items'];
                }
            }
            // 📱 대체문자(LMS) — 알림톡이 실패하면 **BizM 이** 이 내용을 문자로 대신 보낸다(API §3.2).
            //    우리가 실패를 감지해 재발송하는 게 아니라 요청에 얹어 두는 방식이라 추가 호출이 없다.
            //    ⚠️ 발신번호가 비어 있으면 얹지 않는다 — 설정 전에 배포해도 무해하다(BizM 사전등록 필수).
            //    ⚠️ SMS(90byte)로는 링크가 든 본문이 안 들어가므로 항상 LMS('L', 2000byte)로 보낸다.
            if ($this->config->smsSender !== '' && in_array($code, AlimtalkTemplates::SMS_FALLBACK, true)) {
                $item['smsKind'] = 'L';
                // 알림톡과 같은 본문 — 문자는 승인 대상이 아니라 자유롭다.
                // 🔗 버튼(이체확인증 보기 등)은 문자에 없다 — 링크를 본문 끝에 「버튼명: URL」 줄로 덧붙인다(jin 2026-10-30).
                //    안 붙이면 본문이 「아래 버튼으로 …」 라고 말하는데 버튼이 없어 딜러가 사진을 못 본다.
                $item['msgSms'] = $message.self::smsButtonLines($buttons);
                $item['smsSender'] = $this->config->smsSender;
                if ($title = AlimtalkTemplates::SMS_TITLE[$code] ?? '') {
                    $item['smsLmsTit'] = mb_substr($title, 0, 30);
                }
            }

            // 웹링크 버튼(정산 승인 링크 등) — bizmsg 발송 API 형식.
            // ⚠️ bizmsg 발송 버튼 = button 배열이 아니라 button1~button5 개별 필드(각 JSON object),
            //    키 = name/type(WL)/url_mobile/url_pc (bizmsg 공식 안내 + 실측 K000, 2026-07-10).
            //    ※ linkType/linkMo/linkPc 는 템플릿 '저장' 스키마라 발송엔 안 먹힘(K108). button 배열도 인식 안 됨.
            //    #{url} 변수는 실제 URL 로 치환해 보낸다(호출측이 넘긴 실 URL). 호출측은 ['name'=>,'url'=>]만 전달.
            foreach (array_values($buttons) as $i => $b) {
                $url = $b['url'] ?? $b['url_mobile'] ?? '';
                $item['button'.($i + 1)] = [
                    'name' => $b['name'] ?? '',
                    'type' => 'WL',
                    'url_mobile' => $url,
                    'url_pc' => $b['url_pc'] ?? $url,
                ];
            }

            $result = $this->deliver($item);
            $log = AlimtalkLog::create($base + $result['attrs']);
            if ($result['retryable']) {
                self::keepForRetry($log, $item, (bool) ($context['once_per_day'] ?? false));
            }

            return $log;
        } catch (\Throwable $e) {
            // cron/훅 무음 실패 방지 — 반드시 로그. 예외는 여기서 흡수(호출측 안 깨짐).
            Log::warning('alimtalk send failed', ['code' => $code, 'error' => $e->getMessage()]);

            return AlimtalkLog::create($base + ['status' => 'failed', 'error' => Str::limit($e->getMessage(), 480, '')]);
        }
    }

    /**
     * BizM 에 1건을 보내고 결과를 로그 칸으로 돌려준다 — 예외를 던지지 않는다.
     *
     * @return array{attrs: array<string, mixed>, retryable: bool} retryable = BizM 에 닿지 못했다(나중에 다시 보낼 만하다)
     */
    private function deliver(array $item, int $tries = 3): array
    {
        try {
            // 🔁 연결 실패(cURL 28 SSL/connect timeout)만 2초 간격 최대 3회 — 2026-10-01 09:00 BizM 경로가 3분 막혀
            //    ssancarerp 17건·heymanerp 대표 건이 단발 실패로 끝났다(09-01 도 같은 패턴). HTTP 응답이 온 실패(K108 등)는
            //    재시도하지 않는다 — 같은 반려를 세 번 받을 뿐이다. 소진되면 종전처럼 catch 에서 failed 로 기록.
            $response = Http::timeout(15)
                ->retry($tries, 2000, fn ($e) => $e instanceof ConnectionException)
                ->withHeaders(['userid' => $this->config->userid])
                ->post(self::SEND_URL, [$item]);

            if ($response->failed()) {
                return ['retryable' => $response->serverError(), 'attrs' => [
                    'status' => 'failed',
                    'error' => Str::limit('HTTP '.$response->status().' '.$response->body(), 480, ''),
                ]];
            }

            $body = $response->json();
            $first = is_array($body) ? ($body[0] ?? $body) : [];
            // BizM v2 실응답: [{"code":"success","data":{"msgid":"WEB..."},"message":"K000"}].
            $resultCode = is_array($first) ? ($first['code'] ?? null) : null;
            $msgid = is_array($first) ? ($first['data']['msgid'] ?? $first['msgid'] ?? null) : null;

            // ⚠️ bizmsg 는 실패(K108 NoMatchedTemplateButton 등)여도 data.msgid 를 반환한다(2026-07-10 실측).
            //    msgid 존재만으로 성공 처리하면 거부된 발송이 'sent' 로 오기록됨 → 반드시 code==='success' 확인.
            if ($resultCode === 'success' && $msgid) {
                return ['retryable' => false, 'attrs' => ['status' => 'sent', 'msgid' => (string) $msgid]];
            }

            // 실패 — message(예 K108:NoMatchedTemplateButtonException)를 error 로 남겨 진단.
            return ['retryable' => false, 'attrs' => [
                'status' => 'failed',
                'error' => Str::limit('bizmsg fail — '.($first['message'] ?? '').' — '.json_encode($body, JSON_UNESCAPED_UNICODE), 480, ''),
            ]];
        } catch (\Throwable $e) {
            Log::warning('alimtalk send failed', ['tmplId' => $item['tmplId'] ?? null, 'error' => $e->getMessage()]);

            return [
                'retryable' => $e instanceof ConnectionException || ($e instanceof RequestException && $e->response->serverError()),
                'attrs' => ['status' => 'failed', 'error' => Str::limit($e->getMessage(), 480, '')],
            ];
        }
    }

    private static function retryKey(int $logId): string
    {
        return 'alimtalk:retry:'.$logId;
    }

    /** 다시 보낼 내용을 암호화해 잠시 보관한다(계좌번호가 든 본문이라 평문으로 두지 않는다). */
    private static function keepForRetry(AlimtalkLog $log, array $item, bool $oncePerDay, int $attempt = 0): void
    {
        Cache::put(
            self::retryKey($log->id),
            Crypt::encryptString(json_encode(['item' => $item, 'once' => $oncePerDay, 'attempt' => $attempt], JSON_UNESCAPED_UNICODE)),
            now()->addMinutes(self::RETRY_WINDOW_MINUTES + 10),
        );
    }

    /**
     * 실패한 발송 1건을 보관해 둔 내용 그대로 다시 보낸다 — `alimtalk:retry-failed` 전용.
     * 성공하면 **그 로그 행을 「발송」으로 바꾼다**(새 행을 만들지 않는다 — 실패 배지·관제 실패 건수·지급 결재 발송 상태가 그 행을 본다).
     *
     * @return string sent | failed(다음 회차에 또) | gave_up | duplicate(그 사이 같은 알림이 갔다) | dropped(지금은 꺼진 알림) | none(보관본 없음)
     */
    public function retryFailed(AlimtalkLog $log): string
    {
        $key = self::retryKey($log->id);
        $lock = Cache::lock($key.':lock', 120);
        if ($log->status !== 'failed' || ! $lock->get()) {
            return 'none';
        }
        try {
            $kept = Cache::get($key);
            $payload = is_string($kept) ? json_decode(Crypt::decryptString($kept), true) : null;
            if (! is_array($payload) || ! is_array($payload['item'] ?? null)) {
                return 'none';
            }
            Cache::forget($key);
            if (! $this->config->canSend($log->template_code)) {
                return 'dropped';
            }
            // 그 사이 같은 알림이 이미 갔나 — 정기 알림은 +10분 따라잡기가, 버튼 알림은 사람이 다시 눌러 보냈을 수 있다.
            $resent = ($payload['once'] ?? false)
                ? AlimtalkLog::alreadyHandledToday($log->template_code, (string) $log->phone, $log->vehicle_id)
                : AlimtalkLog::query()->where('id', '>', $log->id)->where('status', 'sent')
                    ->where('template_code', $log->template_code)->where('phone', $log->phone)
                    ->where('message', $log->message)->exists();
            if ($resent) {
                $log->update(['acknowledged_at' => now(), 'error' => Str::limit((string) $log->error, 440, '').' — 그 뒤 같은 알림이 발송됨']);

                return 'duplicate';
            }

            $attempt = (int) ($payload['attempt'] ?? 0) + 1;
            $result = $this->deliver($payload['item'], 1);
            if ($result['attrs']['status'] === 'sent') {
                // 처음 실패 시각은 행의 발송시각(created_at)에 그대로 있다 — 다시 나간 시각과 처음 사유를 메모로 남긴다.
                $log->update($result['attrs'] + ['error' => (AlimtalkLog::connectionReason($log->error) ?? '연결 실패')
                    .' → '.now()->format('H:i').' 자동 재발송('.$attempt.'회째)']);

                return 'sent';
            }
            $giveUp = ! $result['retryable'] || $attempt >= self::RETRY_MAX;
            $log->update(['error' => Str::limit((string) $result['attrs']['error'], 440, '').' — 자동 재발송 '.$attempt.'회 실패('.now()->format('H:i').')']);
            if (! $giveUp) {
                self::keepForRetry($log, $payload['item'], (bool) ($payload['once'] ?? false), $attempt);
            }

            return $giveUp ? 'gave_up' : 'failed';
        } finally {
            $lock->release();
        }
    }

    /**
     * 로그 저장용 마스킹 — 넘겨받은 문자열만 정확히 가린다.
     *
     * ⚠️ 정규식으로 "계좌처럼 생긴 숫자"를 추정하지 않는다 — 금액·차량번호·날짜를 오탐해
     * 로그가 읽을 수 없게 된다. 가릴 값을 아는 건 호출측뿐이다.
     */
    /** 대체문자(LMS) 본문 끝에 붙일 버튼 링크 줄 — 버튼이 없으면 빈 문자열(말소등록증처럼 본문에 링크가 있는 템플릿은 그대로). */
    public static function smsButtonLines(array $buttons): string
    {
        $lines = [];
        foreach ($buttons as $b) {
            $url = trim((string) ($b['url'] ?? $b['url_mobile'] ?? ''));
            if ($url === '') {
                continue;
            }
            $name = trim((string) ($b['name'] ?? ''));
            $lines[] = ($name !== '' ? $name.': ' : '').$url;
        }

        return $lines === [] ? '' : "\n\n".implode("\n", $lines);
    }

    private static function maskForLog(string $message, array $secrets): string
    {
        foreach ($secrets as $secret) {
            $secret = trim((string) $secret);
            if ($secret === '') {
                continue;
            }
            $message = str_replace($secret, '[계좌 마스킹]', $message);
        }

        return $message;
    }

    /**
     * 테스트 발송 — **고른 템플릿**을 지정 번호로 보낸다(크리덴셜/승인 검증용, 기능설정 버튼).
     * 마스터/개별 게이트가 꺼져 있어도 테스트는 확인이 목적이라, 계정 설정 + 해당 tmplId 만 있으면 보낸다.
     *
     * 🔀 2026-08-27 (jin) — 구버전은 `erp_daily_summary` **고정**이었고, 더 나쁘게는 08-20 개편 전
     *   **옛 변수**(선적전건수·선적후금액·미수합계)를 넘겨 카드가 깨진 채로 나갔다. 변수는 이제
     *   `AlimtalkTestVars` 단일 출처가 만든다 — 템플릿이 선언한 vars 를 읽으므로 새 템플릿이 늘어도
     *   여기를 안 고쳐도 된다.
     */
    public function sendTest(string $phone, string $code = 'erp_daily_summary'): AlimtalkLog
    {
        $phone = $this->normalizePhone($phone);
        $base = [
            'user_id' => auth()->id(),
            'template_code' => $code,
            'phone' => $phone,
        ];

        if (! isset(AlimtalkTemplates::TEMPLATES[$code])) {
            return AlimtalkLog::create($base + ['status' => 'skipped', 'error' => '없는 템플릿 코드']);
        }

        if ($phone === '') {
            return AlimtalkLog::create($base + ['status' => 'skipped', 'error' => 'no_phone']);
        }
        if (! $this->config->isConfigured()) {
            return AlimtalkLog::create($base + ['status' => 'skipped', 'error' => 'unconfigured']);
        }
        if ($this->config->tmplId($code) === '') {
            return AlimtalkLog::create($base + ['status' => 'skipped', 'error' => 'no_test_tmplid']);
        }

        // 게이트를 일시 우회한 임시 config 로 실제 발송 (테스트 목적).
        $testConfig = new AlimtalkConfig(
            $this->config->set, $this->config->userid, $this->config->profile,
            $this->config->userkey, true,
            $this->config->tmplIds,
            [$code => true] + $this->config->toggles,
            $this->config->itemlist,
        );

        // 🔗 버튼이 등록된 템플릿(링크 후속본 v2)은 버튼 없이 보내면 승인본과 달라 통째로 K108 이다.
        //    서명 링크형(`${URL}`)은 linkButtons 가 [] 라 종전엔 버튼 없이 나갔는데, 자금보고 등록본은 버튼이 있어
        //    **테스트도 K108** 이었다(2026-11-02 로컬 실측). 실발송과 같은 서명 버튼을 싣는다(지급승인은 배치 서명이라 제외).
        $buttons = AlimtalkTemplates::baseCode($code) === 'erp_capital_weekly'
            ? AlimtalkCapitalWeekly::reportButtons()
            : AlimtalkTemplates::linkButtons($code);

        return (new self($testConfig))->send(
            $code, $phone,
            AlimtalkTestVars::for($code),
            ['user_id' => auth()->id()],
            $buttons,
        );
    }

    /**
     * BizM 전송결과 조회 — msgid 1건의 최종 도달 결과를 조회한다(GET /v2/sender/report).
     *   응답(단일 객체)을 그대로 반환. 분류는 AlimtalkLog::classifyReport() 가 담당한다.
     *   실패(미설정·네트워크·HTTP 오류)면 null → 호출측(폴링 커맨드)은 미확정으로 두고 재조회.
     *   fire-and-forget: 예외를 던지지 않는다(send() 와 동일 원칙).
     */
    public function fetchReport(string $msgid): ?array
    {
        if ($msgid === '' || ! $this->config->isConfigured()) {
            return null;
        }

        try {
            $response = Http::timeout(15)
                ->withHeaders(['userid' => $this->config->userid])
                ->get(self::REPORT_URL, [
                    'profile' => $this->config->profile,
                    'msgid' => $msgid,
                ]);

            if ($response->failed()) {
                return null;
            }

            $body = $response->json();
            // report 응답은 단일 객체. 혹시 배열(list)로 오면 첫 요소를 쓴다(방어).
            if (is_array($body) && array_is_list($body)) {
                $body = $body[0] ?? null;
            }

            return is_array($body) ? $body : null;
        } catch (\Throwable $e) {
            Log::warning('alimtalk report fetch failed', ['msgid' => $msgid, 'error' => $e->getMessage()]);

            return null;
        }
    }

    private function normalizePhone(string $phone): string
    {
        return (string) preg_replace('/[^0-9]/', '', $phone);
    }
}
