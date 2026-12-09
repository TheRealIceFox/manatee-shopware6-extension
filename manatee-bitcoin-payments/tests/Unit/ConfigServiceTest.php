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

    public function testInvalidApiBaseUrlIsRejected(): void
    {
        $service = new ConfigService($this->systemConfig([
            'ManateeBitcoinPayments.config.apiBaseUrl' => 'javascript:alert(1)',
        ]));

        $this->expectException(\RuntimeException::class);
        $service->getApiBaseUrl();
    }

    public function testLiveApiBaseUrlMustUseHttps(): void
    {
        $service = new ConfigService($this->systemConfig([
            'ManateeBitcoinPayments.config.apiBaseUrl' => 'http://api.example.test',
            'ManateeBitcoinPayments.config.environmentMode' => 'live',
        ]));

        $this->expectException(\RuntimeException::class);
        $service->getApiBaseUrl();
    }

    public function testTestApiBaseUrlAllowsLocalHttp(): void
    {
        $service = new ConfigService($this->systemConfig([
            'ManateeBitcoinPayments.config.apiBaseUrl' => 'http://127.0.0.1:8080/',
            'ManateeBitcoinPayments.config.environmentMode' => 'test',
        ]));

        self::assertSame('http://127.0.0.1:8080', $service->getApiBaseUrl());
    }

    public function testTestApiBaseUrlRejectsHostnamesPretendingToBeLoopback(): void
    {
        foreach (['127.attacker.example', '127.0.0.1.attacker.example', '127.0.0.999'] as $host) {
            $accepted = false;
            try {
                ConfigService::normalizeApiBaseUrl('http://' . $host . ':8080', true);
                $accepted = true;
            } catch (\RuntimeException) {
                // Only numeric loopback addresses may use local HTTP.
            }
            self::assertFalse($accepted, 'HTTP hostname was accepted: ' . $host);
        }
    }

    public function testTestApiBaseUrlAllowsDockerHostHttp(): void
    {
        $service = new ConfigService($this->systemConfig([
            'ManateeBitcoinPayments.config.apiBaseUrl' => 'http://host.docker.internal:8080/',
            'ManateeBitcoinPayments.config.environmentMode' => 'test',
        ]));

        self::assertSame('http://host.docker.internal:8080', $service->getApiBaseUrl());
    }

    public function testLiveApiBaseUrlRejectsDockerHostHttp(): void
    {
        $service = new ConfigService($this->systemConfig([
            'ManateeBitcoinPayments.config.apiBaseUrl' => 'http://host.docker.internal:8080',
            'ManateeBitcoinPayments.config.environmentMode' => 'live',
        ]));

        $this->expectException(\RuntimeException::class);
        $service->getApiBaseUrl();
    }

    public function testPaymentConfigurationRequiresWebhookSecret(): void
    {
        $service = new ConfigService($this->systemConfig([
            'ManateeBitcoinPayments.config.apiBaseUrl' => 'https://api.example.test',
            'ManateeBitcoinPayments.config.apiKey' => 'api-key',
            'ManateeBitcoinPayments.config.environmentMode' => 'live',
        ]));

        $this->expectException(\RuntimeException::class);
        $service->assertPaymentConfiguration();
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

    public function testXmrUsesDedicatedCredentialsAndStagenetByDefault(): void
    {
        $service = new ConfigService($this->systemConfig([
            'ManateeBitcoinPayments.config.apiBaseUrl' => 'https://api.example.test',
            'ManateeBitcoinPayments.config.xmrApiBaseUrl' => 'https://xmr.example.test',
            'ManateeBitcoinPayments.config.xmrApiKey' => 'xmr-key',
            'ManateeBitcoinPayments.config.xmrWebhookSecret' => 'xmr-secret',
        ]));

        self::assertSame('stagenet', $service->getXmrEnvironmentMode());
        self::assertSame('https://xmr.example.test', $service->getApiBaseUrl(null, 'xmr'));
        self::assertSame('xmr-key', $service->getApiKey(null, 'xmr'));
        self::assertSame('xmr-secret', $service->getWebhookSecret(null, 'xmr'));
        self::assertSame(10, $service->getConfirmationsRequired(null, 'xmr'));
    }

    public function testXmrMainnetRequiresAnExplicitNetworkSelection(): void
    {
        $service = new ConfigService($this->systemConfig([
            'ManateeBitcoinPayments.config.xmrEnvironmentMode' => 'mainnet',
        ]));

        self::assertSame('mainnet', $service->getXmrEnvironmentMode());
    }

    private function systemConfig(array $values): SystemConfigService
    {
        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('get')->willReturnCallback(static fn (string $key, ?string $salesChannelId = null) => $values[$key] ?? null);

        return $systemConfig;
    }
}
