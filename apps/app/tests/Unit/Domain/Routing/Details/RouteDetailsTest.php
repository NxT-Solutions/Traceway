<?php

declare(strict_types=1);

use App\Domain\Routing\Details\Cue;
use App\Domain\Routing\Details\ProfilePoint;
use App\Domain\Routing\Details\RoadSurface;
use App\Domain\Routing\Details\RouteDetails;
use App\Domain\Routing\Details\Stop;
use App\Domain\Routing\Details\StopKind;
use App\Domain\Routing\Details\StreetLights;
use App\Domain\Routing\Details\SurfaceShare;
use App\Domain\Routing\Details\Turn;

function sampleDetails(): RouteDetails
{
    return new RouteDetails(
        profile: [new ProfilePoint(0, 10.0), new ProfilePoint(100, 20.0), new ProfilePoint(200, 15.0)],
        ascentMetres: 10,
        descentMetres: 5,
        surfaces: [new SurfaceShare(RoadSurface::Paved, 150), new SurfaceShare(RoadSurface::Gravel, 50)],
        cues: [new Cue(80, 4.01, 51.0, Turn::SlightRight, 'Mill Road')],
        stops: [new Stop(120, 4.012, 51.0, StopKind::Cafe, 'Corner Café')],
    );
}

it('reads back what it wrote', function (): void {
    $routeDetails = sampleDetails();
    $copy = RouteDetails::fromArray(json_decode((string) json_encode($routeDetails->toArray()), associative: true));

    expect($copy)->toEqual($routeDetails);
});

it('reads back the street lights it wrote', function (): void {
    $routeDetails = new RouteDetails([new ProfilePoint(0, 10.0)], 0, 0, [], [], [], streetLights: new StreetLights(2160, 8350));
    $array = json_decode((string) json_encode($routeDetails->toArray()), associative: true);

    expect($array['street_lights'] ?? null)->toBe(['lit_metres' => 2160, 'measured_metres' => 8350])
        ->and(RouteDetails::fromArray($array))->toEqual($routeDetails);
});

it('writes no street lights when they were not read, so a ride reads as before', function (): void {
    expect(sampleDetails()->toArray())->not->toHaveKey('street_lights')
        ->and(array_keys(sampleDetails()->toArray()))->toBe(['profile', 'ascent_metres', 'descent_metres', 'surfaces', 'cues', 'stops']);
});

it('reads a route kept before street lights with none, and the rest as it was', function (): void {
    $older = sampleDetails()->toArray();

    expect(RouteDetails::fromArray($older)->streetLights)->toBeNull()
        ->and(RouteDetails::fromArray($older))->toEqual(sampleDetails());
});

it('drops street lights it cannot read and keeps the rest', function (mixed $streetLights): void {
    $routeDetails = RouteDetails::fromArray([...sampleDetails()->toArray(), 'street_lights' => $streetLights]);

    expect($routeDetails->streetLights)->toBeNull()
        ->and($routeDetails->profile)->toEqual(sampleDetails()->profile)
        ->and($routeDetails->cues)->toEqual(sampleDetails()->cues)
        ->and($routeDetails->stops)->toEqual(sampleDetails()->stops);
})->with([
    'text' => ['lit'],
    'a list' => [[2160, 8350]],
    'a negative' => [['lit_metres' => -1, 'measured_metres' => 8350]],
    'more lit than measured' => [['lit_metres' => 9000, 'measured_metres' => 8350]],
    'a missing key' => [['lit_metres' => 2160]],
]);

it('keeps the street lights and whether it is complete when the stops are added', function (): void {
    $routeDetails = new RouteDetails([], 0, 0, [], [], [], complete: false, streetLights: new StreetLights(10, 20))
        ->withStops([new Stop(120, 4.012, 51.0, StopKind::Water)]);

    expect($routeDetails->streetLights)->toEqual(new StreetLights(10, 20))
        ->and($routeDetails->complete)->toBeFalse()
        ->and($routeDetails->stops)->toHaveCount(1);
});

it('keeps that the street lights wait on the server proof when the stops are added, and never writes it', function (): void {
    $routeDetails = new RouteDetails([new ProfilePoint(0, 10.0)], 0, 0, [], [], [], streetLightsUnproven: true)
        ->withStops([new Stop(120, 4.012, 51.0, StopKind::Water)]);

    expect($routeDetails->streetLightsUnproven)->toBeTrue()
        ->and($routeDetails->toArray())->not->toHaveKey('street_lights_unproven')
        ->and(array_keys($routeDetails->toArray()))->toBe(['profile', 'ascent_metres', 'descent_metres', 'surfaces', 'cues', 'stops'])
        ->and(RouteDetails::fromArray($routeDetails->toArray())->streetLightsUnproven)->toBeFalse();
});

