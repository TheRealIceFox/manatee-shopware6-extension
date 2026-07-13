<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Service;

class QrCode
{
    private const DATA_CODEWORDS_L = [
        1 => 19,
        2 => 34,
        3 => 55,
        4 => 80,
        5 => 108,
    ];

    private const ECC_CODEWORDS_L = [
        1 => 7,
        2 => 10,
        3 => 15,
        4 => 20,
        5 => 26,
    ];

    public static function svgDataUri(string $payload): string
    {
        $matrix = self::matrix($payload);
        if ($matrix === []) {
            return '';
        }

        $size = count($matrix);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . ($size + 8) . ' ' . ($size + 8) . '" role="img">';
        $svg .= '<rect width="100%" height="100%" fill="#fff"/>';
        $svg .= '<path fill="#111827" d="';

        for ($row = 0; $row < $size; $row++) {
            for ($col = 0; $col < $size; $col++) {
                if (!empty($matrix[$row][$col])) {
                    $svg .= 'M' . ($col + 4) . ',' . ($row + 4) . 'h1v1h-1z';
                }
            }
        }

        $svg .= '"/></svg>';

        return 'data:image/svg+xml;charset=UTF-8,' . rawurlencode($svg);
    }

    private static function matrix(string $payload): array
    {
        $unpackedBytes = unpack('C*', $payload);
        $bytes = is_array($unpackedBytes) ? array_values($unpackedBytes) : [];
        $version = self::selectVersion(count($bytes));
        if ($version === 0) {
            return [];
        }

        $dataCodewords = self::buildDataCodewords($bytes, self::DATA_CODEWORDS_L[$version]);
        $codewords = array_merge(
            $dataCodewords,
            self::reedSolomonRemainder($dataCodewords, self::ECC_CODEWORDS_L[$version])
        );

        $size = 21 + 4 * ($version - 1);
        $matrix = array_fill(0, $size, array_fill(0, $size, false));
        $reserved = array_fill(0, $size, array_fill(0, $size, false));

        self::drawFunctionPatterns($matrix, $reserved, $version);
        self::drawCodewords($matrix, $reserved, $codewords);
        self::drawFormatBits($matrix, $reserved);

        return $matrix;
    }

    private static function selectVersion(int $byteCount): int
    {
        foreach (self::DATA_CODEWORDS_L as $version => $capacity) {
            if ($byteCount <= $capacity - 2) {
                return $version;
            }
        }

        return 0;
    }

    private static function buildDataCodewords(array $bytes, int $capacity): array
    {
        $bits = [];
        self::appendBits($bits, 0b0100, 4);
        self::appendBits($bits, count($bytes), 8);

        foreach ($bytes as $byte) {
            self::appendBits($bits, $byte, 8);
        }

        $maxBits = $capacity * 8;
        self::appendBits($bits, 0, min(4, $maxBits - count($bits)));
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }

        $codewords = [];
        for ($i = 0; $i < count($bits); $i += 8) {
            $value = 0;
            for ($j = 0; $j < 8; $j++) {
                $value = ($value << 1) | $bits[$i + $j];
            }
            $codewords[] = $value;
        }

        for ($pad = 0; count($codewords) < $capacity; $pad++) {
            $codewords[] = $pad % 2 === 0 ? 0xec : 0x11;
        }

