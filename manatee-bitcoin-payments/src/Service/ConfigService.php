<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Service;

use RuntimeException;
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

    public function getApiBaseUrl(?string $salesChannelId = null, string $asset = PaymentAsset::BTC): string
    {
        $asset = PaymentAsset::normalize($asset);
        return self::normalizeApiBaseUrl(
            $this->getString(
                $asset === PaymentAsset::XMR ? 'xmrApiBaseUrl' : 'apiBaseUrl',
                $asset === PaymentAsset::XMR ? $this->getString('apiBaseUrl', 'https://api.manatee-api.io', $salesChannelId) : 'https://api.manatee-api.io',
                $salesChannelId,
            ),
            $asset === PaymentAsset::XMR ? false : $this->isTestMode($salesChannelId),
        );
    }

    public static function normalizeApiBaseUrl(string $url, bool $allowLocalHttp = false): string
    {
        $url = rtrim(trim($url), '/');
        $parts = parse_url($url);

        if (!is_array($parts)
            || empty($parts['scheme'])
            || empty($parts['host'])
            || !in_array($parts['scheme'], ['http', 'https'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            throw new RuntimeException('Manatee API base URL is invalid.');
        }

        if ($parts['scheme'] === 'http' && (!$allowLocalHttp || !self::isLoopbackHost((string) $parts['host']))) {
            throw new RuntimeException('Manatee API base URL must use HTTPS.');
        }

        return $url;
    }

    public function getApiKey(?string $salesChannelId = null, string $asset = PaymentAsset::BTC): string
    {
        return $this->getString(PaymentAsset::normalize($asset) === PaymentAsset::XMR ? 'xmrApiKey' : 'apiKey', '', $salesChannelId);
    }

    public function getWebhookSecret(?string $salesChannelId = null, string $asset = PaymentAsset::BTC): string
    {
        return $this->getString(PaymentAsset::normalize($asset) === PaymentAsset::XMR ? 'xmrWebhookSecret' : 'webhookSecret', '', $salesChannelId);
    }

    public function getConfirmationsRequired(?string $salesChannelId = null, string $asset = PaymentAsset::BTC): int
    {
        $asset = PaymentAsset::normalize($asset);
        if ($asset === PaymentAsset::XMR) {
            return min(60, max(10, $this->getInt('xmrConfirmationsRequired', 10, $salesChannelId)));
        }

        return min(6, max(1, $this->getInt(
            $asset === PaymentAsset::BCH ? 'bchConfirmationsRequired' : 'confirmationsRequired',
            3,
            $salesChannelId,
        )));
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

    public function getXmrEnvironmentMode(?string $salesChannelId = null): string
    {
        $value = $this->getString('xmrEnvironmentMode', 'stagenet', $salesChannelId);

        return in_array($value, ['stagenet', 'mainnet'], true) ? $value : 'stagenet';
    }

    public function isTestMode(?string $salesChannelId = null): bool
    {
        return $this->getEnvironmentMode($salesChannelId) === 'test';
    }

    public function assertPaymentConfiguration(?string $salesChannelId = null, string $asset = PaymentAsset::BTC): void
    {
        $asset = PaymentAsset::normalize($asset);
        $this->getApiBaseUrl($salesChannelId, $asset);

        if ($this->getApiKey($salesChannelId, $asset) === '' || $this->getWebhookSecret($salesChannelId, $asset) === '') {
            throw new RuntimeException('Manatee API key and webhook secret are required.');
        }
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

    private static function isLoopbackHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        return $host === 'localhost'
            || $host === 'host.docker.internal'
            || $host === '::1'
            || (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                && str_starts_with($host, '127.'));
    }
}
