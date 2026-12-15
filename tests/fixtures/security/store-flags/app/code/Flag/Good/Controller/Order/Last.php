<?php
namespace Flag\Good\Controller\Order;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

/** Shows the order just placed: the ID comes from the checkout session, not the request. */
class Last implements HttpGetActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly Session $checkoutSession,
    ) {
    }

    public function execute()
    {
        $format = $this->request->getParam('format');
        $orderId = (int) $this->checkoutSession->getLastOrderId();
        $order = $this->orderRepository->get($orderId);

        return $format . $order->getIncrementId();
    }
}
