<?php

declare(strict_types=1);

namespace Fera\Ai\Test\Unit\Model\Queue;

use Fera\Ai\Exception\FeraApiException;
use Fera\Ai\Exception\HttpRequestException;
use Fera\Ai\Helper\Data as FeraHelper;
use Fera\Ai\Model\FeraOrderFulfillment;
use Fera\Ai\Model\FeraOrderFulfillmentFactory;
use Fera\Ai\Model\OrderExportManager;
use Fera\Ai\Model\ProductExportManager;
use Fera\Ai\Model\Queue\ExportOrder\Handler as ExportOrderHandler;
use Fera\Ai\Model\Queue\ExportOrderFulfillment\Handler as ExportFulfillmentHandler;
use Fera\Ai\Model\Queue\ExportOrderUpdate\Handler as ExportOrderUpdateHandler;
use Fera\Ai\Model\Queue\ExportProduct\Handler as ExportProductHandler;
use Fera\Ai\Model\Queue\ExportProduct\Message;
use Fera\Ai\Model\ResourceModel\FeraOrderFulfillment as FulfillmentResource;
use Fera\Ai\Services\ApiClient;
use Fera\Ai\Services\ApiClient\CustomersClient;
use Fera\Ai\Services\ApiClient\OrdersClient;
use Fera\Ai\Services\ApiClient\ProductsClient;
use Fera\Ai\Services\MissingProductExportScheduler;
use Fera\Ai\Services\OrderDataBuilder;
use Fera\Ai\Services\OrderExporter;
use Fera\Ai\Services\OrderUpdater;
use Fera\Ai\Services\ProductExporter;
use Fera\Ai\Services\StoreGroupService;
use GuzzleHttp\Client;
use GuzzleHttp\ClientFactory;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\InventoryApi\Api\GetSourceItemsBySkuInterface;
use Magento\InventoryConfigurationApi\Model\IsSourceItemManagementAllowedForProductTypeInterface;
use Magento\InventorySalesApi\Api\AreProductsSalableInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\Store;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * Runs the four export handlers with the real exporters and API clients. Only the HTTP transport and the local
 * storage are replaced, so every request a delivery makes is recorded together with the open transaction count.
 * Handlers are built by constructor types, so one that asks for a database connection gets the counting one.
 */
class ExportDeliveryTest extends TestCase
{
    private const ORDER_ID = 100;
    private const PRODUCT_ID = 7;

    /** @var array<int,Response|Throwable|callable> Replies to the next requests, in order */
    private array $replies = [];

    /** @var array<int,array{string,array<mixed>}> Sent requests: "METHOD path" and JSON body */
    private array $requests = [];

    /** @var int[] Open transaction count at each request of the test */
    private array $transactionLevels = [];

    private int $transactionLevel = 0;

    /** @var array<int,string> */
    private array $orderMappings = [];

    /** @var array<int,string> */
    private array $productMappings = [];

    private ?string $fulfillmentExportedAt = null;

    private string $orderState = Order::STATE_COMPLETE;

    /** @var array<mixed> */
    private array $lineItems = [['product_id' => self::PRODUCT_ID]];

    protected function assertPostConditions(): void
    {
        self::assertSame([], array_filter($this->transactionLevels), 'A transaction was open during a Fera request.');
    }

    public function testOrderExportIsSentOnce(): void
    {
        $this->replies = [new Response(201, [], '{"id":"ford_1"}')];

        $this->exportOrder();
        $this->exportOrder();

        self::assertSame(['POST v3/private/orders'], $this->sent());
        self::assertSame([self::ORDER_ID => 'ford_1'], $this->orderMappings);
    }

    public function testRateLimitedFulfillmentResumesWithoutCreatingTheOrderAgain(): void
    {
        $this->replies = [new Response(201, [], '{"id":"ford_1"}'), new Response(429, ['Retry-After' => '47'])];

        $failure = $this->captureFailure($this->exportFulfillment(...));

        $cause = $failure->getPrevious();
        self::assertInstanceOf(HttpRequestException::class, $cause);
        self::assertSame(429, $cause->getStatusCode());
        $transport = $cause->getPrevious();
        self::assertInstanceOf(RequestException::class, $transport);
        self::assertSame('47', $transport->getResponse()?->getHeaderLine('Retry-After'));
        self::assertSame([self::ORDER_ID => 'ford_1'], $this->orderMappings);
        self::assertNull($this->fulfillmentExportedAt);

        $this->replies = [new Response(200, [], '{}')];
        $this->requests = [];
        $this->exportFulfillment();

        self::assertSame(['PUT v3/private/orders/ford_1/fulfill'], $this->sent());
        self::assertNotNull($this->fulfillmentExportedAt);

        $this->requests = [];
        $this->orderState = Order::STATE_CLOSED;
        $this->exportFulfillment();

        self::assertSame([], $this->sent());
    }

