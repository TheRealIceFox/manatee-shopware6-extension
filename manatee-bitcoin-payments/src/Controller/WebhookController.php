<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Controller;

use ManateeBitcoinPayments\Service\ConfigService;
use ManateeBitcoinPayments\Service\Logger;
use ManateeBitcoinPayments\Service\PaymentAsset;
use ManateeBitcoinPayments\Service\PaymentIntentPersister;
use ManateeBitcoinPayments\Service\PaymentStateService;
use ManateeBitcoinPayments\Service\WebhookEventStore;
use ManateeBitcoinPayments\Service\WebhookValidator;
use RuntimeException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

class WebhookController extends AbstractController
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly WebhookValidator $webhookValidator,
        private readonly PaymentIntentPersister $persister,
        private readonly PaymentStateService $paymentStateService,
        private readonly EntityRepository $orderTransactionRepository,
        private readonly WebhookEventStore $eventStore,
        private readonly Logger $logger,
    ) {
    }

    public function webhook(Request $request, Context $context): JsonResponse
    {
        $requestedSalesChannelId = trim((string) $request->query->get('salesChannelId', ''));
        $untrustedAsset = $this->untrustedAsset($request);

        try {
            $event = $this->webhookValidator->validate(
                $request,
                $this->configService->getWebhookSecret(
                    $requestedSalesChannelId !== '' ? $requestedSalesChannelId : null,
                    $untrustedAsset ?? PaymentAsset::BTC,
                ),
            );
        } catch (RuntimeException $exception) {
            return match ($exception->getMessage()) {
                'invalid_signature' => new JsonResponse(['message' => 'invalid signature'], 401),
                default => new JsonResponse(['message' => 'invalid payload'], 400),
            };
        }

        if (!empty($event['ignored'])) {
            return new JsonResponse(['message' => 'ignored'], 200);
        }

        $eventId = (string) $event['event_id'];
        if (!$this->eventStore->claim($eventId)) {
            return new JsonResponse(['message' => 'duplicate'], 200);
        }

        try {
            $data = $event['data'];
            $paymentIntentId = (string) $data['payment_id'];
            $transactionId = $this->persister->findTransactionIdByPaymentId($paymentIntentId, $context);

            if ($transactionId === null || !$this->transactionExists($transactionId, $context)) {
                $this->eventStore->release($eventId);
                return new JsonResponse(['message' => 'transaction not found'], 404);
            }

            $salesChannelId = $this->getTransactionSalesChannelId($transactionId, $context);
            if ($salesChannelId === null || ($requestedSalesChannelId !== '' && $requestedSalesChannelId !== $salesChannelId)) {
                $this->logger->error('Manatee webhook sales channel mismatch.', [
                    'event_id' => $eventId,
                    'transaction_id' => $transactionId,
                    'requested_sales_channel_id' => $requestedSalesChannelId,
                    'transaction_sales_channel_id' => $salesChannelId,
                ]);
                $this->eventStore->release($eventId);
                return new JsonResponse(['message' => 'sales channel mismatch'], 409);
            }

            $storedIntentId = $this->persister->getIntentId($transactionId, $context);
            if ($storedIntentId === null || $storedIntentId !== $paymentIntentId) {
                $this->logger->error('Manatee webhook payment intent mismatch.', [
                    'event_id' => $eventId,
                    'transaction_id' => $transactionId,
                    'stored_payment_intent_id' => $storedIntentId,
                    'webhook_payment_intent_id' => $paymentIntentId,
                ]);
                $this->eventStore->release($eventId);
                return new JsonResponse(['message' => 'payment intent mismatch'], 409);
            }

            $type = (string) $event['type'];
            $status = str_replace('payment.', '', $type);
            $txid = isset($data['txid']) ? (string) $data['txid'] : null;
            $confirmations = isset($data['confirmations']) ? (int) $data['confirmations'] : null;
            $fields = $this->persister->getCustomFields($transactionId, $context);
            $storedAsset = isset($fields[PaymentIntentPersister::FIELD_ASSET])
                ? PaymentAsset::normalize((string) $fields[PaymentIntentPersister::FIELD_ASSET])
                : PaymentAsset::BTC;
            $eventAsset = isset($data['asset']) && is_string($data['asset']) ? $this->validAsset($data['asset']) : null;
            $storedNetwork = isset($fields[PaymentIntentPersister::FIELD_NETWORK]) ? (string) $fields[PaymentIntentPersister::FIELD_NETWORK] : '';
            $eventNetwork = isset($data['network']) && is_string($data['network']) ? $data['network'] : '';
            if ((isset($data['asset']) && $eventAsset === null)
                || ($eventAsset !== null && $eventAsset !== $storedAsset)
                || ($storedAsset === PaymentAsset::XMR && $eventAsset === null)
                || ($storedNetwork !== '' && $eventNetwork !== '' && $storedNetwork !== $eventNetwork)
            ) {
                $this->logger->error('Manatee webhook asset or network mismatch.', [
                    'event_id' => $eventId,
                    'transaction_id' => $transactionId,
                    'stored_asset' => $storedAsset,
                    'event_asset' => $eventAsset,
                    'stored_network' => $storedNetwork,
                    'event_network' => $eventNetwork,
                ]);
                $this->eventStore->release($eventId);
                return new JsonResponse(['message' => 'asset or network mismatch'], 409);
            }
            $currentStatus = isset($fields[PaymentIntentPersister::FIELD_STATUS])
                ? (string) $fields[PaymentIntentPersister::FIELD_STATUS]
                : null;

            $applied = $this->paymentStateService->applyManateeStatus(
                $transactionId,
                $status,
                $context,
                $salesChannelId,
                $currentStatus,
            );
            if (!$applied) {
                $this->eventStore->markProcessed($eventId);
                return new JsonResponse(['message' => 'ignored'], 200);
            }

            $this->persister->updateStatus($transactionId, $status, $txid, $confirmations, $context, $eventId);
            $this->eventStore->markProcessed($eventId);

            return new JsonResponse(['message' => 'processed'], 200);
        } catch (Throwable $exception) {
            $this->eventStore->release($eventId);
            throw $exception;
        }
    }

    private function transactionExists(string $transactionId, Context $context): bool
    {
        $criteria = new Criteria([$transactionId]);
        return $this->orderTransactionRepository->searchIds($criteria, $context)->getTotal() > 0;
    }

    private function getTransactionSalesChannelId(string $transactionId, Context $context): ?string
    {
        $criteria = (new Criteria([$transactionId]))->addAssociation('order');
        $transaction = $this->orderTransactionRepository->search($criteria, $context)->getEntities()->first();
        if ($transaction === null || !method_exists($transaction, 'getOrder')) {
            return null;
        }

        $order = $transaction->getOrder();
        if ($order === null || !method_exists($order, 'getSalesChannelId')) {
            return null;
        }

        $salesChannelId = $order->getSalesChannelId();
        return is_string($salesChannelId) && $salesChannelId !== '' ? $salesChannelId : null;
    }

    private function untrustedAsset(Request $request): ?string
    {
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload) || !is_array($payload['data'] ?? null) || !is_string($payload['data']['asset'] ?? null)) {
            return null;
        }

        return $this->validAsset($payload['data']['asset']);
    }

    private function validAsset(string $asset): ?string
    {
        try {
            return PaymentAsset::normalize($asset);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

}
