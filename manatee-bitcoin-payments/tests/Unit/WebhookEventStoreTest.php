<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use Doctrine\DBAL\Connection;
use ManateeBitcoinPayments\Service\WebhookEventStore;
use PHPUnit\Framework\TestCase;

class WebhookEventStoreTest extends TestCase
{
    public function testFirstDeliveryClaimsEventAtomically(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(2))
            ->method('executeStatement')
            ->willReturnOnConsecutiveCalls(0, 1);

        self::assertTrue((new WebhookEventStore($connection))->claim('evt_1'));
    }

    public function testDuplicateDeliveryCannotClaimEvent(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(2))
            ->method('executeStatement')
            ->willReturnOnConsecutiveCalls(0, 0);

        self::assertFalse((new WebhookEventStore($connection))->claim('evt_1'));
    }
}
