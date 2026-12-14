<?php
namespace Flag\Good\Controller\Newsletter;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Flag\Good\Api\ItemRepositoryInterface;

/** Checks the form key before deleting. */
class Unsubscribe implements HttpGetActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly \Magento\Framework\Data\Form\FormKey\Validator $formKeyValidator,
        private readonly ItemRepositoryInterface $items,
    ) {
    }

    public function execute()
    {
        if (!$this->formKeyValidator->validate($this->request)) {
            return null;
        }
        $this->items->deleteById((int) $this->request->getParam('id'));

        return null;
    }
}
