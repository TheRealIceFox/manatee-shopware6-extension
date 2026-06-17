<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Controller;

use ManateeBitcoinPayments\Service\ApiClient;
use ManateeBitcoinPayments\Service\PaymentIntentPersister;
use ManateeBitcoinPayments\Service\PaymentStateService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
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
        private readonly RouterInterface $router
    ) {
    }

    public function returnPage(Request $request, SalesChannelContext $salesChannelContext): Response
    {
        $transactionId = (string) $request->query->get('transactionId', '');
        $status = 'pending';
        $fields = [];

        if ($transactionId !== '') {
            $fields = $this->persister->getCustomFields($transactionId, $salesChannelContext->getContext());
            $intentId = $this->persister->getIntentId($transactionId, $salesChannelContext->getContext());
            if ($intentId !== null) {
                try {
                    $intent = $this->apiClient->getPaymentIntent($intentId, $salesChannelContext->getSalesChannelId());
                    $status = isset($intent['status']) ? (string) $intent['status'] : 'pending';
                    $this->persister->updateStatus(
                        $transactionId,
                        $status,
                        isset($intent['txid']) ? (string) $intent['txid'] : null,
                        isset($intent['confirmations']) ? (int) $intent['confirmations'] : null,
                        $salesChannelContext->getContext()
                    );
                    $this->paymentStateService->applyManateeStatus($transactionId, $status, $salesChannelContext->getContext(), $salesChannelContext->getSalesChannelId());
                } catch (Throwable) {
                    $status = 'pending';
                }
            }
        }

        return $this->renderStorefront('@ManateeBitcoinPayments/storefront/page/checkout/manatee-return.html.twig', [
            'manateeStatus' => $status,
            'manateeAddress' => $fields[PaymentIntentPersister::FIELD_BITCOIN_ADDRESS] ?? '',
            'manateeAmountSats' => $fields[PaymentIntentPersister::FIELD_AMOUNT_SATS] ?? '',
            'manateeExpiresAt' => $fields[PaymentIntentPersister::FIELD_EXPIRES_AT] ?? '',
            'orderOverviewUrl' => $this->router->generate('frontend.account.order.page', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    public function cancel(): Response
    {
        return $this->redirectToRoute('frontend.account.order.page');
    }
}
