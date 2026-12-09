<?php
namespace Shop\Blog\Controller\Subscribe;

use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;

class Index implements HttpPostActionInterface
{
    public function __construct(private Session $session)
    {
    }

    public function execute()
    {
        // Guests can subscribe too: isLoggedIn() only picks the email source.
        $email = $this->session->isLoggedIn() ? 'customer' : 'guest';

        return $email;
    }
}
