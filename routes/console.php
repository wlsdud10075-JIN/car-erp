<?php

use App\Models\AiConnectorCall;
use App\Models\OpsMark;
use App\Models\ScheduledTaskRun;
use App\Models\TelegramMessage;
use App\Support\AlimtalkSchedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// DB 일일 백업 (큐 13 배포) — 매일 03:00 mysqldump → storage/backups/db/ (+ DB_BACKUP_DISK 설정 시 S3 업로드).
// 서버에서 cron 1줄 필요: * * * * * cd /path && php artisan schedule:run >> /dev/null 2>&1
Schedule::command('db:backup')->dailyAt('03:00')->withoutOverlapping();

// 전 차량 캐시 야간 재계산 (2026-07-06) — progress_status_cache·receivable_risk·sale_unpaid_amount_krw_cache.
// 시간기반 조건(잔금 payment_date 도래, 판매 후 경과일 등)은 저장 이벤트 없이 넘어가 캐시가 drift 하므로
// 매일 재계산으로 보정. alarms:scan(06:00) 전인 05:00 에 돌려 알람·대시보드가 최신 캐시를 보게 함.
Schedule::command('vehicles:rebuild-caches')->dailyAt('05:00')->withoutOverlapping();

// ETA 영구 알람 일일 스캔 (2026-06-18) — 도착 임박 통관서류 알람 생성/갱신/자동해소.
// Setting('alarm_enabled')=false 면 내부에서 건너뜀(배포 ≠ 작동). 업무 시작 전 06:00.
// 공휴일 자동 수집 (2026-08-11) — 임시·대체공휴일은 연중에 갑자기 지정되므로 매일 받는다.
//   알림톡 수신자 시각 규칙이 이 값을 쓴다(발송 경로는 저장분만 읽는다 — API 를 직접 안 부른다).
Schedule::command('holidays:sync')->dailyAt('04:10')->withoutOverlapping();

Schedule::command('alarms:scan')->dailyAt('06:00')->withoutOverlapping();

// 카카오 알림톡 자동발송 (2026-07-06) — 캐시 재계산(05:00) 후 최신 grace/미수 기준.
//   전부 BizmAlimtalkService 게이트 내장 = Setting alimtalk_enabled off 면 자동 skip(배포 ≠ 작동, inert).
//   일일 알림 = AlimtalkSchedule::DAILY(11-16 부터 09:00~11:30 나눔, 구: 전부 09:00 jin 2026-07-08) · 주간 금 18:00 · 월결산 = 익월 첫 영업일 09:00.
//   ⚠️ 주말 발송 금지(jin 2026-07-10): 정기 자동발송은 평일(월~금)만. weekly 는 금요일이라 무관.
//      (이벤트 발동 알림 — 정산승인·말소증 등 — 은 사용자 액션 시점이라 스케줄 무관, 별도.)
// 🕘 2026-11-16 (jin) — 일일 알림 시각을 09:00~11:30 으로 나눴다(관리 담당이 09:00대에 4~6통을 한꺼번에 받아 밀려서 안 읽혔다).
//    시각표 단일 출처 = App\Support\AlimtalkSchedule::DAILY. 따라잡기 = 각자 +10분.
// 🔁 따라잡기 사연(구: 전부 09:00 · 09:10) (2026-10-13 · 11-03 jin 09:30 → 09:10) — 09:00 에 서버가 없거나(정지·점검모드·09시 배포) BizM 이 잠깐 막히면 그날 치가
//    영영 안 갔다(실측 heymanerp 09-23 정지 → 일간 5종 결손 · ssancarerp 10-01 09:00 타임아웃 17건). 같은 커맨드를
//    10분 뒤 한 번 더 돌리되(30분은 늦다 — ssancarerp 11-02·03 09:00 BizM SSL 타임아웃 1~2건이 09:30 에야 갔다), 발송 자체는 `once_per_day`(BizmAlimtalkService) 가 코드·번호·차량 단위로 오늘 보낸 건을
//    건너뛴다 — 09:00 에 일부만 실패했어도 그 사람들만 다시 간다. 🚫 여기에 조건(when)을 달지 말 것: 명령 단위로 걸면
//    「한 명이라도 보냈으면 전원 생략」이 된다. receivable-status 도 아래 같은 묶음.
//    대표 채권 현황(receivable-status, jin 2026-08-20)도 이 표 안 — 미설정(tmplId 없음)이면 내부 skip.
foreach (AlimtalkSchedule::DAILY as $daily => $at) {
    Schedule::command("alimtalk:{$daily}")->dailyAt($at)->weekdays()->withoutOverlapping();
    Schedule::command("alimtalk:{$daily}")->dailyAt(AlimtalkSchedule::catchupAt($at))->weekdays()->withoutOverlapping();
}
Schedule::command('alimtalk:weekly-summary')->weeklyOn(5, '18:00')->withoutOverlapping();
// 대표 주간 자금/손익 보고 (2026-07-23) — 월요일 09:00. 최신 통장 스냅샷 기준. 미설정/미입력 시 내부 skip(inert).
Schedule::command('alimtalk:capital-weekly')->weeklyOn(1, AlimtalkSchedule::CAPITAL_WEEKLY)->withoutOverlapping();
// 도착 후 미수 요약 — 매주 월, 관리 (jin 2026-10-26). 도착 임박 알림이 끊기는 도착 뒤를 덮는다. 🔀 11-16 09:00 → 11:50(시간대 나누기).
Schedule::command('alimtalk:arrived-unpaid-weekly')->weeklyOn(1, AlimtalkSchedule::ARRIVED_UNPAID_WEEKLY)->withoutOverlapping();
// 🚫 월말 마감 보고(말일 18:00, 07-27~)는 2026-10-19 jin «매주 월 09시에만, 매월 말일엔 하지 마» 로 폐지.
//    월요일이 말일이면 같은 날 두 통이 갔다. 월 단위 결산은 월결산 알림(alimtalk:monthly-closing)이 맡는다.
// 월결산 = **월배치 정산이 최종 승인된 때** 발송한다 (jin 2026-07-31).
//   구: 익월 첫 영업일 무조건 발송 → 그때는 전월 정산이 아직 확정 전이라 마진·지급이 통째로 과소보고됐다.
//   실제 발송 트리거는 SettlementPayoutBatch::approveBy 이고, 이 스케줄은 **재시도**다 —
//   승인 시점에 알림톡이 실패했거나(미설정·게이트 off) 마감이 늦어진 달을 매일 따라잡는다.
//   커맨드 자체가 "마감됐나 + 이미 보냈나"를 검사하므로 매일 돌아도 중복 발송되지 않는다.
Schedule::command('alimtalk:monthly-closing')->dailyAt('09:00')->withoutOverlapping();

