<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * 🪟 모달·옆 창을 닫는 단추는 공용 부품 `<x-erp.modal-close>` 로 그린다 (jin 2026-12-02
 *   «모달 자체를 닫는 x 는 누르기 편한 크기였으면 — 공통 부품으로»).
 *   화면마다 글자 ×·✕·작은 아이콘으로 제각각이던 26곳을 하나로 모았다. 손으로 다시 그리면 여기서 빨개진다.
 *   줄 안의 「이 항목 지우기」 × 는 대상이 아니다(동작 이름이 remove… 다).
 */
class ModalCloseButtonTest extends TestCase
{
    public function test_the_shared_close_button_is_big_enough_and_passes_the_action_through(): void
    {
        $html = Blade::render('<x-erp.modal-close wire:click="closeBatch" data-x />');

        $this->assertStringContainsString('wire:click="closeBatch"', $html);
        $this->assertStringContainsString('data-x', $html);
        $this->assertStringContainsString('data-modal-close', $html);
        $this->assertStringContainsString('type="button"', $html);
        $this->assertMatchesRegularExpression('/class="[^"]*\bh-10\b[^"]*\bw-10\b/', $html, '누르는 자리 40×40');
        $this->assertStringContainsString('aria-label="'.__('common.close').'"', $html);

        $alpine = Blade::render('<x-erp.modal-close @click="attemptClose()" />');
        $this->assertStringContainsString('@click="attemptClose()"', $alpine);
    }

    public function test_close_buttons_are_not_hand_drawn_in_the_views(): void
    {
        $close = '(?:close\w*|cancelReplace|attemptClose\(\)|\$set\(\'show\w+\', false\))';
        $action = '(?:wire:click|@click)="'.$close.'"';
        $patterns = [
            '글자 ×' => '/<button\b[^>]*'.$action.'[^>]*>\s*(?:&times;|×|✕)\s*<\/button>/u',
            '아이콘 ×' => '/<button\b[^>]*'.$action.'[^>]*>\s*<svg[^>]*>\s*<path[^>]*d="M6 18L18 6M6 6l12 12"/u',
        ];

        $bad = [];
        $used = 0;
        foreach (File::allFiles(resource_path('views')) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php') || $file->getFilename() === 'modal-close.blade.php') {
                continue;
            }
            $src = $file->getContents();
            $used += substr_count($src, '<x-erp.modal-close');
            foreach ($patterns as $name => $re) {
                if (preg_match($re, $src, $m, PREG_OFFSET_CAPTURE)) {
                    $bad[] = $file->getRelativePathname().':'.(substr_count($src, "\n", 0, $m[0][1]) + 1).' ('.$name.')';
                }
            }
        }

        $this->assertSame([], $bad, '닫기 단추는 <x-erp.modal-close wire:click="…" /> 로 그린다');
        $this->assertGreaterThanOrEqual(26, $used, '공용 닫기 단추를 쓰는 곳이 줄었다 — 손으로 다시 그린 곳이 있는지 본다');
    }
}
