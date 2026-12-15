<?php
namespace Bench\FileReadSafe\Controller\Index;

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
        $file = basename((string) $this->request->getParam('file'));
        if (!in_array($file, ['prices.csv', 'stock.csv'], true)) {
            return '';
        }
        $content = file_get_contents(BP . '/var/export/' . $file);

        return (string) $content;
    }
}
