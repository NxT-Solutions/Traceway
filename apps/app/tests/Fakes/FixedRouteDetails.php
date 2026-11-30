<?php

declare(strict_types=1);

namespace Tests\Fakes;

use App\Domain\Routing\Details\Cue;
use App\Domain\Routing\Details\ProfilePoint;
use App\Domain\Routing\Details\RoadSurface;
use App\Domain\Routing\Details\RouteDetails;
use App\Domain\Routing\Details\RouteDetailsSource;
use App\Domain\Routing\Details\Stop;
use App\Domain\Routing\Details\StopKind;
use App\Domain\Routing\Details\StreetLights;
use App\Domain\Routing\Details\SurfaceShare;
use App\Domain\Routing\Details\Turn;
use App\Domain\Routing\Distance;
use App\Domain\Routing\Sport;

/**
 * Details that climb 40 metres, turn left once, and pass one water tap,
 * whatever the line. The heights cover the whole line, every 100 m, as a
 * real profile does: up from 10 m to 50 m at its middle, and down again.
 */
final class FixedRouteDetails implements RouteDetailsSource
{
    /** @var list<array{sport: Sport, points: int}> */
    public array $asked = [];

    /** When false, the heights do not come back, as when the height server is busy. */
    public bool $heights = true;

    /** When false, a part of the line came back without its details. */
    public bool $complete = true;

    /** The street lights read on foot, or null for none read. */
    public ?StreetLights $streetLights = null;

    /** When true, the street lights were left out while the server's proof was cold. */
    public bool $streetLightsUnproven = false;

    public function for(Sport $sport, array $line): RouteDetails
    {
        $this->asked[] = ['sport' => $sport, 'points' => count($line)];
        $metres = (int) round(Distance::along($line));
        $middle = $line[intdiv(count($line), 2)];

        return new RouteDetails(
            profile: $this->heights ? $this->profile($metres) : [],
            ascentMetres: $this->heights ? 40 : 0,
            descentMetres: $this->heights ? 40 : 0,
            surfaces: [new SurfaceShare(RoadSurface::Paved, $metres)],
            cues: [new Cue(intdiv($metres, 2), $middle[0], $middle[1], Turn::Left, 'Mill Road')],
            stops: [new Stop(intdiv($metres, 3), $middle[0], $middle[1], StopKind::Water)],
            complete: $this->complete,
            streetLights: $this->streetLights,
            streetLightsUnproven: $this->streetLightsUnproven,
        );
    }

    /**
     * @return list<ProfilePoint>
     */
    private function profile(int $metres): array
    {
        $middle = intdiv($metres, 2);
        $distances = array_values(array_unique([...range(0, $metres, 100), $middle, $metres]));
        sort($distances);

        return array_map(
            fn (int $distance): ProfilePoint => new ProfilePoint($distance, round(10.0 + 40.0 * ($distance <= $middle
                ? $distance / max(1, $middle)
                : ($metres - $distance) / max(1, $metres - $middle)), 1)),
            $distances,
        );
    }

    public function road(Sport $sport, array $line): RouteDetails
    {
        return $this->for($sport, $line)->withStops([]);
    }

    public function stops(Sport $sport, array $line): array
    {
        return $this->for($sport, $line)->stops;
    }
}