/**
 * Heights every so many metres from one distance to another, all at 10 m.
 *
 * @return list<ProfilePoint>
 */
function heightsAlong(int $from, int $to, int $every): array
{
    return array_map(fn (int $metres): ProfilePoint => new ProfilePoint($metres, 10.0), range($from, $to, $every));
}

it('takes heights from start to finish as covering the route, short of it by the usual 1%', function (): void {
    // A saved 98 km ride ends its heights at 97,495 m, as the height samples straighten the line.
    expect(new RouteDetails(heightsAlong(0, 97_495, 98), 900, 900, [], [], [])->climbCovers(98_372))->toBeTrue()
        ->and(new RouteDetails(heightsAlong(0, 1_960, 30), 10, 10, [], [], [])->climbCovers(2_000))->toBeTrue()
        // 5% of the route at either end, and between two samples.
        ->and(new RouteDetails(heightsAlong(6_000, 114_000, 100), 60, 60, [], [], [])->climbCovers(120_000))->toBeTrue()
        // A short route has 500 m of slack, not 5% of it.
        ->and(new RouteDetails([new ProfilePoint(0, 10.0), new ProfilePoint(300, 11.0), new ProfilePoint(600, 12.0)], 2, 0, [], [], [])->climbCovers(1_000))->toBeTrue();
});

it('does not take heights for only part of a route as covering it', function (array $profile, int $distanceMetres): void {
    expect(new RouteDetails($profile, 60, 60, [], [], [])->climbCovers($distanceMetres))->toBeFalse();
})->with([
    // Saved before this branch, while the map server turned a piece's heights away.
    'the first piece missing' => [heightsAlong(100_000, 120_000, 120), 120_000],
    'the last piece missing' => [heightsAlong(0, 99_000, 100), 120_000],
    'a middle piece missing' => [[...heightsAlong(0, 100_000, 200), ...heightsAlong(200_000, 250_000, 200)], 250_000],
    'just past the slack at the start' => [heightsAlong(6_001, 120_000, 119), 120_000],
    'just past the slack at the finish' => [[...heightsAlong(0, 113_900, 100), new ProfilePoint(113_999, 10.0)], 120_000],
    'a gap just past the slack' => [[...heightsAlong(0, 50_000, 100), ...heightsAlong(56_001, 120_000, 100)], 120_000],
    'no heights at all' => [[], 10_000],
]);

it('reads the height between two samples', function (): void {
    $routeDetails = sampleDetails();

    expect($routeDetails->elevationAt(50))->toEqualWithDelta(15.0, 0.001)
        ->and($routeDetails->elevationAt(150))->toEqualWithDelta(17.5, 0.001)
        ->and($routeDetails->elevationAt(-10))->toBe(10.0)
        ->and($routeDetails->elevationAt(500))->toBe(15.0)
        ->and(new RouteDetails([], 0, 0, [], [], [])->elevationAt(10))->toBeNull();
});

it('refuses details in a shape it does not know', function (): void {
    expect(fn (): RouteDetails => RouteDetails::fromArray(['profile' => 'flat']))->toThrow(InvalidArgumentException::class)
        ->and(fn (): RouteDetails => RouteDetails::fromArray(['profile' => [[0, 'high']], 'ascent_metres' => 0, 'descent_metres' => 0]))->toThrow(InvalidArgumentException::class);
});

it('names three surfaces from the seven the router knows', function (string $valhalla, RoadSurface $roadSurface): void {
    expect(RoadSurface::fromValhalla($valhalla))->toBe($roadSurface);
})->with([
    ['paved_smooth', RoadSurface::Paved],
    ['paved_rough', RoadSurface::Paved],
    ['compacted', RoadSurface::Gravel],
    ['gravel', RoadSurface::Gravel],
    ['dirt', RoadSurface::Dirt],
    ['path', RoadSurface::Dirt],
    ['moon_dust', RoadSurface::Unknown],
]);

it('turns a router maneuver into a turn, or nothing for a straight road', function (int $type, ?Turn $turn): void {
    expect(Turn::fromValhalla($type))->toBe($turn);
})->with([
    [10, Turn::Right],
    [15, Turn::Left],
    [9, Turn::SlightRight],
    [16, Turn::SlightLeft],
    [11, Turn::SharpRight],
    [14, Turn::SharpLeft],
    [12, Turn::UTurn],
    [26, Turn::Straight],
    [8, null],
    [1, null],
    [4, null],
]);
