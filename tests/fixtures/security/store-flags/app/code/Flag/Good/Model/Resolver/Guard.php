<?php
namespace Flag\Good\Model\Resolver;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;

/** Throws when the caller is not an allowed admin. */
class Guard
{
    public function __construct(private readonly AuthorizationInterface $authorization)
    {
    }

    public function assertAllowed($context): bool
    {
        if (!$this->authorization->isAllowed('Flag_Good::items')) {
            throw new GraphQlAuthorizationException(__('Admin authentication required.'));
        }

        return true;
    }
}
