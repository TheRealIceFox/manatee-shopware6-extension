<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use ManateeBitcoinPayments\Service\ApiClient;
use ManateeBitcoinPayments\Service\Logger;
use ManateeBitcoinPayments\Service\ManateeCustomFields;
use ManateeBitcoinPayments\Service\PaymentIntentPersister;
use ManateeBitcoinPayments\Service\PaymentAsset;
use ManateeBitcoinPayments\Subscriber\PaymentMethodSubscriber;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\StateMachine\Event\StateMachineTransitionEvent;

class PaymentMethodSubscriberTest extends TestCase
{
    public function testPendingPaymentIsCancelledWhenOrderIsCancelled(): void
    {
        $context = Context::createDefaultContext();
        $transaction = $this->transaction('tx_1', 'pay_1', 'pending');

        $apiClient = $this->createMock(ApiClient::class);
        $apiClient->expects(self::once())->method('cancelPaymentIntent')->with('pay_1', 'sales_channel_1', PaymentAsset::BTC)->willReturn(['id' => 'pay_1']);

        $persister = $this->createMock(PaymentIntentPersister::class);
        $persister->expects(self::once())->method('updateStatus')->with('tx_1', 'cancelled', null, null, $context);
        $persister->expects(self::never())->method('markManualReview');

        $subscriber = new PaymentMethodSubscriber(
            $apiClient,
            $persister,
            $this->repositoryWithTransactions([$transaction], $context),
            $this->orderRepositoryExpectingNoUpdate(),
            $this->createMock(Logger::class),
        );

        $subscriber->onStateMachineTransition($this->orderCancelledEvent('order_1', $context));
    }

    public function testDetectedPaymentIsMarkedForManualReviewWhenOrderIsCancelled(): void
    {
        $context = Context::createDefaultContext();
        $transaction = $this->transaction('tx_1', 'pay_1', 'detected');

        $apiClient = $this->createMock(ApiClient::class);
        $apiClient->expects(self::never())->method('cancelPaymentIntent');

        $persister = $this->createMock(PaymentIntentPersister::class);
        $persister->expects(self::never())->method('updateStatus');
        $persister->expects(self::once())->method('markManualReview')->with('tx_1', 'order_cancelled_after_payment_detected', $context);

        $orderRepository = $this->createMock(EntityRepository::class);
        $orderRepository->expects(self::once())->method('update')->with(
            self::callback(static function (array $updates): bool {
                $fields = $updates[0]['customFields'] ?? [];

                return ($updates[0]['id'] ?? null) === 'order_1'
                    && ($fields[ManateeCustomFields::ORDER_MANUAL_REVIEW_REQUIRED] ?? null) === true
                    && ($fields[ManateeCustomFields::ORDER_MANUAL_REVIEW_REASON] ?? null) === 'order_cancelled_after_payment_detected'
                    && ($fields[ManateeCustomFields::ORDER_MANUAL_REVIEW_PAYMENT_ID] ?? null) === 'pay_1'
                    && ($fields[ManateeCustomFields::ORDER_MANUAL_REVIEW_PAYMENT_STATUS] ?? null) === 'detected'
                    && str_contains((string) ($fields[ManateeCustomFields::ORDER_MANUAL_REVIEW_MESSAGE] ?? ''), 'detected');
            }),
            $context,
        );

        $logger = $this->createMock(Logger::class);
        $logger->expects(self::once())->method('warning')->with(
            'Shopware order was cancelled after Manatee payment progress. Manual review required.',
            self::arrayHasKey('payment_status'),
        );

        $subscriber = new PaymentMethodSubscriber(
            $apiClient,
            $persister,
            $this->repositoryWithTransactions([$transaction], $context),
            $orderRepository,
            $logger,
        );

        $subscriber->onStateMachineTransition($this->orderCancelledEvent('order_1', $context));
    }

    public function testPendingXmrPaymentUsesTheXmrCancellationEndpoint(): void
    {
        $context = Context::createDefaultContext();
        $transaction = $this->transaction('tx_1', 'pay_xmr_1', 'pending');
        $transaction->setCustomFields([
            PaymentIntentPersister::FIELD_INTENT_ID => 'pay_xmr_1',
            PaymentIntentPersister::FIELD_STATUS => 'pending',
            PaymentIntentPersister::FIELD_ASSET => PaymentAsset::XMR,
        ]);

        $apiClient = $this->createMock(ApiClient::class);
        $apiClient->expects(self::once())->method('cancelPaymentIntent')->with('pay_xmr_1', 'sales_channel_1', PaymentAsset::XMR)->willReturn(['id' => 'pay_xmr_1']);

        $persister = $this->createMock(PaymentIntentPersister::class);
        $persister->expects(self::once())->method('updateStatus')->with('tx_1', 'cancelled', null, null, $context);

        $subscriber = new PaymentMethodSubscriber(
            $apiClient,
            $persister,
            $this->repositoryWithTransactions([$transaction], $context),
            $this->orderRepositoryExpectingNoUpdate(),
            $this->createMock(Logger::class),
        );

        $subscriber->onStateMachineTransition($this->orderCancelledEvent('order_1', $context));
    }

    private function orderCancelledEvent(string $orderId, Context $context): StateMachineTransitionEvent
    {
        $from = new StateMachineStateEntity();
        $from->setTechnicalName('open');

        $to = new StateMachineStateEntity();
        $to->setTechnicalName(OrderStates::STATE_CANCELLED);

        return new StateMachineTransitionEvent('order', $orderId, $from, $to, $context);
    }

    private function transaction(string $id, string $paymentId, string $status): OrderTransactionEntity
    {
        $transaction = new OrderTransactionEntity();
        $transaction->setUniqueIdentifier($id);
        $transaction->setOrderId('order_1');
        $order = new OrderEntity();
        $order->setUniqueIdentifier('order_1');
        $order->setSalesChannelId('sales_channel_1');
        $order->setCustomFields(['existing_field' => 'keep']);
        $transaction->setOrder($order);
        $transaction->setCustomFields([
            PaymentIntentPersister::FIELD_INTENT_ID => $paymentId,
            PaymentIntentPersister::FIELD_STATUS => $status,
        ]);

        return $transaction;
    }

    /**
     * @param list<OrderTransactionEntity> $transactions
     */
    private function repositoryWithTransactions(array $transactions, Context $context): EntityRepository
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturn(new EntitySearchResult(
            'order_transaction',
            count($transactions),
            new OrderTransactionCollection($transactions),
            new AggregationResultCollection(),
            new Criteria(),
            $context,
        ));

        return $repository;
    }

    private function orderRepositoryExpectingNoUpdate(): EntityRepository
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::never())->method('update');

        return $repository;
    }
}
