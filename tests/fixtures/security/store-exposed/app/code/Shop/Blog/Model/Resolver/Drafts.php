<?php
namespace Shop\Blog\Model\Resolver;

use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;

class Drafts
{
    public function resolve($field, $context, $info, ?array $value = null, ?array $args = null)
    {
        if (!$context->getUserId()) {
            throw new GraphQlAuthorizationException(__('Log in first.'));
        }

        return [];
    }
}
