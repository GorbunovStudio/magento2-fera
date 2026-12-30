<?php

declare(strict_types=1);

namespace Fera\Ai\Test\Unit\Cron;

use Fera\Ai\Cron\EnqueueFulfillmentExports;
use Fera\Ai\Helper\Data as FeraHelper;
use Fera\Ai\Model\FeraOrderFulfillment;
use Fera\Ai\Model\ResourceModel\FeraOrderFulfillment as FulfillmentResource;
use Fera\Ai\Model\ResourceModel\FeraOrderFulfillment\Collection;
use Fera\Ai\Model\ResourceModel\FeraOrderFulfillment\CollectionFactory;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The fulfillment table lives in SQLite, so the filters, ordering and limit the cron sets are really applied.
 */
class EnqueueFulfillmentExportsTest extends TestCase
{
    private PDO $db;

    /** @var int[] */
    private array $published = [];

    private ?int $failingOrderId = null;

    /** @var string[] */
    private array $errors = [];

    /** @var array<int,int> Store ID => fulfillment export delay in days */
    private array $delays = [1 => 0, 2 => 0];

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec(
            'CREATE TABLE fulfillment (id INTEGER PRIMARY KEY, order_id INTEGER, store_id INTEGER,'
            . ' completed_at TEXT, enqueued_at TEXT, exported_at TEXT)'
        );
    }

    public function testOldestOrdersOfAllStoresShareOneBatchAndTheRestGoNext(): void
    {
        // Later IDs complete earlier, and the stores alternate.
        for ($id = 1; $id <= 40; $id++) {
            $this->addOrder($id, $id % 2 + 1, sprintf('2026-01-01 10:%02d:00', 60 - $id));
        }

        $this->runCron();
        self::assertSame(range(140, 116), $this->published);

        $this->published = [];
        $this->runCron();
        self::assertSame(range(115, 101), $this->published);
    }

    public function testEqualCompletionTimesAreOrderedByRowId(): void
    {
        $this->addOrder(2, 1, '2026-01-01 10:00:00');
        $this->addOrder(1, 2, '2026-01-01 10:00:00');

        $this->runCron();

        self::assertSame([101, 102], $this->published);
    }

    public function testStoreDelayDisabledStoresAndProcessedOrdersAreFilteredOut(): void
    {
        $this->delays = [1 => 12, 2 => 0];
        $recent = gmdate('Y-m-d H:i:s', strtotime('-1 day'));
        $this->addOrder(1, 1, $recent);
        $this->addOrder(2, 2, $recent);
        $this->addOrder(3, 1, '2026-01-01 10:00:00');
        $this->addOrder(4, 3, '2026-01-01 10:00:00');
        $this->addOrder(5, 2, '2026-01-01 10:00:00', enqueuedAt: '2026-01-02 10:00:00');
        $this->addOrder(6, 2, '2026-01-01 10:00:00', exportedAt: '2026-01-02 10:00:00');
        $this->addOrder(7, 2, null);

        $this->runCron();

        self::assertSame([103, 102], $this->published);
    }

    public function testNothingIsEnqueuedWithoutEnabledStores(): void
    {
        $this->delays = [];
        $this->addOrder(1, 1, '2026-01-01 10:00:00');

        $this->runCron();

        self::assertSame([], $this->published);
    }

    public function testFailedPublicationLeavesTheOrderForALaterRun(): void
    {
        $this->addOrder(1, 1, '2026-01-01 10:00:00');
        $this->addOrder(2, 1, '2026-01-01 11:00:00');
        $this->failingOrderId = 102;

        $this->runCron();
        self::assertSame([101], $this->published);
        self::assertSame(['Failed to enqueue fulfillment exports: Publication failed'], $this->errors);
        $this->errors = [];

        $this->failingOrderId = null;
        $this->published = [];
        $this->runCron();
        self::assertSame([102], $this->published);
        self::assertSame([], $this->errors);
    }

    private function addOrder(
        int $id,
        int $storeId,
        ?string $completedAt,
        ?string $enqueuedAt = null,
        ?string $exportedAt = null
    ): void {
        $this->db->prepare('INSERT INTO fulfillment VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$id, $id + 100, $storeId, $completedAt, $enqueuedAt, $exportedAt]);
    }

    private function runCron(): void
    {
        $stores = [];
        foreach ([1, 2, 3] as $storeId) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn($storeId);
            $stores[] = $store;
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);

        $helper = $this->createStub(FeraHelper::class);
        $helper->method('isEnabled')->willReturnCallback(fn (int $id): bool => isset($this->delays[$id]));
        $helper->method('getFulfillmentExportDelayDays')->willReturnCallback(fn (int $id): int => $this->delays[$id]);

        $collectionFactory = $this->createStub(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback($this->createCollection(...));

        $publisher = $this->createStub(PublisherInterface::class);
        $publisher->method('publish')->willReturnCallback(function (string $topic, int $orderId): void {
            if ($orderId === $this->failingOrderId) {
                throw new RuntimeException('Publication failed');
            }
            $this->published[] = $orderId;
        });

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('quoteInto')->willReturnCallback(
            fn (string $text, mixed $value): string => str_replace('?', $this->db->quote((string) $value), $text)
        );
        $connection->method('beginTransaction')->willReturnCallback(function () use ($connection): AdapterInterface {
            $this->db->beginTransaction();
            return $connection;
        });
        $connection->method('commit')->willReturnCallback(function () use ($connection): AdapterInterface {
            $this->db->commit();
            return $connection;
        });
        $connection->method('rollBack')->willReturnCallback(function () use ($connection): AdapterInterface {
            $this->db->rollBack();
            return $connection;
        });
        $connection->method('update')->willReturnCallback(function (mixed $table, array $bind, array $where): int {
            $statement = $this->db->prepare('UPDATE fulfillment SET enqueued_at = ? WHERE order_id = ?');
            $statement->execute([$bind['enqueued_at'], $where['order_id = ?']]);
            return $statement->rowCount();
        });

        $resource = $this->createStub(FulfillmentResource::class);
        $resource->method('getConnection')->willReturn($connection);

        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtDate')->willReturnCallback(
            fn (?string $format = null, mixed $input = null): string => gmdate('Y-m-d H:i:s', $input ?? time())
        );

        (new EnqueueFulfillmentExports(
            $storeManager,
            $helper,
            $collectionFactory,
            $publisher,
            $this->createLogger(),
            $resource,
            $dateTime
        ))->execute();
    }

    private function createLogger(): LoggerInterface
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(function (string $message): void {
            $this->errors[] = $message;
        });

        return $logger;
    }

    private function createCollection(): Collection
    {
        $where = [];
        $order = [];
        $limit = null;
        $collection = $this->createStub(Collection::class);

        $select = $this->createStub(Select::class);
        $select->method('where')->willReturnCallback(function (string $condition) use (&$where, $select): Select {
            $where[] = "({$condition})";
            return $select;
        });
        $collection->method('getSelect')->willReturn($select);
        $collection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, array $condition) use (&$where, $collection): Collection {
                $where[] = match (array_key_first($condition)) {
                    'null' => "{$field} IS NULL",
                    'notnull' => "{$field} IS NOT NULL",
                };
                return $collection;
            }
        );
        $collection->method('setOrder')->willReturnCallback(
            function (string $field, string $direction) use (&$order, $collection): Collection {
                $order[] = "{$field} {$direction}";
                return $collection;
            }
        );
        $collection->method('setPageSize')->willReturnCallback(
            function (int $size) use (&$limit, $collection): Collection {
                $limit = $size;
                return $collection;
            }
        );
        $collection->method('getIterator')->willReturnCallback(
            function () use (&$where, &$order, &$limit): \ArrayIterator {
                $rows = $this->db->query(
                    'SELECT order_id FROM fulfillment AS main_table WHERE ' . implode(' AND ', $where)
                    . ' ORDER BY ' . implode(', ', $order) . ' LIMIT ' . $limit
                )->fetchAll(PDO::FETCH_COLUMN);

                return new \ArrayIterator(array_map(function (int $orderId): FeraOrderFulfillment {
                    $fulfillment = $this->createStub(FeraOrderFulfillment::class);
                    $fulfillment->method('getOrderId')->willReturn($orderId);
                    return $fulfillment;
                }, $rows));
            }
        );

        return $collection;
    }
}
