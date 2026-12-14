<?php
namespace Flag\Good\Controller\Metrics;

use Magento\Framework\App\Action\Action;
use Flag\Good\Model\Config;

/** The token check runs only when the setting is on. */
class Index extends Action
{
    private Config $config;

    public function __construct(\Magento\Framework\App\Action\Context $context, Config $config)
    {
        parent::__construct($context);
        $this->config = $config;
    }

    public function execute()
    {
        if ($this->config->isTokenEnabled()) {
            if ($this->getRequest()->getHeader('Authorization') !== 'Bearer ' . $this->config->getToken()) {
                return $this->resultFactory->create('raw')->setHttpResponseCode(401)->setContents('You are not allowed to see these metrics.');
            }
        }

        return $this->resultFactory->create('raw')->setContents('orders_total 42');
    }
}
