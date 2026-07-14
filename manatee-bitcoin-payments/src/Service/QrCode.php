<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Service;

use chillerlan\QRCode\QRCode as QrCodeGenerator;
use chillerlan\QRCode\QROptions;
use Throwable;

class QrCode
{
    private static bool $localAutoloaderRegistered = false;

    public static function svgDataUri(string $payload): string
    {
        if ($payload === '') {
            return '';
        }

        try {
            self::loadComposerDependencies();
            if (!class_exists(QrCodeGenerator::class) || !class_exists(QROptions::class)) {
                return '';
            }

            return (new QrCodeGenerator(new QROptions([
                'addQuietzone' => true,
                'drawLightModules' => false,
                'outputBase64' => true,
            ])))->render($payload);
        } catch (Throwable) {
            return '';
        }
    }

    private static function loadComposerDependencies(): void
    {
        if (class_exists(QrCodeGenerator::class) && class_exists(QROptions::class)) {
            return;
        }

        if (self::$localAutoloaderRegistered) {
            return;
        }

        $vendorPath = dirname(__DIR__, 2) . '/vendor/chillerlan';
        $prefixes = [
            'chillerlan\\QRCode\\' => $vendorPath . '/php-qrcode/src/',
            'chillerlan\\Settings\\' => $vendorPath . '/php-settings-container/src/',
        ];

        spl_autoload_register(static function (string $class) use ($prefixes): void {
            foreach ($prefixes as $prefix => $directory) {
                if (!str_starts_with($class, $prefix)) {
                    continue;
                }

                $file = $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;
                }

                return;
            }
        });
        self::$localAutoloaderRegistered = true;
    }
}
