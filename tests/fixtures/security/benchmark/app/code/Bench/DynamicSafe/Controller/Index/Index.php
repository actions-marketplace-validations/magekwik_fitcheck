<?php
namespace Bench\DynamicSafe\Controller\Index;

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
        $map = ['csv' => \Bench\DynamicSafe\Model\CsvExporter::class, 'xml' => \Bench\DynamicSafe\Model\XmlExporter::class];
        $type = (string) $this->request->getParam('type');
        if (!isset($map[$type])) {
            return '';
        }
        $exporter = $this->objectManager->create($map[$type]);

        return $exporter->export();
    }
}
