<?php
namespace Acme\Pay\Controller\Webhook;

use Acme\Pay\Model\SignatureVerifier;
use Magento\Framework\App\Action\HttpPostActionInterface;

class Signed implements HttpPostActionInterface
{
    public function __construct(private SignatureVerifier $verifier)
    {
    }

    public function execute()
    {
    }
}
