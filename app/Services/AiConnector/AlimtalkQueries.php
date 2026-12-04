<?php

namespace App\Services\AiConnector;

use App\Models\User;
use App\Services\BizmAlimtalkService;
use App\Support\AlimtalkRecipients;
use App\Support\AlimtalkSchedule;
use App\Support\AlimtalkTemplates;

/**
 * 🤖 AI 커넥터 — 알림톡 구성 안내 (jin 2026-12-04 «최고관리자가 알림톡 실적 기준이 뭐냐고 물을 때 답해 주는 내용이 없다»).
 *
 * 「이 알림톡은 언제 · 누구에게 · 무슨 기준의 숫자로 나가나」를 답한다. 자료는 전부 알림톡 안내 화면이 쓰는 것 그대로다:
 * 이름 · 본문 = `AlimtalkTemplates::TEMPLATES` / 발송 시점 = `WHEN` / 숫자 기준 = `BASIS` / 받는 사람 = `AlimtalkRecipients::selectedRoles()`(회사별 저장값)
 * / 주기 = `AlimtalkSchedule` / 켜짐 = `BizmAlimtalkService::canSend()`.
 * 권한 = 대표용 알림(자금 · 월결산)의 구성이 드러나므로 최고 · 시스템관리자(`canViewAdminDashboard`). 🚫 전화번호는 싣지 않는다(직접 적은 번호는 개수만).
 * 실제 발송 내역(누구에게 몇 시에 갔나)은 여기 없다 — 알림톡 로그 화면.
 */
class AlimtalkQueries
{
    private const INTERVAL_LABELS = ['daily' => '매일(평일)', 'weekly' => '주 1회', 'biweekly' => '2주 1회'];

    public function canSee(User $user): bool
    {
        return $user->canViewAdminDashboard();
    }

    public function guide(User $user, ?string $name = null): array
    {
        if (! $this->canSee($user)) {
            return ['error' => '알림톡 구성을 볼 권한이 없습니다(최고관리자 · 시스템관리자가 봅니다).'];
        }
        $name = trim((string) $name);
        $svc = BizmAlimtalkService::active();
        $rows = [];
        foreach (AlimtalkTemplates::TEMPLATES as $code => $t) {
            if (isset(AlimtalkTemplates::SUCCESSOR_OF[$code])) {
                continue;   // 링크 · 버튼 후속본은 같은 알림이다 — 구 코드 한 줄로 보여 준다
            }
            $label = (string) ($t['name'] ?? $code);
            if ($name !== '' && ! str_contains($label, $name) && ! str_contains((string) (AlimtalkTemplates::WHEN[$code] ?? ''), $name)) {
                continue;
            }
            $row = [
                'name' => $label,
                'when' => (string) (AlimtalkTemplates::WHEN[$code] ?? '-'),
                'enabled' => $svc->canSend(AlimtalkTemplates::activeCode($code)) || $svc->canSend($code),
                'recipients' => $this->recipients($code, $t),
                'message' => (string) ($t['body'] ?? ''),
                'fields' => array_values((array) ($t['vars'] ?? [])),
            ];
            if (AlimtalkSchedule::supportsInterval($code)) {
                $interval = AlimtalkSchedule::interval($code);
                $row['interval'] = self::INTERVAL_LABELS[$interval] ?? $interval;
                $row['next_send_date'] = AlimtalkSchedule::nextDue($code)?->toDateString();
            }
            if (isset(AlimtalkTemplates::BASIS[$code])) {
                $row['basis'] = AlimtalkTemplates::BASIS[$code];
            }
            $rows[] = $row;
        }

        return [
            'filter' => $name === '' ? null : $name,
            'count' => count($rows),
            'alimtalks' => $rows,
            'how_to_read' => [
                'when' => '언제 나가나(기본 일정). interval 이 있으면 그 주기가 우선입니다 — 예: when 이 「매일」이어도 interval 이 「주 1회」면 주 1회만 나갑니다.',
                'enabled' => '이 회사에서 지금 켜져 있나(꺼져 있으면 나가지 않습니다).',
                'recipients' => '지금 이 회사에 저장된 받는 사람(역할 · 개별 지정). 「차량 범위」가 붙은 알림은 각자 볼 수 있는 차만 받습니다.',
                'basis' => '알림에 찍히는 숫자가 무엇을 센 것인지. basis 가 없는 알림은 when 의 조건이 곧 기준입니다.',
                'message' => '#{이름} 자리는 발송 때 값으로 바뀝니다.',
            ],
            'caveats' => ['받는 사람 · 주기 · 켜고 끄기는 ERP 「알림톡 안내」 화면(시스템관리자)에서 바꿉니다. 실제 발송 내역은 「알림톡 로그」 화면에서 확인하세요.'],
        ];
    }

    private function recipients(string $code, array $template): string
    {
        if (AlimtalkRecipients::isTimeRouted($code)) {
            return '시각 규칙 — 평일 근무시간에는 지정 담당자, 그 밖 · 주말 · 공휴일에는 대표(규칙은 알림톡 안내 화면)';
        }
        if (! AlimtalkRecipients::isBroadcast($code)) {
            return '자동 — '.(string) ($template['recipient'] ?? '코드가 정한 대상').'(딜러 번호 · 결재 차례 등 그때그때 정해집니다)';
        }
        $labels = AlimtalkRecipients::groupsFor($code) + AlimtalkRecipients::BROADCAST_GROUPS;
        $parts = [];
        $phones = 0;
        foreach (AlimtalkRecipients::selectedRoles($code) as $token) {
            if (isset($labels[$token])) {
                $parts[] = $labels[$token];
            } elseif (($id = AlimtalkRecipients::userIdOf($token)) !== null) {
                $parts[] = (string) (User::find($id)?->name ?? '(없는 계정)');
            } else {
                $phones++;
            }
        }
        if ($phones > 0) {
            $parts[] = '직접 적은 번호 '.$phones.'개';
        }
        $who = $parts === [] ? '받는 사람 없음(아무에게도 안 나갑니다)' : implode(' · ', $parts);

        return $who.(AlimtalkRecipients::isScoped($code) ? ' — 차량 범위(각자 볼 수 있는 차만)' : '');
    }
}
