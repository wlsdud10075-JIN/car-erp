<?php

use App\Models\AlimtalkLog;
use App\Support\SearchTerm;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new #[Layout('components.layouts.app')] class extends Component {
    use WithPagination;

    public string $search = '';
    public string $statusFilter = '';
    public string $reportFilter = '';
    public bool $onlyAttention = false;
    #[Url] public int $perPage = 30;

    public function mount(): void
    {
        abort_unless(auth()->user()?->canAccessAdmin(), 403);
    }

    public function updatedPerPage(): void
    {
        if (! in_array($this->perPage, [10, 30, 50, 100], true)) {
            $this->perPage = 30;
        }
        $this->resetPage();
    }

    /** 검색 실행 — 버튼·Enter 로만 (jin 2026-09-08). 🚨 `search()` 로 짓지 말 것: 프로퍼티와 겹쳐 버튼이 죽는다(SKILLS §8 #32). */
    public function searchNow(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedReportFilter(): void
    {
        $this->resetPage();
    }

    public function updatedOnlyAttention(): void
    {
        $this->resetPage();
    }

    /** 미도달/실패 1건 확인 처리 — 확인 전까지 사이드바 배지에 남는다. */
    public function acknowledge(int $id): void
    {
        abort_unless(auth()->user()?->canAccessAdmin(), 403);

        $log = AlimtalkLog::whereKey($id)->needsAttention()->first();
        if ($log) {
            $log->forceFill(['acknowledged_at' => now(), 'acknowledged_by' => auth()->id()])->save();
        }
        unset($this->logs);
    }

    /** 머리줄 「확인 필요 (N)」 — 누르면 아래 목록이 확인을 눌러야 하는 행만으로 걸러진다(jin 11-12 «전체확인보다 확인할 내용만 찾아서 보여주기»). 「주의 필요만」 체크와 같은 필터. */
    public function toggleAttention(): void
    {
        $this->onlyAttention = ! $this->onlyAttention;
        $this->resetPage();
    }

    /** 주의 필요(미도달·실패) 전체 확인 처리 — 「확인 필요」 필터를 켠 상태에서만 보인다(실수로 다 지우지 않게). */
    public function acknowledgeAll(): void
    {
        abort_unless(auth()->user()?->canAccessAdmin(), 403);

        AlimtalkLog::query()->needsAttention()->update([
            'acknowledged_at' => now(),
            'acknowledged_by' => auth()->id(),
        ]);
        unset($this->logs);
    }

    #[Computed]
    public function attentionCount(): int
    {
        return AlimtalkLog::query()->needsAttention()->count();
    }

    #[Computed]
    public function logs()
    {
        return AlimtalkLog::query()
            ->with(['vehicle:id,vehicle_number', 'user:id,name'])
            ->when(SearchTerm::of($this->search), function ($q) {
                $term = SearchTerm::like($this->search);
                // 📞 2026-11-13 (jin) — 로그의 번호는 숫자만 저장된다. 「010-960-2299」처럼 하이픈을 넣어 쳐도 찾게 숫자만으로도 한 번 더 본다.
                $digits = preg_replace('/\D/', '', $this->search);
                $q->where(function ($q2) use ($term, $digits) {
                    $q2->where('phone', 'like', $term)
                        ->when(strlen($digits) >= 4, fn ($q3) => $q3->orWhere('phone', 'like', '%'.$digits.'%'))
                        ->orWhere('template_code', 'like', $term)
                        ->orWhereHas('vehicle', fn ($v) => $v->where('vehicle_number', 'like', $term));
                });
            })
            ->when($this->statusFilter, fn ($q) => $q->where('status', $this->statusFilter))
            ->when($this->reportFilter === 'delivered', fn ($q) => $q->where('report_status', 'delivered'))
            ->when($this->reportFilter === 'undelivered', fn ($q) => $q->where('report_status', 'undelivered'))
            ->when($this->reportFilter === 'pending', fn ($q) => $q->where('status', 'sent')->whereNull('report_status'))
            ->when($this->onlyAttention, fn ($q) => $q->needsAttention())
            ->orderByDesc('created_at')
            // 동점 tie-break (jin 2026-09-11) — 정렬키가 같은 행의 순서는 DB 가 안 정해 준다.
            //   페이지네이션에서 같은 행이 두 페이지에 나오거나 통째로 빠질 수 있다(SKILLS §8 #92).
            ->orderByDesc('id')
            ->paginate($this->perPage);
    }
}; ?>

<div wire:poll.30s>
    @php($showBody = (bool) auth()->user()?->isSuperAdmin())
