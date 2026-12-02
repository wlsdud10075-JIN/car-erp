<?php

use App\Models\BoardRequest;
use App\Models\Setting;
use App\Support\AlimtalkConfig;
use App\Support\AlimtalkRecipients;
use App\Services\KoreanHolidayService;
use App\Support\AlimtalkTemplates;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('components.layouts.app')] class extends Component {
    /** 브로드캐스트형 알림별 선택 역할: code => [group keys]. */
    public array $roles = [];

    /** 단계별 확대 일수 [code][group] => 일 (jin 2026-09-07). 「체크 = 받을지 / 숫자 = 언제부터」. */
    public array $escalate = [];

    /** 🔨 경매 차량 단계별 일수 [code][group] => 일 (jin 2026-11-05) — 받을 역할(체크)은 같고 날짜만 따로. 같은 [저장]. */
    public array $escalateAuction = [];

    /** 🗓️ 발송 주기(jin 2026-12-02) — code => 'daily'|'biweekly', code => 첫 발송일(Y-m-d). 역할과 같은 [저장]. */
    public array $sendInterval = [];

    public array $sendIntervalAnchor = [];

    /** 시각 규칙형 알림별 규칙 행: code => [['to'=>,'days'=>[],'from'=>,'till'=>,'types'=>[]], ...]. */
    public array $timeRules = [];

    /** 「번호 직접 추가」 입력칸 임시값: code => idx => 문자열. 저장 대상이 아니다. */
    public array $numberDraft = [];

    /** 공휴일 수기 목록 (회사 공통) — 'YYYY-MM-DD' 를 줄바꿈으로. */
    public string $holidays = '';

    /** 공휴일 API 활용기간 만료일 (YYYY-MM-DD). 24개월마다 갱신해야 한다. */
    public string $holidayExpiresAt = '';

    public function mount(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        foreach (array_keys(AlimtalkTemplates::TEMPLATES) as $code) {
            if (AlimtalkRecipients::isBroadcast($code)) {
                $this->roles[$code] = AlimtalkRecipients::selectedRoles($code);
                if (AlimtalkRecipients::supportsEscalation($code)) {
                    foreach (array_keys(AlimtalkRecipients::BROADCAST_GROUPS) as $g) {
                        $this->escalate[$code][$g] = (string) AlimtalkRecipients::escalationDays($code, $g);
                    }
                }
            }
            if (AlimtalkRecipients::isTimeRouted($code)) {
                $this->timeRules[$code] = AlimtalkRecipients::timeRules($code);
            }
            if (\App\Support\AlimtalkSchedule::supportsInterval($code)) {
                $this->sendInterval[$code] = \App\Support\AlimtalkSchedule::interval($code);
                $this->sendIntervalAnchor[$code] = \App\Support\AlimtalkSchedule::intervalAnchor($code)?->format('Y-m-d') ?? '';
            }
        }
        $this->holidays = implode("
", AlimtalkRecipients::holidays());
        $this->holidayExpiresAt = (string) (Setting::get(KoreanHolidayService::expiresAtKey(), '') ?: '');
        foreach (array_keys(AlimtalkRecipients::AUCTION_ESCALATION_DEFAULTS) as $code) {
            foreach (array_keys(AlimtalkRecipients::BROADCAST_GROUPS) as $g) {
                $this->escalateAuction[$code][$g] = (string) AlimtalkRecipients::auctionEscalationDays($code, $g);
            }
        }
    }

    public function isTimeRouted(string $code): bool
    {
        return AlimtalkRecipients::isTimeRouted($code);
    }

    /** 지금 이 순간 이 알림을 받을 사람 수 — 규칙이 의도대로 걸리는지 눈으로 확인하는 자리. */
    public function timeRuleCount(string $code): int
    {
        return count(AlimtalkRecipients::forTimeRules($code));
    }

    /** 이 행이 지금 걸려 있는가 — 「지금 적용」 표시용. 판정은 발송과 같은 함수를 쓴다. */
    public function appliesNow(array $rule): bool
    {
        return AlimtalkRecipients::ruleAppliesNow($rule);
    }

    /** 이 행이 '종일'인가 — 00:00~24:00. 별도 상태를 두지 않고 값에서 파생한다(둘이 어긋날 일이 없다). */
    public function isAllDay(array $rule): bool
    {
        return ($rule['from'] ?? '') === '00:00' && ($rule['till'] ?? '') === '24:00';
    }

    /**
     * 종료가 시작보다 이르거나 같으면 **자정을 넘긴 구간**이다(17:30~익일 09:00).
     * 화면에 「익일」을 찍지 않으면 "당일 09시인가?" 로 읽힌다(jin 지적).
     */
    public function crossesMidnight(array $rule): bool
    {
        return ! $this->isAllDay($rule) && ($rule['till'] ?? '') <= ($rule['from'] ?? '');
    }

    /** 규칙 한 줄을 사람 말로 — 시간 칸만 보고는 해석이 갈린다. */
    public function describeRule(array $rule): string
    {
        $names = __('alimtalk_catalog.weekdays');
        $days = array_map(fn ($d) => $names[(int) $d] ?? $d, (array) ($rule['days'] ?? []));
        $when = $this->isAllDay($rule)
            ? __('alimtalk_catalog.rule_allday')
            : ($rule['from'] ?? '').' ~ '.($this->crossesMidnight($rule) ? __('alimtalk_catalog.rule_nextday').' ' : '').($rule['till'] ?? '');

        // 토큰을 사람 말로 — `user:12` 가 그대로 보이면 요약이 요약 구실을 못 한다(2026-09-12).
        $to = array_map(function (string $t) {
            if (isset(AlimtalkRecipients::BROADCAST_GROUPS[$t])) {
                return AlimtalkRecipients::BROADCAST_GROUPS[$t];
            }
            $id = AlimtalkRecipients::userIdOf($t);
            if ($id === null) {
                return $t;   // 직접 적은 번호는 그대로
            }
            // ⚠️ 규칙 × 토큰마다 조회하면 N+1 이다 — 이미 불러온 역할 목록에서 찾는다(추가 쿼리 0).
            foreach (array_keys(AlimtalkRecipients::BROADCAST_GROUPS) as $g) {
                foreach ($this->groupMembers($g) as $m) {
                    if ($m['id'] === $id) {
                        return $m['name'];
                    }
                }
            }

            return $t;
        }, $this->ruleTokens($rule));

        return __('alimtalk_catalog.rule_summary', [
            'days' => implode('·', $days) ?: '—',
            'when' => $when,
            'to' => implode(', ', $to) ?: '—',
        ]);
    }

    // ── 수신자 피커 (jin 2026-09-12) ─────────────────────────────────────────────
    //   예전엔 `to` 칸에 역할 키와 전화번호를 **손으로** 적었다. 함정이 둘이었다:
    //     ① 퇴사해도 번호가 규칙에 남아 계속 발송된다.
    //     ② 계정에 번호가 없는 사람은 조용히 빠진다 — 화면에 아무 표시가 없었다.
    //   ⇒ 사람은 `user:{id}` 로 가리키고(계정이 없어지면 자동으로 빠짐), 번호 없는 사람은 ⚠️ 로 보여준다.
    //   저장 형식은 그대로 「콤마로 이은 토큰」이라 기존 규칙·기본값이 전부 그대로 산다.

    /**
     * 🏷️ **수신자 주소** — 피커 한 벌이 두 곳을 모두 다룬다 (2026-09-12).
     *   `rule:{code}:{idx}` = board 요청 시각 규칙의 한 줄
     *   `role:{code}`       = 그 밖의 알림톡 수신 역할 (일일요약·채권현황·매입미지급 …)
     *
     * 🔑 **화면을 두 벌로 만들지 않는 이유** — 같은 피커를 복사하면 한쪽만 고쳐져 갈린다(§8 #44).
     *    저장 위치만 다르고 「누가 받나」의 뜻은 같으므로 주소로 구분한다.
     */
    public function tokensAt(string $addr): array
    {
        [$kind, $code, $idx] = array_pad(explode(':', $addr), 3, null);

        if ($kind === 'rule') {
            return $this->ruleTokens($this->timeRules[$code][(int) $idx] ?? []);
        }

        return array_values(array_filter(array_map('trim', array_map('strval', $this->roles[$code] ?? []))));
    }

    /** 토큰을 도로 심는다 — 쓰기 지점을 하나로 묶어 형식이 갈리지 않게. */
    private function putTokensAt(string $addr, array $tokens): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $tokens = array_values(array_unique(array_filter($tokens)));
        [$kind, $code, $idx] = array_pad(explode(':', $addr), 3, null);

        if ($kind === 'rule') {
            if (isset($this->timeRules[$code][(int) $idx])) {
                $this->timeRules[$code][(int) $idx]['to'] = implode(',', $tokens);
            }

            return;
        }
        if (AlimtalkRecipients::isBroadcast((string) $code)) {
            $this->roles[$code] = $tokens;
        }
    }

    /** 수신자 문구를 토큰 배열로 — 화면과 저장이 같은 파서를 쓴다. */
    public function ruleTokens(array $rule): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) ($rule['to'] ?? '')))));
    }

    /**
     * 역할 그룹의 현재 상태 — 'all' / 'some' / 'none'.
     *
     * 🔑 'all'(역할째 켬) 과 'some'(개별 지정)은 **뜻이 다르다.** 개별로 고르면 명단이 얼어붙어
     *    나중에 그 역할에 사람이 늘어도 안 간다. 화면이 이 차이를 말하지 않으면 아무도 모른다.
     */
    public function groupStateAt(string $addr, string $group): string
    {
        if (in_array($group, $this->tokensAt($addr), true)) {
            return 'all';
        }

        return $this->selectedMembersAt($addr, $group) === [] ? 'none' : 'some';
    }

    /** 이 그룹에서 개별 지정된 사용자 id 들. */
    public function selectedMembersAt(string $addr, string $group): array
    {
        $ids = array_column($this->groupMembers($group), 'id');
        $picked = [];
        foreach ($this->tokensAt($addr) as $t) {
            $id = AlimtalkRecipients::userIdOf($t);
            if ($id !== null && in_array($id, $ids, true)) {
                $picked[] = $id;
            }
        }

        return $picked;
    }

    /** 역할별 사람 목록 — 한 렌더에 주소 × 그룹만큼 불리므로 요청 안에서 한 번만 조회한다. */
    private array $memberCache = [];

    public function groupMembers(string $group): array
    {
        return $this->memberCache[$group] ??= AlimtalkRecipients::groupMembers($group);
    }

    /** 신호 라벨 — board 뱃지 문구를 그대로 쓴다(같은 말로 부르게). */
    public function typeLabel(string $type): string
    {
        return __(BoardRequest::meta($type)['badge'] ?? '') ?: $type;
    }

    /** 「직접 적은 번호」 토큰들 — 역할·사람이 아닌 것. */
    public function numbersAt(string $addr): array
    {
        return array_values(array_filter(
            $this->tokensAt($addr),
            fn ($t) => ! isset(AlimtalkRecipients::BROADCAST_GROUPS[$t]) && AlimtalkRecipients::userIdOf($t) === null,
        ));
    }

    /** 역할째 켜기/끄기 — 켜면 그 그룹의 개별 지정은 의미가 없어지므로 같이 지운다. */
    public function toggleGroupAt(string $addr, string $group): void
    {
        $memberIds = array_column($this->groupMembers($group), 'id');
        $cur = $this->tokensAt($addr);
        $tokens = array_filter($cur, function ($t) use ($group, $memberIds) {
            $id = AlimtalkRecipients::userIdOf($t);

            return $t !== $group && ! ($id !== null && in_array($id, $memberIds, true));
        });
        if (! in_array($group, $cur, true)) {
            $tokens[] = $group;
        }
        $this->putTokensAt($addr, $tokens);
    }

    /** 개별 켜기/끄기 — 개별을 고르면 「역할 전체」는 해제한다(둘이 겹치면 뜻이 모호해진다). */
    public function toggleMemberAt(string $addr, string $group, int $userId): void
    {
        if (! in_array($userId, array_column($this->groupMembers($group), 'id'), true)) {
            return;   // 그 그룹에 없는 id 는 무시 — 클라이언트 주입 방어(§8 #26)
        }
        $token = 'user:'.$userId;
        $cur = $this->tokensAt($addr);
        $tokens = array_filter($cur, fn ($t) => $t !== $group && $t !== $token);
        if (! in_array($token, $cur, true)) {
            $tokens[] = $token;
        }
        $this->putTokensAt($addr, $tokens);
    }

    /** 직접 적은 번호 지우기 — ERP 계정이 없는 외부 수신자용 통로는 남겨둔다. */
    public function removeNumberAt(string $addr, string $number): void
    {
        $this->putTokensAt($addr, array_filter($this->tokensAt($addr), fn ($t) => $t !== $number));
    }

    public function addNumberAt(string $addr): void
    {
        $raw = trim((string) ($this->numberDraft[$addr] ?? ''));
        if ($raw === '' || ! AlimtalkRecipients::isValidTarget($raw) || AlimtalkRecipients::userIdOf($raw) !== null) {
            $this->dispatch('notify', message: __('alimtalk_catalog.rule_number_bad'), type: 'error');

            return;
        }
        $this->putTokensAt($addr, [...$this->tokensAt($addr), $raw]);
        $this->numberDraft[$addr] = '';
    }
    /** 이 규칙이 적용되는 신호 — 비어 있으면 **전 신호**(하위호환). */
    public function ruleTypes(array $rule): array
    {
        return array_values(array_filter(array_map('strval', (array) ($rule['types'] ?? []))));
    }

    public function toggleRuleType(string $code, int $idx, string $type): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $rule = $this->timeRules[$code][$idx] ?? null;
        if ($rule === null || ! in_array($type, BoardRequest::TYPES, true)) {
            return;
        }
        $cur = $this->ruleTypes($rule);
        $next = in_array($type, $cur, true)
            ? array_values(array_diff($cur, [$type]))
            : [...$cur, $type];
        // 전부 켜면 빈 배열로 눕힌다 — 「전 신호」와 같은 뜻이고, 신호가 늘어도 자동으로 따라온다.
        sort($next);
        $all = BoardRequest::TYPES;
        sort($all);
        $this->timeRules[$code][$idx]['types'] = $next === $all ? [] : $next;
    }

    public function boardTypes(): array
    {
        /*
         * 🚫 **대표 직행 신호는 이 목록에 넣지 않는다** (jin 2026-09-17).
         *
         * 이 칸은 「비우면 전 신호에 적용」이라는 하위호환 폴백을 갖고 있다(§8 #94). 대표계약금을
         * 여기 넣으면 기존 3행(전부 `types` 비어 있음)이 그 신호까지 덮어, 평일 낮엔 「담당자」 행이
         * 걸려 **대표에게 안 가는 정반대 결과**가 된다. 반대로 요일을 넓혀 맞추면 기존 3종이 평일에도
         * 대표에게 가기 시작한다.
         * ⇒ 대표 직행은 아래 전용 줄에서 켜고 끈다. 가드 = `BoardCeoDepositTest`.
         */
        return array_values(array_filter(
            BoardRequest::TYPES,
            fn (string $t) => ! AlimtalkRecipients::isCeoDirect($t),
        ));
    }

    /** 👔 대표 직행 신호들 — 위 표가 아니라 전용 줄에서 다룬다. */
    public function ceoDirectTypes(): array
    {
        return array_values(array_filter(
            BoardRequest::TYPES,
            fn (string $t) => AlimtalkRecipients::isCeoDirect($t),
        ));
    }

    /** 대표 직행 알림톡 on/off — 끄면 알림톡만 안 간다(요청·뱃지·할일은 남는다). */
    public function toggleCeoDirect(string $type): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $set = Setting::companyTemplateSet();
        $now = AlimtalkRecipients::ceoDirectEnabled($type);
        Setting::updateOrCreate(
            ['key' => "alimtalk_ceo_direct_{$type}_{$set}"],
            ['value' => $now ? '0' : '1', 'type' => 'string',
                'description' => '대표 직행 알림톡 발송 여부 ('.$type.')'],
        );
        $this->dispatch('notify', message: __('alimtalk_catalog.saved'), type: 'success');
    }

    /** 종일 ↔ 시간 지정 전환. 24:00 은 <input type="time"> 에 못 들어가므로 버튼으로만 만든다. */
    public function toggleAllDay(string $code, int $idx): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $rule = $this->timeRules[$code][$idx] ?? null;
        if ($rule === null) {
            return;
        }
        [$from, $till] = $this->isAllDay($rule) ? ['09:00', '18:00'] : ['00:00', '24:00'];
        $this->timeRules[$code][$idx]['from'] = $from;
        $this->timeRules[$code][$idx]['till'] = $till;
    }

    /** 자동 수집 상태 — 켜졌는지, 몇 건인지, 언제 받았는지. */
    public function holidayAuto(): array
    {
        $year = (int) now()->year;

        $synced = (string) (Setting::get(KoreanHolidayService::lastSyncedKey(), '') ?: '');

        return [
            'configured' => KoreanHolidayService::isConfigured(),
            'this_year' => KoreanHolidayService::cached($year),
            'next_year' => KoreanHolidayService::cached($year + 1),
            'synced_at' => $synced,
            // 마지막 수집이 오래됐으면 조용히 늙고 있다는 뜻 — 만료·장애의 첫 신호다.
            'stale' => $synced !== '' && \Illuminate\Support\Carbon::parse($synced)->lt(now()->subDays(3)),
            'expires_in' => KoreanHolidayService::daysUntilExpiry(),
            'year' => $year,
        ];
    }

    /**
     * 활용기간 만료일 저장 — API 가 알려주지 않으므로 사람이 적어 둔다(24개월).
     * 안 적어두면 만료 후 **수집만 조용히 실패**하고 저장분이 늙는다(발송은 계속돼 아무도 모른다).
     */
    public function saveHolidayExpiry(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $v = trim($this->holidayExpiresAt);
        Setting::updateOrCreate(
            ['key' => KoreanHolidayService::expiresAtKey()],
            ['value' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '', 'type' => 'string',
                'description' => '공휴일 API 활용기간 만료일'],
        );
        $this->holidayExpiresAt = (string) (Setting::get(KoreanHolidayService::expiresAtKey(), '') ?: '');
        $this->dispatch('notify', message: __('alimtalk_catalog.saved'), type: 'success');
    }

    /** 지금 받아오기 — 연말·임시공휴일 지정 직후에 하루를 안 기다리게. */
    public function syncHolidays(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        if (! KoreanHolidayService::isConfigured()) {
            $this->dispatch('notify', message: __('alimtalk_catalog.holidays_auto_unset'), type: 'warning');

            return;
        }
        $svc = app(KoreanHolidayService::class);
        $n = ($svc->syncYear((int) now()->year) ?? 0) + ($svc->syncYear((int) now()->year + 1) ?? 0);
        $this->dispatch('notify',
            message: $n > 0 ? __('alimtalk_catalog.holidays_synced', ['n' => $n]) : __('alimtalk_catalog.holidays_sync_failed'),
            type: $n > 0 ? 'success' : 'warning');
    }

    /** 화면이 보여줄 고정 공휴일(코드 내장) — 수기로 또 적지 않게. */
    public function fixedHolidays(): array
    {
        return AlimtalkRecipients::FIXED_HOLIDAYS;
    }

    public function addTimeRule(string $code): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $this->timeRules[$code][] = ['to' => 'admin', 'days' => [1, 2, 3, 4, 5], 'from' => '09:00', 'till' => '18:00'];
    }

    public function removeTimeRule(string $code, int $idx): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        unset($this->timeRules[$code][$idx]);
        $this->timeRules[$code] = array_values($this->timeRules[$code]);
    }

    /**
     * 규칙 저장. ⚠️ **행을 전부 지운 채 저장하면 기본값으로 되돌린다** —
     * 빈 규칙은 "아무도 안 받음"이 되는데, 조용히 0명에게 가는 게 최악이기 때문이다.
     */
    public function saveTimeRules(string $code): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        if (! AlimtalkRecipients::isTimeRouted($code)) {
            return;
        }

        $clean = [];
        $bad = [];
        foreach ($this->timeRules[$code] ?? [] as $rule) {
            // 잘못 적은 수신자는 저장하지 않는다 — 남기면 "수신자는 있는데 아무에게도 안 가는" 상태가 된다.
            $tokens = array_filter(array_map('trim', explode(',', (string) ($rule['to'] ?? ''))));
            $good = array_values(array_filter($tokens, fn ($t) => AlimtalkRecipients::isValidTarget($t)));
            $bad = array_merge($bad, array_diff($tokens, $good));
            $to = implode(',', $good);
            $days = array_values(array_unique(array_filter(
                array_map('intval', (array) ($rule['days'] ?? [])),
                fn (int $d) => $d >= 1 && $d <= 7,
            )));
            if ($to === '' || $days === []) {
                continue;   // 수신자나 요일이 비면 영원히 안 걸리는 행 — 저장하지 않는다
            }
            sort($days);
            // 🚨 2026-09-12 — **여기 안 실으면 화면에선 켜지는데 저장하면 조용히 사라진다.**
            //    `active` 가 정확히 그 상태로 방치돼 있다(ruleMatches 는 읽는데 여기서 안 쓴다).
            //    types = 이 규칙이 적용되는 board 신호. **비면 전 신호**(하위호환 — 기존 저장값엔 이 키가 없다).
            $types = array_values(array_filter(
                array_map('strval', (array) ($rule['types'] ?? [])),
                fn ($t) => in_array($t, BoardRequest::TYPES, true),
            ));
            sort($types);
            $allTypes = BoardRequest::TYPES;
            sort($allTypes);

            $row = [
                'to' => $to,
                'days' => $days,
                'from' => $this->hhmm($rule['from'] ?? '00:00'),
                'till' => $this->hhmm($rule['till'] ?? '24:00'),
            ];
            // 🔑 「전 신호」면 키를 **아예 안 남긴다** — 2026-09-12 이전 저장값과 글자 단위로 같아지고,
            //    나중에 신호가 늘어도 그 규칙이 자동으로 따라온다. (빈 배열을 남겨도 뜻은 같지만
            //    저장물이 달라져 「무엇이 바뀌었나」를 볼 때 잡음이 된다.)
            if ($types !== [] && $types !== $allTypes) {
                $row['types'] = $types;
            }
            $clean[] = $row;
        }

        $set = Setting::companyTemplateSet();
        Setting::updateOrCreate(
            ['key' => "alimtalk_timerules_{$code}_{$set}"],
            ['value' => $clean === [] ? '' : json_encode($clean, JSON_UNESCAPED_UNICODE), 'type' => 'string',
                'description' => '알림톡 시각 규칙 '.$code.' ('.$set.')'],
        );

        // 저장한 결과를 그대로 되읽는다 — 빈 저장이면 기본값이 화면에 다시 뜬다(무엇이 적용됐는지 일치).
        $this->timeRules[$code] = AlimtalkRecipients::timeRules($code);
        $this->dispatch('notify',
            message: $bad === []
                ? __('alimtalk_catalog.saved')
                : __('alimtalk_catalog.rule_bad_target', ['list' => implode(', ', array_unique($bad))]),
            type: $bad === [] ? 'success' : 'warning');
    }

    public function saveHolidays(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $set = Setting::companyTemplateSet();
        Setting::updateOrCreate(
            ['key' => "alimtalk_holidays_{$set}"],
            ['value' => $this->holidays, 'type' => 'string', 'description' => '알림톡 공휴일 목록 ('.$set.')'],
        );
        // 형식이 틀린 줄은 조용히 버려진다 — 무엇이 실제로 인식됐는지 되읽어 보여준다.
        $this->holidays = implode("
", AlimtalkRecipients::holidays());
        $this->dispatch('notify', message: __('alimtalk_catalog.saved'), type: 'success');
    }

    /** 'H:M' 을 'HH:MM' 으로 정규화(문자열 비교가 아니라 분으로 환산되므로 값만 맞으면 된다). */
    private function hhmm(mixed $raw): string
    {
        [$h, $m] = array_pad(array_map('intval', explode(':', (string) $raw)), 2, 0);

        return sprintf('%02d:%02d', max(0, min(24, $h)), max(0, min(59, $m)));
    }

    #[Computed]
    public function config(): AlimtalkConfig
    {
        return AlimtalkConfig::active();
    }

    #[Computed]
    public function rows(): array
    {
        return AlimtalkTemplates::catalog();
    }

    public function groups(): array
    {
        return AlimtalkRecipients::BROADCAST_GROUPS;
    }

    public function isBroadcast(string $code): bool
    {
        return AlimtalkRecipients::isBroadcast($code);
    }

    public function targetedLabel(string $code): ?string
    {
        return AlimtalkRecipients::TARGETED_LABELS[$code] ?? null;
    }

    public function autoExtra(string $code): ?string
    {
        return AlimtalkRecipients::AUTO_EXTRA[$code] ?? null;
    }

    /** 이 알림 현재 실제 수신 인원 수(선택 역할 기준). */
    public function recipientCount(string $code): int
    {
        return count(AlimtalkRecipients::forBroadcast($code));
    }

    /** 역할 선택 저장 (회사별). super 전용 — 돈 알림 라우팅이라 감사로그. */
    public function saveRoles(string $code): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        if (! AlimtalkRecipients::isBroadcast($code)) {
            return;
        }
        $valid = array_keys(AlimtalkRecipients::groupsFor($code));   // 지급 결재 결과는 「결재선 전원/재무/관리」만(GROUP_OPTIONS)

        // 🔀 2026-09-12 — 역할 키뿐 아니라 **개별 지정(`user:{id}`)과 직접 적은 번호**도 저장한다.
        //    ⚠️ 못 쓰는 토큰은 **버린다** — 남기면 「수신자는 있는데 아무에게도 안 가는」 상태가 되고
        //       그러면 「0명 → 대표 폴백」도 안 걸린다(시각 규칙에서 이미 겪은 그 모양).
        //    ⚠️ 피커에 안 뜨는 계정(레거시 role='전체' 등)도 버린다 — 화면과 저장이 갈리면 안 된다.
        $selected = [];
        $bad = [];
        foreach ($this->roles[$code] ?? [] as $raw) {
            $t = trim((string) $raw);
            $uid = AlimtalkRecipients::userIdOf($t);
            // 선택지가 재정의된 알림(지급 결재 결과)은 **그 표의 키만** — 다른 역할 키가 번호로 둔갑해 저장되면 안 된다.
            //   🔀 2026-11-05 — 그 표의 역할(재무·관리)에 속한 사람의 개별 지정(`user:{id}`)은 받는다(인원 목록 선택).
            $ok = AlimtalkRecipients::hasCustomGroups($code)
                ? (in_array($t, $valid, true)
                    || ($uid !== null && collect($valid)->contains(fn ($g) => in_array($uid, array_column($this->groupMembers($g), 'id'), true))))
                : (in_array($t, $valid, true)
                    || ($uid !== null && AlimtalkRecipients::userIsPickable($uid))
                    || ($uid === null && ! in_array($t, $valid, true) && AlimtalkRecipients::isValidTarget($t)));
            $ok ? $selected[] = $t : $bad[] = $t;
        }
        $selected = array_values(array_unique($selected));
        $set = Setting::companyTemplateSet();
        // 링크 후속본(v2)은 구 코드와 수신자 설정을 공유한다(AlimtalkRecipients::selectedRoles 와 같은 키).
        $storeCode = AlimtalkTemplates::baseCode($code);
        Setting::updateOrCreate(
            ['key' => "alimtalk_roles_{$storeCode}_{$set}"],
            ['value' => implode(',', $selected), 'type' => 'string', 'description' => '알림톡 수신 역할 '.$code.' ('.$set.')'],
        );
        // 🗓️ 발송 주기도 같은 [저장]으로 (jin 2026-12-02). 2주 주기는 첫 발송일이 있어야 한다 — 없으면 저장하지 않고 알린다.
        if (\App\Support\AlimtalkSchedule::supportsInterval($code)) {
            $iv = in_array($this->sendInterval[$code] ?? 'daily', \App\Support\AlimtalkSchedule::INTERVALS, true) ? $this->sendInterval[$code] : 'daily';
            $anchor = trim((string) ($this->sendIntervalAnchor[$code] ?? ''));
            $this->resetErrorBag('sendIntervalAnchor.'.$code);   // 앞 저장의 오류가 남아 있으면 지운다
            // 첫 발송일은 평일만 — 예약이 평일에만 돌아 주말을 고르면 그 요일에는 나가지 않는다(2026-12-02 빈틈).
            if ($iv !== 'daily' && ! \App\Support\AlimtalkSchedule::validAnchor($anchor)) {
                $this->addError('sendIntervalAnchor.'.$code, __('alimtalk_catalog.interval_anchor_required'));

                return;
            }
            // 주기나 첫 발송일이 바뀌면 「마지막으로 보낸 날」을 비운다 — 옛 주기의 기록으로 새 주기를 판정하지 않게.
            $changed = $iv !== \App\Support\AlimtalkSchedule::interval($code)
                || ($iv !== 'daily' ? $anchor : '') !== (\App\Support\AlimtalkSchedule::intervalAnchor($code)?->format('Y-m-d') ?? '');
            $rows = ['alimtalk_interval_' => $iv, 'alimtalk_interval_anchor_' => $iv !== 'daily' ? $anchor : ''] + ($changed ? ['alimtalk_interval_last_' => ''] : []);
            foreach ($rows as $k => $val) {
                Setting::updateOrCreate(['key' => $k.$storeCode.'_'.$set], ['value' => $val, 'type' => 'string', 'description' => '알림톡 발송 주기 '.$storeCode.' ('.$set.')']);
            }
            // 후속본(v2)과 구 코드는 같은 설정을 본다 — 화면의 두 칸을 같이 맞춘다.
            foreach (array_keys($this->sendInterval) as $c) {
                if (AlimtalkTemplates::baseCode($c) === $storeCode) {
                    $this->sendInterval[$c] = $iv;
                    $this->sendIntervalAnchor[$c] = $iv !== 'daily' ? $anchor : '';
                }
            }
        }
        // 단계별 확대 일수도 같은 [저장]으로 함께 — 체크와 숫자를 따로 저장하게 하면 한쪽만 눌러 어긋난다.
        if (AlimtalkRecipients::supportsEscalation($code)) {
            foreach ($valid as $g) {
                $raw = trim((string) ($this->escalate[$code][$g] ?? ''));
                Setting::updateOrCreate(
                    ['key' => "alimtalk_escalate_{$code}_{$g}_{$set}"],
                    ['value' => $raw === '' ? '' : (string) max(0, (int) $raw), 'type' => 'string',
                        'description' => '알림톡 단계별 확대 일수 '.$code.'/'.$g.' ('.$set.')'],
                );
                $this->escalate[$code][$g] = (string) AlimtalkRecipients::escalationDays($code, $g);
            }
        }
        // 🔨 경매 차량 단계별 일수 — 같은 [저장]으로(한쪽만 눌러 어긋나지 않게).
        if (AlimtalkRecipients::supportsAuctionEscalation($code)) {
            foreach ($valid as $g) {
                $raw = trim((string) ($this->escalateAuction[$code][$g] ?? ''));
                Setting::updateOrCreate(
                    ['key' => "alimtalk_escalate_auction_{$code}_{$g}_{$set}"],
                    ['value' => $raw === '' ? '' : (string) max(0, (int) $raw), 'type' => 'string',
                        'description' => '알림톡 단계별 확대 일수(경매 차량) '.$code.'/'.$g.' ('.$set.')'],
                );
                $this->escalateAuction[$code][$g] = (string) AlimtalkRecipients::auctionEscalationDays($code, $g);
            }
        }
        $this->roles[$code] = $selected;   // 정규화된 선택 반영 (recipientCount 는 메서드라 자동 재계산)
        $this->dispatch('notify', message: __('alimtalk_catalog.saved'), type: 'success');
    }
}; ?>

