<?php
namespace Shop\Blog\Controller\Adminhtml\Post;

use Magento\Framework\App\Action\HttpGetActionInterface;

/** Admin URL that implements the action interface directly: the admin login check never runs. */
class Preview implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Shop_Blog::post';

    public function execute()
    {
    }
}
