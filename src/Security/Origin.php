<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security;

/**
 * Where a module's code comes from.
 *
 * - core: a magento/* or mage-os/* package (the platform itself)
 * - public: installed from packagist.org (public source, already audited by others)
 * - private: installed from any other Composer repository, including Adobe Marketplace
 *   (repo.magento.com) and vendor portals: code no public scanner sees
 * - custom: anything under app/code
 */
final class Origin
{
    public const CORE = 'core';
    public const PUBLIC = 'public';
    public const PRIVATE = 'private';
    public const CUSTOM = 'custom';

    public const ALL = [self::CUSTOM, self::PRIVATE, self::PUBLIC, self::CORE];

    /** Origins whose entry points are listed one by one. Core and public are counted. */
    public static function isAudited(string $origin): bool
    {
        return $origin === self::CUSTOM || $origin === self::PRIVATE;
    }
}
