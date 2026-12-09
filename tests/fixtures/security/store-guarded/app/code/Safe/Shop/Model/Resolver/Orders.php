<?php
namespace Safe\Shop\Model\Resolver;

class Orders
{
    public function resolve($field, $context, $info, ?array $value = null, ?array $args = null)
    {
        if ($context->getExtensionAttributes()->getIsCustomer() === false) {
            throw new \Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException(__('Log in first.'));
        }

        return [];
    }
}
