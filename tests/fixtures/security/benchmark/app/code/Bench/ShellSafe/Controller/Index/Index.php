<?php
namespace Bench\ShellSafe\Controller\Index;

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
        $size = (int) $this->request->getParam('size');
        $size = max(16, min($size, 2048));
        $output = shell_exec('/usr/bin/convert /srv/bench/logo.png -resize ' . escapeshellarg($size . 'x' . $size) . ' png:-');

        return (string) $output;
    }
}
