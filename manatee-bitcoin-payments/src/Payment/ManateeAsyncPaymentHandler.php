<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Payment;

use ManateeBitcoinPayments\Service\ApiClient;
use ManateeBitcoinPayments\Service\ConfigService;
use ManateeBitcoinPayments\Service\Logger;
use ManateeBitcoinPayments\Service\PaymentAsset;
use ManateeBitcoinPayments\Service\PaymentIntentPersister;
use ManateeBitcoinPayments\Service\PaymentStateService;
use ManateeBitcoinPayments\Service\ReturnTokenService;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AbstractPaymentHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerType;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Struct\Struct;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Throwable;

class ManateeAsyncPaymentHandler extends AbstractPaymentHandler
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly ApiClient $apiClient,
        private readonly PaymentIntentPersister $persister,
        private readonly PaymentStateService $paymentStateService,
        private readonly EntityRepository $orderTransactionRepository,
        private readonly ReturnTokenService $returnTokenService,
        private readonly RouterInterface $router,
        private readonly Logger $logger,
    ) {
    }

    public function supports(PaymentHandlerType $type, string $paymentMethodId, Context $context): bool
    {
        return false;
    }

    public function pay(
        Request $request,
        PaymentTransactionStruct $transaction,
        Context $context,
        ?Struct $validateStruct,
    ): ?RedirectResponse {
        $transactionId = $transaction->getOrderTransactionId();
        $orderTransaction = $this->loadTransaction($transactionId, $context);
        $order = $orderTransaction->getOrder();
        if (!$order instanceof OrderEntity) {
            throw PaymentException::invalidTransaction($transactionId);
        }

        $salesChannelId = $order->getSalesChannelId();
        if (!$this->configService->isEnabled($salesChannelId)) {
            throw PaymentException::asyncProcessInterrupted($transactionId, 'Manatee crypto payments are disabled.');
        }

        $asset = $this->paymentAsset($orderTransaction);

        try {
            $this->configService->assertPaymentConfiguration($salesChannelId, $asset);
        } catch (Throwable $exception) {
            throw PaymentException::asyncProcessInterrupted($transactionId, 'Manatee crypto payments are not configured.');
        }

        try {
            $existingIntentId = $this->persister->getIntentId($transactionId, $context);
            if ($existingIntentId === null) {
                $intent = $this->apiClient->createPaymentIntent(
                    $this->buildPayload($orderTransaction, $order, $salesChannelId, $asset),
                    'manatee_sw6_transaction_' . $transactionId,
                    $salesChannelId,
                    $asset,
                );

                $this->persister->persistIntent($transactionId, $intent, $context, [
                    'environment_mode' => $asset === PaymentAsset::XMR
                        ? $this->configService->getXmrEnvironmentMode($salesChannelId)
                        : $this->configService->getEnvironmentMode($salesChannelId),
                    'return_url' => $transaction->getReturnUrl(),
                    'asset' => $asset,
                ]);
            } else {
                $this->persister->updateReturnUrl($transactionId, $transaction->getReturnUrl(), $context);
            }

            $fields = $this->persister->getCustomFields($transactionId, $context);
            $persistedStatus = isset($fields[PaymentIntentPersister::FIELD_STATUS])
                ? (string) $fields[PaymentIntentPersister::FIELD_STATUS]
                : 'pending';
            if (!$this->paymentStateService->applyManateeStatus(
                $transactionId,
                $persistedStatus,
                $context,
                $salesChannelId,
                $persistedStatus,
            )) {
                $this->paymentStateService->markInProgress($transactionId, $context);
            }

            return new RedirectResponse($this->buildReturnPageUrl($transactionId, $salesChannelId));
        } catch (Throwable $exception) {
            $this->logger->error('Could not create Manatee payment intent.', [
                'order_id' => $order->getId(),
                'transaction_id' => $transactionId,
                'error' => $exception->getMessage(),
            ]);

            throw PaymentException::asyncProcessInterrupted(
                $transactionId,
                'Crypto payment could not be started.',
                $exception,
            );
        }
    }

    public function finalize(Request $request, PaymentTransactionStruct $transaction, Context $context): void
    {
        $transactionId = $transaction->getOrderTransactionId();
        $orderTransaction = $this->loadTransaction($transactionId, $context);
        $salesChannelId = $orderTransaction->getOrder()?->getSalesChannelId();
        $intentId = $this->persister->getIntentId($transactionId, $context);
        if ($intentId === null) {
            throw PaymentException::asyncFinalizeInterrupted($transactionId, 'Manatee payment intent is missing.');
        }

        $fields = $this->persister->getCustomFields($transactionId, $context);
        $persistedStatus = isset($fields[PaymentIntentPersister::FIELD_STATUS])
            ? (string) $fields[PaymentIntentPersister::FIELD_STATUS]
            : null;
        if ($this->paymentStateService->hasState($transactionId, ['paid'], $context)) {
            return;
        }

        if (in_array($persistedStatus, ['confirmed', 'paid'], true)) {
            $this->paymentStateService->applyManateeStatus(
                $transactionId,
                $persistedStatus,
                $context,
                $salesChannelId,
                $persistedStatus,
            );
            return;
        }

        try {
            $asset = isset($fields[PaymentIntentPersister::FIELD_ASSET])
                ? PaymentAsset::normalize((string) $fields[PaymentIntentPersister::FIELD_ASSET])
                : PaymentAsset::BTC;
            $intent = $this->apiClient->getPaymentIntent($intentId, $salesChannelId, $asset);
            $status = isset($intent['status']) ? (string) $intent['status'] : 'pending';
            if ($this->paymentStateService->applyManateeStatus(
                $transactionId,
                $status,
                $context,
                $salesChannelId,
                $persistedStatus,
            )) {
                $this->persister->updateFromIntent($transactionId, $intent, $context);
            }
        } catch (Throwable $exception) {
            throw PaymentException::asyncFinalizeInterrupted(
                $transactionId,
                'Crypto payment status could not be verified.',
                $exception,
            );
        }
    }

    private function loadTransaction(string $transactionId, Context $context): OrderTransactionEntity
    {
        $criteria = (new Criteria([$transactionId]))
            ->addAssociation('order.currency')
            ->addAssociation('paymentMethod');
        $transaction = $this->orderTransactionRepository->search($criteria, $context)->getEntities()->first();

        if (!$transaction instanceof OrderTransactionEntity) {
            throw PaymentException::invalidTransaction($transactionId);
        }

        return $transaction;
    }

    private function buildPayload(OrderTransactionEntity $transaction, OrderEntity $order, string $salesChannelId, string $asset): array
    {
        $totalPrice = $transaction->getAmount()->getTotalPrice();
        $currencyCode = strtoupper((string) $order->getCurrency()?->getIsoCode());
        if ($totalPrice <= 0 || $currencyCode === '') {
            throw PaymentException::asyncProcessInterrupted(
                $transaction->getId(),
                'Shopware order amount or currency is invalid.',
            );
        }

        if (abs($totalPrice - round($totalPrice, 2)) > 0.0000001) {
            throw PaymentException::asyncProcessInterrupted(
                $transaction->getId(),
                'The selected currency amount cannot be represented with two decimal places.',
            );
        }

        return [
            'fiat_amount' => number_format($totalPrice, 2, '.', ''),
            'fiat_currency' => $currencyCode,
            'webhook_url' => $this->router->generate(
                'frontend.manatee.payment.webhook',
                ['salesChannelId' => $salesChannelId],
                UrlGeneratorInterface::ABSOLUTE_URL,
            ),
            'required_confirmations' => $this->configService->getConfirmationsRequired($salesChannelId, $asset),
            'expires_in' => $this->configService->getPaymentExpiryMinutes($salesChannelId) * 60,
            'underpayment_tolerance_ppm' => 0,
            'reference' => 'shopware_order_' . $order->getOrderNumber() . '_transaction_' . $transaction->getId(),
        ];
    }

    private function buildReturnPageUrl(string $transactionId, string $salesChannelId): string
    {
        $expiresAt = time() + max(
            7200,
            ($this->configService->getPaymentExpiryMinutes($salesChannelId) * 60) + 3600,
        );

        return $this->router->generate(
            'frontend.manatee.payment.return',
            [
                'transactionId' => $transactionId,
                'expires' => $expiresAt,
                'token' => $this->returnTokenService->create($transactionId, $salesChannelId, $expiresAt),
            ],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );
    }

    private function paymentAsset(OrderTransactionEntity $transaction): string
    {
        return PaymentAsset::fromTechnicalName($transaction->getPaymentMethod()?->getTechnicalName());
    }
}
