<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Smalot\PdfParser\Parser;

/**
 * 🚢 B/L PDF 에서 B/L 번호 읽기 (jin 2026-11-30 «B/L 번호만 들어가면 돼»).
 *
 * 선사가 전자로 발급한 B/L 은 글자가 들어 있는 PDF 라 OCR 없이 읽힌다(수출신고필증 리더와 같은 방식).
 * 실측(11-30, 선사당 1장 — ONE 초안 · 머스크 검토용 사본 · CIG RORO): 세 장 모두 번호가 ERP 에 손으로 적힌 값과 같았고
 *   B/L 의 차대번호 수(4·4·5)가 그 번호가 적힌 차 대수와 같았다. ssancarerp 에 적힌 번호 5,396대 중 이 세 선사가 약 93%.
 *
 * 번호 모양(smalot 추출 기준) — 「라벨 옆 값」으로는 못 읽는다(선사마다 글자 순서가 다르고 CIG 는 라벨이 배경 그림이다):
 *   ONE    `ONEY` + 12자                  ← 문서에 그대로 있다
 *   CIG    `CIGS` + 11~12자               ← 문서 첫 줄
 *   머스크  `MAEU`(SCAC) 와 9자리 숫자가 따로 ← `B/L: 123456789` 또는 `Booking No.` 다음 줄. 둘을 붙인다(jin «두 개를 합하면»)
 *   하파그  `HLCU` + 12자 · 유코 `EUKO` + 영문 4 + 숫자 7   ← 문서에 그대로 있다
 *   CMA    영문 3 + 숫자 7(`SEL…`)            ← 선사 코드가 안 붙는다. 문서에 「CMA CGM」이 있을 때만 번호로 본다
 *   HMM    영문 4 + 숫자 8(`SELE…`)           ← 문서엔 `B/L No. HDMU` 와 따로 찍힌다. 🔑 머스크처럼 **붙여서** `HDMUSELE…` 로 넣는다
 *                                               (jin 2026-11-30 확인 «HDMUSELE 가 맞대» — ERP 엔 `SELE…` 로만 적은 차가 더 많지만 그건 줄여 적은 것)
 *
 * 2차 실측(11-30, 선사 9곳 1장씩 — jin 이 모아 준 최종본): 글자가 있는 7장(CIG·CMA·유코·하파그·HMM·머스크·ONE) 전부
 *   읽은 번호 = 그 B/L 의 차대번호로 찾은 ERP 차에 적힌 번호. 에버그린·MSC 는 복합기 스캔본(글자 0)이라 못 읽는다(OCR 영역).
 *
 * 🔑 번호가 두 종류 이상 잡히면 고르지 않는다. 읽지 못하면 조용히 null — 업로드를 막지 않는다(사람이 넣던 종전과 같다).
 * 🔑 새 선사는 `CARRIERS` 에 한 줄 — 샘플 PDF 로 번호가 ERP 값과 같은지 확인한 뒤에 넣는다.
 * 🚫 선적일·항구·수하인은 읽지 않는다(선사별 편차가 크고 샘플이 초안이었다).
 */
class BlNumberReader
{
    public const MAX_BYTES = 20 * 1024 * 1024;

    /** 문서에 번호가 통째로 적히는 선사 — 이름 => 정규식 */
    private const CARRIERS = [
        'ONE' => '/\bONEY[A-Z0-9]{12}\b/',
        'CIG' => '/\bCIGS[A-Z0-9]{11,12}\b/',
        'MAERSK' => '/\bMAEU\d{9}\b/',
        'HAPAG' => '/\bHLCU[A-Z0-9]{12}\b/',
        'EUKOR' => '/\bEUKO[A-Z]{4}\d{7}\b/',
        'HMM' => '/\bHDMU[A-Z]{4}\d{8}\b/',
    ];

    /**
     * 번호에 선사 코드가 안 붙는 선사 — 문서에 그 선사 표시가 있을 때만 이 모양을 번호로 본다.
     * 이름 => [문서에 있어야 하는 표시, 번호 모양, 앞에 붙일 선사 코드]. 컨테이너 번호(영문 4 + 숫자 7)·차대번호(17자)와 겹치지 않는 모양만 넣는다.
     */
    private const MARKED = [
        'CMA' => ['/\bCMA\s+CGM\b/i', '/\b[A-Z]{3}\d{7}\b/', ''],
        'HMM' => ['/\bHDMU\b/', '/\b[A-Z]{4}\d{8}\b/', 'HDMU'],
    ];

