<?php declare(strict_types=1);

$autoloadCandidates = [
    __DIR__ . '/../vendor/autoload.php',
    __DIR__ . '/../../../../vendor/autoload.php',
];

foreach ($autoloadCandidates as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;
        return;
    }
}

throw new RuntimeException('Composer autoload file not found. Run composer install in the plugin or Shopware root.');

