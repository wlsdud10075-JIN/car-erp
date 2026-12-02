{{-- 🪟 모달·옆 창 닫기 단추 — 공용 (jin 2026-12-02 «모달 자체를 닫는 x 는 누르기 편한 크기였으면 — 공통 부품으로»).
     누르는 자리 40×40(폰 권장 크기). 화면마다 글자 ×·✕·작은 아이콘으로 제각각이던 것을 하나로 모았다.

     쓰는 법 — 닫는 동작만 넘긴다:
        <x-erp.modal-close wire:click="closeBatch" />
        <x-erp.modal-close @click="attemptClose()" />
     🚫 줄 안의 「이 항목 지우기」 × 에는 쓰지 않는다(그건 작아도 된다 — 닫기와 헷갈리지 않게 따로 둔다).
     ⚠️ class 는 `$attributes->class()` 로 합친다 — `{{ $attributes }}` 와 class="" 를 따로 찍으면 뒤엣것이 죽는다(SKILLS §8 #33).
     가드 = ModalCloseButtonTest (닫기 단추를 손으로 다시 그리면 빨개진다). --}}
@props(['label' => null])
<button type="button"
        {{ $attributes->class(['-my-1 -mr-1.5 flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 hover:text-gray-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-300']) }}
        aria-label="{{ $label ?? __('common.close') }}" title="{{ $label ?? __('common.close') }}" data-modal-close>
    <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
</button>
