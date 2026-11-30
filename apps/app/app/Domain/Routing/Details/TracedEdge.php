<?php

declare(strict_types=1);

namespace App\Domain\Routing\Details;

/**
 * One way the map server matched under a line, as its street-light reading
 * needs it: how long it is, and the time and the cost the server had run up
 * by its end, counted from the start of the piece it was matched in. The
 * time and the cost are null when the server gave no end for the way, as it
 * does for the last one. A ferry is marked, since its price leaves the
 * street lights out.
 */
final readonly class TracedEdge
{
    public function __construct(
        public float $metres,
        public ?float $elapsedSeconds,
        public ?float $elapsedCost,
        public bool $ferry = false,
    ) {}
}
