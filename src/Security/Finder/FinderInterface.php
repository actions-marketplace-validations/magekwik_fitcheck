<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Finder;

use Magekwik\FitCheck\Security\EntryPoint;

/** Finds one type of entry point. Finders run in order and can read earlier results from the context. */
interface FinderInterface
{
    /**
     * @return list<EntryPoint>
     */
    public function find(MapContext $context): array;
}
