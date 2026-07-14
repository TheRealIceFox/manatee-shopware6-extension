<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Tests\Unit;

use ManateeBitcoinPayments\Service\ApiClient;
use ManateeBitcoinPayments\Service\ConfigService;
use ManateeBitcoinPayments\Service\Logger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class ApiClientTest extends TestCase
{
    public function testCreatePaymentUsesCurrentBtcPaymentsEndpointAndPayload(): void
    {
        $requests = [];
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = compact('method', 'url', 'options');

            return new MockResponse(json_encode([
                'id' => 'pay_123',
                'address' => 'tb1qexample',
                'amount_sats' => 10000,
                'status' => 'pending',
                'expires_at' => '2026-06-17T12:00:00Z',
            ], JSON_THROW_ON_ERROR), ['http_code' => 200]);
        });

        $client = new ApiClient($this->configService(), $this->createMock(Logger::class), $httpClient);
        $result = $client->createPaymentIntent(['fiat_amount' => '49.00', 'fiat_currency' => 'EUR'], 'idem-42');

        self::assertSame('pay_123', $result['id']);
        self::assertSame('POST', $requests[0]['method']);
        self::assertSame('https://api.example.test/v1/btc/payments', $requests[0]['url']);
        self::assertSame('Authorization: Bearer api-secret', $requests[0]['options']['normalized_headers']['authorization'][0]);
        self::assertSame('Idempotency-Key: idem-42', $requests[0]['options']['normalized_headers']['idempotency-key'][0]);
        $payload = json_decode($requests[0]['options']['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('49.00', $payload['fiat_amount']);
        self::assertSame('EUR', $payload['fiat_currency']);
    }

    public function testGetPaymentUsesCurrentBtcPaymentsEndpoint(): void
    {
        $requests = [];
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = compact('method', 'url', 'options');

            return new MockResponse('{"id":"pay_123","status":"pending"}', ['http_code' => 200]);
        });

        (new ApiClient($this->configService(), $this->createMock(Logger::class), $httpClient))->getPaymentIntent('pay_123');

        self::assertSame('GET', $requests[0]['method']);
        self::assertSame('https://api.example.test/v1/btc/payments/pay_123', $requests[0]['url']);
    }

    public function testIncompleteCreatePaymentResponseIsRejected(): void
    {
        $httpClient = new MockHttpClient(new MockResponse('{"id":"pay_123"}', ['http_code' => 200]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('payment id, address, or amount');

        (new ApiClient($this->configService(), $this->createMock(Logger::class), $httpClient))
            ->createPaymentIntent(['amount_sats' => 10000], 'idem-42');
    }

    public function testConnectionUsesProvidedCredentialsAndListEndpoint(): void
    {
        $requests = [];
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = compact('method', 'url', 'options');

            return new MockResponse('{"data":[]}', ['http_code' => 200]);
        });

        $client = new ApiClient($this->configService(), $this->createMock(Logger::class), $httpClient);
        $client->testConnection('https://credentials.example.test/', 'saved-secret');

        self::assertSame('GET', $requests[0]['method']);
        $url = parse_url($requests[0]['url']);
        self::assertIsArray($url);
        self::assertSame('https', $url['scheme']);
        self::assertSame('credentials.example.test', $url['host']);
        self::assertSame('/v1/btc/payments', $url['path']);
        parse_str($url['query'], $query);
        self::assertSame('1', $query['limit']);
        self::assertSame(60, (int) $query['to'] - (int) $query['from']);
        self::assertSame(
            'Authorization: Bearer saved-secret',
            $requests[0]['options']['normalized_headers']['authorization'][0],
        );
    }

    public function testHttpErrorsAreLoggedWithEndpointStatusAndRedactedPreview(): void
    {
        $logger = $this->createMock(Logger::class);
        $logger->expects(self::once())->method('error')->with(
            'Manatee API returned an unsuccessful status code.',
            self::callback(static function (array $context): bool {
                return $context['endpoint_path'] === '/v1/btc/payments'
                    && $context['status_code'] === 500
                    && $context['body_preview'] === 'Authorization: Bearer ***'
                    && strlen($context['body_preview']) <= 500;
            }),
        );
        $logger->expects(self::once())->method('redact')->with(self::callback(static function (string $preview): bool {
            return str_starts_with($preview, 'Authorization: Bearer secret-token')
                && strlen($preview) <= 500;
        }))->willReturn('Authorization: Bearer ***');

        $httpClient = new MockHttpClient(new MockResponse('Authorization: Bearer secret-token ' . str_repeat('x', 600), ['http_code' => 500]));

        $this->expectException(RuntimeException::class);
        (new ApiClient($this->configService(), $logger, $httpClient))->createPaymentIntent(['amount_sats' => 10000], 'idem-42');
    }

    private function configService(): ConfigService
    {
        $config = $this->createMock(ConfigService::class);
        $config->method('getApiBaseUrl')->willReturn('https://api.example.test');
        $config->method('getApiKey')->willReturn('api-secret');

        return $config;
    }
}
