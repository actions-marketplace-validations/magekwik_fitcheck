<?php
namespace Flag\Bad\Api;

interface ItemRepositoryInterface
{
    public function getById(int $id);

    public function getList();

    public function deleteById(int $id);
}
