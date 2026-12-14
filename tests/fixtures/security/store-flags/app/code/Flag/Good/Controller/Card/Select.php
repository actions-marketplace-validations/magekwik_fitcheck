<?php
namespace Flag\Good\Controller\Card;

use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Vault\Api\PaymentTokenManagementInterface;

/** Picks a saved card by its public hash, scoped to the logged-in customer. */
class Select implements HttpPostActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly PaymentTokenManagementInterface $paymentTokenManagement,
        private readonly Session $customerSession,
    ) {
    }

    public function execute()
    {
        $hash = (string) $this->request->getParam('hash');
        $token = $this->paymentTokenManagement->getByPublicHash($hash, (int) $this->customerSession->getCustomerId());

        return $token?->getGatewayToken();
    }
}
