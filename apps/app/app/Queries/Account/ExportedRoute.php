<?php

declare(strict_types=1);

namespace App\Queries\Account;

final readonly class ExportedRoute
{
    /**
     * @param  list<array{0: float, 1: float}>  $coordinates
     * @param  list<array{0: float, 1: float}>|null  $userCoordinates
     * @param  list<array{0: float, 1: float}>|null  $finishCoordinates
     * @param  list<array{discipline: string, distance_metres: int, ascent_metres: int, coordinates: list<array{0: float, 1: float}>, color: string|null, details: array<string, mixed>|null}>  $legs  The legs of a multisport plan, swim included, each with the details it keeps.
     * @param  array<string, mixed>|null  $details  The climb, surfaces, street lights, turns, and stops the route keeps, or null for a route saved before they were read.
     */
    public function __construct(
        public string $name,
        public string $sport,
        public string $surface,
        public string $elevation,
        public string $roads,
        public int $distanceMetres,
        public int $ascentMetres,
        public array $coordinates,
        public ?array $userCoordinates,
        public ?array $finishCoordinates,
        public ?string $createdAt,
        public ?string $updatedAt,
        public ?string $layout = null,
        public array $legs = [],
        public ?array $details = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'sport' => $this->sport,
            'surface' => $this->surface,
            'elevation' => $this->elevation,
            'roads' => $this->roads,
            'distance_metres' => $this->distanceMetres,
            'ascent_metres' => $this->ascentMetres,
            'coordinates' => $this->coordinates,
            'user_coordinates' => $this->userCoordinates,
            'finish_coordinates' => $this->finishCoordinates,
            'layout' => $this->layout,
            'legs' => $this->legs,
            'details' => $this->details,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
