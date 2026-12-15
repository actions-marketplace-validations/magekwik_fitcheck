<?php
namespace Flag\Bad\Controller\Order;

use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

/** Shows any order by ID. */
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

        return $order->getIncrementId();
    }
}
