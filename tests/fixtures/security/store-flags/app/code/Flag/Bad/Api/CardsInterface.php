<?php
namespace Flag\Bad\Api;

interface CardsInterface
{
    public function getList(int $customerId): array;
}
