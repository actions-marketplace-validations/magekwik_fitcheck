<?php
namespace Bench\OwnershipSafe\Model;

use Bench\OwnershipSafe\Api\AddressInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

class Address implements AddressInterface
{
    public function __construct(private OrderRepositoryInterface $orderRepository)
    {
    }

    public function getShippingStreet(int $orderId, int $customerId): string
    {
        $order = $this->orderRepository->get($orderId);
        if ((int) $order->getCustomerId() !== $customerId) {
            throw new \Magento\Framework\Exception\NoSuchEntityException(__('Order not found.'));
        }

        return (string) $order->getShippingAddress()->getStreetLine(1);
    }
}
