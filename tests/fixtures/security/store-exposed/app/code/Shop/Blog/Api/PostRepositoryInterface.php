<?php
namespace Shop\Blog\Api;

interface PostRepositoryInterface
{
    public function get(int $id);
}
