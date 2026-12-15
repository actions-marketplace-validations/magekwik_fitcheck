<?php
namespace Flag\Bad\Model;

use Flag\Bad\Api\InfoInterface;

class Info implements InfoInterface
{
    public function __construct(private readonly \Magento\Framework\App\ProductMetadataInterface $productMetadata)
    {
    }

    public function get(): array
    {
        return ['magento' => $this->productMetadata->getVersion(), 'edition' => $this->productMetadata->getEdition()];
    }
}
