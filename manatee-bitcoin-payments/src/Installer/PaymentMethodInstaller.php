<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Installer;

use ManateeBitcoinPayments\Payment\ManateeAsyncPaymentHandler;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;

class PaymentMethodInstaller
{
    public function __construct(private readonly EntityRepository $paymentMethodRepository)
    {
    }

    public function install(Context $context): void
    {
        $id = $this->getPaymentMethodId($context);

        $payload = [
            'handlerIdentifier' => ManateeAsyncPaymentHandler::class,
            'technicalName' => 'manatee_bitcoin',
            'name' => 'Bitcoin',
            'description' => 'Pay with Bitcoin via Manatee.',
            'active' => true,
            'translations' => [
                'de-DE' => [
                    'name' => 'Bitcoin',
                    'description' => 'Mit Bitcoin über Manatee bezahlen.',
                ],
                'en-GB' => [
                    'name' => 'Bitcoin',
                    'description' => 'Pay with Bitcoin via Manatee.',
                ],
            ],
        ];

        if ($id !== null) {
            $payload['id'] = $id;
        }

        $this->paymentMethodRepository->upsert([$payload], $context);
    }

    public function activate(Context $context): void
    {
        $this->setActive(true, $context);
    }

    public function deactivate(Context $context): void
    {
        $this->setActive(false, $context);
    }

    public function uninstall(Context $context): void
    {
        $this->deactivate($context);
    }

    private function setActive(bool $active, Context $context): void
    {
        $id = $this->getPaymentMethodId($context);
        if ($id === null) {
            if ($active) {
                $this->install($context);
            }
            return;
        }

        $this->paymentMethodRepository->update([
            [
                'id' => $id,
                'active' => $active,
            ],
        ], $context);
    }

    private function getPaymentMethodId(Context $context): ?string
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('handlerIdentifier', ManateeAsyncPaymentHandler::class));
        $ids = $this->paymentMethodRepository->searchIds($criteria, $context)->getIds();

        return $ids[0] ?? null;
    }
}
