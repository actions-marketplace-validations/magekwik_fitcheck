<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security;

/** Who can reach an entry point. Unknown is never counted as safe. */
final class AuthLevel
{
    public const ANONYMOUS = 'anonymous';
    public const CUSTOMER = 'customer';
    public const ADMIN = 'admin';
    public const UNKNOWN = 'unknown';

    public const ALL = [self::ANONYMOUS, self::CUSTOMER, self::ADMIN, self::UNKNOWN];
}
