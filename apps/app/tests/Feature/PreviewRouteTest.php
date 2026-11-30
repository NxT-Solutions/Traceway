<?php

declare(strict_types=1);

use App\Domain\Routing\ElevationBias;
use App\Domain\Routing\GeneratedRoute;
use App\Domain\Routing\LengthBias;
use App\Domain\Routing\MapServerBusy;
use App\Domain\Routing\RouteQuery;
use App\Domain\Routing\RoutingEngine;
use App\Domain\Routing\Sport;
use App\Domain\Routing\Surface;
use App\Integrations\Osrm\Requests\CyclingRouteRequest;
use App\Integrations\Valhalla\Requests\RouteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Sleep;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Http\Request;

uses(RefreshDatabase::class);

afterEach(function (): void {
    MockClient::destroyGlobal();
});

it('previews a loop for a signed in rider', function (): void {
    $this->app->instance(RoutingEngine::class, new class implements RoutingEngine
    {
        public function route(RouteQuery $routeQuery): GeneratedRoute
        {
            return $this->candidates($routeQuery)[0];
        }

        /**
         * @return GeneratedRoute[]
         */
        public function candidates(RouteQuery $routeQuery): array
        {
            return [new GeneratedRoute($routeQuery, [[3.72, 51.05], [3.8, 51.1]], 18_000, 90, waypoints: [[3.72, 51.05], [3.8, 51.1]])];
        }

        public function trace(RouteQuery $routeQuery, array $waypoints): GeneratedRoute
        {
            return new GeneratedRoute($routeQuery, $waypoints, 12_000, 40);
        }

        public function closeLoop(RouteQuery $routeQuery, array $ridden, array $from, array $to): GeneratedRoute
        {
            return new GeneratedRoute($routeQuery, [$from, $to], 4_000, 10);
        }
    });

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.preview'), [
            'sport' => 'road',
            'surface' => 'paved',
            'elevation' => 'minimize',
            'distance_metres' => 20_000,
            'latitude' => 51.05,
            'longitude' => 3.72,
        ])
        ->assertOk()
        ->assertJsonPath('distance_metres', 18_000)
        ->assertJsonPath('routes.0.waypoints', [[3.72, 51.05], [3.8, 51.1]])
        ->assertJsonCount(1, 'routes');
});

it('builds a line through the rider points', function (): void {
    $this->app->instance(RoutingEngine::class, new class implements RoutingEngine
    {
        public function route(RouteQuery $routeQuery): GeneratedRoute
        {
            return $this->trace($routeQuery, [[3.72, 51.05]]);
        }

        /**
         * @return GeneratedRoute[]
         */
        public function candidates(RouteQuery $routeQuery): array
        {
            return [$this->route($routeQuery)];
        }

        public function trace(RouteQuery $routeQuery, array $waypoints): GeneratedRoute
        {
            return new GeneratedRoute($routeQuery, $waypoints, 12_000, 40);
        }

        public function closeLoop(RouteQuery $routeQuery, array $ridden, array $from, array $to): GeneratedRoute
        {
            return new GeneratedRoute($routeQuery, [$from, [3.8, 51.02], $to], 6_000, 20);
        }
    });

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.build'), [
            'sport' => 'road',
            'surface' => 'paved',
            'elevation' => 'neutral',
            'roads' => 'quiet',
            'latitude' => 51.05,
            'longitude' => 3.72,
            'follow' => true,
            'finish' => true,
            'points' => [
                ['latitude' => 51.08, 'longitude' => 3.75],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('ascent_metres', 40)
        ->assertJsonStructure(['coordinates', 'finish_coordinates', 'legs_metres', 'user_metres']);
});

it('builds with the sport, surface, hills, roads, and length the rider chose', function (): void {
    $seen = (object) ['trace' => null, 'close' => null];

    $this->app->instance(RoutingEngine::class, new readonly class($seen) implements RoutingEngine
    {
        public function __construct(private object $seen) {}

        public function route(RouteQuery $routeQuery): GeneratedRoute
        {
            return $this->trace($routeQuery, [[4.9, 51.1]]);
        }

        /**
         * @return GeneratedRoute[]
         */
        public function candidates(RouteQuery $routeQuery): array
        {
            return [$this->route($routeQuery)];
        }

        public function trace(RouteQuery $routeQuery, array $waypoints): GeneratedRoute
        {
            $this->seen->trace = $routeQuery;

            return new GeneratedRoute($routeQuery, $waypoints, 6_000, 40);
        }

        public function closeLoop(RouteQuery $routeQuery, array $ridden, array $from, array $to): GeneratedRoute
        {
            $this->seen->close = $routeQuery;

            return new GeneratedRoute($routeQuery, [$from, [4.95, 51.12], $to], 14_000, 80);
        }
    });

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.build'), [
            'sport' => 'mtb',
            'surface' => 'dirt',
            'elevation' => 'maximize',
            'roads' => 'any',
            'distance_metres' => 20_000,
            'latitude' => 51.1,
            'longitude' => 4.9,
            'follow' => true,
            'finish' => true,
            'points' => [
                ['latitude' => 51.12, 'longitude' => 4.93],
            ],
        ])
        ->assertOk();

    expect($seen->trace)->toBeInstanceOf(RouteQuery::class)
        ->and($seen->trace->sport)->toBe(Sport::Mtb)
        ->and($seen->trace->surface)->toBe(Surface::Dirt)
        ->and($seen->trace->elevation)->toBe(ElevationBias::Maximize)
        ->and($seen->trace->preferQuiet)->toBeFalse()
        ->and($seen->trace->distanceMetres)->toBe(20_000)
        ->and($seen->close)->toBeInstanceOf(RouteQuery::class)
        ->and($seen->close->sport)->toBe(Sport::Mtb)
        ->and($seen->close->surface)->toBe(Surface::Dirt)
        ->and($seen->close->elevation)->toBe(ElevationBias::Maximize)
        ->and($seen->close->preferQuiet)->toBeFalse()
        ->and($seen->close->distanceMetres)->toBe(20_000);
});

