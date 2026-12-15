<?php
namespace Bench\SqlSafe\Controller\Index;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;

class Index implements HttpGetActionInterface
{
    public function __construct(
        private RequestInterface $request,
        private ResourceConnection $resource,
    ) {
    }

    public function execute()
    {
        $sku = (string) $this->request->getParam('sku');
        $connection = $this->resource->getConnection();
        $rows = $connection->fetchAll('SELECT entity_id, sku FROM catalog_product_entity WHERE sku = ' . $connection->quote($sku));

        return $rows;
    }
}
