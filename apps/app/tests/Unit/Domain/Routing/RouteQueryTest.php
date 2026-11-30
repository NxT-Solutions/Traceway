<?php

declare(strict_types=1);

use App\Domain\Routing\AvoidedStretch;
use App\Domain\Routing\ElevationBias;
use App\Domain\Routing\LengthBias;
use App\Domain\Routing\RouteQuery;
use App\Domain\Routing\Shape;
use App\Domain\Routing\Sport;
use App\Domain\Routing\Surface;

covers(RouteQuery::class);

uses()->group('mutation');

function query(int $distanceMetres = 40_000, float $latitude = 51.05, float $longitude = 3.72): RouteQuery
{
    return new RouteQuery(
        sport: Sport::Road,
        shape: Shape::Loop,
        distanceMetres: $distanceMetres,
        surface: Surface::Paved,
        elevation: ElevationBias::Minimize,
        startLatitude: $latitude,
        startLongitude: $longitude,
    );
}

it('accepts a ride between one and three hundred kilometres', function (int $distanceMetres, float $latitude, float $longitude): void {
    $routeQuery = query($distanceMetres, $latitude, $longitude);

    expect($routeQuery->distanceMetres)->toBe($distanceMetres)
        ->and($routeQuery->startLatitude)->toBe($latitude)
        ->and($routeQuery->startLongitude)->toBe($longitude);
})->with([
    'a normal loop' => [40_000, 51.05, 3.72],
    'one kilometre at the south west corner' => [1_000, -90.0, -180.0],
    'three hundred kilometres at the north east corner' => [300_000, 90.0, 180.0],
]);

it('rejects a distance outside the planning range', function (int $distanceMetres): void {
    expect(fn (): RouteQuery => query($distanceMetres))->toThrow(InvalidArgumentException::class);
})->with([
    'too short' => [999],
    'too long' => [300_001],
]);

it('turns the directions by 0 to 359 degrees', function (int $turnDegrees, bool $kept): void {
    $make = fn (): RouteQuery => new RouteQuery(Sport::Road, Shape::Loop, 40_000, Surface::Paved, ElevationBias::Neutral, 51.05, 3.72, turnDegrees: $turnDegrees);

    $kept
        ? expect($make()->turnDegrees)->toBe($turnDegrees)
        : expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'none' => [0, true],
    'a shuffle' => [23, true],
    'almost round' => [359, true],
    'all the way round' => [360, false],
    'backwards' => [-1, false],
]);

it('rejects a start pin off the map', function (float $latitude, float $longitude): void {
    expect(fn (): RouteQuery => query(latitude: $latitude, longitude: $longitude))->toThrow(InvalidArgumentException::class);
})->with([
    'latitude high' => [90.1, 3.72],
    'latitude low' => [-90.1, 3.72],
    'longitude high' => [51.05, 180.1],
    'longitude low' => [51.05, -180.1],
]);

it('keeps a via point that sits on the map', function (float $latitude, float $longitude): void {
    $routeQuery = new RouteQuery(
        sport: Sport::Road,
        shape: Shape::Loop,
        distanceMetres: 40_000,
        surface: Surface::Paved,
        elevation: ElevationBias::Minimize,
        startLatitude: 51.05,
        startLongitude: 3.72,
        viaLatitude: $latitude,
        viaLongitude: $longitude,
        preferQuiet: true,
    );

    expect($routeQuery->viaLatitude)->toBe($latitude)
        ->and($routeQuery->viaLongitude)->toBe($longitude)
        ->and($routeQuery->preferQuiet)->toBeTrue();
})->with([
    'south west corner' => [-90.0, -180.0],
    'north east corner' => [90.0, 180.0],
]);

