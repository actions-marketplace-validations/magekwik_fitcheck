<?php
namespace Shop\Blog\Model;

use Shop\Blog\Api\PostRepositoryInterface;

class PostRepository implements PostRepositoryInterface
{
    public function get(int $id)
    {
        return $id;
    }

    public function saveComment(int $customerId, string $text)
    {
        return true;
    }

    public function deleteAll()
    {
        return true;
    }
}