    /** @return array{number:?string, numbers:list<string>, carrier:?string, compact:string}|null */
    public static function fromUpload(?UploadedFile $file): ?array
    {
        if (! $file || strtolower((string) $file->getClientOriginalExtension()) !== 'pdf' || $file->getSize() > self::MAX_BYTES) {
            return null;
        }
        try {
            $stream = method_exists($file, 'readStream') ? $file->readStream() : fopen($file->getRealPath(), 'rb');
            $bytes = is_resource($stream) ? stream_get_contents($stream) : false;
            if (is_resource($stream)) {
                fclose($stream);
            }

            return $bytes === false ? null : self::fromBytes($bytes);
        } catch (\Throwable $e) {
            Log::info('[bl-number] 읽기 실패', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /** @return array{number:?string, numbers:list<string>, carrier:?string, compact:string}|null */
    public static function fromBytes(string $bytes): ?array
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        try {
            $text = (new Parser)->parseContent($bytes)->getText();
        } catch (\Throwable $e) {
            Log::info('[bl-number] PDF 파싱 실패', ['error' => $e->getMessage()]);

            return null;
        }

        return self::fromText($text);
    }

    /** @return array{number:?string, numbers:list<string>, carrier:?string, compact:string}|null */
    public static function fromText(string $text): ?array
    {
        $found = [];
        foreach (self::CARRIERS as $carrier => $pattern) {
            if (preg_match_all($pattern, $text, $m)) {
                foreach ($m[0] as $n) {
                    $found[$n] = $carrier;
                }
            }
        }
        // 머스크 — 선사 코드(MAEU)와 숫자가 떨어져 있다. 코드가 문서에 있을 때만 숫자를 번호로 본다.
        if (! in_array('MAERSK', $found, true) && preg_match('/\bMAEU\b/', $text)) {
            $digits = [];
            if (preg_match_all('/\bB\/L\s*(?:No\.?)?\s*:\s*(\d{9})\b/i', $text, $m)) {
                $digits = $m[1];
            } elseif (preg_match_all('/Booking\s+No\.?\s*\R\s*(\d{9})\b/i', $text, $m)) {
                $digits = $m[1];
            }
            foreach (array_unique($digits) as $d) {
                $found['MAEU'.$d] = 'MAERSK';
            }
        }
        // 선사 코드가 번호에 안 붙는 선사 — 위에서 아무것도 못 찾았을 때만 본다(다른 선사 문서의 참조 번호를 집지 않게).
        if ($found === []) {
            foreach (self::MARKED as $carrier => [$mark, $pattern, $prefix]) {
                if (preg_match($mark, $text) && preg_match_all($pattern, $text, $m)) {
                    foreach (array_unique($m[0]) as $n) {
                        $found[$prefix.$n] = $carrier;
                    }
                }
            }
        }
        if ($found === []) {
            return null;   // B/L 이 아니거나 그림 PDF · 아직 규칙이 없는 선사 — 아무것도 하지 않는다
        }
        $numbers = array_keys($found);

        return [
            'number' => count($numbers) === 1 ? (string) $numbers[0] : null,
            'numbers' => array_map('strval', $numbers),
            'carrier' => count($numbers) === 1 ? $found[$numbers[0]] : null,
            'compact' => strtoupper((string) preg_replace('/\s+/u', '', $text)),
        ];
    }

    /**
     * 한 차 기준 판정 — 그 차의 차대번호가 B/L 에 있는가.
     * status: `match`(있다) · `other_vehicle`(없다 — 다른 차의 B/L 일 수 있다) · `no_vin`(이 차에 차대번호가 없어 못 봄)
     *
     * @return array{status:string, number:?string, carrier:?string}
     */
    public static function check(array $read, ?string $vin): array
    {
        $vin = strtoupper((string) preg_replace('/\s+/', '', (string) $vin));
        $status = strlen($vin) < 11 ? 'no_vin' : (str_contains($read['compact'], $vin) ? 'match' : 'other_vehicle');

        return ['status' => $status, 'number' => $read['number'], 'carrier' => $read['carrier']];
    }
}
