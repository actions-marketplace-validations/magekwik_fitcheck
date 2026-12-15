<?php
namespace Flag\Bad\Model\Resolver;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;

/** Returns false but never throws, and the resolver ignores the result. */
class Guard
{
    public function __construct(private readonly AuthorizationInterface $authorization)
    {
    }

    public function assertAllowed($context): bool
    {
        if (!$this->authorization->isAllowed('Flag_Bad::items')) {
            return false;
        }

        return true;
    }
}
