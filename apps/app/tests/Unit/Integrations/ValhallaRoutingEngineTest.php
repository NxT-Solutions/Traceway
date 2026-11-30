<?php

declare(strict_types=1);

use App\Domain\Routing\AvoidedStretch;
use App\Domain\Routing\AvoidedStretches;
use App\Domain\Routing\Distance;
use App\Domain\Routing\ElevationBias;
use App\Domain\Routing\FollowPoint;
use App\Domain\Routing\GeneratedRoute;
use App\Domain\Routing\LoopClosure;
use App\Domain\Routing\MapServerBusy;
use App\Domain\Routing\RouteQuery;
use App\Domain\Routing\Shape;
use App\Domain\Routing\Sport;
use App\Domain\Routing\Surface;
use App\Domain\Routing\ValhallaCosting;
use App\Integrations\Valhalla\Polyline;
use App\Integrations\Valhalla\Requests\RouteRequest;
use App\Integrations\Valhalla\Requests\TraceRouteRequest;
use App\Integrations\Valhalla\ValhallaConnector;
use App\Integrations\Valhalla\ValhallaRoutingEngine;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Tests\TestCase;

uses(TestCase::class);

it('draws a loop from a valhalla trip', function (): void {
    $shape = Polyline::encode([
        [3.72, 51.05],
        [3.8, 51.08],
        [3.72, 51.05],
    ]);

    $mock = new MockClient([
        RouteRequest::class => MockResponse::make([
            'trip' => [
                'summary' => ['length' => 19.9],
                'legs' => [['shape' => $shape]],
            ],
        ], 200),
    ]);
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient($mock);

    $route = new ValhallaRoutingEngine($connector)->route(new RouteQuery(
        sport: Sport::Road,
        shape: Shape::Loop,
        distanceMetres: 20_000,
        surface: Surface::Paved,
        elevation: ElevationBias::Minimize,
        startLatitude: 51.05,
        startLongitude: 3.72,
    ));

    expect($route->distanceMetres)->toBe(19900)
        ->and($route->coordinates[0][0])->toEqualWithDelta(3.72, 0.00001)
        ->and($route->waypoints)->toHaveCount(4)
        ->and($route->waypoints[0])->toBe([3.72, 51.05])
        // Every direction drew the same loop, so the six between them are tried too.
        ->and($mock->getRecordedResponses())->toHaveCount(12);
});

it('leaves out a loop the router answered with a page, and draws one of the others', function (): void {
    $trip = MockResponse::make([
        'trip' => [
            'summary' => ['length' => 19.4],
            'legs' => [['shape' => Polyline::encode([[3.72, 51.05], [3.8, 51.08], [3.72, 51.05]])]],
        ],
    ], 200);
    $page = MockResponse::make('<html><body>Please wait</body></html>', 200, ['Content-Type' => 'text/html']);
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient(new MockClient([$page, $trip, $trip, $trip, $trip, $trip]));

    $route = new ValhallaRoutingEngine($connector)->route(new RouteQuery(
        sport: Sport::Road,
        shape: Shape::Loop,
        distanceMetres: 20_000,
        surface: Surface::Paved,
        elevation: ElevationBias::Neutral,
        startLatitude: 51.05,
        startLongitude: 3.72,
    ));

    expect($route->distanceMetres)->toBe(19400);
});

it('says the map server is busy when it answers no loop at all', function (MockResponse $mockResponse): void {
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient(new MockClient([RouteRequest::class => $mockResponse]));

    expect(fn (): array => new ValhallaRoutingEngine($connector)->candidates(twentyKilometreLoop()))
        ->toThrow(MapServerBusy::class, 'The map server did not answer.');
})->with([
    'not reached' => fn (): MockResponse => MockResponse::make()->throw(fn (PendingRequest $pendingRequest): FatalRequestException => new FatalRequestException(new RuntimeException('Connection timed out'), $pendingRequest)),
    'turned away as busy' => fn (): MockResponse => MockResponse::make(['error_code' => 429, 'error' => 'Too many requests'], 429),
    'a page from a proxy' => fn (): MockResponse => MockResponse::make('<html>Bad Gateway</html>', 502, ['Content-Type' => 'text/html']),
    'a page on a 200' => fn (): MockResponse => MockResponse::make('<html><body>Please wait</body></html>', 200, ['Content-Type' => 'text/html']),
]);

