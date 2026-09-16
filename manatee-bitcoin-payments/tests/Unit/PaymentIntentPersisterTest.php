<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use Doctrine\DBAL\Connection;
use ManateeBitcoinPayments\Service\PaymentIntentPersister;
use ManateeBitcoinPayments\Service\PaymentAsset;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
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

    public function testXmrIntentPersistsExactAtomicAmountAndAssetScope(): void
    {
        $context = Context::createDefaultContext();
        $transactionId = '0123456789abcdef0123456789abcdef';
        $transaction = new OrderTransactionEntity();
        $transaction->setUniqueIdentifier($transactionId);
        $transaction->setCustomFields(['existing_field' => 'preserved']);

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturn(new EntitySearchResult(
            'order_transaction',
            1,
            new OrderTransactionCollection([$transaction]),
            new AggregationResultCollection(),
            new Criteria([$transactionId]),
            $context,
        ));
        $repository->expects(self::once())->method('update')->with(
            self::callback(static function (array $updates): bool {
                $fields = $updates[0]['customFields'] ?? [];

                return ($updates[0]['id'] ?? null) === '0123456789abcdef0123456789abcdef'
                    && ($fields['existing_field'] ?? null) === 'preserved'
                    && ($fields[PaymentIntentPersister::FIELD_ASSET] ?? null) === PaymentAsset::XMR
                    && ($fields[PaymentIntentPersister::FIELD_NETWORK] ?? null) === 'stagenet'
                    && ($fields[PaymentIntentPersister::FIELD_AMOUNT_ATOMIC] ?? null) === '9007199254740993'
                    && ($fields[PaymentIntentPersister::FIELD_ATOMIC_UNIT] ?? null) === 'piconero'
                    && array_key_exists(PaymentIntentPersister::FIELD_AMOUNT_SATS, $fields)
                    && $fields[PaymentIntentPersister::FIELD_AMOUNT_SATS] === null;
            }),
            $context,
        );

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('executeStatement');

        (new PaymentIntentPersister($repository, $connection))->persistIntent($transactionId, [
            'id' => 'pay_xmr_1',
            'asset' => 'xmr',
            'network' => 'stagenet',
            'address' => '5AmoneroAddress',
            'amount_atomic' => '9007199254740993',
            'atomic_unit' => 'piconero',
            'status' => 'pending',
        ], $context, ['asset' => 'xmr', 'environment_mode' => 'stagenet']);
    }
}
