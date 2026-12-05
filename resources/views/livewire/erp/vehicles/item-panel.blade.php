<?php

use App\Models\Buyer;
use App\Models\FinalPayment;
use App\Models\PurchaseBalancePayment;
use App\Models\Salesman;
use App\Models\Vehicle;
use App\Models\VehiclePhoto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * 🧩 품목 창 (jin 2026-12-02 기획 · 12-05 착수) — 차가 아닌 것(부품 · 기타)을 등록해 **미수금만** 본다.
 *   차량 관리 목록의 [품목 등록] · 품목 줄 클릭이 연다(`open-item-panel`). 탭 없이 한 화면: 기본 / 매입 / 판매 / 홀딩.
 *   서류 · 선적 · 정산 · 락은 없다. 환율은 사람이 안 적어도 판매일 전날 마감환율이 들어간다(못 찾을 때만 직접).
 *   잔금 줄은 여기서 「확정 대기」로 넣고 재무 처리에서 확정한다(차량의 잔금과 같은 흐름 — 확정돼야 미수가 준다).
 *   규칙 = docs/core/money-3-receivable.md 「품목」 · docs/core/lock.md §6(홀딩).
 */
new class extends Component {
    use WithFileUploads;

    public bool $itemOpen = false;

    /** 📎 사진 · 파일 — 고르는 즉시 올라간다(차량 첨부와 같은 표 `vehicle_photos` · 같은 저장소). */
    public array $itemUploads = [];

    /** 📎 아직 저장 안 한 새 품목에서 고른 파일 — [저장]할 때 품목과 같이 올라간다(차량 창의 photoFiles 와 같은 방식). */
    public array $pendingFiles = [];

    public ?int $itemId = null;

    public string $item_name = '';

    public string $buyer_id_str = '';

    public string $salesman_id_str = '';

    public string $memo = '';

    public string $purchase_date = '';

    public string $purchase_price_str = '';

    public string $purchase_from = '';

    public string $sale_date = '';

    public string $currency = 'USD';

    public string $rate_str = '';

    public string $sale_price_str = '';

    public string $other_costs_str = '';

    public string $hold_plate = '';

    // 새 잔금 줄
    public string $sp_date = '';

    public string $sp_amount_str = '';

    public string $pp_date = '';

    public string $pp_amount_str = '';

    public string $pp_note = '';

    private static function num(string $s): float
    {
        return (float) str_replace([',', ' '], '', $s);
    }

    #[On('open-item-panel')]
    public function openItem(?int $id = null): void
    {
        $this->resetValidation();
        $this->reset(['item_name', 'buyer_id_str', 'salesman_id_str', 'memo', 'purchase_date', 'purchase_price_str', 'purchase_from',
            'sale_date', 'rate_str', 'sale_price_str', 'other_costs_str', 'hold_plate', 'sp_date', 'sp_amount_str', 'pp_date', 'pp_amount_str', 'pp_note', 'itemUploads', 'pendingFiles']);
        $this->currency = 'USD';
        $this->itemId = null;
        $user = auth()->user();
        abort_unless((bool) $user?->canAccessErp(), 403);

        if ($id !== null) {
            $v = Vehicle::query()->items()->findOrFail($id);
            abort_unless($user->canScopeVehicle($v), 403);
            $this->itemId = $v->id;
            $this->item_name = (string) $v->item_name;
            $this->buyer_id_str = (string) ($v->buyer_id ?? '');
            $this->salesman_id_str = (string) ($v->salesman_id ?? '');
            $this->memo = (string) ($v->memo_sale ?? '');
            $this->purchase_date = (string) ($v->purchase_date?->toDateString() ?? '');
            $this->purchase_price_str = (float) $v->purchase_price > 0 ? number_format((float) $v->purchase_price) : '';
            $this->purchase_from = (string) ($v->purchase_from ?? '');
            $this->sale_date = (string) ($v->sale_date?->toDateString() ?? '');
            $this->currency = (string) ($v->currency ?: 'USD');
            $this->rate_str = $this->currency === 'KRW' ? '' : rtrim(rtrim(number_format((float) $v->exchange_rate, 2, '.', ''), '0'), '.');
            $this->sale_price_str = (float) $v->sale_price > 0 ? number_format((float) $v->sale_price, $this->currency === 'KRW' ? 0 : 2) : '';
            $this->other_costs_str = (float) $v->sale_other_costs > 0 ? number_format((float) $v->sale_other_costs, $this->currency === 'KRW' ? 0 : 2) : '';
            $this->hold_plate = (string) ($v->holdVehicle?->vehicle_number ?? '');
        } elseif ($user->role === '영업' && ! $user->isAdmin() && ! $user->isManager()) {
            $this->salesman_id_str = (string) ($user->salesman?->id ?? '');
        }
        $this->sp_date = $this->pp_date = now()->toDateString();
        $this->itemOpen = true;
    }

    public function closeItem(): void
    {
        $this->itemOpen = false;
        $this->itemId = null;
    }

    #[Computed]
    public function item(): ?Vehicle
    {
        return $this->itemId ? Vehicle::query()->items()->with(['finalPayments', 'purchaseBalancePayments', 'receivableHistories', 'holdVehicle'])->find($this->itemId) : null;
    }

    #[Computed]
    public function buyers()
    {
        return Buyer::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);
    }

    #[Computed]
    public function salesmen()
    {
        $q = Salesman::where('is_active', true)->sales()->orderBy('name');
        $user = auth()->user();
        if ($user && ! $user->isAdmin() && ! $user->isManager()) {
            if ($user->role === '관리') {
                $q->whereIn('id', $user->getSubordinateSalesmanIds());
            } elseif ($user->role === '영업') {
                $q->where('id', $user->ownSalesmanScopeId());
            }
        }

        return $q->get(['id', 'name']);
    }

    /** 다 받은 품목의 금액은 관리 이상만 고친다(메모 · 품목명 · 홀딩은 누구나). */
    public function amountsLocked(): bool
    {
        $v = $this->item;

        return $v !== null && $v->progress_status_cache === '거래완료' && ! auth()->user()->canApprove();
    }

    public function save(): void
    {
        $user = auth()->user();
        abort_unless((bool) $user?->canAccessErp(), 403);
        $existing = $this->itemId ? Vehicle::query()->items()->findOrFail($this->itemId) : null;
        if ($existing && ! $user->canScopeVehicle($existing)) {
            $this->addError('item_name', __('item.err_forbidden'));

            return;
        }
        $this->validate([
            'item_name' => 'required|string|max:100',
            'buyer_id_str' => 'required|integer|exists:buyers,id',
            'salesman_id_str' => 'required|integer|exists:salesmen,id',
            'sale_date' => 'required|date',
            'purchase_date' => 'nullable|date',
            'currency' => 'required|in:USD,JPY,EUR,GBP,CNY,KRW',
            'purchase_from' => 'nullable|string|max:100',
            'memo' => 'nullable|string|max:2000',
        ], [], ['item_name' => __('item.f_name'), 'buyer_id_str' => __('item.f_buyer'), 'salesman_id_str' => __('item.f_salesman'), 'sale_date' => __('item.f_sale_date'),
            'purchase_date' => __('item.f_purchase_date'), 'currency' => __('item.f_currency')]);
        // 담당 범위 — 고른 담당 영업이 내가 다룰 수 있는 사람이어야 한다
        if (! $this->salesmen->contains('id', (int) $this->salesman_id_str)) {
            $this->addError('salesman_id_str', __('item.err_forbidden'));

            return;
        }

        $salePrice = self::num($this->sale_price_str);
        $data = [
            'item_name' => trim($this->item_name),
            'buyer_id' => (int) $this->buyer_id_str,
            'salesman_id' => (int) $this->salesman_id_str,
            'memo_sale' => trim($this->memo) ?: null,
        ];
        $locked = $existing && $existing->progress_status_cache === '거래완료' && ! $user->canApprove();
        if (! $locked) {
            // 환율 — 원화는 1, 외화는 적은 값 → 없으면 판매일 전날 마감환율(잔금 줄과 같은 함수 · 소수점 버림).
            $rate = 1.0;
            if ($this->currency !== 'KRW') {
                $rate = self::num($this->rate_str);
                if ($rate <= 0) {
                    $rate = (float) (FinalPayment::autoRateFields($this->currency, $this->sale_date)['exchange_rate'] ?? 0);
                }
                if ($rate <= 0 && $salePrice > 0) {
                    // 🚨 판매가가 있는데 환율이 0 이면 운영 MySQL 의 chk_sale_required 가 저장을 죽인다 — 화면에서 먼저 막는다.
                    $this->addError('rate_str', __('item.err_no_rate', ['currency' => $this->currency, 'date' => $this->sale_date]));

                    return;
                }
            }
            $data += [
                'purchase_date' => $this->purchase_date ?: null,
                'purchase_price' => self::num($this->purchase_price_str),
                'purchase_from' => trim($this->purchase_from) ?: null,
                'sale_date' => $this->sale_date,
                'currency' => $this->currency,
                'exchange_rate' => $rate > 0 ? $rate : null,
                'sale_price' => $salePrice,
                'sale_other_costs' => self::num($this->other_costs_str),
            ];
        }

        // 홀딩 — 같은 바이어의 「차량」에만, 내 담당 범위 안에서. 비우면 푼다.
        $holdId = null;
        if (trim($this->hold_plate) !== '') {
            $car = Vehicle::query()->cars()->where('vehicle_number', trim($this->hold_plate))->first();
            if (! $car) {
                $this->addError('hold_plate', __('item.err_hold_not_found'));

                return;
            }
            if ((int) $car->buyer_id !== (int) $this->buyer_id_str) {
                $this->addError('hold_plate', __('item.err_hold_buyer'));

                return;
            }
            if (! $user->canScopeVehicle($car)) {
                $this->addError('hold_plate', __('item.err_hold_scope'));

                return;
            }
            $holdId = $car->id;
        }
        $data['hold_vehicle_id'] = $holdId;

        $v = DB::transaction(function () use ($existing, $data) {
            if ($existing) {
                $existing->update($data);

                return $existing;
            }
            $v = new Vehicle($data + ['sales_channel' => 'export']);
            $v->kind = Vehicle::KIND_ITEM;   // 번호(P-연월-순번)는 모델 creating 훅이 붙인다
            $v->save();

            return $v;
        });
        $v->refreshCaches();
        $this->itemId = $v->id;
        if ($this->pendingFiles !== []) {
            $this->storeFiles($v, $this->pendingFiles);   // 등록하면서 고른 사진 · 파일
            $this->pendingFiles = [];
        }
        unset($this->item, $this->itemFiles);
        $this->dispatch('item-saved');
        $this->dispatch('notify', message: __('item.saved'));
        $this->closeItem();   // jin 2026-12-05 «저장하면 닫히게 — 그대로 열려 있을 필요는 없으니까»
    }

    public function saveSalePayment(): void
    {
        $v = $this->guardedItem();
        if ($v === null) {
            return;
        }
        $amount = self::num($this->sp_amount_str);
        if ($amount <= 0) {
            $this->addError('sp_amount_str', __('item.err_amount'));

            return;
        }
        if ($this->sp_date === '') {
            $this->addError('sp_date', __('item.err_date'));

            return;
        }
        try {
            DB::transaction(function () use ($v, $amount) {
                $cur = (string) ($v->currency ?: 'KRW');
                $auto = $cur === 'KRW' ? ['exchange_rate' => 1] : FinalPayment::autoRateFieldsOrBlank($cur, $this->sp_date);
                // 재무 이상(재무 · 관리 · 관리자)이 직접 넣으면 바로 확정 — 차량 창 판매 탭과 같은 규칙. 그 밖은 「확정 대기」로 들어가 재무 처리에서 확정한다.
                FinalPayment::create(['vehicle_id' => $v->id, 'type' => 'balance', 'amount' => $amount, 'payment_date' => $this->sp_date] + $auto + $this->autoConfirm());
            });
        } catch (\DomainException $e) {
            $this->addError('sp_amount_str', $e->getMessage());

            return;
        }
        $this->sp_amount_str = '';
        unset($this->item);
        $this->dispatch('item-saved');
        session()->flash('item_ok', $this->autoConfirm() ? __('item.pay_saved_confirmed') : __('item.pay_saved'));
    }

    public function savePurchasePayment(): void
    {
        $v = $this->guardedItem();
        if ($v === null) {
            return;
        }
        abort_unless(auth()->user()->canConfirmFinance(), 403);
        $amount = self::num($this->pp_amount_str);
        if ($amount <= 0) {
            $this->addError('pp_amount_str', __('item.err_amount'));

            return;
        }
        if ($this->pp_date === '') {
            $this->addError('pp_date', __('item.err_date'));

            return;
        }
        try {
            PurchaseBalancePayment::create(['vehicle_id' => $v->id, 'type' => 'balance', 'amount' => $amount, 'payment_date' => $this->pp_date,
                'note' => trim($this->pp_note) ?: null, 'created_by_user_id' => auth()->id()] + $this->autoConfirm());
        } catch (\DomainException $e) {
            $this->addError('pp_amount_str', $e->getMessage());

            return;
        }
        $this->pp_amount_str = $this->pp_note = '';
        unset($this->item);
        $this->dispatch('item-saved');
        session()->flash('item_ok', __('item.pay_saved'));
    }

    /** 확정 전 줄만 지운다(확정된 줄은 재무 처리에서). 모델 삭제라 캐시 갱신 · 잠금 훅을 탄다. */
    public function deleteSalePayment(int $paymentId): void
    {
        $v = $this->guardedItem();
        $row = $v?->finalPayments()->whereKey($paymentId)->whereNull('confirmed_at')->first();
        if ($row) {
            $row->delete();
            unset($this->item);
            $this->dispatch('item-saved');
            session()->flash('item_ok', __('item.pay_deleted'));
        }
    }

    public function deletePurchasePayment(int $paymentId): void
    {
        $v = $this->guardedItem();
        abort_unless(auth()->user()->canConfirmFinance(), 403);
        $row = $v?->purchaseBalancePayments()->whereKey($paymentId)->whereNull('confirmed_at')->first();
        if ($row) {
            $row->delete();
            unset($this->item);
            $this->dispatch('item-saved');
            session()->flash('item_ok', __('item.pay_deleted'));
        }
    }

    /** @return array<string, mixed> 재무 이상이면 확정 칸, 아니면 빈 배열 */
    private function autoConfirm(): array
    {
        $u = auth()->user();

        return $u?->canConfirmFinance() ? ['confirmed_at' => now(), 'confirmed_by_user_id' => $u->id] : [];
    }

    /** 📎 고른 파일을 바로 올린다. 저장 실패는 반환값으로 확인한다(SKILLS §8 #47 — 실패해도 예외가 안 난다). */
    public function updatedItemUploads(): void
    {
        abort_unless((bool) auth()->user()?->canAccessErp(), 403);
        $this->validate(['itemUploads.*' => ['file', 'mimes:jpeg,jpg,png,gif,webp,bmp,pdf,xlsx,xls,csv,docx,doc,hwp,hwpx,pptx,ppt,txt,zip', 'max:10240']]);
        if ($this->itemId === null) {
            // 새 품목 — 아직 붙일 곳이 없다. 모아 두었다가 save() 가 올린다.
            foreach ($this->itemUploads as $file) {
                if (count($this->pendingFiles) >= VehiclePhoto::MAX_BASIC) {
                    $this->addError('itemUploads', __('vehicle.toast.max_photos', ['max' => VehiclePhoto::MAX_BASIC]));
                    break;
                }
                $this->pendingFiles[] = $file;
            }
            $this->itemUploads = [];

            return;
        }
        $v = $this->guardedItem();
        $this->storeFiles($v, $this->itemUploads);
        $this->itemUploads = [];
        unset($this->itemFiles);
    }

    /** 저장 전에 고른 파일 하나 빼기. */
    public function removePendingFile(int $idx): void
    {
        unset($this->pendingFiles[$idx]);
        $this->pendingFiles = array_values($this->pendingFiles);
    }

    /** @param  array<int, mixed>  $files  저장 실패는 반환값으로 확인한다(SKILLS §8 #47 — 실패해도 예외가 안 난다). */
    private function storeFiles(Vehicle $v, array $files): void
    {
        $disk = config('filesystems.vehicle_docs_disk');
        $order = (int) VehiclePhoto::where('vehicle_id', $v->id)->max('sort_order');
        foreach ($files as $file) {
            if (VehiclePhoto::where('vehicle_id', $v->id)->count() >= VehiclePhoto::MAX_BASIC) {
                $this->addError('itemUploads', __('vehicle.toast.max_photos', ['max' => VehiclePhoto::MAX_BASIC]));
                break;
            }
            $path = $file->store("vehicles/{$v->id}/photos", $disk);
            if (! $path || ! Storage::disk($disk)->exists($path)) {
                $this->addError('itemUploads', __('item.file_failed'));
                break;
            }
            VehiclePhoto::create(['vehicle_id' => $v->id, 'path' => $path, 'sort_order' => ++$order]);
        }
    }

    public function deleteItemFile(int $photoId): void
    {
        $v = $this->guardedItem();
        $photo = VehiclePhoto::where('vehicle_id', $v->id)->whereKey($photoId)->first();
        if ($photo) {
            $path = $photo->path;
            $photo->delete();
            Storage::disk(config('filesystems.vehicle_docs_disk'))->delete($path);
            unset($this->itemFiles);
        }
    }

    #[Computed]
    public function itemFiles()
    {
        return $this->itemId ? VehiclePhoto::where('vehicle_id', $this->itemId)->orderBy('sort_order')->orderBy('id')->get() : collect();
    }

    private function guardedItem(): ?Vehicle
    {
        $user = auth()->user();
        abort_unless((bool) $user?->canAccessErp() && $this->itemId !== null, 403);
        $v = Vehicle::query()->items()->findOrFail($this->itemId);
        abort_unless($user->canScopeVehicle($v), 403);

        return $v;
    }
}; ?>

