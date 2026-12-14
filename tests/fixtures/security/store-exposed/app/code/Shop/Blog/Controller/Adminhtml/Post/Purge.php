<?php
namespace Shop\Blog\Controller\Adminhtml\Post;

use Magento\Backend\App\Action;

class Purge extends Action
{
    public const ADMIN_RESOURCE = 'Shop_Blog::manage';

    public function execute()
    {
    }

    protected function _isAllowed()
    {
        return true;
    }
}