        return $codewords;
    }

    private static function appendBits(array &$bits, int $value, int $length): void
    {
        for ($i = $length - 1; $i >= 0; $i--) {
            $bits[] = ($value >> $i) & 1;
        }
    }

    private static function reedSolomonRemainder(array $data, int $degree): array
    {
        $generator = self::reedSolomonGenerator($degree);
        $result = array_fill(0, $degree, 0);

        foreach ($data as $byte) {
            $factor = $byte ^ $result[0];
            array_shift($result);
            $result[] = 0;

            for ($i = 0; $i < $degree; $i++) {
                $result[$i] ^= self::gfMultiply($generator[$i], $factor);
            }
        }

        return $result;
    }

    private static function reedSolomonGenerator(int $degree): array
    {
        $result = [1];
        for ($i = 0; $i < $degree; $i++) {
            $next = array_fill(0, count($result) + 1, 0);
            foreach ($result as $j => $coef) {
                $next[$j] ^= self::gfMultiply($coef, self::gfPow(2, $i));
                $next[$j + 1] ^= $coef;
            }
            $result = $next;
        }

        array_shift($result);
        return $result;
    }

    private static function gfPow(int $value, int $power): int
    {
        $result = 1;
        for ($i = 0; $i < $power; $i++) {
            $result = self::gfMultiply($result, $value);
        }

        return $result;
    }

    private static function gfMultiply(int $x, int $y): int
    {
        $result = 0;
        while ($y > 0) {
            if (($y & 1) !== 0) {
                $result ^= $x;
            }
            $x <<= 1;
            if (($x & 0x100) !== 0) {
                $x ^= 0x11d;
            }
            $y >>= 1;
        }

        return $result & 0xff;
    }

    private static function drawFunctionPatterns(array &$matrix, array &$reserved, int $version): void
    {
        $size = count($matrix);
        self::drawFinder($matrix, $reserved, 0, 0);
        self::drawFinder($matrix, $reserved, $size - 7, 0);
        self::drawFinder($matrix, $reserved, 0, $size - 7);

        for ($i = 8; $i < $size - 8; $i++) {
            self::setFunction($matrix, $reserved, 6, $i, $i % 2 === 0);
            self::setFunction($matrix, $reserved, $i, 6, $i % 2 === 0);
        }

        if ($version >= 2) {
            $pos = 18 + 4 * ($version - 2);
            self::drawAlignment($matrix, $reserved, $pos, $pos);
        }

        self::setFunction($matrix, $reserved, $size - 8, 8, true);
        for ($i = 0; $i < 9; $i++) {
            if ($i !== 6) {
                $reserved[8][$i] = true;
                $reserved[$i][8] = true;
            }
        }
        for ($i = 0; $i < 8; $i++) {
            $reserved[$size - 1 - $i][8] = true;
            $reserved[8][$size - 1 - $i] = true;
        }
    }

    private static function drawFinder(array &$matrix, array &$reserved, int $left, int $top): void
    {
        for ($row = -1; $row <= 7; $row++) {
            for ($col = -1; $col <= 7; $col++) {
                $r = $top + $row;
                $c = $left + $col;
                if ($r < 0 || $c < 0 || $r >= count($matrix) || $c >= count($matrix)) {
                    continue;
                }
                $dark = ($row >= 0 && $row <= 6 && $col >= 0 && $col <= 6)
                    && ($row === 0 || $row === 6 || $col === 0 || $col === 6 || ($row >= 2 && $row <= 4 && $col >= 2 && $col <= 4));
                self::setFunction($matrix, $reserved, $r, $c, $dark);
            }
        }
    }

    private static function drawAlignment(array &$matrix, array &$reserved, int $centerRow, int $centerCol): void
    {
        for ($row = -2; $row <= 2; $row++) {
            for ($col = -2; $col <= 2; $col++) {
                self::setFunction($matrix, $reserved, $centerRow + $row, $centerCol + $col, max(abs($row), abs($col)) !== 1);
            }
        }
    }

    private static function setFunction(array &$matrix, array &$reserved, int $row, int $col, bool $dark): void
    {
        $matrix[$row][$col] = $dark;
        $reserved[$row][$col] = true;
    }

    private static function drawCodewords(array &$matrix, array $reserved, array $codewords): void
    {
        $bits = [];
        foreach ($codewords as $codeword) {
            self::appendBits($bits, $codeword, 8);
        }

        $size = count($matrix);
        $bitIndex = 0;
        $upward = true;

        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right--;
            }
            for ($vert = 0; $vert < $size; $vert++) {
                $row = $upward ? $size - 1 - $vert : $vert;
                for ($j = 0; $j < 2; $j++) {
                    $col = $right - $j;
                    if ($reserved[$row][$col]) {
                        continue;
                    }
                    $dark = $bitIndex < count($bits) && $bits[$bitIndex] === 1;
                    if (($row + $col) % 2 === 0) {
                        $dark = !$dark;
                    }
                    $matrix[$row][$col] = $dark;
                    $bitIndex++;
                }
            }
            $upward = !$upward;
        }
    }

    private static function drawFormatBits(array &$matrix, array &$reserved): void
    {
        $size = count($matrix);
        $format = self::formatBits();

        for ($i = 0; $i <= 5; $i++) {
            self::setFunction($matrix, $reserved, 8, $i, self::bit($format, $i));
        }
        self::setFunction($matrix, $reserved, 8, 7, self::bit($format, 6));
        self::setFunction($matrix, $reserved, 8, 8, self::bit($format, 7));
        self::setFunction($matrix, $reserved, 7, 8, self::bit($format, 8));
        for ($i = 9; $i < 15; $i++) {
            self::setFunction($matrix, $reserved, 14 - $i, 8, self::bit($format, $i));
        }

        for ($i = 0; $i < 8; $i++) {
            self::setFunction($matrix, $reserved, $size - 1 - $i, 8, self::bit($format, $i));
        }
        for ($i = 8; $i < 15; $i++) {
            self::setFunction($matrix, $reserved, 8, $size - 15 + $i, self::bit($format, $i));
        }
    }

    private static function formatBits(): int
    {
        $data = 0b01000;
        $bits = $data << 10;
        $generator = 0b10100110111;

        for ($i = 14; $i >= 10; $i--) {
            if (($bits & (1 << $i)) !== 0) {
                $bits ^= $generator << ($i - 10);
            }
        }

        return (($data << 10) | $bits) ^ 0b101010000010010;
    }

    private static function bit(int $value, int $index): bool
    {
        return (($value >> $index) & 1) !== 0;
    }
}