<div class="flex h-full flex-col gap-4 p-3 md:p-6">

    <div class="flex items-center justify-between">
        <div>
            <h1 class="text-xl font-bold text-gray-800">{{ __('log.at_title') }}</h1>
            <p class="mt-0.5 text-xs text-gray-500">{{ __('log.at_subtitle', ['count' => $this->logs->total()]) }}</p>
        </div>
        <div class="flex items-center gap-2">
            @if($this->attentionCount > 0 || $onlyAttention)
            <button type="button" wire:click="toggleAttention" data-attention-toggle
                    class="whitespace-nowrap rounded-md px-3 py-1.5 text-xs font-medium {{ $onlyAttention ? 'bg-red-600 text-white hover:bg-red-700' : 'bg-red-50 text-red-700 hover:bg-red-100' }}">
                {{ __('log.at_attention_open') }} ({{ $this->attentionCount }})
            </button>
            @endif
            @if($onlyAttention && $this->attentionCount > 0)
            <button type="button" wire:click="acknowledgeAll" data-attention-ack-all
                    wire:confirm="{{ __('log.at_ack_all') }}?"
                    class="whitespace-nowrap rounded-md border border-red-200 px-3 py-1.5 text-xs text-red-700 hover:bg-red-50">
                {{ __('log.at_ack_all') }}
            </button>
            @endif
            <select wire:model.live="perPage" class="input-base w-auto">
                <option value="10">{{ __('common.per_page', ['count' => 10]) }}</option>
                <option value="30">{{ __('common.per_page', ['count' => 30]) }}</option>
                <option value="50">{{ __('common.per_page', ['count' => 50]) }}</option>
                <option value="100">{{ __('common.per_page', ['count' => 100]) }}</option>
            </select>
        </div>
    </div>

    <div class="card-tight flex flex-wrap items-center gap-3">
        {{-- 🔎 검색은 **버튼(또는 Enter)으로만** 돈다 (jin 2026-09-08).
                 타이핑마다 서버 왕복이면 `LIKE '%…%'` 가 글자 수만큼 돈다 — 이 ERP 의
                 다른 검색칸(차량·재고·바이어·정산 등)이 전부 이 형태다. --}}
        <input wire:model="search" wire:keydown.enter="searchNow" type="text" placeholder="{{ __('log.at_search') }}"
               class="input-base w-full sm:w-72" />
        <button wire:click="searchNow" class="btn-search">{{ __('common.search') }}</button>
        <select wire:model.live="statusFilter" class="input-base w-full sm:w-auto">
            <option value="">{{ __('log.at_all_status') }}</option>
            <option value="sent">{{ __('log.at_status.sent') }}</option>
            <option value="failed">{{ __('log.at_status.failed') }}</option>
            <option value="skipped">{{ __('log.at_status.skipped') }}</option>
        </select>
        <select wire:model.live="reportFilter" class="input-base w-full sm:w-auto">
            <option value="">{{ __('log.at_all_report') }}</option>
            <option value="delivered">{{ __('log.at_report.delivered') }}</option>
            <option value="undelivered">{{ __('log.at_report.undelivered') }}</option>
            <option value="pending">{{ __('log.at_report.pending') }}</option>
        </select>
        <label class="flex items-center gap-1.5 text-sm text-gray-600">
            <input type="checkbox" wire:model.live="onlyAttention" class="rounded border-gray-300" />
            {{ __('log.at_only_attention') }}
        </label>
    </div>

    {{-- 테이블 (데스크탑) --}}
    <div class="hidden sm:block overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b border-gray-200 text-left text-xs text-gray-500">
                    <th class="pb-2 pr-4 font-medium">{{ __('log.at_col.time') }}</th>
                    <th class="pb-2 pr-4 font-medium">{{ __('log.at_col.template') }}</th>
                    <th class="pb-2 pr-4 font-medium">{{ __('log.at_col.phone') }}</th>
                    <th class="pb-2 pr-4 font-medium">{{ __('log.at_col.status') }}</th>
                    <th class="pb-2 pr-4 font-medium">{{ __('log.at_col.report') }}</th>
                    <th class="pb-2 pr-4 font-medium">{{ __('log.at_col.vehicle') }}</th>
                    <th class="pb-2 pr-4 font-medium">{{ __('log.at_col.detail') }}</th>
                    <th class="pb-2 pr-4 font-medium"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($this->logs as $log)
                <tr class="hover:bg-gray-50">
                    <td class="py-2 pr-4 text-gray-600 text-xs whitespace-nowrap">{{ $log->created_at?->format('Y-m-d H:i') }}</td>
                    <td class="py-2 pr-4 text-gray-700 text-xs whitespace-nowrap">{{ $log->template_code }}</td>
                    <td class="py-2 pr-4 text-gray-700 whitespace-nowrap">{{ $log->phone }}</td>
                    <td class="py-2 pr-4">
                        <span class="badge {{ ['sent' => 'badge-blue', 'failed' => 'badge-red', 'skipped' => 'badge-gray'][$log->status] ?? 'badge-gray' }}">
                            {{ __('log.at_status.'.$log->status) }}
                        </span>
                    </td>
                    <td class="py-2 pr-4">
                        @if($log->report_status === 'delivered')
                            <span class="badge badge-green">{{ __('log.at_report.delivered') }}</span>
                        @elseif($log->report_status === 'undelivered')
                            <span class="badge badge-red">{{ __('log.at_report.undelivered') }}</span>
                        @elseif($log->status === 'sent')
                            <span class="badge badge-amber">{{ __('log.at_report.pending') }}</span>
                        @else
                            <span class="text-gray-300">-</span>
                        @endif
                    </td>
                    <td class="py-2 pr-4 text-gray-700 whitespace-nowrap">{{ $log->vehicle?->vehicle_number ?? '-' }}</td>
                    <td class="py-2 pr-4 text-xs max-w-sm whitespace-normal break-words {{ $log->reasonLabel() ? 'text-red-600' : 'text-gray-500' }}" title="{{ $log->error ?? ($showBody ? $log->message : '') }}" data-at-reason>
                        {{-- 본문은 시스템관리자에게만 (2026-12-03) — 대표용 자금보고 · 월결산 본문이 그대로 남아 있다. 사유 · 재발송 · 대체문자 표시는 누구에게나. --}}
                        {{ $log->reasonLabel() ?? $log->retryNote() ?? $log->smsFallbackLabel() ?? ($showBody ? \Illuminate\Support\Str::limit($log->message, 40) : '') }}
                    </td>
                    <td class="py-2 pr-4 whitespace-nowrap">
                        @if(is_null($log->acknowledged_at) && ($log->status === 'failed' || $log->report_status === 'undelivered'))
                            <button type="button" wire:click="acknowledge({{ $log->id }})"
                                    class="rounded border border-gray-300 px-2 py-0.5 text-xs text-gray-600 hover:bg-gray-100">
                                {{ __('log.at_ack') }}
                            </button>
                        @elseif(! is_null($log->acknowledged_at))
                            <span class="text-[11px] text-gray-400">{{ __('log.at_acked') }}</span>
                        @endif
                    </td>
                </tr>
                @empty
                <tr><td colspan="8" class="py-12 text-center text-sm text-gray-400">{{ __('log.at_empty') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- 모바일 카드 --}}
    <div class="block sm:hidden space-y-2">
        @forelse($this->logs as $log)
        <div class="card-tight space-y-1">
            <div class="flex items-center justify-between">
                <span class="font-medium text-gray-800 text-sm">{{ $log->phone }}</span>
                <div class="flex items-center gap-1">
                    <span class="badge {{ ['sent' => 'badge-blue', 'failed' => 'badge-red', 'skipped' => 'badge-gray'][$log->status] ?? 'badge-gray' }} text-[10px]">
                        {{ __('log.at_status.'.$log->status) }}
                    </span>
                    @if($log->report_status === 'delivered')
                        <span class="badge badge-green text-[10px]">{{ __('log.at_report.delivered') }}</span>
                    @elseif($log->report_status === 'undelivered')
                        <span class="badge badge-red text-[10px]">{{ __('log.at_report.undelivered') }}</span>
                    @elseif($log->status === 'sent')
                        <span class="badge badge-amber text-[10px]">{{ __('log.at_report.pending') }}</span>
                    @endif
                </div>
            </div>
            <div class="text-xs text-gray-500">{{ $log->template_code }} @if($log->vehicle) · {{ $log->vehicle->vehicle_number }} @endif</div>
            <div class="text-[11px] text-gray-400">{{ $log->created_at?->format('Y-m-d H:i') }}</div>
            @if($log->reasonLabel())<div class="text-[11px] text-red-500">{{ $log->reasonLabel() }}</div>
            @elseif($log->retryNote())<div class="text-[11px] text-gray-500">{{ $log->retryNote() }}</div>
            @elseif($log->smsFallbackLabel())<div class="text-[11px] text-gray-500">{{ $log->smsFallbackLabel() }}</div>@endif
            @if(is_null($log->acknowledged_at) && ($log->status === 'failed' || $log->report_status === 'undelivered'))
                <button type="button" wire:click="acknowledge({{ $log->id }})"
                        class="rounded border border-gray-300 px-2 py-0.5 text-xs text-gray-600">{{ __('log.at_ack') }}</button>
            @endif
        </div>
        @empty
        <div class="py-12 text-center text-sm text-gray-400">{{ __('log.at_empty') }}</div>
        @endforelse
    </div>

    <div>{{ $this->logs->links() }}</div>

</div>
</div>