    public function testExistingExternalIdConflictContinuesWithFulfillment(): void
    {
        $this->replies = [
            new Response(422, [], '{"message":"External ID already exists with another order: ford_AbC1"}'),
            new Response(200, [], '{}'),
        ];

        $this->exportFulfillment();

        self::assertSame(['POST v3/private/orders', 'PUT v3/private/orders/ford_AbC1/fulfill'], $this->sent());
        self::assertSame([self::ORDER_ID => 'ford_AbC1'], $this->orderMappings);
        self::assertNotNull($this->fulfillmentExportedAt);
    }

    public function testOtherValidationFailureIsNotRecovered(): void
    {
        $this->replies = [
            new Response(422, [], '{"message":"Email already exists with another customer","id":"ford_1"}'),
        ];

        $failure = $this->captureFailure($this->exportFulfillment(...));

        self::assertInstanceOf(HttpRequestException::class, $failure->getPrevious());
        self::assertSame(['POST v3/private/orders'], $this->sent());
        self::assertSame([], $this->orderMappings);
        self::assertNull($this->fulfillmentExportedAt);
    }

    public function testClosedOrIncompleteOrderFailsWithoutARequest(): void
    {
        foreach ([Order::STATE_CLOSED, Order::STATE_PROCESSING] as $state) {
            $this->orderState = $state;

            $failure = $this->captureFailure($this->exportFulfillment(...));

            self::assertInstanceOf(UnexpectedValueException::class, $failure->getPrevious());
        }
        self::assertSame([], $this->sent());
    }

    public function testOrderWithoutReviewableItemsIsSkipped(): void
    {
        $this->lineItems = [];

        $this->exportOrder();
        $this->exportFulfillment();

        self::assertSame([], $this->sent());
        self::assertNull($this->fulfillmentExportedAt);
    }

    public function testOrderUpdateSynchronizesTheCustomer(): void
    {
        $this->orderMappings = [self::ORDER_ID => 'ford_1'];
        $this->replies = [
            new Response(200, [], '{"customer_id":"fcus_1"}'),
            new Response(200, [], '{"id":"fcus_1","name":"Name","email":"old@example.com"}'),
            new Response(200, [], '{"data":[]}'),
            new Response(201, [], '{"id":"fcus_2"}'),
            new Response(200, [], '{}'),
        ];

        $this->exportOrderUpdate();

        self::assertSame(
            [
                'PUT v3/private/orders/ford_1',
                'GET v3/private/customers/fcus_1',
                'GET v3/private/customers',
                'POST v3/private/customers',
                'PUT v3/private/orders/ford_1',
            ],
            $this->sent()
        );
    }

    public function testProductIsUpdatedAfterAFailedStatusRequestInsteadOfCreatedAgain(): void
    {
        $this->replies = [new Response(201, [], '{"id":"fprd_1"}'), new Response(503)];

        $this->captureFailure($this->exportProduct(...));

        self::assertSame(['POST v3/private/products', 'PUT v3/private/products/fprd_1'], $this->sent());
        self::assertArrayNotHasKey('status', $this->requests[0][1]);
        self::assertSame('published', $this->requests[1][1]['status']);
        self::assertSame([self::PRODUCT_ID => 'fprd_1'], $this->productMappings);

        $this->replies = [new Response(200, [], '{}')];
        $this->requests = [];
        $this->exportProduct();

        self::assertSame(['PUT v3/private/products/fprd_1'], $this->sent());
    }

    public function testProductMissingInFeraIsRecreatedAndRemappedBeforeItsStatusRequest(): void
    {
        $this->productMappings = [self::PRODUCT_ID => 'fprd_old'];
        $this->replies = [
            new Response(404, [], '{"code":"not_found"}'),
            new Response(201, [], '{"id":"fprd_new"}'),
            new Response(503),
        ];

        $this->captureFailure($this->exportProduct(...));

        self::assertSame(
            ['PUT v3/private/products/fprd_old', 'POST v3/private/products', 'PUT v3/private/products/fprd_new'],
            $this->sent()
        );
        self::assertSame([self::PRODUCT_ID => 'fprd_new'], $this->productMappings);
    }

    public function testTransportFailuresKeepTheirCauses(): void
    {
        $this->replies = [
            fn (RequestInterface $request) => new ConnectException('Connection refused', $request),
            fn (RequestInterface $request) => new RequestException('Connection reset', $request),
        ];

        $refused = $this->captureFailure($this->exportOrder(...))->getPrevious();
        self::assertInstanceOf(FeraApiException::class, $refused);
        self::assertInstanceOf(ConnectException::class, $refused->getPrevious());

        $reset = $this->captureFailure($this->exportOrder(...))->getPrevious();
        self::assertInstanceOf(HttpRequestException::class, $reset);
        self::assertNull($reset->getStatusCode());
        self::assertInstanceOf(RequestException::class, $reset->getPrevious());
    }

