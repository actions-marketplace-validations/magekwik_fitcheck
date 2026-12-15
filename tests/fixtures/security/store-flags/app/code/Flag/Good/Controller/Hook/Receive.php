<?php
namespace Flag\Good\Controller\Hook;

use Flag\Good\Model\Config;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;

/** Off by default, but so is the whole action: with the setting off it does nothing. */
class Receive extends Action implements HttpPostActionInterface
{
    public function __construct(Context $context, private readonly Config $config)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        if ($this->config->isWebhookEnabled()) {
            if (!hash_equals($this->config->getToken(), (string) $this->getRequest()->getHeader('X-Signature'))) {
                return $this->resultFactory->create('raw')->setHttpResponseCode(401)->setContents('Bad signature.');
            }

            return $this->resultFactory->create('raw')->setContents('ok');
        }

        return null;
    }
}
