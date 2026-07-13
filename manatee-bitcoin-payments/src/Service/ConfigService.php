<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Service;

use Shopware\Core\System\SystemConfig\SystemConfigService;

class ConfigService
{
    private const DOMAIN = 'ManateeBitcoinPayments.config.';
    private const ALLOWED_STATES = [
        'open',
        'in_progress',
        'paid',
        'paid_partially',
        'cancelled',
        'failed',
        'refunded',
        'refunded_partially',
        'reminded',
        'authorized',
        'chargeback',
    ];

    public function __construct(private readonly SystemConfigService $systemConfigService)
    {
    }

    public function isEnabled(?string $salesChannelId = null): bool
    {
        return $this->getBool('enabled', true, $salesChannelId);
    }

    public function getApiBaseUrl(?string $salesChannelId = null): string
    {
        $url = rtrim($this->getString('apiBaseUrl', 'https://api.manatee-api.io', $salesChannelId), '/');
        $parts = parse_url($url);

        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || !in_array($parts['scheme'], ['http', 'https'], true)) {
            return 'https://api.manatee-api.io';
        }

        return $url;
    }

    public function getApiKey(?string $salesChannelId = null): string
    {
        return $this->getString('apiKey', '', $salesChannelId);
    }

    public function getWebhookSecret(?string $salesChannelId = null): string
    {
        return $this->getString('webhookSecret', '', $salesChannelId);
    }

    public function getConfirmationsRequired(?string $salesChannelId = null): int
    {
        return min(6, max(1, $this->getInt('confirmationsRequired', 3, $salesChannelId)));
    }

    public function getPaymentExpiryMinutes(?string $salesChannelId = null): int
    {
        return min(1440, max(5, $this->getInt('paymentExpiryMinutes', 30, $salesChannelId)));
    }

    public function isDebugLoggingEnabled(?string $salesChannelId = null): bool
    {
        return $this->getBool('debugLogging', false, $salesChannelId);
    }

    public function getEnvironmentMode(?string $salesChannelId = null): string
    {
        $value = $this->getString('environmentMode', '', $salesChannelId);
        if (in_array($value, ['test', 'live'], true)) {
            return $value;
        }

        return $this->isLegacyTestMode($salesChannelId) ? 'test' : 'live';
    }

    public function isTestMode(?string $salesChannelId = null): bool
    {
        return $this->getEnvironmentMode($salesChannelId) === 'test';
    }

    public function getDetectedTransactionState(?string $salesChannelId = null): string
    {
        return $this->getState('detectedTransactionState', 'in_progress', $salesChannelId);
    }

    public function getConfirmedTransactionState(?string $salesChannelId = null): string
    {
        return $this->getState('confirmedTransactionState', 'paid', $salesChannelId);
    }

    public function getExpiredTransactionState(?string $salesChannelId = null): string
    {
        return $this->getState('expiredTransactionState', 'cancelled', $salesChannelId);
    }

    public function getFailedTransactionState(?string $salesChannelId = null): string
    {
        return $this->getState('failedTransactionState', 'failed', $salesChannelId);
    }

    private function getString(string $key, string $default, ?string $salesChannelId): string
    {
        $value = $this->systemConfigService->get(self::DOMAIN . $key, $salesChannelId);
        return is_scalar($value) ? trim((string) $value) : $default;
    }

    private function getInt(string $key, int $default, ?string $salesChannelId): int
    {
        $value = $this->systemConfigService->get(self::DOMAIN . $key, $salesChannelId);
        return is_numeric($value) ? (int) $value : $default;
    }

    private function getBool(string $key, bool $default, ?string $salesChannelId): bool
    {
        $value = $this->systemConfigService->get(self::DOMAIN . $key, $salesChannelId);
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        }

        if (is_numeric($value)) {
            return (bool) $value;
        }

        return $default;
    }

    private function isLegacyTestMode(?string $salesChannelId): bool
    {
        return $this->getBool('testMode', true, $salesChannelId);
    }

    private function getState(string $key, string $default, ?string $salesChannelId): string
    {
        $value = $this->getString($key, $default, $salesChannelId);
        return in_array($value, self::ALLOWED_STATES, true) ? $value : $default;
    }
}
