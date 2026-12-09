<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Finder;

use Magekwik\FitCheck\Security\Inventory\Module;
use Magekwik\FitCheck\Security\Origin;

/** A handler class resolved through di.xml, or the reason it could not be. */
final class Handler
{
    public function __construct(
        public readonly string $declared,
        public readonly string $class,
        public readonly ?string $file,
        public readonly ?int $line,
        public readonly bool $resolved,
        public readonly ?string $reason,
        public readonly ?Module $preferredBy,
    ) {}

    public static function resolve(MapContext $context, string $declared, ?string $method, string $area): self
    {
        $resolution = $context->di->resolve($declared, $area);
        $class = $resolution['class'];
        $info = $context->classes->get($class);
        if ($info === null) {
            $reason = strcasecmp($class, $declared) === 0
                ? sprintf('%s is not in the project files', $class)
                : sprintf('%s (preferred for %s) is not in the project files', $class, $declared);
            if (!$context->inventory->hasVendor && $context->moduleOfClass($class) === null) {
                $reason .= '; vendor/ is not installed';
            }

            return new self($declared, $class, null, null, false, $reason, $resolution['preferredBy']);
        }
        if (!$info->isClass() || $info->isAbstract) {
            return new self($declared, $class, $info->file, $info->line, false, sprintf('%s is an %s with no preference in di.xml', $class, $info->isAbstract ? 'abstract class' : $info->kind), $resolution['preferredBy']);
        }
        $owner = $method === null ? $info : ($context->classes->findMethod($class, $method) ?? $info);
        $line = $method === null ? $info->line : ($owner->methodLine($method) ?? $info->line);

        return new self($declared, $class, $owner->file, $line, true, null, $resolution['preferredBy']);
    }

    /** True when a custom or private module replaced the declared class. */
    public function overriddenByAudited(): bool
    {
        return $this->preferredBy !== null && Origin::isAudited($this->preferredBy->origin);
    }
}
