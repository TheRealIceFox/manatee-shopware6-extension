<?php declare(strict_types=1);

namespace ManateeBitcoinPayments\Controller;

use ManateeBitcoinPayments\Service\ApiClient;
use ManateeBitcoinPayments\Service\ConfigService;
use ManateeBitcoinPayments\Service\Logger;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

#[Route(defaults: ['_routeScope' => ['api']])]
class ApiConnectionController
{
    public function __construct(
        private readonly ApiClient $apiClient,
        private readonly ConfigService $configService,
        private readonly Logger $logger,
    ) {
    }

    #[Route(
        path: '/api/_action/manatee/connection-test',
        name: 'api.action.manatee.connection-test',
        defaults: [
            'auth_required' => true,
            PlatformRequest::ATTRIBUTE_ACL => ['system_config:read', 'system_config:update'],
        ],
        methods: [Request::METHOD_POST],
    )]
    public function test(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $requestedSalesChannelId = $this->value($data, 'salesChannelId');
        $salesChannelId = Uuid::isValid($requestedSalesChannelId) ? $requestedSalesChannelId : null;
        $baseUrl = '';
        try {
            $baseUrl = $this->configService->getApiBaseUrl($salesChannelId);
            $apiKey = $this->configService->getApiKey($salesChannelId);
            $this->apiClient->testConnection($baseUrl, $apiKey, $this->configService->isTestMode($salesChannelId));
        } catch (Throwable $exception) {
            $this->logger->error('Manatee API connection test failed.', [
                'api_base_url' => $baseUrl,
                'error' => $exception->getMessage(),
            ]);

            return new JsonResponse(['success' => false], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->logger->info('Manatee API connection test succeeded.', ['api_base_url' => $baseUrl]);

        return new JsonResponse(['success' => true]);
    }

    /** @param array<string, mixed> $data */
    private function value(array $data, string $key): string
    {
        $value = $data[$key] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
