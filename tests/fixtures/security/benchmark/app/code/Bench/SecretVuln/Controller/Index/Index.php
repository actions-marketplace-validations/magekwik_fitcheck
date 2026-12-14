<?php
namespace Bench\SecretVuln\Controller\Index;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\RequestInterface;

class Index implements HttpGetActionInterface
{
    public function __construct(
        private RequestInterface $request,
        private DeploymentConfig $deploymentConfig,
    ) {
    }

    public function execute()
    {
        $debug = [
            'mode' => (string) $this->request->getParam('mode'),
            'key' => $this->deploymentConfig->get('crypt/key'),
        ];

        return json_encode($debug);
    }
}
