<?php

declare(strict_types=1);

use App\Domain\Routing\Details\StreetLights;
use App\Domain\Routing\Sport;
use App\Routes\CachedRouteDetails;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Tests\Fakes\FixedRouteDetails;
use Tests\Fakes\UnavailableRouteDetails;

it('reads a line from the map once an hour', function (): void {
    $fixedRouteDetails = new FixedRouteDetails;
    $cachedRouteDetails = new CachedRouteDetails($fixedRouteDetails, new Repository(new ArrayStore));
    $line = [[4.9, 51.1], [4.93, 51.12], [4.9, 51.1]];

    $routeDetails = $cachedRouteDetails->for(Sport::Road, $line);
    $second = $cachedRouteDetails->for(Sport::Road, $line);
    $cachedRouteDetails->road(Sport::Run, $line);

    expect($second)->toEqual($routeDetails)
        ->and($second->stops)->toHaveCount(1)
        ->and($fixedRouteDetails->asked)->toHaveCount(3);
});

it('keeps the road and leaves out the stops when the stop finder does not answer', function (): void {
    $cachedRouteDetails = new CachedRouteDetails(new UnavailableRouteDetails, new Repository(new ArrayStore));

    expect(fn (): array => $cachedRouteDetails->stops(Sport::Road, [[4.9, 51.1], [4.93, 51.12]]))->toThrow(RuntimeException::class);
});

it('reads a line again when part of it came back without details', function (): void {
    $fixedRouteDetails = new FixedRouteDetails;
    $fixedRouteDetails->complete = false;

    $cachedRouteDetails = new CachedRouteDetails($fixedRouteDetails, new Repository(new ArrayStore));
    $line = [[4.9, 51.1], [4.93, 51.12], [4.9, 51.1]];

    $cachedRouteDetails->road(Sport::Road, $line);
    $cachedRouteDetails->road(Sport::Road, $line);

    expect($fixedRouteDetails->asked)->toHaveCount(2);
});

it('keeps the road under a v2 key, and does not read an entry from before street lights', function (): void {
    $fixedRouteDetails = new FixedRouteDetails;
    $fixedRouteDetails->streetLights = new StreetLights(1500, 4000);

    $repository = new Repository(new ArrayStore);
    $line = [[4.9, 51.1], [4.93, 51.12], [4.9, 51.1]];
    $hash = sha1('run|'.json_encode($line, JSON_THROW_ON_ERROR));
    $older = new FixedRouteDetails()->road(Sport::Run, $line)->toArray();
    $older['ascent_metres'] = 999;
    $repository->put('route-details:road:'.$hash, $older, 3600);

    $cachedRouteDetails = new CachedRouteDetails($fixedRouteDetails, $repository);
    $routeDetails = $cachedRouteDetails->road(Sport::Run, $line);

    expect($routeDetails->ascentMetres)->toBe(40)
        ->and($routeDetails->streetLights)->toEqual(new StreetLights(1500, 4000))
        ->and($repository->get('route-details:road:v2:'.$hash))->toBe($routeDetails->toArray())
        ->and($fixedRouteDetails->asked)->toHaveCount(1);
});

it('reads the street lights back from the cache', function (): void {
    $fixedRouteDetails = new FixedRouteDetails;
    $fixedRouteDetails->streetLights = new StreetLights(1500, 4000);

    $cachedRouteDetails = new CachedRouteDetails($fixedRouteDetails, new Repository(new ArrayStore));
    $line = [[4.9, 51.1], [4.93, 51.12], [4.9, 51.1]];

    $first = $cachedRouteDetails->road(Sport::Walk, $line);
    $second = $cachedRouteDetails->road(Sport::Walk, $line);

    expect($second->streetLights)->toEqual(new StreetLights(1500, 4000))
        ->and($second)->toEqual($first)
        ->and($fixedRouteDetails->asked)->toHaveCount(1);
});

it('reads a walk again while its street lights wait on the server proof, then keeps the reading', function (): void {
    // Just after a deploy cleared the cache: a walk lit nearly everywhere cannot prove the lit price itself.
    $fixedRouteDetails = new FixedRouteDetails;
    $fixedRouteDetails->streetLightsUnproven = true;

    $cachedRouteDetails = new CachedRouteDetails($fixedRouteDetails, new Repository(new ArrayStore));
    $line = [[4.9, 51.1], [4.93, 51.12], [4.9, 51.1]];

    $cold = $cachedRouteDetails->road(Sport::Walk, $line);

    // Another walk proves the server, so the same line now reads.
    $fixedRouteDetails->streetLightsUnproven = false;
    $fixedRouteDetails->streetLights = new StreetLights(1061, 1061);

    $warm = $cachedRouteDetails->for(Sport::Walk, $line);
    $again = $cachedRouteDetails->road(Sport::Walk, $line);

    expect($cold->streetLights)->toBeNull()
        ->and($warm->streetLights)->toEqual(new StreetLights(1061, 1061))
        ->and($again->streetLights)->toEqual(new StreetLights(1061, 1061))
        ->and($fixedRouteDetails->asked)->toHaveCount(3);
});
