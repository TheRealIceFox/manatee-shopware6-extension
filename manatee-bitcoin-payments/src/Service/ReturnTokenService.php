<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Service;

final class ReturnTokenService
{
    public function __construct(private readonly string $secret)
    {
    }

    public function create(string $transactionId, string $salesChannelId, int $expiresAt): string
    {
        return hash_hmac('sha256', $this->payload($transactionId, $salesChannelId, $expiresAt), $this->secret);
    }

    public function isValid(string $transactionId, string $salesChannelId, int $expiresAt, string $token): bool
    {
        if ($transactionId === '' || $salesChannelId === '' || $token === '' || $expiresAt < time()) {
            return false;
        }

        return hash_equals($this->create($transactionId, $salesChannelId, $expiresAt), strtolower($token));
    }

    private function payload(string $transactionId, string $salesChannelId, int $expiresAt): string
    {
        return $transactionId . "\n" . $salesChannelId . "\n" . $expiresAt;
    }
}
