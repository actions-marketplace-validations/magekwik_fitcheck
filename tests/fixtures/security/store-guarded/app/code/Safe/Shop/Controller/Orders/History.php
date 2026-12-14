<?php
namespace Safe\Shop\Controller\Orders;

use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;

class History implements HttpGetActionInterface
{
    public function __construct(private Session $session)
    {
    }

    public function execute()
    {
        if (!$this->session->authenticate()) {
            return null;
        }

        return 'history';
    }
}
