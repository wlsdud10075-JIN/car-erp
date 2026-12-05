<?php

namespace App\Services\Ops;

use App\Models\AlimtalkLog;
use App\Models\KakaoRead;
use App\Models\OpsMark;
use App\Models\ScheduledTaskRun;
use App\Models\TelegramMessage;
use App\Services\AiConnector\CallLog;
use App\Services\SystemHealthReport;
use App\Support\AlimtalkTemplates;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * 이 서버 한 곳의 시스템 요약 — 관제센터(jin 2026-11-12, 설계자용·jin 단독)가 회사마다 한 번씩 읽는다.
 *
 * 🔑 **회사 돈 숫자는 넣지 않는다**(jin «내가 각 회사 금액을 알 필요 없다 — 시스템 설계자로서 알아야 할 것»).
 *    이상 감지가 금액을 말해야 할 때(미수 하루 급변)만 「무엇이 이상한가」의 근거로 한 줄 싣는다.
 * ⚙️ 무거운 계산 금지 — 페이지가 5분 캐시로 부르지만 3사가 각자 계산한다. 쿼리 몇 개 + 로그 끝부분만 읽는다.
 * 🧩 판정을 옮겨 적지 않는다 — 점검 항목은 SystemHealthReport, 작업 기록은 ScheduledTaskRun 을 그대로 쓴다.
 */
class OpsSummary
{
    /** 로그 끝에서 이만큼만 읽는다 — 큰 파일을 통째로 열지 않는다 */
    private const LOG_TAIL_BYTES = 2_000_000;

    /** 판매가 단위 의심 — 외화 판매가×환율이 매입가의 이 배수를 넘으면(원화가 외화 칸에 들어간 모양, 11-02·11-09 실례) */
    public const SALE_UNIT_RATIO = 10;

    /** 차종 빈 칸 — 등록 후 이 일수가 지나도 비어 있을 때만 알린다 */
    public const EMPTY_MODEL_DAYS = 15;

    /** 알림톡 급증 — 오늘 보낸 건수가 최근 평일 평균의 이 배수를 넘고, 아래 건수도 넘을 때만 알린다(12-03 실례: ssancarerp board 요청 한 통이 9명에게 — 하루 483건) */
    public const ALIMTALK_SURGE_RATIO = 1.5;

    public const ALIMTALK_SURGE_MIN = 50;

    /** 미수 스냅샷 하루 변동 임계(원) — 11-09 실례 +211억 */
    public const RECEIVABLE_JUMP_KRW = 2_000_000_000;

    /** 텔레그램 사본 — 며칠·몇 통까지 싣나 */
    public const TELEGRAM_DAYS = 7;

    public const TELEGRAM_MAX = 60;

    /** 같은 번호 반복 실패 — 이 기간 안에 이 일수 이상 실패하면 알린다 */
    public const REPEAT_FAIL_WINDOW_DAYS = 14;

    public const REPEAT_FAIL_MIN_DAYS = 2;

    /**
     * BizM 결과코드 → 사람 말. 운영에서 실제로 본 것만(지어내지 않는다). 모르는 코드는 코드 그대로.
     *   E112 = 11-16 선적임박 1,688자 · K101 = 11-13 카톡 수신 불가 번호 · K104 = §8 #89 승인 전 tmplId · K108 = §8 #133-B 버튼 불일치 · K208 = 버튼 URL(localhost)
     */
    public const ALIMTALK_CODE_LABELS = [
        'E112' => '본문 1,000자 초과',
        'K101' => '그 번호로 카톡 수신 불가',
        'K104' => '등록 템플릿과 내용 다름',
        'K108' => '버튼이 등록본과 다름',
        'K208' => '버튼 주소 오류',
    ];

    public static function collect(): array
    {
        app()->setLocale('ko');   // 점검 문구(SystemHealthReport)가 서명 요청(로그인 없음)에서도 한국어로
        $out = ['generated_at' => now()->toIso8601String(), 'company' => (string) config('company.template_set', 'system')];
        // 2026-11-16 — marks · telegram · external 추가(선택 키 — board·ssancar.com 은 안 보내도 된다, 허브는 없으면 「—」).
        foreach (['server' => fn () => self::server(), 'routines' => fn () => self::routines(), 'health' => fn () => self::health(),
            'links' => fn () => self::links(), 'anomalies' => fn () => self::anomalies(),
            'marks' => fn () => OpsMark::recentByKey(), 'telegram' => fn () => self::telegram(), 'external' => fn () => self::external()] as $k => $fn) {
            try {
                $out[$k] = $fn();
            } catch (\Throwable $e) {   // 한 칸이 죽어도 나머지는 보낸다
                $out[$k] = ['error' => mb_substr($e->getMessage(), 0, 200)];
            }
        }

        return $out;
    }

