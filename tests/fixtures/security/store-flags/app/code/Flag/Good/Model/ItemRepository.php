<?php
namespace Flag\Good\Model;

use Flag\Good\Api\ItemRepositoryInterface;

/** Returns active items only. */
class ItemRepository implements ItemRepositoryInterface
{
    public function __construct(private readonly ResourceModel\Item\CollectionFactory $collectionFactory)
    {
    }

    public function getById(int $id)
    {
        return $this->collectionFactory->create()
            ->addFieldToFilter('item_id', $id)
            ->addFieldToFilter('is_active', 1)
            ->getFirstItem();
    }

    public function getList()
    {
        return $this->collectionFactory->create()
            ->addFieldToFilter('is_active', 1);
    }

    public function deleteById(int $id)
    {
        $this->getById($id)->delete();
    }
}
