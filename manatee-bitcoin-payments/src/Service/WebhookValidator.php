<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Service;

use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

class WebhookValidator
{
    private const TIMESTAMP_TOLERANCE_SECONDS = 300;

    public const ALLOWED_EVENTS = [
        'payment.detected',
        'payment.confirmed',
        'payment.expired',
        'payment.failed',
        'payment.cancelled',
    ];

    public function __construct(private readonly Logger $logger)
    {
    }

    public function validate(Request $request, string $webhookSecret): array
    {
        if ($webhookSecret === '') {
            $this->logger->error('Manatee webhook rejected because webhookSecret is not configured.');
            throw new RuntimeException('invalid_signature');
        }

        $rawBody = $request->getContent();
        $timestamp = trim((string) $request->headers->get('X-Manatee-Timestamp', ''));
        $signature = trim((string) $request->headers->get('X-Manatee-Signature', ''));
        if (!$this->isValidTimestamp($timestamp)) {
            throw new RuntimeException('invalid_signature');
        }

        if ($signature === '' || !str_starts_with($signature, 'sha256=')) {
            throw new RuntimeException('invalid_signature');
        }

        $provided = strtolower(substr($signature, strlen('sha256=')));
        if ($provided === '' || !ctype_xdigit($provided)) {
            throw new RuntimeException('invalid_signature');
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $webhookSecret);
        if (!hash_equals($expected, $provided)) {
            throw new RuntimeException('invalid_signature');
        }

        $event = json_decode($rawBody, true);
        if (!is_array($event) || json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('invalid_payload');
        }

        $eventId = trim((string) ($request->headers->get('X-Manatee-Event-Id') ?: $request->headers->get('X-Event-ID', '')));
        $type = isset($event['type']) ? trim((string) $event['type']) : '';
        $headerType = trim((string) ($request->headers->get('X-Manatee-Event-Type') ?: $request->headers->get('X-Event-Type', '')));
        $data = isset($event['data']) && is_array($event['data']) ? $event['data'] : [];
        $paymentId = isset($data['payment_id']) ? trim((string) $data['payment_id']) : '';

        if (($event['version'] ?? null) !== '1'
            || $eventId === ''
            || strlen($eventId) > 255
            || preg_match('/\A[A-Za-z0-9._:-]+\z/D', $eventId) !== 1
            || $type === ''
            || $paymentId === ''
            || strlen($paymentId) > 255
            || preg_match('/\A[A-Za-z0-9._:-]+\z/D', $paymentId) !== 1
            || ($headerType !== '' && !hash_equals($type, $headerType))
        ) {
            throw new RuntimeException('invalid_payload');
        }

        $event['event_id'] = $eventId;
        $event['type'] = $type;
        $event['data'] = $data;
        $event['ignored'] = !in_array($type, self::ALLOWED_EVENTS, true);

        return $event;
    }

    private function isValidTimestamp(string $timestamp): bool
    {
        if ($timestamp === '' || !ctype_digit($timestamp)) {
            return false;
        }

        return abs(time() - (int) $timestamp) <= self::TIMESTAMP_TOLERANCE_SECONDS;
    }
}
