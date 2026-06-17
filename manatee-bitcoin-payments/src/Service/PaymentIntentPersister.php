<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Service;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;

class PaymentIntentPersister
{
    public const FIELD_INTENT_ID = 'manatee_payment_intent_id';
    public const FIELD_BITCOIN_ADDRESS = 'manatee_bitcoin_address';
    public const FIELD_AMOUNT_SATS = 'manatee_amount_sats';
    public const FIELD_STATUS = 'manatee_payment_status';
    public const FIELD_EXPIRES_AT = 'manatee_expires_at';
    public const FIELD_TXID = 'manatee_txid';
    public const FIELD_CONFIRMATIONS = 'manatee_confirmations';
    public const FIELD_LAST_EVENT_ID = 'manatee_last_event_id';

    public function __construct(private readonly EntityRepository $orderTransactionRepository)
    {
    }

    public function persistIntent(string $transactionId, array $intent, Context $context): void
    {
        $fields = $this->getCustomFields($transactionId, $context);
        $fields[self::FIELD_INTENT_ID] = isset($intent['id']) ? (string) $intent['id'] : null;
        $fields[self::FIELD_BITCOIN_ADDRESS] = isset($intent['address']) ? (string) $intent['address'] : ($intent['bitcoin_address'] ?? null);
        $fields[self::FIELD_AMOUNT_SATS] = isset($intent['amount_sats']) ? (int) $intent['amount_sats'] : null;
        $fields[self::FIELD_STATUS] = isset($intent['status']) ? (string) $intent['status'] : 'pending';
        $fields[self::FIELD_EXPIRES_AT] = isset($intent['expires_at']) ? (string) $intent['expires_at'] : null;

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

    public function getIntentId(string $transactionId, Context $context): ?string
    {
        $fields = $this->getCustomFields($transactionId, $context);
        $value = $fields[self::FIELD_INTENT_ID] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function findTransactionIdByPaymentId(string $paymentId, Context $context): ?string
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('customFields.' . self::FIELD_INTENT_ID, $paymentId));
        $ids = $this->orderTransactionRepository->searchIds($criteria, $context)->getIds();

        return $ids[0] ?? null;
    }

    public function getCustomFields(string $transactionId, Context $context): array
    {
        $criteria = new Criteria([$transactionId]);
        $transaction = $this->orderTransactionRepository->search($criteria, $context)->first();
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
}
