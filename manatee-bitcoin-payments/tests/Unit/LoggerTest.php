<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use ManateeBitcoinPayments\Service\ConfigService;
use ManateeBitcoinPayments\Service\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class LoggerTest extends TestCase
{
    public function testSensitiveKeysAreRedacted(): void
    {
        $logger = new Logger(new NullLogger(), $this->createMock(ConfigService::class));

        $redacted = $logger->redact([
            'apiKey' => 'secret',
            'Authorization' => 'Bearer token',
            'nested' => [
                'signature' => str_repeat('a', 64),
            ],
        ]);

        self::assertSame('***', $redacted['Authorization']);
        self::assertSame('***', $redacted['apiKey']);
        self::assertSame('***', $redacted['nested']['signature']);
    }

    public function testBearerValueIsRedacted(): void
    {
        $logger = new Logger(new NullLogger(), $this->createMock(ConfigService::class));

        self::assertSame('Bearer ***', $logger->redact('Bearer verylongtokenvalue'));
    }
}
