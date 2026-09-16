<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use ManateeBitcoinPayments\Service\Logger;
use ManateeBitcoinPayments\Service\WebhookValidator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

class WebhookValidatorTest extends TestCase
{
    public function testValidSignatureIsAccepted(): void
    {
        $validator = new WebhookValidator($this->createMock(Logger::class));
        $body = '{"version":"1","type":"payment.detected","data":{"payment_id":"pay_1"}}';
        $request = $this->signedRequest($body, 'secret');

        $event = $validator->validate($request, 'secret');

        self::assertSame('evt_1', $event['event_id']);
        self::assertFalse($event['ignored']);
    }

    public function testSignedXmrWebhookPayloadKeepsItsAssetAndAtomicFields(): void
    {
        $validator = new WebhookValidator($this->createMock(Logger::class));
        $body = json_encode([
            'version' => '1',
            'type' => 'payment.confirmed',
            'data' => [
                'payment_id' => 'pay_xmr_1',
                'asset' => 'xmr',
                'network' => 'stagenet',
                'amount_atomic' => '9007199254740993',
                'received_atomic' => '9007199254740993',
                'atomic_unit' => 'piconero',
                'confirmations' => 12,
                'required_confirmations' => 10,
                'txid' => 'xmr_tx_1',
            ],
        ], JSON_THROW_ON_ERROR);

        $event = $validator->validate($this->signedRequest($body, 'xmr-secret'), 'xmr-secret');

        self::assertSame('xmr', $event['data']['asset']);
        self::assertSame('9007199254740993', $event['data']['amount_atomic']);
        self::assertSame('piconero', $event['data']['atomic_unit']);
    }

    public function testHeaderEventTypeMustMatchSignedPayloadType(): void
    {
        $validator = new WebhookValidator($this->createMock(Logger::class));
        $body = '{"version":"1","type":"payment.refunded","data":{"payment_id":"pay_1"}}';
        $request = $this->signedRequest($body, 'secret', 'payment.confirmed');

        $this->expectExceptionMessage('invalid_payload');
        $validator->validate($request, 'secret');
    }

    public function testEventTypeIsReadFromSignedPayloadWhenHeaderIsMissing(): void
    {
        $validator = new WebhookValidator($this->createMock(Logger::class));
        $body = '{"version":"1","type":"payment.detected","data":{"payment_id":"pay_1"}}';
        $request = $this->signedRequest($body, 'secret');
        $request->headers->remove('X-Manatee-Event-Type');

        $event = $validator->validate($request, 'secret');

        self::assertSame('payment.detected', $event['type']);
    }

    public function testUnsupportedPayloadVersionIsRejected(): void
    {
        $validator = new WebhookValidator($this->createMock(Logger::class));

        $this->expectExceptionMessage('invalid_payload');
        $validator->validate(
            $this->signedRequest('{"version":"2","type":"payment.detected","data":{"payment_id":"pay_1"}}', 'secret'),
            'secret',
        );
    }

    public function testRawBodyMustMatchSignatureExactly(): void
    {
        $validator = new WebhookValidator($this->createMock(Logger::class));
        $signedBody = '{"version":"1","type":"payment.detected","data":{"payment_id":"pay_1"}}';
        $tamperedBody = "{\n\"version\":\"1\",\"type\":\"payment.detected\",\"data\":{\"payment_id\":\"pay_1\"}}";
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $signedBody, 'secret');
        $request = Request::create('/manatee/payment/webhook', 'POST', [], [], [], [], $tamperedBody);
        $request->headers->set('X-Manatee-Event-Id', 'evt_1');
        $request->headers->set('X-Manatee-Event-Type', 'payment.detected');
        $request->headers->set('X-Manatee-Timestamp', $timestamp);
        $request->headers->set('X-Manatee-Signature', 'sha256=' . $signature);

        $this->expectExceptionMessage('invalid_signature');
        $validator->validate($request, 'secret');
    }

    public function testEmptyWebhookSecretIsRejected(): void
    {
        $validator = new WebhookValidator($this->createMock(Logger::class));

        $this->expectExceptionMessage('invalid_signature');
        $validator->validate($this->signedRequest('{"version":"1","type":"payment.detected","data":{"payment_id":"pay_1"}}', 'secret'), '');
    }

    public function testInvalidSignatureIsRejected(): void
    {
        $validator = new WebhookValidator($this->createMock(Logger::class));
        $request = Request::create('/manatee/payment/webhook', 'POST', [], [], [], [], '{}');
        $request->headers->set('X-Manatee-Event-Id', 'evt_bad');
        $request->headers->set('X-Manatee-Event-Type', 'payment.detected');
        $request->headers->set('X-Manatee-Timestamp', (string) time());
        $request->headers->set('X-Manatee-Signature', 'sha256=bad');

        $this->expectExceptionMessage('invalid_signature');
        $validator->validate($request, 'secret');
    }

    public function testUnknownEventIsMarkedIgnored(): void
    {
        $validator = new WebhookValidator($this->createMock(Logger::class));
        $body = '{"version":"1","type":"payment.refunded","data":{"payment_id":"pay_1"}}';

        $event = $validator->validate($this->signedRequest($body, 'secret'), 'secret');

        self::assertTrue($event['ignored']);
    }

    public function testMissingPaymentIdIsRejected(): void
    {
        $validator = new WebhookValidator($this->createMock(Logger::class));

        $this->expectExceptionMessage('invalid_payload');
        $validator->validate($this->signedRequest('{"version":"1","type":"payment.detected","data":{}}', 'secret'), 'secret');
    }

    public function testMalformedJsonIsRejectedAfterValidSignature(): void
    {
        $validator = new WebhookValidator($this->createMock(Logger::class));

        $this->expectExceptionMessage('invalid_payload');
        $validator->validate($this->signedRequest('{"version":"1"', 'secret', 'payment.detected'), 'secret');
    }

    public function testStaleTimestampIsRejected(): void
    {
        $validator = new WebhookValidator($this->createMock(Logger::class));
        $body = '{"version":"1","type":"payment.detected","data":{"payment_id":"pay_1"}}';

        $this->expectExceptionMessage('invalid_signature');
        $validator->validate($this->signedRequest($body, 'secret', null, (string) (time() - 600)), 'secret');
    }

    public function testLegacySignatureWithoutTimestampIsRejected(): void
    {
        $validator = new WebhookValidator($this->createMock(Logger::class));
        $body = '{"version":"1","type":"payment.detected","data":{"payment_id":"pay_1"}}';
        $request = Request::create('/manatee/payment/webhook', 'POST', [], [], [], [], $body);
        $request->headers->set('X-Manatee-Event-Id', 'evt_1');
        $request->headers->set('X-Manatee-Event-Type', 'payment.detected');
        $request->headers->set('X-Signature', 'sha256=' . hash_hmac('sha256', $body, 'secret'));

        $this->expectExceptionMessage('invalid_signature');
        $validator->validate($request, 'secret');
    }

    private function signedRequest(string $body, string $secret, ?string $eventType = null, ?string $timestamp = null): Request
    {
        $timestamp ??= (string) time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        $request = Request::create('/manatee/payment/webhook', 'POST', [], [], [], [], $body);
        $request->headers->set('X-Manatee-Event-Id', 'evt_1');
        $request->headers->set('X-Manatee-Event-Type', $eventType ?? (json_decode($body, true)['type'] ?? 'payment.detected'));
        $request->headers->set('X-Manatee-Timestamp', $timestamp);
        $request->headers->set('X-Manatee-Signature', 'sha256=' . $signature);

        return $request;
    }
}
