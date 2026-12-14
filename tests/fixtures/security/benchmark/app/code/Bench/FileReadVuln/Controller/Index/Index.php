<?php
namespace Bench\FileReadVuln\Controller\Index;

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
        $file = (string) $this->request->getParam('file');
        $content = file_get_contents(BP . '/var/export/' . $file);

        return (string) $content;
    }
}
