<?php
namespace Bench\UploadSafe\Controller\Index;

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
        $note = substr((string) $this->request->getParam('note'), 0, 500);
        $dir = BP . '/var/bench_notes';
        $name = bin2hex(random_bytes(16)) . '.txt';
        file_put_contents($dir . '/' . $name, $note);

        return $name;
    }
}
