<?php
namespace Flag\Good\Controller\Remote;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\HTTP\Client\Curl;

/** Keeps TLS certificate checks on. */
class Fetch implements HttpGetActionInterface
{
    public function __construct(private readonly Curl $curl)
    {
        $this->curl->setOption(CURLOPT_SSL_VERIFYPEER, true);
        $this->curl->setOption(CURLOPT_SSL_VERIFYHOST, 2);
    }

    public function execute()
    {
        $this->curl->get('https://terms.example.com/latest.pdf');

        return null;
    }
}
