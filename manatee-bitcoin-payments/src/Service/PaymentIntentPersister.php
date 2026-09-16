<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;

class PaymentIntentPersister
{
    public const FIELD_INTENT_ID = 'manatee_payment_intent_id';
    public const FIELD_BITCOIN_ADDRESS = 'manatee_bitcoin_address';
    public const FIELD_PAYMENT_ADDRESS = self::FIELD_BITCOIN_ADDRESS;
    public const FIELD_AMOUNT_SATS = 'manatee_amount_sats';
    public const FIELD_AMOUNT_ATOMIC = 'manatee_amount_atomic';
    public const FIELD_ATOMIC_UNIT = 'manatee_atomic_unit';
    public const FIELD_ASSET = 'manatee_payment_asset';
    public const FIELD_NETWORK = 'manatee_payment_network';
    public const FIELD_FIAT_AMOUNT = 'manatee_fiat_amount';
    public const FIELD_CURRENCY = 'manatee_currency';
    public const FIELD_EXCHANGE_RATE = 'manatee_exchange_rate';
    public const FIELD_RATE_TIMESTAMP = 'manatee_rate_timestamp';
    public const FIELD_PRICING_SOURCE = 'manatee_pricing_source';
    public const FIELD_ENVIRONMENT_MODE = 'manatee_environment_mode';
    public const FIELD_STATUS = 'manatee_payment_status';
    public const FIELD_EXPIRES_AT = 'manatee_expires_at';
    public const FIELD_TXID = 'manatee_txid';
    public const FIELD_CONFIRMATIONS = 'manatee_confirmations';
    public const FIELD_LAST_EVENT_ID = 'manatee_last_event_id';
    public const FIELD_MANUAL_REVIEW = 'manatee_manual_review';
    public const FIELD_MANUAL_REVIEW_REASON = 'manatee_manual_review_reason';
    public const FIELD_RETURN_URL = 'manatee_shopware_return_url';

    public function __construct(
        private readonly EntityRepository $orderTransactionRepository,
        private readonly Connection $connection,
    ) {
    }

    public function persistIntent(string $transactionId, array $intent, Context $context, array $extra = []): void
    {
        $fields = $this->getCustomFields($transactionId, $context);
        $fields[self::FIELD_INTENT_ID] = isset($intent['id']) ? (string) $intent['id'] : null;
        $asset = isset($intent['asset']) && is_string($intent['asset']) ? $intent['asset'] : (string) ($extra['asset'] ?? PaymentAsset::BTC);
        $asset = PaymentAsset::normalize($asset);
        $fields[self::FIELD_ASSET] = $asset;
        $fields[self::FIELD_NETWORK] = isset($intent['network']) ? (string) $intent['network'] : null;
        $fields[self::FIELD_PAYMENT_ADDRESS] = isset($intent['address']) ? (string) $intent['address'] : ($intent['bitcoin_address'] ?? null);
        $fields[self::FIELD_AMOUNT_SATS] = $asset !== PaymentAsset::XMR && isset($intent['amount_sats']) ? (int) $intent['amount_sats'] : null;
        $fields[self::FIELD_AMOUNT_ATOMIC] = $asset === PaymentAsset::XMR && isset($intent['amount_atomic']) && is_string($intent['amount_atomic']) && preg_match('/^[1-9][0-9]*$/', $intent['amount_atomic']) === 1
            ? $intent['amount_atomic']
            : null;
        $fields[self::FIELD_ATOMIC_UNIT] = $asset === PaymentAsset::XMR ? 'piconero' : null;
        $fields[self::FIELD_FIAT_AMOUNT] = isset($intent['fiat_amount']) ? (string) $intent['fiat_amount'] : null;
        $fields[self::FIELD_CURRENCY] = isset($intent['fiat_currency']) ? (string) $intent['fiat_currency'] : null;
        $fields[self::FIELD_EXCHANGE_RATE] = isset($intent['exchange_rate']) ? (string) $intent['exchange_rate'] : null;
        $fields[self::FIELD_RATE_TIMESTAMP] = isset($intent['exchange_rate_timestamp']) ? (string) $intent['exchange_rate_timestamp'] : null;
        $fields[self::FIELD_PRICING_SOURCE] = isset($intent['pricing_source']) ? (string) $intent['pricing_source'] : null;
        $fields[self::FIELD_ENVIRONMENT_MODE] = isset($extra['environment_mode']) ? (string) $extra['environment_mode'] : null;
        $fields[self::FIELD_STATUS] = isset($intent['status']) ? (string) $intent['status'] : 'pending';
        $fields[self::FIELD_EXPIRES_AT] = isset($intent['expires_at']) ? (string) $intent['expires_at'] : null;
        $fields[self::FIELD_RETURN_URL] = isset($extra['return_url']) && is_string($extra['return_url'])
            ? $extra['return_url']
            : null;

        $this->saveCustomFields($transactionId, $fields, $context);

        if (is_string($fields[self::FIELD_INTENT_ID]) && $fields[self::FIELD_INTENT_ID] !== '') {
            $this->savePaymentReference($fields[self::FIELD_INTENT_ID], $transactionId);
        }
    }