    private function captureFailure(callable $delivery): RuntimeException
    {
        try {
            $delivery();
        } catch (RuntimeException $failure) {
            return $failure;
        }
        self::fail('The delivery was expected to fail.');
    }

    /**
     * @return string[]
     */
    private function sent(): array
    {
        return array_column($this->requests, 0);
    }

    private function exportOrder(): void
    {
        $this->createHandler(ExportOrderHandler::class, [
            $this->createOrderRepository(),
            $this->createOrderExporter(),
            $this->createOrderExportManager(),
        ])->process(self::ORDER_ID);
    }

    private function exportFulfillment(): void
    {
        $fulfillment = $this->createStub(FeraOrderFulfillment::class);
        $fulfillment->method('getExportedAt')->willReturnCallback(fn () => $this->fulfillmentExportedAt);
        $fulfillment->method('getCompletedAt')->willReturn('2026-01-01 10:00:00');
        $factory = $this->createStub(FeraOrderFulfillmentFactory::class);
        $factory->method('create')->willReturn($fulfillment);

        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtDate')->willReturn('2026-01-02 10:00:00');

        $this->createHandler(ExportFulfillmentHandler::class, [
            $this->createOrderRepository(),
            $this->createOrderExportManager(),
            $this->createOrderExporter(),
            new OrdersClient($this->createApiClient()),
            $factory,
            $dateTime,
        ])->process(self::ORDER_ID);
    }

    private function exportOrderUpdate(): void
    {
        $builder = $this->createStub(OrderDataBuilder::class);
        $builder->method('buildOrderData')->willReturn([
            'external_id' => self::ORDER_ID,
            'customer' => ['name' => 'Name', 'email' => 'new@example.com'],
        ]);
        $apiClient = $this->createApiClient();

        $this->createHandler(ExportOrderUpdateHandler::class, [
            $this->createOrderRepository(),
            $this->createOrderExportManager(),
            new OrderUpdater(
                $this->createHelper(),
                $this->createStub(EventManager::class),
                $this->createDataObjectFactory(),
                $builder,
                new OrdersClient($apiClient),
                new CustomersClient($apiClient)
            ),
        ])->process(self::ORDER_ID);
    }

    private function exportProduct(): void
    {
        $store = $this->createStub(Store::class);
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(self::PRODUCT_ID);
        $product->method('getStore')->willReturn($store);
        $product->method('getData')->willReturnCallback(fn (string $key) => $key === 'store_id' ? 1 : null);
        $product->method('getSku')->willReturn('sku');
        $product->method('getName')->willReturn('Product');
        $product->method('getCreatedAt')->willReturn('2026-01-01 10:00:00');
        $product->method('getUpdatedAt')->willReturn('2026-01-01 10:00:00');
        $product->method('getTypeId')->willReturn('simple');
        $product->method('getStatus')->willReturn(1);
        $repository = $this->createStub(ProductRepositoryInterface::class);
        $repository->method('getById')->willReturn($product);

        $manager = $this->createStub(ProductExportManager::class);
        $manager->method('getFeraIdsByProductIds')->willReturnCallback(fn () => $this->productMappings);
        $save = function (mixed $product, string $feraId): void {
            $this->productMappings[self::PRODUCT_ID] = $feraId;
        };
        $manager->method('saveSuccessfulExport')->willReturnCallback($save);
        $manager->method('updateFeraId')->willReturnCallback($save);

        $storeGroupService = $this->createStub(StoreGroupService::class);
        $storeGroupService->method('getStoresToMainStoresMap')->willReturn([1 => 1]);
        $message = $this->createStub(Message::class);
        $message->method('getProductId')->willReturn(self::PRODUCT_ID);
        $message->method('getStoreId')->willReturn(1);
        $helper = $this->createHelper();

        $this->createHandler(ExportProductHandler::class, [
            $repository,
            new ProductExporter(
                $helper,
                $this->createStub(StockResolverInterface::class),
                $this->createStub(GetProductSalableQtyInterface::class),
                $this->createStub(AreProductsSalableInterface::class),
                $this->createStub(EventManager::class),
                $this->createDataObjectFactory(),
                $repository,
                $manager,
                new ProductsClient($this->createApiClient(), $helper),
                $this->createStub(GetSourceItemsBySkuInterface::class),
                $this->createStub(IsSourceItemManagementAllowedForProductTypeInterface::class),
                $this->createStub(Emulation::class)
            ),
            $storeGroupService,
        ])->process($message);
    }

