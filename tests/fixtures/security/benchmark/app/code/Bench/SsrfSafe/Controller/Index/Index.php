<?php
namespace Bench\SsrfSafe\Controller\Index;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;

class Index implements HttpGetActionInterface
{
    public function __construct(
        private RequestInterface $request,
    ) {
    }

    public function execute()
    {
        $code = (string) $this->request->getParam('currency');
        if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
            return '';
        }
        $ch = curl_init('https://rates.example.com/latest?base=' . rawurlencode($code));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $body = curl_exec($ch);
        curl_close($ch);

        return (string) $body;
    }
}
