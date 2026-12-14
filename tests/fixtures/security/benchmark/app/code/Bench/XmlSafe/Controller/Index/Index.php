<?php
namespace Bench\XmlSafe\Controller\Index;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;

class Index implements HttpGetActionInterface
{
    public function __construct(
        private RequestInterface $request,
    ) {
    }

    public function execute()
    {
        $xml = (string) $this->request->getContent();
        $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);

        return $doc === false ? '' : (string) $doc->sku;
    }
}
