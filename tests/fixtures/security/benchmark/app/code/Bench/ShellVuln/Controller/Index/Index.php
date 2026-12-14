<?php
namespace Bench\ShellVuln\Controller\Index;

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
        $file = (string) $this->request->getParam('image');
        $output = shell_exec('identify ' . $file);

        return (string) $output;
    }
}
