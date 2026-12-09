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
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    public function createPaymentIntent(array $payload, string $idempotencyKey, ?string $salesChannelId = null, string $asset = PaymentAsset::BTC): array
    {
        $asset = PaymentAsset::normalize($asset);
        $endpointPath = '/v1/' . $asset . '/payments';
        $data = $this->request('POST', $endpointPath, [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->configService->getApiKey($salesChannelId),
                'Content-Type' => 'application/json',
                'Idempotency-Key' => $idempotencyKey,
            ],
            'json' => $payload,
        ], $salesChannelId, $asset);

        $amountField = $asset === PaymentAsset::XMR ? 'amount_atomic' : 'amount_sats';
        if (empty($data['id']) || empty($data['address']) || empty($data[$amountField])
            || ($asset === PaymentAsset::XMR && (!is_string($data[$amountField]) || ($data['atomic_unit'] ?? null) !== 'piconero'))
        ) {
            throw new RuntimeException('Manatee API response did not include a payment id, address, or amount.');
        }

        if (in_array($asset, [PaymentAsset::BCH, PaymentAsset::XMR], true)
            && (($data['asset'] ?? null) !== $asset || !is_string($data['network'] ?? null))
        ) {
            throw new RuntimeException('Manatee API response did not include the requested asset scope.');
        }

        if ($asset === PaymentAsset::XMR
            && $data['network'] !== $this->configService->getXmrEnvironmentMode($salesChannelId)
        ) {
            throw new RuntimeException('Manatee API response network does not match the configured XMR network.');
        }

        return $data;
    }

    public function getPaymentIntent(string $paymentIntentId, ?string $salesChannelId = null, string $asset = PaymentAsset::BTC): array
    {
        $asset = PaymentAsset::normalize($asset);
        return $this->request('GET', '/v1/' . $asset . '/payments/' . rawurlencode($paymentIntentId), [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->configService->getApiKey($salesChannelId),
            ],
        ], $salesChannelId, $asset);
    }

    public function cancelPaymentIntent(string $paymentIntentId, ?string $salesChannelId = null, string $asset = PaymentAsset::BTC): array
    {
        $asset = PaymentAsset::normalize($asset);
        return $this->request('POST', '/v1/' . $asset . '/payments/' . rawurlencode($paymentIntentId) . '/cancel', [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->configService->getApiKey($salesChannelId),
            ],
        ], $salesChannelId, $asset);
    }

    public function testConnection(string $apiBaseUrl, string $apiKey, bool $allowLocalHttp = false): void
    {
        $apiBaseUrl = ConfigService::normalizeApiBaseUrl($apiBaseUrl, $allowLocalHttp);
        $apiKey = trim($apiKey);

        if ($apiKey === '') {
            throw new RuntimeException('Manatee API key is not configured.');
        }

        $to = time();
        $query = http_build_query([
            'from' => $to - 60,
            'to' => $to,
            'limit' => 1,
        ], '', '&', PHP_QUERY_RFC3986);

        $this->requestWithCredentials(
            'GET',
            '/v1/btc/payments?' . $query,
            ['headers' => ['Authorization' => 'Bearer ' . $apiKey]],
            $apiBaseUrl,
            $apiKey,
        );
    }

    private function request(string $method, string $endpointPath, array $options, ?string $salesChannelId, string $asset): array
    {
        $baseUrl = $this->configService->getApiBaseUrl($salesChannelId, $asset);
        $apiKey = $this->configService->getApiKey($salesChannelId, $asset);
        if ($baseUrl === '' || $apiKey === '') {
            throw new RuntimeException('Manatee API is not configured.');
        }

        // The caller creates common headers before the asset-specific credentials
        // are resolved. Always replace Authorization here so XMR cannot inherit
        // the BTC/BCH API key.
        $options['headers']['Authorization'] = 'Bearer ' . $apiKey;

        return $this->requestWithCredentials($method, $endpointPath, $options, $baseUrl, $apiKey);
    }

    private function requestWithCredentials(string $method, string $endpointPath, array $options, string $baseUrl, string $apiKey): array
    {
        if ($baseUrl === '' || $apiKey === '') {
            throw new RuntimeException('Manatee API is not configured.');
        }

        $options['timeout'] = 20;
        $options['max_redirects'] = 0;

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
