<?php
namespace Flag\Good\Model;

use Flag\Good\Api\InfoInterface;

class Info implements InfoInterface
{
    public function __construct()
    {
    }

    public function get(): array
    {
        return ['store' => 'default'];
    }
}
