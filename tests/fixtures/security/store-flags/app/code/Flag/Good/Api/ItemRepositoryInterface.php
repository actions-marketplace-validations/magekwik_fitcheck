<?php
namespace Flag\Good\Api;

interface ItemRepositoryInterface
{
    public function getById(int $id);

    public function getList();

    public function deleteById(int $id);
}
