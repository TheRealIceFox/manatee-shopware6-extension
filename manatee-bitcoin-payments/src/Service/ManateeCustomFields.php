<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Service;

final class ManateeCustomFields
{
    public const ORDER_MANUAL_REVIEW_REQUIRED = 'manatee_manual_review_required';
    public const ORDER_MANUAL_REVIEW_REASON = 'manatee_manual_review_reason';
    public const ORDER_MANUAL_REVIEW_MESSAGE = 'manatee_manual_review_message';
    public const ORDER_MANUAL_REVIEW_PAYMENT_ID = 'manatee_manual_review_payment_id';
    public const ORDER_MANUAL_REVIEW_PAYMENT_STATUS = 'manatee_manual_review_payment_status';

    private function __construct()
    {
    }
}
