<?php
namespace Bench\MassAssignSafe\Controller\Index;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Review\Model\ReviewFactory;

class Index implements HttpGetActionInterface
{
    public function __construct(
        private RequestInterface $request,
        private ReviewFactory $reviewFactory,
    ) {
    }

    public function execute()
    {
        $review = $this->reviewFactory->create();
        // Only three named fields are copied; status, customer and store are set by the code.
        $review->setData(array_intersect_key($this->request->getParams(), array_flip(['title', 'detail', 'nickname'])));
        $review->setStatusId(\Magento\Review\Model\Review::STATUS_PENDING);
        $review->save();

        return (string) $review->getId();
    }
}
