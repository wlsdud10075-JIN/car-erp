<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

class User extends Authenticatable implements OAuthenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;   // HasApiTokens = 🤖 AI 커넥터의 OAuth 토큰(2026-12-04 시범). 화면 로그인과 무관

    // 큐 14-1 — '전체' role 삭제. '관리' 신설 (서브관리자 — 승인 권한).
    // admin/super는 role 무관 (permission 기반)이라 임의 값 가능 — 시더에서 '관리'로 통일.
    public const ROLES = ['영업', '수출통관', '재무', '관리'];

    /**
     * 검차직원 역할 (jin 2026-10-14 «사용자관리에서 한번에 관리») — 🚫 `ROLES` 밖에 둔다.
     * `canAccessErp()` 가 `role ∈ ROLES` 를 보므로 ERP 가 열리지 않는다('전체' 기본값이 안전망인 것과 같은 원리).
     * 로그인하지 않는 사람이라 이메일 없음·비밀번호 무작위. 저장 시 Salesman(type=inspector)으로 미러된다.
     */
    public const INSPECTOR_ROLE = '검차';

    /**
     * 내수직원 역할 (jin 2026-11-03 «검차직원과 같아») — 국내 평가사. 검차직원과 같은 원리로 `ROLES` 밖·로그인 없음.
     * 저장 시 Salesman(type=domestic_staff)으로 미러되고, 월 금액은 사내직원관리 「평가수수료정산」 업로드로 들어온다.
     * 🚫 키에 「domestic」 하나만 쓰지 말 것 — 차량 국내판매(`is_domestic`)와 뜻이 다르다.
     */
    public const DOMESTIC_STAFF_ROLE = '내수';

    /** 로그인하지 않는 일반사용자 역할(이메일·비밀번호 없이 등록) — 검차직원·내수직원. */
    public const NO_LOGIN_ROLES = [self::INSPECTOR_ROLE, self::DOMESTIC_STAFF_ROLE];

    /** 영업이 아닌 일반사용자 역할 — 사내직원관리에 「직원(staff)」으로 미러돼 급여를 적는다(2026-10-14). */
    public const STAFF_ROLES = ['관리', '수출통관', '재무'];   // 순서 = 사내직원관리 탭 순서(jin «관리, 수출통관, 재무»)

    /** 사용자 관리 폼의 역할 선택지 = ERP 역할 + 검차직원 + 내수직원. 필터 칩 순서도 이것. */
    public const ROLE_OPTIONS = ['영업', '수출통관', '재무', '관리', self::INSPECTOR_ROLE, self::DOMESTIC_STAFF_ROLE];

    /** 화면에 내놓는 역할 — 내수직원 월정산이 꺼진 회사는 「내수」를 안 보인다(jin 2026-11-03 «내수 기능 통째로 숨김»). */
    public static function roleOptions(): array
    {
        return Setting::domesticPayoutEnabled()
            ? self::ROLE_OPTIONS
            : array_values(array_diff(self::ROLE_OPTIONS, [self::DOMESTIC_STAFF_ROLE]));
    }

    // item 1 (jin 2026-07-07) — 권한 등급. super > admin(대표) > manager(업무관리자) > user.
    //   manager = admin 등가 권한에서 [기능설정·단계강제·super/admin 계정관리]만 제외.
    //   Phase 2 정산지급 월정산 승인 사다리의 중간 계단([관리]→manager→대표).
    public const PERMISSIONS = ['super', 'admin', 'manager', 'user'];

    /**
     * 월정산 결재 직급 (v3, jin 2026-10-08) — 최고관리자(admin)에게만 붙는다. 상신 때 업무관리자가 직급별 결재권자를
     * 고른다. 🔑 null = 종전 동작(직급 없는 최고관리자 = 최종 승인자) — 직급을 아무도 안 넣은 회사도 지금처럼 돈다.
     */
    public const APPROVAL_TITLES = ['부장', '상무', '대표'];

    // 2026-05-21 — 정산 분류 (role='영업' 일 때만 사용).
    // 사용자 결정: Salesman.type 단일 관리 → User.type 으로 이동. /admin/users 폼에서 입력.
    // 저장 시 연결된 Salesman.type 미러링 (Vehicle::saved 훅 호환 위해).
    public const TYPES = [
        'employee' => '사내직원',
        'freelance' => '프리랜서',
    ];

    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'permission',
        'role',
        'approval_title',
        'type',
        'locale',
        'manager_user_id',
        'last_login_at',
    ];

    // i18n Phase 0 — 지원 언어. 'ko' 기본(항상), 'en'은 super가 기능설정에서 활성화해야 노출.
    public const LOCALES = ['ko', 'en'];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'is_viewer' => 'boolean',
        ];
    }

    /**
     * 👁️ 뷰어(읽기 전용) — 최고관리자와 같은 메뉴 · 같은 범위를 보되 아무것도 바꾸지 못한다 (jin 2026-12-03, 사외이사 등).
     * 표시는 **최고관리자 계정에만** 뜻이 있다(다른 권한에 켜져 있어도 무시). 쓰기는 `App\Support\ViewerGuard` 가 한 곳에서 막는다.
     * 🚫 `$fillable` 에 넣지 않는다 — 사용자 관리에서 시스템관리자가 직접 대입할 때만 바뀐다.
     */
    public function isViewer(): bool
    {
        return $this->permission === 'admin' && (bool) $this->is_viewer;
    }

    public function isSuperAdmin(): bool
    {
        return $this->permission === 'super';
    }

    /**
     * 🛰️ 관제센터를 열 수 있나 (jin 2026-11-12 «관제센터는 오직 나만») — 시스템관리자 **그리고** OPS_OWNER_EMAILS 에 적힌 계정.
     * super 를 나중에 하나 더 만들어도 저절로 열리지 않게 두 겹. 목록이 비면 아무도 못 연다.
     */
    public function isOpsOwner(): bool
    {
        return $this->isSuperAdmin()
            && in_array(strtolower((string) $this->email), (array) config('services.ops.owner_emails', []), true);
    }

    public function isAdmin(): bool
    {
        return in_array($this->permission, ['super', 'admin'], true);
    }

    public function isUser(): bool
    {
        return $this->permission === 'user';
    }

    // item 1 — 업무관리자(중간 관리 등급). isAdmin(super|admin)과 별개.
    //   canX() 그랜트 위치에 admin과 함께 들어가 관리자대시보드·로그·사용자관리·ERP 전반을 얻는다.
    //   예외(manager 제외): canToggleFeatures·canForceStageJump(super 전용), super/admin 계정관리.
    public function isManager(): bool
    {
        return $this->permission === 'manager';
    }

    public function canAccessAdmin(): bool
    {
        return $this->isAdmin() || $this->isManager();
    }

    public function canAccessErp(): bool
    {
        if ($this->isAdmin() || $this->isManager()) {
            return true;
        }

        return $this->permission === 'user' && in_array($this->role, self::ROLES, true);
    }

    public function canAccessSales(): bool
    {
        if ($this->isAdmin() || $this->isManager()) {
            return true;
        }

        // 큐 14-1 — '전체' 분기 제거. '관리'도 영업 화면 조회 가능 (업무 파악 의도).
        return in_array($this->role, ['영업', '관리'], true);
    }

    public function canAccessClearance(): bool
    {
        if ($this->isAdmin() || $this->isManager()) {
            return true;
        }

        return in_array($this->role, ['수출통관', '관리'], true);
    }

    public function canAccessSettlement(): bool
    {
        if ($this->isAdmin() || $this->isManager()) {
            return true;
        }

        return in_array($this->role, ['재무', '관리'], true);
    }

    /**
     * 통장 마감잔액 입력 권한 (자금 현황, jin 2026-07-23).
     *   재무(일반사용자)·업무관리자(+super/admin). 업무 대시보드 입력 카드 노출·capture 액션 가드.
     *   🔀 2026-10-15 (jin «전부 오픈될 필요 없어서 — 일반사용자 재무와 업무관리자만») — 일반사용자 [관리] 를 뺐다.
     *      ⚠️ 「관리 이상 = 넷 전부」 기본값(메모리 feedback_manager_and_above)의 **명시적 예외**다.
     *   ⚠️ 입력만 — 손익·원금·재고총액은 안 보임(canViewCapital 별개).
     */
    public function canEnterCashBalance(): bool
    {
        if ($this->isAdmin() || $this->isManager()) {
            return true;
        }

        return $this->role === '재무';
    }

    /**
     * 예치·가수금 열람·기입 (jin 2026-08-05) — 대표가 회사에 넣고 뺀 돈이라 자금 기밀 축.
     *   super/대표(admin)/업무관리자만. **[관리]·재무 제외.**
     *   ⚠️ 통장 마감잔액 입력(canEnterCashBalance)과 **분리된 게이트**다 — 그쪽은 매일 치는 운영 업무라
     *   재무·[관리]도 계속 입력한다. 한 함수로 합치지 말 것(합치면 통장 기입이 같이 막힌다).
     */
    public function canAccessDeposits(): bool
    {
        return $this->isAdmin() || $this->isManager();
    }

    /**
     * 자금 손익 열람 권한 (jin 2026-07-23) — 회사 자본·손익 = 대표 기밀.
     *   super/대표(admin)만. 업무관리자·[관리]·재무 제외 (canViewAdminDashboard 와 동일 게이트).
     */
    public function canViewCapital(): bool
    {
        return $this->isAdmin();   // super/admin 만
    }

    /**
     * 챗봇 재무·채권 등급.
     * 대표·시스템관리자·업무관리자·[관리]·재무가 회사 전체 채권/정산 질문을 조회한다.
     */
    public function canUseFinanceAssistant(): bool
    {
        return $this->canAccessAdmin() || in_array($this->role, ['관리', '재무'], true);
    }

    /** 대표용 챗봇 등급 — 자금·청산가치·손익. 물어봐도 답하지 않는다(jin 2026-07-29). */
    public function canUseExecutiveAssistant(): bool
    {
        return $this->canViewCapital();
    }

    /**
     * 인원별 매출 조회 권한 — 관리 라인만 (jin 2026-07-29).
     *   최고관리자·업무관리자 = 전체 / [관리] = 본인이 담당하는 영업만.
     *   재무·수출통관·영업은 거부 — 담당 영업이 없어 스코프를 주면 "매출 0원"이 되어 버그로 보인다.
     */
    public function canUseSalesPerformanceAssistant(): bool
    {
        return $this->canAccessAdmin() || $this->role === '관리';
    }

    /**
     * 인원별 매출의 조회 범위. null = 전체, 배열 = 해당 Salesman.id 만.
     * 스코프는 [[getSubordinateSalesmanIds]] 단일출처 — 차량·바이어·재고·export 와 같은 범위가 된다.
     *
     * @return array<int>|null
     */
    public function assistantSalesScopeIds(): ?array
    {
        return $this->canAccessAdmin() ? null : $this->getSubordinateSalesmanIds();
    }

    /** 시스템 운영용 챗봇 등급 — 기능설정·연동·시스템 로그. */
    public function canUseSystemAssistant(): bool
    {
        return $this->isSuperAdmin();
    }

    /** @return array<int,string> 로그인 사용자가 검색할 수 있는 RAG 청크 등급. */
    public function assistantAudiences(): array
    {
        $audiences = ['staff'];

        if ($this->canUseFinanceAssistant()) {
            $audiences[] = 'finance';
        }
        if ($this->canUseExecutiveAssistant()) {
            $audiences[] = 'executive';
        }
        if ($this->canUseSystemAssistant()) {
            $audiences[] = 'system';
        }

        return $audiences;
    }

    /**
     * 사내 업무 도우미(로컬 LLM 챗봇) 사용 권한 (jin 2026-07-24).
     *   모든 ERP role은 staff 가이드 사용 가능.
     *   B(인원별·바이어별 미수·채권관리 내역)는 canUseFinanceAssistant()에서 다시 차단.
     *   자금현황·회사 이익 심화는 canViewCapital(super/admin)로 별도 2단계.
     *   audience 색인 배포 전에는 ASSISTANT_STAFF_ENABLED=false로 기존 재무·관리 tier만 노출한다.
     */
    public function canUseAssistant(): bool
    {
        return config('assistant.staff_enabled', false)
            ? $this->canAccessErp()
            : $this->canUseFinanceAssistant();
    }

    /**
     * 큐 19-F — 자금 이체 재무 확정 권한 (회의록 2026-05-16).
     *
     * 2026-05-21 사용자 결정 — 19-F SoD 정책 직접 변경 ('회의 하지 마, 중간 관리자라 그래'):
     *   '관리' role 을 중간 관리자로 정의 → 재무 확정/거부 등 일상 운영 허용.
     *   삭제 등 파괴적 액션만 별도 차단 (transfers 페이지엔 직접 삭제 없어서 추가 가드 없음).
     *   SoD 회의록 19-F 결정은 사용자 직접 결정으로 무효 — 메모리 project_pending_tasks 처리 완료.
     *
     * 허용: super / admin / role∈{재무, 관리}.
     */
    public function canConfirmFinanceTransfer(): bool
    {
        if ($this->isAdmin() || $this->isManager()) {
            return true;
        }

        return in_array($this->role, ['재무', '관리'], true);
    }

    /**
     * 큐 20-B — 매입·판매 잔금 재무 확정 범용 alias.
     * canConfirmFinanceTransfer 와 동일 권한 (super/admin/재무 role).
     * PaymentConfirmationService 에서 사용 — 자금 이체 외 잔금 확정에도 동일 SoD 적용.
     */
    public function canConfirmFinance(): bool
    {
        return $this->canConfirmFinanceTransfer();
    }

    /**
     * 22-A-3a 사용자 정정 (2026-05-20) — 4 항목(계약금/중도금/선수금1/2) 입력 권한.
     *
     * 사용자 의도: "재무와 관리자의 역할을 하는 사람들만 기입" — 영업은 못 건드림.
     * canConfirmFinanceTransfer 와 다른 점: 관리(manager) role 포함.
     *   - 4 항목은 입금 분류 메타데이터 성격 (자금 이체 SoD 와 다름)
     *   - 관리자는 자기 승인을 직접 처리하는 SoD 위반과 무관 — 4 항목 정리는 OK
     *
     * 영업·수출통관은 차단. 잔금 N+ 입력은 별개 (canEditVehicleFinancialFields).
     */
    public function canManagePaymentBreakdown(): bool
    {
        if ($this->isAdmin() || $this->isManager()) {
            return true;
        }

        return in_array($this->role, ['재무', '관리'], true);
    }

    public function canToggleFeatures(): bool
    {
        return $this->isSuperAdmin();
    }

    /**
     * Phase 2 — 월정산 정산지급 승인 사다리 순위.
     *   super(4) > 대표=admin(3) > 업무관리자=manager(2) > [관리]=role관리(1) > 그 외(0).
     *   제출자보다 위 계단이 순서대로 서명(current_level 정확 일치). 대표(3)=고객사 사다리 최상단.
     */
    public function approvalRank(): int
    {
        // 👁️ 뷰어(읽기 전용)는 결재 사다리에 없다 — 결재 차례 · 제출 자격 · 위임 어디에도 안 걸린다.
        if ($this->isViewer()) {
            return 0;
        }

        return match ($this->permission) {
            'super' => 4,
            'admin' => 3,
            'manager' => 2,
            default => $this->role === '관리' ? 1 : 0,
        };
    }

    /**
     * 월정산 정산지급 제출 권한 — [관리](1)·업무관리자(2). 재무·영업·통관·대표는 제출자 아님.
     * 🔧 시스템관리자(super)도 제출할 수 있다(jin 2026-10-15 «시스템관리자도 버튼 보이게 — 그래야 모달을 뭐 뜨고 하는지 보지») — 개발사 점검·대행용.
     *    결재선 없이 올리면 current_level 이 사다리 위(5)라 super 본인의 override 로만 승인된다(알림톡 수신자 없음).
     */
    public function canSubmitPayoutBatch(): bool
    {
        return $this->isSuperAdmin() || in_array($this->approvalRank(), [1, 2], true);
    }

    /** 요청 수명 동안만 유효한 memo — 위임을 켜고 끈 직후엔 `forgetDelegationMemo()` 로 비운다. */
    private $delegatorsMemo = null;

    /**
     * 휴가 대리 위임 (jin 2026-08-07) — 지금 나에게 담당 영업을 맡긴 사람들.
     *
     * 효력 있는 위임만(만료는 조회 시점 판정). 넘어오는 건 **담당 영업 스코프뿐**이다 —
     * 승인 계단·권한 등급은 그대로다(jin: 승인은 며칠이면 다녀와서 처리하면 된다).
     *
     * 요청당 1회만 조회하고 memo — `getSubordinateSalesmanIds()` 는 한 화면에서 4~5번씩 불린다.
     *
     * @return Collection<int, User>
     */
    public function activeDelegators()
    {
        return $this->delegatorsMemo ??= UserDelegation::query()
            ->effective()
            ->where('to_user_id', $this->id)
            ->with('fromUser')
            ->get()
            ->pluck('fromUser')
            ->filter()
            ->values();
    }

    public function forgetDelegationMemo(): void
    {
        $this->delegatorsMemo = null;
    }

    /**
     * 큐 14-2 — 4 승인 액션 권한 (회의록 v5.1 §9-2 + 2026-05-14 회의 합의안).
     *
     * 대상 4 액션:
     *   1. G2 같은 바이어 미수 + 신규 거래
     *   2. 정산 confirmed → paid 전환
     *   3. 민감 액션 (차량 폐기 / RRN 수정 / B/L 수동 발행)
     *   4. 미입금 우회 진행 (진입 기준 입금률 미달 통관·선적 진입 — 기준은 기능설정 값)
     *
     * 허용: super / admin / role='관리'.
     */
    public function canApprove(): bool
    {
        return $this->isAdmin() || $this->isManager() || $this->role === '관리';
    }

    /**
     * 🧾 사내직원 월정산 화면·메뉴·엑셀을 보나 (jin 2026-11-05 «내수처럼 지정한 사람만»).
     * 시스템관리자 = 항상. 기능설정에 한 번도 저장 안 했으면 종전(canApprove — 관리 이상). 저장 뒤엔 체크한 사람만(후보 = 급여 입력 권한자, 재무 포함).
     * 지정 안 된 결재자는 **자기 차례일 때만** — 호출부가 awaitingDecisionBy 를 함께 본다(내수와 같다).
     */
    public function canSeeStaffPayout(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }
        $ids = Setting::staffPayoutViewerIds();
        if ($ids === null) {
            return $this->canApprove();
        }

        return $this->canEditPayroll() && in_array((int) $this->id, $ids, true);
    }

    /**
     * 🧮 「정산 처리」 화면(메뉴·페이지·정산 엑셀·대시보드에서 넘어가는 링크)을 보나 — jin 2026-11-28 «볼 사람 지정 방식으로».
     * 시스템관리자 = 항상. 기능설정에 한 번도 저장 안 했으면 종전(canAccessSettlement — 재무·관리·업무관리자 이상). 저장 뒤엔 그중 체크한 사람만.
     * 🚫 canAccessSettlement 를 대신하지 않는다 — 그쪽은 사내직원관리·재무 처리·월정산 라우트가 같이 쓴다(그대로).
     *    정산 확정·제출 같은 버튼 권한(canConfirmFinance·canSubmitPayoutBatch)도 그대로이고, 화면이 안 보이면 갈 길이 없을 뿐이다.
     */
    public function canSeeSettlementScreen(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }
        if (! $this->canAccessSettlement()) {
            return false;
        }
        $ids = Setting::settlementViewerIds();

        return $ids === null || in_array((int) $this->id, $ids, true);
    }

    /**
     * 📱 카톡자동화 「내 카톡 할 일」(메뉴·페이지·수집기 API)을 쓰나 — jin 2026-11-10 «공개 범위 표에서 공개하는 인원에게만».
     * 회사 토글이 꺼져 있으면 아무도. 시스템관리자 = 항상. 기능설정에 한 번도 저장 안 했으면 종전(로그인하는 전원). 저장 뒤엔 체크한 사람만(후보 = 관리·수출통관·재무·업무관리자·최고관리자, 영업은 로그인하지 않는다).
     * 단일 출처 — 사이드바·페이지 mount·수집기 토큰 미들웨어·수집기 로그인이 전부 이걸 본다(조건을 옮겨 적지 말 것).
     */
    public function canUseKakaoAssistant(): bool
    {
        if (! Setting::kakaoAssistantEnabled()) {
            return false;
        }
        if ($this->isSuperAdmin()) {
            return true;
        }
        $ids = Setting::kakaoViewerIds();

        return $ids === null || in_array((int) $this->id, $ids, true);
    }

    /**
     * 🧾 내수직원 월정산·사내직원관리 내수 탭을 볼 수 있나 (jin 2026-11-03) — 회사 토글이 켜져 있고,
     * 시스템관리자이거나 기능설정에서 지정된 관리 이상. 결재자(대표 등)는 지정 없이 알림톡 링크로 승인 화면을 본다.
     */
    public function canSeeDomesticPayout(): bool
    {
        if (! Setting::domesticPayoutEnabled()) {
            return false;
        }
        if ($this->isSuperAdmin()) {
            return true;
        }

        // 후보 = 급여 입력 권한자(관리 이상 + 재무) — jin 2026-11-04 «볼 사람 자체를 시스템관리자가 설정»(재무도 고를 수 있다).
        return $this->canEditPayroll() && in_array((int) $this->id, Setting::domesticPayoutViewerIds(), true);
    }

    /**
     * 🔒 이 공개 칸(Salesman::PAYROLL_VIEW_CATEGORIES 키)의 급여를 보나 (jin 2026-11-04 — 사내직원관리 한정, 월정산·결재 화면은 무관).
     * 내수직원 = 내수직원 월정산 지정자와 같다. 시스템관리자는 늘 본다. 공개 범위를 한 번도 저장 안 했으면 종전(급여 입력 권한자 모두).
     */
    public function canSeePayrollCategory(string $category): bool
    {
        if ($category === 'domestic') {
            return $this->canSeeDomesticPayout();
        }
        if (! $this->canEditPayroll()) {
            return false;
        }
        if ($this->isSuperAdmin()) {
            return true;
        }
        $map = Setting::payrollViewers();

        return $map === null || in_array((int) $this->id, $map[$category] ?? [], true);
    }

    /** 이 사람(명부 행)의 급여 칸을 보고 고칠 수 있나. 프리랜서(급여 없음)는 종전 권한 그대로. */
    public function canSeePayrollOf(Salesman $s): bool
    {
        $cat = $s->payrollCategory();

        return $cat === null ? $this->canEditPayroll() : $this->canSeePayrollCategory($cat);
    }

    /**
     * 💴 급여 항목(사내직원관리)을 적을 수 있는 사람 = **관리 이상 + 재무** (월정산 v3, jin 2026-10-08
     * «재무가 들어와서 기입»). 재무는 급여·예치금만 — 계정 연결·지급 제외·승계·삭제는 종전대로 canApprove().
     */
    public function canEditPayroll(): bool
    {
        return $this->canApprove() || $this->role === '재무';
    }

    /**
     * 운영 로그 열람 권한 (jin 2026-07-28) — 문서접근로그 / 감사로그 / 메일발송로그.
     * 허용: 시스템관리자 · 최고관리자 · 업무관리자 · role='관리' (= "[관리] 이상").
     *
     * ⚠️ 알림톡 로그·알림톡 안내는 여기 해당 없음 — 그 둘은 isSuperAdmin() 전용(jin 확정).
     */
    public function canViewOperationLogs(): bool
    {
        return $this->canAccessAdmin() || $this->role === '관리';
    }

    /**
     * 큐 21 — 차량 Ledger(회계 영향 필드: 환율·판매가 등 21컬럼) 잠금 해제 권한.
     *
     * 2026-06-22 jin 결정: 등록 후 환율·판매가 정정이 비일비재해 admin/super 외 role='관리'도 허용
     *   (2026-05-18 회의의 "admin/super 전용" 결정을 override). 단 관리는 **본인 팀 차량**(canScopeVehicle)만.
     *   해제 사유 + 필드 값 변경(old→new) 모두 AuditLog 자동 기록(ledger_field_unlocked + recordChange).
     */
    public function canUnlockLedger(Vehicle $vehicle): bool
    {
        if ($this->canAccessAdmin()) {
            return true;   // super/admin — 전체 차량
        }

        return $this->role === '관리' && $this->canScopeVehicle($vehicle);   // 관리 — 본인 팀 차량만 (IDOR 방지)
    }

    /**
     * 사용자 관리(/admin/users) 진입 권한 — super/admin(전체) + 관리(본인 팀 영업만).
     * 2026-06-30 jin: 2026-05-14 "super/admin 전용" 결정을 팀 영업 한정으로 완화.
     *   ⚠️ 관리는 super/admin 계정 생성·변경 절대 불가 — escalation 차단(canManageUserAccount + save 강제).
     */
    public function canManageUsers(): bool
    {
        return $this->isAdmin() || $this->isManager() || $this->role === '관리';
    }

    /**
     * 특정 사용자 계정 변경(편집·저장·삭제) 권한 — IDOR/escalation 단일 출처(SKILLS #26).
     *   super/admin = 전체. 관리 = 본인 팀 영업(영업 role + user permission)만.
     *   ⚠️ 관리는 super/admin/타 관리 계정을 절대 못 건드림 — editingId 클라이언트 주입 방어용으로
     *   openEdit·save(편집)·delete 모든 mutating 경로에서 매번 호출.
     */
    public function canManageUserAccount(User $target): bool
    {
        if ($this->isAdmin()) {
            return true;   // super/admin — 전체 (단 admin은 super 편집 불가 가드는 컴포넌트에서 별도)
        }

        // 업무관리자(manager) — super/admin 계정만 제외, 그 외 전부 관리 (jin item 1 "super/admin만 못 건드림").
        //   ⚠️ manager 가 다른 manager 계정도 관리 가능 — jin 명세. admin/super 로의 승격은 컴포넌트 검증에서 차단.
        if ($this->isManager()) {
            return ! in_array($target->permission, ['super', 'admin'], true);
        }

        if ($this->role !== '관리') {
            return false;
        }

        // 관리 — 대상이 본인 팀 영업(영업 role + 일반 user permission)일 때만.
        return $target->permission === 'user'
            && $target->role === '영업'
            && in_array($target->id, $this->getManagedSalesmanUserIds(), true);
    }

    /**
     * 이 관리가 담당하는 영업 user id 배열 (pivot ∪ 레거시 manager_user_id — getSubordinateSalesmanIds 와 동일 출처군).
     * 휴가 대리 위임(2026-08-07)을 받았으면 위임자의 팀도 합쳐진다 — 대리인이 그 팀 계정을 실제로 관리해야 하므로.
     */
    public function getManagedSalesmanUserIds(): array
    {
        $ids = $this->ownManagedSalesmanUserIds();

        foreach ($this->activeDelegators() as $delegator) {
            $ids = array_merge($ids, $delegator->ownManagedSalesmanUserIds());
        }

        return array_values(array_unique($ids));
    }

    /** 위임을 뺀 본인 팀만 — 위임 연쇄(A→B→C)를 막는 원본. */
    public function ownManagedSalesmanUserIds(): array
    {
        return $this->managedSalesmanUsers()->pluck('users.id')
            ->merge($this->subordinates()->pluck('id'))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * 관리자 대시보드 (/admin/dashboard) 접근 권한 — admin/super 전용.
     *
     * 회의확장씬 사용자 정정 (2026-05-22):
     *   사용자 의도 "관리자 대시보드는 관리자(admin permission)만 볼 수 있어야"
     *   [관리] role 은 차단. 큐 14-2 의 '관리 read-only 권고' 무효화.
     *
     * 용어 정의 (사용자 명세):
     *   - [관리] = role='관리' (일반 user permission + 중간 관리자)
     *   - 관리자 = permission ∈ {super, admin} (최고관리자)
     *
     * 부수 효과:
     *   - AdminDashboardMiddleware 가 [관리]·업무관리자(manager) 차단 → /admin/dashboard 403
     *   - 사이드바 '관리자 대시보드' 메뉴 [관리]·업무관리자 에게 자동 숨김 (show 가 canViewAdminDashboard)
     *   - admin/dashboard.blade.php 의 managerScopeSalesmanIds() 분기는 코드 보존
     *     (defensive — 추후 권한 재확장 시 자동 동작, 현재 dead code 아님 — 영업 role 분기 흐름 유지)
     *
     * 2026-07-08 jin — 관리자 대시보드(회사이익 등 결과중심 KPI)는 최고관리자(super/admin) 전용.
     *   업무관리자(manager)는 admin 등가지만 이 대시보드만 제외(회사 순이익 노출 최소화).
     *   manager 는 로그인 시 erp.dashboard(업무 대시보드)로 진입하므로 랜딩 문제 없음.
     */
    public function canViewAdminDashboard(): bool
    {
        return $this->isAdmin();   // super/admin 만 (업무관리자·[관리] 제외)
    }

    /**
     * 큐 14-2 보강 — 채권관리(/erp/receivables) 접근 권한.
     * 회의록 14 §누락 보강: 정산 user(미수금 회수 책임)와 관리 user(채권 위험 모니터링)도
     * 접근 가능해야 함. 회의록 §6 결정 #6과 동일 원칙 — 모니터링은 광범위 허용, 편집 권한은 분리.
     */
    public function canViewReceivables(): bool
    {
        return $this->isAdmin() || $this->isManager() || in_array($this->role, ['재무', '관리'], true);
    }

    /**
     * 큐 2.6 — 미입금 우회 승인 권한.
     * admin/super + 관리 role 가능. 영업/수출통관/재무 role은 차단.
     *
     * 2026-05-26 외부리뷰 감사 회의 결정 — B/L 100% 게이트 부족분 발급 승인을
     * 관리 role 도 수행. (회의록 §사용자결정 1: "[관리] 및 관리자의 승인")
     */
    public function canApproveUnpaidExport(): bool
    {
        return $this->isAdmin() || $this->isManager() || $this->role === '관리';
    }

    /**
     * 큐 7 확장 C7-a — 차량 회계 민감 컬럼 편집 권한.
     * 매입가·판매가·환율·면장금액·비용9개를 변경할 수 있는 role.
     *
     * 차단 대상: 재무·수출통관 role — 회계 조작 위험 + SoD(Segregation of Duties).
     * 허용: admin/super, 영업·관리.
     *
     * 회의확장씬 2026-05-22 — [관리] 추가:
     *   사용자 헤더 명세 "[관리]가 차량등록부터 거래완료까지 모든 씬 진행" →
     *   [영업]/[재무]/[수출통관] 권한 기본 보유. 27bf24f 정신 (중간 관리자) 일치.
     *   기존 SoD 우려는 19-F 사용자 결정으로 무효화됨.
     *
     * (큐 2.5 회의록 §4 C7 + 큐 14 회의록 Security §SoD)
     */
    public function canEditVehicleFinancialFields(): bool
    {
        return $this->isAdmin() || $this->isManager() || in_array($this->role, ['영업', '관리'], true);
    }

    /**
     * 차량 비용 10개(`Vehicle::DISPLAY_COST_FIELDS`)를 고칠 수 있는가.
     *
     * 🔀 jin 2026-11-14 — 재무도 된다. 2차 정산 안내(차량 창 띠·정산 드로어)가 재무에게
     * 「비용 10개를 실측으로 고친다」고 말하는데, 비용 칸이 위 회계 필드 묶음에 같이 들어
     * 있어 재무 저장이 조용히 원값으로 되돌아갔다. 매입가·판매가·환율은 종전대로 막는다.
     */
    public function canEditVehicleCostFields(): bool
    {
        return $this->canEditVehicleFinancialFields() || $this->role === '재무';
    }

    /**
     * 정산 지급(paid) 뒤 2차 대기 동안 회계 칸 잠금을 풀어 실측 비용을 넣을 수 있는가.
     * = 재무 이상(재무·관리·업무관리자·최고관리자·시스템관리자). 🚫 영업은 넣지 않는다(회의확장씬 #8).
     * 차량 창 2차 대기 띠와 `guardFinancialDriftAfterPaid` 가 같이 본다.
     */
    public function canCorrectSecondaryCosts(): bool
    {
        return $this->isAdmin() || $this->isManager() || in_array($this->role, ['재무', '관리'], true);
    }

    /**
     * 회의확장씬 2026-05-22 — 항구 마스터 (/admin/ports) 접근/편집 권한.
     * 사용자 명세: 항구 마스터 [관리]도 볼 수 있고 수정 가능하도록.
     * canAccessAdmin 과 별개 (사용자 관리·기능 설정은 admin only 유지).
     */
    public function canManagePorts(): bool
    {
        return $this->isAdmin() || $this->isManager() || $this->role === '관리';
    }

    /**
     * 포워딩사(선적현황) 열람/편집 — admin + [관리] (2026-07-08 jin, 항구 마스터와 동일 정책).
     * 라우트 'auth, verified' + Volt mount 가드로 검증.
     */
    public function canManageForwarding(): bool
    {
        return $this->isAdmin() || $this->isManager() || $this->role === '관리';
    }

    /**
     * 큐 2.6 — 단계 역행/skip 강제 진행 권한 (Security 제안).
     * 단계 의존성(C4·C5·H1·H2) 자체를 우회 — super 전용.
     * admin은 미입금 우회만 가능, 단계 자체 skip은 불가.
     */
    public function canForceStageJump(): bool
    {
        return $this->isSuperAdmin();
    }

    /**
     * 2026-05-19 풀회의 안건 C — 말소 처리 [everyone] 권한.
     *
     * 사용자 명세: "어떤 부서든 할 수 있음" — 영업 한정 → 4 role 누구나.
     * 단 SoD 보존: 재무는 자금 흐름 담당이라 말소 처리 근거 없음 → 제외.
     *
     * 허용: super / admin / role∈{영업, 수출통관, 관리}.
     * 차단: role='재무'.
     *
     * 말소 처리에는 RRN 입력이 필수(H10 validation)이므로
     * canHandleDeregistration() 사용자는 RRN silent restore 대상에서 제외 (Day 5 보강).
     */
    public function canHandleDeregistration(): bool
    {
        return $this->isAdmin() || $this->isManager() || in_array($this->role, ['영업', '수출통관', '관리'], true);
    }

    /** 📱 카톡자동화 — 내가 읽는 카톡 방(피벗 my_name = 그 방에서 내 표시명). docs/design/kakao-automation.md §10-2 */
    public function kakaoRooms(): BelongsToMany
    {
        return $this->belongsToMany(KakaoRoom::class, 'kakao_room_users', 'user_id', 'room_id')
            ->withPivot('my_name', 'selected', 'last_seen_at', 'last_result', 'last_result_ok', 'last_result_at')->withTimestamps();
    }

    public function kakaoCollectorTokens(): HasMany
    {
        return $this->hasMany(KakaoCollectorToken::class);
    }

    public function salesman(): HasOne
    {
        return $this->hasOne(Salesman::class);
    }

    // 회의확장씬 #11 (2026-05-22) — [관리]별 담당 영업담당자 배정 (1:N).
    // 영업 user.manager_user_id = [관리] user.id. [관리] 솔팅 산정 input.
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_user_id');
    }

    public function subordinates(): HasMany
    {
        return $this->hasMany(User::class, 'manager_user_id');
    }

    // 2026-06-30 — 관리↔영업 다대다 (영업 1명을 여러 [관리]가 함께 담당). manager_salesman pivot.
    /** 이 [관리] user 가 담당하는 영업 user 들. */
    public function managedSalesmanUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'manager_salesman', 'manager_user_id', 'salesman_user_id');
    }

    /** 내가 남에게 맡긴 위임 (휴가 갈 때 켜는 쪽). */
    public function delegationsGiven(): HasMany
    {
        return $this->hasMany(UserDelegation::class, 'from_user_id');
    }

    /** 나에게 맡겨진 위임 (대신 해주는 쪽). */
    public function delegationsReceived(): HasMany
    {
        return $this->hasMany(UserDelegation::class, 'to_user_id');
    }

    /** 이 영업 user 를 담당하는 [관리] user 들 (사용자관리 다중 배정 UI). */
    public function managers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'manager_salesman', 'salesman_user_id', 'manager_user_id');
    }

    /**
     * 회의확장씬 #11 — [관리]가 담당하는 영업의 Salesman.id 배열.
     * vehicles/buyers 목록 SQL + 영업 select 옵션 필터링에 사용.
     *
     * 호출 컨텍스트:
     *   - role='관리' 사용자만 의미 있음 (subordinates 가 영업 user 들)
     *   - admin/super 는 호출 X (전체 노출 분기 별도)
     *   - role='영업' 은 8711e7d restrictToOwnSalesman 가 우선 (본 함수 호출 X)
     *
     * 빈 배열 = 배정된 영업 0명 → 호출자가 whereIn([]) 로 빈 결과 처리.
     *
     * @return array<int>
     */
    public function getSubordinateSalesmanIds(): array
    {
        $ids = $this->ownSubordinateSalesmanIds();

        // 휴가 대리 위임 (2026-08-07 jin) — 나에게 업무를 맡긴 사람의 팀을 함께 본다.
        //   위임은 1단만 — 위임자의 `own...` 을 쓰므로 A→B→C 연쇄도, A→B→A 순환도 안 생긴다.
        foreach ($this->activeDelegators() as $delegator) {
            $ids = array_merge($ids, $delegator->ownSubordinateSalesmanIds());
        }

        return array_values(array_unique($ids));
    }

    /**
     * 요청 수명 동안만 유효한 memo — 알림톡 스코프 판정이 **차량 수만큼** 이 값을 묻는다.
     * `activeDelegators()` 와 같은 패턴. 배정을 바꾼 직후엔 인스턴스를 다시 읽을 것.
     */
    private $ownSubordinateMemo = null;

    /** 위임을 뺀 본인 팀만. */
    public function ownSubordinateSalesmanIds(): array
    {
        if ($this->ownSubordinateMemo !== null) {
            return $this->ownSubordinateMemo;
        }

        // 2026-06-30 — 다대다 pivot(주 출처) ∪ 레거시 단일 manager_user_id(이관 전·구 코드 호환).
        // UI 저장 시 manager_user_id = pivot 첫 멤버로 유지 → 항상 pivot ⊇ {manager_user_id} →
        // 합집합 = pivot (드리프트·제거 누락 없음). 영업 1명을 여러 [관리]가 담당.
        // 스코프 단일 출처라 차량/buyers/재고/알람/export 전부 자동 적용.
        $userIds = $this->managedSalesmanUsers()->pluck('users.id')
            ->merge($this->subordinates()->pluck('id'))
            ->unique();

        return $this->ownSubordinateMemo = Salesman::query()
            ->whereIn('user_id', $userIds)
            ->pluck('id')
            ->all();
    }

    /**
     * 영업 본인 범위의 Salesman id — 목록·엑셀의 「본인 것만」 조건이 쓴다.
     * 🚪 연결된 담당자가 없으면 0(= 어떤 행과도 안 맞는다) — jin 2026-11-22 «없다면 막는 게 맞음».
     *    구: 조건에 `&& $user->salesman` 이 붙어 있어 연결 없는 영업 계정은 제한이 꺼지고 **전체가 보였다**.
     */
    /**
     * 🤖 AI 커넥터가 쓰는 담당 범위 (2026-12-04) — `canScopeVehicle()` 과 **같은 뜻**을 목록 조건으로 푼 것.
     * null = 전 차량(최고/시스템관리자 · 업무관리자 · 재무 · 수출통관) / 배열 = 그 담당자들의 차만(관리 = 담당 영업 · 영업 = 본인).
     * ERP 를 못 쓰는 계정은 빈 배열(아무것도 없음). 🚫 `assistantSalesScopeIds()` 로 대신하지 않는다 — 그쪽은 재무에게 빈 목록을 준다.
     *
     * @return array<int, int>|null
     */
    public function aiScopeSalesmanIds(): ?array
    {
        if (! $this->canAccessErp()) {
            return [];
        }
        if ($this->isAdmin() || $this->isManager()) {
            return null;
        }

        return match ($this->role) {
            '영업' => [$this->ownSalesmanScopeId()],
            '관리' => $this->getSubordinateSalesmanIds(),
            default => null,
        };
    }

    public function ownSalesmanScopeId(): int
    {
        return (int) ($this->salesman?->id ?? 0);
    }

    /**
     * Review.md #3/#4 (2026-06-09) — 차량 접근 스코프 단일 출처.
     *
     * 영업 = 본인 담당 차량 / 관리 = 본인 팀(subordinate 영업) 차량 / admin·super·수출통관·재무 = 전체.
     * openEdit 의 인라인 가드와 동일 의미 — 변경(delete·save 편집)·문서 다운로드 등
     * "mutating·열람 엔드포인트"에서 매번 재인가하도록 공통 사용 (IDOR 차단).
     */
    public function canScopeVehicle(Vehicle $vehicle): bool
    {
        if ($this->isAdmin() || $this->isManager()) {
            return true;   // 업무관리자도 전 차량 (admin 등가 broad access)
        }

        if ($this->role === '영업') {
            // 담당자(Salesman) 연결이 없는 영업 계정은 아무 차도 못 본다 — 구: null === null 이라 담당자 없는 차가 열렸다(jin 2026-11-22).
            return $this->salesman !== null && $vehicle->salesman_id === $this->salesman->id;
        }

        if ($this->role === '관리') {
            return in_array($vehicle->salesman_id, $this->getSubordinateSalesmanIds(), true);
        }

        // 수출통관·재무 등은 전 차량 대상 업무 → 전체 허용.
        return true;
    }

    /**
     * 업무 알람 [확인]·열람 재인가 단일 출처 (IDOR 차단 — Review.md #26 패턴).
     * v1 = eta_clearance(target_role 수출통관). 볼 수 있는 사람 = admin·수출통관·관리(본인 팀).
     */
    /**
     * 💱 판매가·환율 수정 알림을 받는 사람 (jin 2026-11-18 «관리직 = 영업 외 전체»).
     * ⚠️ `canAccessClearance()` 와 다르다 — 재무도 받는다. 영업은 추후 읽기 전용으로 바뀔 예정이라 뺀다.
     */
    public function canSeePriceAlarms(): bool
    {
        return $this->isAdmin() || $this->isManager() || in_array($this->role, ['수출통관', '재무', '관리'], true);
    }

    /** 알람함·벨을 볼 수 있나 — 통관 알람 대상이거나 판매가 수정 알림 대상. */
    public function canSeeAlarms(): bool
    {
        return $this->canAccessClearance() || $this->canSeePriceAlarms();
    }

    public function canSeeAlarm(TaskAlarm $alarm): bool
    {
        if ($alarm->target_role === TaskAlarm::ROLE_PRICE_WATCH) {
            return $this->canSeePriceAlarms();
        }
        // 매입 도착 알람(purchase_arrival, target_role='관리') — admin 전체 / 관리 본인 팀.
        if ($alarm->target_role === '관리') {
            if ($this->isAdmin() || $this->isManager()) {
                return true;
            }
            if ($this->role === '관리') {
                return $alarm->vehicle ? $this->canScopeVehicle($alarm->vehicle) : false;
            }

            return false;
        }

        // 수출통관 알람 (eta_clearance·shipping_requested).
        if ($alarm->target_role !== '수출통관' || ! $this->canAccessClearance()) {
            return false;
        }
        if ($this->isAdmin() || $this->isManager() || $this->role === '수출통관') {
            return true;
        }

        // 관리 — 본인 팀(subordinate 영업) 차량 알람만.
        return $alarm->vehicle ? $this->canScopeVehicle($alarm->vehicle) : false;
    }

    public function initials(): string
    {
        return Str::of($this->name)
            ->explode(' ')
            ->map(fn (string $name) => Str::of($name)->substr(0, 1))
            ->implode('');
    }
}
