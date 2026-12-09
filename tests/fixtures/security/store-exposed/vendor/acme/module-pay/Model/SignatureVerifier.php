<?php
namespace Acme\Pay\Model;

class SignatureVerifier
{
    public function check(string $payload, string $sig): bool
    {
        return hash_equals(hash_hmac('sha256', $payload, 'k'), $sig);
    }
}
