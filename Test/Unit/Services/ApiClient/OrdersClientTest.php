<?php

declare(strict_types=1);

namespace Fera\Ai\Test\Unit\Services\ApiClient;

use Fera\Ai\Exception\HttpRequestException;
use Fera\Ai\Services\ApiClient;
use Fera\Ai\Services\ApiClient\OrdersClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The response bodies are synthetic: no real external-ID conflict response has been captured.
 */
class OrdersClientTest extends TestCase
{
    private const CONFLICT = 'External ID already exists with another order';

    #[DataProvider('recoverableBodies')]
    public function testExternalIdConflictReturnsTheExistingOrderId(string $body, string $expectedId): void
    {
        self::assertSame($expectedId, $this->createClient(422, $body)->create(['external_id' => '100']));
    }

    /**
     * @return array<string,array{string,string}>
     */
    public static function recoverableBodies(): array
    {
        $conflict = self::CONFLICT;

        return [
            'ID in the message' => ["{\"message\":\"{$conflict}: ford_12ab.\"}", 'ford_12ab'],
            'ID in a value, mixed case prefix' => ["{\"message\":\"{$conflict}\",\"id\":\"fOrd_AbC\"}", 'fOrd_AbC'],
            'reason on the external_id field' => [
                '{"errors":{"external_id":["already exists with another order (ford_1)"]}}',
                'ford_1',
            ],
            'repeated ID' => ["{\"message\":\"{$conflict}: ford_1\",\"id\":\"ford_1\"}", 'ford_1'],
        ];
    }

    #[DataProvider('unrecoverableResponses')]
    public function testOtherFailuresAreRethrown(int $status, string $body): void
    {
        $this->expectException(HttpRequestException::class);

        $this->createClient($status, $body)->create(['external_id' => '100']);
    }

    /**
     * @return array<string,array{int,string}>
     */
    public static function unrecoverableResponses(): array
    {
        $conflict = self::CONFLICT;
        $body = fn (string $rest): string => "{\"message\":\"{$conflict}\",{$rest}}";

        return [
            'no ID' => [422, "{\"message\":\"{$conflict}\"}"],
            'two IDs' => [422, $body('"ids":["ford_1","ford_2"]')],
            'customer, product and numeric IDs' => [422, $body('"ids":["fcus_1","fprd_1",100]')],
            'malformed ID' => [422, $body('"id":"ford_1-2"')],
            'ID longer than the column' => [422, $body('"id":"ford_' . str_repeat('a', 60) . '"')],
            'email conflict' => [422, '{"message":"Email already exists with another customer","id":"ford_1"}'],
            'no body' => [422, ''],
            'not a 422' => [409, "{\"message\":\"{$conflict}: ford_1\"}"],
        ];
    }

    private function createClient(int $status, string $body): OrdersClient
    {
        $apiClient = $this->createStub(ApiClient::class);
        $apiClient->method('post')->willThrowException(
            new HttpRequestException('Request failed', 0, null, $status, $body, json_decode($body, true))
        );

        return new OrdersClient($apiClient);
    }
}
