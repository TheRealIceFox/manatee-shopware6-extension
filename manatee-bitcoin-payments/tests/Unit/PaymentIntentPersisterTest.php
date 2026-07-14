<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use Doctrine\DBAL\Connection;
use ManateeBitcoinPayments\Service\PaymentIntentPersister;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;

class PaymentIntentPersisterTest extends TestCase
{
    public function testPaymentLookupUsesIndexedReference(): void
    {
        $transactionId = '0123456789abcdef0123456789abcdef';
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchOne')
            ->with(self::stringContains('manatee_payment_reference'), ['paymentId' => 'pay_1'])
            ->willReturn(Uuid::fromHexToBytes($transactionId));

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::never())->method('searchIds');

        $persister = new PaymentIntentPersister($repository, $connection);

        self::assertSame($transactionId, $persister->findTransactionIdByPaymentId('pay_1', Context::createDefaultContext()));
    }
}