<div class="p-3 md:p-6">
    <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold text-gray-800">{{ __('alimtalk_catalog.title') }}</h2>
            <p class="mt-1 text-xs text-gray-500">{{ __('alimtalk_catalog.subtitle') }}</p>
        </div>
        <div class="flex items-center gap-2">
            <span class="text-xs text-gray-500">{{ __('alimtalk_catalog.company') }}: <span class="font-semibold text-gray-700">{{ $this->config->set }}</span></span>
            @if($this->config->enabled)
                <span class="badge badge-green">{{ __('alimtalk_catalog.master_on') }}</span>
            @else
                <span class="badge badge-gray">{{ __('alimtalk_catalog.master_off') }}</span>
            @endif
        </div>
    </div>

    <div class="flex flex-col gap-3">
        @foreach($this->rows as $r)
            @php
                $code = $r['code'];
                $broadcast = $this->isBroadcast($code);
                $canSend = $this->config->canSend($code);
                $autoExtra = $this->autoExtra($code);
                $targeted = $this->targetedLabel($code);
            @endphp
            <div class="card" x-data="{ open: false }">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <div class="flex items-center gap-2">
                            <span class="font-semibold text-gray-800">{{ $r['name'] }}</span>
                            @if($canSend)
                                <span class="badge badge-green">{{ __('alimtalk_catalog.sending') }}</span>
                            @else
                                <span class="badge badge-gray">{{ __('alimtalk_catalog.off') }}</span>
                            @endif
                        </div>
                        <div class="mt-0.5 font-mono text-[10px] text-gray-400">{{ $code }}</div>
                        <div class="mt-1 text-xs text-gray-500">🕑 {{ $r['when'] }}</div>
                    </div>
                    <button type="button" class="shrink-0 text-xs text-primary-text underline" @click="open = !open"
                        x-text="open ? '{{ __('alimtalk_catalog.hide') }}' : '{{ __('alimtalk_catalog.show') }}'"></button>
                </div>

                {{-- 수신자 --}}
                <div class="mt-3 border-t border-gray-100 pt-3">
                    @if($broadcast && ($sharedBase = \App\Support\AlimtalkTemplates::SUCCESSOR_OF[$code] ?? null))
                        {{-- 🔁 링크 후속본 — 수신자는 구 코드 행과 **하나**다. 여기에 체크박스를 두면 아무것도 안 읽는
                             칸이 생긴다(§8 #60). 승인·tmplId 입력 순간 구 코드 수신자에게 이 후속본이 나간다. --}}
                        <p class="text-[11px] leading-relaxed text-gray-600">
                            🔁 {{ __('alimtalk_catalog.shared_recipients', ['base' => \App\Support\AlimtalkTemplates::TEMPLATES[$sharedBase]['name'] ?? $sharedBase, 'n' => $this->recipientCount($code)]) }}
                        </p>
                    @elseif($broadcast)
                        <div class="mb-2 text-xs font-medium text-gray-500">
                            {{ __('alimtalk_catalog.recipient_roles') }}
                            <span class="ml-1 text-gray-400">({{ __('alimtalk_catalog.now_count', ['n' => $this->recipientCount($code)]) }})</span>
                        </div>
                        {{-- 🎯 스코프형은 「몇 명이 받는다」만으로는 거짓말이 된다 — 같은 내용을 받는 게 아니라
                             각자 자기가 볼 수 있는 차만 받기 때문(jin 2026-08-24). 그 차이를 화면에 적는다. --}}
                        @if(\App\Support\AlimtalkRecipients::isScoped($code))
                        <p class="mb-2 text-[11px] leading-relaxed text-primary-text">{{ __('alimtalk_catalog.scoped_note') }}</p>
                        @endif
                        @if(\App\Support\AlimtalkRecipients::supportsEscalation($code))
                        <p class="mb-2 text-[11px] leading-relaxed text-gray-500">{{ __('alimtalk_catalog.escalate_note') }}</p>
                        @endif
                        @if(\App\Support\AlimtalkRecipients::hasCustomGroups($code))
                        <p class="mb-2 text-[11px] leading-relaxed text-gray-500">{{ __('alimtalk_catalog.payout_roles_note') }}</p>
                        @endif
                        @if(\App\Support\AlimtalkRecipients::supportsAuctionEscalation($code))
                        <p class="mb-2 text-[11px] leading-relaxed text-gray-500">🔨 {{ __('alimtalk_catalog.auction_dereg_note') }}</p>
                        @endif
                        {{-- 👤 받을 사람 — board 요청 시각 규칙과 **같은 조각**을 쓴다(jin 2026-09-12).
                             역할째 켜면 전원(새 사람 자동), 펼쳐서 개별로 고르면 고정 명단이다.
                             🔀 2026-11-05 (jin «역할별 인원 리스트·선택이 안 되는 게 있다») — 체크박스만 쓰던 두 종류도 이 조각으로:
                               · 지급 결재 결과(승인완료·반려) = 선택지 「결재선 전원 / 재무 / 관리」($groups) — 결재선 전원은 사람 목록 없이 체크 하나.
                               · 말소 재촉(단계별 확대) = 역할 줄마다 날짜칸($daysCode). 사람을 개별로 골라도 그 사람 역할의 날짜(scopedForTiered).
                                 번호 직접 추가는 숨긴다 — 번호로는 담당 차를 못 가려 차량 스코프형에선 못 받는다. --}}
                        <div data-payout-roles="{{ \App\Support\AlimtalkRecipients::hasCustomGroups($code) ? $code : '' }}">
                        @include('livewire.admin.alimtalk-catalog._recipient-picker', [
                            'c' => $this, 'addr' => 'role:'.$code, 'salesOrphanNote' => true,
                            'groups' => \App\Support\AlimtalkRecipients::groupsFor($code),
                            'daysCode' => \App\Support\AlimtalkRecipients::supportsEscalation($code) ? $code : null,
                            'noNumbers' => \App\Support\AlimtalkRecipients::hasCustomGroups($code) || \App\Support\AlimtalkRecipients::supportsEscalation($code),
                        ])
                        </div>
                        @if(\App\Support\AlimtalkSchedule::supportsInterval($code))
                        {{-- 🗓️ 발송 주기 (jin 2026-12-02) — 회사별. 2주에 한 번이면 첫 발송일부터 14일마다 그 요일에 나간다. --}}
                        <div class="mt-3 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-xs" data-send-interval="{{ $code }}">
                            <div class="mb-1 font-medium text-gray-600">{{ __('alimtalk_catalog.interval_title') }}</div>
                            <div class="flex flex-wrap items-center gap-2">
                                <select wire:model.live="sendInterval.{{ $code }}" class="input-filter">
                                    <option value="daily">{{ __('alimtalk_catalog.interval_daily') }}</option>
                                    <option value="weekly">{{ __('alimtalk_catalog.interval_weekly') }}</option>
                                    <option value="biweekly">{{ __('alimtalk_catalog.interval_biweekly') }}</option>
                                </select>
                                @if(($sendInterval[$code] ?? 'daily') !== 'daily')
                                <label class="text-gray-500">{{ __('alimtalk_catalog.interval_anchor') }}</label>
                                <input type="date" wire:model="sendIntervalAnchor.{{ $code }}" class="input-filter" />
                                @endif
                            </div>
                            @error('sendIntervalAnchor.'.$code)<p class="mt-1 text-red-500">{{ $message }}</p>@enderror
                            @php $nextDue = \App\Support\AlimtalkSchedule::nextDue($code); @endphp
                            <p class="mt-1 text-[11px] text-gray-500">
                                {{ $nextDue ? __('alimtalk_catalog.interval_next', ['date' => $nextDue->format('Y-m-d'), 'dow' => ['일', '월', '화', '수', '목', '금', '토'][$nextDue->dayOfWeek], 'days' => \App\Support\AlimtalkSchedule::INTERVAL_DAYS[\App\Support\AlimtalkSchedule::interval($code)] ?? 14]) : __('alimtalk_catalog.interval_note') }}
                            </p>
                        </div>
                        @endif
                        <div class="mt-2 flex">
                            <button type="button" wire:click="saveRoles('{{ $code }}')" class="btn-primary ml-auto px-3 py-1 text-xs">
                                {{ __('alimtalk_catalog.save') }}
                            </button>
                        </div>
                        @if($autoExtra)
                            <div class="mt-2 text-xs text-gray-500">＋ {{ __('alimtalk_catalog.auto_prefix') }} <span class="font-medium text-gray-600">{{ $autoExtra }}</span> {{ __('alimtalk_catalog.auto_suffix') }}</div>
                        @endif
                    @elseif($this->isTimeRouted($code))
                        {{-- 🕑 시각 규칙 — "17:30 이후엔 대표"를 예외 분기가 아니라 규칙 한 줄로 표현한다.
                             종료 < 시작이면 자정을 넘긴 구간(17:30–09:00)이고, 공휴일은 일요일로 취급한다. --}}
                        <div class="mb-2 flex flex-wrap items-center gap-2 text-xs font-medium text-gray-500">
                            {{ __('alimtalk_catalog.time_rules') }}
                            <span class="text-gray-400">({{ __('alimtalk_catalog.now_receiving', ['n' => $this->timeRuleCount($code)]) }})</span>
                        </div>

                        {{-- 👔 **대표 직행 신호** (jin 2026-09-17) — 아래 시각 규칙 표를 타지 않는다.
                             컨트롤이 화면에 없으면 「체크했는데 왜 안 와?」 / 「표를 바꿨는데 왜 그대로지?」가
                             된다(§8 #60·#62). 그래서 **여기서 켜고 끄고, 지금 누가 받는지 숫자로 보여준다.** --}}
                        @foreach($this->ceoDirectTypes() as $ct)
                            @php $ceoN = count(\App\Support\AlimtalkRecipients::admins()); @endphp
                            <div wire:key="ceo-{{ $code }}-{{ $ct }}" class="mb-2 rounded-lg border border-amber-200 bg-amber-50 p-2">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="rounded-full bg-amber-200 px-2 py-0.5 text-[11px] font-bold text-amber-900">
                                        {{ $this->typeLabel($ct) }}
                                    </span>
                                    <span class="text-[11px] font-medium text-amber-900">{{ __('alimtalk_catalog.ceo_direct_desc') }}</span>
                                    <label class="ml-auto flex cursor-pointer items-center gap-1 text-[11px] font-medium text-gray-700">
                                        <input type="checkbox" wire:click="toggleCeoDirect('{{ $ct }}')"
                                               @checked(\App\Support\AlimtalkRecipients::ceoDirectEnabled($ct))
                                               class="h-3.5 w-3.5 rounded border-gray-300" />
                                        {{ __('alimtalk_catalog.ceo_direct_on') }}
                                    </label>
                                </div>
                                <div class="mt-1 text-[11px] {{ $ceoN === 0 ? 'font-bold text-red-600' : 'text-gray-500' }}">
                                    @php $ceoOverride = \App\Support\AlimtalkRecipients::adminOverrideSet(); @endphp
                                    {{ $ceoN === 0
                                        ? __('alimtalk_catalog.ceo_direct_none')
                                        : __($ceoOverride ? 'alimtalk_catalog.ceo_direct_count_override' : 'alimtalk_catalog.ceo_direct_count', ['n' => $ceoN]) }}
                                </div>
                            </div>
                        @endforeach
                        <div class="flex flex-col gap-2">
                            @foreach($this->timeRules[$code] ?? [] as $i => $rule)
                                @php
                                    $allDay = $this->isAllDay($rule);
                                    $overnight = $this->crossesMidnight($rule);
                                @endphp
                                <div wire:key="tr-{{ $code }}-{{ $i }}" class="rounded-lg bg-gray-50 p-2">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="flex items-center gap-1.5">
                                            @foreach(__('alimtalk_catalog.weekdays') as $d => $dl)
                                                <label class="flex items-center gap-0.5 text-[11px] text-gray-600">
                                                    <input type="checkbox" value="{{ $d }}" wire:model.live="timeRules.{{ $code }}.{{ $i }}.days"
                                                           class="h-3.5 w-3.5 rounded border-gray-300" />{{ $dl }}
                                                </label>
                                            @endforeach
                                        </span>

                                        {{-- 종일이면 시간칸을 아예 안 보여준다. 24:00 은 <input type="time"> 에
                                             넣을 수 없어(최대 23:59) 빈칸으로 보이던 게 혼란의 원인이었다(jin 지적). --}}
                                        @if($allDay)
                                            <span class="rounded-full bg-violet-100 px-2 py-0.5 text-[11px] font-bold text-primary-text">
                                                {{ __('alimtalk_catalog.rule_allday') }}
                                            </span>
                                        @else
                                            <input type="time" wire:model.live="timeRules.{{ $code }}.{{ $i }}.from" class="input-base w-28 text-xs" />
                                            <span class="text-xs text-gray-400">~</span>
                                            @if($overnight)
                                                <span class="rounded bg-amber-100 px-1.5 py-0.5 text-[11px] font-bold text-amber-800">
                                                    {{ __('alimtalk_catalog.rule_nextday') }}
                                                </span>
                                            @endif
                                            <input type="time" wire:model.live="timeRules.{{ $code }}.{{ $i }}.till" class="input-base w-28 text-xs" />
                                        @endif

                                        <button type="button" wire:click="toggleAllDay('{{ $code }}', {{ $i }})"
                                                class="rounded border border-gray-300 px-2 py-1 text-[11px] text-gray-600 hover:bg-white">
                                            {{ $allDay ? __('alimtalk_catalog.rule_set_hours') : __('alimtalk_catalog.rule_allday') }}
                                        </button>
                                        <button type="button" wire:click="removeTimeRule('{{ $code }}', {{ $i }})"
                                                class="ml-auto rounded px-2 py-1 text-[11px] text-red-600 hover:bg-red-50">
                                            {{ __('alimtalk_catalog.rule_remove') }}
                                        </button>
                                    </div>
                                    {{-- 🔀 적용 신호 (jin 2026-09-12) — board 요청 3종이 템플릿 하나를 공유하므로
                                         「계약금은 대표, 매입잔금은 관리」를 여기서 가른다. 하나도 안 고르면 전 신호. --}}
                                    @php $rTypes = $this->ruleTypes($rule); @endphp
                                    <div class="mt-2 flex flex-wrap items-center gap-1.5">
                                        <span class="text-[11px] font-medium text-gray-500" title="{{ __('alimtalk_catalog.rule_types_hint') }}">{{ __('alimtalk_catalog.rule_types') }}</span>
                                        @foreach($this->boardTypes() as $bt)
                                            @php $on = in_array($bt, $rTypes, true) || $rTypes === []; @endphp
                                            <button type="button" wire:click="toggleRuleType('{{ $code }}', {{ $i }}, '{{ $bt }}')"
                                                    class="rounded-full px-2 py-0.5 text-[11px] font-medium {{ $on ? 'bg-primary-light text-primary-text' : 'bg-gray-200 text-gray-500 line-through' }}">
                                                {{ $this->typeLabel($bt) }}
                                            </button>
                                        @endforeach
                                        @if($rTypes === [])
                                            <span class="text-[11px] text-gray-400">{{ __('alimtalk_catalog.rule_types_all') }}</span>
                                        @endif
                                    </div>

                                    {{-- 👤 받을 사람 — 조각 하나를 시각 규칙과 역할 선택이 같이 쓴다(2026-09-12). --}}
                                    @include('livewire.admin.alimtalk-catalog._recipient-picker', [
                                        'c' => $this, 'addr' => 'rule:'.$code.':'.$i, 'salesOrphanNote' => false,
                                    ])

                                    {{-- 사람 말 요약 — 시간칸만 보고는 "당일인지 익일인지"가 안 갈린다. --}}
                                    <div class="mt-1 flex items-center gap-1.5 text-[11px] text-gray-500">
                                        @php $n = \App\Support\AlimtalkRecipients::countTargets((string) ($rule['to'] ?? '')); @endphp
                                        <span>↳ {{ $this->describeRule($rule) }}</span>
                                        {{-- 실제 인원수 — 오타나 전화번호 미등록이면 즉시 0명으로 보인다. --}}
                                        <span class="{{ $n === 0 ? 'font-bold text-red-600' : 'text-gray-400' }}">
                                            ({{ __('alimtalk_catalog.rule_people', ['n' => $n]) }})
                                        </span>
                                        @if($this->appliesNow($rule))
                                            <span class="rounded-full bg-green-100 px-1.5 py-0.5 font-bold text-green-700">{{ __('alimtalk_catalog.rule_active_now') }}</span>
                                        @endif
                                    </div>
                                    {{-- 🚨 0명 경고 (jin 2026-09-12) — 개별 지정한 사람이 퇴사하면 여기가 0 이 된다.
                                         그래도 발송이 끊기지는 않지만(최고관리자 폴백), **의도한 사람이 못 받는다**.
                                         숫자만으로는 눈에 안 띄어 한 줄로 적는다. --}}
                                    @if($n === 0)
                                        <div class="mt-1 rounded bg-red-50 px-2 py-1 text-[11px] font-medium text-red-700">
                                            {{ __('alimtalk_catalog.rule_nobody') }}
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                        <div class="mt-2 flex flex-wrap items-center gap-2">
                            <button type="button" wire:click="addTimeRule('{{ $code }}')" class="rounded border border-gray-300 px-3 py-1 text-xs text-gray-700 hover:bg-gray-50">
                                {{ __('alimtalk_catalog.rule_add') }}
                            </button>
                            <button type="button" wire:click="saveTimeRules('{{ $code }}')" class="btn-primary ml-auto px-3 py-1 text-xs">
                                {{ __('alimtalk_catalog.save') }}
                            </button>
                        </div>
                        <p class="mt-2 text-[11px] leading-relaxed text-gray-400">{{ __('alimtalk_catalog.rule_help') }}</p>

                        <div class="mt-3 border-t border-gray-100 pt-3">
                            <div class="mb-1 text-xs font-medium text-gray-500">{{ __('alimtalk_catalog.holidays') }}</div>
                            {{-- 공휴일은 달력에 늘 있는 정보다 — 사람이 옮겨 적게 하면 결국 안 적게 되고,
                                 그러면 그날 담당자에게 알림이 가버린다(jin 지적). 그래서 자동 수집이 주 출처다. --}}
                            @php $auto = $this->holidayAuto(); @endphp
                            <div class="mb-2 rounded-lg border p-2 text-[11px] {{ $auto['configured'] ? 'border-green-200 bg-green-50 text-green-800' : 'border-amber-200 bg-amber-50 text-amber-800' }}">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-bold">{{ __('alimtalk_catalog.holidays_auto') }}</span>
                                    @if($auto['configured'])
                                        <span>{{ __('alimtalk_catalog.holidays_auto_on', [
                                            'y' => $auto['year'], 'a' => count($auto['this_year']),
                                            'y2' => $auto['year'] + 1, 'b' => count($auto['next_year']),
                                        ]) }}</span>
                                        @if($auto['synced_at'])
                                            <span class="opacity-70">· {{ $auto['synced_at'] }}</span>
                                        @endif
                                        <button type="button" wire:click="syncHolidays" wire:loading.attr="disabled"
                                                class="ml-auto rounded border border-green-300 bg-white px-2 py-0.5 font-medium hover:bg-green-100">
                                            {{ __('alimtalk_catalog.holidays_sync_now') }}
                                        </button>
                                    @else
                                        <span>{{ __('alimtalk_catalog.holidays_auto_off') }}</span>
                                    @endif
                                </div>
                                @if($auto['configured'] && $auto['this_year'])
                                    <div class="mt-1 opacity-80">
                                        {{ collect($auto['this_year'])->map(fn ($name, $d) => substr($d, 5).' '.$name)->implode(' · ') }}
                                    </div>
                                @endif

                                @if($auto['configured'])
                                    {{-- ⏳ 활용기간(24개월). API 가 안 알려주므로 사람이 적어 둔다 —
                                         안 적어두면 만료 후 **수집만 조용히 실패**하고 저장분이 늙는다. --}}
                                    @php
                                        $d = $auto['expires_in'];
                                        $tone = $d === null ? 'text-gray-500'
                                            : ($d < 0 ? 'text-red-700 font-bold' : ($d <= 60 ? 'text-amber-700 font-bold' : 'text-gray-600'));
                                    @endphp
                                    <div class="mt-2 flex flex-wrap items-center gap-2 border-t border-green-200 pt-2">
                                        <span class="font-medium text-gray-600">{{ __('alimtalk_catalog.holidays_expiry') }}</span>
                                        <input type="date" wire:model="holidayExpiresAt" class="input-base w-40 text-xs" />
                                        <button type="button" wire:click="saveHolidayExpiry"
                                                class="rounded border border-gray-300 bg-white px-2 py-0.5 font-medium text-gray-700 hover:bg-gray-50">
                                            {{ __('alimtalk_catalog.save') }}
                                        </button>
                                        <span class="{{ $tone }}">
                                            @if($d === null)
                                                {{ __('alimtalk_catalog.holidays_expiry_unset') }}
                                            @elseif($d < 0)
                                                {{ __('alimtalk_catalog.holidays_expired', ['n' => abs($d)]) }}
                                            @else
                                                {{ __('alimtalk_catalog.holidays_expires_in', ['n' => $d]) }}
                                            @endif
                                        </span>
                                    </div>
                                    @if($auto['stale'])
                                        <div class="mt-1 font-bold text-red-700">{{ __('alimtalk_catalog.holidays_stale') }}</div>
                                    @endif
                                @endif
                            </div>
                            <div class="mb-2 rounded-lg bg-gray-50 p-2 text-[11px] text-gray-500">
                                <span class="font-medium text-gray-600">{{ __('alimtalk_catalog.holidays_fixed') }}</span>
                                <span class="ml-1">{{ implode(' · ', $this->fixedHolidays()) }}</span>
                                <div class="mt-1">{{ __('alimtalk_catalog.holidays_fixed_hint') }}</div>
                            </div>
                            <textarea wire:model="holidays" rows="3" class="input-base w-full font-mono text-xs" placeholder="2026-02-16&#10;2026-09-24"></textarea>
                            <div class="mt-1 flex items-center gap-2">
                                <p class="text-[11px] text-gray-400">{{ __('alimtalk_catalog.holidays_help') }}</p>
                                <button type="button" wire:click="saveHolidays" class="btn-primary ml-auto px-3 py-1 text-xs">
                                    {{ __('alimtalk_catalog.save') }}
                                </button>
                            </div>
                        </div>
                    @else
                        <div class="text-xs text-gray-500">{{ __('alimtalk_catalog.recipient') }}: <span class="font-medium text-gray-700">{{ $targeted ?? $r['recipient'] }}</span></div>
                        <div class="mt-1 text-[11px] text-gray-400">{{ __('alimtalk_catalog.auto_fixed') }}</div>
                    @endif
                </div>

                {{-- 본문 --}}
                <div x-show="open" x-collapse class="mt-3 whitespace-pre-line rounded-lg bg-gray-50 p-3 text-xs leading-relaxed text-gray-700">{{ $r['body'] }}</div>
            </div>
        @endforeach
    </div>

    <p class="mt-3 text-xs text-gray-400">{{ __('alimtalk_catalog.footnote') }}</p>
</div>
