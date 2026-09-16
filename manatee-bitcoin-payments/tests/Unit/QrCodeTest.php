<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use chillerlan\QRCode\QRCode as IndependentQrDecoder;
use ManateeBitcoinPayments\Service\QrCode;
use PHPUnit\Framework\TestCase;

class QrCodeTest extends TestCase
{
    public function testSvgDataUriIsGeneratedForBitcoinUri(): void
    {
        $dataUri = QrCode::svgDataUri('bitcoin:n2f2XtQjNQeVpESV2HBSFHo1Ga39hc3Vqr?amount=0.00036344');

        self::assertStringStartsWith('data:image/svg+xml;base64,', $dataUri);
        self::assertStringContainsString('<svg', base64_decode(substr($dataUri, strlen('data:image/svg+xml;base64,')), true));
    }

    public function testGeneratedQrCodeCanBeDecodedByIndependentReader(): void
    {
        $payload = 'bitcoin:n2f2XtQjNQeVpESV2HBSFHo1Ga39hc3Vqr?amount=0.00036344';
        $png = $this->renderSvgModulesAsPng(QrCode::svgDataUri($payload));

        try {
            self::assertSame($payload, (string) (new IndependentQrDecoder())->readFromBlob($png['blob']));
        } finally {
            imagedestroy($png['image']);
        }
    }

    public function testSvgDataUriIsGeneratedForMoneroUri(): void
    {
        $payload = 'monero:' . str_repeat('A', 95) . '?tx_amount=18446744.073709551615';

        self::assertStringStartsWith('data:image/svg+xml;base64,', QrCode::svgDataUri($payload));
    }

    /** @return array{image: \GdImage, blob: string} */
    private function renderSvgModulesAsPng(string $dataUri): array
    {
        $svg = base64_decode(substr($dataUri, strlen('data:image/svg+xml;base64,')), true);
        self::assertIsString($svg);
        self::assertMatchesRegularExpression('/viewBox="0 0 (\d+) (\d+)"/', $svg);
        preg_match('/viewBox="0 0 (\d+) (\d+)"/', $svg, $sizeMatch);
        preg_match_all('/M(\d+) (\d+) h1 v1 h-1Z/', $svg, $modules, PREG_SET_ORDER);

        $scale = 8;
        $size = (int) $sizeMatch[1];
        $image = imagecreatetruecolor($size * $scale, $size * $scale);
        $white = imagecolorallocate($image, 255, 255, 255);
        $black = imagecolorallocate($image, 17, 24, 39);
        imagefill($image, 0, 0, $white);

        foreach ($modules as $module) {
            $x = (int) $module[1] * $scale;
            $y = (int) $module[2] * $scale;
            imagefilledrectangle($image, $x, $y, $x + $scale - 1, $y + $scale - 1, $black);
        }

        ob_start();
        imagepng($image);
        $blob = ob_get_clean();

        self::assertIsString($blob);

        return ['image' => $image, 'blob' => $blob];
    }
}
