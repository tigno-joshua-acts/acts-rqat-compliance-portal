<?php
declare(strict_types=1);

namespace App\Security;

use InvalidArgumentException;

/**
 * Pure-PHP offline QR Code SVG renderer (Byte mode, Error Correction Level L, Mask 0, Versions 1-6).
 */
final class QrSvgRenderer
{
    /** @var array<int, array{size: int, data_bytes: int, ec_bytes: int, align: list<int>}> */
    private const VERSIONS = [
        1 => ['size' => 21, 'data_bytes' => 19, 'ec_bytes' => 7, 'align' => []],
        2 => ['size' => 25, 'data_bytes' => 34, 'ec_bytes' => 10, 'align' => [6, 18]],
        3 => ['size' => 29, 'data_bytes' => 55, 'ec_bytes' => 15, 'align' => [6, 22]],
        4 => ['size' => 33, 'data_bytes' => 80, 'ec_bytes' => 20, 'align' => [6, 26]],
        5 => ['size' => 37, 'data_bytes' => 108, 'ec_bytes' => 26, 'align' => [6, 30]],
    ];

    private const FORMAT_MASK0_LEVEL_L = 0x77C4;

    public static function render(string $payload, int $modulePx = 5, int $quietModules = 4, string $ariaLabel = 'Authenticator QR Code'): string
    {
        $len = strlen($payload);
        $version = null;
        foreach (self::VERSIONS as $v => $spec) {
            if (($len + 2) <= $spec['data_bytes']) {
                $version = $v;
                break;
            }
        }
        if ($version === null) {
            throw new InvalidArgumentException('QR payload exceeds Version 6 capacity.');
        }

        $spec = self::VERSIONS[$version];
        $size = $spec['size'];
        $matrix = array_fill(0, $size, array_fill(0, $size, -1));
        $reserved = array_fill(0, $size, array_fill(0, $size, false));

        self::placeFinder($matrix, $reserved, 0, 0);
        self::placeFinder($matrix, $reserved, 0, $size - 7);
        self::placeFinder($matrix, $reserved, $size - 7, 0);
        self::placeTiming($matrix, $reserved, $size);
        if ($spec['align'] !== []) {
            $pos = $spec['align'][1];
            self::placeAlignment($matrix, $reserved, $pos, $pos);
        }
        self::reserveFormat($matrix, $reserved, $size);

        $dataCodewords = self::encodeData($payload, $spec['data_bytes']);
        $ecCodewords = self::reedSolomon($dataCodewords, $spec['ec_bytes']);
        $allCodewords = array_merge($dataCodewords, $ecCodewords);
        $bits = [];
        foreach ($allCodewords as $cw) {
            for ($b = 7; $b >= 0; $b--) {
                $bits[] = ($cw >> $b) & 1;
            }
        }

        $bitIdx = 0;
        $bitTotal = count($bits);
        $up = true;
        for ($col = $size - 1; $col > 0; $col -= 2) {
            if ($col === 6) {
                $col--;
            }
            for ($i = 0; $i < $size; $i++) {
                $row = $up ? ($size - 1 - $i) : $i;
                for ($cOffset = 0; $cOffset < 2; $cOffset++) {
                    $c = $col - $cOffset;
                    if ($reserved[$row][$c]) {
                        continue;
                    }
                    $bit = $bitIdx < $bitTotal ? $bits[$bitIdx++] : 0;
                    $matrix[$row][$c] = (($row + $c) % 2 === 0) ? ($bit ^ 1) : $bit;
                }
            }
            $up = !$up;
        }

        self::writeFormat($matrix, $size, self::FORMAT_MASK0_LEVEL_L);

        $totalSize = ($size + 2 * $quietModules) * $modulePx;
        $pathParts = [];
        for ($r = 0; $r < $size; $r++) {
            for ($c = 0; $c < $size; $c++) {
                if ($matrix[$r][$c] === 1) {
                    $x = ($c + $quietModules) * $modulePx;
                    $y = ($r + $quietModules) * $modulePx;
                    $pathParts[] = "M{$x},{$y}h{$modulePx}v{$modulePx}h-{$modulePx}z";
                }
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $totalSize . ' ' . $totalSize . '" width="' . $totalSize . '" height="' . $totalSize . '" role="img" aria-label="' . htmlspecialchars($ariaLabel, ENT_QUOTES, 'UTF-8') . '">'
            . '<rect width="100%" height="100%" fill="#ffffff"/>'
            . '<path fill="#0f172a" d="' . implode('', $pathParts) . '"/>'
            . '</svg>';
    }

    /**
     * @param list<list<int>> $matrix
     * @param list<list<bool>> $reserved
     */
    private static function placeFinder(array &$matrix, array &$reserved, int $top, int $left): void
    {
        $size = count($matrix);
        for ($r = -1; $r <= 7; $r++) {
            for ($c = -1; $c <= 7; $c++) {
                $rr = $top + $r;
                $cc = $left + $c;
                if ($rr < 0 || $rr >= $size || $cc < 0 || $cc >= $size) {
                    continue;
                }
                $isDark = ($r >= 0 && $r <= 6 && $c >= 0 && $c <= 6)
                    && ($r === 0 || $r === 6 || $c === 0 || $c === 6 || ($r >= 2 && $r <= 4 && $c >= 2 && $c <= 4));
                $matrix[$rr][$cc] = $isDark ? 1 : 0;
                $reserved[$rr][$cc] = true;
            }
        }
    }

    /**
     * @param list<list<int>> $matrix
     * @param list<list<bool>> $reserved
     */
    private static function placeTiming(array &$matrix, array &$reserved, int $size): void
    {
        for ($i = 8; $i < $size - 8; $i++) {
            $bit = ($i % 2 === 0) ? 1 : 0;
            $matrix[6][$i] = $bit;
            $reserved[6][$i] = true;
            $matrix[$i][6] = $bit;
            $reserved[$i][6] = true;
        }
        $matrix[$size - 8][8] = 1;
        $reserved[$size - 8][8] = true;
    }

    /**
     * @param list<list<int>> $matrix
     * @param list<list<bool>> $reserved
     */
    private static function placeAlignment(array &$matrix, array &$reserved, int $centerR, int $centerC): void
    {
        for ($r = -2; $r <= 2; $r++) {
            for ($c = -2; $c <= 2; $c++) {
                $isDark = ($r === -2 || $r === 2 || $c === -2 || $c === 2 || ($r === 0 && $c === 0));
                $matrix[$centerR + $r][$centerC + $c] = $isDark ? 1 : 0;
                $reserved[$centerR + $r][$centerC + $c] = true;
            }
        }
    }

    /**
     * @param list<list<int>> $matrix
     * @param list<list<bool>> $reserved
     */
    private static function reserveFormat(array &$matrix, array &$reserved, int $size): void
    {
        for ($i = 0; $i < 9; $i++) {
            $reserved[8][$i] = true;
            $reserved[$i][8] = true;
        }
        for ($i = $size - 8; $i < $size; $i++) {
            $reserved[8][$i] = true;
            $reserved[$i][8] = true;
        }
    }

    /**
     * @param list<list<int>> $matrix
     */
    private static function writeFormat(array &$matrix, int $size, int $fmt): void
    {
        $coords1 = [[8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8], [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8]];
        for ($i = 0; $i < 15; $i++) {
            $bit = ($fmt >> (14 - $i)) & 1;
            [$r1, $c1] = $coords1[$i];
            $matrix[$r1][$c1] = $bit;
            if ($i < 7) {
                $matrix[$size - 1 - $i][8] = $bit;
            } else {
                $matrix[8][$size - 15 + $i] = $bit;
            }
        }
    }

    /**
     * @return list<int>
     */
    private static function encodeData(string $payload, int $dataBytes): array
    {
        $bits = '0100' . str_pad(decbin(strlen($payload)), 8, '0', STR_PAD_LEFT);
        $len = strlen($payload);
        for ($i = 0; $i < $len; $i++) {
            $bits .= str_pad(decbin(ord($payload[$i])), 8, '0', STR_PAD_LEFT);
        }
        $maxBits = $dataBytes * 8;
        $bits .= str_repeat('0', min(4, $maxBits - strlen($bits)));
        while (strlen($bits) % 8 !== 0) {
            $bits .= '0';
        }
        $cw = [];
        foreach (str_split($bits, 8) as $byte) {
            $cw[] = (int) bindec($byte);
        }
        $pad = [0xEC, 0x11];
        $pIdx = 0;
        while (count($cw) < $dataBytes) {
            $cw[] = $pad[$pIdx % 2];
            $pIdx++;
        }
        return $cw;
    }

    /**
     * @param list<int> $data
     * @return list<int>
     */
    private static function reedSolomon(array $data, int $ecCount): array
    {
        $exp = array_fill(0, 512, 0);
        $log = array_fill(0, 256, 0);
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $x;
            $log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
        for ($i = 255; $i < 512; $i++) {
            $exp[$i] = $exp[$i - 255];
        }

        $gen = [1];
        for ($i = 0; $i < $ecCount; $i++) {
            $next = array_fill(0, count($gen) + 1, 0);
            $factor = $exp[$i];
            foreach ($gen as $j => $gVal) {
                $next[$j] ^= $gVal;
                $next[$j + 1] ^= ($gVal === 0) ? 0 : $exp[$log[$gVal] + $log[$factor]];
            }
            $gen = $next;
        }

        $msg = array_merge($data, array_fill(0, $ecCount, 0));
        $dataLen = count($data);
        for ($i = 0; $i < $dataLen; $i++) {
            $coef = $msg[$i];
            if ($coef === 0) {
                continue;
            }
            for ($j = 0; $j <= $ecCount; $j++) {
                if ($gen[$j] !== 0) {
                    $msg[$i + $j] ^= $exp[$log[$gen[$j]] + $log[$coef]];
                }
            }
        }
        return array_slice($msg, $dataLen);
    }
}
