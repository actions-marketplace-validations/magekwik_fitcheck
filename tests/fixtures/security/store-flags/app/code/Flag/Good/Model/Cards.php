<?php
namespace Flag\Good\Model;

use Flag\Good\Api\CardsInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;

class Cards implements CardsInterface
{
    public function __construct(private readonly CustomerRepositoryInterface $customerRepository)
    {
    }

    public function getList(int $customerId): array
    {
        return [$this->customerRepository->getById($customerId)->getEmail()];
    }
}
