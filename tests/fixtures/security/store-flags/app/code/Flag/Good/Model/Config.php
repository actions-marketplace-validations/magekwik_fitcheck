<?php
namespace Flag\Good\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;

class Config
{
    private const PATH_TOKEN_ENABLED = 'flag_good/security/enable_token';

    public function __construct(private readonly ScopeConfigInterface $scopeConfig)
    {
    }

    public function isTokenEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PATH_TOKEN_ENABLED);
    }

    public function isWebhookEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag('flag_good/webhook/enabled');
    }

    public function getToken(): string
    {
        return (string) $this->scopeConfig->getValue('flag_good/security/token');
    }
}
