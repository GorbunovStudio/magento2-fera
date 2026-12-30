<?php

declare(strict_types=1);

namespace Fera\Ai\Services;

use Fera\Ai\Exception\FeraApiException;
use Fera\Ai\Exception\HttpRequestException;
use Fera\Ai\Helper\Data as FeraHelper;
use GuzzleHttp\ClientFactory;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Magento\Framework\Serialize\Serializer\Json;

class ApiClient
{
    /**
     * Longer than the 125 seconds after which Cloudflare, in front of Fera, answers with HTTP 524,
     * so that only a connection that stays silent ends as a client timeout.
     */
    private const REQUEST_TIMEOUT_SECONDS = 150;

    private ClientFactory $clientFactory;
    private FeraHelper $helper;
    private Json $json;

    public function __construct(
        ClientFactory $clientFactory,
        FeraHelper $helper,
        Json $json
    ) {
        $this->clientFactory = $clientFactory;
        $this->helper = $helper;
        $this->json = $json;
    }

    /**
     * @param string $endpoint
     * @param int|null $storeId
     * @param array<string, mixed> $params Query parameters to append to the endpoint
     * @return array<mixed>
     * @throws FeraApiException
     */
    public function get(string $endpoint, ?int $storeId = null, array $params = []): array
    {
        if (!empty($params)) {
            $queryString = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
            $endpoint .= (strpos($endpoint, '?') !== false ? '&' : '?') . $queryString;
        }
        
        return $this->request('GET', $endpoint, [], $storeId);
    }

    /**
     * @param string $endpoint
     * @param array<mixed> $data
     * @param int|null $storeId
     * @return array<mixed>
     * @throws FeraApiException
     */
    public function post(string $endpoint, array $data, ?int $storeId = null): array
    {
        return $this->request('POST', $endpoint, $data, $storeId);
    }

    /**
     * @param string $endpoint
     * @param array<mixed> $data
     * @param int|null $storeId
     * @return array<mixed>
     * @throws FeraApiException
     */
    public function put(string $endpoint, array $data, ?int $storeId = null): array
    {
        return $this->request('PUT', $endpoint, $data, $storeId);
    }

    /**
     * @param string $method
     * @param string $endpoint
     * @param array<mixed> $data
     * @param int|null $storeId
     * @return array<mixed>
     * @throws FeraApiException
     */
    private function request(string $method, string $endpoint, array $data, ?int $storeId = null): array
    {
        $client = $this->clientFactory->create(['config' => [
            'base_uri' => $this->helper->getApiUrl($storeId),
            'timeout' => self::REQUEST_TIMEOUT_SECONDS,
            'headers' => [
                'Content-Type' => 'application/json',
                'SECRET-KEY' => $this->helper->getSecretKey($storeId),
            ],
        ]]);

        $requestOptions = [];
        $methodsWithBody = ['POST', 'PUT', 'PATCH'];
        if (in_array(strtoupper($method), $methodsWithBody, true)) {
            $requestOptions['json'] = $data;
        }

        try {
            $response = $client->request($method, $endpoint, $requestOptions);
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $statusCode = $response ? $response->getStatusCode() : null;
            $responseBody = $response ? $response->getBody()->getContents() : null;
            $responseData = null;
            
            if ($responseBody) {
                try {
                    $decoded = $this->json->unserialize($responseBody);
                    if (is_array($decoded)) {
                        $responseData = $decoded;
                    }
                } catch (\Throwable) {
                    // Response body is not valid JSON, keep responseData as null
                }
            }
            
            throw new HttpRequestException(
                sprintf(
                    'Fera API request failed for endpoint %s: %s',
                    $endpoint,
                    $e->getMessage()
                ),
                0,
                $e,
                $statusCode,
                $responseBody,
                $responseData
            );
        } catch (GuzzleException $e) {
            throw new FeraApiException(sprintf(
                'Fera API request failed for endpoint %s: %s',
                $endpoint,
                $e->getMessage()
            ), 0, $e);
        }

        $responseBody = $response->getBody()->getContents();
        if ($response->getStatusCode() === 204 || $responseBody === '') {
            return [];
        }

        $decoded = $this->json->unserialize($responseBody);
        if (!is_array($decoded)) {
            throw new FeraApiException(sprintf(
                'Invalid JSON response from Fera API for endpoint %s: %s',
                $endpoint,
                $responseBody
            ));
        }

        return $decoded;
    }
}