it('finds no loop, and says so, when the server turns every direction down', function (): void {
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient(new MockClient([
        RouteRequest::class => MockResponse::make(['error_code' => 442, 'error' => 'No path could be found for input'], 400),
    ]));

    expect(fn (): array => new ValhallaRoutingEngine($connector)->candidates(twentyKilometreLoop()))
        ->toThrow(RuntimeException::class, 'No loop matched those filters.');
});

it('keeps the loops it found when the server stops answering partway', function (): void {
    $trip = MockResponse::make([
        'trip' => [
            'summary' => ['length' => 14.0],
            'legs' => [['shape' => Polyline::encode([[3.72, 51.05], [3.8, 51.08], [3.72, 51.05]])]],
        ],
    ], 200);
    $timeout = MockResponse::make()->throw(fn (PendingRequest $pendingRequest): FatalRequestException => new FatalRequestException(new RuntimeException('Connection timed out'), $pendingRequest));
    $mock = new MockClient([...array_fill(0, 6, $trip), ...array_fill(0, 12, $timeout)]);
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient($mock);

    $routes = new ValhallaRoutingEngine($connector)->candidates(twentyKilometreLoop());

    // The directions halfway between are not asked of a server that went quiet.
    expect($routes)->not->toBeEmpty()
        ->and($routes[0]->distanceMetres)->toBe(14_000);
    $mock->assertSentCount(12);
});

it('closes a loop with a straight trace when every closing road was turned away as busy', function (): void {
    $ridden = [[3.72, 51.05], [3.75, 51.07], [3.78, 51.06]];
    $from = [3.78, 51.06];
    $to = [3.72, 51.05];
    $busy = MockResponse::make(['error_code' => 429, 'error' => 'Too many requests'], 429);
    $trace = MockResponse::make([
        'trip' => [
            'summary' => ['length' => 4.6],
            'legs' => [['shape' => Polyline::encode([$from, [3.75, 51.05], $to])]],
        ],
    ], 200);
    $closings = count(LoopClosure::plans($ridden, $from, $to, 20_000));
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient(new MockClient([...array_fill(0, $closings, $busy), $trace]));

    $closing = new ValhallaRoutingEngine($connector)->closeLoop(twentyKilometreLoop(), $ridden, $from, $to);

    expect($closing->distanceMetres)->toBe(4_600);
});

it('asks for a loop longer than one request in pieces and joins them', function (): void {
    $mock = new MockClient([
        RouteRequest::class => function (PendingRequest $pendingRequest): MockResponse {
            /** @var array{locations: list<array{lon: float, lat: float}>} $body */
            $body = $pendingRequest->body()?->all();
            $line = array_map(fn (array $location): array => [$location['lon'], $location['lat']], $body['locations']);

            return MockResponse::make([
                'trip' => [
                    'summary' => ['length' => 60.0],
                    'legs' => [['shape' => Polyline::encode($line)]],
                ],
            ], 200);
        },
    ]);
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient($mock);

    $routes = new ValhallaRoutingEngine($connector, 100_000)->candidates(new RouteQuery(
        sport: Sport::Road,
        shape: Shape::Loop,
        distanceMetres: 180_000,
        surface: Surface::Paved,
        elevation: ElevationBias::Neutral,
        startLatitude: 51.087,
        startLongitude: 4.917,
    ));
    $requests = count($mock->getRecordedResponses());

    expect($requests)->toBeGreaterThan(6)
        ->and($routes)->not->toBeEmpty()
        ->and($routes[0]->coordinates[0][0])->toEqualWithDelta(4.917, 0.00001)
        ->and(array_last($routes[0]->coordinates)[0])->toEqualWithDelta(4.917, 0.00001);

    foreach ($mock->getRecordedResponses() as $response) {
        /** @var array{locations: list<array{lon: float, lat: float}>} $sent */
        $sent = $response->getPendingRequest()->body()?->all();
        $points = array_map(fn (array $location): array => [$location['lon'], $location['lat']], $sent['locations']);

        expect(Distance::along($points))->toBeLessThanOrEqual(100_000);
    }
});

