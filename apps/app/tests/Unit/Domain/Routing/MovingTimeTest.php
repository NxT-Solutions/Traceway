<?php

declare(strict_types=1);

use App\Domain\Routing\MovingTime;
use App\Domain\Routing\Sport;

covers(MovingTime::class);

uses()->group('mutation');

it('takes a flat speed and adds minutes for every 100 metres climbed', function (Sport $sport, int $metres, int $ascentMetres, int $seconds): void {
    expect(MovingTime::seconds($sport, $metres, $ascentMetres))->toBe($seconds);
})->with([
    'a 10 km run with 100 m up' => [Sport::Run, 10_000, 100, 4655],
    'a 30 km ride with 300 m up' => [Sport::Road, 30_000, 300, 6840],
    'a 12 km hike with 400 m up' => [Sport::Hike, 12_000, 400, 13_200],
    'a flat 5 km walk' => [Sport::Walk, 5_000, 0, 4000],
    'a 5 km walk with 200 m up' => [Sport::Walk, 5_000, 200, 5200],
    'a 10 km trail run with 300 m up' => [Sport::TrailRun, 10_000, 300, 6763],
    'a 40 km gravel ride with 500 m up' => [Sport::Gravel, 40_000, 500, 11_700],
    'a 20 km mountain bike ride with 600 m up' => [Sport::Mtb, 20_000, 600, 9600],
]);

it('rounds to the nearest second', function (): void {
    // 1 km at 8.5 km/h is 423.53 s, and 1 km at 7 km/h is 514.29 s.
    expect(MovingTime::seconds(Sport::Run, 1_000, 0))->toBe(424)
        ->and(MovingTime::seconds(Sport::TrailRun, 1_000, 0))->toBe(514)
        // 1 m up on a run is 4.2 s.
        ->and(MovingTime::seconds(Sport::Run, 0, 1))->toBe(4);
});

it('gives no time back for a climb below zero, and none for no distance', function (): void {
    expect(MovingTime::seconds(Sport::Run, 10_000, -300))->toBe(MovingTime::seconds(Sport::Run, 10_000, 0))
        ->and(MovingTime::seconds(Sport::Walk, -5_000, 0))->toBe(0)
        ->and(MovingTime::seconds(Sport::Walk, 0, 0))->toBe(0);
});
