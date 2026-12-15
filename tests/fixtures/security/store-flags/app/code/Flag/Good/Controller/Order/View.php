<?php
namespace Flag\Good\Controller\Order;

use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

/** Shows an order only to the customer who placed it. */
class View implements HttpGetActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly Session $session,
    ) {
    }

    public function execute()
    {
        $order = $this->orderRepository->get((int) $this->request->getParam('order_id'));
        if ((int) $order->getCustomerId() !== (int) $this->session->getCustomerId()) {
            return null;
        }

        return $order->getIncrementId();
    }
}