    public static function server(): array
    {
        $base = base_path();
        $total = @disk_total_space($base) ?: 0;
        $free = @disk_free_space($base) ?: 0;

        return [
            'version' => self::gitSha(),
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'env' => app()->environment(),
            'pending_migrations' => self::pendingMigrations(),
            'disk_used_pct' => $total > 0 ? (int) round((1 - $free / $total) * 100) : null,
            'db_mb' => self::dbMegabytes(),
            'errors_today' => self::errorsToday(),
        ];
    }

    /** 예약 작업 — 작업별 마지막 실행 + 마지막 성공(ScheduledTaskRun, 11-12 부터 쌓임) */
    public static function routines(): array
    {
        $rows = [];
        foreach (ScheduledTaskRun::latestByCommand() as $cmd => $x) {
            $rows[] = [
                'command' => $cmd,
                'expression' => $x['last']->expression,
                'status' => $x['last']->status,
                'started_at' => $x['last']->started_at?->toIso8601String(),
                'duration_ms' => $x['last']->duration_ms,
                'error' => $x['last']->error ? mb_substr($x['last']->error, 0, 200) : null,
                'last_ok_at' => $x['last_ok_at']?->toIso8601String(),
            ];
        }

        return $rows;
    }

    /** 매일 아침 점검과 같은 항목(환율·알림톡·공휴일·백업·board 전송) — SystemHealthReport 그대로 */
    public static function health(): array
    {
        return array_map(fn ($r) => ['key' => $r['key'], 'ok' => (bool) $r['ok'], 'detail' => (string) ($r['detail'] ?? '')], app(SystemHealthReport::class)->rows());
    }

    /** 텔레그램 사본 — 최근 TELEGRAM_DAYS 일, 최신순 TELEGRAM_MAX 통(jin 11-16 «전체 보여주고 접었다 폈다 — 나만 본다») */
    public static function telegram(): array
    {
        if (! Schema::hasTable('telegram_messages')) {
            return [];
        }

        return TelegramMessage::where('created_at', '>=', now()->subDays(self::TELEGRAM_DAYS))->orderByDesc('id')->limit(self::TELEGRAM_MAX)->get()
            ->map(fn ($m) => ['at' => $m->created_at->toIso8601String(), 'title' => $m->title, 'body' => $m->body, 'sent' => $m->sent])->all();
    }

    /**
     * 서버 밖에서 도는 것 중 이 서버가 볼 수 있는 것 — 자동 보안 업데이트(apt).
     *   `/var/lib/apt/periodic/upgrade-stamp`(644, www-data 가 읽힌다 — 11-16 실측) = 마지막 실행 시각.
     *   `/var/log/unattended-upgrades/unattended-upgrades-dpkg.log`(644) 끝의 「Log started:」 = 마지막으로 실제 설치한 시각.
     */
    public static function external(): array
    {
        $stamp = '/var/lib/apt/periodic/upgrade-stamp';
        $out = ['apt_run_at' => is_readable($stamp) ? date(DATE_ATOM, (int) filemtime($stamp)) : null, 'apt_installed_at' => null];
        $log = '/var/log/unattended-upgrades/unattended-upgrades-dpkg.log';
        if (is_readable($log)) {
            $fh = @fopen($log, 'r');
            if ($fh) {
                fseek($fh, max(0, filesize($log) - 200_000));
                $chunk = (string) stream_get_contents($fh);
                fclose($fh);
                if (preg_match_all('/^Log started: (\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2})/m', $chunk, $m) && $m[1] !== []) {
                    // dpkg 로그 시각은 서버 시계(UTC) 기준
                    $out['apt_installed_at'] = Carbon::parse(end($m[1]), 'UTC')->toIso8601String();
                }
            }
        }

        return $out;
    }