it('keeps the length as a most or a least when the rider asks', function (?string $asked, LengthBias $lengthBias): void {
    $engine = new class implements RoutingEngine
    {
        public ?RouteQuery $asked = null;

        public function route(RouteQuery $routeQuery): GeneratedRoute
        {
            return $this->candidates($routeQuery)[0];
        }

        /**
         * @return GeneratedRoute[]
         */
        public function candidates(RouteQuery $routeQuery): array
        {
            $this->asked = $routeQuery;

            return [new GeneratedRoute($routeQuery, [[3.72, 51.05], [3.8, 51.1]], 18_000, 90)];
        }

        public function trace(RouteQuery $routeQuery, array $waypoints): GeneratedRoute
        {
            return new GeneratedRoute($routeQuery, $waypoints, 12_000, 40);
        }

        public function closeLoop(RouteQuery $routeQuery, array $ridden, array $from, array $to): GeneratedRoute
        {
            return new GeneratedRoute($routeQuery, [$from, $to], 4_000, 10);
        }
    };
    $this->app->instance(RoutingEngine::class, $engine);

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.preview'), [
            'sport' => 'road',
            'surface' => 'paved',
            'elevation' => 'neutral',
            'distance_metres' => 20_000,
            'latitude' => 51.05,
            'longitude' => 3.72,
            ...($asked === null ? [] : ['length_bias' => $asked]),
        ])
        ->assertOk();

    expect($engine->asked?->lengthBias)->toBe($lengthBias);
})->with([
    'not said' => [null, LengthBias::Closest],
    'closest' => ['closest', LengthBias::Closest],
    'at most' => ['at_most', LengthBias::AtMost],
    'at least' => ['at_least', LengthBias::AtLeast],
]);