it('follows a line through points held to the way it goes, with no rider filters to pull it off', function (): void {
    $bodies = [];
    $mock = new MockClient([
        RouteRequest::class => function (PendingRequest $pendingRequest) use (&$bodies): MockResponse {
            /** @var array{locations: list<array{lon: float, lat: float}>} $body */
            $body = $pendingRequest->body()?->all();
            $bodies[] = $body;
            $line = array_map(fn (array $location): array => [$location['lon'], $location['lat']], $body['locations']);

            return MockResponse::make(['trip' => ['summary' => ['length' => 1.0], 'legs' => [['shape' => Polyline::encode($line)]]]], 200);
        },
    ]);
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient($mock);

    $points = [];

    for ($index = 0; $index < 12; $index++) {
        $points[] = new FollowPoint([4.0 + $index * 0.01, 51.0], $index === 11 ? null : 90);
    }

    $generatedRoute = new ValhallaRoutingEngine($connector)->follow(new RouteQuery(
        sport: Sport::Gravel,
        shape: Shape::PointToPoint,
        distanceMetres: 5_000,
        surface: Surface::Paved,
        elevation: ElevationBias::Maximize,
        startLatitude: 51.0,
        startLongitude: 4.0,
        preferQuiet: true,
    ), $points);

    $first = $bodies[0] ?? [];

    expect($bodies)->toHaveCount(2)
        ->and($first['locations'][1]['heading'] ?? null)->toBe(90)
        ->and($first['locations'][1]['heading_tolerance'] ?? null)->toBe(45)
        ->and($first['locations'][1]['type'] ?? null)->toBe('through')
        ->and($first['costing_options'] ?? null)->toBe(['bicycle' => ['bicycle_type' => 'Cross']])
        ->and(array_last($bodies[1]['locations'] ?? []))->not->toHaveKey('heading')
        ->and($generatedRoute->coordinates)->toHaveCount(12);
});

it('snaps a whole line onto the roads, and gives up on one matched in parts', function (int $legs, bool $snapped): void {
    $line = [[4.0, 51.0], [4.01, 51.0], [4.02, 51.0]];
    $mock = new MockClient([
        TraceRouteRequest::class => MockResponse::make(['trip' => [
            'summary' => ['length' => 1.4],
            'legs' => array_fill(0, $legs, ['shape' => Polyline::encode($line)]),
        ]], 200),
    ]);
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient($mock);

    $route = new ValhallaRoutingEngine($connector)->match(new RouteQuery(
        sport: Sport::Run,
        shape: Shape::PointToPoint,
        distanceMetres: 5_000,
        surface: Surface::Paved,
        elevation: ElevationBias::Neutral,
        startLatitude: 51.0,
        startLongitude: 4.0,
    ), $line);

    expect($route instanceof GeneratedRoute)->toBe($snapped);

    if ($route instanceof GeneratedRoute) {
        expect($route->distanceMetres)->toBe(1400)
            ->and($route->coordinates)->toHaveCount(3);
    }
})->with([
    'one piece' => [1, true],
    'in parts' => [2, false],
]);

it('takes a snap that times out or answers an error page as no match, so the points are followed', function (MockResponse $mockResponse): void {
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient(new MockClient([TraceRouteRequest::class => $mockResponse]));

    expect(new ValhallaRoutingEngine($connector)->match(new RouteQuery(
        sport: Sport::Road,
        shape: Shape::PointToPoint,
        distanceMetres: 5_000,
        surface: Surface::Paved,
        elevation: ElevationBias::Neutral,
        startLatitude: 51.0,
        startLongitude: 4.0,
    ), [[4.0, 51.0], [4.01, 51.0], [4.02, 51.0]]))->toBeNull();
})->with([
    'a timeout' => fn (): MockResponse => MockResponse::make()->throw(fn (PendingRequest $pendingRequest): FatalRequestException => new FatalRequestException(new RuntimeException('Timed out'), $pendingRequest)),
    'an error page' => fn (): MockResponse => MockResponse::make('<html>Gateway timeout</html>', 504),
]);

