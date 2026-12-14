<?php
namespace Bench\OwnershipVuln\Api;

interface AddressInterface
{
    public function getShippingStreet(int $orderId, int $customerId): string;
}
