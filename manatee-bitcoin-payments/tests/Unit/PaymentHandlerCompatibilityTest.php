<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use ManateeBitcoinPayments\Payment\ManateeAsyncPaymentHandler;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AbstractPaymentHandler;

class PaymentHandlerCompatibilityTest extends TestCase
{
    public function testHandlerUsesShopware67PaymentApi(): void
    {
        self::assertTrue(is_subclass_of(ManateeAsyncPaymentHandler::class, AbstractPaymentHandler::class));
        self::assertTrue(method_exists(ManateeAsyncPaymentHandler::class, 'pay'));
        self::assertTrue(method_exists(ManateeAsyncPaymentHandler::class, 'finalize'));
    }
}