    /** 외부 연동 — 오늘 숫자 몇 개(키 원문은 절대 싣지 않는다, 있음/없음만) */
    public static function links(): array
    {
        $today = now()->toDateString();

        return [
            // 🔀 2026-11-13 (jin «처리했으면 0건이 되어야») — 「오늘 실패 누적」이 아니라 아직 확인 안 한 실패·미도달(전 기간).
            //   점검줄(SystemHealthReport alimtalk_failed)과 같은 scope 라 두 숫자가 같이 움직인다. 키 이름은 3사 응답 호환으로 그대로.
            'alimtalk_failed_today' => AlimtalkLog::needsAttention()->count(),
            'alimtalk_sent_today' => AlimtalkLog::whereDate('created_at', $today)->where('status', 'sent')->count(),
            // 📊 2026-12-03 (jin «알림톡 얼마나 보내는지 회사별 숫자를 볼 수 있게») — 선택 키(옛 서버는 안 보낸다, 허브는 없으면 안 그린다).
            'alimtalk_days' => self::alimtalkDays(),
            'alimtalk_top_today' => self::alimtalkTopToday(),
            // 🤖 2026-12-04 (jin «답변이 안 된 사항 · 도구를 넣어야 하는 사항을 컨트롤센터에서 캐치») — 개인 AI 커넥터 조회 건수(7일) · 사용자 수 · 답 못 한 질문 수.
            //    선택 키 — 커넥터가 꺼진 회사 · 옛 서버는 null. 질문 글 · 사람 이름은 싣지 않는다(건수만).
            'ai_connector' => rescue(fn () => CallLog::opsNumbers(), null, false),   // 이 칸이 죽어도 알림톡 숫자는 나간다
            'claude_cost_today_krw' => Schema::hasTable('kakao_reads') ? round((float) KakaoRead::whereDate('created_at', $today)->sum('cost_krw')) : null,
            'keys' => [
                'anthropic' => (string) config('services.anthropic.key') !== '',
                'nice' => (string) config('services.nice.provide_token') !== '',
                'holiday' => (string) config('services.holiday.key') !== '',
                'board_sync' => (string) config('services.purchase_sync.hmac_secret') !== '',
                'erp_peer' => (string) config('services.erp_peer.hmac_secret') !== '',
            ],
        ];
    }

