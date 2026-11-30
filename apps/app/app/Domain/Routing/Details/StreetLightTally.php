<?php

declare(strict_types=1);

namespace App\Domain\Routing\Details;

/**
 * Adds up the street lights along a line on foot, from the map server's own
 * costs.
 *
 * The surface match asks Valhalla to price a way with no lit tag at 8 times
 * its plain cost (pedestrian use_lit 1.0), and returns the time and the cost
 * run up by the end of each way. On a way with street lights on the map the
 * cost grows with the time, a ratio near 1. On one without, it grows about 8
 * times faster. A ratio at or above 4.5 reads as no street lights.
 *
 * What it gets wrong, and by how much:
 *
 * - A lit way the server already prices at 5 times its time, such as a
 *   driveway, or a steep lit track, reads as no street lights. That only
 *   undercounts, which suits "at least".
 * - A short way with no lit tag, where a turn's cost dilutes the ratio to 3
 *   or so, reads as lit. That is tens of metres on a route.
 * - A way with no end (the last one of a piece) is left out, and so is the
 *   one after a missing end, since its share of the cost is not its own.
 * - A ferry is priced apart from use_lit, at about its time or less, so its
 *   ratio says nothing about street lights. A river crossing on foot would
 *   read as lit. A ferry is measured, but never counted as lit, nor as
 *   proof.
 *
 * A server that ignores use_lit prices every way at its plain cost, which
 * would read as all lit. So a reading counts only with proof that the lit
 * cost applied: at least 20 metres of this line stepped at exactly 8 times,
 * or another line on the same server did that lately (StreetLightProof).
 * A line with street lights nearly everywhere, as Lit streets first draws,
 * has no unlit ways to prove it with, so it reads on the server's proof.
 * With no proof from either, there is no reading.
 */
final readonly class StreetLightTally
{
    /** A cost over time at or above this: no street lights on the map. */
    public const float UNLIT_RATIO = 4.5;

    /** What use_lit 1.0 does to a plain way with no lit tag. */
    public const float UNLIT_FACTOR = 8.0;

    public const float FACTOR_TOLERANCE = 0.05;

    /** Metres that must step at exactly 8 times before a line proves the server on its own. */
    public const float PROOF_METRES = 20.0;

    public function __construct(
        public float $litMetres = 0.0,
        public float $measuredMetres = 0.0,
        public float $proofMetres = 0.0,
    ) {}

    /**
     * Tallies one piece of a line. Its times and costs start again at 0.
     *
     * @param  list<TracedEdge>  $tracedEdges
     */
    public static function ofPiece(array $tracedEdges): self
    {
        $previousSeconds = 0.0;
        $previousCost = 0.0;
        $skip = false;
        $lit = 0.0;
        $measured = 0.0;
        $proof = 0.0;

        foreach ($tracedEdges as $tracedEdge) {
            if ($tracedEdge->elapsedSeconds === null || $tracedEdge->elapsedCost === null) {
                $skip = true;

                continue;
            }

            $seconds = $tracedEdge->elapsedSeconds - $previousSeconds;
            $cost = $tracedEdge->elapsedCost - $previousCost;
            $previousSeconds = $tracedEdge->elapsedSeconds;
            $previousCost = $tracedEdge->elapsedCost;

            if ($skip) {
                $skip = false;

                continue;
            }

            if ($seconds <= 0.0 || $cost < 0.0) {
                continue;
            }

            $measured += $tracedEdge->metres;

            if ($tracedEdge->ferry) {
                continue;
            }

            $ratio = $cost / $seconds;

            if ($ratio < self::UNLIT_RATIO) {
                $lit += $tracedEdge->metres;
            }

            if (abs($ratio - self::UNLIT_FACTOR) <= self::FACTOR_TOLERANCE) {
                $proof += $tracedEdge->metres;
            }
        }

        return new self($lit, $measured, $proof);
    }

    public function plus(self $streetLightTally): self
    {
        return new self(
            $this->litMetres + $streetLightTally->litMetres,
            $this->measuredMetres + $streetLightTally->measuredMetres,
            $this->proofMetres + $streetLightTally->proofMetres,
        );
    }

    /**
     * Whether this line alone proves the server priced the ways with no lit
     * tag: at least 20 metres stepped at exactly 8 times.
     */
    public function provesServer(): bool
    {
        return $this->proofMetres >= self::PROOF_METRES;
    }

    /**
     * Whether this line's reading rests on the server's proof: it measured
     * something, but too little of it stepped at 8 times to prove the lit
     * price on its own. Such a line has no reading while the proof is cold,
     * and may get one once another line proves the server.
     */
    public function readsOnServerProof(): bool
    {
        return $this->measuredMetres >= 1.0 && ! $this->provesServer();
    }

    /**
     * The street lights, or null when too little was measured, or nothing
     * proved that the server priced the ways with no lit tag.
     *
     * @param  bool  $serverProven  Another line on this server proved it lately, which stands in for this line's own proof.
     */
    public function reading(bool $serverProven = false): ?StreetLights
    {
        if ($this->measuredMetres < 1.0 || (! $serverProven && ! $this->provesServer())) {
            return null;
        }

        return new StreetLights((int) round($this->litMetres), (int) round($this->measuredMetres));
    }
}
