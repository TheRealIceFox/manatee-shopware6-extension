<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use ManateeBitcoinPayments\Controller\WebhookController;
use ManateeBitcoinPayments\Service\ConfigService;
use ManateeBitcoinPayments\Service\Logger;
use ManateeBitcoinPayments\Service\PaymentAsset;
use ManateeBitcoinPayments\Service\PaymentIntentPersister;
use ManateeBitcoinPayments\Service\PaymentStateService;
use ManateeBitcoinPayments\Service\WebhookEventStore;
use ManateeBitcoinPayments\Service\WebhookValidator;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Symfony\Component\HttpFoundation\Request;

class WebhookControllerTest extends TestCase
{
    public function testSignedXmrConfirmedWebhookUsesDedicatedSecretAndUpdatesTransaction(): void
    {
        $context = Context::createDefaultContext();
        $transactionId = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $body = json_encode([
            'version' => '1',
            'type' => 'payment.confirmed',
            'data' => [
                'payment_id' => 'pay_xmr_1',
                'asset' => 'xmr',
                'network' => 'stagenet',
                'amount_atomic' => '9007199254740993',
                'received_atomic' => '9007199254740993',
                'atomic_unit' => 'piconero',
                'confirmations' => 12,
                'required_confirmations' => 10,
                'txid' => 'xmr_tx_1',
            ],
        ], JSON_THROW_ON_ERROR);

        $config = $this->createMock(ConfigService::class);
        $config->expects(self::once())
            ->method('getWebhookSecret')
            ->with('sales_channel_1', PaymentAsset::XMR)
            ->willReturn('xmr-secret');

        $persister = $this->createMock(PaymentIntentPersister::class);
        $persister->expects(self::once())->method('findTransactionIdByPaymentId')
            ->with('pay_xmr_1', $context)
            ->willReturn($transactionId);
        $persister->expects(self::once())->method('getIntentId')
            ->with($transactionId, $context)
            ->willReturn('pay_xmr_1');
        $persister->expects(self::once())->method('getCustomFields')
            ->with($transactionId, $context)
            ->willReturn([
                PaymentIntentPersister::FIELD_ASSET => PaymentAsset::XMR,
                PaymentIntentPersister::FIELD_NETWORK => 'stagenet',
                PaymentIntentPersister::FIELD_STATUS => 'detected',
            ]);
        $persister->expects(self::once())->method('updateStatus')
            ->with($transactionId, 'confirmed', 'xmr_tx_1', 12, $context, 'evt_xmr_1');

        $paymentState = $this->createMock(PaymentStateService::class);
        $paymentState->expects(self::once())->method('applyManateeStatus')
            ->with($transactionId, 'confirmed', $context, 'sales_channel_1', 'detected')
            ->willReturn(true);

        $events = $this->createMock(WebhookEventStore::class);
        $events->expects(self::once())->method('claim')->with('evt_xmr_1')->willReturn(true);
        $events->expects(self::once())->method('markProcessed')->with('evt_xmr_1');
        $events->expects(self::never())->method('release');

        $controller = new WebhookController(
            $config,
            new WebhookValidator($this->createMock(Logger::class)),
            $persister,
            $paymentState,
            $this->transactionRepository($transactionId, $context),
            $events,
            $this->createMock(Logger::class),
        );

        $response = $controller->webhook($this->signedRequest($body, 'xmr-secret'), $context);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['message' => 'processed'], json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR));
    }

    private function signedRequest(string $body, string $secret): Request
    {
        $timestamp = (string) time();
        $request = Request::create('/manatee/payment/webhook?salesChannelId=sales_channel_1', 'POST', [], [], [], [], $body);
        $request->headers->set('X-Manatee-Event-Id', 'evt_xmr_1');
        $request->headers->set('X-Manatee-Event-Type', 'payment.confirmed');
        $request->headers->set('X-Manatee-Timestamp', $timestamp);
        $request->headers->set('X-Manatee-Signature', 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret));

        return $request;
    }

    private function transactionRepository(string $transactionId, Context $context): EntityRepository
    {
        $order = new OrderEntity();
        $order->setUniqueIdentifier('bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb');
        $order->setSalesChannelId('sales_channel_1');
        $transaction = new OrderTransactionEntity();
        $transaction->setUniqueIdentifier($transactionId);
        $transaction->setOrder($order);
        $result = new EntitySearchResult(
            'order_transaction',
            1,
            new OrderTransactionCollection([$transaction]),
            new AggregationResultCollection(),
            new Criteria([$transactionId]),
            $context,
        );

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('searchIds')->willReturn(IdSearchResult::fromIds([$transactionId], new Criteria([$transactionId]), $context));
        $repository->method('search')->willReturn($result);

        return $repository;
    }
}
