<?php

use App\Models\AiConnectorCall;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AiConnector\CallLog;
use App\Support\AiConnector;
use App\Support\ListFilters;
use App\Support\ListSearch;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * 🤖 AI 조회 로그 (jin 2026-12-04 «시스템관리자만 볼 수 있게 … 누가 · 언제 · 어떤 걸 요청했고 답변이 잘 되었는지») — 시스템관리자 전용.
 *
 * ⚠️ ERP 는 AI 가 쓴 답 글을 볼 수 없다. 여기 「결과」는 ERP 가 돌려준 것의 판정이다(`CallLog::judge`). 「질문」은 AI 가 도구를 부를 때 같이 넘긴 한 줄.
 * 조회된 데이터(금액 · 이름)는 저장하지 않는다 — 상태 · 건수 · 짧은 요약만.
 */
new #[Layout('components.layouts.app')] class extends Component {
    use WithPagination;
    use ListSearch;    // 🔎 검색공용
    use ListFilters;   // 🏷️ 필터칩공용

    #[Url] public int $perPage = 30;

    public const STATUS_BADGES = ['ok' => 'badge badge-green', 'empty' => 'badge badge-gray', 'denied' => 'badge badge-amber', 'error' => 'badge badge-red', 'gap' => 'badge badge-purple'];

    public function mount(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        if (! in_array($this->perPage, [10, 30, 50, 100], true)) {
            $this->perPage = 30;
        }
    }

    public function updatedPerPage(): void
    {
        if (! in_array($this->perPage, [10, 30, 50, 100], true)) {
            $this->perPage = 30;
        }
        $this->resetPage();
    }

    protected function searchColumns(): array
    {
        return ['question', 'arguments', 'result_summary', 'client', 'user.name'];
    }

    protected function filterChips(): array
    {
        return [
            'status' => ['type' => 'single', 'column' => 'status', 'options' => collect(CallLog::STATUS_LABELS)
                ->map(fn ($label, $k) => ['label' => $label, 'class' => self::STATUS_BADGES[$k]])->all()],
            'tool' => ['type' => 'single', 'column' => 'tool', 'options' => collect(CallLog::TOOL_LABELS)
                ->map(fn ($label) => ['label' => $label, 'class' => 'badge badge-blue'])->all()],
            // 기본은 도구 호출만 보인다 — 켜면 연결 · 도구 목록 요청(initialize · tools/list)도 같이.
            'handshake' => ['type' => 'bool', 'label' => '연결 · 목록 요청도 보기', 'class' => 'badge badge-gray', 'apply' => fn ($q) => $q],
        ];
    }

    #[Computed]
    public function logs()
    {
        $q = AiConnectorCall::query()->with('user:id,name,permission,role')
            ->when(! $this->chipOn('handshake'), fn ($q) => $q->where('method', 'tools/call'));
        $this->applySearch($q);
        $this->applyChipFilters($q);

        return $q->orderByDesc('created_at')->orderByDesc('id')->paginate($this->perPage);
    }

    /** 답 못 한 질문(처리 전) — 도구 추가 후보. */
    #[Computed]
    public function openItems(): array
    {
        $items = CallLog::unanswered();
        $names = User::whereIn('id', array_unique(array_column($items, 'user_id')))->pluck('name', 'id');

        return array_map(fn ($o) => $o + ['user' => (string) ($names[$o['user_id']] ?? '#'.$o['user_id'])], $items);
    }

    /** 가이드만 연달아 찾은 묶음에 든 줄 id — 목록에서 「가이드 반복」 표시용. */
    #[Computed]
    public function thrashIds(): array
    {
        return array_merge([], ...array_column(CallLog::thrashClusters(), 'ids'));
    }

    #[Computed]
    public function summary(): array
    {
        $calls = fn () => AiConnectorCall::query()->where('method', 'tools/call');
        $week = now()->subDays(6)->startOfDay();

        return [
            'today' => $calls()->whereDate('created_at', now()->toDateString())->count(),
            'week' => $calls()->where('created_at', '>=', $week)->count(),
            'users_week' => $calls()->where('created_at', '>=', $week)->distinct()->count('user_id'),
            'top_tools' => $calls()->where('created_at', '>=', $week)->selectRaw('tool, count(*) c')->groupBy('tool')->orderByDesc('c')->limit(4)->pluck('c', 'tool')->all(),
        ];
    }

    /** 연결 현황 — 살아 있는 연결(끊지 않은 토큰)이 있는 사람 × AI 앱. */
    #[Computed]
    public function connections(): array
    {
        $rows = DB::table('oauth_access_tokens as t')->leftJoin('oauth_clients as c', 'c.id', '=', 't.client_id')->whereNotNull('t.user_id')
            ->selectRaw('t.user_id, c.name as client, min(t.created_at) as first_at, max(t.created_at) as last_at, sum(case when t.revoked = 0 then 1 else 0 end) as live')
            ->groupBy('t.user_id', 'c.name')->get()->filter(fn ($r) => (int) $r->live > 0);
        $users = User::whereIn('id', $rows->pluck('user_id')->unique())->get(['id', 'name', 'permission', 'role'])->keyBy('id');
        $use = AiConnectorCall::query()->where('method', 'tools/call')->selectRaw('user_id, max(created_at) as last_use, count(*) as c')->groupBy('user_id')->get()->keyBy('user_id');

        return $rows->map(fn ($r) => [
            'user_id' => (int) $r->user_id, 'user' => $users[$r->user_id] ?? null, 'client' => (string) ($r->client ?? ''),
            'first_at' => (string) $r->first_at, 'last_at' => (string) $r->last_at,
            'last_use' => isset($use[$r->user_id]) ? (string) $use[$r->user_id]->last_use : null, 'calls' => (int) ($use[$r->user_id]->c ?? 0),
            'allowed' => isset($users[$r->user_id]) && AiConnector::allows($users[$r->user_id]),
        ])->sortByDesc('last_at')->values()->all();
    }

    /** [처리함] — 답 못 한 질문에서 뺀다(관제센터 경고도 같이 빠진다). */
    public function closeOpenItem(string $ids): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        CallLog::markHandled(explode(',', $ids), (int) auth()->id());
        unset($this->openItems, $this->thrashIds);
        $this->dispatch('notify', message: '처리함으로 넘겼습니다.', type: 'success');
    }

    /** [연결 끊기] — 그 사람의 AI 앱 연결(토큰)을 전부 끊는다. 지정은 그대로라, 그 사람이 AI 앱에서 다시 연결(로그인 · 허용)하면 다시 쓸 수 있다. */
    public function disconnectUser(int $userId): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $count = AiConnector::revokeTokensOf([$userId]);
        AuditLog::create([
            'user_id' => auth()->id(), 'auditable_type' => User::class, 'auditable_id' => $userId,
            'action' => 'ai_connector_revoked', 'column_name' => 'ai_connector_tokens',
            'old_value' => (string) $count, 'new_value' => '0', 'ip_address' => request()?->ip(),
        ]);
        unset($this->connections);
        $this->dispatch('notify', message: '연결 '.$count.'개를 끊었습니다.', type: 'success');
    }
}; ?>

