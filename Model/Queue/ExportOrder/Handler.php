<?php

declare(strict_types=1);

namespace Fera\Ai\Model\Queue\ExportOrder;

use Fera\Ai\Helper\Data as FeraHelper;
use Fera\Ai\Model\OrderExportManager;
use Fera\Ai\Services\OrderExporter;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

class Handler
{
    public function __construct(
        private OrderRepositoryInterface $orderRepository,
        private OrderExporter $orderExporter,
        private FeraHelper $helper,
        private LoggerInterface $logger,
        private OrderExportManager $orderExportManager
    ) {
    }

    public function process(int $orderId): void
    {
        try {
            $this->processOrder($orderId);
        } catch (\Throwable $exception) {
            $this->logger->error(
                $exception->getMessage(),
                ['exception' => $exception, 'trace' => $exception->getTrace()]
            );
            
            throw new RuntimeException(
                'Unable to process the queue message: ' . $exception->getMessage(),
                $exception->getCode(),
                $exception
            );
        } finally {
            if ($this->orderRepository instanceof ResetAfterRequestInterface) {
                // Reset the repository state to avoid stale data issues
                $this->orderRepository->_resetState();
            }
            $this->orderExporter->_resetState();
        }
    }

    private function processOrder(int $orderId): void
    {
        $order = $this->orderRepository->get($orderId);

        $storeId = (int) $order->getStoreId();

        if (!$this->helper->isEnabled($storeId)) {
            return;
        }

        if ($this->orderExportManager->isExported((int)$order->getEntityId())) {
            return;
        }

        $this->orderExporter->pushOrder($order, [], false);
    }
}
