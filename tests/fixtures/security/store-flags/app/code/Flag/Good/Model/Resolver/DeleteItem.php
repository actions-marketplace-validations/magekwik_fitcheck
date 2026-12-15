<?php
namespace Flag\Good\Model\Resolver;

use Magento\Framework\GraphQl\Query\ResolverInterface;
use Flag\Good\Api\ItemRepositoryInterface;

class DeleteItem implements ResolverInterface
{
    public function __construct(private readonly Guard $guard, private readonly ItemRepositoryInterface $items)
    {
    }

    public function resolve($field, $context, $info, ?array $value = null, ?array $args = null)
    {
        $this->guard->assertAllowed($context);
        $this->items->deleteById((int) $args['id']);

        return true;
    }
}
