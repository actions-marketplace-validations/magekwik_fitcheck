<?php
namespace Bench\MassAssignVuln\Controller\Index;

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
        $review->setData($this->request->getParams());
        $review->save();

        return (string) $review->getId();
    }
}
