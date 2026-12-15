<?php
namespace Bench\DynamicVuln\Controller\Index;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\ObjectManagerInterface;

class Index implements HttpGetActionInterface
{
    public function __construct(
        private RequestInterface $request,
        private ObjectManagerInterface $objectManager,
    ) {
    }

    public function execute()
    {
        $type = (string) $this->request->getParam('type');
        $exporter = $this->objectManager->create($type);

        return $exporter->export();
    }
}
