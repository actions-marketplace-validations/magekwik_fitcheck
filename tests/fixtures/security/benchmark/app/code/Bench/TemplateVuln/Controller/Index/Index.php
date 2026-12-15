<?php
namespace Bench\TemplateVuln\Controller\Index;

use Magento\Cms\Model\Template\FilterProvider;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;

class Index implements HttpGetActionInterface
{
    public function __construct(
        private RequestInterface $request,
        private FilterProvider $filterProvider,
    ) {
    }

    public function execute()
    {
        $message = (string) $this->request->getParam('message');

        return $this->filterProvider->getPageFilter()->filter('<p>' . $message . '</p>');
    }
}