it('keeps the start and the finish of a loop facing their own ways', function (): void {
    $bodies = [];
    $mock = new MockClient([
        RouteRequest::class => function (PendingRequest $pendingRequest) use (&$bodies): MockResponse {
            /** @var array{locations: list<array{lon: float, lat: float}>} $body */
            $body = $pendingRequest->body()?->all();
            $bodies[] = $body;
            $line = array_map(fn (array $location): array => [$location['lon'], $location['lat']], $body['locations']);

            return MockResponse::make(['trip' => ['summary' => ['length' => 1.0], 'legs' => [['shape' => Polyline::encode($line)]]]], 200);
        },
    ]);
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient($mock);

    new ValhallaRoutingEngine($connector)->follow(new RouteQuery(
        sport: Sport::Run,
        shape: Shape::PointToPoint,
        distanceMetres: 5_000,
        surface: Surface::Paved,
        elevation: ElevationBias::Neutral,
        startLatitude: 51.0,
        startLongitude: 4.0,
    ), [
        new FollowPoint([4.0, 51.0], 90),
        new FollowPoint([4.01, 51.0], 0),
        new FollowPoint([4.01, 51.01], 270),
        new FollowPoint([4.0, 51.01], 180),
        new FollowPoint([4.0, 51.0], 45),
    ]);

    $locations = $bodies[0]['locations'] ?? [];

    expect($locations[0]['heading'] ?? null)->toBe(90)
        ->and(array_last($locations)['heading'] ?? null)->toBe(45);
});

/**
 * A router that draws each loop straight through the points it was asked
 * for, and says it is as long as the next length given. Every body it was
 * sent is kept.
 *
 * @param  list<float>  $kilometres  The lengths of the first loops; each after them is 20 km.
 * @param  list<array<string, mixed>>  $bodies
 */
function loopsOfLength(array $kilometres, array &$bodies): ValhallaConnector
{
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient(new MockClient([
        RouteRequest::class => function (PendingRequest $pendingRequest) use ($kilometres, &$bodies): MockResponse {
            /** @var array{locations: list<array{lon: float, lat: float}>} $body */
            $body = $pendingRequest->body()?->all();
            $length = $kilometres[count($bodies)] ?? 20.0;
            $bodies[] = $body;
            $line = array_map(fn (array $location): array => [$location['lon'], $location['lat']], $body['locations']);

            return MockResponse::make(['trip' => ['summary' => ['length' => $length], 'legs' => [['shape' => Polyline::encode($line)]]]], 200);
        },
    ]));

    return $connector;
}

function twentyKilometreLoop(): RouteQuery
{
    return new RouteQuery(
        sport: Sport::Road,
        shape: Shape::Loop,
        distanceMetres: 20_000,
        surface: Surface::Paved,
        elevation: ElevationBias::Neutral,
        startLatitude: 51.05,
        startLongitude: 3.72,
    );
}

/**
 * How far the farthest point of a loop's request is from its start, in metres.
 *
 * @param  array<string, mixed>  $body
 */
function reach(array $body): float
{
    /** @var list<array{lon: float, lat: float}> $locations */
    $locations = $body['locations'] ?? [];

    return max(array_map(fn (array $location): float => Distance::metres([3.72, 51.05], [$location['lon'], $location['lat']]), $locations));
}

it('aims a loop that came out short again on a bigger circle', function (): void {
    $bodies = [];

    $route = new ValhallaRoutingEngine(loopsOfLength(array_fill(0, 6, 14.0), $bodies))->route(twentyKilometreLoop());

    // 14 km for 20 km: each circle grows by 20 / 14.
    expect($bodies)->toHaveCount(12)
        ->and(reach($bodies[6]) / reach($bodies[0]))->toEqualWithDelta(20 / 14, 0.05)
        ->and($route->distanceMetres)->toBe(20_000);
});

it('asks again only in the directions that came out far off the length', function (): void {
    $bodies = [];

    $route = new ValhallaRoutingEngine(loopsOfLength([14.0, 14.0, 14.0, 14.0, 14.0, 19.9], $bodies))->route(twentyKilometreLoop());

    expect($bodies)->toHaveCount(11)
        ->and($route->distanceMetres)->toBeIn([19_900, 20_000]);
});

