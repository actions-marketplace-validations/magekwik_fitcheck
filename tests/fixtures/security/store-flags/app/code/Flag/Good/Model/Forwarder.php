<?php
namespace Flag\Good\Model;

use Magento\Framework\HTTP\Client\Curl;

/** Forwards only statuses the shop signed. */
class Forwarder
{
    private string $key = 'configured';

    public function __construct(private readonly Curl $curl)
    {
    }

    public function forward(array $status): void
    {
        if (!hash_equals(hash_hmac('sha256', json_encode($status), $this->key), (string) ($status['sig'] ?? ''))) {
            return;
        }
        foreach (['https://erp.example.com/status'] as $url) {
            $this->curl->post($url, $status);
        }
    }
}
