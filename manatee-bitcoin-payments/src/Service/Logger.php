<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Service;

use Psr\Log\LoggerInterface;

class Logger
{
    private const SENSITIVE_KEY_FRAGMENTS = [
        'api_key',
        'api-key',
        'apikey',
        'authorization',
        'bearer',
        'secret',
        'signature',
        'token',
        'password',
    ];

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ConfigService $configService,
    ) {
    }

    public function debug(string $message, array $context = [], ?string $salesChannelId = null): void
    {
        if ($this->configService->isDebugLoggingEnabled($salesChannelId)) {
            $this->logger->debug($message, $this->redact($context));
        }
    }

    public function info(string $message, array $context = []): void
    {
        $this->logger->info($message, $this->redact($context));
    }

    public function warning(string $message, array $context = []): void
    {
        $this->logger->warning($message, $this->redact($context));
    }

    public function error(string $message, array $context = []): void
    {
        $this->logger->error($message, $this->redact($context));
    }

    public function redact(mixed $value): mixed
    {
        if (is_array($value)) {
            $redacted = [];
            foreach ($value as $key => $item) {
                $normalizedKey = strtolower((string) $key);
                foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
                    if (str_contains($normalizedKey, $fragment)) {
                        $redacted[$key] = '***';
                        continue 2;
                    }
                }
                $redacted[$key] = $this->redact($item);
            }
            return $redacted;
        }

        if (is_string($value)) {
            $value = preg_replace('/Bearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer ***', $value) ?? $value;
            $value = preg_replace('/\b[a-f0-9]{48,}\b/i', '***', $value) ?? $value;

            if (preg_match('/^[A-Za-z0-9._~+\/=-]{64,}$/', $value)) {
                return '***';
            }
        }

        return $value;
    }
}
