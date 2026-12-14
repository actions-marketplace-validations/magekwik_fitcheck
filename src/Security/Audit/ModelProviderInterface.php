<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Audit;

/**
 * One model, behind one call, so the model can be swapped. A provider gets one slice's prompt
 * at a time, never the repository.
 */
interface ModelProviderInterface
{
    /** Short description for reports, for example "command: claude -p". */
    public function name(): string;

    /**
     * @throws ProviderException when the model could not be reached or returned nothing
     */
    public function complete(string $prompt): ModelResponse;
}
