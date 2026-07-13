<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Controller;

use ManateeBitcoinPayments\Service\ApiClient;
use ManateeBitcoinPayments\Service\PaymentIntentPersister;
use ManateeBitcoinPayments\Service\PaymentStateService;
use ManateeBitcoinPayments\Service\QrCode;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Throwable;

class PaymentController extends StorefrontController
{
    public function __construct(
        private readonly ApiClient $apiClient,
        private readonly PaymentIntentPersister $persister,
        private readonly PaymentStateService $paymentStateService,
        private readonly EntityRepository $orderTransactionRepository,
        private readonly RouterInterface $router
    ) {
    }

    public function returnPage(Request $request, SalesChannelContext $salesChannelContext): Response
    {
        $transactionId = (string) $request->query->get('transactionId', '');
        [$rawStatus, $fields] = $this->syncPaymentIntent($transactionId, $salesChannelContext);
        $status = $this->displayStatus($rawStatus);
        $transaction = $transactionId !== '' ? $this->loadTransaction($transactionId, $salesChannelContext->getContext()) : null;
        $order = $transaction?->getOrder();

        $address = (string) ($fields[PaymentIntentPersister::FIELD_BITCOIN_ADDRESS] ?? '');
        $amountSats = isset($fields[PaymentIntentPersister::FIELD_AMOUNT_SATS]) ? (int) $fields[PaymentIntentPersister::FIELD_AMOUNT_SATS] : 0;
        $bitcoinUri = $this->buildBitcoinUri($address, $amountSats);

        return $this->renderStorefront('@ManateeBitcoinPayments/storefront/page/checkout/manatee-return.html.twig', [
            'manateeStatus' => $status,
            'manateePaymentId' => $fields[PaymentIntentPersister::FIELD_INTENT_ID] ?? '',
            'manateeAddress' => $address,
            'manateeAmountSats' => $amountSats > 0 ? (string) $amountSats : '',
            'manateeFiatAmount' => $fields[PaymentIntentPersister::FIELD_FIAT_AMOUNT] ?? '',
            'manateeCurrency' => $fields[PaymentIntentPersister::FIELD_CURRENCY] ?? '',
            'manateeBitcoinUri' => $bitcoinUri,
            'manateeQrCode' => $bitcoinUri !== '' ? QrCode::svgDataUri($bitcoinUri) : '',
            'manateeTxid' => $fields[PaymentIntentPersister::FIELD_TXID] ?? '',
            'manateeConfirmations' => $fields[PaymentIntentPersister::FIELD_CONFIRMATIONS] ?? null,
            'manateeExpiresAt' => $fields[PaymentIntentPersister::FIELD_EXPIRES_AT] ?? '',
            'manateeOrder' => $order instanceof OrderEntity ? $order : null,
            'manateeStatusUrl' => $transactionId !== ''
                ? $this->router->generate('frontend.manatee.payment.status', ['transactionId' => $transactionId], UrlGeneratorInterface::ABSOLUTE_URL)
                : '',
            'orderOverviewUrl' => $this->router->generate('frontend.account.order.page', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    public function status(Request $request, SalesChannelContext $salesChannelContext): JsonResponse
    {
        $transactionId = (string) $request->query->get('transactionId', '');
        [$rawStatus, $fields] = $this->syncPaymentIntent($transactionId, $salesChannelContext);
        $status = $this->displayStatus($rawStatus);

        return new JsonResponse([
            'status' => $status,
            'rawStatus' => $rawStatus,
            'isTerminal' => $this->isTerminalStatus($status),
            'txid' => (string) ($fields[PaymentIntentPersister::FIELD_TXID] ?? ''),
            'confirmations' => isset($fields[PaymentIntentPersister::FIELD_CONFIRMATIONS])
                ? max(0, (int) $fields[PaymentIntentPersister::FIELD_CONFIRMATIONS])
                : null,
        ]);
    }

    public function cancel(): Response
    {
        return $this->redirectToRoute('frontend.account.order.page');
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function syncPaymentIntent(string $transactionId, SalesChannelContext $salesChannelContext): array
    {
        if ($transactionId === '') {
            return ['pending', []];
        }

        $context = $salesChannelContext->getContext();
        $fields = $this->persister->getCustomFields($transactionId, $context);
        $status = isset($fields[PaymentIntentPersister::FIELD_STATUS]) ? (string) $fields[PaymentIntentPersister::FIELD_STATUS] : 'pending';
        $intentId = $this->persister->getIntentId($transactionId, $context);

        if ($intentId === null) {
            return [$status, $fields];
        }

        try {
            $intent = $this->apiClient->getPaymentIntent($intentId, $salesChannelContext->getSalesChannelId());
            $status = isset($intent['status']) ? (string) $intent['status'] : $status;
            $this->persister->updateFromIntent($transactionId, $intent, $context);
            $this->paymentStateService->applyManateeStatus($transactionId, $status, $context, $salesChannelContext->getSalesChannelId());
            $fields = $this->persister->getCustomFields($transactionId, $context);
        } catch (Throwable) {
            // Keep the last persisted local status when the API cannot be reached.
        }

        return [$status, $fields];
    }

    private function loadTransaction(string $transactionId, Context $context): ?OrderTransactionEntity
    {
        $criteria = (new Criteria([$transactionId]))
            ->addAssociation('order.currency')
            ->addAssociation('order.lineItems')
            ->addAssociation('order.billingAddress.country')
            ->addAssociation('order.billingAddress.countryState')
            ->addAssociation('order.deliveries.shippingMethod')
            ->addAssociation('order.deliveries.shippingOrderAddress.country')
            ->addAssociation('order.deliveries.shippingOrderAddress.countryState')
            ->addAssociation('order.transactions.paymentMethod');

        $transaction = $this->orderTransactionRepository->search($criteria, $context)->first();

        return $transaction instanceof OrderTransactionEntity ? $transaction : null;
    }

    private function displayStatus(string $status): string
    {
        return match ($status) {
            'created', 'waiting_for_payment' => 'pending',
            'seen_in_mempool', 'confirming', 'detected' => 'detected',
            'paid', 'confirmed' => 'confirmed',
            'expired' => 'expired',
            'failed' => 'failed',
            'cancelled' => 'cancelled',
            default => 'pending',
        };
    }

    private function isTerminalStatus(string $status): bool
    {
        return in_array($status, ['confirmed', 'expired', 'failed', 'cancelled'], true);
    }

    private function buildBitcoinUri(string $address, int $amountSats): string
    {
        if ($address === '' || $amountSats <= 0) {
            return '';
        }

        $amountBtc = number_format($amountSats / 100_000_000, 8, '.', '');
        return 'bitcoin:' . rawurlencode($address) . '?amount=' . rawurlencode($amountBtc);
    }
}
