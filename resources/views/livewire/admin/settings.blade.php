<?php

use App\Models\Setting;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new #[Layout('components.layouts.app')] class extends Component
{
    use WithFileUploads;

    public string $sidebarBrand = '';

    // 서류 양식 세트(=회사) 토글. system=SSANCAR(기본) / heyman / karaba.
    public string $companyTemplateSet = 'system';

    public bool $localeEnEnabled = false;

    public bool $alarmEnabled = false;

    // 무담보 한도 기능 on/off (jin 2026-08-10) — 회사마다 쓰는 곳·안 쓰는 곳이 있다.
    //   ⚠️ 기본 true — 이미 배포된 기능이라 끄면 켜둔 회사의 락이 조용히 풀린다.
    public bool $unsecuredLimitEnabled = true;

    // 바이어 현금 원장 on/off (jin 2026-09-04). 기획 = docs/design/buyer-cash-ledger.md
    //   기본 false — 신규 기능이라 켠 회사에서만 동작한다.
    public bool $buyerCashEnabled = false;

    /** 🤝 B2B 파트너스 on/off (jin 2026-11-02) — 회사별. */
    public bool $b2bPartnersEnabled = false;

    /** 💱 환차·판매잔금 환율 (jin 2026-11-17) — 회사별, 시스템관리자만. 비우면 종전 동작. */
    public string $fxExcludedFrom = '';      // 'Y-m' — 그 귀속월 이상 정산은 판매환율(환차 제외)
    public string $paymentRateAutoFrom = ''; // 'Y-m-d' — 그날부터 판매잔금 환율 칸 숨김 + 전날 마감 자동 기록
    public string $paymentRateKind = 'receive';   // receive(송금 받으실 때) | base(매매기준율)

    /** 📱 카톡자동화 「내 카톡 할 일」 on/off (jin 2026-11-10) — 회사별, 기본 꺼짐. 키는 서버 .env. */
    public bool $kakaoAssistantEnabled = false;

    /** 📱 카톡자동화 수치(jin 11-10 «기능설정에 하루 상한 설정값 없는데?») — 키는 Setting::kakao*() 와 같다(회사 DB 단위) */
    public array $kakaoParams = ['kakao_daily_cost_cap_krw' => 2000, 'kakao_max_new_per_read' => 500, 'kakao_read_days' => 3, 'kakao_window_days' => 3, 'kakao_urgent_hours' => 24, 'kakao_missed_days' => 3];

    public const KAKAO_PARAM_MIN = ['kakao_daily_cost_cap_krw' => 100, 'kakao_max_new_per_read' => 50, 'kakao_read_days' => 1, 'kakao_window_days' => 1, 'kakao_urgent_hours' => 1, 'kakao_missed_days' => 1];

    /** 🧾 내수직원 월정산 on/off (jin 2026-11-03) — 회사별, 기본 ssancarerp 만 켬. 볼 사람은 아래 지정. */
    public bool $domesticPayoutEnabled = false;

    /**
     * 🔒 사내직원관리 공개 범위(jin 2026-11-04) — [칸 키 => [user id 문자열, …]]. 칸 = Salesman::PAYROLL_VIEW_CATEGORIES
     * (내수직원 = 탭 전체 · 나머지 = 급여 항목). 시스템관리자는 지정 없이 본다.
     */
    public array $payrollViewerMatrix = [];

    public bool $assistantEnabled = false;

    /** 🤖 개인 AI 커넥터(직원이 쓰던 ChatGPT 등이 ERP 를 읽는 창구) 스위치 (jin 2026-12-04). 쓸 사람 = 「공개 범위」 표의 「AI 커넥터」 칸. */
    public bool $aiConnectorEnabled = false;

    // 🔒 락 관제 — 돈 흐름 락 토글. lock 키 => bool. 기본값·단일출처 = Setting::LOCK_DEFAULTS.
    public array $lockToggles = [];

    // 🔒 락 수치 — 락별 "필요 입금률(%)". lock 키 => int. 기본값 = Setting::LOCK_PAID_DEFAULTS.
    public array $lockThresholds = [];

    /** 신용도 배점 (jin 2026-08-21) — 4축. 합 100 은 강제하지 않는다(입력 합으로 환산). */
    public array $creditWeights = [];

    // 채권 유예일(선적 전 미수 유예). 기본값 = Setting::RECEIVABLE_GRACE_DEFAULT.
    public int $graceDays = 10;

    // item 9 — 알람 항목별 리드데이("며칠 전"). 항목 추가는 alarmLeadMeta() 에만.
    public array $alarmLeadDays = [];

    // 메일 발송 설정 (Gmail / AWS SES) — 현재 회사(companyTemplateSet) 기준. 앱 비밀번호는 암호화 저장.
    public string $mailChannel = 'gmail';

    public string $mailFromAddress = '';

    public string $mailFromName = '';

    // 🏦 은행 서류 받는 사람 목록(은행·이름·메일) — 회사별 (jin 2026-11-24 «한 사람이 아니야»). 🚫 코드에 주소를 박지 않는다.
    public array $bankRecipients = [['bank' => '', 'name' => '', 'email' => '']];

    public string $mailGmailPassword = '';   // 신규 입력용 — 저장된 비밀번호는 로드하지 않음(비밀 보호)

    public bool $mailGmailPasswordSet = false;

    // 원부조회(carmodoo) 설정 — 로그인 id/담당사원(dNo)·비밀번호(암호화). 서버 1개=회사 1개라 단일 키.
    public string $carmodooId = '';

    public string $carmodooDno = '';

    public string $carmodooPasswd = '';   // 신규 입력용 — 저장값은 로드 안 함

    public bool $carmodooPasswdSet = false;

    // 접속주소·우회프록시 — 회사 추가/경로 변경 시 SSH 없이 여기서 조정. 프록시 비우면 서버 WG 터널 사용.
    public string $carmodooBaseUrl = '';

    public string $carmodooProxy = '';

    // 카카오 알림톡(BizM) 설정 — 현재 회사(set) 기준. userkey 는 암호화 저장.
    public bool $alimtalkEnabled = false;              // 회사 마스터 on/off

    public string $alimtalkUserid = '';

    public string $alimtalkProfile = '';

    public string $alimtalkUserkey = '';               // 신규 입력용 — 저장값은 로드 안 함

    public bool $alimtalkUserkeySet = false;

    // 대체문자 발신번호 — 알림톡 실패 시 BizM 이 이 번호로 LMS 를 대신 보낸다(사전등록 필수).
    public string $alimtalkSmsSender = '';

    public array $alimtalkTmplIds = [];                // code => BizM 템플릿ID

    public array $alimtalkToggles = [];                // code => bool (개별 on/off)

    public string $alimtalkTestPhone = '';             // 테스트 발송 번호
    public string $alimtalkTestCode = 'erp_daily_summary';   // 테스트 발송 템플릿 (jin 2026-08-27)

    // 시스템 장애 텔레그램 (jin 2026-09-11) — 받는 사람이 시스템관리자 1명이라 회사(set) 구분 없이 전역 키.
    // 🚫 알림톡과 섞지 말 것(수신자가 다르다). 상세 = App\Support\TelegramConfig.
    public bool $telegramEnabled = false;              // 마스터 — 끄면 정기·긴급 전부 정지
    public bool $telegramDailySummary = true;          // 매일 요약(🟢 포함). 꺼도 긴급은 나간다
    public string $telegramChatId = '';
    public string $telegramToken = '';                 // 입력칸 — 비우면 기존 토큰 유지
    public bool $telegramTokenSet = false;             // 저장 여부만 표시(값은 안 내려보냄)

    // 아침 점검 항목별 on/off·임계일 — 배포 없이 조정하려고 설정에 둔다(3사 동시배포라 배포가 무겁다).
    public array $healthChecks = [];                   // key => ['on' => bool, 'days' => int]

    // 정산 파라미터 (2026-06-22) — Settlement 차등 tier/비율. key => 값. super 전용 내부설정(i18n 생략).
    public array $settlementParams = [];

    // 자금 현황 — 투입 원금(밑천). 대표 손익 기준선. super만 입력, 추후 통장 정리 후 기입. (jin 2026-07-23)
    public string $capitalPrincipal = '';

    /** 마이너스 통장 한도(원) — 표시 전용. 빈 값 = 안 씀 (jin 2026-08-12). */
    public string $overdraftLimit = '';

    // 도장/서명/로고 역할 3종 — signature(서명), seal(직인), logo(상호 로고). 회사당 1장씩, 슬롯에 재사용.
    // 2026-10-12 — seal2(직인2)·round_seal(도장)은 양도증명서 전용. StampSlots::ROLE_LABELS 와 같은 목록.
    public array $stampRoles = ['signature', 'seal', 'logo', 'seal2', 'round_seal'];

    public $signatureUpload = null;

    public $sealUpload = null;

    public $logoUpload = null;

    public $seal2Upload = null;

    public $roundSealUpload = null;

    public array $stampPaths = [];   // role => 저장 경로|null

    public array $stampUrls = [];    // role => 미리보기 URL|null

    // 사업자등록증 (jin 2026-09-11) — 세금계산서 요청 알림톡이 딜러에게 링크로 전달한다.
    // 🚫 도장과 달리 **PDF** 다(이미지 아님). 화면에 미리보기를 띄우지 않고 등록 여부만 보여준다.
    public $bizCertUpload = null;

    public ?string $bizCertPath = null;

    // 세금계산서 요청 알림톡 본문에 실리는 회사 정보. 회사별로 달라서 설정에서 받는다.
    // 🚫 config/company.php 를 쓰지 말 것 — 싼카 값이 하드코딩된 **단일 회사** 설정이고 이미 죽어 있다
    //    (읽는 코드가 template_set·name_en 뿐이고 은행정보도 낡았다).
    public string $bizCertName = '';        // 사업자등록증상 상호

    public string $bizCertNumber = '';      // 사업자등록번호

    // 슬롯별 위치/크기 — "type::key" => ['doc','slot','role','dx','dy','w','h']
    public array $stampPositions = [];

    public function mount(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $this->sidebarBrand = Setting::get('sidebar_brand', 'SSANCAR') ?: 'SSANCAR';
        $this->companyTemplateSet = Setting::companyTemplateSet();
        $this->localeEnEnabled = (bool) Setting::get('locale_en_enabled', false);
        $this->alarmEnabled = (bool) Setting::get('alarm_enabled', false);
        $this->unsecuredLimitEnabled = Setting::unsecuredLimitEnabled();
        $this->buyerCashEnabled = Setting::buyerCashEnabled();
        $this->b2bPartnersEnabled = Setting::b2bPartnersEnabled();
        $this->fxExcludedFrom = (string) Setting::settlementFxExcludedFrom();
        $this->paymentRateAutoFrom = (string) Setting::paymentRateAutoFrom();
        $this->paymentRateKind = Setting::paymentRateKind();
        $this->kakaoAssistantEnabled = Setting::kakaoAssistantEnabled();
        $this->kakaoParams = ['kakao_daily_cost_cap_krw' => Setting::kakaoDailyCostCapKrw(), 'kakao_max_new_per_read' => Setting::kakaoMaxNewPerRead(), 'kakao_read_days' => Setting::kakaoReadDays(),
            'kakao_window_days' => Setting::kakaoWindowDays(), 'kakao_urgent_hours' => Setting::kakaoUrgentHours(), 'kakao_missed_days' => Setting::kakaoMissedDays()];
        $this->domesticPayoutEnabled = Setting::domesticPayoutEnabled();
        $this->loadPayrollViewerMatrix();
        $this->assistantEnabled = (bool) Setting::get('assistant_enabled', false);
        $this->aiConnectorEnabled = \App\Support\AiConnector::enabled();
        foreach (Setting::LOCK_DEFAULTS as $lock => $default) {
            $this->lockToggles[$lock] = Setting::lockEnabled($lock);
        }
        foreach (Setting::LOCK_PAID_DEFAULTS as $lock => $default) {
            $this->lockThresholds[$lock] = Setting::lockRequiredPaidPct($lock);
        }
        $this->creditWeights = \App\Services\BuyerCreditScore::weights();
        $this->graceDays = Setting::graceDays();
        foreach ($this->alarmLeadMeta() as $k => $m) {
            $this->alarmLeadDays[$k] = (int) Setting::get($m['key'], $m['default']);
        }
        $this->loadMailSettings();
        $this->loadCarmodooSettings();
        $this->loadAlimtalkSettings();
        $this->loadTelegramSettings();
        foreach (\App\Models\Settlement::PARAM_DEFAULTS as $key => $default) {
            $this->settlementParams[$key] = (int) Setting::get($key, $default);
        }
        $cp = Setting::get(\App\Services\CapitalStatusService::PRINCIPAL_KEY);
        $this->capitalPrincipal = ($cp === null || $cp === '') ? '' : (string) $cp;
        $od = Setting::get(\App\Services\CapitalStatusService::OVERDRAFT_KEY);
        $this->overdraftLimit = ($od === null || $od === '') ? '' : (string) $od;
        $this->refreshStamps();
        $this->refreshBizCert();
        $this->loadStampPositions();
    }

    /** 정산 파라미터 화면 메타 (라벨/힌트) — blade foreach. */
    public function settlementParamMeta(): array
    {
        return [
            'settlement_freelance_ratio' => ['label' => '프리랜서 정산 비율 (%)', 'hint' => '총마진 × 이 비율. 기본 50'],
            'settlement_freelance_document_fee' => ['label' => '프리랜서 서류비 (원)', 'hint' => '실지급액에서 차감. 기본 50,000'],
            'settlement_employee_high_threshold' => ['label' => '사내직원 고율 트리거 — 매입금액 ≥ (원)', 'hint' => '이 매입금액 이상이면 비율제 적용. 기본 100,000,000(1억)'],
            'settlement_employee_high_rate' => ['label' => '사내직원 고율 (%)', 'hint' => '위 트리거 시 총마진 × 이 비율. 기본 25'],
            'settlement_employee_margin_threshold' => ['label' => '사내직원 건당 분기 — 총마진 (원)', 'hint' => '총마진이 이 값 미만/이상으로 건당액 분기. 기본 1,000,000(100만)'],
            'settlement_employee_amount_low' => ['label' => '사내직원 건당 — 총마진 기준 미만 (원)', 'hint' => '기본 100,000'],
            'settlement_employee_amount_high' => ['label' => '사내직원 건당 — 총마진 기준 이상 (원)', 'hint' => '기본 200,000'],
            'settlement_employee_inherited_amount' => ['label' => '사내직원 건당 — 승계 바이어 (원)', 'hint' => '퇴사자에게서 승계받은 바이어 건. 차등 정산보다 우선. 기본 50,000'],
            'settlement_vat_margin_rate' => ['label' => '부가세마진율 (%)', 'hint' => '구입금액 × 이 비율 = 부가세마진. 기본 9'],
            'settlement_total_margin_vat_deduct' => ['label' => '총마진 부가세 차감율 (%)', 'hint' => '총마진에서 부가세 차감 (총마진 × (100−이 값)/100). 기본 10 (= ×0.9)'],
        ];
    }

    public function saveSettlementParams(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $meta = $this->settlementParamMeta();
        foreach (\App\Models\Settlement::PARAM_DEFAULTS as $key => $default) {
            $val = max(0, (int) ($this->settlementParams[$key] ?? $default));
            Setting::updateOrCreate(
                ['key' => $key],
                ['value' => (string) $val, 'type' => 'integer', 'description' => '정산 파라미터 — '.($meta[$key]['label'] ?? $key)],
            );
            $this->settlementParams[$key] = $val;
        }
        \App\Models\Settlement::flushParamMemo();
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    /** 투입 원금(밑천) 저장 — super만. 대표 손익 기준선. (jin 2026-07-23) */
    public function saveCapitalPrincipal(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        // ⚠️ 원금을 비우는 경로가 아래에서 조기 return 하므로 **먼저** 저장한다 —
        //    뒤에 두면 "원금 지우고 한도만 넣기" 가 조용히 안 먹는다.
        $this->saveOverdraftLimit();

        $raw = str_replace([',', ' '], '', $this->capitalPrincipal);
        if ($raw === '') {
            Setting::where('key', \App\Services\CapitalStatusService::PRINCIPAL_KEY)->delete();
            $this->capitalPrincipal = '';
            $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');

            return;
        }
        $val = max(0, (int) $raw);
        Setting::updateOrCreate(
            ['key' => \App\Services\CapitalStatusService::PRINCIPAL_KEY],
            ['value' => (string) $val, 'type' => 'integer', 'description' => '자금 현황 — 투입 원금(밑천, KRW). 대표 손익 기준선'],
        );
        $this->capitalPrincipal = (string) $val;
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    /** 마이너스 통장 한도 저장 — 원금과 같은 [저장] 버튼에 묶여 있다(한 카드 안이라 버튼이 둘이면 헷갈린다). */
    private function saveOverdraftLimit(): void
    {
        $raw = str_replace([',', ' '], '', $this->overdraftLimit);
        if ($raw === '') {
            Setting::where('key', \App\Services\CapitalStatusService::OVERDRAFT_KEY)->delete();
            $this->overdraftLimit = '';

            return;
        }
        $val = max(0, (int) $raw);
        Setting::updateOrCreate(
            ['key' => \App\Services\CapitalStatusService::OVERDRAFT_KEY],
            ['value' => (string) $val, 'type' => 'integer', 'description' => '자금 현황 — 마이너스 통장 한도(KRW). 표시 전용'],
        );
        $this->overdraftLimit = (string) $val;
    }

    // 현재 회사 표시명 (메일 설정 라벨용).
    public function currentCompanyLabel(): string
    {
        $set = Setting::companyTemplateSet();

        return $this->companyTemplateSetOptions()[$set] ?? $set;
    }

    // 메일 발송 설정 로드 — 현재 회사(set) 기준. 저장된 앱 비밀번호는 값 대신 존재여부만.
    private function loadMailSettings(): void
    {
        $set = Setting::companyTemplateSet();
        $this->mailChannel = Setting::get("mail_channel_{$set}", 'gmail') ?: 'gmail';
        $this->mailFromAddress = Setting::get("mail_from_address_{$set}", '') ?: '';
        $this->mailFromName = Setting::get("mail_from_name_{$set}", '') ?: '';
        $this->mailGmailPasswordSet = (bool) Setting::get("mail_gmail_app_password_{$set}");
        $this->loadBankRecipients();
        $this->mailGmailPassword = '';
    }

    // 메일 발송 설정 저장 — super 전용. 앱 비밀번호는 신규 입력이 있을 때만 암호화 갱신(공백=기존 유지).
    public function saveMail(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }

        $channel = in_array($this->mailChannel, ['gmail', 'ses'], true) ? $this->mailChannel : 'gmail';
        $from = trim($this->mailFromAddress);
        $name = trim($this->mailFromName);
        $newPassword = str_replace(' ', '', trim($this->mailGmailPassword));

        if ($from === '') {
            $this->addError('mailFromAddress', __('feature_settings.mail_from_required'));

            return;
        }
        if (! filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $this->addError('mailFromAddress', __('feature_settings.mail_from_invalid'));

            return;
        }
        // Gmail 방식 + 저장된 비번 없음 + 신규 입력도 없음 → 요구
        if ($channel === 'gmail' && ! $this->mailGmailPasswordSet && $newPassword === '') {
            $this->addError('mailGmailPassword', __('feature_settings.mail_password_required'));

            return;
        }

        $set = Setting::companyTemplateSet();
        Setting::updateOrCreate(['key' => "mail_channel_{$set}"], ['value' => $channel, 'type' => 'string', 'description' => "메일 발송 방식 ({$set}) — gmail/ses"]);
        Setting::updateOrCreate(['key' => "mail_from_address_{$set}"], ['value' => $from, 'type' => 'string', 'description' => "메일 발신 주소 ({$set})"]);
        Setting::updateOrCreate(['key' => "mail_from_name_{$set}"], ['value' => $name, 'type' => 'string', 'description' => "메일 발신 표시명 ({$set})"]);

        if ($newPassword !== '') {
            Setting::updateOrCreate(
                ['key' => "mail_gmail_app_password_{$set}"],
                ['value' => \Illuminate\Support\Facades\Crypt::encryptString($newPassword), 'type' => 'string', 'description' => "Gmail 앱 비밀번호(암호화) ({$set})"],
            );
        }

        $this->mailChannel = $channel;
        $this->mailFromAddress = $from;
        $this->mailFromName = $name;
        $this->loadMailSettings();
        $this->dispatch('notify', message: __('feature_settings.mail_saved'), type: 'success');
    }

    public function addBankRecipient(): void
    {
        $this->bankRecipients[] = ['bank' => '', 'name' => '', 'email' => ''];
    }

    public function removeBankRecipient(int $i): void
    {
        unset($this->bankRecipients[$i]);
        $this->bankRecipients = array_values($this->bankRecipients) ?: [['bank' => '', 'name' => '', 'email' => '']];
    }

    // 🏦 은행 서류 받는 사람 목록 저장 — super 전용. 세 칸이 다 빈 줄은 버린다. 비우면 모달에서 보낼 수 없다.
    public function saveBankMailTo(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $this->resetErrorBag('bankRecipients');
        $rows = collect($this->bankRecipients)
            ->map(fn ($r) => ['bank' => trim((string) ($r['bank'] ?? '')), 'name' => trim((string) ($r['name'] ?? '')), 'email' => trim((string) ($r['email'] ?? ''))])
            ->filter(fn ($r) => $r['bank'] !== '' || $r['name'] !== '' || $r['email'] !== '')
            ->values();
        foreach ($rows as $i => $r) {
            if (! filter_var($r['email'], FILTER_VALIDATE_EMAIL)) {
                $this->addError('bankRecipients', __('feature_settings.mail_from_invalid').' ('.($i + 1).')');

                return;
            }
        }
        if ($rows->pluck('email')->map(fn ($e) => mb_strtolower($e))->duplicates()->isNotEmpty()) {
            $this->addError('bankRecipients', __('feature_settings.bank_mail_dup'));

            return;
        }
        $set = Setting::companyTemplateSet();
        // 🚫 type 'json' 금지 — settings.type 은 enum(boolean·string·integer), 운영 MySQL 에서 저장이 죽는다(§8 #36, 로컬 11-24)
        Setting::updateOrCreate(['key' => "bank_mail_recipients_{$set}"], ['value' => json_encode($rows->all(), JSON_UNESCAPED_UNICODE), 'type' => 'string', 'description' => "은행 서류 받는 사람 목록 ({$set})"]);
        $this->loadBankRecipients();
        $this->dispatch('notify', message: __('feature_settings.bank_mail_saved'), type: 'success');
    }

    private function loadBankRecipients(): void
    {
        $this->bankRecipients = \App\Services\BankRemittanceService::recipients() ?: [['bank' => '', 'name' => '', 'email' => '']];
    }

    private function loadCarmodooSettings(): void
    {
        $this->carmodooId = (string) (Setting::get('carmodoo_id', '') ?: '');
        $this->carmodooDno = (string) (Setting::get('carmodoo_dno', '') ?: '');
        $this->carmodooPasswdSet = (bool) Setting::get('carmodoo_passwd');
        $this->carmodooPasswd = '';
        $this->carmodooBaseUrl = (string) (Setting::get('carmodoo_base_url') ?: config('services.carmodoo.base_url', 'https://sh.carmodoo.com'));
        $this->carmodooProxy = (string) (Setting::get('carmodoo_proxy', '') ?: '');
    }

    // 원부조회 계정 저장 — super 전용. 비밀번호는 신규 입력이 있을 때만 암호화 갱신(공백=기존 유지).
    public function saveCarmodoo(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }

        $id = trim($this->carmodooId);
        $dno = preg_replace('/\D/', '', (string) $this->carmodooDno);
        $newPassword = trim($this->carmodooPasswd);
        $baseUrl = rtrim(trim($this->carmodooBaseUrl), '/');
        $proxy = trim($this->carmodooProxy);

        if ($id === '') {
            $this->addError('carmodooId', __('feature_settings.carmodoo_id_required'));

            return;
        }
        if (! $this->carmodooPasswdSet && $newPassword === '') {
            $this->addError('carmodooPasswd', __('feature_settings.carmodoo_password_required'));

            return;
        }
        if ($baseUrl !== '' && ! filter_var($baseUrl, FILTER_VALIDATE_URL)) {
            $this->addError('carmodooBaseUrl', __('feature_settings.carmodoo_base_url_invalid'));

            return;
        }

        Setting::updateOrCreate(['key' => 'carmodoo_id'], ['value' => $id, 'type' => 'string', 'description' => '원부조회(carmodoo) 로그인 아이디']);
        Setting::updateOrCreate(['key' => 'carmodoo_dno'], ['value' => $dno, 'type' => 'string', 'description' => '원부조회 담당사원 코드(dNo)']);
        Setting::updateOrCreate(['key' => 'carmodoo_base_url'], ['value' => $baseUrl, 'type' => 'string', 'description' => '원부조회 접속 주소']);
        Setting::updateOrCreate(['key' => 'carmodoo_proxy'], ['value' => $proxy, 'type' => 'string', 'description' => '원부조회 우회 프록시(비우면 서버 WG 터널)']);
        if ($newPassword !== '') {
            Setting::updateOrCreate(
                ['key' => 'carmodoo_passwd'],
                ['value' => \Illuminate\Support\Facades\Crypt::encryptString($newPassword), 'type' => 'string', 'description' => '원부조회 비밀번호(암호화)'],
            );
        }

        $this->loadCarmodooSettings();
        $this->dispatch('notify', message: __('feature_settings.carmodoo_saved'), type: 'success');
    }

    private function loadTelegramSettings(): void
    {
        $cfg = \App\Support\TelegramConfig::active();
        $this->telegramEnabled = $cfg->enabled;
        $this->telegramDailySummary = $cfg->dailySummary;
        $this->telegramChatId = $cfg->chatId;
        $this->telegramTokenSet = $cfg->token !== null && $cfg->token !== '';
        $this->telegramToken = '';   // 값은 화면으로 안 내려보낸다

        $this->healthChecks = [];
        foreach (array_keys(\App\Services\SystemHealthReport::CHECKS) as $k) {
            $this->healthChecks[$k] = [
                'on' => \App\Services\SystemHealthReport::enabled($k),
                'days' => \App\Services\SystemHealthReport::days($k),
            ];
        }
    }

    /**
     * 시스템 장애 텔레그램 저장 — super 전용. 토큰은 **새로 입력했을 때만** 갱신한다(공백=기존 유지).
     * carmodoo 비번·알림톡 userkey 와 같은 형태.
     */
    public function saveTelegram(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }

        $newToken = trim($this->telegramToken);
        $chatId = trim($this->telegramChatId);

        // 켜려면 설정이 끝나 있어야 한다 — 「켰는데 아무것도 안 온다」를 만들지 않는다.
        if ($this->telegramEnabled && $chatId === '') {
            $this->addError('telegramChatId', __('feature_settings.telegram_chat_id_required'));

            return;
        }
        if ($this->telegramEnabled && ! $this->telegramTokenSet && $newToken === '') {
            $this->addError('telegramToken', __('feature_settings.telegram_token_required'));

            return;
        }

        Setting::updateOrCreate(['key' => 'telegram_chat_id'], ['value' => $chatId, 'type' => 'string', 'description' => '시스템 장애 텔레그램 chat_id']);
        Setting::updateOrCreate(['key' => 'telegram_enabled'], ['value' => $this->telegramEnabled ? '1' : '0', 'type' => 'boolean', 'description' => '시스템 장애 텔레그램 마스터 on/off']);
        Setting::updateOrCreate(['key' => 'telegram_daily_summary'], ['value' => $this->telegramDailySummary ? '1' : '0', 'type' => 'boolean', 'description' => '시스템 장애 텔레그램 매일 요약 on/off']);
        if ($newToken !== '') {
            Setting::updateOrCreate(
                ['key' => 'telegram_bot_token'],
                ['value' => \Illuminate\Support\Facades\Crypt::encryptString($newToken), 'type' => 'string', 'description' => '시스템 장애 텔레그램 봇 토큰(암호화)'],
            );
        }

        foreach (\App\Services\SystemHealthReport::CHECKS as $k => $def) {
            $on = (bool) ($this->healthChecks[$k]['on'] ?? $def['default_on']);
            // 임계 0 은 「즉시 X」가 되어 매일 빨개진다 — 최소 1 로 눌러 사고를 막는다.
            $days = max(1, (int) ($this->healthChecks[$k]['days'] ?? $def['days']));
            Setting::updateOrCreate(['key' => "health_check_{$k}_enabled"], ['value' => $on ? '1' : '0', 'type' => 'boolean', 'description' => "아침 점검 항목 on/off ({$k})"]);
            Setting::updateOrCreate(['key' => "health_check_{$k}_days"], ['value' => (string) $days, 'type' => 'integer', 'description' => "아침 점검 임계일 ({$k})"]);
        }

        $this->loadTelegramSettings();
        $this->dispatch('notify', message: __('feature_settings.telegram_saved'), type: 'success');
    }

    /**
     * 테스트 발송 — 저장된 설정으로 실제 1통 보낸다. **마스터가 꺼져 있어도 보낸다**(force):
     * 설정을 막 넣은 사람이 도착을 확인해야 켤지 말지 정할 수 있다.
     */
    public function sendTelegramTest(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }

        $notifier = \App\Services\TelegramNotifier::active();
        if (! $notifier->config()->isConfigured()) {
            $this->dispatch('notify', message: __('feature_settings.telegram_not_configured'), type: 'warning');

            return;
        }

        $ok = $notifier->send(__('feature_settings.telegram_test_title'), __('feature_settings.telegram_test_body'), force: true);

        $this->dispatch('notify',
            message: $ok ? __('feature_settings.telegram_test_sent') : __('feature_settings.telegram_test_failed'),
            type: $ok ? 'success' : 'error');
    }

    /** 알림톡 11종 메타 (blade foreach — code/이름/수신자). */
    public function alimtalkTemplateMeta(): array
    {
        $meta = [];
        foreach (\App\Support\AlimtalkTemplates::TEMPLATES as $code => $t) {
            $meta[$code] = ['name' => $t['name'], 'recipient' => $t['recipient']];
        }

        return $meta;
    }

    // 알림톡 설정 로드 — 현재 회사(set) 기준. userkey 는 값 대신 존재여부만.
    private function loadAlimtalkSettings(): void
    {
        $set = Setting::companyTemplateSet();
        $this->alimtalkEnabled = (bool) Setting::get("alimtalk_enabled_{$set}", false);
        $this->alimtalkUserid = Setting::get("alimtalk_userid_{$set}", '') ?: '';
        $this->alimtalkProfile = Setting::get("alimtalk_profile_{$set}", '') ?: '';
        $this->alimtalkUserkeySet = (bool) Setting::get("alimtalk_userkey_{$set}");
        $this->alimtalkSmsSender = Setting::get("alimtalk_sms_sender_{$set}", '') ?: '';
        $this->alimtalkUserkey = '';
        $this->alimtalkTmplIds = [];
        $this->alimtalkToggles = [];
        foreach (array_keys(\App\Support\AlimtalkTemplates::TEMPLATES) as $code) {
            $this->alimtalkTmplIds[$code] = Setting::get("alimtalk_tmpl_{$code}_{$set}", '') ?: '';
            $this->alimtalkToggles[$code] = (bool) Setting::get("alimtalk_toggle_{$code}_{$set}", true);
        }
    }

    // 알림톡 설정 저장 — super 전용. userkey 는 신규 입력이 있을 때만 암호화 갱신(공백=기존 유지).
    public function saveAlimtalk(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }

        $set = Setting::companyTemplateSet();
        $userid = trim($this->alimtalkUserid);
        $profile = trim($this->alimtalkProfile);
        $newUserkey = trim($this->alimtalkUserkey);

        Setting::updateOrCreate(['key' => "alimtalk_enabled_{$set}"], ['value' => $this->alimtalkEnabled ? '1' : '0', 'type' => 'boolean', 'description' => "알림톡 사용 ({$set})"]);
        Setting::updateOrCreate(['key' => "alimtalk_userid_{$set}"], ['value' => $userid, 'type' => 'string', 'description' => "알림톡 BizM userid ({$set})"]);
        Setting::updateOrCreate(['key' => "alimtalk_profile_{$set}"], ['value' => $profile, 'type' => 'string', 'description' => "알림톡 발신프로필키 ({$set})"]);
        // 숫자만 남긴다 — BizM 은 하이픈 없는 형태를 받는다.
        Setting::updateOrCreate(['key' => "alimtalk_sms_sender_{$set}"], ['value' => preg_replace('/\D+/', '', $this->alimtalkSmsSender), 'type' => 'string', 'description' => "대체문자 발신번호 ({$set})"]);

        if ($newUserkey !== '') {
            Setting::updateOrCreate(
                ['key' => "alimtalk_userkey_{$set}"],
                ['value' => \Illuminate\Support\Facades\Crypt::encryptString($newUserkey), 'type' => 'string', 'description' => "알림톡 userkey(암호화) ({$set})"],
            );
        }

        foreach (array_keys(\App\Support\AlimtalkTemplates::TEMPLATES) as $code) {
            Setting::updateOrCreate(['key' => "alimtalk_tmpl_{$code}_{$set}"], ['value' => trim($this->alimtalkTmplIds[$code] ?? ''), 'type' => 'string', 'description' => "알림톡 템플릿ID {$code} ({$set})"]);
            Setting::updateOrCreate(['key' => "alimtalk_toggle_{$code}_{$set}"], ['value' => ! empty($this->alimtalkToggles[$code]) ? '1' : '0', 'type' => 'boolean', 'description' => "알림톡 {$code} on/off ({$set})"]);
        }

        $this->loadAlimtalkSettings();
        $this->dispatch('notify', message: __('feature_settings.alimtalk_saved'), type: 'success');
    }

    /**
     * 테스트 발송 옵션 — **등록(tmplId)된 템플릿만** 뜬다. 안 보이면 아직 승인·입력 전이라는 뜻이다.
     * 목록·변수 모두 AlimtalkTestVars 단일 출처 — 템플릿이 늘어도 여기를 안 고쳐도 된다.
     */
    #[Computed]
    public function alimtalkTestOptions(): array
    {
        return \App\Support\AlimtalkTestVars::options(\App\Support\AlimtalkConfig::active());
    }

    // 테스트 발송 — 고른 템플릿을 입력 번호로. 결과 상태를 토스트로 안내.
    public function sendTestAlimtalk(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }

        $log = \App\Services\BizmAlimtalkService::active()
            ->sendTest($this->alimtalkTestPhone, $this->alimtalkTestCode);

        if ($log->status === 'sent') {
            $this->dispatch('notify', message: __('feature_settings.alimtalk_test_sent'), type: 'success');
        } else {
            $this->dispatch('notify', message: __('feature_settings.alimtalk_test_failed', ['reason' => $log->error ?: $log->status]), type: 'error');
        }
    }

    // 현재 template_set(=회사) — 기능설정 토글(company_template_set) 따라감. 도장도 선택 회사 기준.
    private function stampSet(): string
    {
        return Setting::companyTemplateSet();
    }

    // UI 슬롯 메타 — blade 에서 foreach.
    public function stampSlots(): array
    {
        return [
            ['role' => 'signature', 'prop' => 'signatureUpload', 'label' => __('feature_settings.stamp_signature_label'), 'sub' => __('feature_settings.stamp_signature_sub')],
            ['role' => 'seal', 'prop' => 'sealUpload', 'label' => __('feature_settings.stamp_seal_label'), 'sub' => __('feature_settings.stamp_seal_sub')],
            ['role' => 'logo', 'prop' => 'logoUpload', 'label' => __('feature_settings.stamp_logo_label'), 'sub' => __('feature_settings.stamp_logo_sub')],
            ['role' => 'seal2', 'prop' => 'seal2Upload', 'label' => __('feature_settings.stamp_seal2_label'), 'sub' => __('feature_settings.stamp_seal2_sub')],
            ['role' => 'round_seal', 'prop' => 'roundSealUpload', 'label' => __('feature_settings.stamp_round_seal_label'), 'sub' => __('feature_settings.stamp_round_seal_sub')],
        ];
    }

    // 슬롯별 위치/크기 로드 — 현재 회사(set) 기준. Setting override 없으면 슬롯 기본값.
    private function loadStampPositions(): void
    {
        $set = $this->stampSet();
        $this->stampPositions = [];
        foreach (\App\Services\Documents\StampSlots::all($set) as $type => $slots) {
            foreach ($slots as $slot) {
                $pos = \App\Services\Documents\StampSlots::position($set, $type, $slot);
                $this->stampPositions[$type.'::'.$slot['key']] = [
                    'doc' => \App\Services\Documents\StampSlots::DOC_LABELS[$type] ?? $type,
                    'slot' => $slot['sheet'].' · '.(\App\Services\Documents\StampSlots::ROLE_LABELS[$slot['role']] ?? $slot['role']),
                    'role' => $slot['role'],
                    'dx' => $pos['dx'], 'dy' => $pos['dy'], 'w' => $pos['w'], 'h' => $pos['h'],
                ];
            }
        }
    }

    /** blade 표시용 — 서류별 그룹핑된 슬롯 위치. */
    public function stampPositionGroups(): array
    {
        $groups = [];
        foreach ($this->stampPositions as $key => $p) {
            $groups[$p['doc']][$key] = $p;
        }

        return $groups;
    }

    // 슬롯 위치/크기 일괄 저장 — super 전용. stamp_pos_{set}_{type}_{key} = {dx,dy,w,h} JSON.
    public function saveStampPositions(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $set = $this->stampSet();
        foreach (\App\Services\Documents\StampSlots::all($set) as $type => $slots) {
            foreach ($slots as $slot) {
                $k = $type.'::'.$slot['key'];
                $p = $this->stampPositions[$k] ?? null;
                if (! $p) {
                    continue;
                }
                $json = json_encode([
                    'dx' => max(0, (int) $p['dx']),
                    'dy' => max(0, (int) $p['dy']),
                    'w' => max(1, (int) $p['w']),
                    'h' => max(1, (int) $p['h']),
                ]);
                Setting::updateOrCreate(
                    ['key' => "stamp_pos_{$set}_{$type}_{$slot['key']}"],
                    ['value' => $json, 'type' => 'string', 'description' => "도장 위치 {$type}/{$slot['key']} ({$set})"],
                );
            }
        }
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    /** 사업자등록증 등록 상태 — 경로만 본다(PDF 라 미리보기 없음). */
    private function refreshBizCert(): void
    {
        $path = Setting::get('biz_cert_'.$this->stampSet());
        // 파일이 사라졌는데 Setting 만 남은 경우를 「없음」으로 본다 — 화면이 거짓말하면 안 된다.
        $this->bizCertPath = ($path && Storage::disk(config('filesystems.vehicle_docs_disk'))->exists($path)) ? $path : null;
        $this->bizCertName = (string) (Setting::get('biz_cert_name_'.$this->stampSet(), '') ?: '');
        $this->bizCertNumber = (string) (Setting::get('biz_cert_number_'.$this->stampSet(), '') ?: '');
    }

    /** 상호·사업자등록번호 저장 — 세금계산서 요청 알림톡 본문이 쓴다. */
    public function saveBizCertInfo(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $set = $this->stampSet();
        Setting::updateOrCreate(['key' => 'biz_cert_name_'.$set], ['value' => trim($this->bizCertName), 'type' => 'string', 'description' => '사업자등록증 상호 ('.$set.')']);
        Setting::updateOrCreate(['key' => 'biz_cert_number_'.$set], ['value' => trim($this->bizCertNumber), 'type' => 'string', 'description' => '사업자등록번호 ('.$set.')']);
        $this->refreshBizCert();
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    public function updatedBizCertUpload(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $this->validate(
            ['bizCertUpload' => 'mimes:pdf|max:10240'],
            ['bizCertUpload' => __('feature_settings.biz_cert_invalid')],
        );
        $this->storeBizCert($this->bizCertUpload);
        $this->bizCertUpload = null;
    }

    /**
     * 사업자등록증 저장 — 도장(storeStamp)과 **같은 3단 순서**를 지킨다:
     *   ① storeAs 반환값 + exists() 둘 다 확인 (디스크가 'throw' => false 라 실패해도 예외가 아니다.
     *      게다가 Livewire 는 저장에 실패해도 경로를 돌려준다 — SKILLS §8 #47·#47-B)
     *   ② 실패하면 DB 를 안 건드리고 **옛 파일을 그대로 둔 채** 빠진다
     *   ③ 성공한 뒤에만 옛 파일을 지운다
     * 🚫 순서를 바꾸지 말 것 — 업로드가 실패하면 등록증이 한 장도 없는 상태가 되고,
     *    그러면 딜러에게 나간 링크가 통째로 404 가 된다.
     */
    private function storeBizCert($file): void
    {
        $set = $this->stampSet();
        $diskName = config('filesystems.vehicle_docs_disk');
        $disk = Storage::disk($diskName);
        $old = Setting::get('biz_cert_'.$set);

        $path = $file->storeAs('biz-certs/'.$set, 'business-registration.pdf', $diskName);

        if (! $path || ! $disk->exists($path)) {
            \Log::warning('사업자등록증 업로드 실패 — 기존 파일 유지', ['set' => $set]);
            $this->dispatch('notify', message: __('feature_settings.biz_cert_upload_failed'), type: 'error');

            return;
        }

        if ($old && $old !== $path) {
            $disk->delete($old);
        }

        Setting::updateOrCreate(
            ['key' => 'biz_cert_'.$set],
            ['value' => $path, 'type' => 'string', 'description' => '사업자등록증 ('.$set.')'],
        );
        $this->refreshBizCert();
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    public function removeBizCert(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $set = $this->stampSet();
        if ($old = Setting::get('biz_cert_'.$set)) {
            Storage::disk(config('filesystems.vehicle_docs_disk'))->delete($old);
        }
        Setting::where('key', 'biz_cert_'.$set)->delete();
        $this->refreshBizCert();
        $this->dispatch('notify', message: __('feature_settings.biz_cert_removed'), type: 'success');
    }

    private function refreshStamps(): void
    {
        $set = $this->stampSet();
        $disk = Storage::disk(config('filesystems.vehicle_docs_disk'));
        foreach ($this->stampRoles as $role) {
            $path = Setting::get('stamp_'.$set.'_'.$role);
            $this->stampPaths[$role] = $path;
            $this->stampUrls[$role] = null;
            if ($path) {
                try {
                    if ($disk->exists($path)) {
                        // 운영 private S3 는 ->url() 이 403 → 미리보기 깨짐. VehicleDocUrl 이 S3 면
                        // 임시 서명URL, 로컬이면 일반 URL 로 분기(사진/서류와 동일 단일출처).
                        $this->stampUrls[$role] = \App\Support\VehicleDocUrl::for($path);
                    }
                } catch (\Throwable $e) {
                    $this->stampUrls[$role] = null;   // 미리보기 URL 미지원 디스크 — 상태만 표시
                }
            }
        }
    }

    private function storeStamp(string $role, $file): void
    {
        $set = $this->stampSet();
        $disk = Storage::disk(config('filesystems.vehicle_docs_disk'));
        $old = Setting::get('stamp_'.$set.'_'.$role);

        // 🚨 순서가 중요하다 (2026-08-10) — 예전엔 **옛 도장을 먼저 지우고** 저장했다.
        //   storeAs 는 실패해도 예외가 아니라 false 를 리턴하므로(디스크 'throw' => false),
        //   업로드가 실패하면 도장이 **한 장도 없는 상태**가 되고 Setting 엔 빈 값이 박혔다.
        //   도장은 3사 전 서류에 찍히는 것이라 피해가 넓다. 저장에 성공한 뒤에만 옛것을 지운다.
        $ext = strtolower($file->getClientOriginalExtension() ?: 'png');
        $path = $file->storeAs('stamps/'.$set, $role.'.'.$ext, config('filesystems.vehicle_docs_disk'));

        // exists() 까지 보는 이유 = SKILLS §8 #47-B — Livewire 는 저장에 실패해도 경로를 돌려준다.
        if (! $path || ! \Illuminate\Support\Facades\Storage::disk(config('filesystems.vehicle_docs_disk'))->exists($path)) {
            \Log::warning('도장 업로드 실패 — 기존 도장 유지', ['role' => $role, 'set' => $set]);
            $this->dispatch('notify', message: __('feature_settings.stamp_upload_failed'), type: 'error');

            return;
        }

        // 확장자가 바뀌어 경로가 달라진 경우에만 옛 파일 제거.
        //   같은 경로면 방금 덮어쓴 새 파일이므로 지우면 안 된다.
        if ($old && $old !== $path) {
            $disk->delete($old);
        }

        Setting::updateOrCreate(
            ['key' => 'stamp_'.$set.'_'.$role],
            ['value' => $path, 'type' => 'string', 'description' => '서류 도장/서명 ('.$role.', '.$set.')'],
        );
        $this->refreshStamps();
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    public function updatedSignatureUpload(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $this->validate(['signatureUpload' => 'image|mimes:png,jpg,jpeg|max:2048'], ['signatureUpload' => __('feature_settings.stamp_invalid')]);
        $this->storeStamp('signature', $this->signatureUpload);
        $this->signatureUpload = null;
    }

    public function updatedSealUpload(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $this->validate(['sealUpload' => 'image|mimes:png,jpg,jpeg|max:2048'], ['sealUpload' => __('feature_settings.stamp_invalid')]);
        $this->storeStamp('seal', $this->sealUpload);
        $this->sealUpload = null;
    }

    public function updatedLogoUpload(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $this->validate(['logoUpload' => 'image|mimes:png,jpg,jpeg|max:2048'], ['logoUpload' => __('feature_settings.stamp_invalid')]);
        $this->storeStamp('logo', $this->logoUpload);
        $this->logoUpload = null;
    }

    public function updatedSeal2Upload(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $this->validate(['seal2Upload' => 'image|mimes:png,jpg,jpeg|max:2048'], ['seal2Upload' => __('feature_settings.stamp_invalid')]);
        $this->storeStamp('seal2', $this->seal2Upload);
        $this->seal2Upload = null;
    }

    public function updatedRoundSealUpload(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $this->validate(['roundSealUpload' => 'image|mimes:png,jpg,jpeg|max:2048'], ['roundSealUpload' => __('feature_settings.stamp_invalid')]);
        $this->storeStamp('round_seal', $this->roundSealUpload);
        $this->roundSealUpload = null;
    }

    public function removeStamp(string $role): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        if (! in_array($role, $this->stampRoles, true)) {
            return;
        }
        $set = $this->stampSet();
        if ($old = Setting::get('stamp_'.$set.'_'.$role)) {
            Storage::disk(config('filesystems.vehicle_docs_disk'))->delete($old);
        }
        Setting::where('key', 'stamp_'.$set.'_'.$role)->delete();
        $this->refreshStamps();
        $this->dispatch('notify', message: __('feature_settings.stamp_removed'), type: 'success');
    }

    public function save(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }

        $brand = trim($this->sidebarBrand);
        if (mb_strlen($brand) > 12) {
            $brand = mb_substr($brand, 0, 12);
        }
        if ($brand === '') {
            $brand = 'SSANCAR';
        }

        Setting::updateOrCreate(
            ['key' => 'sidebar_brand'],
            [
                'value' => $brand,
                'type' => 'string',
                'description' => '사이드바 헤더 브랜드 텍스트 (최대 12자)',
            ],
        );

        $this->sidebarBrand = $brand;
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    // i18n Phase 0 — 영어 활성/비활성 즉시 저장. super가 끄면 다음 요청부터 전사 한국어 복귀.
    public function updatedLocaleEnEnabled(bool $value): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }

        Setting::updateOrCreate(
            ['key' => 'locale_en_enabled'],
            [
                'value' => $value ? '1' : '0',
                'type' => 'boolean',
                'description' => '영어 UI 활성화 (다국어)',
            ],
        );

        // 사이드바·상단바(언어 스위처)는 이 컴포넌트 밖 blade라 갱신 못 함 → 풀 리로드로 즉시 반영.
        session()->flash('locale_toggle', $value
            ? __('feature_settings.locale_enabled_flash')
            : __('feature_settings.locale_disabled_flash'));

        $this->redirect(route('admin.settings'), navigate: false);
    }

    // ETA 통관서류 알람 on/off (배포 ≠ 작동). off면 alarms:scan 이 생성 건너뜀.
    public function updatedAlarmEnabled(bool $value): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }

        Setting::updateOrCreate(
            ['key' => 'alarm_enabled'],
            ['value' => $value ? '1' : '0', 'type' => 'boolean', 'description' => 'ETA 통관서류 알람 활성화'],
        );
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    /**
     * 무담보 한도 기능 on/off (jin 2026-08-10).
     * 끄면 무담보 판정·표시가 통째로 빠지고 기존 미수율 게이트만 남는다.
     * 락 기준선을 바꾸는 조작이라 감사로그를 남긴다(누가 언제 껐는지가 사후에 반드시 필요하다).
     */
    public function updatedUnsecuredLimitEnabled(bool $value): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }

        $key = 'unsecured_limit_enabled_'.Setting::companyTemplateSet();
        $setting = Setting::updateOrCreate(
            ['key' => $key],
            ['value' => $value ? '1' : '0', 'type' => 'boolean', 'description' => '무담보 한도 기능 활성화'],
        );

        // 락 기준선을 바꾸는 조작 — 락 토글과 같은 형식으로 감사로그를 남긴다.
        \App\Models\AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => Setting::class,
            'auditable_id' => $setting->id,
            'action' => 'unsecured_limit_toggle_changed',
            'column_name' => 'unsecured_limit_enabled',
            'old_value' => $value ? '0' : '1',
            'new_value' => $value ? '1' : '0',
            'ip_address' => request()?->ip(),
        ]);
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    /**
     * 바이어 현금 원장 on/off (jin 2026-09-04). 기획 = docs/design/buyer-cash-ledger.md
     *
     * 🚨 켜면 **판매잔금 입력이 바이어 현금 잔액 안으로 제한**된다(2단계 게이트).
     *   그래서 「바이어에게 미배분 현금이 없는 날」에 켠다 — 돈 흐름을 바꾸는 조작이라
     *   무담보 토글과 같은 형식으로 감사로그를 남긴다(누가 언제 켰는지가 사후에 반드시 필요하다).
     */
    public function updatedBuyerCashEnabled(bool $value): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }

        $key = 'buyer_cash_enabled_'.Setting::companyTemplateSet();
        $setting = Setting::updateOrCreate(
            ['key' => $key],
            ['value' => $value ? '1' : '0', 'type' => 'boolean', 'description' => '바이어 현금 원장 활성화'],
        );

        \App\Models\AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => Setting::class,
            'auditable_id' => $setting->id,
            'action' => 'buyer_cash_toggle_changed',
            'column_name' => 'buyer_cash_enabled',
            'old_value' => $value ? '0' : '1',
            'new_value' => $value ? '1' : '0',
            'ip_address' => request()?->ip(),
        ]);
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    /** 🤝 B2B 파트너스 on/off (jin 2026-11-02) — 회사별 키, 시스템관리자만, 감사로그. 끄면 화면만 숨고 데이터는 남는다. */
    public function updatedB2bPartnersEnabled(bool $value): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }

        $key = 'b2b_partners_enabled_'.Setting::companyTemplateSet();
        $setting = Setting::updateOrCreate(
            ['key' => $key],
            ['value' => $value ? '1' : '0', 'type' => 'boolean', 'description' => 'B2B 파트너스 활성화'],
        );
        Setting::flushRiskParamMemo();

        \App\Models\AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => Setting::class,
            'auditable_id' => $setting->id,
            'action' => 'b2b_partners_toggle_changed',
            'column_name' => 'b2b_partners_enabled',
            'old_value' => $value ? '0' : '1',
            'new_value' => $value ? '1' : '0',
            'ip_address' => request()?->ip(),
        ]);
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    /** 📱 카톡자동화 on/off (jin 2026-11-10) — 회사별 키, 시스템관리자만, 감사로그. 끄면 메뉴·페이지·수집기 API 가 막힌다(저장된 메시지는 남음). */
    public function updatedKakaoAssistantEnabled(bool $value): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }

        $key = 'kakao_assistant_enabled_'.Setting::companyTemplateSet();
        $setting = Setting::updateOrCreate(
            ['key' => $key],
            ['value' => $value ? '1' : '0', 'type' => 'boolean', 'description' => '카톡자동화(내 카톡 할 일) 활성화'],
        );

        \App\Models\AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => Setting::class,
            'auditable_id' => $setting->id,
            'action' => 'kakao_assistant_toggle_changed',
            'column_name' => 'kakao_assistant_enabled',
            'old_value' => $value ? '0' : '1',
            'new_value' => $value ? '1' : '0',
            'ip_address' => request()?->ip(),
        ]);
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    /** 📱 카톡자동화 수치 저장 — 하루 상한(원)·읽기당 최대 건수·표시 기간·급한 기준·놓침 기준. 하한은 KAKAO_PARAM_MIN(Setting::kakao*() 와 같음). 감사로그 1건. */
    /**
     * 💱 환차·판매잔금 환율 저장 (jin 2026-11-17) — 세 값을 한 번에, 감사 1건.
     *   ① 정산 환차 제외 시작 귀속월(Y-m, 비우면 환차 포함) ② 판매잔금 환율 자동 기록 시작일(Y-m-d, 비우면 사람이 입력) ③ 자동 기록 환율 종류.
     *   🔒 정산은 배치 제출·지급 때 판정이 박제되므로 여기 값을 바꿔도 이미 묶이거나 지급된 정산은 안 움직인다.
     */
    public function saveFxSettings(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $this->validate([
            'fxExcludedFrom' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'paymentRateAutoFrom' => ['nullable', 'date_format:Y-m-d'],
            'paymentRateKind' => ['required', 'in:receive,base'],
        ]);
        $set = Setting::companyTemplateSet();
        $values = [
            'settlement_fx_excluded_from_'.$set => trim($this->fxExcludedFrom),
            'payment_rate_auto_from_'.$set => trim($this->paymentRateAutoFrom),
            'payment_rate_kind_'.$set => $this->paymentRateKind,
        ];
        $before = [];
        $after = [];
        foreach ($values as $key => $v) {
            $old = (string) Setting::get($key, '');
            if ($old !== $v) {
                Setting::updateOrCreate(['key' => $key], ['value' => $v, 'type' => 'string', 'description' => '환차·판매잔금 환율 (2026-11-17)']);
                $before[$key] = $old;
                $after[$key] = $v;
            }
        }
        if ($after !== []) {
            \App\Models\AuditLog::create([
                'user_id' => auth()->id(), 'auditable_type' => Setting::class, 'auditable_id' => Setting::where('key', array_key_first($after))->value('id'),
                'action' => 'fx_settings_changed', 'column_name' => 'fx_settings',
                'old_value' => json_encode($before, JSON_UNESCAPED_UNICODE), 'new_value' => json_encode($after, JSON_UNESCAPED_UNICODE), 'ip_address' => request()?->ip(),
            ]);
        }
        Setting::flushRiskParamMemo();
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    public function saveKakaoParams(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $before = [];
        $after = [];
        foreach (self::KAKAO_PARAM_MIN as $key => $min) {
            $v = max($min, (int) ($this->kakaoParams[$key] ?? $min));
            $old = Setting::get($key);
            if ($old === null || (int) $old !== $v) {
                Setting::updateOrCreate(['key' => $key], ['value' => (string) $v, 'type' => 'integer', 'description' => '카톡자동화 수치']);
                $before[$key] = $old;
                $after[$key] = $v;
            }
            $this->kakaoParams[$key] = $v;
        }
        if ($after !== []) {
            \App\Models\AuditLog::create([
                'user_id' => auth()->id(), 'auditable_type' => Setting::class, 'auditable_id' => Setting::where('key', 'kakao_daily_cost_cap_krw')->value('id'),
                'action' => 'kakao_params_changed', 'column_name' => 'kakao_params',
                'old_value' => json_encode($before), 'new_value' => json_encode($after), 'ip_address' => request()?->ip(),
            ]);
        }
        Setting::flushRiskParamMemo();
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    /** 🧾 내수직원 월정산 on/off (jin 2026-11-03) — 회사별 키, 시스템관리자만, 감사로그. 끄면 내수 기능이 통째로 숨는다(데이터는 남음). */
    public function updatedDomesticPayoutEnabled(bool $value): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }

        $setting = Setting::updateOrCreate(
            ['key' => 'domestic_payout_enabled_'.Setting::companyTemplateSet()],
            ['value' => $value ? '1' : '0', 'type' => 'boolean', 'description' => '내수직원 월정산 활성화'],
        );
        Setting::flushRiskParamMemo();

        \App\Models\AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => Setting::class,
            'auditable_id' => $setting->id,
            'action' => 'domestic_payout_toggle_changed',
            'column_name' => 'domestic_payout_enabled',
            'old_value' => $value ? '0' : '1',
            'new_value' => $value ? '1' : '0',
            'ip_address' => request()?->ip(),
        ]);
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    /**
     * 공개 범위 후보 — 급여 입력 권한자(관리·업무관리자·최고관리자·재무, = User::canEditPayroll). 시스템관리자는 항상 보므로 뺀다.
     * jin 2026-11-04 «볼 사람 자체를 시스템관리자가 설정» — 역할로 미리 거르지 않고 이 화면에 들어올 수 있는 사람 전부.
     */
    #[\Livewire\Attributes\Computed]
    public function payrollViewerCandidates()
    {
        // 📱 2026-11-10 — 「카톡자동화」 칸은 전원 대상이라 로그인하는 사람 전부(관리·수출통관·재무·업무관리자·최고관리자)를 줄로 둔다. 급여 칸은 급여 입력 권한자(canEditPayroll) 줄에만 체크칸이 그려진다.
        return \App\Models\User::query()->whereIn('permission', ['admin', 'manager'])
            ->orWhere(fn ($q) => $q->where('permission', 'user')->whereIn('role', \App\Models\User::STAFF_ROLES))   // 영업은 로그인하지 않는다(jin 10-17) → 후보 아님
            ->orderBy('name')->get(['id', 'name', 'permission', 'role', 'approval_title']);
    }

    /** 급여 칸을 고를 수 있는 후보 id(급여 입력 권한자) — 종전 후보 집합. */
    private function payrollViewerAllowedIds(): array
    {
        return $this->payrollViewerCandidates->filter(fn ($u) => $u->canEditPayroll())->pluck('id')->map(fn ($i) => (int) $i)->values()->all();
    }

    /**
     * 공개 범위 표 헤더 클릭 = 그 칸 전체 선택 / 전체 해제 (jin 2026-11-10 «하나하나 빼기 너무 힘들다»).
     * 후보 = 카톡자동화 칸은 전원, 나머지(급여·사내직원 월정산·내수직원)는 급여 입력 권한자. 전원 체크돼 있으면 해제, 아니면 전원 체크. 저장은 종전대로 [공개 범위 저장].
     */
    public function toggleViewerColumn(string $cat): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $ids = in_array($cat, ['kakao', 'ai_connector'], true)
            ? $this->payrollViewerCandidates->pluck('id')->map(fn ($i) => (string) $i)->values()->all()
            : array_map('strval', $this->payrollViewerAllowedIds());
        $current = array_map('strval', (array) ($this->payrollViewerMatrix[$cat] ?? []));
        $allChecked = $ids !== [] && array_diff($ids, $current) === [];
        $this->payrollViewerMatrix[$cat] = $allChecked ? [] : $ids;
    }

    /** 칸별 체크 상태 — 한 번도 저장 안 한 급여 칸은 「종전 = 후보 전원」을 체크해 둔다(저장해도 지금과 같게). */
    private function loadPayrollViewerMatrix(): void
    {
        $saved = Setting::payrollViewers();
        $all = array_map('strval', $this->payrollViewerAllowedIds());
        $this->payrollViewerMatrix = [];
        foreach (array_keys(\App\Models\Salesman::PAYROLL_VIEW_CATEGORIES) as $cat) {
            $this->payrollViewerMatrix[$cat] = $cat === 'domestic'
                ? array_map('strval', Setting::domesticPayoutViewerIds())
                : ($saved === null ? $all : array_map('strval', $saved[$cat] ?? []));
        }
        // 📱 카톡자동화 쓰는 사람(jin 2026-11-10) — 저장 전엔 「종전 = 로그인하는 전원」을 체크해 둔다.
        $kakao = Setting::kakaoViewerIds();
        $this->payrollViewerMatrix['kakao'] = $kakao === null
            ? $this->payrollViewerCandidates->pluck('id')->map(fn ($i) => (string) $i)->all()
            : array_map('strval', $kakao);
        // 🧾 사내직원 월정산 볼 사람(jin 2026-11-05) — 저장 전엔 「종전 = 관리 이상(canApprove)」을 체크해 둔다(저장해도 지금과 같게).
        $staff = Setting::staffPayoutViewerIds();
        $this->payrollViewerMatrix['staff_payout'] = $staff === null
            ? $this->payrollViewerCandidates->filter(fn ($u) => $u->canApprove())->pluck('id')->map(fn ($i) => (string) $i)->values()->all()
            : array_map('strval', $staff);
        // 🧮 「정산 처리」 볼 사람(jin 2026-11-28) — 저장 전엔 「종전 = 정산 접근 권한자 전원」을 체크해 둔다(저장해도 지금과 같게).
        $settle = Setting::settlementViewerIds();
        $this->payrollViewerMatrix['settlement'] = $settle === null
            ? $this->payrollViewerCandidates->filter(fn ($u) => $u->canAccessSettlement())->pluck('id')->map(fn ($i) => (string) $i)->values()->all()
            : array_map('strval', $settle);
        // 🤖 개인 AI 커넥터 쓸 사람(jin 2026-12-04) — 🚨 저장 전엔 **아무도 체크하지 않는다**(밖으로 나가는 기능이라 고른 사람만. 다른 칸의 「저장 전 = 전원」과 반대).
        $this->payrollViewerMatrix['ai_connector'] = array_map('strval', \App\Support\AiConnector::allowedUserIds());
    }

    public function savePayrollViewers(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $allowed = $this->payrollViewerAllowedIds();   // 급여·사내직원 월정산 칸 = 급여 입력 권한자만
        $clean = [];
        foreach (array_keys(\App\Models\Salesman::PAYROLL_VIEW_CATEGORIES) as $cat) {
            $ids = array_values(array_intersect(array_map('intval', (array) ($this->payrollViewerMatrix[$cat] ?? [])), $allowed));
            sort($ids);
            $clean[$cat] = $ids;
        }
        $domestic = $clean['domestic'];
        unset($clean['domestic']);

        $beforeMap = Setting::payrollViewers();
        $beforeDomestic = Setting::domesticPayoutViewerIds();
        sort($beforeDomestic);

        $setting = Setting::updateOrCreate(['key' => 'payroll_viewers'],
            ['value' => json_encode($clean, JSON_UNESCAPED_UNICODE), 'type' => 'string', 'description' => '사내직원관리 급여 공개 범위(칸 => user id)']);
        \App\Models\AuditLog::create([
            'user_id' => auth()->id(), 'auditable_type' => Setting::class, 'auditable_id' => $setting->id,
            'action' => 'payroll_viewers_changed', 'column_name' => 'payroll_viewers',
            'old_value' => $beforeMap === null ? null : json_encode($beforeMap, JSON_UNESCAPED_UNICODE),
            'new_value' => json_encode($clean, JSON_UNESCAPED_UNICODE), 'ip_address' => request()?->ip(),
        ]);
        if ($domestic !== $beforeDomestic) {
            $d = Setting::updateOrCreate(['key' => 'domestic_payout_viewers'],
                ['value' => json_encode($domestic), 'type' => 'string', 'description' => '내수직원 월정산 볼 사람(user id)']);
            \App\Models\AuditLog::create([
                'user_id' => auth()->id(), 'auditable_type' => Setting::class, 'auditable_id' => $d->id,
                'action' => 'domestic_payout_viewers_changed', 'column_name' => 'domestic_payout_viewers',
                'old_value' => json_encode($beforeDomestic), 'new_value' => json_encode($domestic), 'ip_address' => request()?->ip(),
            ]);
        }
        $staff = array_values(array_intersect(array_map('intval', (array) ($this->payrollViewerMatrix['staff_payout'] ?? [])), $allowed));
        sort($staff);
        $beforeStaff = Setting::staffPayoutViewerIds();
        if ($beforeStaff === null || $staff !== (function ($x) { sort($x); return $x; })($beforeStaff)) {
            $sp = Setting::updateOrCreate(['key' => 'staff_payout_viewers'],
                ['value' => json_encode($staff), 'type' => 'string', 'description' => '사내직원 월정산 볼 사람(user id)']);
            \App\Models\AuditLog::create([
                'user_id' => auth()->id(), 'auditable_type' => Setting::class, 'auditable_id' => $sp->id,
                'action' => 'staff_payout_viewers_changed', 'column_name' => 'staff_payout_viewers',
                'old_value' => $beforeStaff === null ? null : json_encode($beforeStaff), 'new_value' => json_encode($staff), 'ip_address' => request()?->ip(),
            ]);
        }
        // 🧮 「정산 처리」 볼 사람(jin 2026-11-28) — 후보 = 정산 접근 권한자(재무·관리·업무관리자·최고관리자). 저장 전(null)이면 첫 저장에 그대로 박힌다.
        $settleAllowed = $this->payrollViewerCandidates->filter(fn ($u) => $u->canAccessSettlement())->pluck('id')->map(fn ($i) => (int) $i)->all();
        $settle = array_values(array_intersect(array_map('intval', (array) ($this->payrollViewerMatrix['settlement'] ?? [])), $settleAllowed));
        sort($settle);
        $beforeSettle = Setting::settlementViewerIds();
        if ($beforeSettle === null || $settle !== (function ($x) { sort($x); return $x; })($beforeSettle)) {
            $sv = Setting::updateOrCreate(['key' => 'settlement_viewers'],
                ['value' => json_encode($settle), 'type' => 'string', 'description' => '정산 처리 화면 볼 사람(user id)']);
            \App\Models\AuditLog::create([
                'user_id' => auth()->id(), 'auditable_type' => Setting::class, 'auditable_id' => $sv->id,
                'action' => 'settlement_viewers_changed', 'column_name' => 'settlement_viewers',
                'old_value' => $beforeSettle === null ? null : json_encode($beforeSettle), 'new_value' => json_encode($settle), 'ip_address' => request()?->ip(),
            ]);
        }
        // 📱 카톡자동화 쓰는 사람(jin 2026-11-10) — 후보 = 로그인하는 전원. 저장 전(null)이면 첫 저장에 그대로 박힌다.
        $everyone = $this->payrollViewerCandidates->pluck('id')->map(fn ($i) => (int) $i)->all();
        $kakao = array_values(array_intersect(array_map('intval', (array) ($this->payrollViewerMatrix['kakao'] ?? [])), $everyone));
        sort($kakao);
        $beforeKakao = Setting::kakaoViewerIds();
        if ($beforeKakao === null || $kakao !== (function ($x) { sort($x); return $x; })($beforeKakao)) {
            $kv = Setting::updateOrCreate(['key' => 'kakao_viewers'],
                ['value' => json_encode($kakao), 'type' => 'string', 'description' => '카톡자동화(내 카톡 할 일) 쓰는 사람(user id)']);
            \App\Models\AuditLog::create([
                'user_id' => auth()->id(), 'auditable_type' => Setting::class, 'auditable_id' => $kv->id,
                'action' => 'kakao_viewers_changed', 'column_name' => 'kakao_viewers',
                'old_value' => $beforeKakao === null ? null : json_encode($beforeKakao), 'new_value' => json_encode($kakao), 'ip_address' => request()?->ip(),
            ]);
        }
        // 🤖 개인 AI 커넥터 쓸 사람(jin 2026-12-04) — 후보 = 로그인하는 전원. 빠진 사람은 연결(토큰)도 끊는다 — 다시 넣으면 AI 앱에서 새로 로그인한다.
        $ai = array_values(array_intersect(array_map('intval', (array) ($this->payrollViewerMatrix['ai_connector'] ?? [])), $everyone));
        sort($ai);
        $beforeAi = \App\Support\AiConnector::allowedUserIds();
        sort($beforeAi);
        if ($ai !== $beforeAi) {
            $av = Setting::updateOrCreate(['key' => \App\Support\AiConnector::KEY_VIEWERS],
                ['value' => json_encode($ai), 'type' => 'string', 'description' => '개인 AI 커넥터 쓰는 사람(user id)']);
            \App\Support\AiConnector::revokeTokensOf(array_values(array_diff($beforeAi, $ai)));
            \App\Models\AuditLog::create([
                'user_id' => auth()->id(), 'auditable_type' => Setting::class, 'auditable_id' => $av->id,
                'action' => 'ai_connector_viewers_changed', 'column_name' => \App\Support\AiConnector::KEY_VIEWERS,
                'old_value' => json_encode($beforeAi), 'new_value' => json_encode($ai), 'ip_address' => request()?->ip(),
            ]);
        }
        Setting::flushRiskParamMemo();
        $this->loadPayrollViewerMatrix();
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    // 사내 업무 도우미(로컬 LLM 챗봇) on/off (jin 2026-07-24). 배포 ≠ 노출 —
    //   위젯은 .env ASSISTANT_ENABLED(인프라: LLM 연결 준비) AND 이 토글 둘 다 켜져야 뜸.
    public function updatedAssistantEnabled(bool $value): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }

        Setting::updateOrCreate(
            ['key' => 'assistant_enabled'],
            ['value' => $value ? '1' : '0', 'type' => 'boolean', 'description' => '사내 업무 도우미(로컬 LLM 챗봇) 활성화'],
        );
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    // 🤖 개인 AI 커넥터 스위치 (jin 2026-12-04) — 끄면 커넥터 · OAuth 주소가 전부 404 가 된다. 누가 켜고 껐는지 감사로그에 남긴다.
    public function updatedAiConnectorEnabled(bool $value): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $before = \App\Support\AiConnector::enabled();
        $setting = Setting::updateOrCreate(
            ['key' => \App\Support\AiConnector::KEY_ENABLED],
            ['value' => $value ? '1' : '0', 'type' => 'boolean', 'description' => '개인 AI 커넥터(MCP) 사용'],
        );
        if ($before !== $value) {
            \App\Models\AuditLog::create([
                'user_id' => auth()->id(), 'auditable_type' => Setting::class, 'auditable_id' => $setting->id,
                'action' => 'ai_connector_toggled', 'column_name' => \App\Support\AiConnector::KEY_ENABLED,
                'old_value' => $before ? '1' : '0', 'new_value' => $value ? '1' : '0', 'ip_address' => request()?->ip(),
            ]);
        }
        $this->loadPayrollViewerMatrix();
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    // 🔒 락 관제 — 토글 즉시 저장(회사별 {set}) + 변경 감사로그. 게이트 코드는 Setting::lockEnabled 로만 읽음.
    public function updatedLockToggles(mixed $value, string $key): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        if (! array_key_exists($key, Setting::LOCK_DEFAULTS)) {
            return;
        }

        $set = Setting::companyTemplateSet();
        $enabled = (bool) $value;
        $setting = Setting::updateOrCreate(
            ['key' => 'lock_'.$key.'_'.$set],
            ['value' => $enabled ? '1' : '0', 'type' => 'boolean', 'description' => '돈 흐름 락 '.$key.' ('.$set.')'],
        );

        // 돈 게이트 해제/설정은 민감 — 누가 언제 어느 락을 바꿨나 감사로그(Setting 행에 부착).
        \App\Models\AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => Setting::class,
            'auditable_id' => $setting->id,
            'action' => 'lock_toggle_changed',
            'column_name' => 'lock_'.$key,
            'old_value' => $enabled ? '0' : '1',
            'new_value' => $enabled ? '1' : '0',
            'ip_address' => request()?->ip(),
        ]);

        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    // 🔒 락 수치 저장 — 락별 필요 입금률(%) + 채권 유예일. 회사별 {set}. 돈 게이트 수치라 변경 감사로그.
    public function saveLockParams(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        $set = Setting::companyTemplateSet();

        foreach (Setting::LOCK_PAID_DEFAULTS as $lock => $default) {
            $val = max(0, min(100, (int) ($this->lockThresholds[$lock] ?? $default)));
            $old = Setting::lockRequiredPaidPct($lock);
            $setting = Setting::updateOrCreate(
                ['key' => 'lock_threshold_'.$lock.'_'.$set],
                ['value' => (string) $val, 'type' => 'integer', 'description' => '락 필요 입금률 % '.$lock.' ('.$set.')'],
            );
            $this->lockThresholds[$lock] = $val;
            if ($old !== $val) {
                \App\Models\AuditLog::create([
                    'user_id' => auth()->id(),
                    'auditable_type' => Setting::class,
                    'auditable_id' => $setting->id,
                    'action' => 'lock_threshold_changed',
                    'column_name' => 'lock_threshold_'.$lock,
                    'old_value' => (string) $old,
                    'new_value' => (string) $val,
                    'ip_address' => request()?->ip(),
                ]);
            }
        }

        // 신용도 배점 (jin 2026-08-21) — 제안 표시에만 쓰이고 아무것도 차단하지 않는다.
        //   합계 100 은 강제하지 않는다(한 축만 올리고 싶을 수 있다). 점수는 입력 합으로 환산된다.
        $weightsOld = \App\Services\BuyerCreditScore::weights();
        $weights = [];
        foreach (\App\Services\BuyerCreditScore::DEFAULT_WEIGHTS as $k => $default) {
            $weights[$k] = max(0, min(100, (int) ($this->creditWeights[$k] ?? $default)));
        }
        if ($weights !== $weightsOld) {
            $cw = Setting::updateOrCreate(
                ['key' => 'credit_score_weights_'.$set],
                ['value' => json_encode($weights), 'type' => 'string', 'description' => '바이어 신용도 배점 ('.$set.')'],
            );
            \App\Models\AuditLog::create([
                'user_id' => auth()->id(),
                'auditable_type' => Setting::class,
                'auditable_id' => $cw->id,
                'action' => 'updated',
                'column_name' => 'credit_score_weights',
                'old_value' => json_encode($weightsOld),
                'new_value' => json_encode($weights),
            ]);
        }
        $this->creditWeights = $weights;

        $graceOld = Setting::graceDays();
        $graceVal = max(0, (int) $this->graceDays);
        $graceSetting = Setting::updateOrCreate(
            ['key' => 'receivable_grace_days_'.$set],
            ['value' => (string) $graceVal, 'type' => 'integer', 'description' => '채권 유예일 ('.$set.')'],
        );
        $this->graceDays = $graceVal;
        if ($graceOld !== $graceVal) {
            \App\Models\AuditLog::create([
                'user_id' => auth()->id(),
                'auditable_type' => Setting::class,
                'auditable_id' => $graceSetting->id,
                'action' => 'lock_threshold_changed',
                'column_name' => 'receivable_grace_days',
                'old_value' => (string) $graceOld,
                'new_value' => (string) $graceVal,
                'ip_address' => request()?->ip(),
            ]);
        }

        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    // 🔒 락 관제 화면 메타(라벨/설명) — blade foreach. 순서 = 매입등록·매입지급·선적진입·B/L.
    public function lockMeta(): array
    {
        return [
            'purchase_registration' => ['label' => __('feature_settings.lock_purchase_registration'), 'sub' => __('feature_settings.lock_purchase_registration_sub')],
            'purchase_payment' => ['label' => __('feature_settings.lock_purchase_payment'), 'sub' => __('feature_settings.lock_purchase_payment_sub')],
            'shipping_entry' => ['label' => __('feature_settings.lock_shipping_entry'), 'sub' => __('feature_settings.lock_shipping_entry_sub')],
            'bl_issue' => ['label' => __('feature_settings.lock_bl_issue'), 'sub' => __('feature_settings.lock_bl_issue_sub')],
        ];
    }

    // item 9 — 알람 항목별 리드데이 메타(라벨·Setting 키·기본값). 새 알람 종류는 여기 한 줄만 추가.
    public function alarmLeadMeta(): array
    {
        return [
            'eta' => ['key' => 'alarm_eta_lead_days', 'default' => 10, 'label' => __('feature_settings.alarm_lead_eta')],
            'document' => ['key' => 'alarm_doc_deadline_lead_days', 'default' => 5, 'label' => __('feature_settings.alarm_lead_document')],
            'balance_due' => ['key' => 'alarm_balance_due_days', 'default' => 10, 'label' => __('feature_settings.alarm_lead_balance_due')],
        ];
    }

    public function saveAlarmParams(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        foreach ($this->alarmLeadMeta() as $k => $m) {
            $val = max(0, (int) ($this->alarmLeadDays[$k] ?? $m['default']));
            Setting::updateOrCreate(
                ['key' => $m['key']],
                ['value' => (string) $val, 'type' => 'integer', 'description' => '알람 리드데이 — '.$m['label']],
            );
            $this->alarmLeadDays[$k] = $val;
        }

        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }

    // 서류 양식 세트(=회사) 선택지 — value=폴더명, label=표시명. resources/templates/{value} 존재해야 함.
    public function companyTemplateSetOptions(): array
    {
        return [
            'system' => 'SSANCAR',
            'heyman' => 'HEYMAN',
            'karaba' => 'KARABA',
        ];
    }

    // 회사 양식 세트 토글 즉시 저장 — 이후 모든 서류 생성이 이 세트로. super 전용.
    public function updatedCompanyTemplateSet(string $value): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403);
        }
        if (! array_key_exists($value, $this->companyTemplateSetOptions())
            || ! is_dir(resource_path('templates/'.$value))) {
            $this->companyTemplateSet = Setting::companyTemplateSet();
            $this->dispatch('notify', message: __('feature_settings.company_set_invalid'), type: 'warning');

            return;
        }

        Setting::updateOrCreate(
            ['key' => 'company_template_set'],
            ['value' => $value, 'type' => 'string', 'description' => '서류 양식 세트(회사) — system/heyman/karaba'],
        );

        $this->refreshStamps();   // 도장도 선택 회사 기준으로 갱신
        $this->refreshBizCert();  // 사업자등록증도 회사별이라 함께
        $this->loadStampPositions();
        $this->dispatch('notify', message: __('feature_settings.saved'), type: 'success');
    }
}; ?>