// 알림톡 전송결과 폴링 (2026-07-13) — 발송된 msgid 의 실제 도달/미도달을 BizM /v2/sender/report 로 조회.
//   read-only 조회라 매시간(주말 포함 — 금요일 발송분이 주말에 도달 확정될 수 있음). 미설정 시 내부 skip(inert).
Schedule::command('alimtalk:poll-report')->hourly()->withoutOverlapping();
// 🔁 알림톡 자동 재발송 (2026-12-01 jin) — BizM 에 닿지 못한 실패(연결 시간 초과 · 5xx)를 5분마다 다시 보낸다(30분 안 · 최대 2회).
//   버튼·board 요청처럼 따라잡기가 없는 알림용이다(12-01 09:00 board 요청 접수 5건이 못 갔다). 정기 알림은 +10분 따라잡기와
//   겹쳐도 한 번만 간다(`once_per_day`). 보관본이 없으면 아무 일도 안 한다 — 주말 포함.
Schedule::command('alimtalk:retry-failed')->everyFiveMinutes()->withoutOverlapping();

// 💱 일별 확정 환율 (🔀 2026-11-17 — 네이버 날짜별 확정값을 그 날짜로, 매매기준율 포함). 구: 09:00 장중 값을 「어제」로.
//   00:30 = 전날 마감이 확정된 뒤 · 09:00 = 재시도(한 페이지 10영업일을 매번 다시 넣어 빠진 날도 메운다).
//   판매잔금 「전날 마감」 자동 기록(12월~)의 소스라 아침 업무 전에 전날 행이 있어야 한다.
Schedule::command('exchange:snapshot-daily')->dailyAt('00:30')->withoutOverlapping();
// 📅 보류가 풀려 마감된 달에 남은 정산을 열린 달로 (jin 2026-11-20) — 저장 계기가 안 울린 경로 보정.
Schedule::command('settlements:reanchor-closed-month --apply')->dailyAt('05:20')->withoutOverlapping();
// 📅 그날의 재고 · 미수 · 진행 단계 숫자 기록(2026-12-05) — 미수는 캐시 칸을 더하므로 05:00 재계산 뒤에 적는다. 보는 곳 = AI 커넥터 history_trend.
Schedule::command('stats:snapshot-daily')->dailyAt('05:30')->withoutOverlapping();
// 🤖 AI 커넥터 토큰 정리(2026-12-05) — 끊긴 · 만료 7일 지난 토큰만. 살아 있는 갱신 토큰이 달린 줄은 Passport 가 남긴다(연결이 끊기지 않는다).
Schedule::command('passport:purge', ['--revoked' => true, '--expired' => true])->weeklyOn(0, '04:40')->withoutOverlapping();
Schedule::command('exchange:snapshot-daily')->dailyAt('09:00')->withoutOverlapping();

// 시스템 점검 요약 → 시스템관리자 텔레그램 1통 (jin 2026-09-11, SKILLS §8 #88 후속).
//   환율 수집(00:30)은 이미 끝난 뒤다 — 마감환율 정상 나이 = 영업일 기준 1~3일(연휴 5일)
//      (SystemHealthReport::CHECKS 주석). 시각을 옮기면 그 임계도 같이 봐야 한다.
//   🟢 이상이 없어도 보낸다(dead-man's switch). 끄는 곳은 기능설정.
//   3사가 각자 보낸다 — 모아 보내면 모으는 서버가 죽을 때 통째로 침묵한다.
Schedule::command('system:health-check')->dailyAt('08:00')->withoutOverlapping();

// 챗봇 호스트 감시 (2026-07-30, 색인 세션 요청) — 사내 GPU PC 는 자기가 죽었다고 알릴 통로가 없다.
//   죽어도 챗봇은 에러 없이 옛 답변만 계속 내므로 티가 안 난다. Ollama 응답 + 색인 mtime 두 지표를
//   캐시에 적어두고 사이드바(시스템관리자 전용)가 읽는다. 캐시 TTL 30분 → 스케줄러가 죽으면 화면이
//   "감시 미작동" 으로 분기한다(그래서 forever 를 쓰지 않는다).
Schedule::command('assistant:health-check')->everyFiveMinutes()->withoutOverlapping();

// 예약 작업 실행 기록 정리 (jin 2026-11-12 관제센터) — 90일 넘은 줄을 지운다(ScheduledTaskRun::KEEP_DAYS).
Schedule::command('model:prune', ['--model' => [ScheduledTaskRun::class, OpsMark::class, TelegramMessage::class, AiConnectorCall::class]])->dailyAt('04:50')->withoutOverlapping();