it('turns the directions the loops are tried in when the rider shuffles', function (): void {
    $engine = new class implements RoutingEngine
    {
        public ?RouteQuery $asked = null;

        public function route(RouteQuery $routeQuery): GeneratedRoute
        {
            return $this->candidates($routeQuery)[0];
        }

        /**
         * @return GeneratedRoute[]
         */
        public function candidates(RouteQuery $routeQuery): array
        {
            $this->asked = $routeQuery;

            return [new GeneratedRoute($routeQuery, [[3.72, 51.05], [3.8, 51.1]], 18_000, 90)];
        }

        public function trace(RouteQuery $routeQuery, array $waypoints): GeneratedRoute
        {
            return new GeneratedRoute($routeQuery, $waypoints, 12_000, 40);
        }

        public function closeLoop(RouteQuery $routeQuery, array $ridden, array $from, array $to): GeneratedRoute
        {
            return new GeneratedRoute($routeQuery, [$from, $to], 4_000, 10);
        }
    };
    $this->app->instance(RoutingEngine::class, $engine);
    $ask = [
        'sport' => 'road',
        'surface' => 'paved',
        'elevation' => 'neutral',
        'distance_metres' => 20_000,
        'latitude' => 51.05,
        'longitude' => 3.72,
    ];
    $rider = User::factory()->create();

    $this->actingAs($rider)->postJson(route('routes.preview'), [...$ask, 'turn' => 23])->assertOk();

    expect($engine->asked?->turnDegrees)->toBe(23);

    $this->actingAs($rider)->postJson(route('routes.preview'), [...$ask, 'turn' => '45'])->assertOk();

    expect($engine->asked?->turnDegrees)->toBe(45);

    $this->actingAs($rider)->postJson(route('routes.preview'), [...$ask, 'turn' => 360])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('turn');
});

it('says the map server is busy, and reports nothing, when it does not answer', function (): void {
    Exceptions::fake();
    $this->app->instance(RoutingEngine::class, new class implements RoutingEngine
    {
        public function route(RouteQuery $routeQuery): GeneratedRoute
        {
            throw new MapServerBusy('The map server did not answer.');
        }

        public function candidates(RouteQuery $routeQuery): array
        {
            throw new MapServerBusy('The map server did not answer.');
        }

        public function trace(RouteQuery $routeQuery, array $waypoints): GeneratedRoute
        {
            throw new MapServerBusy('The map server did not answer.');
        }

        public function closeLoop(RouteQuery $routeQuery, array $ridden, array $from, array $to): GeneratedRoute
        {
            throw new MapServerBusy('The map server did not answer.');
        }
    });

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.preview'), [
            'sport' => 'road',
            'surface' => 'paved',
            'elevation' => 'minimize',
            'distance_metres' => 20_000,
            'latitude' => 51.05,
            'longitude' => 3.72,
        ])
        ->assertStatus(502)
        ->assertJsonPath('message', 'The map server is busy. Try again in a minute.');

    Exceptions::assertNothingReported();
});

it('draws the loop with the backup router while the map server does not answer', function (): void {
    Sleep::fake(syncWithCarbon: true);
    config(['services.router_backup.url' => 'https://backup.test']);
    MockClient::global([
        RouteRequest::class => MockResponse::make()->throw(fn (PendingRequest $pendingRequest): FatalRequestException => new FatalRequestException(new RuntimeException('Connection refused'), $pendingRequest)),
        CyclingRouteRequest::class => MockResponse::make([
            'code' => 'Ok',
            'routes' => [[
                'distance' => 19_600,
                'geometry' => ['type' => 'LineString', 'coordinates' => [[3.72, 51.05], [3.8, 51.1], [3.85, 51.05], [3.72, 51.05]]],
            ]],
        ], 200),
    ]);

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.preview'), [
            'sport' => 'road',
            'surface' => 'paved',
            'elevation' => 'neutral',
            'distance_metres' => 20_000,
            'latitude' => 51.05,
            'longitude' => 3.72,
        ])
        ->assertOk()
        ->assertJsonPath('distance_metres', 19_600);

    MockClient::getGlobal()?->assertSent(fn (Request $request): bool => $request instanceof CyclingRouteRequest && str_starts_with($request->resolveEndpoint(), '/routed-bike/'));
    Sleep::fake(value: false);
});

it('turns away a length kept some other way', function (): void {
    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.preview'), [
            'sport' => 'road',
            'surface' => 'paved',
            'elevation' => 'neutral',
            'distance_metres' => 20_000,
            'latitude' => 51.05,
            'longitude' => 3.72,
            'length_bias' => 'roughly',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('length_bias');
});

it('asks a guest to log in before previewing a loop', function (): void {
    $this->postJson(route('routes.preview'), [])
        ->assertUnauthorized();
});

