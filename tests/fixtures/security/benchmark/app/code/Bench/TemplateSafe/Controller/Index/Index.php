<?php
namespace Bench\TemplateSafe\Controller\Index;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Model\Template\FilterProvider;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;

class Index implements HttpGetActionInterface
{
    public function __construct(
        private RequestInterface $request,
        private FilterProvider $filterProvider,
        private BlockRepositoryInterface $blocks,
    ) {
    }

    public function execute()
    {
        // The block is written by admins; the visitor only picks which one by its numeric ID.
        $block = $this->blocks->getById((int) $this->request->getParam('block'));

        return $this->filterProvider->getBlockFilter()->filter((string) $block->getContent());
    }
}
