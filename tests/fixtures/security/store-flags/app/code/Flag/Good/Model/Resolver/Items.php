<?php
namespace Flag\Good\Model\Resolver;

use Magento\Framework\GraphQl\Query\ResolverInterface;
use Flag\Good\Api\ItemRepositoryInterface;

class Items implements ResolverInterface
{
    public function __construct(private readonly ItemRepositoryInterface $items)
    {
    }

    public function resolve($field, $context, $info, ?array $value = null, ?array $args = null)
    {
        return $this->items->getList()->getColumnValues('name');
    }
}