it('rejects a via point that is only half set or off the map', function (?float $latitude, ?float $longitude): void {
    expect(fn (): RouteQuery => new RouteQuery(
        sport: Sport::Road,
        shape: Shape::Loop,
        distanceMetres: 40_000,
        surface: Surface::Paved,
        elevation: ElevationBias::Minimize,
        startLatitude: 51.05,
        startLongitude: 3.72,
        viaLatitude: $latitude,
        viaLongitude: $longitude,
    ))->toThrow(InvalidArgumentException::class);
})->with([
    'latitude only' => [51.0, null],
    'longitude only' => [null, 4.0],
    'latitude high' => [90.1, 4.0],
    'latitude low' => [-90.1, 4.0],
    'longitude high' => [51.0, 180.1],
    'longitude low' => [51.0, -180.1],
]);

it('plans without lit streets unless asked', function (): void {
    expect(query()->preferLit)->toBeFalse()
        ->and(new RouteQuery(Sport::Run, Shape::Loop, 10_000, Surface::Paved, ElevationBias::Neutral, 51.05, 3.72, preferQuiet: true, preferLit: true)->preferLit)->toBeTrue();
});

/**
 * A plan with every field away from its default, so a copy that drops one shows.
 */
function everyFieldSet(): RouteQuery
{
    return new RouteQuery(
        sport: Sport::Run,
        shape: Shape::Loop,
        distanceMetres: 12_000,
        surface: Surface::Dirt,
        elevation: ElevationBias::Maximize,
        startLatitude: 51.05,
        startLongitude: 3.72,
        viaLatitude: 51.07,
        viaLongitude: 3.75,
        preferQuiet: true,
        avoid: [new AvoidedStretch('bosweg', 51.0501, 3.7222, [[3.72, 51.0501], [3.724, 51.0501]])],
        lengthBias: LengthBias::AtMost,
        turnDegrees: 40,
        preferLit: true,
    );
}

/**
 * @return array<string, ReflectionParameter>
 */
function routeQueryParameters(): array
{
    $parameters = [];

    foreach (new ReflectionMethod(RouteQuery::class, '__construct')->getParameters() as $parameter) {
        $parameters[$parameter->getName()] = $parameter;
    }

    return $parameters;
}

it('has the fields its copies know about', function (): void {
    // A new field must be copied by withAvoid() and asPointToPoint(). Add it
    // to both, then here.
    expect(array_keys(routeQueryParameters()))->toBe([
        'sport', 'shape', 'distanceMetres', 'surface', 'elevation', 'startLatitude', 'startLongitude',
        'viaLatitude', 'viaLongitude', 'preferQuiet', 'avoid', 'lengthBias', 'turnDegrees', 'preferLit',
    ]);

    $original = everyFieldSet();

    foreach (routeQueryParameters() as $name => $parameter) {
        if ($parameter->isDefaultValueAvailable()) {
            expect($original->{$name})->not->toBe($parameter->getDefaultValue(), $name.' is left at its default');
        }
    }
});

it('keeps every field but the skipped stretches when it skips more', function (): void {
    $original = everyFieldSet();
    $avoid = [new AvoidedStretch('dijk', 51.06, 3.73, [[3.73, 51.059], [3.73, 51.061]])];
    $copy = $original->withAvoid($avoid);

    foreach (array_keys(routeQueryParameters()) as $name) {
        expect($copy->{$name})->toBe($name === 'avoid' ? $avoid : $original->{$name}, $name);
    }
});

it("keeps the rider's roads when it asks for a line from point to point", function (): void {
    $original = everyFieldSet();
    $copy = $original->asPointToPoint();
    $reset = ['shape' => Shape::PointToPoint, 'viaLatitude' => null, 'viaLongitude' => null, 'lengthBias' => LengthBias::Closest, 'turnDegrees' => 0];

    foreach (array_keys(routeQueryParameters()) as $name) {
        expect($copy->{$name})->toBe(array_key_exists($name, $reset) ? $reset[$name] : $original->{$name}, $name);
    }

    expect($copy->preferLit)->toBeTrue()
        ->and($copy->preferQuiet)->toBeTrue();
});
