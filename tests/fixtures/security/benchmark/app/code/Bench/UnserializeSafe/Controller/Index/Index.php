<?php
namespace Bench\UnserializeSafe\Controller\Index;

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
        $state = base64_decode((string) $this->request->getParam('state'));
        $data = unserialize($state, ['allowed_classes' => false]);

        return is_array($data) ? $data : [];
    }
}
