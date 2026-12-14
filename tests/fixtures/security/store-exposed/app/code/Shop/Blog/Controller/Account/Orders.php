<?php
namespace Shop\Blog\Controller\Account;

use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;

/**
 * Calls authenticate() but ignores its result: authenticate() only sets a redirect and returns
 * false, so the rest of the action still runs for a logged-out visitor.
 */
class Orders implements HttpGetActionInterface
{
    public function __construct(private Session $session, private RequestInterface $request)
    {
    }

    public function execute()
    {
        $this->session->authenticate();

        return $this->request->getParam('id');
    }
}
