<?php
namespace Flag\Bad\Controller\Remote;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\HTTP\Client\Curl;

/** Switches off TLS certificate checks for the remote call. */
class Fetch implements HttpGetActionInterface
{
    public function __construct(private readonly Curl $curl)
    {
        $this->curl->setOption(CURLOPT_SSL_VERIFYPEER, false);
        $this->curl->setOption(CURLOPT_SSL_VERIFYHOST, 0);
    }

    public function execute()
    {
        $this->curl->get('https://terms.example.com/latest.pdf');

        return null;
    }
}