    /**
     * 데이터 이상 감지 — 「틀린 숫자가 대표에게 가기 전에」 설계자가 먼저 보는 줄들.
     * level: 3 긴급 · 2 주의 · 1 참고. 각 줄은 몇 건 + 예시 몇 개만.
     *
     * @return list<array{level:int, kind:string, text:string, count:int}>
     */
    public static function anomalies(): array
    {
        $a = [];

        // ① 판매가 단위 의심 — 원화 금액이 외화 칸에(63부3056 13,798,204 EUR · 287보1135, board 연동으로 들어옴)
        $unit = DB::table('vehicles')->whereNull('deleted_at')->where('currency', '!=', 'KRW')
            ->where('sale_price', '>', 0)->where('exchange_rate', '>', 0)->where('purchase_price', '>', 0)
            ->whereRaw('sale_price * exchange_rate > purchase_price * ?', [self::SALE_UNIT_RATIO])
            ->orderByDesc('updated_at')->limit(50)->get(['vehicle_number', 'updated_at']);
        if ($unit->isNotEmpty()) {
            // 🆕 2026-12-03 (jin «추가된 표시가 없으니 보기 어렵다») — 어제 0시 뒤에 등록·수정된 차에 「새로」를 붙인다.
            //    결과를 저장하지 않으므로 「어제 목록과 비교」가 아니라 수정 시각으로 본다(오입력은 등록·수정으로 생긴다).
            $since = now()->subDay()->startOfDay()->toDateTimeString();   // DB 값(문자열)과 같은 모양으로 비교
            $shown = $unit->take(5)->map(fn ($v) => $v->vehicle_number.($v->updated_at >= $since ? '(새로)' : ''))->implode(', ');
            $a[] = ['level' => 3, 'kind' => '판매가 단위 의심', 'count' => $unit->count(),
                'text' => '외화 판매가×환율이 매입가의 '.self::SALE_UNIT_RATIO.'배 넘음 — '.$shown
                    .($unit->count() > 5 ? ' 외 '.($unit->count() - 5).'대' : '')];
        }

        // ② 환율 범위 밖(CapitalStatusService 의 상식 범위와 같은 값)
        $fx = DB::table('vehicles')->whereNull('deleted_at')->where('sale_price', '>', 0)->where(fn ($q) => $q
            ->where(fn ($q2) => $q2->where('currency', 'USD')->where(fn ($r) => $r->where('exchange_rate', '<', 800)->orWhere('exchange_rate', '>', 2500)))
            ->orWhere(fn ($q2) => $q2->where('currency', 'EUR')->where(fn ($r) => $r->where('exchange_rate', '<', 900)->orWhere('exchange_rate', '>', 3000))))
            ->limit(50)->pluck('vehicle_number');
        if ($fx->isNotEmpty()) {
            $a[] = ['level' => 3, 'kind' => '환율 범위 밖', 'count' => $fx->count(), 'text' => 'USD 800~2,500 · EUR 900~3,000 밖 — '.$fx->take(5)->implode(', ')];
        }

        // ③ 미수 스냅샷 하루 급변
        if (Schema::hasTable('cash_snapshots')) {
            $last = DB::table('cash_snapshots')->orderByDesc('snapshot_date')->limit(3)->get(['snapshot_date', 'receivable_krw']);
            if ($last->count() >= 2) {
                $diff = (int) $last[0]->receivable_krw - (int) $last[1]->receivable_krw;
                // 🔁 2026-12-04 (jin «튄 금액이 변경됐다고 표시해 줘야 알 수 있지 않을까») — 바로 앞 기록에서 크게 **늘었다가** 이번에 크게 줄었으면
                //    오입력이 바로잡힌 것이다. 「긴급 급변」으로 한 번 더 띄우지 않고 「참고 · 정정됨」으로 알린다.
                //    앞에서 늘지 않았는데 줄어든 것(큰 미수가 지워진 경우 포함)은 종전대로 긴급이다.
                $prevDiff = $last->count() === 3 ? (int) $last[1]->receivable_krw - (int) $last[2]->receivable_krw : 0;
                $eok = fn (int $krw) => number_format(abs($krw) / 100_000_000, 1).'억';
                if ($diff <= -self::RECEIVABLE_JUMP_KRW && $prevDiff >= self::RECEIVABLE_JUMP_KRW) {
                    $a[] = ['level' => 1, 'kind' => '미수 급변 정정됨', 'count' => 1,
                        'text' => $last[1]->snapshot_date.' 에 +'.$eok($prevDiff).' 튀었던 미수가 '.$last[0]->snapshot_date.' 에 −'.$eok($diff)
                            .' 줄어 '.$eok((int) $last[0]->receivable_krw).'으로 돌아옴 — 오입력이 바로잡힌 것으로 보임(튀기 전 '.$eok((int) $last[2]->receivable_krw).')'];
                } elseif (abs($diff) >= self::RECEIVABLE_JUMP_KRW) {
                    $a[] = ['level' => 3, 'kind' => '미수 하루 급변', 'count' => 1,
                        'text' => $last[1]->snapshot_date.' → '.$last[0]->snapshot_date.' 미수 '.($diff > 0 ? '+' : '−').number_format(abs($diff) / 100_000_000, 1).'억 — 오입력·정정부터 확인'
                            .($diff > 0 ? self::jumpSuspects((string) $last[1]->snapshot_date) : '')];
                }
            }
        }

        // ④ 끊긴 참조 — 지운 바이어·컨사이니를 가리키는 차
        // 🔎 2026-11-13 (jin «주의 뜬 차량이 뭔지 알 수 있게») — 대수만 말하면 찾으러 갈 수가 없다. 차량번호를 몇 대까지 같이 싣는다.
        $deadBuyerQ = DB::table('vehicles as v')->join('buyers as b', 'b.id', '=', 'v.buyer_id')->whereNull('v.deleted_at')->whereNotNull('b.deleted_at');
        $deadBuyer = (clone $deadBuyerQ)->count();
        if ($deadBuyer > 0) {
            $a[] = ['level' => 2, 'kind' => '끊긴 참조', 'count' => $deadBuyer, 'text' => "삭제된 바이어를 가리키는 차 {$deadBuyer}대".self::plates($deadBuyerQ, $deadBuyer)];
        }
        // 컨사이니는 엑셀 적재 차(imported_at)를 뺀다 — 적재가 만든 쓰레기 컨사이니(「0.5」·「103」)를 지운 흔적이라 알고 있는 것(ssancarerp 222대 전부, jin 11-12 «적재로 넣은 건 포함되지 않게»).
        //   바이어는 안 뺀다 — 바이어는 돈(미수·정산현황)에 걸리므로 적재 차여도 끊기면 고쳐야 한다(11-12 AP Bilar 3대 재연결).
        //   🔀 2026-11-13 (jin) — 수출 탭 컨사이니(서류·선적에 쓰는 칸)가 살아 있으면 뺀다. 판매 쪽 칸만 옛 중복 컨사이니를 가리키는 차는
        //      화면·서류가 멀쩡해 손볼 게 없다(heymanerp 4대 중 3대가 그랬다 — jin «컨사이니 잘 들어간 것 같은데?»).
        $deadConQ = DB::table('vehicles as v')->join('consignees as c', 'c.id', '=', 'v.consignee_id')->leftJoin('consignees as e', 'e.id', '=', 'v.export_consignee_id')
            ->whereNull('v.deleted_at')->whereNull('v.imported_at')->whereNotNull('c.deleted_at')
            ->where(fn ($q) => $q->whereNull('e.id')->orWhereNotNull('e.deleted_at'));
        $deadCon = (clone $deadConQ)->count();
        if ($deadCon > 0) {
            $a[] = ['level' => 2, 'kind' => '끊긴 참조', 'count' => $deadCon, 'text' => "삭제된 컨사이니를 가리키는 차 {$deadCon}대 (엑셀 적재 차 · 수출 컨사이니가 정상인 차 제외)".self::plates($deadConQ, $deadCon)];
        }

        // ⑤ 정기 작업 실패(마지막 실행이 실패)
        $failed = ScheduledTaskRun::latestByCommand();
        $failed = array_keys(array_filter($failed, fn ($x) => $x['last']->status === 'failed'));
        if ($failed !== []) {
            $a[] = ['level' => 3, 'kind' => '정기 작업 실패', 'count' => count($failed), 'text' => implode(', ', array_slice($failed, 0, 6))];
        }

        // ⑥ 빈 칸 — 차종 비어 있음
        //   🔀 2026-11-13 (jin) — 갓 등록한 차는 바이어 미정·원부조회 전이라 비어 있는 게 정상이다. 등록 후 EMPTY_MODEL_DAYS 일이 지나도 빈 차만 본다.
        $noModelQ = DB::table('vehicles as v')->whereNull('v.deleted_at')->where('v.kind', 'car')   // 품목은 차종 칸이 없다
            ->where('v.created_at', '<=', now()->subDays(self::EMPTY_MODEL_DAYS))
            ->where(fn ($q) => $q->whereNull('v.model_type')->orWhere('v.model_type', ''))
            // 🚫 바이어 미정·바이어 없는 차는 찾지 않는다(jin 2026-11-13) — 값이 싸서 재고로 들고 있는 차라 차종이 비어 있어도 알릴 일이 아니다.
            ->whereNotNull('v.buyer_id')->where(fn ($q) => $q->whereNull('v.buyer_undecided')->orWhere('v.buyer_undecided', false));
        $noModel = (clone $noModelQ)->count();
        if ($noModel > 0) {
            $a[] = ['level' => 1, 'kind' => '빈 칸', 'count' => $noModel, 'text' => '등록 후 '.self::EMPTY_MODEL_DAYS."일 넘도록 차종 빈 차 {$noModel}대".self::plates($noModelQ, $noModel)];
        }

        // ⑦ 카톡 — 읽다 멈춘 방
        if (Schema::hasColumn('kakao_room_users', 'last_result_ok')) {
            $stuck = DB::table('kakao_room_users')->where('selected', true)->where('last_result_ok', false)->count();
            if ($stuck > 0) {
                $a[] = ['level' => 1, 'kind' => '카톡', 'count' => $stuck, 'text' => "카톡 읽다 멈춘 방 {$stuck}개(실무자 PC)"];
            }
        }

        // ⑨ 알림톡 실패 — 무엇이 · 왜(jin 11-16). 「확인 필요 N건」 숫자만으로는 원인을 몰랐다(11-16 선적임박 14건 = E112 길이 초과).
        //   대상 = 아침 점검과 같은 scope(needsAttention — 확인 안 한 실패·미도달). 이 줄이 있으면 ⑧ 에서 알림톡 줄은 뺀다(같은 내용 두 줄 방지).
        $alimtalkLine = self::alimtalkFailures();
        if ($alimtalkLine !== null) {
            $a[] = $alimtalkLine;
        }
        // ⑪ 알림톡 급증 — 오늘 보낸 건수가 평소 평일보다 눈에 띄게 많을 때(jin 12-03)
        $surge = self::alimtalkSurge();
        if ($surge !== null) {
            $a[] = $surge;
        }
        // ⑩ 같은 번호 반복 실패 — 날을 바꿔 계속 실패하는 번호(11-13 끝자리 7973 K101). 번호는 끝 4자리만.
        $repeat = self::alimtalkRepeatFailures();
        if ($repeat !== null) {
            $a[] = $repeat;
        }

        // ⑫ AI 커넥터 — 답 못 한 질문(jin 12-04). 「오늘」이 아니라 **아직 처리 안 한 것**을 센다 — 시스템관리자가 「AI 조회 로그」에서 [처리함]을 누르면 빠진다.
        //    질문 글은 싣지 않는다(바이어명 · 금액이 들어 있을 수 있다) — 원문은 그 회사 ERP 의 로그 화면에서 본다.
        //    AI 가 직접 알린 것(도구 없음)이 있으면 주의, 가이드만 연달아 찾은 묶음뿐이면 참고(짐작이라 한 단계 낮춘다).
        $ai = rescue(fn () => CallLog::opsNumbers(), null, false);
        if ($ai !== null && $ai['open_gap'] + $ai['open_thrash'] > 0) {
            $a[] = ['level' => $ai['open_gap'] > 0 ? 2 : 1, 'kind' => 'AI 조회', 'count' => $ai['open_gap'] + $ai['open_thrash'],
                'text' => '답 못 한 질문 '.($ai['open_gap'] + $ai['open_thrash']).'건(도구가 없다고 AI 가 알림 '.$ai['open_gap'].' · 가이드만 연달아 찾음 '.$ai['open_thrash']
                    .') — 도구 추가 후보. 이 회사 ERP 「AI 조회 로그」에서 질문을 보고 [처리함]'];
        }

        // ⑧ 아침 점검 ✗ — 텔레그램(08:00 system:health-check)과 같은 판정. 접힌 칸에만 있으면 「이상 없음」인데 텔레그램은 X 가 된다(jin 2026-11-14).
        //   기능설정에서 끈 항목은 rows() 가 이미 뺀다 → 회사별로 검사만 빼려면 거기서 끈다.
        $bad = array_values(array_filter(self::health(), fn ($h) => ! $h['ok'] && ! ($alimtalkLine !== null && $h['key'] === 'alimtalk_failed')));
        if ($bad !== []) {
            $a[] = ['level' => 2, 'kind' => '아침 점검', 'count' => count($bad), 'text' => implode(' · ', array_map(
                fn ($h) => (__('health.item.'.$h['key']) !== 'health.item.'.$h['key'] ? __('health.item.'.$h['key']) : $h['key']).' — '.$h['detail'], $bad))];
        }

        usort($a, fn ($x, $y) => $y['level'] <=> $x['level']);

        return $a;
    }

