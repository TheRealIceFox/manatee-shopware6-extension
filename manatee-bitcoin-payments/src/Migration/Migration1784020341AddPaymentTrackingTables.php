<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1784020341AddPaymentTrackingTables extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1784020341;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `manatee_payment_reference` (
                `payment_intent_id` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `order_transaction_id` BINARY(16) NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`payment_intent_id`),
                UNIQUE KEY `uniq.manatee_payment_reference.transaction` (`order_transaction_id`),
                CONSTRAINT `fk.manatee_payment_reference.transaction`
                    FOREIGN KEY (`order_transaction_id`) REFERENCES `order_transaction` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `manatee_webhook_event` (
                `event_id` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `status` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                `processed_at` DATETIME(3) NULL,
                PRIMARY KEY (`event_id`),
                KEY `idx.manatee_webhook_event.cleanup` (`status`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
