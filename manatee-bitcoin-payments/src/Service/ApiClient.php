<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Service;

use RuntimeException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class ApiClient
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly Logger $logger,
        private readonly HttpClientInterface $httpClient
    ) {
    }

    public function createPaymentIntent(array $payload, string $idempotencyKey, ?string $salesChannelId = null): array
    {
        $endpointPath = '/v1/btc/payments';
        $data = $this->request('POST', $endpointPath, [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->configService->getApiKey($salesChannelId),
                'Content-Type' => 'application/json',
                'Idempotency-Key' => $idempotencyKey,
            ],
            'json' => $payload,
        ], $salesChannelId);

        if (empty($data['id']) || empty($data['address']) || empty($data['amount_sats'])) {
            throw new RuntimeException('Manatee API response did not include a payment id, address, or amount.');
        }

        return $data;
    }

    public function getPaymentIntent(string $paymentIntentId, ?string $salesChannelId = null): array
    {
        return $this->request('GET', '/v1/btc/payments/' . rawurlencode($paymentIntentId), [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->configService->getApiKey($salesChannelId),
            ],
        ], $salesChannelId);
    }

    public function cancelPaymentIntent(string $paymentIntentId, ?string $salesChannelId = null): array
    {
        return $this->request('POST', '/v1/btc/payments/' . rawurlencode($paymentIntentId) . '/cancel', [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->configService->getApiKey($salesChannelId),
            ],
        ], $salesChannelId);
    }

    private function request(string $method, string $endpointPath, array $options, ?string $salesChannelId): array
    {
        $baseUrl = $this->configService->getApiBaseUrl($salesChannelId);
        if ($baseUrl === '' || $this->configService->getApiKey($salesChannelId) === '') {
            throw new RuntimeException('Manatee API is not configured.');
        }

        $options['timeout'] = 20;

        try {
            $response = $this->httpClient->request($method, $baseUrl . $endpointPath, $options);
            $statusCode = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (TransportExceptionInterface $exception) {
            $this->logger->error('Manatee API transport error.', [
                'endpoint_path' => $endpointPath,
                'error' => $exception->getMessage(),
            ]);
            throw new RuntimeException('Manatee API request failed.');
        }

        if ($statusCode < 200 || $statusCode > 299) {
            $this->logger->error('Manatee API returned an unsuccessful status code.', [
                'endpoint_path' => $endpointPath,
                'status_code' => $statusCode,
                'body_preview' => $this->bodyPreview($body),
            ]);
            throw new RuntimeException('Manatee API returned an unsuccessful status code.');
        }

        $data = json_decode($body, true);
        if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error('Manatee API returned invalid JSON.', [
                'endpoint_path' => $endpointPath,
                'body_preview' => $this->bodyPreview($body),
            ]);
            throw new RuntimeException('Manatee API returned invalid JSON.');
        }

        return $data;
    }

    private function bodyPreview(string $body): string
    {
        $preview = substr($body, 0, 500);
        $redacted = $this->logger->redact($preview);

        return is_string($redacted) ? $redacted : '';
    }
}
