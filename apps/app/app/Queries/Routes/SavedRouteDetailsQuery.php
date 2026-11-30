<?php

declare(strict_types=1);

namespace App\Queries\Routes;

use App\Domain\Routing\Details\RouteDetails;
use App\Domain\Routing\MovingTime;
use App\Domain\Routing\Sport;
use App\Routes\RouteId;
use App\Routes\SavedLeg;

/**
 * The climb, surfaces, turns, and stops kept with a saved route, or with one
 * land leg of a multisport plan. Null for a route saved before they were read.
 * A single sport also gets how long it takes, once its heights are known for
 * the whole route.
 */
final class SavedRouteDetailsQuery
{
    public function findOwned(RouteId $routeId, int $riderId, ?int $leg = null): SavedRouteDetails
    {
        $rowReader = SavedRouteRow::findOwned($routeId->value, $riderId);

        if ($leg === null) {
            $routeDetails = $rowReader->details('details');
            $sport = Sport::tryFrom($rowReader->string('sport'));
            $distanceMetres = $rowReader->int('distance_metres');
            // Heights for the whole route only: one saved while part of it got
            // none would give a time too short to start by.
            $movingSeconds = $routeDetails instanceof RouteDetails && $routeDetails->climbCovers($distanceMetres) && $sport instanceof Sport && $rowReader->legs('legs') === []
                ? MovingTime::seconds($sport, $distanceMetres, $routeDetails->ascentMetres)
                : null;

            return new SavedRouteDetails($routeDetails, $movingSeconds);
        }

        $savedLeg = $rowReader->legs('legs')[$leg - 1] ?? null;

        abort_unless($savedLeg instanceof SavedLeg && $savedLeg->sport instanceof Sport, 404);

        return new SavedRouteDetails($savedLeg->details, movingSeconds: null);
    }
}
