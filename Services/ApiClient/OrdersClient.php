<?php

declare(strict_types=1);

namespace Fera\Ai\Services\ApiClient;

use Fera\Ai\Api\ApiClient\OrdersClientInterface;
use Fera\Ai\Exception\FeraApiException;
use Fera\Ai\Exception\HttpRequestException;
use Fera\Ai\Services\ApiClient;

/**
 * @phpstan-import-type FeraOrder from OrdersClientInterface
 * @phpstan-import-type FeraFulfillmentData from OrdersClientInterface
 */
class OrdersClient implements OrdersClientInterface
{
    protected const BASE_ENDPOINT = 'v3/private/orders';

    public function __construct(
        private ApiClient $apiClient
    ) {
    }

    public function create(array $order, ?int $storeId = null): string
    {
        try {
            $response = $this->apiClient->post(static::BASE_ENDPOINT, $order, $storeId);
        } catch (HttpRequestException $exception) {
            $existingId = $this->existingOrderId($exception);
            if ($existingId !== null) {
                return $existingId;
            }
            throw $exception;
        }

        $feraId = $response['id'] ?? null;
        if (!is_string($feraId) || $feraId === '') {
            throw new FeraApiException(sprintf(
                'Fera API create response missing id for order %s: %s',
                $order['external_id'],
                json_encode($response)
            ));
        }

        return $feraId;
    }

    private function existingOrderId(HttpRequestException $exception): ?string
    {
        if ($exception->getStatusCode() !== 422) {
            return null;
        }
        $data = $exception->getResponseData() ?? [];
        $message = $data['message'] ?? null;
        $errors = $data['errors'] ?? null;
        $externalErrors = is_array($errors) ? ($errors['external_id'] ?? []) : [];
        $externalErrors = is_array($externalErrors) ? $externalErrors : [$externalErrors];
        $recognized = is_string($message)
            && stripos($message, 'External ID already exists with another order') !== false;
        foreach ($externalErrors as $error) {
            if (is_string($error) && stripos($error, 'already exists with another order') !== false) {
                $recognized = true;
            }
        }
        if (!$recognized) {
            return null;
        }
        $body = $exception->getResponseBody() ?? '';
        preg_match_all('/(?<![a-z0-9_-])ford_[a-z0-9]+(?![a-z0-9_-])/i', $body, $matches);
        $ids = array_unique($matches[0]);
        if (count($ids) !== 1) {
            return null;
        }
        $id = reset($ids);
        return strlen($id) <= 64 ? $id : null;
    }

    public function update(string $feraId, array $order, int $storeId): array
    {
        $endpoint = static::BASE_ENDPOINT . '/' . $feraId;
        
        /** @var FeraOrder $response */
        $response = $this->apiClient->put($endpoint, $order, $storeId);
        
        return $response;
    }

    public function fulfill(string $feraId, array $fulfillmentData, int $storeId): void
    {
        $endpoint = static::BASE_ENDPOINT . '/' . $feraId . '/fulfill';
        
        $this->apiClient->put($endpoint, $fulfillmentData, $storeId);
    }

    public function get(string $feraId, int $storeId): array
    {
        $endpoint = static::BASE_ENDPOINT . '/' . $feraId;
        
        /** @var FeraOrder $response */
        $response = $this->apiClient->get($endpoint, $storeId);
        
        return $response;
    }
}