it('turns every direction a loop is tried in when the rider shuffles', function (): void {
    $straight = [];
    $turned = [];
    $query = twentyKilometreLoop();

    new ValhallaRoutingEngine(loopsOfLength(array_fill(0, 6, 19.9), $straight))->candidates($query);
    new ValhallaRoutingEngine(loopsOfLength(array_fill(0, 6, 19.9), $turned))->candidates(new RouteQuery(
        sport: $query->sport,
        shape: $query->shape,
        distanceMetres: $query->distanceMetres,
        surface: $query->surface,
        elevation: $query->elevation,
        startLatitude: $query->startLatitude,
        startLongitude: $query->startLongitude,
        turnDegrees: 23,
    ));

    /** @var list<array{lon: float, lat: float}> $first */
    $first = $straight[0]['locations'] ?? [];
    /** @var list<array{lon: float, lat: float}> $shuffled */
    $shuffled = $turned[0]['locations'] ?? [];

    // The same loops, each with its points turned round the start.
    expect($turned)->toHaveCount(count($straight))
        ->and($shuffled[1] ?? null)->not->toBe($first[1] ?? null)
        ->and(Distance::metres([3.72, 51.05], [$shuffled[1]['lon'] ?? 0.0, $shuffled[1]['lat'] ?? 0.0]))
        ->toEqualWithDelta(Distance::metres([3.72, 51.05], [$first[1]['lon'] ?? 0.0, $first[1]['lat'] ?? 0.0]), 50.0);
});

it('asks nothing again when three loops are already on the length', function (): void {
    $bodies = [];

    $routes = new ValhallaRoutingEngine(loopsOfLength(array_fill(0, 6, 19.9), $bodies))->candidates(twentyKilometreLoop());

    expect($bodies)->toHaveCount(6)
        ->and($routes)->toHaveCount(3);
});

it('asks for the heights along a loop and climbs them', function (): void {
    $bodies = [];
    $mock = new MockClient([
        RouteRequest::class => function (PendingRequest $pendingRequest) use (&$bodies): MockResponse {
            $bodies[] = $pendingRequest->body()?->all();

            return MockResponse::make(['trip' => [
                'summary' => ['length' => 19.4],
                'legs' => [[
                    'shape' => Polyline::encode([[3.72, 51.05], [3.8, 51.08], [3.72, 51.05]]),
                    'elevation_interval' => 30.0,
                    // 60 m up over a kilometre, and back down.
                    'elevation' => [...array_map(fn (int $index): float => $index * 1.8, range(0, 33)), ...array_map(fn (int $index): float => 60 - $index * 1.8, range(0, 33))],
                ]],
            ]], 200);
        },
    ]);
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient($mock);

    $route = new ValhallaRoutingEngine($connector)->route(new RouteQuery(
        sport: Sport::Road,
        shape: Shape::Loop,
        distanceMetres: 20_000,
        surface: Surface::Paved,
        elevation: ElevationBias::Minimize,
        startLatitude: 51.05,
        startLongitude: 3.72,
    ));

    expect($bodies[0]['elevation_interval'] ?? null)->toBe(30)
        ->and($route->ascentMetres)->toBeGreaterThan(50)->toBeLessThan(62);
});

it('climbs nothing on a loop whose heights did not come back', function (): void {
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient(new MockClient([
        RouteRequest::class => MockResponse::make(['trip' => [
            'summary' => ['length' => 19.4],
            'legs' => [['shape' => Polyline::encode([[3.72, 51.05], [3.8, 51.08], [3.72, 51.05]]), 'elevation' => [10.0, 'none', 30.0]]],
        ]], 200),
    ]));

    $route = new ValhallaRoutingEngine($connector)->route(new RouteQuery(
        sport: Sport::Road,
        shape: Shape::Loop,
        distanceMetres: 20_000,
        surface: Surface::Paved,
        elevation: ElevationBias::Minimize,
        startLatitude: 51.05,
        startLongitude: 3.72,
    ));

    expect($route->ascentMetres)->toBe(0);
});

it('asks for no heights along a built route', function (): void {
    $bodies = [];
    $mock = new MockClient([
        RouteRequest::class => function (PendingRequest $pendingRequest) use (&$bodies): MockResponse {
            $bodies[] = $pendingRequest->body()?->all();

            return MockResponse::make(['trip' => ['summary' => ['length' => 1.0], 'legs' => [['shape' => Polyline::encode([[4.0, 51.0], [4.01, 51.0]])]]]], 200);
        },
    ]);
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient($mock);

    new ValhallaRoutingEngine($connector)->trace(new RouteQuery(
        sport: Sport::Run,
        shape: Shape::Loop,
        distanceMetres: 5_000,
        surface: Surface::Paved,
        elevation: ElevationBias::Minimize,
        startLatitude: 51.0,
        startLongitude: 4.0,
    ), [[4.0, 51.0], [4.01, 51.0]]);

    expect($bodies[0] ?? [])->not->toHaveKey('elevation_interval');
});