/**
 * An engine that keeps every query it was asked: the loops, the built line, and the way home.
 */
function roadsRecorder(): object
{
    return new class implements RoutingEngine
    {
        /** @var list<RouteQuery> */
        public array $asked = [];

        public function route(RouteQuery $routeQuery): GeneratedRoute
        {
            return $this->candidates($routeQuery)[0];
        }

        /**
         * @return GeneratedRoute[]
         */
        public function candidates(RouteQuery $routeQuery): array
        {
            $this->asked[] = $routeQuery;

            return [new GeneratedRoute($routeQuery, [[3.72, 51.05], [3.8, 51.1], [3.72, 51.05]], 18_000, 90)];
        }

        public function trace(RouteQuery $routeQuery, array $waypoints): GeneratedRoute
        {
            $this->asked[] = $routeQuery;

            return new GeneratedRoute($routeQuery, $waypoints, 6_000, 40);
        }

        public function closeLoop(RouteQuery $routeQuery, array $ridden, array $from, array $to): GeneratedRoute
        {
            $this->asked[] = $routeQuery;

            return new GeneratedRoute($routeQuery, [$from, [4.95, 51.12], $to], 14_000, 80);
        }
    };
}

/**
 * @return array<string, mixed>
 */
function roadsBody(string $endpoint, string $sport, string $roads): array
{
    $common = ['sport' => $sport, 'surface' => 'paved', 'elevation' => 'neutral', 'roads' => $roads, 'latitude' => 51.05, 'longitude' => 3.72];

    return $endpoint === 'routes.preview'
        ? $common + ['distance_metres' => 10_000]
        : $common + ['follow' => true, 'finish' => true, 'points' => [['latitude' => 51.07, 'longitude' => 3.75]]];
}

dataset('planning endpoints', [
    'a loop' => ['routes.preview', 1],
    'a built route and its way home' => ['routes.build', 2],
]);

it('keeps lit streets first on foot, on quiet ways too', function (string $endpoint, int $queries): void {
    $engine = roadsRecorder();
    $this->app->instance(RoutingEngine::class, $engine);

    $this->actingAs(User::factory()->create())
        ->postJson(route($endpoint), roadsBody($endpoint, 'run', 'lit'))
        ->assertOk();

    expect($engine->asked)->toHaveCount($queries);

    foreach ($engine->asked as $routeQuery) {
        expect($routeQuery->preferQuiet)->toBeTrue()
            ->and($routeQuery->preferLit)->toBeTrue();
    }
})->with('planning endpoints');

it('plans lit streets first as quiet first on a bike', function (string $endpoint, int $queries): void {
    $engine = roadsRecorder();
    $this->app->instance(RoutingEngine::class, $engine);

    $this->actingAs(User::factory()->create())
        ->postJson(route($endpoint), roadsBody($endpoint, 'road', 'lit'))
        ->assertOk();

    expect($engine->asked)->toHaveCount($queries);

    foreach ($engine->asked as $routeQuery) {
        expect($routeQuery->preferQuiet)->toBeTrue()
            ->and($routeQuery->preferLit)->toBeFalse();
    }
})->with('planning endpoints');

it('plans lit streets first as quiet first while street lights are switched off', function (string $endpoint, int $queries): void {
    config()->set('services.valhalla.street_lights', value: false);
    $engine = roadsRecorder();
    $this->app->instance(RoutingEngine::class, $engine);

    $this->actingAs(User::factory()->create())
        ->postJson(route($endpoint), roadsBody($endpoint, 'walk', 'lit'))
        ->assertOk();

    expect($engine->asked)->toHaveCount($queries);

    foreach ($engine->asked as $routeQuery) {
        expect($routeQuery->preferQuiet)->toBeTrue()
            ->and($routeQuery->preferLit)->toBeFalse();
    }
})->with('planning endpoints');

it('turns away roads it does not know', function (string $endpoint): void {
    $this->app->instance(RoutingEngine::class, roadsRecorder());

    $this->actingAs(User::factory()->create())
        ->postJson(route($endpoint), roadsBody($endpoint, 'run', 'dark'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('roads');
})->with([
    'a loop' => ['routes.preview'],
    'a built route' => ['routes.build'],
]);
