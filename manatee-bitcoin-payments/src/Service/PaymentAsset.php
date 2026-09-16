<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Service;

use InvalidArgumentException;

final class PaymentAsset
{
    public const BTC = 'btc';
    public const BCH = 'bch';
    public const XMR = 'xmr';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::BTC, self::BCH, self::XMR];
    }

    public static function normalize(string $asset): string
    {
        $asset = strtolower(trim($asset));
        if (!in_array($asset, self::all(), true)) {
            throw new InvalidArgumentException('Unsupported Manatee payment asset.');
        }

        return $asset;
    }

    public static function fromTechnicalName(?string $technicalName): string
    {
        return match ($technicalName) {
            'manatee_bitcoin_cash' => self::BCH,
            'manatee_monero' => self::XMR,
            default => self::BTC,
        };
    }

    public static function technicalName(string $asset): string
    {
        return match (self::normalize($asset)) {
            self::BCH => 'manatee_bitcoin_cash',
            self::XMR => 'manatee_monero',
            default => 'manatee_bitcoin',
        };
    }

    public static function label(string $asset): string
    {
        return match (self::normalize($asset)) {
            self::BCH => 'Bitcoin Cash',
            self::XMR => 'Monero',
            default => 'Bitcoin',
        };
    }
}
