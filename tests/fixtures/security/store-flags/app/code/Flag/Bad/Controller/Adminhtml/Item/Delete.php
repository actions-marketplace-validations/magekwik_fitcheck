<?php
namespace Flag\Bad\Controller\Adminhtml\Item;

use Magento\Backend\App\Action;

/** Accepts GET and deletes: only the admin secret URL key stops CSRF. */
class Delete extends Action
{
    public const ADMIN_RESOURCE = 'Flag_Bad::items';

    public function execute()
    {
        $this->itemRepository->deleteById((int) $this->getRequest()->getParam('id'));
    }
}
