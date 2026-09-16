<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Installer;

use Doctrine\DBAL\Connection;
use ManateeBitcoinPayments\Payment\ManateeAsyncPaymentHandler;
use ManateeBitcoinPayments\Service\ManateeCustomFields;
use ManateeBitcoinPayments\Service\PaymentAsset;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\CustomField\CustomFieldTypes;

class PaymentMethodInstaller
{
    private const CUSTOM_FIELD_SET_ID = 'manatee_order_payment_review';

    public function __construct(
        private readonly EntityRepository $paymentMethodRepository,
        private readonly EntityRepository $customFieldSetRepository,
        private readonly Connection $connection,
    ) {
    }

    public function install(Context $context): void
    {
        foreach (PaymentAsset::all() as $asset) {
            $this->installPaymentMethod($asset, $context);
        }
        $this->installCustomFields($context);
    }

    private function installPaymentMethod(string $asset, Context $context): void
    {
        $id = $this->getPaymentMethodId($asset, $context);
        $name = PaymentAsset::label($asset);
        $description = 'Pay with ' . $name . ' via Manatee.';
        $germanDescription = match ($asset) {
            PaymentAsset::BCH => 'Mit Bitcoin Cash über Manatee bezahlen.',
            PaymentAsset::XMR => 'Mit Monero über Manatee bezahlen.',
            default => 'Mit Bitcoin über Manatee bezahlen.',
        };
        $payload = [
            'handlerIdentifier' => ManateeAsyncPaymentHandler::class,
            'technicalName' => PaymentAsset::technicalName($asset),
            'name' => $name,
            'description' => $description,
            'translations' => [
                'de-DE' => [
                    'name' => $name,
                    'description' => $germanDescription,
                ],
                'en-GB' => [
                    'name' => $name,
                    'description' => $description,
                ],
            ],
        ];

        if ($id !== null) {
            $payload['id'] = $id;
        } else {
            $payload['active'] = true;
        }

        $this->paymentMethodRepository->upsert([$payload], $context);
    }

    private function installCustomFields(Context $context): void
    {
        $this->customFieldSetRepository->upsert([
            [
                'id' => Uuid::fromStringToHex(self::CUSTOM_FIELD_SET_ID),
                'name' => 'manatee_order_payment_review',
                'config' => [
                    'label' => [
                        'en-GB' => 'Manatee payment review',
                        'de-DE' => 'Manatee Zahlungsprüfung',
                    ],
                ],
                'relations' => [
                    ['entityName' => 'order'],
                ],
                'customFields' => [
                    [
                        'id' => Uuid::fromStringToHex(ManateeCustomFields::ORDER_MANUAL_REVIEW_REQUIRED),
                        'name' => ManateeCustomFields::ORDER_MANUAL_REVIEW_REQUIRED,
                        'type' => CustomFieldTypes::BOOL,
                        'config' => [
                            'label' => [
                                'en-GB' => 'Manual review required',
                                'de-DE' => 'Manuelle Prüfung erforderlich',
                            ],
                            'customFieldPosition' => 1,
                        ],
                    ],
                    [
                        'id' => Uuid::fromStringToHex(ManateeCustomFields::ORDER_MANUAL_REVIEW_MESSAGE),
                        'name' => ManateeCustomFields::ORDER_MANUAL_REVIEW_MESSAGE,
                        'type' => CustomFieldTypes::TEXT,
                        'config' => [
                            'label' => [
                                'en-GB' => 'Review note',
                                'de-DE' => 'Prüfhinweis',
                            ],
                            'componentName' => 'sw-textarea-field',
                            'customFieldPosition' => 2,
                        ],
                    ],
                    [
                        'id' => Uuid::fromStringToHex(ManateeCustomFields::ORDER_MANUAL_REVIEW_PAYMENT_ID),
                        'name' => ManateeCustomFields::ORDER_MANUAL_REVIEW_PAYMENT_ID,
                        'type' => CustomFieldTypes::TEXT,
                        'config' => [
                            'label' => [
                                'en-GB' => 'Manatee payment ID',
                                'de-DE' => 'Manatee Payment ID',
                            ],
                            'customFieldPosition' => 3,
                        ],
                    ],
                    [
                        'id' => Uuid::fromStringToHex(ManateeCustomFields::ORDER_MANUAL_REVIEW_PAYMENT_STATUS),
                        'name' => ManateeCustomFields::ORDER_MANUAL_REVIEW_PAYMENT_STATUS,
                        'type' => CustomFieldTypes::TEXT,
                        'config' => [
                            'label' => [
                                'en-GB' => 'Manatee payment status',
                                'de-DE' => 'Manatee Zahlungsstatus',
                            ],
                            'customFieldPosition' => 4,
                        ],
                    ],
                    [
                        'id' => Uuid::fromStringToHex(ManateeCustomFields::ORDER_MANUAL_REVIEW_REASON),
                        'name' => ManateeCustomFields::ORDER_MANUAL_REVIEW_REASON,
                        'type' => CustomFieldTypes::TEXT,
                        'config' => [
                            'label' => [
                                'en-GB' => 'Review reason',
                                'de-DE' => 'Prüfgrund',
                            ],
                            'customFieldPosition' => 5,
                        ],
                    ],
                ],
            ],
        ], $context);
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
        $this->customFieldSetRepository->delete([
            ['id' => Uuid::fromStringToHex(self::CUSTOM_FIELD_SET_ID)],
        ], $context);
        $this->connection->executeStatement('DROP TABLE IF EXISTS `manatee_webhook_event`');
        $this->connection->executeStatement('DROP TABLE IF EXISTS `manatee_payment_reference`');
    }

    private function setActive(bool $active, Context $context): void
    {
        $updates = [];
        foreach (PaymentAsset::all() as $asset) {
            $id = $this->getPaymentMethodId($asset, $context);
            if ($id === null) {
                if ($active) {
                    $this->installPaymentMethod($asset, $context);
                }
                continue;
            }

            $updates[] = ['id' => $id, 'active' => $active];
        }

        if ($updates !== []) {
            $this->paymentMethodRepository->update($updates, $context);
        }
    }

    private function getPaymentMethodId(string $asset, Context $context): ?string
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('technicalName', PaymentAsset::technicalName($asset)));
        $ids = $this->paymentMethodRepository->searchIds($criteria, $context)->getIds();

        return $ids[0] ?? null;
    }
}