    /** 오류 문자열 → 「E112(본문 1,000자 초과)」. 미도달(report_status=undelivered)은 「미도달」. */
    public static function alimtalkReason(?string $error, ?string $reportStatus): string
    {
        if (preg_match('/\b([EK]\d{3})\b/', (string) $error, $m)) {
            $label = self::ALIMTALK_CODE_LABELS[$m[1]] ?? null;

            return $m[1].($label ? '('.$label.')' : '');
        }
        if ($reportStatus === 'undelivered') {
            return '미도달';
        }
        if ($connection = AlimtalkLog::connectionReason($error)) {
            return $connection;
        }

        return $error !== null && $error !== '' ? mb_substr($error, 0, 40) : '이유 없음';
    }

    private static function templateName(string $code): string
    {
        return (string) (AlimtalkTemplates::TEMPLATES[$code]['name'] ?? $code);
    }

    /** ⑨ — 「선적임박미수 E112(본문 1,000자 초과) 14건 · …」 */
    private static function alimtalkFailures(): ?array
    {
        $rows = AlimtalkLog::needsAttention()->get(['template_code', 'error', 'report_status']);
        if ($rows->isEmpty()) {
            return null;
        }
        $groups = $rows->groupBy(fn ($r) => self::templateName($r->template_code).' '.self::alimtalkReason($r->error, $r->report_status))
            ->map->count()->sortDesc();
        $text = $groups->take(5)->map(fn ($n, $k) => $k.' '.$n.'건')->implode(' · ').($groups->count() > 5 ? ' 외 '.($groups->count() - 5).'가지' : '');

        return ['level' => 2, 'kind' => '알림톡 실패', 'count' => $rows->count(), 'text' => $text.' — 알림톡 로그에서 확인하면 0 이 된다'];
    }

