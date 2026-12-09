<?php
namespace Shop\Blog\Controller\Account;

use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;

class Index implements HttpGetActionInterface
{
    public function __construct(private Session $session, private $redirect)
    {
    }

    public function execute()
    {
        if (!$this->session->isLoggedIn()) {
            return $this->redirect->setPath('customer/account/login');
        }

        return null;
    }
}
