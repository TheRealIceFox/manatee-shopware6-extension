<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Service;

use Doctrine\DBAL\Connection;

class WebhookEventStore
{
    private const RETENTION_DAYS = 7;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function claim(string $eventId): bool
    {
        $this->connection->executeStatement(
            sprintf(
                "DELETE FROM `manatee_webhook_event`
                 WHERE (`status` = 'processed' AND `created_at` < DATE_SUB(NOW(3), INTERVAL %d DAY))
                    OR (`status` = 'processing' AND `created_at` < DATE_SUB(NOW(3), INTERVAL 15 MINUTE))",
                self::RETENTION_DAYS,
            ),
        );

        return $this->connection->executeStatement(
            <<<'SQL'
                INSERT IGNORE INTO `manatee_webhook_event` (`event_id`, `status`, `created_at`)
                VALUES (:eventId, 'processing', NOW(3))
            SQL,
            ['eventId' => $eventId],
        ) === 1;
    }

    public function markProcessed(string $eventId): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
                UPDATE `manatee_webhook_event`
                SET `status` = 'processed', `processed_at` = NOW(3)
                WHERE `event_id` = :eventId
            SQL,
            ['eventId' => $eventId],
        );
    }

    public function release(string $eventId): void
    {
        $this->connection->executeStatement(
            "DELETE FROM `manatee_webhook_event` WHERE `event_id` = :eventId AND `status` = 'processing'",
            ['eventId' => $eventId],
        );
    }
}
