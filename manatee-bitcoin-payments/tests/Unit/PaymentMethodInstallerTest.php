<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use Doctrine\DBAL\Connection;
use ManateeBitcoinPayments\Installer\PaymentMethodInstaller;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;

class PaymentMethodInstallerTest extends TestCase
{
    public function testUpdatePreservesExistingActivationState(): void
    {
        $context = Context::createDefaultContext();
        $paymentMethods = $this->createMock(EntityRepository::class);
        $paymentMethods->method('searchIds')->willReturn(IdSearchResult::fromIds(['payment_method_1'], new Criteria(), $context));
        $paymentMethods->expects(self::exactly(3))->method('upsert')->with(
            self::callback(static fn (array $payload): bool => ($payload[0]['id'] ?? null) === 'payment_method_1'
                && in_array($payload[0]['technicalName'] ?? null, ['manatee_bitcoin', 'manatee_bitcoin_cash', 'manatee_monero'], true)
                && !array_key_exists('active', $payload[0])),
            $context,
        );

        $customFields = $this->createMock(EntityRepository::class);
        $customFields->expects(self::once())->method('upsert');

        $installer = new PaymentMethodInstaller(
            $paymentMethods,
            $customFields,
            $this->createMock(Connection::class),
        );

        $installer->install($context);
    }

    public function testInitialInstallActivatesPaymentMethod(): void
    {
        $context = Context::createDefaultContext();
        $paymentMethods = $this->createMock(EntityRepository::class);
        $paymentMethods->method('searchIds')->willReturn(IdSearchResult::fromIds([], new Criteria(), $context));
        $paymentMethods->expects(self::exactly(3))->method('upsert')->with(
            self::callback(static fn (array $payload): bool => ($payload[0]['active'] ?? null) === true
                && in_array($payload[0]['technicalName'] ?? null, ['manatee_bitcoin', 'manatee_bitcoin_cash', 'manatee_monero'], true)),
            $context,
        );

        $installer = new PaymentMethodInstaller(
            $paymentMethods,
            $this->createMock(EntityRepository::class),
            $this->createMock(Connection::class),
        );

        $installer->install($context);
    }
}
