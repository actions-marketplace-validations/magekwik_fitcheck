<?php
namespace Shop\Blog\Model\Resolver;

class Post
{
    public function resolve($field, $context, $info, ?array $value = null, ?array $args = null)
    {
        return ['title' => 'x'];
    }
}
