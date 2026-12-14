<?php
namespace Bench\OwnershipSafe\Api;

interface AddressInterface
{
    public function getShippingStreet(int $orderId, int $customerId): string;
}
