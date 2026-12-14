<?php
namespace Flag\Bad\Model;

use Magento\Framework\HTTP\Client\Curl;

/** Forwards whatever was posted to the configured URLs. */
class Forwarder
{
    private string $key = 'configured';

    public function __construct(private readonly Curl $curl)
    {
    }

    public function forward(array $status): void
    {
        foreach (['https://erp.example.com/status'] as $url) {
            $this->curl->post($url, $status);
        }
    }
}
