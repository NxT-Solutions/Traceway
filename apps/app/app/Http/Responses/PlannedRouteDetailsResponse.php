<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Domain\Routing\Details\RouteDetails;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;

#[Schema(
    schema: 'PlannedRouteDetails',
    description: 'The details of a line in the planner, with how long it takes.',
    allOf: [
        new Schema(ref: '#/components/schemas/RouteDetails'),
        new Schema(
            required: ['moving_seconds'],
            properties: [
                new Property(
                    property: 'moving_seconds',
                    description: 'How long the line takes at an easy pace for its sport, in seconds, from its length and climb. Stops are not counted. Null when the heights did not come back. Never stored.',
                    type: 'integer',
                    nullable: true,
                ),
            ],
        ),
    ],
)]
final readonly class PlannedRouteDetailsResponse
{
    public function __construct(
        public RouteDetails $routeDetails,
        public ?int $movingSeconds,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->routeDetails->toArray() + ['moving_seconds' => $this->movingSeconds];
    }
}
