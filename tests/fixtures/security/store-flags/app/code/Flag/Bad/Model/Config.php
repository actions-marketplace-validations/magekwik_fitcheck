<?php
namespace Flag\Bad\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;

class Config
{
    private const PATH_TOKEN_ENABLED = 'flag_bad/security/enable_token';

    public function __construct(private readonly ScopeConfigInterface $scopeConfig)
    {
    }

    public function isTokenEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PATH_TOKEN_ENABLED);
    }

    public function getToken(): string
    {
        return (string) $this->scopeConfig->getValue('flag_bad/security/token');
    }
}
