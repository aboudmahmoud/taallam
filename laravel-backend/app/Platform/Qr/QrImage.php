<?php

declare(strict_types=1);

namespace App\Platform\Qr;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/**
 * A QR code (ZXing settings of the Kotlin renderers: error correction M) as a black and white PNG written directly, so no
 * image extension is needed. Used by student ID cards and exam bubble sheets.
 */
final class QrImage
{
    /** @return list<list<bool>> rows of dark modules, without the margin */
    public static function modules(string $payload): array
    {
        $matrix = Encoder::encode($payload, ErrorCorrectionLevel::M())->getMatrix();
        $rows = [];
        for ($y = 0; $y < $matrix->getHeight(); $y++) {
            $row = [];
            for ($x = 0; $x < $matrix->getWidth(); $x++) {
                $row[] = $matrix->get($x, $y) === 1;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * A PNG with whole pixels per module and `$margin` modules of quiet zone: about `$size` pixels a side, or exactly
     * `$modulePx` pixels per module when given.
     */
    public static function png(string $payload, int $size = 400, int $margin = 1, ?int $modulePx = null): string
    {
        $modules = self::modules($payload);
        $n = count($modules);
        $count = $n + 2 * $margin;
        $scale = $modulePx ?? max(1, intdiv($size, $count));
        $side = $count * $scale;
        $raw = '';
        for ($y = 0; $y < $side; $y++) {
            $my = intdiv($y, $scale) - $margin;
            $bits = '';
            for ($x = 0; $x < $side; $x++) {
                $mx = intdiv($x, $scale) - $margin;
                $dark = $my >= 0 && $my < $n && $mx >= 0 && $mx < $n && $modules[$my][$mx];
                $bits .= $dark ? '0' : '1'; // 1-bit grayscale: 0 is black
            }
            $bits = str_pad($bits, (int) ceil($side / 8) * 8, '1');
            $raw .= "\0".implode('', array_map(static fn (string $byte): string => chr((int) bindec($byte)), str_split($bits, 8)));
        }
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $side, $side, 1, 0, 0, 0, 0))
            .$chunk('IDAT', (string) gzcompress($raw, 9))
            .$chunk('IEND', '');
    }

    public static function dataUri(string $payload, int $size = 400, int $margin = 1, ?int $modulePx = null): string
    {
        return 'data:image/png;base64,'.base64_encode(self::png($payload, $size, $margin, $modulePx));
    }
}
