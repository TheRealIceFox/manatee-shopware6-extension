<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Payment;

use ManateeBitcoinPayments\Service\ApiClient;
use ManateeBitcoinPayments\Service\ConfigService;
use ManateeBitcoinPayments\Service\Logger;
use ManateeBitcoinPayments\Service\PaymentIntentPersister;
use ManateeBitcoinPayments\Service\PaymentStateService;
use RuntimeException;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AsyncPaymentHandlerInterface;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AsyncPaymentTransactionStruct;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Throwable;

class ManateeAsyncPaymentHandler implements AsyncPaymentHandlerInterface
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly ApiClient $apiClient,
        private readonly PaymentIntentPersister $persister,
        private readonly PaymentStateService $paymentStateService,
        private readonly RouterInterface $router,
        private readonly Logger $logger
    ) {
    }

    public function pay(
        AsyncPaymentTransactionStruct $transaction,
        RequestDataBag $dataBag,
        SalesChannelContext $salesChannelContext
    ): RedirectResponse {
        $salesChannelId = $salesChannelContext->getSalesChannelId();
        if (!$this->configService->isEnabled($salesChannelId)) {
            throw new RuntimeException('Manatee Bitcoin payments are disabled.');
        }

        if ($this->configService->getApiBaseUrl($salesChannelId) === '' || $this->configService->getApiKey($salesChannelId) === '') {
            throw new RuntimeException('Manatee Bitcoin payments are not configured.');
        }

        $orderTransaction = $transaction->getOrderTransaction();
        $order = $transaction->getOrder();
        $transactionId = $orderTransaction->getId();
        $existingIntentId = $this->persister->getIntentId($transactionId, $salesChannelContext->getContext());
        if ($existingIntentId !== null) {
            return new RedirectResponse($this->buildReturnPageUrl($transactionId));
        }

        try {
            $payload = $this->buildPayload($transaction, $salesChannelContext);
            $intent = $this->apiClient->createPaymentIntent(
                $payload,
                'manatee_sw6_transaction_' . $transactionId,
                $salesChannelId
            );

            $this->persister->persistIntent($transactionId, $intent, $salesChannelContext->getContext());
            $this->paymentStateService->markInProgress($transactionId, $salesChannelContext->getContext());

            return new RedirectResponse($this->buildReturnPageUrl($transactionId));
        } catch (Throwable $exception) {
            $this->logger->error('Could not create Manatee payment intent.', [
                'order_id' => $order->getId(),
                'transaction_id' => $transactionId,
                'error' => $exception->getMessage(),
            ]);

            throw new RuntimeException('Bitcoin payment could not be started.');
        }
    }

    public function finalize(
        AsyncPaymentTransactionStruct $transaction,
        Request $request,
        SalesChannelContext $salesChannelContext
    ): void {
        $transactionId = $transaction->getOrderTransaction()->getId();
        $intentId = $this->persister->getIntentId($transactionId, $salesChannelContext->getContext());
        if ($intentId === null) {
            throw new RuntimeException('Manatee payment intent is missing.');
        }

        $intent = $this->apiClient->getPaymentIntent($intentId, $salesChannelContext->getSalesChannelId());
        $status = isset($intent['status']) ? (string) $intent['status'] : 'pending';
        $txid = isset($intent['txid']) ? (string) $intent['txid'] : null;
        $confirmations = isset($intent['confirmations']) ? (int) $intent['confirmations'] : null;

        $this->persister->updateStatus($transactionId, $status, $txid, $confirmations, $salesChannelContext->getContext());
        $this->paymentStateService->applyManateeStatus($transactionId, $status, $salesChannelContext->getContext(), $salesChannelContext->getSalesChannelId());
    }

    private function buildPayload(AsyncPaymentTransactionStruct $transaction, SalesChannelContext $salesChannelContext): array
    {
		$orderTransaction = $transaction->getOrderTransaction();
		$order = $transaction->getOrder();
		$amountSats = $this->calculateAmountSats($orderTransaction->getAmount()->getTotalPrice(), $salesChannelContext->getSalesChannelId());
        if ($amountSats <= 0) {
            throw new RuntimeException('Sats per currency unit is not configured.');
        }

        return [
            'amount_sats' => $amountSats,
            'webhook_url' => $this->generateUrl('frontend.manatee.payment.webhook'),
            'required_confirmations' => $this->configService->getConfirmationsRequired($salesChannelContext->getSalesChannelId()),
            'expires_in' => $this->configService->getPaymentExpiryMinutes($salesChannelContext->getSalesChannelId()) * 60,
            'underpayment_tolerance_ppm' => 0,
            'reference' => 'shopware_order_' . $order->getOrderNumber() . '_transaction_' . $orderTransaction->getId(),
        ];
    }

    private function generateUrl(string $route): string
    {
        return $this->router->generate($route, [], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    private function buildReturnPageUrl(string $transactionId): string
    {
        return $this->router->generate(
            'frontend.manatee.payment.return',
            ['transactionId' => $transactionId],
            UrlGeneratorInterface::ABSOLUTE_URL
        );
    }

    private function calculateAmountSats(float $totalPrice, ?string $salesChannelId): int
    {
        $satsPerCurrencyUnit = $this->configService->getSatsPerCurrencyUnit($salesChannelId);
        if ($satsPerCurrencyUnit <= 0) {
            return 0;
        }

        return max(1, (int) round($totalPrice * $satsPerCurrencyUnit));
    }
}
