<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Subscriber;

use ManateeBitcoinPayments\Service\ApiClient;
use ManateeBitcoinPayments\Service\Logger;
use ManateeBitcoinPayments\Service\ManateeCustomFields;
use ManateeBitcoinPayments\Service\PaymentAsset;
use ManateeBitcoinPayments\Service\PaymentIntentPersister;
use RuntimeException;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\StateMachine\Event\StateMachineTransitionEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class PaymentMethodSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly ApiClient $apiClient,
        private readonly PaymentIntentPersister $persister,
        private readonly EntityRepository $orderTransactionRepository,
        private readonly EntityRepository $orderRepository,
        private readonly Logger $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            StateMachineTransitionEvent::class => 'onStateMachineTransition',
        ];
    }

    public function onStateMachineTransition(StateMachineTransitionEvent $event): void
    {
        if ($event->getToPlace()->getTechnicalName() !== OrderStates::STATE_CANCELLED
            && $event->getToPlace()->getTechnicalName() !== OrderTransactionStates::STATE_CANCELLED
        ) {
            return;
        }

        if ($event->getEntityName() === 'order') {
            foreach ($this->getManateeTransactionsForOrder($event->getEntityId(), $event->getContext()) as $transaction) {
                $this->handleCancelledTransaction($transaction, $event->getContext());
            }

            return;
        }

        if ($event->getEntityName() === 'order_transaction') {
            $transaction = $this->getTransaction($event->getEntityId(), $event->getContext());
            if ($transaction !== null) {
                $this->handleCancelledTransaction($transaction, $event->getContext());
            }
        }
    }

    /**
     * @return list<OrderTransactionEntity>
     */
    private function getManateeTransactionsForOrder(string $orderId, Context $context): array
    {
        $criteria = (new Criteria())
            ->addAssociation('order')
            ->addFilter(new EqualsFilter('orderId', $orderId));

        $transactions = [];
        $result = $this->orderTransactionRepository->search($criteria, $context);
        foreach ($result->getEntities() as $transaction) {
            if (!$transaction instanceof OrderTransactionEntity) {
                continue;
            }

            $fields = $transaction->getCustomFields();
            if (is_array($fields) && !empty($fields[PaymentIntentPersister::FIELD_INTENT_ID])) {
                $transactions[] = $transaction;
            }
        }

        return $transactions;
    }

    private function getTransaction(string $transactionId, Context $context): ?OrderTransactionEntity
    {
        $criteria = (new Criteria([$transactionId]))->addAssociation('order');
        $transaction = $this->orderTransactionRepository->search($criteria, $context)->getEntities()->first();

        return $transaction instanceof OrderTransactionEntity ? $transaction : null;
    }

    private function handleCancelledTransaction(OrderTransactionEntity $transaction, Context $context): void
    {
        $transactionId = $this->transactionId($transaction);
        if ($transactionId === '') {
            return;
        }

        $fields = $transaction->getCustomFields();
        if (!is_array($fields)) {
            return;
        }

        $paymentIntentId = isset($fields[PaymentIntentPersister::FIELD_INTENT_ID]) ? (string) $fields[PaymentIntentPersister::FIELD_INTENT_ID] : '';
        if ($paymentIntentId === '') {
            return;
        }

        $status = isset($fields[PaymentIntentPersister::FIELD_STATUS]) ? (string) $fields[PaymentIntentPersister::FIELD_STATUS] : 'pending';
        $salesChannelId = $this->salesChannelId($transaction);

        if (in_array($status, ['pending', 'created', 'waiting_for_payment'], true)) {
            $asset = isset($fields[PaymentIntentPersister::FIELD_ASSET])
                ? PaymentAsset::normalize((string) $fields[PaymentIntentPersister::FIELD_ASSET])
                : PaymentAsset::BTC;
            $this->cancelPendingPayment($transactionId, $paymentIntentId, $context, $salesChannelId, $asset);
            return;
        }

        if (in_array($status, ['detected', 'seen_in_mempool', 'confirming', 'confirmed', 'paid'], true)) {
            $this->markManualReview($transactionId, $paymentIntentId, $status, $context);
        }
    }

    private function cancelPendingPayment(string $transactionId, string $paymentIntentId, Context $context, ?string $salesChannelId, string $asset): void
    {
        try {
            $this->apiClient->cancelPaymentIntent($paymentIntentId, $salesChannelId, $asset);
            $this->persister->updateStatus($transactionId, 'cancelled', null, null, $context);
            $this->logger->info('Cancelled pending Manatee payment after Shopware order cancellation.', [
                'transaction_id' => $transactionId,
                'payment_intent_id' => $paymentIntentId,
            ]);
        } catch (RuntimeException $exception) {
            $this->persister->markManualReview($transactionId, 'pending_payment_cancel_failed', $context);
            $this->logger->error('Could not cancel pending Manatee payment after Shopware order cancellation.', [
                'transaction_id' => $transactionId,
                'payment_intent_id' => $paymentIntentId,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function markManualReview(string $transactionId, string $paymentIntentId, string $status, Context $context): void
    {
        $reason = 'order_cancelled_after_payment_' . $status;
        $this->persister->markManualReview($transactionId, $reason, $context);
        $this->markOrderManualReview($transactionId, $paymentIntentId, $status, $reason, $context);
        $this->logger->warning('Shopware order was cancelled after Manatee payment progress. Manual review required.', [
            'transaction_id' => $transactionId,
            'payment_intent_id' => $paymentIntentId,
            'payment_status' => $status,
        ]);
    }

    private function markOrderManualReview(string $transactionId, string $paymentIntentId, string $status, string $reason, Context $context): void
    {
        $transaction = $this->getTransaction($transactionId, $context);
        if ($transaction === null) {
            return;
        }

        $order = $transaction->getOrder();
        $orderId = $transaction->getOrderId();
        if ($orderId === '') {
            $orderId = $order instanceof OrderEntity ? $order->getUniqueIdentifier() : '';
        }

        if ($orderId === '') {
            return;
        }

        $customFields = $order instanceof OrderEntity && is_array($order->getCustomFields()) ? $order->getCustomFields() : [];
        $customFields[ManateeCustomFields::ORDER_MANUAL_REVIEW_REQUIRED] = true;
        $customFields[ManateeCustomFields::ORDER_MANUAL_REVIEW_REASON] = $reason;
        $customFields[ManateeCustomFields::ORDER_MANUAL_REVIEW_PAYMENT_ID] = $paymentIntentId;
        $customFields[ManateeCustomFields::ORDER_MANUAL_REVIEW_PAYMENT_STATUS] = $status;
        $customFields[ManateeCustomFields::ORDER_MANUAL_REVIEW_MESSAGE] = sprintf(
            'Order was cancelled after Manatee payment status "%s". Do not refund or fulfil automatically; review the payment manually.',
            $status,
        );

        $this->orderRepository->update([
            [
                'id' => $orderId,
                'customFields' => $customFields,
            ],
        ], $context);
    }

    private function transactionId(OrderTransactionEntity $transaction): string
    {
        return $transaction->getUniqueIdentifier();
    }

    private function salesChannelId(OrderTransactionEntity $transaction): ?string
    {
        $order = $transaction->getOrder();
        if ($order === null) {
            return null;
        }

        $salesChannelId = $order->getSalesChannelId();
        return $salesChannelId !== '' ? $salesChannelId : null;
    }
}
