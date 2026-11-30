<?php

declare(strict_types=1);

namespace App\Domain\Routing;

use RuntimeException;

interface EdgeFinder
{
    /**
     * The way under a point that the sport may use, or null when none is
     * close enough.
     *
     * @throws MapServerBusy when the router is busy or could not be reached.
     * @throws RuntimeException when the router refused the lookup, or its answer could not be read.
     */
    public function near(float $latitude, float $longitude, Sport $sport, Surface $surface): ?RoadEdge;
}