    public function updateFromIntent(string $transactionId, array $intent, Context $context): void
    {
        $fields = $this->getCustomFields($transactionId, $context);

        if (isset($intent['status'])) {
            $fields[self::FIELD_STATUS] = (string) $intent['status'];
        }

        if (isset($intent['txid']) && (string) $intent['txid'] !== '') {
            $fields[self::FIELD_TXID] = (string) $intent['txid'];
        }

        if (isset($intent['confirmations'])) {
            $fields[self::FIELD_CONFIRMATIONS] = max(0, (int) $intent['confirmations']);
        }

        foreach ([
            self::FIELD_ASSET => 'asset',
            self::FIELD_NETWORK => 'network',
            self::FIELD_AMOUNT_ATOMIC => 'amount_atomic',
            self::FIELD_ATOMIC_UNIT => 'atomic_unit',
            self::FIELD_FIAT_AMOUNT => 'fiat_amount',
            self::FIELD_CURRENCY => 'fiat_currency',
            self::FIELD_EXCHANGE_RATE => 'exchange_rate',
            self::FIELD_RATE_TIMESTAMP => 'exchange_rate_timestamp',
            self::FIELD_PRICING_SOURCE => 'pricing_source',
            self::FIELD_EXPIRES_AT => 'expires_at',
        ] as $field => $source) {
            if (isset($intent[$source])) {
                $fields[$field] = (string) $intent[$source];
            }
        }

        $this->saveCustomFields($transactionId, $fields, $context);
    }

    public function updateStatus(string $transactionId, string $status, ?string $txid, ?int $confirmations, Context $context, ?string $eventId = null): void
    {
        $fields = $this->getCustomFields($transactionId, $context);
        $fields[self::FIELD_STATUS] = $status;

        if ($txid !== null && $txid !== '') {
            $fields[self::FIELD_TXID] = $txid;
        }

        if ($confirmations !== null) {
            $fields[self::FIELD_CONFIRMATIONS] = max(0, $confirmations);
        }

        if ($eventId !== null && $eventId !== '') {
            $fields[self::FIELD_LAST_EVENT_ID] = $eventId;
        }

        $this->saveCustomFields($transactionId, $fields, $context);
    }

    public function markManualReview(string $transactionId, string $reason, Context $context): void
    {
        $fields = $this->getCustomFields($transactionId, $context);
        $fields[self::FIELD_MANUAL_REVIEW] = true;
        $fields[self::FIELD_MANUAL_REVIEW_REASON] = $reason;

        $this->saveCustomFields($transactionId, $fields, $context);
    }

    public function updateReturnUrl(string $transactionId, ?string $returnUrl, Context $context): void
    {
        if ($returnUrl === null || $returnUrl === '') {
            return;
        }

        $fields = $this->getCustomFields($transactionId, $context);
        $fields[self::FIELD_RETURN_URL] = $returnUrl;
        $this->saveCustomFields($transactionId, $fields, $context);
    }

    public function getIntentId(string $transactionId, Context $context): ?string
    {
        $fields = $this->getCustomFields($transactionId, $context);
        $value = $fields[self::FIELD_INTENT_ID] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function findTransactionIdByPaymentId(string $paymentId, Context $context): ?string
    {
        $transactionId = $this->connection->fetchOne(
            'SELECT `order_transaction_id` FROM `manatee_payment_reference` WHERE `payment_intent_id` = :paymentId',
            ['paymentId' => $paymentId],
        );
        if (is_string($transactionId) && $transactionId !== '') {
            return Uuid::fromBytesToHex($transactionId);
        }

        $criteria = (new Criteria())->addFilter(new EqualsFilter('customFields.' . self::FIELD_INTENT_ID, $paymentId));
        $ids = $this->orderTransactionRepository->searchIds($criteria, $context)->getIds();

        if (isset($ids[0])) {
            $this->savePaymentReference($paymentId, $ids[0]);
        }

        return $ids[0] ?? null;
    }

    public function getCustomFields(string $transactionId, Context $context): array
    {
        $criteria = new Criteria([$transactionId]);
        $transaction = $this->orderTransactionRepository->search($criteria, $context)->getEntities()->first();
        if ($transaction === null || !method_exists($transaction, 'getCustomFields')) {
            return [];
        }

        $fields = $transaction->getCustomFields();
        return is_array($fields) ? $fields : [];
    }

    private function saveCustomFields(string $transactionId, array $fields, Context $context): void
    {
        $this->orderTransactionRepository->update([
            [
                'id' => $transactionId,
                'customFields' => $fields,
            ],
        ], $context);
    }

    private function savePaymentReference(string $paymentId, string $transactionId): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO `manatee_payment_reference`
                    (`payment_intent_id`, `order_transaction_id`, `created_at`)
                VALUES (:paymentId, :transactionId, NOW(3))
                ON DUPLICATE KEY UPDATE
                    `payment_intent_id` = VALUES(`payment_intent_id`),
                    `order_transaction_id` = VALUES(`order_transaction_id`),
                    `updated_at` = NOW(3)
            SQL,
            [
                'paymentId' => $paymentId,
                'transactionId' => Uuid::fromHexToBytes($transactionId),
            ],
            [
                'paymentId' => ParameterType::STRING,
                'transactionId' => ParameterType::BINARY,
            ],
        );
    }
}
