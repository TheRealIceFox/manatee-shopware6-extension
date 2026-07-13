<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use ManateeBitcoinPayments\Service\ConfigService;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SystemConfig\SystemConfigService;

class ConfigServiceTest extends TestCase
{
    public function testApiBaseUrlIsValidatedAndTrimmed(): void
    {
        $service = new ConfigService($this->systemConfig([
            'ManateeBitcoinPayments.config.apiBaseUrl' => 'https://api.example.test/',
        ]));

        self::assertSame('https://api.example.test', $service->getApiBaseUrl());
    }

    public function testInvalidApiBaseUrlFallsBackToDefault(): void
    {
        $service = new ConfigService($this->systemConfig([
            'ManateeBitcoinPayments.config.apiBaseUrl' => 'javascript:alert(1)',
        ]));

        self::assertSame('https://api.manatee-api.io', $service->getApiBaseUrl());
    }

    public function testNumericConfigValuesAreClamped(): void
    {
        $service = new ConfigService($this->systemConfig([
            'ManateeBitcoinPayments.config.confirmationsRequired' => 99,
            'ManateeBitcoinPayments.config.paymentExpiryMinutes' => 1,
        ]));

        self::assertSame(6, $service->getConfirmationsRequired());
        self::assertSame(5, $service->getPaymentExpiryMinutes());
    }

    public function testEnvironmentModeFallsBackToLegacyTestMode(): void
    {
        $testService = new ConfigService($this->systemConfig([
            'ManateeBitcoinPayments.config.testMode' => true,
        ]));
        $liveService = new ConfigService($this->systemConfig([
            'ManateeBitcoinPayments.config.testMode' => false,
        ]));

        self::assertSame('test', $testService->getEnvironmentMode());
        self::assertSame('live', $liveService->getEnvironmentMode());
    }

    public function testInvalidStateFallsBackToDefault(): void
    {
        $service = new ConfigService($this->systemConfig([
            'ManateeBitcoinPayments.config.confirmedTransactionState' => 'not-a-state',
        ]));

        self::assertSame('paid', $service->getConfirmedTransactionState());
    }

    private function systemConfig(array $values): SystemConfigService
    {
        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('get')->willReturnCallback(static fn (string $key, ?string $salesChannelId = null) => $values[$key] ?? null);

        return $systemConfig;
    }
}
