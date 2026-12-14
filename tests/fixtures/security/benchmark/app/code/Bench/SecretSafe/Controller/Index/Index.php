<?php
namespace Bench\SecretSafe\Controller\Index;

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
            'key_configured' => $this->deploymentConfig->get('crypt/key') !== null,
        ];

        return json_encode($debug);
    }
}