    /**
     * 날짜별 보낸 건수(status=sent) — 오늘 포함 $days 일, 오래된 날부터. 보낸 것이 없는 날은 0.
     *
     * @return list<array{date:string, count:int}>
     */
    public static function alimtalkDays(int $days = 7): array
    {
        $from = now()->subDays($days - 1)->startOfDay();
        $byDay = AlimtalkLog::where('status', 'sent')->where('created_at', '>=', $from)
            ->selectRaw('date(created_at) d, count(*) c')->groupBy('d')->pluck('c', 'd');
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $d = $from->copy()->addDays($i)->toDateString();
            $out[] = ['date' => $d, 'count' => (int) ($byDay[$d] ?? 0)];
        }

        return $out;
    }

    /**
     * 오늘 많이 나간 알림 — 이름 · 건수, 많은 순 $take 종(후속본 _v2 · _v3 은 원래 이름으로 합친다).
     *
     * @return list<array{name:string, count:int}>
     */
    public static function alimtalkTopToday(int $take = 5): array
    {
        return AlimtalkLog::where('status', 'sent')->whereDate('created_at', now()->toDateString())
            ->selectRaw('template_code, count(*) c')->groupBy('template_code')->pluck('c', 'template_code')
            ->groupBy(fn ($c, $code) => self::templateName(AlimtalkTemplates::baseCode((string) $code)), true)->map->sum()
            ->sortDesc()->take($take)
            ->map(fn ($c, $name) => ['name' => (string) $name, 'count' => (int) $c])->values()->all();
    }

    /** ⑪ — 「오늘 483건 — 최근 평일 평균 250건의 1.9배 · board 요청접수 367 · 입금완료 40」. 평일 3일 이상의 기록이 있어야 판단한다. */
    private static function alimtalkSurge(): ?array
    {
        $days = collect(self::alimtalkDays(15));
        $today = (int) $days->last()['count'];
        if ($today < self::ALIMTALK_SURGE_MIN) {
            return null;
        }
        $base = $days->slice(0, -1)->filter(fn ($d) => $d['count'] > 0 && Carbon::parse($d['date'])->isWeekday());
        if ($base->count() < 3) {
            return null;
        }
        $avg = $base->avg('count');
        if ($today <= $avg * self::ALIMTALK_SURGE_RATIO) {
            return null;
        }
        $top = collect(self::alimtalkTopToday(3))->map(fn ($t) => $t['name'].' '.$t['count'])->implode(' · ');

        return ['level' => 2, 'kind' => '알림톡 급증', 'count' => $today,
            'text' => '오늘 '.number_format($today).'건 — 최근 평일 평균 '.number_format($avg).'건의 '.number_format($today / $avg, 1).'배 · '.$top];
    }

    /** ⑩ — 「끝자리 7973 · 2일 실패 K101(그 번호로 카톡 수신 불가) — 선적임박미수」 */
    private static function alimtalkRepeatFailures(): ?array
    {
        $rows = AlimtalkLog::where('status', 'failed')->where('created_at', '>=', now()->subDays(self::REPEAT_FAIL_WINDOW_DAYS))
            ->get(['phone', 'template_code', 'error', 'report_status', 'created_at']);
        $lines = [];
        foreach ($rows->groupBy('phone') as $phone => $g) {
            $days = $g->map(fn ($r) => $r->created_at->toDateString())->unique()->count();
            if ($days < self::REPEAT_FAIL_MIN_DAYS) {
                continue;
            }
            $reasons = $g->map(fn ($r) => self::alimtalkReason($r->error, $r->report_status))->unique()->take(2)->implode(' · ');
            $tpls = $g->map(fn ($r) => self::templateName($r->template_code))->unique();
            $lines[] = ['days' => $days, 'text' => '끝자리 '.substr((string) $phone, -4).' · '.$days.'일 실패 '.$reasons.' — '.$tpls->take(2)->implode(', ').($tpls->count() > 2 ? ' 외' : '')];
        }
        if ($lines === []) {
            return null;
        }
        usort($lines, fn ($x, $y) => $y['days'] <=> $x['days']);

        return ['level' => 1, 'kind' => '알림톡 반복 실패', 'count' => count($lines),
            'text' => '최근 '.self::REPEAT_FAIL_WINDOW_DAYS.'일 날을 바꿔 계속 실패한 번호 — '.implode(' / ', array_column(array_slice($lines, 0, 4), 'text'))];
    }

    /**
     * 미수가 **늘어난** 급변의 원인 후보 (jin 2026-12-03 «어떤 차량인지 정보가 없네?» — 12-02 실례: board 로 들어온
     * 유로 차 한 대의 판매가에 원화 금액, heymanerp +71억 · ssancarerp +170억).
     * 앞 스냅샷 날짜 뒤에 등록·수정된 차 가운데 원화 미수(캐시)가 1억 이상인 것을 큰 순으로 3대.
     * 합계 스냅샷에는 차량이 없어 「이 차 때문」이라고 못 박지 못한다 — 후보다. 줄어든 급변(정정·입금)에는 붙이지 않는다.
     */
    private static function jumpSuspects(string $sinceDate): string
    {
        $rows = DB::table('vehicles')->whereNull('deleted_at')
            ->where('sale_unpaid_amount_krw_cache', '>=', 100_000_000)
            ->where('updated_at', '>=', $sinceDate.' 00:00:00')
            ->orderByDesc('sale_unpaid_amount_krw_cache')->limit(3)
            ->get(['vehicle_number', 'sale_unpaid_amount_krw_cache']);
        if ($rows->isEmpty()) {
            return '';
        }

        return ' · 그 뒤 등록·수정된 큰 미수: '.$rows->map(
            fn ($v) => $v->vehicle_number.' '.number_format($v->sale_unpaid_amount_krw_cache / 100_000_000, 1).'억'
        )->implode(', ');
    }

    /** 「 — 12가3456, 34나5678 외 2대」 — 이상 줄에 붙이는 차량번호(최근 수정 순 5대까지). 쿼리는 vehicles 별칭 v. */
    private static function plates($query, int $total, int $show = 5): string
    {
        $nos = (clone $query)->orderByDesc('v.updated_at')->limit($show)->pluck('v.vehicle_number')->filter()->all();
        if ($nos === []) {
            return '';
        }

        return ' — '.implode(', ', $nos).($total > count($nos) ? ' 외 '.($total - count($nos)).'대' : '');
    }

    private static function gitSha(): ?string
    {
        $head = base_path('.git/HEAD');
        if (! is_file($head)) {
            return null;
        }
        $h = trim((string) @file_get_contents($head));
        if (! str_starts_with($h, 'ref: ')) {
            return substr($h, 0, 8) ?: null;
        }
        $ref = substr($h, 5);
        $file = base_path('.git/'.$ref);
        if (is_file($file)) {
            return substr(trim((string) @file_get_contents($file)), 0, 8);
        }
        $packed = base_path('.git/packed-refs');
        if (is_file($packed) && preg_match('/^([0-9a-f]{40}) '.preg_quote($ref, '/').'$/m', (string) @file_get_contents($packed), $m)) {
            return substr($m[1], 0, 8);
        }

        return null;
    }

    private static function pendingMigrations(): ?int
    {
        if (! Schema::hasTable('migrations')) {
            return null;
        }
        $files = array_map(fn ($f) => pathinfo($f, PATHINFO_FILENAME), File::glob(database_path('migrations/*.php')));
        $ran = DB::table('migrations')->pluck('migration')->all();

        return count(array_diff($files, $ran));
    }

    private static function dbMegabytes(): ?int
    {
        if (DB::getDriverName() !== 'mysql') {
            return null;
        }
        $bytes = DB::selectOne('SELECT SUM(data_length + index_length) AS b FROM information_schema.tables WHERE table_schema = DATABASE()')->b ?? null;

        return $bytes === null ? null : (int) round($bytes / 1048576);
    }

    /** 오늘 앱 오류 로그 줄 수 — laravel.log 끝 2MB 에서 「[오늘 …] *.ERROR」 만 센다 */
    private static function errorsToday(): ?int
    {
        $path = storage_path('logs/laravel.log');
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $size = filesize($path);
        $fh = fopen($path, 'r');
        if (! $fh) {
            return null;
        }
        fseek($fh, max(0, $size - self::LOG_TAIL_BYTES));
        $chunk = (string) stream_get_contents($fh);
        fclose($fh);

        return preg_match_all('/^\['.preg_quote(now()->toDateString(), '/').' [0-9:]+\] \w+\.(ERROR|CRITICAL|EMERGENCY|ALERT):/m', $chunk);
    }
}
