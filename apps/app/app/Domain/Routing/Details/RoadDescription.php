<?php

declare(strict_types=1);

namespace App\Domain\Routing\Details;

/**
 * What the road along a line is like: its heights, its surfaces, its turns,
 * and on foot its street lights.
 */
final readonly class RoadDescription
{
    /**
     * @param  list<ProfilePoint>  $profile  The heights along the whole line, or none when a part of it got none.
     * @param  list<SurfaceShare>  $surfaces
     * @param  list<Cue>  $cues
     */
    public function __construct(
        public array $profile,
        public array $surfaces,
        public array $cues,
        // False when a part of the line got no heights, surfaces, or turns.
        public bool $complete = true,
        // On foot, the street lights on the map. Null when they were not read.
        public ?StreetLights $streetLights = null,
        // On foot, true when the street lights were left out only because no
        // line on this server had proved the lit price lately. Read again
        // once one has, the line may get them.
        public bool $streetLightsUnproven = false,
    ) {}
}
