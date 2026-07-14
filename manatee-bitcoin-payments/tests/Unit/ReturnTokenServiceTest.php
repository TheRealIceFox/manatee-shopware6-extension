<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use ManateeBitcoinPayments\Service\ReturnTokenService;
use PHPUnit\Framework\TestCase;

class ReturnTokenServiceTest extends TestCase
{
    public function testValidTokenIsAccepted(): void
    {
        $service = new ReturnTokenService('shop-secret');
        $expiresAt = time() + 60;

        self::assertTrue($service->isValid(
            'transaction-id',
            'sales-channel-id',
            $expiresAt,
            $service->create('transaction-id', 'sales-channel-id', $expiresAt),
        ));
    }

    public function testTokenIsBoundToTransactionAndSalesChannel(): void
    {
        $service = new ReturnTokenService('shop-secret');
        $expiresAt = time() + 60;
        $token = $service->create('transaction-id', 'sales-channel-id', $expiresAt);

        self::assertFalse($service->isValid('different-transaction', 'sales-channel-id', $expiresAt, $token));
        self::assertFalse($service->isValid('transaction-id', 'different-channel', $expiresAt, $token));
    }

    public function testExpiredTokenIsRejected(): void
    {
        $service = new ReturnTokenService('shop-secret');
        $expiresAt = time() - 1;

        self::assertFalse($service->isValid(
            'transaction-id',
            'sales-channel-id',
            $expiresAt,
            $service->create('transaction-id', 'sales-channel-id', $expiresAt),
        ));
    }
}