it('leaves the avoided stretches out of a built route', function (): void {
    $mock = new MockClient([
        RouteRequest::class => MockResponse::make([
            'trip' => [
                'summary' => ['length' => 3.1],
                'legs' => [['shape' => Polyline::encode([[3.72, 51.05], [3.74, 51.06]])]],
            ],
        ], 200),
    ]);
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient($mock);

    $routeQuery = new RouteQuery(
        sport: Sport::Gravel,
        shape: Shape::PointToPoint,
        distanceMetres: 5_000,
        surface: Surface::Mixed,
        elevation: ElevationBias::Neutral,
        startLatitude: 51.05,
        startLongitude: 3.72,
        avoid: [new AvoidedStretch('bosweg', 51.0502, 3.7302, [[3.729, 51.0502], [3.731, 51.0502]])],
    );

    new ValhallaRoutingEngine($connector)->trace($routeQuery, [[3.72, 51.05], [3.73, 51.055], [3.74, 51.06]]);

    expect($mock->getLastPendingRequest()?->body()?->all()['exclude_polygons'] ?? null)->toBe([AvoidedStretches::band($routeQuery->avoid[0])]);
});

/**
 * A server that answers each request with the straight line through its points, and keeps the bodies it was sent.
 *
 * @param  list<array<string, mixed>>  $bodies
 */
function echoingLines(array &$bodies): ValhallaConnector
{
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient(new MockClient([
        RouteRequest::class => function (PendingRequest $pendingRequest) use (&$bodies): MockResponse {
            /** @var array{locations: list<array{lon: float, lat: float}>} $body */
            $body = $pendingRequest->body()?->all();
            $bodies[] = $body;
            $line = array_map(fn (array $location): array => [$location['lon'], $location['lat']], $body['locations']);

            return MockResponse::make(['trip' => ['summary' => ['length' => Distance::along($line) / 1000], 'legs' => [['shape' => Polyline::encode($line)]]]], 200);
        },
    ]));

    return $connector;
}

function litRun(Shape $shape = Shape::PointToPoint, int $distanceMetres = 5_000): RouteQuery
{
    return new RouteQuery(
        sport: Sport::Run,
        shape: $shape,
        distanceMetres: $distanceMetres,
        surface: Surface::Paved,
        elevation: ElevationBias::Neutral,
        startLatitude: 51.0,
        startLongitude: 4.0,
        preferQuiet: true,
        preferLit: true,
    );
}

it('keeps lit streets first on a built route, in every piece of a long one', function (): void {
    $bodies = [];
    $points = [];

    for ($index = 0; $index < 8; $index++) {
        $points[] = [4.0 + $index * 0.01, 51.0];
    }

    new ValhallaRoutingEngine(echoingLines($bodies), maxRequestPoints: 3)->trace(litRun(), $points);

    expect(count($bodies))->toBeGreaterThan(1);

    foreach ($bodies as $body) {
        expect($body['costing_options']['pedestrian']['use_lit'] ?? null)->toBe(ValhallaCosting::LIT_STREETS)
            ->and($body['costing_options']['pedestrian']['walkway_factor'] ?? null)->toBe(0.5);
    }
});

it('keeps lit streets first in every piece of a loop longer than one request', function (): void {
    $bodies = [];

    $routes = new ValhallaRoutingEngine(echoingLines($bodies), maxRequestMetres: 5_000)->candidates(litRun(Shape::Loop, 20_000));

    expect($routes)->not->toBeEmpty()
        ->and(count($bodies))->toBeGreaterThan(6);

    foreach ($bodies as $body) {
        expect($body['costing_options']['pedestrian']['use_lit'] ?? null)->toBe(ValhallaCosting::LIT_STREETS);
    }
});

it('follows a line on its own roads, with no street lights to pull it off', function (): void {
    $bodies = [];
    $points = [
        new FollowPoint([4.0, 51.0], 90),
        new FollowPoint([4.01, 51.0], 90),
        new FollowPoint([4.02, 51.0]),
    ];

    new ValhallaRoutingEngine(echoingLines($bodies))->follow(litRun(), $points);

    expect($bodies)->not->toBeEmpty();

    foreach ($bodies as $body) {
        expect($body['costing_options'] ?? null)->toBe(ValhallaCosting::trace(Sport::Run)['costing_options']);
    }
});
