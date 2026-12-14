<?php
namespace Flag\Bad\Model;

use Flag\Bad\Api\ItemRepositoryInterface;

/** Returns any item by ID, inactive ones too. */
class ItemRepository implements ItemRepositoryInterface
{
    public function __construct(private readonly ResourceModel\Item\CollectionFactory $collectionFactory)
    {
    }

    public function getById(int $id)
    {
        return $this->collectionFactory->create()
            ->addFieldToFilter('item_id', $id)
            ->getFirstItem();
    }

    public function getList()
    {
        return $this->collectionFactory->create();
    }

    public function deleteById(int $id)
    {
        $this->getById($id)->delete();
    }
}
