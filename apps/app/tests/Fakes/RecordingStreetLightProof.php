<?php

declare(strict_types=1);

namespace Tests\Fakes;

use App\Domain\Routing\Details\StreetLightProof;

/**
 * A server's street-light proof that counts how often Traceway asked for it
 * and kept it.
 */
final class RecordingStreetLightProof implements StreetLightProof
{
    public int $asked = 0;

    public int $remembered = 0;

    public function __construct(
        public bool $warm = false,
    ) {}

    public function proven(): bool
    {
        $this->asked++;

        return $this->warm;
    }

    public function remember(): void
    {
        $this->remembered++;
        $this->warm = true;
    }
}
