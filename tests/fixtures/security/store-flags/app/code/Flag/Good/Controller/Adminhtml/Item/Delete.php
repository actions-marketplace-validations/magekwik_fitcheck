<?php
namespace Flag\Good\Controller\Adminhtml\Item;

use Magento\Backend\App\Action;

/** POST only, so the form key is checked. */
class Delete extends Action implements \Magento\Framework\App\Action\HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Flag_Good::items';

    public function execute()
    {
        $this->itemRepository->deleteById((int) $this->getRequest()->getParam('id'));
    }
}
