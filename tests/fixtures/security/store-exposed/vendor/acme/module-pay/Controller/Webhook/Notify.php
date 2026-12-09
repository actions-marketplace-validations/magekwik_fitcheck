<?php
namespace Acme\Pay\Controller\Webhook;

use Magento\Framework\App\Action\HttpPostActionInterface;

class Notify implements HttpPostActionInterface
{
    public function execute()
    {
        // Marks the order paid from the posted status. No check of who sent it.
    }
}