<div class="flex h-full flex-col gap-4 p-3 md:p-6">

    <div class="flex items-center justify-between">
        <div>
            <h1 class="text-xl font-bold text-gray-800">AI 조회 로그</h1>
            <p class="mt-0.5 text-xs text-gray-500">직원이 쓰는 AI(ChatGPT 등)가 ERP 를 조회한 기록입니다. AI 가 쓴 답 글은 ERP 에 오지 않습니다 — 「결과」는 ERP 가 돌려준 자료의 판정이고, 조회된 금액 · 이름은 저장하지 않습니다.</p>
        </div>
        <select wire:model.live="perPage" class="input-base w-auto">
            @foreach([10, 30, 50, 100] as $n)
            <option value="{{ $n }}">{{ __('common.per_page', ['count' => $n]) }}</option>
            @endforeach
        </select>
    </div>

    @if(! AiConnector::enabled())
    <div class="card-tight text-sm text-amber-700" data-ai-log-off>이 회사는 개인 AI 커넥터가 꺼져 있습니다(기능설정 「개인 AI 커넥터」). 아래는 켜져 있던 동안의 기록입니다.</div>
    @endif

    {{-- 요약 --}}
    <div class="grid grid-cols-2 gap-3 md:grid-cols-4" data-ai-log-summary>
        <div class="card-tight"><div class="text-xs text-gray-500">오늘 조회</div><div class="text-xl font-bold text-gray-800">{{ number_format($this->summary['today']) }}<span class="text-xs font-normal text-gray-400"> 건</span></div></div>
        <div class="card-tight"><div class="text-xs text-gray-500">최근 7일 조회</div><div class="text-xl font-bold text-gray-800">{{ number_format($this->summary['week']) }}<span class="text-xs font-normal text-gray-400"> 건 · {{ $this->summary['users_week'] }}명</span></div></div>
        <div class="card-tight"><div class="text-xs text-gray-500">답 못 한 질문(처리 전)</div><div class="text-xl font-bold {{ count($this->openItems) > 0 ? 'text-red-600' : 'text-gray-800' }}">{{ count($this->openItems) }}<span class="text-xs font-normal text-gray-400"> 건</span></div></div>
        <div class="card-tight"><div class="text-xs text-gray-500">7일 많이 쓴 도구</div><div class="text-xs text-gray-700 leading-5">
            @forelse($this->summary['top_tools'] as $tool => $c){{ CallLog::TOOL_LABELS[$tool] ?? $tool }} {{ $c }}@if(! $loop->last) · @endif @empty<span class="text-gray-300">-</span>@endforelse
        </div></div>
    </div>

    {{-- 답 못 한 질문 = 도구 추가 후보 --}}
    <div class="card-tight space-y-2" data-ai-log-open>
        <div class="text-sm font-semibold text-gray-800">답 못 한 질문 <span class="text-xs font-normal text-gray-500">— 맞는 도구가 없었던 질문입니다(도구 추가 후보). 확인했으면 [처리함] — 관제센터 경고에서도 빠집니다. 최근 {{ CallLog::OPEN_DAYS }}일.</span></div>
        @forelse($this->openItems as $o)
        <div class="flex flex-wrap items-start gap-2 border-t border-gray-100 pt-2" wire:key="open-{{ $o['ids'][0] }}">
            <div class="min-w-0 flex-1 text-sm">
                <span class="{{ $o['type'] === 'gap' ? 'badge badge-purple' : 'badge badge-amber' }}">{{ $o['type'] === 'gap' ? '답 못 함 신고' : '가이드 반복' }}</span>
                <span class="text-gray-700">{{ $o['user'] }}</span> <span class="text-xs text-gray-400">{{ \Illuminate\Support\Str::limit($o['at'], 16, '') }}</span>
                @if($o['question'])<div class="mt-0.5 text-gray-800">「{{ $o['question'] }}」</div>@endif
                <div class="mt-0.5 text-xs text-gray-500">{{ $o['detail'] }}</div>
            </div>
            <button type="button" wire:click="closeOpenItem('{{ implode(',', $o['ids']) }}')" class="btn-search whitespace-nowrap">처리함</button>
        </div>
        @empty
        <div class="text-xs text-gray-400">처리할 것이 없습니다.</div>
        @endforelse
    </div>

    {{-- 연결 현황 --}}
    <div class="card-tight space-y-2" data-ai-log-connections>
        <div class="text-sm font-semibold text-gray-800">연결 현황 <span class="text-xs font-normal text-gray-500">— AI 앱에서 「허용」을 눌러 연결해 둔 사람. [연결 끊기]를 누르면 그 사람의 AI 앱은 다시 로그인 · 허용해야 씁니다(아예 못 쓰게 하려면 기능설정 「공개 범위」에서 지정을 뺍니다).</span></div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr class="border-b border-gray-200 text-left text-xs text-gray-500">
                    <th class="pb-2 pr-4 font-medium">누가</th><th class="pb-2 pr-4 font-medium">AI 앱</th><th class="pb-2 pr-4 font-medium">처음 연결</th>
                    <th class="pb-2 pr-4 font-medium">마지막 토큰 발급</th><th class="pb-2 pr-4 font-medium">마지막 조회</th><th class="pb-2 pr-4 font-medium">조회 수</th><th class="pb-2 font-medium"></th>
                </tr></thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($this->connections as $c)
                    <tr wire:key="conn-{{ $c['user_id'] }}-{{ md5($c['client']) }}">
                        <td class="py-2 pr-4 whitespace-nowrap text-gray-700">{{ $c['user']?->name ?? '#'.$c['user_id'] }}
                            @if($c['user'])<span class="text-xs text-gray-400">· {{ __('nav.permission.'.$c['user']->permission) }}@if($c['user']->permission === 'user') / {{ $c['user']->role }}@endif</span>@endif
                            @if(! $c['allowed'])<span class="badge badge-gray">지금은 지정 밖</span>@endif
                        </td>
                        <td class="py-2 pr-4 whitespace-nowrap text-gray-700">{{ $c['client'] ?: '-' }}</td>
                        <td class="py-2 pr-4 whitespace-nowrap text-xs text-gray-600">{{ \Illuminate\Support\Str::limit($c['first_at'], 16, '') }}</td>
                        <td class="py-2 pr-4 whitespace-nowrap text-xs text-gray-600">{{ \Illuminate\Support\Str::limit($c['last_at'], 16, '') }}</td>
                        <td class="py-2 pr-4 whitespace-nowrap text-xs text-gray-600">{{ $c['last_use'] ? \Illuminate\Support\Str::limit($c['last_use'], 16, '') : '-' }}</td>
                        <td class="py-2 pr-4 whitespace-nowrap text-gray-700">{{ number_format($c['calls']) }}</td>
                        <td class="py-2 text-right"><button type="button" wire:click="disconnectUser({{ $c['user_id'] }})" wire:confirm="이 사람의 AI 앱 연결을 끊을까요? 다시 쓰려면 AI 앱에서 새로 연결해야 합니다." class="text-xs text-red-600 hover:underline whitespace-nowrap">연결 끊기</button></td>
                    </tr>
                    @empty
                    <tr><td colspan="7" class="py-4 text-center text-xs text-gray-400">연결된 사람이 없습니다.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- 조회 기록 --}}
    <div class="card-tight flex flex-wrap items-center gap-3">
        <x-erp.search-bar placeholder="질문 · 인자 · 요약 · 사람 · AI 앱" width="w-full sm:w-72" clear="clearSearch" :value="$search" />
        <x-erp.filter-chips :axes="$this->chipAxes()" />
    </div>

    <div data-ai-log-table><div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b border-gray-200 text-left text-xs text-gray-500">
                    <th class="pb-2 pr-4 font-medium">일시</th><th class="pb-2 pr-4 font-medium">누가</th><th class="pb-2 pr-4 font-medium">AI 앱</th>
                    <th class="pb-2 pr-4 font-medium">질문</th><th class="pb-2 pr-4 font-medium">도구 · 인자</th><th class="pb-2 pr-4 font-medium">결과</th>
                    <th class="pb-2 pr-4 font-medium">걸린 시간</th><th class="pb-2 font-medium">IP</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($this->logs as $log)
                @php $args = array_filter((array) json_decode((string) $log->arguments, true), fn ($v) => is_scalar($v) && $v !== ''); @endphp
                <tr class="hover:bg-gray-50 align-top" wire:key="log-{{ $log->id }}">
                    <td class="py-2 pr-4 text-xs text-gray-600 whitespace-nowrap">{{ $log->created_at?->format('Y-m-d H:i:s') }}</td>
                    <td class="py-2 pr-4 whitespace-nowrap text-gray-700">{{ $log->user?->name ?? '#'.$log->user_id }}
                        @if($log->user)<div class="text-[11px] text-gray-400">{{ __('nav.permission.'.$log->user->permission) }}@if($log->user->permission === 'user') / {{ $log->user->role }}@endif</div>@endif
                    </td>
                    <td class="py-2 pr-4 whitespace-nowrap text-xs text-gray-600">{{ $log->client ?: '-' }}</td>
                    <td class="py-2 pr-4 text-gray-800 max-w-sm">@if($log->question){{ $log->question }}@else<span class="text-gray-300" title="AI 가 질문을 넘기지 않았습니다(옛 기록이거나 AI 가 생략)">-</span>@endif</td>
                    <td class="py-2 pr-4 max-w-xs">
                        @if($log->tool)
                            <span class="font-medium text-gray-700">{{ CallLog::TOOL_LABELS[$log->tool] ?? $log->tool }}</span>
                            @if($args)<div class="text-xs text-gray-500 break-all">{{ collect($args)->map(fn ($v, $k) => $k.': '.$v)->implode(' · ') }}</div>@endif
                        @else
                            <span class="text-xs text-gray-400">{{ $log->method }}</span>
                        @endif
                    </td>
                    <td class="py-2 pr-4 max-w-xs">
                        @if($log->status)
                            <span class="{{ $this::STATUS_BADGES[$log->status] ?? 'badge badge-gray' }}">{{ CallLog::STATUS_LABELS[$log->status] ?? $log->status }}</span>
                        @elseif($log->tool)
                            <span class="badge badge-gray" title="결과 판정을 넣기 전의 기록입니다">판정 전 기록</span>
                        @endif
                        @if(in_array($log->id, $this->thrashIds, true))<span class="badge badge-amber" title="같은 사람이 짧은 시간에 가이드 찾기만 연달아 불렀습니다 — 답을 못 찾아 헤맨 모양">가이드 반복</span>@endif
                        @if($log->handled_at)<span class="text-[11px] text-gray-400">처리함</span>@endif
                        @if($log->result_summary)<div class="text-xs text-gray-500 break-words">{{ $log->result_summary }}</div>@endif
                    </td>
                    <td class="py-2 pr-4 text-xs text-gray-600 whitespace-nowrap">{{ $log->duration_ms !== null ? number_format($log->duration_ms).'ms' : '-' }}</td>
                    <td class="py-2 text-xs text-gray-400 whitespace-nowrap">{{ $log->ip_address ?: '-' }}</td>
                </tr>
                @empty
                <tr><td colspan="8" class="py-12 text-center text-sm text-gray-400">기록이 없습니다.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div></div>

    <div>{{ $this->logs->links() }}</div>

</div>
