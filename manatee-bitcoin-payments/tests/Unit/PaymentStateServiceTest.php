<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use ManateeBitcoinPayments\Service\ConfigService;
use ManateeBitcoinPayments\Service\Logger;
use ManateeBitcoinPayments\Service\PaymentStateService;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;

class PaymentStateServiceTest extends TestCase
{
    public function testPaidTransactionIsNotResetByExpiredStatus(): void
    {
        $registry = $this->createMock(StateMachineRegistry::class);
        $registry->expects(self::never())->method('transition');

        $service = new PaymentStateService(
            $registry,
            $this->repositoryWithState('paid'),
            $this->configService(),
            $this->createMock(Logger::class),
        );

        self::assertFalse($service->applyManateeStatus('tx_1', 'expired', Context::createDefaultContext(), null, 'confirmed'));
    }

    public function testPaidTransactionIsNotResetByDetectedStatus(): void
    {
        $registry = $this->createMock(StateMachineRegistry::class);
        $registry->expects(self::never())->method('transition');

        $service = new PaymentStateService(
            $registry,
            $this->repositoryWithState('paid'),
            $this->configService(),
            $this->createMock(Logger::class),
        );

        self::assertFalse($service->applyManateeStatus('tx_1', 'detected', Context::createDefaultContext(), null, 'confirmed'));
    }

    public function testCancelledTransactionStoresConfirmedStatusWithoutBecomingPaid(): void
    {
        $registry = $this->createMock(StateMachineRegistry::class);
        $registry->expects(self::never())->method('transition');

        $logger = $this->createMock(Logger::class);
        $logger->expects(self::once())->method('warning')->with(
            'Payment confirmed after transaction was cancelled or failed. Manual review required.',
            self::arrayHasKey('transaction_id'),
        );

        $service = new PaymentStateService(
            $registry,
            $this->repositoryWithState('cancelled'),
            $this->configService(),
            $logger,
        );

        self::assertTrue($service->applyManateeStatus('tx_1', 'confirmed', Context::createDefaultContext(), null, 'detected'));
    }

    public function testFailedTransactionIsNotChangedByExpiredStatus(): void
    {
        $registry = $this->createMock(StateMachineRegistry::class);
        $registry->expects(self::never())->method('transition');

        $service = new PaymentStateService(
            $registry,
            $this->repositoryWithState('failed'),
            $this->configService(),
            $this->createMock(Logger::class),
        );

        self::assertFalse($service->applyManateeStatus('tx_1', 'expired', Context::createDefaultContext(), null, 'failed'));
    }

    public function testDetectedStatusDoesNotReplacePersistedConfirmedStatus(): void
    {
        $registry = $this->createMock(StateMachineRegistry::class);
        $registry->expects(self::never())->method('transition');

        $service = new PaymentStateService(
            $registry,
            $this->repositoryWithState('in_progress'),
            $this->configService(),
            $this->createMock(Logger::class),
        );

        self::assertFalse($service->applyManateeStatus('tx_1', 'detected', Context::createDefaultContext(), null, 'confirmed'));
    }

    public function testInvalidStateTransitionIsLoggedAndPropagated(): void
    {
        $registry = $this->createMock(StateMachineRegistry::class);
        $registry->method('transition')->willThrowException(new \RuntimeException('invalid transition'));

        $logger = $this->createMock(Logger::class);
        $logger->expects(self::once())->method('error')->with(
            'Shopware transaction state transition failed.',
            self::arrayHasKey('error'),
        );

        $service = new PaymentStateService(
            $registry,
            $this->repositoryWithState('open'),
            $this->configService(),
            $logger,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('transition "process" failed');

        $service->applyManateeStatus('tx_1', 'detected', Context::createDefaultContext());
    }

    public function testDetectedPaymentUsesShopwareProcessTransition(): void
    {
        $context = Context::createDefaultContext();
        $registry = $this->createMock(StateMachineRegistry::class);
        $registry->expects(self::once())->method('transition')->with(
            self::callback(static function (Transition $transition): bool {
                return $transition->getEntityName() === 'order_transaction'
                    && $transition->getEntityId() === 'tx_1'
                    && $transition->getTransitionName() === 'process'
                    && $transition->getStateFieldName() === 'stateId';
            }),
            $context,
        );

        $service = new PaymentStateService(
            $registry,
            $this->repositoryWithState('open'),
            $this->configService(),
            $this->createMock(Logger::class),
        );

        $service->applyManateeStatus('tx_1', 'detected', $context);
    }

    private function configService(): ConfigService
    {
        $config = $this->createMock(ConfigService::class);
        $config->method('getDetectedTransactionState')->willReturn('in_progress');
        $config->method('getConfirmedTransactionState')->willReturn('paid');
        $config->method('getExpiredTransactionState')->willReturn('cancelled');
        $config->method('getFailedTransactionState')->willReturn('failed');

        return $config;
    }

    private function repositoryWithState(string $technicalName): EntityRepository
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturn($this->searchResultWithState($technicalName));

        return $repository;
    }

    private function searchResultWithState(string $technicalName): EntitySearchResult
    {
        $state = new StateMachineStateEntity();
        $state->setTechnicalName($technicalName);

        $transaction = new OrderTransactionEntity();
        $transaction->setUniqueIdentifier('tx_1');
        $transaction->setStateMachineState($state);

        return new EntitySearchResult(
            'order_transaction',
            1,
            new OrderTransactionCollection([$transaction]),
            new AggregationResultCollection(),
            new Criteria(),
            Context::createDefaultContext(),
        );
    }
}