<div>
@if($itemOpen)
@php
    $it = $this->item;
    $locked = $this->amountsLocked();
    $cur = $currency ?: 'KRW';
    $dec = $cur === 'KRW' ? 0 : 2;
    $canFinance = auth()->user()->canConfirmFinance();
@endphp
{{-- 🔍 확대 보기 상태 — 차량 창(vehicles/index 의 패널 x-data)과 같은 동작을 옮겼다. 차량 창은 섬 안의 큰 x-data 에 묶여 있어 그대로 불러 쓸 수 없다. --}}
<div x-data="{
    // 🚪 닫기 확인 (jin 2026-12-05 «내용이 적혀 있으면 진짜 닫을 거냐고 물어야») — 차량 창과 같은 방식.
    //    칸을 하나라도 고쳤거나 저장 전에 고른 파일이 있으면 묻는다. 잔금 줄 · 저장된 품목의 파일은 그 자리에서 바로 저장되므로 세지 않는다(data-nodirty).
    dirty: false, confirmOpen: false,
    markDirty(e) { if (! e.target.closest('[data-nodirty]')) this.dirty = true; },
    attemptClose() { (this.dirty || ($wire.pendingFiles || []).length > 0) ? (this.confirmOpen = true) : $wire.closeItem(); },
    confirmDiscard() { this.confirmOpen = false; this.dirty = false; $wire.closeItem(); },
    lightbox: { open: false, url: '', name: '', kind: '', items: [], index: 0 },
    lbZoom: 1, lbPanX: 0, lbPanY: 0, lbDrag: null,
    openLightbox(url, name, kind, el) {
        const group = el ? el.closest('[data-lightbox-group]') : null;
        const items = group ? [...group.querySelectorAll('[data-lb-url]')].map(n => ({ url: n.dataset.lbUrl, name: n.dataset.lbName, kind: n.dataset.lbKind })) : [];
        const index = Math.max(0, items.findIndex(i => i.url === url));
        this.lbZoomReset();
        this.lightbox = { open: true, url: url, name: name, kind: kind, items: items, index: index };
    },
    closeLightbox() { this.lightbox.open = false; this.lbZoomReset(); },
    stepLightbox(d) {
        const n = this.lightbox.items.length;
        if (! this.lightbox.open || n < 2) return;
        const i = (this.lightbox.index + d + n) % n;
        this.lbZoomReset();
        this.lightbox = { ...this.lightbox, ...this.lightbox.items[i], index: i };
    },
    lbZoomReset() { this.lbZoom = 1; this.lbPanX = 0; this.lbPanY = 0; this.lbDrag = null; },
    lbWheel(e) {
        if (! e.ctrlKey || ! this.lightbox.open || this.lightbox.kind !== 'image') return;
        e.preventDefault();
        const nz = Math.min(5, Math.max(1, this.lbZoom * (e.deltaY < 0 ? 1.2 : 1 / 1.2)));
        if (nz === 1) { this.lbZoomReset(); return; }
        this.lbZoom = nz;
    },
    lbDragStart(e) { if (this.lbZoom > 1) { e.preventDefault(); this.lbDrag = { x: e.clientX - this.lbPanX, y: e.clientY - this.lbPanY }; } },
    lbDragMove(e) { if (this.lbDrag) { this.lbPanX = e.clientX - this.lbDrag.x; this.lbPanY = e.clientY - this.lbDrag.y; } },
    lbDragEnd() { this.lbDrag = null; },
}" @keydown.escape.window="lightbox.open && closeLightbox()" @keydown.arrow-left.window="stepLightbox(-1)" @keydown.arrow-right.window="stepLightbox(1)">
<div class="fixed inset-0 z-40 bg-black/30" @click="attemptClose()" data-item-backdrop></div>
<div class="fixed inset-y-0 right-0 z-50 flex w-full max-w-2xl flex-col bg-white shadow-xl" data-item-panel
     @input="markDirty($event)" @change="markDirty($event)">
    <div class="flex items-center gap-2 border-b border-gray-200 px-5 py-3">
        <span class="badge-blue rounded-full px-2 py-0.5 text-[11px] font-bold">{{ __('item.kind_item') }}</span>
        <h2 class="text-base font-bold text-gray-800">{{ $it ? ($it->item_name ?: __('item.panel_edit')) : __('item.panel_new') }}</h2>
        @if($it)
            <span class="font-mono text-xs text-gray-500">{{ $it->vehicle_number }}</span>
            <span class="rounded-full px-2 py-0.5 text-[11px] font-bold {{ $it->progress_status_cache === '거래완료' ? 'badge-green' : 'badge-amber' }}" data-item-status>
                {{ $it->progress_status_cache === '거래완료' ? __('item.status_done') : __('item.status_receiving') }}
            </span>
        @endif
        <x-erp.modal-close @click="attemptClose()" class="ml-auto" />
    </div>

    <div class="flex-1 space-y-5 overflow-y-auto px-5 py-4">
        @if(session('item_ok'))
            <div class="rounded-md bg-green-50 px-3 py-2 text-xs text-green-700" data-item-ok>{{ session('item_ok') }}</div>
        @endif
        @if($locked)
            <div class="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800">{{ __('item.locked_done') }}</div>
        @endif

        {{-- ── 기본 ── --}}
        <section>
            <div class="mb-2 flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-gray-800"></span><span class="section-title">{{ __('item.sec_basic') }}</span></div>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <label class="label-base">{{ __('item.f_name') }} <span class="text-red-500">*</span></label>
                    <input type="text" wire:model="item_name" class="input-base input-required" placeholder="{{ __('item.f_name_ph') }}" maxlength="100" />
                    @error('item_name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="label-base">{{ __('item.f_buyer') }} <span class="text-red-500">*</span></label>
                    <x-erp.combobox wire:key="item-buyer-{{ $itemId ?? 'new' }}-{{ $buyer_id_str }}" model="buyer_id_str" :options="$this->buyers" :selected="$buyer_id_str" required />
                    @error('buyer_id_str') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="label-base">{{ __('item.f_salesman') }} <span class="text-red-500">*</span></label>
                    <x-erp.combobox wire:key="item-salesman-{{ $itemId ?? 'new' }}-{{ $salesman_id_str }}" model="salesman_id_str" :options="$this->salesmen" :selected="$salesman_id_str" required />
                    @error('salesman_id_str') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="label-base">{{ __('item.f_number') }}</label>
                    <div class="input-base bg-gray-50 text-gray-500">{{ $it?->vehicle_number ?? __('item.f_number_auto') }}</div>
                </div>
                <div>
                    <label class="label-base">{{ __('item.f_memo') }}</label>
                    <input type="text" wire:model="memo" class="input-base" maxlength="2000" />
                </div>
            </div>
        </section>

        {{-- ── 사진 · 파일 ── --}}
        <section>
            <div class="mb-2 flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-gray-800"></span><span class="section-title">{{ __('item.sec_files') }}</span></div>
                {{-- 차량 창 기본정보의 「차량 첨부」와 같은 올리기 칸(끌어다 놓기 · 눌러 고르기) · 같은 미리보기 격자 --}}
                <div data-nodirty>{{-- 새 품목의 고른 파일은 pendingFiles 수로 따로 본다 --}}
                <x-erp.file-drop model="itemUploads" multiple
                    accept=".jpg,.jpeg,.png,.gif,.webp,.bmp,.pdf,.xlsx,.xls,.csv,.docx,.doc,.hwp,.hwpx,.pptx,.ppt,.txt,.zip"
                    label="{{ __('vehicle.tooltip.photos_drop') }}" />
                </div>
                <p class="mt-1 text-xs text-gray-400">{{ __('vehicle.panel.photo_multi_hint', ['pick' => \App\Models\VehiclePhoto::PER_PICK_HINT]) }}</p>
                <div wire:loading wire:target="itemUploads" class="mt-1 text-xs text-gray-400">{{ __('vehicle.panel.uploading') }}</div>
                @error('itemUploads') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                @error('itemUploads.*') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                @if($this->itemFiles->isNotEmpty())
                    <div class="mt-3 grid grid-cols-3 gap-2 sm:grid-cols-5" data-item-files data-lightbox-group>
                        @foreach($this->itemFiles as $ph)
                            <div class="relative aspect-square overflow-hidden rounded border border-gray-200" wire:key="ifile-{{ $ph->id }}">
                                @if($ph->is_image)
                                    <img src="{{ $ph->url }}" alt="{{ $ph->filename }}" class="h-full w-full cursor-zoom-in object-cover"
                                         data-lb-url="{{ $ph->url }}" data-lb-name="{{ $ph->filename }}" data-lb-kind="image"
                                         @click="openLightbox({{ \Illuminate\Support\Js::from($ph->url) }}, {{ \Illuminate\Support\Js::from($ph->filename) }}, 'image', $el)" />
                                @elseif($ph->extension === 'pdf')
                                    <button type="button" data-lb-url="{{ $ph->url }}" data-lb-name="{{ $ph->filename }}" data-lb-kind="pdf"
                                            @click="openLightbox({{ \Illuminate\Support\Js::from($ph->url) }}, {{ \Illuminate\Support\Js::from($ph->filename) }}, 'pdf', $el)"
                                            class="flex h-full w-full cursor-zoom-in flex-col items-center justify-center gap-1 bg-gray-50 p-2 text-center hover:bg-gray-100">
                                        <span class="rounded bg-gray-200 px-2 py-1 text-[10px] font-bold text-gray-700">PDF</span>
                                        <span class="line-clamp-2 break-all text-[10px] text-gray-700">{{ $ph->filename }}</span>
                                    </button>
                                @else
                                    <a href="{{ $ph->url }}" target="_blank" rel="noopener" title="{{ $ph->filename }}"
                                       class="flex h-full w-full flex-col items-center justify-center gap-1 bg-gray-50 p-2 text-center hover:bg-gray-100">
                                        <span class="rounded bg-gray-200 px-2 py-1 text-[10px] font-bold text-gray-700">{{ strtoupper($ph->extension) ?: 'FILE' }}</span>
                                        <span class="line-clamp-2 break-all text-[10px] text-gray-700">{{ $ph->filename }}</span>
                                    </a>
                                @endif
                                <button type="button" wire:click="deleteItemFile({{ $ph->id }})" wire:confirm="{{ __('item.file_delete_confirm') }}" title="{{ __('item.pay_delete') }}"
                                        class="absolute right-1 top-1 rounded-full bg-black/60 px-1.5 text-xs leading-none text-white hover:bg-red-600">×</button>
                            </div>
                        @endforeach
                    </div>
                @endif
                {{-- 새 품목 — 저장 전에 고른 것(보라 테두리). [저장]하면 같이 올라간다. --}}
                @if($pendingFiles !== [])
                    <div class="mt-3 grid grid-cols-3 gap-2 sm:grid-cols-5" data-item-pending data-lightbox-group>
                        @foreach($pendingFiles as $idx => $pf)
                            @php $pExt = strtolower($pf->getClientOriginalExtension()); $pImg = in_array($pExt, \App\Models\VehiclePhoto::IMAGE_EXTENSIONS, true); @endphp
                            <div class="relative aspect-square overflow-hidden rounded border border-violet-300" wire:key="ipend-{{ $idx }}">
                                @if($pImg)
                                    <img src="{{ $pf->temporaryUrl() }}" alt="{{ $pf->getClientOriginalName() }}" class="h-full w-full cursor-zoom-in object-cover"
                                         data-lb-url="{{ $pf->temporaryUrl() }}" data-lb-name="{{ $pf->getClientOriginalName() }}" data-lb-kind="image"
                                         @click="openLightbox({{ \Illuminate\Support\Js::from($pf->temporaryUrl()) }}, {{ \Illuminate\Support\Js::from($pf->getClientOriginalName()) }}, 'image', $el)" />
                                @else
                                    <div class="flex h-full w-full flex-col items-center justify-center gap-1 bg-violet-50 p-2 text-center">
                                        <span class="rounded bg-violet-200 px-2 py-1 text-[10px] font-bold text-violet-800">{{ strtoupper($pExt) ?: 'FILE' }}</span>
                                        <span class="line-clamp-2 break-all text-[10px] text-gray-700">{{ $pf->getClientOriginalName() }}</span>
                                    </div>
                                @endif
                                <span class="absolute left-1 top-1 rounded bg-violet-600 px-1 text-[10px] text-white">{{ __('vehicle.panel.new') }}</span>
                                <button type="button" wire:click="removePendingFile({{ $idx }})" class="absolute right-1 top-1 rounded-full bg-black/60 px-1.5 text-xs leading-none text-white hover:bg-red-600">×</button>
                            </div>
                        @endforeach
                    </div>
                @endif
                <p class="mt-1 text-xs text-gray-400">{{ $it ? __('item.file_count', ['count' => $this->itemFiles->count(), 'max' => \App\Models\VehiclePhoto::MAX_BASIC]) : __('item.file_pending', ['count' => count($pendingFiles)]) }}</p>
        </section>

        {{-- ── 매입 ── --}}
        <section>
            <div class="mb-2 flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-gray-800"></span><span class="section-title">{{ __('item.sec_purchase') }}</span></div>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div>
                    <label class="label-base">{{ __('item.f_purchase_date') }}</label>
                    <input type="text" data-date wire:model="purchase_date" class="input-base" placeholder="YYYY-MM-DD" @disabled($locked) />
                    @error('purchase_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="label-base">{{ __('item.f_purchase_price') }}</label>
                    <input type="text" data-money wire:model="purchase_price_str" class="input-base text-right" @disabled($locked) />
                </div>
                <div>
                    <label class="label-base">{{ __('item.f_purchase_from') }}</label>
                    <input type="text" wire:model="purchase_from" class="input-base" maxlength="100" @disabled($locked) />
                </div>
            </div>
            <div class="mt-3 text-[11px] font-bold text-gray-600">{{ __('item.pay_purchase_title') }}</div>
            @if(! $it)
                <p class="mt-1 text-xs text-gray-400">{{ __('item.pay_after_save') }}</p>
            @else
                <div class="mt-1 space-y-1" data-item-purchase-rows>
                    @forelse($it->purchaseBalancePayments->sortBy('payment_date') as $p)
                        <div class="grid grid-cols-3 items-center gap-3 text-xs" wire:key="ipp-{{ $p->id }}">
                            <span class="input-base bg-gray-50">{{ $p->payment_date?->toDateString() }}</span>
                            <span class="input-base bg-gray-50 text-right">₩{{ number_format((float) $p->amount) }}</span>
                            <span class="flex items-center justify-between gap-2">
                                <span class="truncate text-gray-500" title="{{ $p->note }}">{{ $p->note }}</span>
                                <span class="flex shrink-0 items-center gap-1">
                                    <span class="rounded-full px-1.5 py-0.5 text-[10px] font-bold {{ $p->confirmed_at ? 'badge-green' : 'badge-amber' }}">{{ $p->confirmed_at ? __('item.pay_confirmed') : __('item.pay_waiting') }}</span>
                                    @if(! $p->confirmed_at && $canFinance)
                                        <button type="button" wire:click="deletePurchasePayment({{ $p->id }})" class="text-[11px] text-red-500 hover:underline">{{ __('item.pay_delete') }}</button>
                                    @endif
                                </span>
                            </span>
                        </div>
                    @empty
                        <p class="text-xs text-gray-400">{{ __('item.pay_none') }}</p>
                    @endforelse
                </div>
                @if($canFinance)
                    <div class="mt-2 grid grid-cols-3 items-start gap-3" data-nodirty>
                        <div>
                            <input type="text" data-date wire:model="pp_date" class="input-base" placeholder="{{ __('item.pay_date_out') }}" />
                            @error('pp_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <input type="text" data-money wire:model="pp_amount_str" class="input-base text-right" placeholder="{{ __('item.pay_amount') }}" />
                            @error('pp_amount_str') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="flex gap-2">
                            <input type="text" wire:model="pp_note" class="input-base" placeholder="{{ __('item.pay_note') }}" maxlength="200" />
                            <button type="button" wire:click="savePurchasePayment" class="btn-search shrink-0 whitespace-nowrap" data-item-add-purchase>{{ __('item.pay_add') }}</button>
                        </div>
                    </div>
                @else
                    <p class="mt-1 text-[11px] text-gray-400">{{ __('item.pay_purchase_finance_only') }}</p>
                @endif
            @endif
        </section>

        {{-- ── 판매 — 받을 돈 ── --}}
        <section>
            <div class="mb-2 flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-gray-800"></span><span class="section-title">{{ __('item.sec_sale') }}</span></div>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div>
                    <label class="label-base">{{ __('item.f_sale_date') }} <span class="text-red-500">*</span></label>
                    <input type="text" data-date wire:model="sale_date" class="input-base input-required" placeholder="YYYY-MM-DD" @disabled($locked) />
                    @error('sale_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="label-base">{{ __('item.f_currency') }}</label>
                    <select wire:model.live="currency" class="input-base" @disabled($locked || ($it && $it->finalPayments->isNotEmpty()))>
                        @foreach(['USD', 'EUR', 'JPY', 'GBP', 'CNY', 'KRW'] as $c)
                            <option value="{{ $c }}">{{ $c }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="label-base">{{ __('item.f_rate') }}</label>
                    @if($cur === 'KRW')
                        <div class="input-base bg-gray-50 text-gray-500">{{ __('item.f_rate_krw') }}</div>
                    @else
                        <input type="text" wire:model="rate_str" class="input-base text-right" placeholder="{{ __('item.f_rate_auto') }}" @disabled($locked) />
                    @endif
                    @error('rate_str') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="label-base">{{ __('item.f_sale_price') }} ({{ $cur }})</label>
                    <input type="text" data-money wire:model="sale_price_str" class="input-base text-right" @disabled($locked) />
                </div>
                <div>
                    <label class="label-base">{{ __('item.f_other') }}</label>
                    <input type="text" data-money wire:model="other_costs_str" class="input-base text-right" @disabled($locked) />
                </div>
                <div>
                    <label class="label-base">{{ __('item.f_total') }}</label>
                    {{-- 치는 대로 계산한다(판매가 + 운송비 · 발송비) — 서버 왕복 없이 화면의 값으로. 저장하면 서버가 같은 식으로 다시 그린다. --}}
                    <div class="input-base bg-gray-50 text-right font-bold" data-item-total
                         x-data="{ n(v) { return parseFloat(String(v ?? '').replace(/,/g, '')) || 0 } }"
                         x-text="(() => { const t = n($wire.sale_price_str) + n($wire.other_costs_str); const d = $wire.currency === 'KRW' ? 0 : 2; return t > 0 ? $wire.currency + ' ' + t.toLocaleString('en-US', { minimumFractionDigits: d, maximumFractionDigits: d }) : '—'; })()">{{ $it ? $cur.' '.number_format((float) $it->sale_total_amount, $dec) : '—' }}</div>
                </div>
            </div>
            <div class="mt-3 flex items-center justify-between">
                <span class="text-[11px] font-bold text-gray-600">{{ __('item.pay_sale_title') }}</span>
                @if($it)
                    <span class="text-xs">{{ __('item.f_unpaid') }}
                        <b class="{{ $it->sale_unpaid_amount > 0 ? 'text-red-600' : 'text-green-600' }}" data-item-unpaid>{{ $cur }} {{ number_format(max(0, (float) $it->sale_unpaid_amount), $dec) }}</b>
                    </span>
                @endif
            </div>
            @if(! $it)
                <p class="mt-1 text-xs text-gray-400">{{ __('item.pay_after_save') }}</p>
            @else
                <div class="mt-1 space-y-1" data-item-sale-rows>
                    @forelse($it->finalPayments->sortBy('payment_date') as $p)
                        <div class="grid grid-cols-3 items-center gap-3 text-xs" wire:key="isp-{{ $p->id }}">
                            <span class="input-base bg-gray-50">{{ $p->payment_date?->toDateString() }}</span>
                            <span class="input-base bg-gray-50 text-right">{{ $cur }} {{ number_format((float) $p->amount, $dec) }}</span>
                            <span class="flex items-center justify-between gap-2">
                                <span class="text-gray-500">{{ $cur === 'KRW' ? '' : ($p->exchange_rate !== null ? '@ '.rtrim(rtrim(number_format((float) $p->exchange_rate, 2), '0'), '.') : '') }}</span>
                                <span class="flex shrink-0 items-center gap-1">
                                    <span class="rounded-full px-1.5 py-0.5 text-[10px] font-bold {{ $p->confirmed_at ? 'badge-green' : 'badge-amber' }}">{{ $p->confirmed_at ? __('item.pay_confirmed') : __('item.pay_waiting') }}</span>
                                    @if(! $p->confirmed_at)
                                        <button type="button" wire:click="deleteSalePayment({{ $p->id }})" class="text-[11px] text-red-500 hover:underline">{{ __('item.pay_delete') }}</button>
                                    @endif
                                </span>
                            </span>
                        </div>
                    @empty
                        <p class="text-xs text-gray-400">{{ __('item.pay_none') }}</p>
                    @endforelse
                </div>
                <div class="mt-2 grid grid-cols-3 items-start gap-3" data-nodirty>
                    <div>
                        <input type="text" data-date wire:model="sp_date" class="input-base" placeholder="{{ __('item.pay_date_in') }}" />
                        @error('sp_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <input type="text" data-money wire:model="sp_amount_str" class="input-base text-right" placeholder="{{ __('item.pay_amount') }} ({{ $cur }})" />
                        @error('sp_amount_str') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div><button type="button" wire:click="saveSalePayment" class="btn-search whitespace-nowrap" data-item-add-sale>{{ __('item.pay_add') }}</button></div>
                </div>
                <p class="mt-1 text-[11px] text-gray-400">{{ $canFinance ? __('item.pay_confirm_hint_finance') : __('item.pay_confirm_hint') }}</p>
            @endif
        </section>

        {{-- ── 홀딩 ── --}}
        <section>
            <div class="mb-2 flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-gray-800"></span><span class="section-title">{{ __('item.sec_hold') }}</span></div>
            <label class="label-base">{{ __('item.f_hold') }}</label>
            <input type="text" wire:model="hold_plate" class="input-base" placeholder="{{ __('item.f_hold_ph') }}" data-item-hold />
            @error('hold_plate') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            @if($it?->holdVehicle)
                <p class="mt-1 text-xs font-medium text-blue-700">{{ __('item.hold_now', ['plate' => $it->holdVehicle->vehicle_number]) }}</p>
            @endif
            <p class="mt-1 text-[11px] text-gray-400">{{ __('item.hold_help') }}</p>
        </section>
    </div>

    <div class="flex justify-end gap-2 border-t border-gray-200 bg-gray-50 px-5 py-3">
        <button type="button" @click="attemptClose()" class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs" data-item-close>{{ __('item.close') }}</button>
        <button type="button" wire:click="save" class="btn-primary" data-item-save>{{ __('item.save') }}</button>
    </div>
</div>

{{-- 🚪 닫기 확인 — 차량 창과 같은 문구 --}}
<div x-show="confirmOpen" x-cloak x-transition.opacity class="fixed inset-0 z-[60] flex items-center justify-center bg-black/50 p-3" @click.self="confirmOpen = false" data-item-confirm>
    <div class="card mx-4 max-h-[90vh] max-w-sm overflow-y-auto shadow-2xl">
        <h3 class="text-base font-semibold text-gray-900">{{ __('vehicle.modal.close_title') }}</h3>
        <p class="mt-2 text-sm text-gray-600">{{ __('vehicle.modal.close_body') }}</p>
        <div class="mt-5 flex justify-end gap-2">
            <button type="button" @click="confirmOpen = false" class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50" data-item-confirm-cancel>{{ __('vehicle.modal.cancel') }}</button>
            <button type="button" @click="confirmDiscard()" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700" data-item-confirm-discard>{{ __('vehicle.modal.close_discard') }}</button>
        </div>
    </div>
</div>

{{-- 🔍 첨부 확대 보기(사진 · PDF) — 차량 창과 같은 모양 --}}
<div x-show="lightbox.open" x-cloak x-transition.opacity class="fixed inset-0 z-[100] flex flex-col bg-black/80"
     @wheel="lbWheel($event)" @mousemove.window="lbDragMove($event)" @mouseup.window="lbDragEnd()" @click.self="closeLightbox()" data-item-lightbox>
    <div class="flex items-center justify-between px-4 py-3 text-white">
        <span class="text-sm"><span x-show="lightbox.items.length > 1" class="mr-2 text-white/60" x-text="(lightbox.index + 1) + ' / ' + lightbox.items.length"></span><span x-text="lightbox.name"></span></span>
        <div class="flex items-center gap-3">
            <a :href="lightbox.url" target="_blank" rel="noopener" class="rounded border border-white/40 px-3 py-1 text-xs hover:bg-white/10">{{ __('vehicle.panel.open_new_tab') }}</a>
            <button type="button" @click="closeLightbox()" class="rounded-full bg-white/20 px-2.5 py-0.5 text-lg leading-none hover:bg-white/30" aria-label="{{ __('item.close') }}">&times;</button>
        </div>
    </div>
    <div class="relative flex flex-1 items-center justify-center overflow-hidden p-4" @click.self="closeLightbox()">
        <button type="button" x-show="lightbox.items.length > 1" @click="stepLightbox(-1)" aria-label="prev"
                class="absolute left-2 top-1/2 z-10 h-11 w-11 -translate-y-1/2 rounded-full bg-white/20 text-2xl leading-none text-white hover:bg-white/35">&lsaquo;</button>
        <button type="button" x-show="lightbox.items.length > 1" @click="stepLightbox(1)" aria-label="next"
                class="absolute right-2 top-1/2 z-10 h-11 w-11 -translate-y-1/2 rounded-full bg-white/20 text-2xl leading-none text-white hover:bg-white/35">&rsaquo;</button>
        <template x-if="lightbox.kind === 'image'">
            <img :src="lightbox.url" :alt="lightbox.name" class="max-h-full max-w-full select-none object-contain" data-lb-img draggable="false"
                 @mousedown="lbDragStart($event)" @dblclick="lbZoomReset()"
                 :style="'transform: translate(' + lbPanX + 'px,' + lbPanY + 'px) scale(' + lbZoom + '); cursor: ' + (lbZoom > 1 ? (lbDrag ? 'grabbing' : 'grab') : 'auto')" />
        </template>
        <template x-if="lightbox.kind === 'pdf'">
            <iframe :src="lightbox.url" class="h-full w-full rounded bg-white sm:w-[800px]"></iframe>
        </template>
    </div>
</div>
</div>{{-- /x-data --}}
@endif
</div>
