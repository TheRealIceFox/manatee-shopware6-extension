<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Controller;

use ManateeBitcoinPayments\Service\ConfigService;
use ManateeBitcoinPayments\Service\Logger;
use ManateeBitcoinPayments\Service\PaymentIntentPersister;
use ManateeBitcoinPayments\Service\PaymentStateService;
use ManateeBitcoinPayments\Service\WebhookValidator;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

class WebhookController extends AbstractController
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly WebhookValidator $webhookValidator,
        private readonly PaymentIntentPersister $persister,
        private readonly PaymentStateService $paymentStateService,
        private readonly EntityRepository $orderTransactionRepository,
        private readonly CacheItemPoolInterface $cache,
        private readonly Logger $logger
    ) {
    }

    public function webhook(Request $request): JsonResponse
    {
        $context = Context::createDefaultContext();

        try {
            $event = $this->webhookValidator->validate($request, $this->configService->getWebhookSecret());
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
        $dedupeKey = 'manatee_event_' . hash('sha256', $eventId);
        $cacheItem = $this->cache->getItem($dedupeKey);
        if ($cacheItem->isHit()) {
            return new JsonResponse(['message' => 'duplicate'], 200);
        }

        $data = $event['data'];
        $paymentIntentId = (string) $data['payment_id'];
        $transactionId = $this->persister->findTransactionIdByPaymentId($paymentIntentId, $context);

        if ($transactionId === null || !$this->transactionExists($transactionId, $context)) {
            return new JsonResponse(['message' => 'transaction not found'], 404);
        }

        $salesChannelId = $this->getTransactionSalesChannelId($transactionId, $context);
        $storedIntentId = $this->persister->getIntentId($transactionId, $context);
        if ($storedIntentId === null || $storedIntentId !== $paymentIntentId) {
            $this->logger->error('Manatee webhook payment intent mismatch.', [
                'event_id' => $eventId,
                'transaction_id' => $transactionId,
                'stored_payment_intent_id' => $storedIntentId,
                'webhook_payment_intent_id' => $paymentIntentId,
            ]);
            return new JsonResponse(['message' => 'payment intent mismatch'], 409);
        }

        $type = (string) $event['type'];
        $status = str_replace('payment.', '', $type);
        $txid = isset($data['txid']) ? (string) $data['txid'] : null;
        $confirmations = isset($data['confirmations']) ? (int) $data['confirmations'] : null;

        if ($this->paymentStateService->hasState($transactionId, ['paid'], $context) && in_array($status, ['expired', 'failed', 'cancelled'], true)) {
            $this->markProcessed($cacheItem);
            return new JsonResponse(['message' => 'ignored'], 200);
        }

        $this->persister->updateStatus($transactionId, $status, $txid, $confirmations, $context, $eventId);
        $this->paymentStateService->applyManateeStatus($transactionId, $status, $context, $salesChannelId);
        $this->markProcessed($cacheItem);

        return new JsonResponse(['message' => 'processed'], 200);
    }

    private function transactionExists(string $transactionId, Context $context): bool
    {
        $criteria = new Criteria([$transactionId]);
        return $this->orderTransactionRepository->searchIds($criteria, $context)->getTotal() > 0;
    }

    private function getTransactionSalesChannelId(string $transactionId, Context $context): ?string
    {
        $criteria = (new Criteria([$transactionId]))->addAssociation('order');
        $transaction = $this->orderTransactionRepository->search($criteria, $context)->first();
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

    private function markProcessed(CacheItemInterface $cacheItem): void
    {
        $cacheItem->set(true);
        $cacheItem->expiresAfter(7 * 24 * 60 * 60);
        $this->cache->save($cacheItem);
    }
}
