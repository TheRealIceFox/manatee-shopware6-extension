<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Controller;

use DateTimeImmutable;
use Exception;
use ManateeBitcoinPayments\Service\PaymentIntentPersister;
use ManateeBitcoinPayments\Service\QrCode;
use ManateeBitcoinPayments\Service\ReturnTokenService;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

class PaymentController extends StorefrontController
{
    public function __construct(
        private readonly PaymentIntentPersister $persister,
        private readonly EntityRepository $orderTransactionRepository,
        private readonly RouterInterface $router,
        private readonly ReturnTokenService $returnTokenService,
    ) {
    }

    public function returnPage(Request $request, SalesChannelContext $salesChannelContext): Response
    {
        [$transactionId, $expiresAt, $token] = $this->validatedRequestParameters($request, $salesChannelContext);
        $transaction = $this->loadTransaction($transactionId, $salesChannelContext->getContext());
        if ($transaction?->getOrder()?->getSalesChannelId() !== $salesChannelContext->getSalesChannelId()) {
            throw new NotFoundHttpException();
        }

        [$rawStatus, $fields] = $this->localPaymentIntent($transactionId, $salesChannelContext->getContext());
        $status = $this->displayStatus($rawStatus);
        $order = $transaction->getOrder();
        $orderCancelledAfterPayment = $this->isOrderCancelledAfterPayment($order, $status, $fields);

        $address = (string) ($fields[PaymentIntentPersister::FIELD_BITCOIN_ADDRESS] ?? '');
        $amountSats = isset($fields[PaymentIntentPersister::FIELD_AMOUNT_SATS]) ? (int) $fields[PaymentIntentPersister::FIELD_AMOUNT_SATS] : 0;
        $bitcoinUri = $this->buildBitcoinUri($address, $amountSats);

        $response = $this->renderStorefront('@ManateeBitcoinPayments/storefront/page/checkout/manatee-return.html.twig', [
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
            'manateeExpiresAt' => $this->dateTime($fields[PaymentIntentPersister::FIELD_EXPIRES_AT] ?? null),
            'manateeOrderNumber' => $order->getOrderNumber(),
            'manateeOrderTotal' => $order->getAmountTotal(),
            'manateeOrderCurrency' => $order->getCurrency()?->getIsoCode(),
            'manateeOrderCancelledAfterPayment' => $orderCancelledAfterPayment,
            'manateePollUntil' => $expiresAt,
            'manateeStatusUrl' => $transactionId !== ''
                ? $this->router->generate('frontend.manatee.payment.status', [
                    'transactionId' => $transactionId,
                    'expires' => $expiresAt,
                    'token' => $token,
                ], UrlGeneratorInterface::ABSOLUTE_URL)
                : '',
            'manateeFinalizeUrl' => (string) ($fields[PaymentIntentPersister::FIELD_RETURN_URL] ?? ''),
            'orderOverviewUrl' => $this->router->generate('frontend.account.order.page', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
        $response->setPrivate();
        $response->setMaxAge(0);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    public function status(Request $request, SalesChannelContext $salesChannelContext): JsonResponse
    {
        [$transactionId] = $this->validatedRequestParameters($request, $salesChannelContext);
        $transaction = $this->loadTransaction($transactionId, $salesChannelContext->getContext());
        if ($transaction?->getOrder()?->getSalesChannelId() !== $salesChannelContext->getSalesChannelId()) {
            throw new NotFoundHttpException();
        }

        [$rawStatus, $fields] = $this->localPaymentIntent($transactionId, $salesChannelContext->getContext());
        $status = $this->displayStatus($rawStatus);
        $orderCancelledAfterPayment = $this->isOrderCancelledAfterPayment($transaction->getOrder(), $status, $fields);

        $response = new JsonResponse([
            'status' => $status,
            'rawStatus' => $rawStatus,
            'isTerminal' => $this->isTerminalStatus($status),
            'orderCancelledAfterPayment' => $orderCancelledAfterPayment,
            'txid' => (string) ($fields[PaymentIntentPersister::FIELD_TXID] ?? ''),
            'confirmations' => isset($fields[PaymentIntentPersister::FIELD_CONFIRMATIONS])
                ? max(0, (int) $fields[PaymentIntentPersister::FIELD_CONFIRMATIONS])
                : null,
        ]);
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function localPaymentIntent(string $transactionId, Context $context): array
    {
        if ($transactionId === '') {
            return ['pending', []];
        }

        $fields = $this->persister->getCustomFields($transactionId, $context);
        $status = isset($fields[PaymentIntentPersister::FIELD_STATUS]) ? (string) $fields[PaymentIntentPersister::FIELD_STATUS] : 'pending';

        return [$status, $fields];
    }

    private function loadTransaction(string $transactionId, Context $context): ?OrderTransactionEntity
    {
        $criteria = (new Criteria([$transactionId]))
            ->addAssociation('order.currency')
            ->addAssociation('order.stateMachineState');

        $transaction = $this->orderTransactionRepository->search($criteria, $context)->first();

        return $transaction instanceof OrderTransactionEntity ? $transaction : null;
    }

    /** @return array{0: string, 1: int, 2: string} */
    private function validatedRequestParameters(Request $request, SalesChannelContext $salesChannelContext): array
    {
        $transactionId = trim((string) $request->query->get('transactionId', ''));
        $expires = trim((string) $request->query->get('expires', ''));
        $token = trim((string) $request->query->get('token', ''));

        if (!ctype_digit($expires)) {
            throw new NotFoundHttpException();
        }

        $expiresAt = (int) $expires;
        if (!$this->returnTokenService->isValid(
            $transactionId,
            $salesChannelContext->getSalesChannelId(),
            $expiresAt,
            $token,
        )) {
            throw new NotFoundHttpException();
        }

        return [$transactionId, $expiresAt, $token];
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

    /**
     * @param array<string, mixed> $fields
     */
    private function isOrderCancelledAfterPayment(?OrderEntity $order, string $status, array $fields): bool
    {
        if (!in_array($status, ['detected', 'confirmed'], true)) {
            return false;
        }

        if ($order?->getStateMachineState()?->getTechnicalName() === OrderStates::STATE_CANCELLED) {
            return true;
        }

        $reason = $fields[PaymentIntentPersister::FIELD_MANUAL_REVIEW_REASON] ?? null;

        return is_string($reason) && str_starts_with($reason, 'order_cancelled_after_payment_');
    }

    private function buildBitcoinUri(string $address, int $amountSats): string
    {
        if ($address === '' || $amountSats <= 0) {
            return '';
        }

        $amountBtc = number_format($amountSats / 100_000_000, 8, '.', '');
        return 'bitcoin:' . rawurlencode($address) . '?amount=' . rawurlencode($amountBtc);
    }

    private function dateTime(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Exception) {
            return null;
        }
    }
}
