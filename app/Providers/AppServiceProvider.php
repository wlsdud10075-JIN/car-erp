<?php

namespace App\Providers;

use App\Exceptions\ViewerReadOnlyException;
use App\Listeners\NotifyScheduledTaskOutcome;
use App\Listeners\RecordScheduledTaskRun;
use App\Models\Vehicle;
use App\Services\Assistant\OllamaClient;
use App\Services\Kakao\AnthropicKakaoClient;
use App\Services\Kakao\KakaoClassifierClient;
use App\Support\AiConnector;
use App\Support\ViewerGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;
use Livewire\Features\SupportIslands\SupportIslands;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // ⚡ 병렬 테스트(`--parallel`) 프로세스마다 **뷰·Livewire 컴파일 폴더를 분리**한다 (jin 2026-10-14 «배포 하나에 20분?»).
        //    Livewire 는 `config('view.compiled')/livewire/classes` 에 rename 으로 쓰는데, 프로세스 여럿이 같은 폴더를 쓰면
        //    Windows 파일 잠금으로 `rename(): 액세스가 거부되었습니다` 가 매번 1~4건 났다(수개월 실측). ParaTest 가 주는
        //    TEST_TOKEN 별 폴더면 원리상 충돌이 없다 — 병렬 3분이 믿을 만한 전체 검사가 된다. 뷰 싱글톤이 아직 안 풀린 register 단계라 안전.
        if ($this->app->runningUnitTests() && ($token = env('TEST_TOKEN')) !== null && $token !== '') {
            $dir = storage_path('framework/views/parallel_'.preg_replace('/[^A-Za-z0-9_]/', '', (string) $token));
            if (! is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
            config(['view.compiled' => $dir]);
        }
        // 사내 업무 도우미 — Ollama 클라이언트를 config(.env) 기반으로 바인딩 (이식성).
        $this->app->bind(OllamaClient::class,
            fn () => OllamaClient::fromConfig());
        // 📱 카톡자동화 분류 모델 — 인터페이스 뒤에 두어 테스트는 가짜(녹음 응답)로 바꾼다 (docs/design/kakao-automation.md §10-3).
        $this->app->bind(KakaoClassifierClient::class, AnthropicKakaoClient::class);

        // 🤖 AI 커넥터 (jin 2026-12-04 시범) — Passport 의 OAuth 주소를 자동으로 열지 않는다. `routes/ai.php` 가 스위치
        //    (`EnsureAiConnectorEnabled`) 안쪽에서 직접 등록한다 → 켜지 않은 회사에서는 /oauth/* 가 404 다.
        //    기기 코드 로그인(TV · 콘솔용)은 쓰지 않는다. 주소가 등록되기 전(register 단계)에 꺼야 한다.
        Passport::ignoreRoutes();
        Passport::$deviceCodeGrantEnabled = false;
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 📦 Livewire 임시 업로드 상한 100MB (jin 2026-11-17 — B/L PDF 가 구 10MB 에 막혔다). 기본 12MB 가 앱 검증(Vehicle::DOCUMENT_MAX_KB)보다
        //    먼저 걸려 「업로드가 안 된다」로만 보였다. 화면별 검증(사진 10MB 등)은 각자 그대로다. 큰 파일은 올리는 데 오래 걸려
        //    임시파일 유효시간도 30분으로. 서버 nginx·PHP 상한(110M)도 같이 올라가 있어야 실제로 들어온다.
        //    넘는 파일은 공용 업로드 칸(x-erp.file-drop)이 고르는 순간 막고 「압축하거나 나눠서」 안내한다.
        // 🤖 AI 커넥터 — 로그인 동의 화면 · 연결 수명 (jin 2026-12-04 «연결 만료 기간은 빼고, 관리자가 연결을 끊는 기능»).
        //    한 번 연결하면 계속 쓴다(접근 토큰은 짧게, 갱신 토큰은 길게 — AI 앱이 알아서 갱신한다). 끊는 것은 지정에서 빼거나
        //    `ai-connector:pilot --revoke`. 지정되지 않은 사람에게는 동의 화면 자체를 안 보여 준다.
        if (($proxies = (array) config('mcp.trusted_proxies', [])) !== []) {   // 개발 PC 의 임시 터널 시험용 — 운영은 비어 있다
            TrustProxies::at($proxies);
        }
        Passport::tokensExpireIn(new \DateInterval('PT12H'));
        Passport::refreshTokensExpireIn(new \DateInterval('P10Y'));
        Passport::authorizationView(function (array $parameters) {
            abort_unless(AiConnector::allows(auth()->user()), 403, __('common.ai_connector_not_allowed'));

            return view('mcp.authorize', $parameters);
        });

        config([
            'livewire.temporary_file_upload.rules' => ['required', 'file', 'max:'.Vehicle::DOCUMENT_MAX_KB],
            'livewire.temporary_file_upload.max_upload_time' => 30,
        ]);

        // 👁️ 뷰어(읽기 전용) 계정 — DB 에 쓰기 직전에 막는다 (jin 2026-12-03). 연결이 새로 만들어질 때마다 붙인다
        //    (병렬 테스트 · 재연결에서 연결 객체가 바뀐다). 이미 만들어진 연결에도 한 번.
        Event::listen(ConnectionEstablished::class, fn ($e) => ViewerGuard::attach($e->connection));
        foreach (app('db')->getConnections() as $connection) {
            ViewerGuard::attach($connection);
        }
        // 뷰어가 「바꾸는 동작」을 누르면 **실행 전에** 멈춘다 — DB 가드보다 앞에서 막아야 알림톡 · 파일 삭제처럼
        //    DB 쓰기 전에 끝나는 부수효과가 안 일어난다. 이름으로 거르는 것이라 빠질 수 있다 → 뒤에 DB 가드 · 서비스 입구 가드가 받친다.
        \Livewire\on('call', function ($component, $method, $params, $context, $returnEarly) {
            if (ViewerGuard::active() && ViewerGuard::isMutatingCall((string) $method)) {
                $component->dispatch('notify', message: __('common.viewer_read_only'), type: 'error');
                $returnEarly(null);
            }
        });
        // 메일은 어디서 보내든 뷰어 요청이면 보내지 않는다.
        Event::listen(MessageSending::class, fn () => ViewerGuard::active() ? false : null);
        // Livewire 요청에서 막히면 오류 창 대신 안내 토스트(화면은 그대로 남는다).
        \Livewire\on('exception', function ($component, $e, $stopPropagation) {
            if ($e instanceof ViewerReadOnlyException) {
                $stopPropagation();
                $component->dispatch('notify', message: $e->getMessage(), type: 'error');
            }
        });

        // claudereview A — 문서 다운로드 Rate Limiting (정책 D 유지의 보상통제).
        // 사용자당 분당 제한 + (이론상) 미인증 시 IP fallback. 정상 사용(하루 수~수십 건)은 무영향.
        // 다중차량(showMulti)은 1요청=최대 30대라 분당 횟수를 더 낮게 잡아 대량열람 억제.
        RateLimiter::for('vehicle-docs', fn ($request) => Limit::perMinute(30)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('bank-merge', fn ($request) => Limit::perMinute(240)->by($request->user()?->id ?: $request->ip()));
        // 🤖 AI 커넥터(2026-12-05 부하 조사) — 사람당 분당 30회(구: 그룹 전체 240). AI 가 도구를 연달아 부르는 것을 사람 단위로 묶는다.
        //    무거운 도구의 분당 횟수 · 동시 실행 수는 미들웨어(`AiConnectorRequest`)가 도구 이름으로 따로 센다.
        RateLimiter::for('ai-connector', fn ($request) => Limit::perMinute(30)->by('ai:'.($request->user()?->id ?: $request->ip())));
        // 연결 등록(/oauth/register)은 로그인 없이 열려 있다 — IP 당 분당 10회.
        RateLimiter::for('ai-register', fn ($request) => Limit::perMinute(10)->by('ai-reg:'.$request->ip()));
        RateLimiter::for('vehicle-docs-multi', fn ($request) => Limit::perMinute(10)->by($request->user()?->id ?: $request->ip()));

        // 정기 작업 실패 → 시스템관리자 텔레그램 (jin 2026-09-11, 3단계).
        // Laravel 이 이미 이벤트를 발행하는데 듣는 사람이 없었다 — 리스너 하나로 전 스케줄 잡을 덮는다.
        // 🚨 Finished 는 exit code 검사 「전」에 발행된다(리스너 docblock) — 성공으로 단정하지 말 것.
        Event::listen(ScheduledTaskFailed::class, [NotifyScheduledTaskOutcome::class, 'onFailed']);
        Event::listen(ScheduledTaskFinished::class, [NotifyScheduledTaskOutcome::class, 'onFinished']);
        // 예약 작업 실행 기록(jin 2026-11-12 관제센터 「루틴」) — 매번 한 줄. 위 텔레그램과 따로(그쪽은 상태 전이만).
        Event::listen(ScheduledTaskStarting::class, [RecordScheduledTaskRun::class, 'onStarting']);
        Event::listen(ScheduledTaskFinished::class, [RecordScheduledTaskRun::class, 'onFinished']);
        Event::listen(ScheduledTaskFailed::class, [RecordScheduledTaskRun::class, 'onFailed']);

        // board 영업 포털 읽기 API — board 단일 IP 라 영업별(salesman_email) 키로 제한
        // (by(IP) 면 전 영업이 한 한도 공유). HMAC 으로 이미 인증되므로 상한은 넉넉히.
        RateLimiter::for('board-read', fn ($request) => Limit::perMinute(120)->by((string) $request->query('salesman_email', $request->ip())));
        // 포털은 호출자 파라미터가 없다 — board 의 `salesman_email` 키는 **호출자가 스스로 채우는 값**이라
        //   바꿔가며 부르면 한도가 무력해진다(v1.2 Q6 이 지적한 그 결함). IP 로 건다.
        //   6시간마다 전량 1회라 낮게 잡아도 충분하다.
        RateLimiter::for('portal-read', fn ($request) => Limit::perMinute(30)->by((string) $request->ip()));
        // 🚨 서류 통로는 **따로 센다**(2026-08-27). 같은 버킷에 두면 바이어가 화면을 몇 번 열 때
        //    30/분을 다 써서 **정기 전량 pull 이 429** 로 굶는다. 그 pull 이 미러의 전부이고,
        //    429 는 부분 응답이 아니라 **무응답**이라 `complete:false` 안전핀이 발동조차 못 한다.
        //    (SKILLS §15 NICE 게이트웨이와 같은 형태 — 무거운 호출자 하나가 나머지를 굶긴다.)
        //  · `files` 는 사진이 몇 장이든 **1회 호출**이라 실제 구동량은 「차량 페이지를 연 횟수」다.
        //  · `clearance-set` 은 927KB 양식 7시트를 매번 생성한다 — 상한이 워커 보호선이기도 하다.
        RateLimiter::for('portal-docs', fn ($request) => Limit::perMinute(60)->by((string) $request->ip()));

        // 차량 데이터 export — 2026-06-29 라운드테이블 조건(분3/일100). 파일 반출이라 억제.
        RateLimiter::for('data-export', fn ($request) => [
            Limit::perMinute(3)->by($request->user()?->id ?: $request->ip()),
            Limit::perDay(100)->by($request->user()?->id ?: $request->ip()),
        ]);

        // @krw($amount) — 대시보드 금액 억/만 축약 표시(+정확 금액 title 툴팁). 2026-06-11.
        Blade::directive('krw', fn ($expr) => "<?php echo \\App\\Support\\Money::krwTag($expr); ?>");

        $this->moveIslandPrecompilerAfterVolt();
    }

    /**
     * 🏝️ Livewire 「섬(@island)」 precompiler 를 Volt 의 템플릿 추출 「뒤」로 옮긴다 (2026-09-22).
     *
     * 두 패키지가 같은 Blade 훅(prepareStringsForCompilationUsing)에 등록되는데 Livewire 가 먼저 부팅돼
     * 섬 컴파일러가 **Volt 파일의 PHP 클래스 부분까지** Blade 지시어 정규식으로 훑는다.
     * 차량관리(741KB, 클래스 372KB)는 그 한 번이 **66초**였고 HTML 만이면 **0.04초**다(실측 2026-09-22).
     * Volt 추출이 먼저 돌면 섬 컴파일러는 HTML 만 본다. 순서만 바꾸고 동작은 그대로다.
     * 가드 = VehiclePanelIslandTest::test_the_island_precompiler_runs_after_volt_extracts_the_template.
     */
    protected function moveIslandPrecompilerAfterVolt(): void
    {
        $compiler = $this->app->make('blade.compiler');
        $prop = new \ReflectionProperty($compiler, 'prepareStringsForCompilationUsing');
        $islands = [];
        $others = [];
        foreach ($prop->getValue($compiler) as $callback) {
            $scope = $callback instanceof \Closure
                ? (new \ReflectionFunction($callback))->getClosureScopeClass()?->getName()
                : null;
            if ($scope === SupportIslands::class) {
                $islands[] = $callback;
            } else {
                $others[] = $callback;
            }
        }
        $prop->setValue($compiler, [...$others, ...$islands]);
    }
}
