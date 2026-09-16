<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use ManateeBitcoinPayments\Controller\PaymentController;
use ManateeBitcoinPayments\Service\PaymentIntentPersister;
use ManateeBitcoinPayments\Service\ReturnTokenService;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

class PaymentControllerTest extends TestCase
{
    public function testXmrInstructionsUseExactPiconeroAndMoneroUri(): void
    {
        $controller = new PaymentController(
            $this->createMock(PaymentIntentPersister::class),
            $this->createMock(EntityRepository::class),
            $this->createMock(RouterInterface::class),
            new ReturnTokenService('test-secret'),
        );
        $uri = new \ReflectionMethod($controller, 'buildPaymentUri');
        $uri->setAccessible(true);
        $display = new \ReflectionMethod($controller, 'displayAmount');
        $display->setAccessible(true);

        self::assertSame(
            'monero:5AmoneroAddress?tx_amount=9007.199254740993',
            $uri->invoke($controller, 'xmr', '5AmoneroAddress', 0, '9007199254740993'),
        );
        self::assertSame(
            '9,007,199,254,740,993 piconero (9007.199254740993 XMR)',
            $display->invoke($controller, 'xmr', 0, '9007199254740993'),
        );
        self::assertSame(
            '10,000 sats (0.00010000 BCH)',
            $display->invoke($controller, 'bch', 10000, ''),
        );
    }

    public function testStatusShowsCancellationNoticeFromManualReviewMarker(): void
    {
        $context = Context::createDefaultContext();
        $transaction = $this->transactionWithOrderState('open');
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturn($this->transactionResult($transaction, $context));

        $persister = $this->createMock(PaymentIntentPersister::class);
        $persister->method('getCustomFields')->willReturn([
            PaymentIntentPersister::FIELD_STATUS => 'detected',
            PaymentIntentPersister::FIELD_MANUAL_REVIEW_REASON => 'order_cancelled_after_payment_detected',
        ]);

        $returnTokenService = new ReturnTokenService('test-secret');
        $expiresAt = time() + 300;
        $request = new Request([
            'transactionId' => 'tx_1',
            'expires' => (string) $expiresAt,
            'token' => $returnTokenService->create('tx_1', 'sales_channel_1', $expiresAt),
        ]);

        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext->method('getContext')->willReturn($context);
        $salesChannelContext->method('getSalesChannelId')->willReturn('sales_channel_1');

        $controller = new PaymentController(
            $persister,
            $repository,
            $this->createMock(RouterInterface::class),
            $returnTokenService,
        );

        $payload = json_decode($controller->status($request, $salesChannelContext)->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('detected', $payload['status']);
        self::assertTrue($payload['orderCancelledAfterPayment']);
    }

    private function transactionWithOrderState(string $technicalName): OrderTransactionEntity
    {
        $state = new StateMachineStateEntity();
        $state->setTechnicalName($technicalName);

        $order = new OrderEntity();
        $order->setUniqueIdentifier('order_1');
        $order->setSalesChannelId('sales_channel_1');
        $order->setStateMachineState($state);

        $transaction = new OrderTransactionEntity();
        $transaction->setUniqueIdentifier('tx_1');
        $transaction->setOrderId('order_1');
        $transaction->setOrder($order);

        return $transaction;
    }

    private function transactionResult(OrderTransactionEntity $transaction, Context $context): EntitySearchResult
    {
        return new EntitySearchResult(
            'order_transaction',
            1,
            new OrderTransactionCollection([$transaction]),
            new AggregationResultCollection(),
            new Criteria(),
            $context,
        );
    }
}
