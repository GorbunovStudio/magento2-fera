<?php

declare(strict_types=1);

namespace Fera\Ai\Test\Unit\Services;

use Fera\Ai\Helper\Data as FeraHelper;
use Fera\Ai\Services\ApiClient;
use GuzzleHttp\Client;
use GuzzleHttp\ClientFactory;
use GuzzleHttp\Psr7\Response;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\TestCase;

class ApiClientTest extends TestCase
{
    public function testRequestsTimeOutAfterTheProxyWouldHaveAnswered(): void
    {
        $client = $this->createStub(Client::class);
        $client->method('request')->willReturn(new Response(204));
        $factory = $this->createMock(ClientFactory::class);
        $factory->expects(self::once())
            ->method('create')
            ->with(self::callback(fn (array $arguments): bool => $arguments['config']['timeout'] === 150))
            ->willReturn($client);

        (new ApiClient($factory, $this->createStub(FeraHelper::class), new Json()))->get('v3/private/products');
    }
}
