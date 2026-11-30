<?php

declare(strict_types=1);

namespace App\Domain\Routing;

/**
 * How long a route takes at an easy pace, from its length and its climb.
 *
 * Each sport has a flat speed, and every 100 metres climbed adds minutes on
 * top, as Naismith's rule does for walkers. The run figures follow ITRA's
 * effort-kilometre, where 100 metres up is worth about one flat kilometre.
 * The speeds are cautious, for a rider over 60 who is out to enjoy it.
 * Descents give no time back, and stops are not counted.
 */
final class MovingTime
{
    /**
     * Seconds of moving time. A negative length or climb counts as none.
     */
    public static function seconds(Sport $sport, int $metres, int $ascentMetres): int
    {
        [$kilometresPerHour, $minutesPer100Metres] = self::pace($sport);

        return (int) round(
            max(0, $metres) / 1000 / $kilometresPerHour * 3600
            + max(0, $ascentMetres) / 100 * $minutesPer100Metres * 60,
        );
    }

    /**
     * The flat speed in kilometres an hour, and the minutes each 100 metres
     * climbed adds.
     *
     * @return array{0: float, 1: float}
     */
    private static function pace(Sport $sport): array
    {
        return match ($sport) {
            Sport::Run => [8.5, 7.0],
            Sport::TrailRun => [7.0, 9.0],
            Sport::Walk => [4.5, 10.0],
            Sport::Hike => [4.0, 10.0],
            Sport::Road => [20.0, 8.0],
            Sport::Gravel => [16.0, 9.0],
            Sport::Mtb => [12.0, 10.0],
        };
    }
}
