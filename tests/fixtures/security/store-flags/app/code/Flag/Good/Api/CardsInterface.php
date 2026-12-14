<?php
namespace Flag\Good\Api;

interface CardsInterface
{
    public function getList(int $customerId): array;
}
