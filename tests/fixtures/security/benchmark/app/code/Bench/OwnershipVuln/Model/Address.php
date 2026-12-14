<?php
namespace Bench\OwnershipVuln\Model;

use Bench\OwnershipVuln\Api\AddressInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

class Address implements AddressInterface
{
    public function __construct(private OrderRepositoryInterface $orderRepository)
    {
    }

    public function getShippingStreet(int $orderId, int $customerId): string
    {
        $order = $this->orderRepository->get($orderId);

        return (string) $order->getShippingAddress()->getStreetLine(1);
    }
}
