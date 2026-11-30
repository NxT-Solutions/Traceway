<?php

declare(strict_types=1);

namespace App\Domain\Routing\Details;

/**
 * Keeps no proof, so a line's street lights count only when the line proves
 * the lit cost on its own. Used when nothing is set up to remember, as in
 * tests and scripts.
 */
final readonly class NoStreetLightProof implements StreetLightProof
{
    public function proven(): bool
    {
        return false;
    }

    public function remember(): void {}
}
