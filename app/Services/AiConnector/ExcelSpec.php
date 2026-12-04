<?php

namespace App\Services\AiConnector;

/**
 * 📊 AI 가 엑셀을 만들 때 따를 「우리 양식」 (jin 2026-12-04 «요청하는 건 전부 다를 수 있다 … 양식만 우리 쪽에 맞춰 주자»).
 *
 * ERP 가 내려 주는 엑셀(`VehicleExportService` — 차량목록)과 같은 모양을 말로 적은 것이다:
 * 머리글 = 굵게 · 가운데 · 배경 E8E5F5 · 첫 행 고정 / 숫자 `#,##0` / 날짜는 `YYYY-MM-DD` 글자 / 열 너비 자동 / 한글 시트 이름 / `이름_YYYYMMDD_HHMMSS.xlsx`.
 * 🚫 서식 값을 여기와 `VehicleExportService` 에서 따로 바꾸지 않는다 — ERP 엑셀 서식을 바꾸면 여기도 같이 고친다.
 * AI 앱이 따르는 「요청」이라 글꼴까지 똑같다는 보장은 없다(파일은 AI 쪽에서 만든다).
 */
class ExcelSpec
{
    public const STYLE = [
        'header_row' => ['bold' => true, 'horizontal_align' => 'center', 'fill_rgb' => 'E8E5F5', 'font_color' => '000000'],
        'freeze_panes' => 'A2',
        'number_format' => '#,##0',
        'date_format' => 'YYYY-MM-DD (날짜 서식이 아니라 그 글자 그대로 넣는다)',
        'empty_value' => '빈칸(0 · - · null 같은 글자를 넣지 않는다)',
        'column_width' => '내용에 맞춰 자동',
        'font' => '기본 글꼴 그대로(크기 11) — 머리글 말고는 굵게 · 색 · 테두리를 넣지 않는다',
        'extras_forbidden' => '제목 줄 · 합계 줄 · 병합 · 표 스타일 · 조건부 서식 · 차트 · 메모 시트를 덧붙이지 않는다. 1행이 머리글, 2행부터 데이터.',
        'text_cells' => '글자 칸은 텍스트로 넣는다(= + - @ 로 시작해도 수식이 되지 않게).',
    ];

    /**
     * @param  array<int, array{0:string, 1:string, 2:string, 3?:array<string,string>}>  $columns  [데이터 키, 머리글, 종류(text|num|date|bool), (선택) 값 → 표시 글자]
     */
    public static function sheet(string $sheetTitle, string $filePrefix, string $rowsKey, array $columns): array
    {
        return [
            'instruction' => '사용자가 이 자료를 엑셀(xlsx)로 달라고 하면 아래 양식을 그대로 따르세요. 열의 순서 · 머리글 글자 · 서식을 바꾸거나 열을 더하지 마세요. 사용자가 일부 열만 원하면 그 열만 같은 순서로 넣습니다.',
            'file_name' => $filePrefix.'_YYYYMMDD_HHMMSS.xlsx (만든 시각)',
            'sheet_title' => $sheetTitle,
            'rows_from' => $rowsKey,
            'columns' => array_map(fn ($c) => array_filter([
                'key' => $c[0], 'header' => $c[1], 'type' => $c[2],
                'show_as' => $c[3] ?? null,
            ], fn ($v) => $v !== null), $columns),
            'style' => self::STYLE,
        ];
    }

    public const RISK = ['none' => '', 'safe' => '안전', 'grace' => '결제대기', 'caution' => '주의', 'danger' => '위험', 'critical' => '긴급'];

    public const YES = ['true' => 'Y', 'false' => ''];
}
