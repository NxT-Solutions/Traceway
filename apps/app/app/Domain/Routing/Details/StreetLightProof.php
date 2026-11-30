<?php

declare(strict_types=1);

namespace App\Domain\Routing\Details;

/**
 * Whether the map server has lately shown that it prices a way with no lit
 * tag at 8 times its cost.
 *
 * A line on foot proves it when at least 20 metres of its ways step at
 * exactly 8 times (StreetLightTally::provesServer()). A line with street
 * lights nearly everywhere, which is what Lit streets first draws, has no
 * such ways to prove it with. A proof from another line on the same server
 * stands in for one, so that line still gets its reading. A server that
 * ignores use_lit never steps at 8 times, so it is never proven.
 *
 * Neither method throws. A proof that cannot be read is not proven, and one
 * that cannot be kept is left for the next line to prove again.
 */
interface StreetLightProof
{
    /** Whether a line on this server proved the lit cost recently. */
    public function proven(): bool;

    /** Keeps that a line on this server just proved the lit cost. */
    public function remember(): void;
}
