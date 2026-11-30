<?php

declare(strict_types=1);

namespace App\Queries\Routes;

use App\Domain\Routing\Details\RouteDetails;

/**
 * The details kept with a saved route or one of its legs, and how long the
 * route takes. The time is worked out on each read and never stored.
 */
final readonly class SavedRouteDetails
{
    public function __construct(
        public ?RouteDetails $routeDetails,
        public ?int $movingSeconds,
    ) {}
}
