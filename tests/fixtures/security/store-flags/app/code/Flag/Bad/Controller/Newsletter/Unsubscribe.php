<?php
namespace Flag\Bad\Controller\Newsletter;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Flag\Bad\Api\ItemRepositoryInterface;

/** Deletes on a GET request with no form key check: a link can do it for a logged-in visitor. */
class Unsubscribe implements HttpGetActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly ItemRepositoryInterface $items,
    ) {
    }

    public function execute()
    {
        $this->items->deleteById((int) $this->request->getParam('id'));

        return null;
    }
}
