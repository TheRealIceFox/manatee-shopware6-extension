<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Subscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class PaymentMethodSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [];
    }
}

