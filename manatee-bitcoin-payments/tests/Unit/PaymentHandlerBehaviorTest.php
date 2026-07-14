<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use ManateeBitcoinPayments\Payment\ManateeAsyncPaymentHandler;
use ManateeBitcoinPayments\Service\ApiClient;
use ManateeBitcoinPayments\Service\ConfigService;
use ManateeBitcoinPayments\Service\Logger;
use ManateeBitcoinPayments\Service\PaymentIntentPersister;
use ManateeBitcoinPayments\Service\PaymentStateService;
use ManateeBitcoinPayments\Service\ReturnTokenService;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

class PaymentHandlerBehaviorTest extends TestCase
{
    public function testRetryWithExistingIntentEnsuresInProgressState(): void
    {
        $context = Context::createDefaultContext();
        $config = $this->createMock(ConfigService::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('getPaymentExpiryMinutes')->willReturn(30);

        $apiClient = $this->createMock(ApiClient::class);
        $apiClient->expects(self::never())->method('createPaymentIntent');

        $persister = $this->createMock(PaymentIntentPersister::class);
        $persister->method('getIntentId')->willReturn('pay_1');
        $persister->method('getCustomFields')->willReturn([
            PaymentIntentPersister::FIELD_STATUS => 'pending',
        ]);
        $persister->expects(self::once())->method('updateReturnUrl')->with('tx_1', 'https://shop.example/finish', $context);

        $stateService = $this->createMock(PaymentStateService::class);
        $stateService->expects(self::once())->method('applyManateeStatus')->willReturn(false);
        $stateService->expects(self::once())->method('markInProgress')->with('tx_1', $context);

        $router = $this->createMock(RouterInterface::class);
        $router->method('generate')->willReturn('https://shop.example/manatee/return');

        $handler = $this->handler($config, $apiClient, $persister, $stateService, $router, $context);
        $response = $handler->pay(
            Request::create('/checkout', 'POST'),
            new PaymentTransactionStruct('tx_1', 'https://shop.example/finish'),
            $context,
            null,
        );

        self::assertSame('https://shop.example/manatee/return', $response?->getTargetUrl());
    }

    public function testFinalizeUsesPersistedConfirmationWithoutApiRequest(): void
    {
        $context = Context::createDefaultContext();
        $apiClient = $this->createMock(ApiClient::class);
        $apiClient->expects(self::never())->method('getPaymentIntent');

        $persister = $this->createMock(PaymentIntentPersister::class);
        $persister->method('getIntentId')->willReturn('pay_1');
        $persister->method('getCustomFields')->willReturn([
            PaymentIntentPersister::FIELD_STATUS => 'confirmed',
        ]);

        $stateService = $this->createMock(PaymentStateService::class);
        $stateService->expects(self::once())->method('hasState')->willReturn(false);
        $stateService->expects(self::once())->method('applyManateeStatus')->with(
            'tx_1',
            'confirmed',
            $context,
            'sales_channel_1',
            'confirmed',
        )->willReturn(true);

        $handler = $this->handler(
            $this->createMock(ConfigService::class),
            $apiClient,
            $persister,
            $stateService,
            $this->createMock(RouterInterface::class),
            $context,
        );

        $handler->finalize(
            Request::create('/finish'),
            new PaymentTransactionStruct('tx_1'),
            $context,
        );

        self::addToAssertionCount(1);
    }

    private function handler(
        ConfigService $config,
        ApiClient $apiClient,
        PaymentIntentPersister $persister,
        PaymentStateService $stateService,
        RouterInterface $router,
        Context $context,
    ): ManateeAsyncPaymentHandler {
        return new ManateeAsyncPaymentHandler(
            $config,
            $apiClient,
            $persister,
            $stateService,
            $this->transactionRepository($context),
            new ReturnTokenService('test-secret'),
            $router,
            $this->createMock(Logger::class),
        );
    }

    private function transactionRepository(Context $context): EntityRepository
    {
        $order = new OrderEntity();
        $order->setUniqueIdentifier('order_1');
        $order->setSalesChannelId('sales_channel_1');

        $transaction = new OrderTransactionEntity();
        $transaction->setUniqueIdentifier('tx_1');
        $transaction->setOrder($order);

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturn(new EntitySearchResult(
            'order_transaction',
            1,
            new OrderTransactionCollection([$transaction]),
            new AggregationResultCollection(),
            new Criteria(),
            $context,
        ));

        return $repository;
    }
}