    /**
     * @param object[] $collaborators
     */
    private function createHandler(string $class, array $collaborators): object
    {
        $connection = $this->createConnection();
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resource = $this->createStub(FulfillmentResource::class);
        $resource->method('getConnection')->willReturn($connection);
        $collaborators = [
            ...$collaborators,
            $resourceConnection,
            $resource,
            $this->createHelper(),
            $this->createStub(LoggerInterface::class),
        ];

        $arguments = [];
        foreach ((new ReflectionMethod($class, '__construct'))->getParameters() as $parameter) {
            $type = (string) $parameter->getType();
            $matches = array_filter($collaborators, fn (object $collaborator): bool => $collaborator instanceof $type);
            self::assertNotEmpty($matches, "No collaborator for {$type}");
            $arguments[] = reset($matches);
        }

        return new $class(...$arguments);
    }

    private function createOrderExporter(): OrderExporter
    {
        $builder = $this->createStub(OrderDataBuilder::class);
        $builder->method('buildOrderData')->willReturnCallback(
            fn () => ['external_id' => (string) self::ORDER_ID, 'line_items' => $this->lineItems]
        );

        return new OrderExporter(
            $this->createHelper(),
            $this->createStub(EventManager::class),
            $this->createDataObjectFactory(),
            $this->createOrderExportManager(),
            $builder,
            new OrdersClient($this->createApiClient()),
            $this->createStub(MissingProductExportScheduler::class)
        );
    }

    private function createApiClient(): ApiClient
    {
        $handler = function (RequestInterface $request): PromiseInterface {
            $this->transactionLevels[] = $this->transactionLevel;
            $this->requests[] = [
                $request->getMethod() . ' ' . ltrim($request->getUri()->getPath(), '/'),
                json_decode((string) $request->getBody(), true) ?? [],
            ];
            $reply = array_shift($this->replies);
            self::assertNotNull($reply, 'Unexpected request');
            if (is_callable($reply)) {
                $reply = $reply($request);
            }

            return $reply instanceof Throwable ? Create::rejectionFor($reply) : Create::promiseFor($reply);
        };
        $factory = $this->createStub(ClientFactory::class);
        $factory->method('create')->willReturn(new Client(['handler' => HandlerStack::create($handler)]));

        return new ApiClient($factory, $this->createHelper(), new Json());
    }

    private function createOrderExportManager(): OrderExportManager
    {
        $manager = $this->createStub(OrderExportManager::class);
        $manager->method('getFeraId')->willReturnCallback(fn (int $id) => $this->orderMappings[$id] ?? null);
        $manager->method('isExported')->willReturnCallback(fn (int $id) => isset($this->orderMappings[$id]));
        $manager->method('saveSuccessfulExport')->willReturnCallback(function (mixed $order, string $feraId): void {
            $this->orderMappings[self::ORDER_ID] = $feraId;
        });

        return $manager;
    }

    private function createOrderRepository(): OrderRepositoryInterface
    {
        $order = $this->createStub(Order::class);
        $order->method('getEntityId')->willReturn(self::ORDER_ID);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getState')->willReturnCallback(fn () => $this->orderState);
        $repository = $this->createStub(OrderRepositoryInterface::class);
        $repository->method('get')->willReturn($order);

        return $repository;
    }

    private function createHelper(): FeraHelper
    {
        $helper = $this->createStub(FeraHelper::class);
        $helper->method('isEnabled')->willReturn(true);
        $helper->method('isMinimizeDataSharingEnabled')->willReturn(true);
        $helper->method('getApiUrl')->willReturn('https://api.fera.test/');
        $helper->method('formatDate')->willReturnArgument(0);
        $helper->method('getProductThumbnailUrl')->willReturn('https://example.com/image.jpg');

        return $helper;
    }

    private function createDataObjectFactory(): DataObjectFactory
    {
        $factory = $this->createStub(DataObjectFactory::class);
        $factory->method('create')->willReturnCallback(fn (array $arguments) => new DataObject($arguments['data']));

        return $factory;
    }

    /**
     * A connection that counts open transactions, so that a request made inside one fails the test.
     */
    private function createConnection(): AdapterInterface
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('beginTransaction')->willReturnCallback(function () use ($connection) {
            $this->transactionLevel++;
            return $connection;
        });
        $connection->method('commit')->willReturnCallback(function () use ($connection) {
            $this->transactionLevel--;
            return $connection;
        });
        $connection->method('rollBack')->willReturnCallback(function () use ($connection) {
            $this->transactionLevel--;
            return $connection;
        });
        $connection->method('update')->willReturnCallback(function (mixed $table, array $bind): int {
            $this->fulfillmentExportedAt = $bind['exported_at'];
            return 1;
        });

        return $connection;
    }
}
