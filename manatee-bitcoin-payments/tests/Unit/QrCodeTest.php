<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use ManateeBitcoinPayments\Service\QrCode;
use PHPUnit\Framework\TestCase;

class QrCodeTest extends TestCase
{
    public function testSvgDataUriIsGeneratedForBitcoinUri(): void
    {
        $dataUri = QrCode::svgDataUri('bitcoin:n2f2XtQjNQeVpESV2HBSFHo1Ga39hc3Vqr?amount=0.00036344');

        self::assertStringStartsWith('data:image/svg+xml;charset=UTF-8,', $dataUri);
        self::assertStringContainsString('%3Csvg', $dataUri);
    }
}
