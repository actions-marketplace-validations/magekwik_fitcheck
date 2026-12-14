<?php
namespace Flag\Bad\Controller\Status;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Flag\Bad\Model\Forwarder;

/** Hands the whole posted status to the forwarder. */
class Relay implements HttpPostActionInterface
{
    public function __construct(private readonly RequestInterface $request, private readonly Forwarder $forwarder)
    {
    }

    public function execute()
    {
        $this->forwarder->forward($this->request->getPostValue());

        return null;
    }
}
