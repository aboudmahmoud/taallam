<?php

declare(strict_types=1);

namespace App\Modules\People\IdCards;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/**
 * The card's QR code (ZXing settings of the Kotlin renderer: error correction M, a one-module margin) as a black and
 * white PNG written directly, so no image extension is needed.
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

    /** A PNG of about $size pixels a side (whole pixels per module, one module of margin). */
    public static function png(string $payload, int $size = 400): string
    {
        $modules = self::modules($payload);
        $count = count($modules) + 2;
        $scale = max(1, intdiv($size, $count));
        $side = $count * $scale;
        $raw = '';
        for ($y = 0; $y < $side; $y++) {
            $my = intdiv($y, $scale) - 1;
            $bits = '';
            for ($x = 0; $x < $side; $x++) {
                $mx = intdiv($x, $scale) - 1;
                $dark = $my >= 0 && $my < $count - 2 && $mx >= 0 && $mx < $count - 2 && $modules[$my][$mx];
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

    public static function dataUri(string $payload, int $size = 400): string
    {
        return 'data:image/png;base64,'.base64_encode(self::png($payload, $size));
    }
}