<div wire:poll.30s class="flex h-full w-full flex-1 flex-col gap-4 p-3 md:p-6">
    <div>
        <h1 class="text-2xl font-bold text-gray-800">{{ __('feature_settings.title') }}</h1>
        <p class="mt-1 text-sm text-gray-500">{{ __('feature_settings.subtitle') }}</p>
    </div>

    @if (session('locale_toggle'))
        <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-700">
            {{ session('locale_toggle') }}
        </div>
    @endif

    {{-- 브랜드 그룹 --}}
    <div class="card max-w-xl" x-data="{ open: true }">
        <button type="button" @click="open = !open" class="flex w-full items-center justify-between">
            <span class="flex items-center gap-2">
                <span class="section-dot bg-violet-500"></span>
                <span class="section-title">{{ __('feature_settings.brand_section') }}</span>
            </span>
            <svg :class="open ? 'rotate-180' : ''" class="h-4 w-4 text-gray-400 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>

        <div x-show="open" x-transition class="mt-3">
            <label class="block text-sm font-medium text-gray-700">{{ __('feature_settings.brand_label') }}</label>
            <p class="mt-1 text-xs text-gray-500">{{ __('feature_settings.brand_hint') }}</p>
            <input
                wire:model="sidebarBrand"
                type="text"
                maxlength="12"
                class="input-base mt-2 w-full"
                placeholder="SSANCAR"
            />
            <div class="mt-4 flex justify-end">
                <button wire:click="save" class="btn-primary">{{ __('common.save') }}</button>
            </div>
        </div>
    </div>

    {{-- 서류 양식 세트(=회사) 그룹 — 어느 회사 양식으로 서류 생성할지. super 전용 --}}
    <div class="card max-w-xl" x-data="{ open: true }">
        <button type="button" @click="open = !open" class="flex w-full items-center justify-between">
            <span class="flex items-center gap-2">
                <span class="section-dot bg-emerald-500"></span>
                <span class="section-title">{{ __('feature_settings.company_set_section') }}</span>
            </span>
            <svg :class="open ? 'rotate-180' : ''" class="h-4 w-4 text-gray-400 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>

        <div x-show="open" x-transition class="mt-3">
            <label class="block text-sm font-medium text-gray-700">{{ __('feature_settings.company_set_label') }}</label>
            <p class="mt-1 text-xs text-gray-500">{{ __('feature_settings.company_set_hint') }}</p>
            <select wire:model.live="companyTemplateSet" class="input-base mt-2 w-full">
                @foreach($this->companyTemplateSetOptions() as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
        </div>
    </div>

    {{-- 메일 발송 (Gmail / AWS SES) 그룹 — 현재 회사 발신 설정. super 전용 --}}
    <div class="card max-w-xl" x-data="{ open: true }">
        <button type="button" @click="open = !open" class="flex w-full items-center justify-between">
            <span class="flex items-center gap-2">
                <span class="section-dot bg-sky-500"></span>
                <span class="section-title">{{ __('feature_settings.mail_section') }}</span>
            </span>
            <svg :class="open ? 'rotate-180' : ''" class="h-4 w-4 text-gray-400 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>

        <div x-show="open" x-transition class="mt-3 space-y-3">
            <p class="text-xs text-gray-500">{{ __('feature_settings.mail_hint') }}</p>
            <div class="rounded-md border border-sky-100 bg-sky-50 px-3 py-1.5 text-xs font-medium text-sky-700">
                {{ __('feature_settings.mail_company_current', ['company' => $this->currentCompanyLabel()]) }}
            </div>

            {{-- 발송 방식 --}}
            <div>
                <label class="block text-sm font-medium text-gray-700">{{ __('feature_settings.mail_channel_label') }}</label>
                <select wire:model.live="mailChannel" class="input-base mt-1 w-full">
                    <option value="gmail">{{ __('feature_settings.mail_channel_gmail') }}</option>
                    <option value="ses">{{ __('feature_settings.mail_channel_ses') }}</option>
                </select>
            </div>

            {{-- 발신 주소 --}}
            <div>
                <label class="block text-sm font-medium text-gray-700">{{ __('feature_settings.mail_from_address_label') }}</label>
                <input wire:model="mailFromAddress" type="email" class="input-base mt-1 w-full" placeholder="name@company.com" autocomplete="off" />
                <p class="mt-1 text-xs text-gray-500">
                    {{ $mailChannel === 'ses' ? __('feature_settings.mail_from_address_hint_ses') : __('feature_settings.mail_from_address_hint_gmail') }}
                </p>
                @error('mailFromAddress') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
            </div>

            {{-- 발신 표시명 --}}
            <div>
                <label class="block text-sm font-medium text-gray-700">{{ __('feature_settings.mail_from_name_label') }}</label>
                <input wire:model="mailFromName" type="text" maxlength="60" class="input-base mt-1 w-full" placeholder="{{ $this->currentCompanyLabel() }}" />
                <p class="mt-1 text-xs text-gray-400">{{ __('feature_settings.mail_from_name_hint') }}</p>
            </div>

            {{-- Gmail 앱 비밀번호 (gmail 방식만) / SES 안내 --}}
            @if ($mailChannel === 'gmail')
                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        {{ __('feature_settings.mail_gmail_password_label') }}
                        @if ($mailGmailPasswordSet)
                            <span class="badge badge-green">{{ __('feature_settings.mail_gmail_password_set') }}</span>
                        @endif
                    </label>
                    <input wire:model="mailGmailPassword" type="password" class="input-base mt-1 w-full font-mono" placeholder="xxxx xxxx xxxx xxxx" autocomplete="new-password" />
                    <p class="mt-1 text-xs text-gray-500">{{ __('feature_settings.mail_gmail_password_hint') }}</p>
                    @error('mailGmailPassword') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                    <div class="mt-2 rounded-md border border-amber-100 bg-amber-50 px-3 py-1.5 text-xs text-amber-700">{{ __('feature_settings.mail_gmail_2fa_note') }}</div>
                </div>
            @else
                <div class="rounded-md border border-gray-100 bg-gray-50 px-3 py-2 text-xs text-gray-600">{{ __('feature_settings.mail_ses_note') }}</div>
            @endif

            <div class="flex justify-end pt-1">
                <button wire:click="saveMail" class="btn-primary">{{ __('common.save') }}</button>
            </div>

            {{-- 🏦 은행 서류 받는 사람 (jin 2026-11-24) --}}
            <div class="border-t border-gray-100 pt-3" data-bank-mail-setting>
                <label class="block text-sm font-medium text-gray-700">{{ __('feature_settings.bank_mail_to_label') }}</label>
                <p class="mt-0.5 text-xs text-gray-500">{{ __('feature_settings.bank_mail_to_hint') }}</p>
                <div class="mt-2 space-y-2">
                    @foreach($bankRecipients as $i => $r)
                        <div class="flex flex-wrap items-center gap-2 sm:flex-nowrap" wire:key="bank-rcpt-{{ $i }}" data-bank-recipient-row>
                            <input wire:model="bankRecipients.{{ $i }}.bank" type="text" class="input-base w-full sm:w-32" placeholder="{{ __('feature_settings.bank_mail_bank') }} (신한은행)" autocomplete="off" />
                            <input wire:model="bankRecipients.{{ $i }}.name" type="text" class="input-base w-full sm:w-32" placeholder="{{ __('feature_settings.bank_mail_name') }}" autocomplete="off" />
                            <input wire:model="bankRecipients.{{ $i }}.email" type="email" class="input-base w-full" placeholder="{{ __('feature_settings.bank_mail_email') }} (officer@bank.com)" autocomplete="off" />
                            <button type="button" wire:click="removeBankRecipient({{ $i }})" class="shrink-0 px-2 text-lg leading-none text-gray-400 hover:text-rose-600" title="{{ __('common.delete') }}">&times;</button>
                        </div>
                    @endforeach
                </div>
                @error('bankRecipients') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                <div class="mt-2 flex items-center justify-between">
                    <button type="button" wire:click="addBankRecipient" class="text-xs font-medium text-primary-text hover:underline">{{ __('feature_settings.bank_mail_add') }}</button>
                    <button wire:click="saveBankMailTo" class="btn-primary">{{ __('common.save') }}</button>
                </div>
            </div>
        </div>
    </div>

    {{-- 원부조회 (carmodoo) 그룹 — 로그인 계정. super 전용 --}}
    <div class="card max-w-xl" x-data="{ open: false }">
        <button type="button" @click="open = !open" class="flex w-full items-center justify-between">
            <span class="flex items-center gap-2">
                <span class="section-dot bg-indigo-500"></span>
                <span class="section-title">{{ __('feature_settings.carmodoo_section') }}</span>
            </span>
            <svg :class="open ? 'rotate-180' : ''" class="h-4 w-4 text-gray-400 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>

        <div x-show="open" x-transition class="mt-3 space-y-3">
            <p class="text-xs text-gray-500">{{ __('feature_settings.carmodoo_hint') }}</p>
            <div class="rounded-md border border-amber-100 bg-amber-50 px-3 py-1.5 text-xs text-amber-700">{{ __('feature_settings.carmodoo_ip_note') }}</div>

            {{-- 아이디 --}}
            <div>
                <label class="block text-sm font-medium text-gray-700">{{ __('feature_settings.carmodoo_id_label') }}</label>
                <input wire:model="carmodooId" type="text" class="input-base mt-1 w-full" autocomplete="off" />
                @error('carmodooId') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
            </div>

            {{-- 비밀번호 --}}
            <div>
                <label class="block text-sm font-medium text-gray-700">
                    {{ __('feature_settings.carmodoo_password_label') }}
                    @if ($carmodooPasswdSet)
                        <span class="badge badge-green">{{ __('feature_settings.carmodoo_password_set') }}</span>
                    @endif
                </label>
                <input wire:model="carmodooPasswd" type="password" class="input-base mt-1 w-full" autocomplete="new-password" placeholder="••••" />
                @error('carmodooPasswd') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
            </div>

            {{-- 담당사원 코드 --}}
            <div>
                <label class="block text-sm font-medium text-gray-700">{{ __('feature_settings.carmodoo_dno_label') }}</label>
                <input wire:model="carmodooDno" type="text" inputmode="numeric" class="input-base mt-1 w-full" autocomplete="off" placeholder="89617" />
                <p class="mt-1 text-xs text-gray-400">{{ __('feature_settings.carmodoo_dno_hint') }}</p>
            </div>

            {{-- 접속 주소 / 우회 프록시 — 회사 추가·경로 변경 시 SSH 없이 조정 --}}
            <hr class="my-1 border-gray-100">
            <div>
                <label class="block text-sm font-medium text-gray-700">{{ __('feature_settings.carmodoo_base_url_label') }}</label>
                <input wire:model="carmodooBaseUrl" type="text" class="input-base mt-1 w-full font-mono text-xs" placeholder="https://sh.carmodoo.com" autocomplete="off" />
                <p class="mt-1 text-xs text-gray-400">{{ __('feature_settings.carmodoo_base_url_hint') }}</p>
                @error('carmodooBaseUrl') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700">{{ __('feature_settings.carmodoo_proxy_label') }}</label>
                <input wire:model="carmodooProxy" type="text" class="input-base mt-1 w-full font-mono text-xs" placeholder="(비우면 서버 터널 사용)" autocomplete="off" />
                <p class="mt-1 text-xs text-gray-400">{{ __('feature_settings.carmodoo_proxy_hint') }}</p>
            </div>

            <div class="flex justify-end pt-1">
                <button wire:click="saveCarmodoo" class="btn-primary">{{ __('common.save') }}</button>
            </div>
        </div>
    </div>

    {{-- 시스템 장애 텔레그램 (jin 2026-09-11) — 시스템관리자 1명에게만 간다. super 전용.
         🚫 아래 알림톡과 다른 물건이다 — 받는 사람이 다르다(알림톡=직원·바이어·딜러). --}}
    <div class="card max-w-xl" x-data="{ open: false }">
        <button type="button" @click="open = !open" class="flex w-full items-center justify-between">
            <span class="flex items-center gap-2">
                <span class="section-dot bg-sky-500"></span>
                <span class="section-title">{{ __('feature_settings.telegram_section') }}</span>
                @if ($telegramTokenSet && $telegramEnabled)
                    <span class="badge badge-green">{{ __('feature_settings.telegram_on') }}</span>
                @elseif ($telegramTokenSet)
                    <span class="badge badge-gray">{{ __('feature_settings.telegram_off') }}</span>
                @endif
            </span>
            <svg :class="open ? 'rotate-180' : ''" class="h-4 w-4 text-gray-400 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>

        <div x-show="open" x-transition class="mt-3 space-y-3">
            <p class="text-xs text-gray-500">{{ __('feature_settings.telegram_hint') }}</p>
            <div class="rounded-md border border-sky-100 bg-sky-50 px-3 py-1.5 text-xs text-sky-700">
                {{ __('feature_settings.telegram_company_note', ['company' => $this->currentCompanyLabel()]) }}
            </div>

            {{-- 봇 토큰 — 저장 여부만 보여주고 값은 안 내려보낸다 --}}
            <div>
                <label class="flex items-center gap-2 text-sm font-medium text-gray-700">
                    {{ __('feature_settings.telegram_token_label') }}
                    @if ($telegramTokenSet)
                        <span class="badge badge-green">{{ __('feature_settings.telegram_token_set') }}</span>
                    @endif
                </label>
                <input wire:model="telegramToken" type="password" class="input-base mt-1 w-full" autocomplete="new-password" placeholder="••••" />
                <p class="mt-1 text-xs text-gray-400">{{ __('feature_settings.telegram_token_hint') }}</p>
                @error('telegramToken') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">{{ __('feature_settings.telegram_chat_id_label') }}</label>
                <input wire:model="telegramChatId" type="text" class="input-base mt-1 w-full font-mono text-xs" autocomplete="off" />
                <p class="mt-1 text-xs text-gray-400">{{ __('feature_settings.telegram_chat_id_hint') }}</p>
                @error('telegramChatId') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
            </div>

            <hr class="section-divider">

            {{-- 마스터 --}}
            <label class="flex items-start gap-2">
                <input wire:model="telegramEnabled" type="checkbox" class="mt-0.5 rounded border-gray-300" />
                <span>
                    <span class="text-sm font-medium text-gray-700">{{ __('feature_settings.telegram_enabled_label') }}</span>
                    <span class="mt-0.5 block text-xs text-gray-400">{{ __('feature_settings.telegram_enabled_hint') }}</span>
                </span>
            </label>

            {{-- 매일 요약 — 마스터가 꺼져 있으면 의미가 없으므로 잠근다.
                 🚫 숨기지 말 것 — 보이되 잠가야 화면이 스스로 설명한다(SKILLS §8 #60). --}}
            <label class="flex items-start gap-2 {{ $telegramEnabled ? '' : 'opacity-50' }}">
                <input wire:model="telegramDailySummary" type="checkbox" @disabled(! $telegramEnabled) class="mt-0.5 rounded border-gray-300" />
                <span>
                    <span class="text-sm font-medium text-gray-700">{{ __('feature_settings.telegram_daily_label') }}</span>
                    <span class="mt-0.5 block text-xs text-gray-400">{{ __('feature_settings.telegram_daily_hint') }}</span>
                </span>
            </label>

            <hr class="section-divider">

            {{-- 아침 점검 항목 — 무엇을 O/X 로 볼지. 오탐이 나는 항목은 꺼두면 된다.
                 🔴 「챗봇 자료」는 기본 off(2026-09-11 GPU 경합으로 챗봇 정지 중). --}}
            <div class="{{ $telegramEnabled && $telegramDailySummary ? '' : 'opacity-50' }}">
                <p class="text-sm font-medium text-gray-700">{{ __('feature_settings.telegram_checks_label') }}</p>
                <p class="mb-2 text-xs text-gray-400">{{ __('feature_settings.telegram_checks_hint') }}</p>
                <div class="space-y-1.5">
                    @foreach (array_keys(\App\Services\SystemHealthReport::CHECKS) as $hk)
                    <div class="flex items-center gap-2" wire:key="hc-{{ $hk }}">
                        <input wire:model="healthChecks.{{ $hk }}.on" type="checkbox"
                               @disabled(! ($telegramEnabled && $telegramDailySummary))
                               class="rounded border-gray-300" />
                        <span class="w-28 text-sm text-gray-700">{{ __('health.item.'.$hk) }}</span>
                        @if ($hk !== 'alimtalk_failed')
                            <input wire:model="healthChecks.{{ $hk }}.days" type="number" min="1" max="60"
                                   @disabled(! ($telegramEnabled && $telegramDailySummary))
                                   class="input-base w-16 text-right text-xs" />
                            <span class="text-xs text-gray-400">{{ __('feature_settings.telegram_checks_days') }}</span>
                        @else
                            <span class="text-xs text-gray-400">{{ __('feature_settings.telegram_checks_count_based') }}</span>
                        @endif
                    </div>
                    @endforeach
                </div>
            </div>

            <div class="flex items-center justify-between pt-1">
                <button wire:click="sendTelegramTest" wire:loading.attr="disabled"
                        class="text-xs text-sky-600 hover:underline disabled:opacity-50">
                    {{ __('feature_settings.telegram_test_button') }}
                </button>
                <button wire:click="saveTelegram" class="btn-primary">{{ __('common.save') }}</button>
            </div>
        </div>
    </div>

    {{-- 카카오 알림톡 (BizM) 그룹 — 현재 회사 발신 설정. super 전용 --}}
    <div class="card max-w-xl" x-data="{ open: false }">
        <button type="button" @click="open = !open" class="flex w-full items-center justify-between">
            <span class="flex items-center gap-2">
                <span class="section-dot bg-yellow-400"></span>
                <span class="section-title">{{ __('feature_settings.alimtalk_section') }}</span>
            </span>
            <svg :class="open ? 'rotate-180' : ''" class="h-4 w-4 text-gray-400 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>

        <div x-show="open" x-transition class="mt-3 space-y-3">
            <p class="text-xs text-gray-500">{{ __('feature_settings.alimtalk_hint') }}</p>
            <div class="rounded-md border border-amber-100 bg-amber-50 px-3 py-1.5 text-xs font-medium text-amber-700">
                {{ __('feature_settings.mail_company_current', ['company' => $this->currentCompanyLabel()]) }}
            </div>

            {{-- 마스터 on/off --}}
            <label class="flex items-center justify-between rounded-md border border-gray-100 bg-gray-50 px-3 py-2">
                <span class="text-sm font-medium text-gray-700">{{ __('feature_settings.alimtalk_enabled_label') }}
                    <span class="text-xs font-normal text-gray-400">{{ __('feature_settings.alimtalk_enabled_sub') }}</span>
                </span>
                <input type="checkbox" wire:model="alimtalkEnabled" class="h-4 w-4 rounded border-gray-300" />
            </label>

            {{-- 계정 (userid / 발신프로필 / userkey) --}}
            <div>
                <label class="block text-sm font-medium text-gray-700">{{ __('feature_settings.alimtalk_userid_label') }}</label>
                <input wire:model="alimtalkUserid" type="text" class="input-base mt-1 w-full font-mono" autocomplete="off" />
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700">{{ __('feature_settings.alimtalk_profile_label') }}</label>
                <input wire:model="alimtalkProfile" type="text" class="input-base mt-1 w-full font-mono" autocomplete="off" />
                <p class="mt-1 text-xs text-gray-500">{{ __('feature_settings.alimtalk_profile_hint') }}</p>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700">
                    {{ __('feature_settings.alimtalk_userkey_label') }}
                    @if ($alimtalkUserkeySet)
                        <span class="badge badge-green">{{ __('feature_settings.mail_gmail_password_set') }}</span>
                    @endif
                </label>
                <input wire:model="alimtalkUserkey" type="password" class="input-base mt-1 w-full font-mono" autocomplete="new-password" />
                <p class="mt-1 text-xs text-gray-400">{{ __('feature_settings.alimtalk_userkey_hint') }}</p>
            </div>

            {{-- 대체문자 발신번호 (jin 2026-08-20) — 비어 있으면 대체발송을 아예 요청하지 않는다. --}}
            <div>
                <label class="block text-sm font-medium text-gray-700">{{ __('feature_settings.alimtalk_sms_sender_label') }}</label>
                <input wire:model="alimtalkSmsSender" type="text" class="input-base mt-1 w-full font-mono" autocomplete="off" placeholder="0212345678" />
                <p class="mt-1 text-xs text-gray-500">{{ __('feature_settings.alimtalk_sms_sender_hint') }}</p>
                @if (count(\App\Support\AlimtalkTemplates::SMS_FALLBACK) > 0)
                    <p class="mt-1 text-[11px] text-gray-400">
                        {{ __('feature_settings.alimtalk_sms_sender_targets', [
                            'names' => collect(\App\Support\AlimtalkTemplates::SMS_FALLBACK)
                                ->map(fn ($c) => \App\Support\AlimtalkTemplates::TEMPLATES[$c]['name'] ?? $c)
                                ->implode(', '),
                        ]) }}
                    </p>
                @endif
            </div>

            {{-- 11종 템플릿ID + 개별 on/off --}}
            <div class="rounded-md border border-gray-100">
                <div class="border-b border-gray-100 bg-gray-50 px-3 py-1.5 text-xs font-semibold text-gray-600">{{ __('feature_settings.alimtalk_templates_label') }}</div>
                <div class="divide-y divide-gray-50">
                    @foreach ($this->alimtalkTemplateMeta() as $code => $meta)
                        <div class="flex items-center gap-2 px-3 py-2">
                            <input type="checkbox" wire:model="alimtalkToggles.{{ $code }}" class="h-4 w-4 rounded border-gray-300" title="{{ __('feature_settings.alimtalk_toggle_title') }}" />
                            <div class="w-28 shrink-0">
                                <div class="text-xs font-medium text-gray-700">{{ $meta['name'] }}</div>
                                <div class="text-[10px] text-gray-400">{{ $meta['recipient'] === 'admin' ? __('feature_settings.alimtalk_recipient_admin') : ($meta['recipient'] === '영업' ? __('feature_settings.alimtalk_recipient_sales') : ($meta['recipient'] === 'dealer' ? __('feature_settings.alimtalk_recipient_dealer') : __('feature_settings.alimtalk_recipient_manage'))) }} · <span class="font-mono">{{ $code }}</span></div>
                            </div>
                            <input wire:model="alimtalkTmplIds.{{ $code }}" type="text" class="input-base w-full font-mono text-xs" placeholder="BizM tmplId" autocomplete="off" />
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="flex justify-end pt-1">
                <button wire:click="saveAlimtalk" class="btn-primary">{{ __('common.save') }}</button>
            </div>

            {{-- 테스트 발송 --}}
            <div class="mt-2 rounded-md border border-amber-100 bg-amber-50 px-3 py-2.5">
                <div class="text-xs font-semibold text-amber-800">{{ __('feature_settings.alimtalk_test_label') }}</div>
                <p class="mt-0.5 text-[11px] text-amber-700">{{ __('feature_settings.alimtalk_test_hint') }}</p>
                {{-- 템플릿 선택 (jin 2026-08-27) — 등록된 것만 뜬다. 「실데이터」는 대표·담당자가 실제로
                     받는 것과 같은 값으로, 「샘플」은 예시 값으로 나간다. --}}
                <div class="mt-2 space-y-2">
                    <select wire:model="alimtalkTestCode" class="input-base w-full text-sm">
                        @forelse($this->alimtalkTestOptions as $code => $label)
                        <option value="{{ $code }}">{{ $label }}</option>
                        @empty
                        <option value="">{{ __('feature_settings.alimtalk_test_none') }}</option>
                        @endforelse
                    </select>
                    <div class="flex gap-2">
                        <input wire:model="alimtalkTestPhone" type="tel" class="input-base w-full text-sm" placeholder="010-0000-0000" autocomplete="off" />
                        <button wire:click="sendTestAlimtalk" class="btn-primary shrink-0 whitespace-nowrap">{{ __('feature_settings.alimtalk_test_btn') }}</button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- 정산 파라미터 그룹 (2026-06-22) — 차등 tier/비율. super 전용 --}}
    <div class="card max-w-xl" x-data="{ open: false }">
        <button type="button" @click="open = !open" class="flex w-full items-center justify-between">
            <span class="flex items-center gap-2">
                <span class="section-dot bg-blue-500"></span>
                <span class="section-title">정산 파라미터</span>
            </span>
            <svg :class="open ? 'rotate-180' : ''" class="h-4 w-4 text-gray-400 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>

        <div x-show="open" x-transition class="mt-3 space-y-3">
            <p class="text-xs text-gray-500">프리랜서 비율·사내직원 차등(건당/고율) 기준. 변경 시 이후 정산(미확정)에 자동 반영, 확정·지급된 건은 스냅샷 보존.</p>
            @foreach ($this->settlementParamMeta() as $key => $meta)
                <div>
                    <label class="block text-sm font-medium text-gray-700">{{ $meta['label'] }}</label>
                    <input
                        wire:model="settlementParams.{{ $key }}"
                        type="number" min="0" step="1"
                        class="input-base mt-1 w-full"
                    />
                    <p class="mt-1 text-xs text-gray-400">{{ $meta['hint'] }}</p>
                </div>
            @endforeach
            <div class="flex justify-end pt-1">
                <button wire:click="saveSettlementParams" class="btn-primary">{{ __('common.save') }}</button>
            </div>
        </div>
    </div>

    {{-- 자금 현황 — 투입 원금(밑천) (jin 2026-07-23). super 전용. 대표 손익 기준선 --}}
    <div class="card max-w-xl" x-data="{ open: false }">
        <button type="button" @click="open = !open" class="flex w-full items-center justify-between">
            <span class="flex items-center gap-2">
                <span class="section-dot bg-violet-500"></span>
                <span class="section-title">자금 현황 — 투입 원금</span>
            </span>
            <svg :class="open ? 'rotate-180' : ''" class="h-4 w-4 text-gray-400 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>
        <div x-show="open" x-transition class="mt-3 space-y-3">
            <p class="text-xs text-gray-500">회사에 넣은 총 밑천(자본금 + 대표 가수금 누적 − 상환), 원 단위. 관리자 대시보드 손익 = 청산가치 − 이 원금. 비워두면 손익 미표시. 추후 통장 정리 후 기입.</p>
            <div>
                <label class="block text-sm font-medium text-gray-700">투입 원금 (원)</label>
                <input wire:model="capitalPrincipal" type="text" data-money inputmode="numeric" placeholder="예: 2,500,000,000" class="input-base mt-1 w-full text-right" />
                <p class="mt-1 text-xs text-gray-400">손익 = (통장현금 + 재고 − 미지급) − 이 원금. 미수는 제외(대표 정책).</p>
            </div>
            {{-- 🏦 마이너스 통장 한도 (jin 2026-08-12) — 표시 전용. 어떤 계산에도 안 들어간다. --}}
            <div>
                <label class="block text-sm font-medium text-gray-700">마이너스 통장 한도 (원)</label>
                <input wire:model="overdraftLimit" type="text" data-money inputmode="numeric" placeholder="예: 500,000,000" class="input-base mt-1 w-full text-right" />
                <p class="mt-1 text-xs text-gray-400">
                    한도대출 통장을 쓰면 입력해 두세요. 자금현황에 「사용 / 여력」이 표시됩니다.
                    <span class="text-gray-500">표시 전용이라 청산가치·손익 계산에는 들어가지 않습니다</span> —
                    마이너스 잔액 자체는 통장현금으로 이미 차감됩니다. 안 쓰면 비워 두세요.
                </p>
            </div>
            <div class="flex justify-end pt-1">
                <button wire:click="saveCapitalPrincipal" class="btn-primary">{{ __('common.save') }}</button>
            </div>
        </div>
    </div>

    {{-- 언어 (다국어) 그룹 --}}
    <div class="card max-w-xl" x-data="{ open: true }">
        <button type="button" @click="open = !open" class="flex w-full items-center justify-between">
            <span class="flex items-center gap-2">
                <span class="section-dot bg-emerald-500"></span>
                <span class="section-title">{{ __('feature_settings.lang_section') }}</span>
            </span>
            <svg :class="open ? 'rotate-180' : ''" class="h-4 w-4 text-gray-400 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>

        <div x-show="open" x-transition class="mt-3 space-y-3">
            <p class="text-xs text-gray-500">{{ __('feature_settings.lang_hint') }}</p>

            {{-- 기본 언어 (항상 켜짐) --}}
            <div class="flex items-center justify-between rounded-md border border-gray-100 bg-gray-50 px-3 py-2">
                <span class="text-sm text-gray-700">{{ __('feature_settings.ko_label') }} <span class="text-xs text-gray-400">{{ __('feature_settings.ko_default') }}</span></span>
                <span class="badge badge-gray">{{ __('feature_settings.always_on') }}</span>
            </div>

            {{-- 영어 토글 --}}
            <label class="flex cursor-pointer items-center justify-between rounded-md border border-gray-100 px-3 py-2">
                <span class="text-sm text-gray-700">{{ __('feature_settings.en_label') }} <span class="text-xs text-gray-400">{{ __('feature_settings.en_sub') }}</span></span>
                <input type="checkbox" wire:model.live="localeEnEnabled" class="peer sr-only">
                <span class="relative h-5 w-9 rounded-full bg-gray-300 transition-colors peer-checked:bg-violet-600
                             after:absolute after:left-0.5 after:top-0.5 after:h-4 after:w-4 after:rounded-full after:bg-white after:transition-transform peer-checked:after:translate-x-4"></span>
            </label>
        </div>
    </div>

    {{-- 🔒 락 관제 그룹 — 돈 흐름 진행 잠금 토글 (super 전용) --}}
    <div class="card max-w-xl" x-data="{ open: true }">
        <button type="button" @click="open = !open" class="flex w-full items-center justify-between">
            <span class="flex items-center gap-2">
                <span class="section-dot bg-rose-500"></span>
                <span class="section-title">{{ __('feature_settings.lock_section') }}</span>
            </span>
            <svg :class="open ? 'rotate-180' : ''" class="h-4 w-4 text-gray-400 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>

        <div x-show="open" x-transition class="mt-3 space-y-2">
            <p class="text-xs text-gray-500">{{ __('feature_settings.lock_hint') }}</p>
            @foreach($this->lockMeta() as $lock => $m)
            <div class="rounded-md border border-gray-100 px-3 py-2">
                <label class="flex cursor-pointer items-center justify-between gap-3">
                    <span class="text-sm text-gray-700">{{ $m['label'] }}
                        <span class="mt-0.5 block text-xs text-gray-400">{{ $m['sub'] }}</span>
                    </span>
                    <input type="checkbox" wire:model.live="lockToggles.{{ $lock }}" class="peer sr-only">
                    <span class="relative h-5 w-9 shrink-0 rounded-full bg-gray-300 transition-colors peer-checked:bg-amber-500
                                 after:absolute after:left-0.5 after:top-0.5 after:h-4 after:w-4 after:rounded-full after:bg-white after:transition-transform peer-checked:after:translate-x-4"></span>
                </label>
                {{-- 필요 입금률(%) — 이 락이 풀리려면 최소 몇 % 입금돼야 하는가 (jin 2026-07-20) --}}
                <div class="mt-2 flex items-center gap-2 border-t border-gray-100 pt-2">
                    <span class="text-xs text-gray-500">{{ __('feature_settings.lock_required_paid') }}</span>
                    <input type="number" min="0" max="100" wire:model="lockThresholds.{{ $lock }}"
                           class="input-base w-20 py-1 text-sm">
                    <span class="text-xs text-gray-400">%</span>
                </div>
            </div>
            @endforeach

            {{-- 바이어 신용도 배점 (jin 2026-08-21) — **제안 표시 전용. 아무것도 차단하지 않는다.**
                 바이어 관리 편집 패널에서 등급·권장 락 %를 보여주는 데만 쓰이고, 실제 반영은
                 사람이 [적용]을 눌러야 일어난다. 자동 연동 안 하는 이유는 BuyerCreditScore 주석 참조. --}}
            <div class="rounded-md border border-gray-100 px-3 py-2">
                <div class="text-sm text-gray-700">{{ __('feature_settings.credit_weights_label') }}
                    <span class="mt-0.5 block text-xs text-gray-400">{{ __('feature_settings.credit_weights_sub') }}</span>
                </div>
                <div class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4">
                    @foreach(\App\Services\BuyerCreditScore::DEFAULT_WEIGHTS as $axis => $default)
                    <div class="flex items-center gap-1">
                        <span class="w-16 shrink-0 text-xs text-gray-500">{{ __('feature_settings.credit_axis_'.$axis) }}</span>
                        <input type="number" min="0" max="100" wire:model="creditWeights.{{ $axis }}"
                               class="input-base w-16 py-1 text-sm">
                    </div>
                    @endforeach
                </div>
                <p class="mt-1.5 text-[11px] text-gray-400">
                    {{ __('feature_settings.credit_weights_sum', ['sum' => array_sum($creditWeights ?: [])]) }}
                </p>
            </div>

            {{-- 채권 유예일 — 선적 전 미수는 판매일+이 일수 지나야 채권 (jin 2026-07-20) --}}
            <div class="flex items-center gap-2 rounded-md border border-gray-100 px-3 py-2">
                <span class="text-sm text-gray-700">{{ __('feature_settings.grace_days_label') }}
                    <span class="mt-0.5 block text-xs text-gray-400">{{ __('feature_settings.grace_days_sub') }}</span>
                </span>
                <input type="number" min="0" wire:model="graceDays" class="input-base ml-auto w-20 py-1 text-sm">
                <span class="text-xs text-gray-400">{{ __('feature_settings.days_unit') }}</span>
            </div>

            {{-- 무담보 한도 기능 on/off (jin 2026-08-10) — 회사마다 쓰는 곳·안 쓰는 곳이 있다.
                 끄면 무담보 판정·표시가 통째로 빠지고 기존 미수율 게이트만 남는다.
                 토글 즉시저장이라 아래 [저장]과 무관하다(락 토글과 같은 방식). --}}
            {{-- ⚠️ 마크업·색은 바로 위 락 토글과 **동일**하게 유지할 것.
                 다른 색(bg-indigo-500 등)을 쓰면 빌드된 CSS 에 없어서 켜도 회색으로 보인다
                 — jin 제보로 실제 발생(운항 필터 pill 과 같은 형태). --}}
            <div class="rounded-md border border-gray-100 px-3 py-2">
                <label class="flex cursor-pointer items-center justify-between gap-3">
                    <span class="text-sm text-gray-700">{{ __('feature_settings.unsecured_limit_label') }}
                        <span class="mt-0.5 block text-xs text-gray-400">{{ __('feature_settings.unsecured_limit_sub') }}</span>
                    </span>
                    <input type="checkbox" wire:model.live="unsecuredLimitEnabled" class="peer sr-only">
                    <span class="relative h-5 w-9 shrink-0 rounded-full bg-gray-300 transition-colors peer-checked:bg-amber-500
                                 after:absolute after:left-0.5 after:top-0.5 after:h-4 after:w-4 after:rounded-full after:bg-white after:transition-transform peer-checked:after:translate-x-4"></span>
                </label>
            </div>

            {{-- 바이어 현금 원장 on/off (jin 2026-09-04) — 기획 docs/design/buyer-cash-ledger.md
                 켜면 판매잔금이 바이어 현금 잔액 안에서만 들어간다. 「미배분 현금이 없는 날」에 켤 것. --}}
            {{-- ⚠️ 색은 위 토글과 **동일**하게(peer-checked:bg-amber-500). 새 색을 쓰면 빌드된 CSS 에
                 없어서 켜도 회색으로 보인다(SKILLS §8 #50). --}}
            <div class="rounded-md border border-gray-100 px-3 py-2">
                <label class="flex cursor-pointer items-center justify-between gap-3">
                    <span class="text-sm text-gray-700">{{ __('feature_settings.buyer_cash_label') }}
                        <span class="mt-0.5 block text-xs text-gray-400">{{ __('feature_settings.buyer_cash_sub') }}</span>
                    </span>
                    <input type="checkbox" wire:model.live="buyerCashEnabled" class="peer sr-only">
                    <span class="relative h-5 w-9 shrink-0 rounded-full bg-gray-300 transition-colors peer-checked:bg-amber-500
                                 after:absolute after:left-0.5 after:top-0.5 after:h-4 after:w-4 after:rounded-full after:bg-white after:transition-transform peer-checked:after:translate-x-4"></span>
                </label>
            </div>

            {{-- 🤝 B2B 파트너스 on/off (jin 2026-11-02) — 회사별. 기획 docs/design/b2b-partners-2026-10-30.md
                 끄면 메뉴·뱃지·필터·바이어 패널 B2B 칸이 숨는다(데이터는 남음). 색은 위 토글과 동일(§8 #50). --}}
            <div class="rounded-md border border-gray-100 px-3 py-2">
                <label class="flex cursor-pointer items-center justify-between gap-3">
                    <span class="text-sm text-gray-700">{{ __('feature_settings.b2b_label') }}
                        <span class="mt-0.5 block text-xs text-gray-400">{{ __('feature_settings.b2b_sub') }}</span>
                    </span>
                    <input type="checkbox" wire:model.live="b2bPartnersEnabled" class="peer sr-only">
                    <span class="relative h-5 w-9 shrink-0 rounded-full bg-gray-300 transition-colors peer-checked:bg-amber-500
                                 after:absolute after:left-0.5 after:top-0.5 after:h-4 after:w-4 after:rounded-full after:bg-white after:transition-transform peer-checked:after:translate-x-4"></span>
                </label>
            </div>

            {{-- 💱 환차·판매잔금 환율 (jin 2026-11-17) — 회사별. 비우면 종전 동작. 저장 버튼 1개, 감사 1건. --}}
            <div class="rounded-md border border-gray-100 px-3 py-2" data-fx-settings>
                <p class="text-sm text-gray-700">{{ __('feature_settings.fx_title') }}
                    <span class="mt-0.5 block text-xs text-gray-400">{{ __('feature_settings.fx_sub') }}</span>
                </p>
                <div class="mt-2 grid grid-cols-1 gap-2 border-t border-gray-100 pt-2 sm:grid-cols-3">
                    <label class="block text-xs text-gray-600">{{ __('feature_settings.fx_excluded_from') }}
                        <input type="month" wire:model="fxExcludedFrom" class="input-base mt-1 w-full" />
                        <span class="mt-0.5 block text-[10px] text-gray-400">{{ __('feature_settings.fx_excluded_from_hint') }}</span>
                        @error('fxExcludedFrom')<span class="block text-[11px] text-red-500">{{ $message }}</span>@enderror
                    </label>
                    <label class="block text-xs text-gray-600">{{ __('feature_settings.payment_rate_auto_from') }}
                        <input type="text" data-date wire:model="paymentRateAutoFrom" placeholder="2026-12-01" class="input-base mt-1 w-full" />
                        <span class="mt-0.5 block text-[10px] text-gray-400">{{ __('feature_settings.payment_rate_auto_from_hint') }}</span>
                        @error('paymentRateAutoFrom')<span class="block text-[11px] text-red-500">{{ $message }}</span>@enderror
                    </label>
                    <label class="block text-xs text-gray-600">{{ __('feature_settings.payment_rate_kind') }}
                        <select wire:model="paymentRateKind" class="input-base mt-1 w-full">
                            <option value="receive">{{ __('feature_settings.payment_rate_kind_receive') }}</option>
                            <option value="base">{{ __('feature_settings.payment_rate_kind_base') }}</option>
                        </select>
                        <span class="mt-0.5 block text-[10px] text-gray-400">{{ __('feature_settings.payment_rate_kind_hint') }}</span>
                    </label>
                </div>
                <div class="mt-2 flex justify-end">
                    <button type="button" wire:click="saveFxSettings" class="btn-primary text-xs">{{ __('common.save') }}</button>
                </div>
            </div>

            {{-- 📱 카톡자동화 「내 카톡 할 일」 on/off (jin 2026-11-10) — 회사별, 기본 꺼짐. 기획 docs/design/kakao-automation.md
                 끄면 메뉴·페이지·PC 수집기 API 가 막힌다(저장된 메시지는 남음). 분류 키는 서버 .env(ANTHROPIC_API_KEY). --}}
            <div class="rounded-md border border-gray-100 px-3 py-2" data-kakao-assistant-setting>
                <label class="flex cursor-pointer items-center justify-between gap-3">
                    <span class="text-sm text-gray-700">{{ __('feature_settings.kakao_label') }}
                        <span class="mt-0.5 block text-xs text-gray-400">{{ __('feature_settings.kakao_sub') }}</span>
                    </span>
                    <input type="checkbox" wire:model.live="kakaoAssistantEnabled" class="peer sr-only">
                    <span class="relative h-5 w-9 shrink-0 rounded-full bg-gray-300 transition-colors peer-checked:bg-amber-500
                                 after:absolute after:left-0.5 after:top-0.5 after:h-4 after:w-4 after:rounded-full after:bg-white after:transition-transform peer-checked:after:translate-x-4"></span>
                </label>
                @if($kakaoAssistantEnabled)
                    {{-- 수치(jin 11-10 «하루 상한 설정값 없는데?») — Setting::kakao*() 가 읽는 키 5개. 저장 버튼 1개, 감사 1건 --}}
                    <div class="mt-2 grid grid-cols-2 gap-2 border-t border-gray-100 pt-2 sm:grid-cols-5" data-kakao-params>
                        @foreach(['kakao_daily_cost_cap_krw' => 'kakao_param_cap', 'kakao_max_new_per_read' => 'kakao_param_max_new', 'kakao_read_days' => 'kakao_param_read_days', 'kakao_window_days' => 'kakao_param_window', 'kakao_urgent_hours' => 'kakao_param_urgent', 'kakao_missed_days' => 'kakao_param_missed'] as $key => $label)
                            <label class="text-xs text-gray-600">{{ __('feature_settings.'.$label) }}
                                <input type="number" min="{{ self::KAKAO_PARAM_MIN[$key] }}" wire:model="kakaoParams.{{ $key }}" class="input-base mt-0.5 h-9 w-full text-sm sm:h-8" aria-label="{{ __('feature_settings.'.$label) }}">
                            </label>
                        @endforeach
                    </div>
                    <div class="mt-1.5 flex items-center justify-between gap-2">
                        <span class="text-[11px] text-gray-400">{{ __('feature_settings.kakao_params_sub') }}</span>
                        <button type="button" wire:click="saveKakaoParams" class="rounded border border-gray-300 bg-white px-2.5 py-1 text-xs text-gray-700 hover:bg-gray-50">{{ __('feature_settings.kakao_params_save') }}</button>
                    </div>
                @endif
            </div>

            {{-- 🧾 내수직원 월정산 on/off + 볼 사람 (jin 2026-11-03) — 회사별. 끄면 내수 탭·업로드·메뉴·「내수」 역할이 숨는다(데이터는 남음). --}}
            <div class="rounded-md border border-gray-100 px-3 py-2" data-domestic-payout-setting>
                <label class="flex cursor-pointer items-center justify-between gap-3">
                    <span class="text-sm text-gray-700">{{ __('feature_settings.domestic_label') }}
                        <span class="mt-0.5 block text-xs text-gray-400">{{ __('feature_settings.domestic_sub') }}</span>
                    </span>
                    <input type="checkbox" wire:model.live="domesticPayoutEnabled" class="peer sr-only">
                    <span class="relative h-5 w-9 shrink-0 rounded-full bg-gray-300 transition-colors peer-checked:bg-amber-500
                                 after:absolute after:left-0.5 after:top-0.5 after:h-4 after:w-4 after:rounded-full after:bg-white after:transition-transform peer-checked:after:translate-x-4"></span>
                </label>
            </div>

            {{-- 🔒 사내직원관리 공개 범위 (jin 2026-11-04) — 사람 × 칸 체크. 내수직원 = 탭 전체(내수직원 월정산 포함), 나머지 = 급여 항목.
                 사내직원관리에서만 숨긴다(월정산·결재 화면 무관). 처음엔 급여 칸 전원 체크(= 종전). 시스템관리자는 늘 본다. --}}
            @php $pvCats = \App\Models\Salesman::PAYROLL_VIEW_CATEGORIES; if (! $domesticPayoutEnabled) { unset($pvCats['domestic']); }
                 // 🧾 사내직원 월정산 볼 사람(jin 2026-11-05) — 급여 칸이 아니라 메뉴 칸. 맨 앞에(내수직원과 나란히).
                 $pvCats = ['staff_payout' => __('feature_settings.staff_payout_col')] + $pvCats;
                 // 🧮 「정산 처리」 화면 볼 사람(jin 2026-11-28) — 메뉴 칸. 맨 앞에.
                 $pvCats = ['settlement' => __('feature_settings.settlement_col')] + $pvCats;
                 // 📱 카톡자동화 쓰는 사람(jin 2026-11-10) — 회사 토글이 켜진 회사만 칸이 보인다. 전원 후보라 모든 줄에 체크칸.
                 if ($kakaoAssistantEnabled) { $pvCats['kakao'] = __('feature_settings.kakao_col'); }
                 // 🤖 개인 AI 커넥터 쓸 사람(jin 2026-12-04) — 스위치를 켠 회사만 칸이 보인다. 전원 후보.
                 if ($aiConnectorEnabled) { $pvCats['ai_connector'] = __('feature_settings.ai_connector_col'); } @endphp
            <div class="rounded-md border border-gray-100 px-3 py-2" data-payroll-viewers>
                <div class="text-sm text-gray-700">{{ __('feature_settings.payroll_viewers') }}
                    <span class="mt-0.5 block text-xs text-gray-400">{{ __('feature_settings.payroll_viewers_sub') }}</span>
                </div>
                {{-- 사람 칸(왼쪽)·머리글(위)을 붙여 둔다 — 칸이 늘어 가로로 밀어도 누구 줄인지 보이게 (jin 2026-11-28). 새 유틸 클래스 대신 style(빌드 무관). --}}
                <div class="mt-2 overflow-auto" style="max-height:70vh" data-payroll-viewers-scroll>
                    <table class="w-full min-w-[520px] text-xs">
                        <thead><tr class="border-b border-gray-200 text-gray-500">
                            <th class="bg-white py-1 pr-2 text-left font-normal" style="position:sticky;left:0;top:0;z-index:3">{{ __('feature_settings.payroll_viewers_person') }}</th>
                            @foreach($pvCats as $cat => $label)
                            <th class="bg-white px-1 py-1 text-center font-normal whitespace-nowrap" style="position:sticky;top:0;z-index:2">
                                {{-- 헤더 클릭 = 그 칸 전체 선택/해제 (jin 11-10) --}}
                                <button type="button" wire:click="toggleViewerColumn('{{ $cat }}')" class="h-9 rounded px-1 text-gray-500 underline decoration-dotted underline-offset-2 hover:bg-gray-100 hover:text-gray-800 sm:h-7" title="{{ __('feature_settings.payroll_viewers_toggle_col') }}" data-viewer-col-toggle="{{ $cat }}">{{ $label }}</button>
                            </th>
                            @endforeach
                        </tr></thead>
                        <tbody class="divide-y divide-gray-100">
                        @foreach($this->payrollViewerCandidates as $cand)
                        <tr data-payroll-viewer-row="{{ $cand->id }}">
                            <td class="bg-white py-1 pr-2 whitespace-nowrap text-gray-700" style="position:sticky;left:0;z-index:1">{{ $cand->name }} <span class="text-gray-400">· {{ $cand->approval_title ?: ($cand->permission === 'user' ? $cand->role : __('nav.permission.'.$cand->permission)) }}</span></td>
                            @foreach($pvCats as $cat => $label)
                            @if(! in_array($cat, ['kakao', 'ai_connector'], true) && ! $cand->canEditPayroll())
                            <td class="px-1 py-1 text-center text-gray-300">—</td>{{-- 급여 칸은 급여 입력 권한자(관리 이상·재무)만 --}}
                            @else
                            <td class="px-1 py-1 text-center"><input type="checkbox" wire:model="payrollViewerMatrix.{{ $cat }}" value="{{ $cand->id }}" class="h-4 w-4 rounded border-gray-300" aria-label="{{ $cand->name }} {{ $label }}"></td>
                            @endif
                            @endforeach
                        </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="mt-1.5 flex justify-end">
                    <button type="button" wire:click="savePayrollViewers" class="rounded border border-gray-300 bg-white px-2.5 py-1 text-xs text-gray-700 hover:bg-gray-50">{{ __('feature_settings.payroll_viewers_save') }}</button>
                </div>
            </div>

            <div class="flex justify-end pt-1">
                <button type="button" wire:click="saveLockParams" class="btn-primary px-4 py-1.5 text-sm">
                    {{ __('feature_settings.save_thresholds') }}
                </button>
            </div>
        </div>
    </div>

    {{-- 사내 업무 도우미 그룹 (jin 2026-07-24) --}}
    <div class="card max-w-xl" x-data="{ open: true }">
        <button type="button" @click="open = !open" class="flex w-full items-center justify-between">
            <span class="flex items-center gap-2">
                <span class="section-dot bg-violet-500"></span>
                <span class="section-title">{{ __('feature_settings.assistant_section') }}</span>
            </span>
            <svg :class="open ? 'rotate-180' : ''" class="h-4 w-4 text-gray-400 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>
        <div x-show="open" x-transition class="mt-3 space-y-3">
            <p class="text-xs text-gray-500">{{ __('feature_settings.assistant_hint') }}</p>
            <label class="flex cursor-pointer items-center justify-between rounded-md border border-gray-100 px-3 py-2">
                <span class="text-sm text-gray-700">{{ __('feature_settings.assistant_label') }} <span class="text-xs text-gray-400">{{ __('feature_settings.assistant_sub') }}</span></span>
                <input type="checkbox" wire:model.live="assistantEnabled" class="peer sr-only">
                <span class="relative h-5 w-9 rounded-full bg-gray-300 transition-colors peer-checked:bg-violet-500
                             after:absolute after:left-0.5 after:top-0.5 after:h-4 after:w-4 after:rounded-full after:bg-white after:transition-transform peer-checked:after:translate-x-4"></span>
            </label>
            @unless(config('assistant.enabled'))
                <p class="text-[11px] text-amber-600">{{ __('feature_settings.assistant_infra_warn') }}</p>
            @endunless
            {{-- 🤖 개인 AI 커넥터 (jin 2026-12-04) — 직원이 원래 쓰던 AI(ChatGPT 등)가 그 사람의 ERP 권한으로 읽는 창구. 쓸 사람은 위 「공개 범위」 표의 「AI 커넥터」 칸. --}}
            <label class="flex cursor-pointer items-center justify-between gap-3 rounded-md border border-gray-100 px-3 py-2" data-ai-connector-toggle>
                <span class="text-sm text-gray-700">{{ __('feature_settings.ai_connector_label') }}
                    <span class="mt-0.5 block text-xs text-gray-400">{{ __('feature_settings.ai_connector_sub') }}</span>
                </span>
                <input type="checkbox" wire:model.live="aiConnectorEnabled" class="peer sr-only">
                <span class="relative h-5 w-9 shrink-0 rounded-full bg-gray-300 transition-colors peer-checked:bg-violet-500
                             after:absolute after:left-0.5 after:top-0.5 after:h-4 after:w-4 after:rounded-full after:bg-white after:transition-transform peer-checked:after:translate-x-4"></span>
            </label>
            @if($aiConnectorEnabled)
                <p class="text-[11px] text-gray-500" data-ai-connector-url>{{ __('feature_settings.ai_connector_url') }} <code class="rounded bg-gray-100 px-1">{{ url('/mcp/erp') }}</code></p>
            @endif
        </div>
    </div>

    {{-- 알람 그룹 --}}
    <div class="card max-w-xl" x-data="{ open: true }">
        <button type="button" @click="open = !open" class="flex w-full items-center justify-between">
            <span class="flex items-center gap-2">
                <span class="section-dot bg-amber-500"></span>
                <span class="section-title">{{ __('feature_settings.alarm_section') }}</span>
            </span>
            <svg :class="open ? 'rotate-180' : ''" class="h-4 w-4 text-gray-400 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>

        <div x-show="open" x-transition class="mt-3 space-y-3">
            <p class="text-xs text-gray-500">{{ __('feature_settings.alarm_hint') }}</p>
            <label class="flex cursor-pointer items-center justify-between rounded-md border border-gray-100 px-3 py-2">
                <span class="text-sm text-gray-700">{{ __('feature_settings.alarm_label') }} <span class="text-xs text-gray-400">{{ __('feature_settings.alarm_sub') }}</span></span>
                <input type="checkbox" wire:model.live="alarmEnabled" class="peer sr-only">
                <span class="relative h-5 w-9 rounded-full bg-gray-300 transition-colors peer-checked:bg-amber-500
                             after:absolute after:left-0.5 after:top-0.5 after:h-4 after:w-4 after:rounded-full after:bg-white after:transition-transform peer-checked:after:translate-x-4"></span>
            </label>

            {{-- item 9 — 알람 항목별 "며칠 전" 리드데이 --}}
            <div class="space-y-2 rounded-md border border-gray-100 px-3 py-2">
                <p class="text-xs font-medium text-gray-600">{{ __('feature_settings.alarm_lead_title') }}</p>
                @foreach($this->alarmLeadMeta() as $k => $m)
                <div class="flex items-center justify-between gap-2">
                    <span class="text-sm text-gray-700">{{ $m['label'] }}</span>
                    <div class="flex items-center gap-1">
                        <input type="number" min="0" wire:model="alarmLeadDays.{{ $k }}" class="input-base w-20 text-right" />
                        <span class="text-xs text-gray-400">{{ __('feature_settings.alarm_lead_unit') }}</span>
                    </div>
                </div>
                @endforeach
                <div class="flex justify-end pt-1">
                    <button wire:click="saveAlarmParams" class="btn-primary text-xs" wire:loading.attr="disabled" wire:target="saveAlarmParams">{{ __('common.save') }}</button>
                </div>
            </div>
        </div>
    </div>

    {{-- 사업자등록증 (jin 2026-09-11) — 세금계산서 요청 알림톡이 딜러에게 링크로 보낸다.
         🚫 도장과 달리 PDF 라 미리보기를 안 띄운다. 등록 여부만 보여준다. --}}
    <div class="card max-w-xl" x-data="{ open: false }">
        <button type="button" @click="open = !open" class="flex w-full items-center justify-between">
            <span class="flex items-center gap-2">
                <span class="section-dot bg-emerald-500"></span>
                <span class="section-title">{{ __('feature_settings.biz_cert_section') }}</span>
                @if ($bizCertPath)
                    <span class="badge badge-green">{{ __('feature_settings.stamp_uploaded') }}</span>
                @else
                    <span class="badge badge-gray">{{ __('feature_settings.biz_cert_none') }}</span>
                @endif
            </span>
            <svg :class="open ? 'rotate-180' : ''" class="h-4 w-4 text-gray-400 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>

        <div x-show="open" x-transition class="mt-3 space-y-3">
            <p class="text-xs text-gray-500">{{ __('feature_settings.biz_cert_hint') }}</p>
            <div class="rounded-md border border-emerald-100 bg-emerald-50 px-3 py-1.5 text-xs text-emerald-800">
                {{ __('feature_settings.telegram_company_note', ['company' => $this->currentCompanyLabel()]) }}
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <label x-data
                    x-on:dragover.prevent="$el.classList.add('brightness-95')"
                    x-on:dragleave.prevent="$el.classList.remove('brightness-95')"
                    x-on:drop.prevent="$el.classList.remove('brightness-95'); if ($event.dataTransfer?.files?.length) { $refs.bc.files = $event.dataTransfer.files; $refs.bc.dispatchEvent(new Event('change', { bubbles: true })); }"
                    class="btn-primary cursor-pointer text-sm">
                    <span wire:loading.remove wire:target="bizCertUpload">{{ __('feature_settings.biz_cert_upload_btn') }}</span>
                    <span wire:loading wire:target="bizCertUpload">…</span>
                    <input x-ref="bc" type="file" wire:model="bizCertUpload" accept="application/pdf" class="hidden">
                </label>
                @if ($bizCertPath)
                    <button type="button" wire:click="removeBizCert" wire:confirm="{{ __('feature_settings.biz_cert_remove_confirm') }}"
                            class="text-sm text-gray-500 underline hover:text-rose-600">
                        {{ __('feature_settings.stamp_remove_btn') }}
                    </button>
                @endif
            </div>

            @error('bizCertUpload') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror

            <hr class="section-divider">

            {{-- 알림톡 본문에 실리는 값 — 회사별로 달라서 여기서 받는다. --}}
            <div>
                <label class="block text-sm font-medium text-gray-700">{{ __('feature_settings.biz_cert_name_label') }}</label>
                <input wire:model="bizCertName" type="text" class="input-base mt-1 w-full" autocomplete="off" />
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700">{{ __('feature_settings.biz_cert_number_label') }}</label>
                <input wire:model="bizCertNumber" type="text" class="input-base mt-1 w-full font-mono text-sm" placeholder="000-00-00000" autocomplete="off" />
                <p class="mt-1 text-xs text-gray-400">{{ __('feature_settings.biz_cert_number_hint') }}</p>
            </div>
            <div class="flex justify-end">
                <button wire:click="saveBizCertInfo" class="btn-primary">{{ __('common.save') }}</button>
            </div>
        </div>
    </div>

    {{-- 도장 · 서명 그룹 --}}
    <div class="card max-w-xl" x-data="{ open: true }">
        <button type="button" @click="open = !open" class="flex w-full items-center justify-between">
            <span class="flex items-center gap-2">
                <span class="section-dot bg-rose-500"></span>
                <span class="section-title">{{ __('feature_settings.stamp_section') }}</span>
            </span>
            <svg :class="open ? 'rotate-180' : ''" class="h-4 w-4 text-gray-400 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>

        <div x-show="open" x-transition class="mt-3 space-y-3">
            <p class="text-xs text-gray-500">{{ __('feature_settings.stamp_hint') }}</p>

            @foreach ($this->stampSlots() as $slot)
                <div class="rounded-md border border-gray-100 px-3 py-3">
                    <div class="flex items-center justify-between">
                        <span class="text-sm text-gray-700">
                            {{ $slot['label'] }}
                            <span class="text-xs text-gray-400">{{ $slot['sub'] }}</span>
                        </span>
                        @if (($stampPaths[$slot['role']] ?? null))
                            <span class="badge badge-green">{{ __('feature_settings.stamp_uploaded') }}</span>
                        @else
                            <span class="badge badge-gray">{{ __('feature_settings.stamp_default') }}</span>
                        @endif
                    </div>

                    @if (($stampUrls[$slot['role']] ?? null))
                        <div class="mt-2">
                            <img src="{{ $stampUrls[$slot['role']] }}" alt="{{ $slot['role'] }}" class="max-h-20 rounded border border-gray-200 bg-white p-1">
                        </div>
                    @endif

                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        <label x-data
                            x-on:dragover.prevent="$el.classList.add('brightness-95')"
                            x-on:dragleave.prevent="$el.classList.remove('brightness-95')"
                            x-on:drop.prevent="$el.classList.remove('brightness-95'); if ($event.dataTransfer?.files?.length) { $refs.st.files = $event.dataTransfer.files; $refs.st.dispatchEvent(new Event('change', { bubbles: true })); }"
                            class="btn-primary cursor-pointer text-sm">
                            <span wire:loading.remove wire:target="{{ $slot['prop'] }}">{{ __('feature_settings.stamp_upload_btn') }}</span>
                            <span wire:loading wire:target="{{ $slot['prop'] }}">…</span>
                            <input x-ref="st" type="file" wire:model="{{ $slot['prop'] }}" accept="image/png,image/jpeg" class="hidden">
                        </label>
                        @if (($stampPaths[$slot['role']] ?? null))
                            <button type="button" wire:click="removeStamp('{{ $slot['role'] }}')" class="text-sm text-gray-500 underline hover:text-rose-600">
                                {{ __('feature_settings.stamp_remove_btn') }}
                            </button>
                        @endif
                    </div>

                    @error($slot['prop'])
                        <p class="mt-2 text-xs text-rose-600">{{ $message }}</p>
                    @enderror
                </div>
            @endforeach
        </div>
    </div>

    {{-- 도장 위치 조정 그룹 — 서류별 슬롯에 dx/dy 오프셋·크기(W/H). super 전용 --}}
    <div class="card max-w-3xl" x-data="{ open: false }">
        <button type="button" @click="open = !open" class="flex w-full items-center justify-between">
            <span class="flex items-center gap-2">
                <span class="section-dot bg-rose-400"></span>
                <span class="section-title">{{ __('feature_settings.stamp_pos_section') }}</span>
            </span>
            <svg :class="open ? 'rotate-180' : ''" class="h-4 w-4 text-gray-400 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>

        <div x-show="open" x-transition class="mt-3 space-y-4">
            <p class="text-xs text-gray-500">{{ __('feature_settings.stamp_pos_hint') }}</p>

            @foreach ($this->stampPositionGroups() as $docLabel => $slots)
                <div class="rounded-md border border-gray-100 p-3">
                    <div class="mb-2 text-sm font-semibold text-gray-700">{{ $docLabel }}</div>
                    <div class="space-y-2">
                        @foreach ($slots as $key => $p)
                            <div class="flex flex-wrap items-center gap-2 text-xs">
                                <span class="w-40 shrink-0 text-gray-600">{{ $p['slot'] }}</span>
                                <label class="flex items-center gap-1">X
                                    <input type="number" wire:model="stampPositions.{{ $key }}.dx" class="input-base w-16 px-1 py-0.5 text-right"></label>
                                <label class="flex items-center gap-1">Y
                                    <input type="number" wire:model="stampPositions.{{ $key }}.dy" class="input-base w-16 px-1 py-0.5 text-right"></label>
                                <label class="flex items-center gap-1">W
                                    <input type="number" wire:model="stampPositions.{{ $key }}.w" class="input-base w-16 px-1 py-0.5 text-right"></label>
                                <label class="flex items-center gap-1">H
                                    <input type="number" wire:model="stampPositions.{{ $key }}.h" class="input-base w-16 px-1 py-0.5 text-right"></label>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endforeach

            <div class="flex justify-end">
                <button wire:click="saveStampPositions" class="btn-primary">{{ __('common.save') }}</button>
            </div>
        </div>
    </div>
</div>
