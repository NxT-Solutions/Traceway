<?php

declare(strict_types=1);

use App\Domain\Routing\Distance;
use App\Domain\Routing\GeneratedRoute;
use App\Domain\Routing\LineFollower;
use App\Domain\Routing\RouteQuery;
use App\Domain\Routing\RoutingEngine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;

uses(RefreshDatabase::class);

/**
 * Traces straight through the points it is given, and remembers them.
 */
function tracingEngine(bool $fails = false): RoutingEngine
{
    return new class($fails) implements RoutingEngine
    {
        /** @var list<list<array{0: float, 1: float}>> */
        public array $traced = [];

        public bool $closed = false;

        public function __construct(private readonly bool $fails) {}

        public function route(RouteQuery $routeQuery): GeneratedRoute
        {
            throw new LogicException('Not used.');
        }

        public function candidates(RouteQuery $routeQuery): array
        {
            throw new LogicException('Not used.');
        }

        public function trace(RouteQuery $routeQuery, array $waypoints): GeneratedRoute
        {
            throw_if($this->fails, RuntimeException::class, 'No road.');

            $this->traced[] = $waypoints;

            return new GeneratedRoute($routeQuery, $waypoints, 3_000, 0);
        }

        public function closeLoop(RouteQuery $routeQuery, array $ridden, array $from, array $to): GeneratedRoute
        {
            $this->closed = true;

            return new GeneratedRoute($routeQuery, [$from, $to], 2_000, 0);
        }
    };
}

/**
 * @return array<string, mixed>
 */
function redoPayload(string $mode): array
{
    return [
        'sport' => 'road',
        'surface' => 'paved',
        'elevation' => 'neutral',
        'name' => 'Club loop',
        'coordinates' => [[4.0, 51.0], [4.015, 51.0], [4.015, 51.01], [4.0, 51.01], [4.0, 51.0]],
        'mode' => $mode,
        'latitude' => 51.0102,
        'longitude' => 4.0152,
    ];
}

it('opens a GPX file in the planner', function (): void {
    $file = UploadedFile::fake()->createWithContent('club-loop.gpx', '<gpx><trk><name>Club loop</name><trkseg><trkpt lat="51.0" lon="4.0"/><trkpt lat="51.0" lon="4.01"/><trkpt lat="51.01" lon="4.01"/></trkseg></trk></gpx>');

    $this->actingAs(User::factory()->create())
        ->post(route('routes.import'), ['file' => $file], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('name', 'Club loop')
        ->assertJsonPath('coordinates.0', [4, 51])
        ->assertJsonCount(3, 'coordinates')
        ->assertJsonPath('ascent_metres', 0);
});

it('refuses a file that is not a GPX route', function (string $name, string $contents): void {
    $file = UploadedFile::fake()->createWithContent($name, $contents);

    $this->actingAs(User::factory()->create())
        ->post(route('routes.import'), ['file' => $file], ['Accept' => 'application/json'])
        ->assertUnprocessable();
})->with([
    'a photo' => ['photo.jpg', 'not a route'],
    'an empty gpx' => ['empty.gpx', '<gpx></gpx>'],
    'broken xml' => ['broken.gpx', '<gpx><trk>'],
]);

it('says so when a file is longer than the planner opens', function (): void {
    $file = UploadedFile::fake()->createWithContent('tour.gpx', '<gpx><trk><trkseg><trkpt lat="51.0" lon="2.0"/><trkpt lat="51.0" lon="6.43"/></trkseg></trk></gpx>');

    $this->actingAs(User::factory()->create())
        ->post(route('routes.import'), ['file' => $file], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'That route is 310 km. Traceway opens routes up to 300 km.');
});

it('does not ride a line again that is longer than any route', function (): void {
    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.import.redo'), [...redoPayload('keep'), 'coordinates' => [[2.0, 51.0], [5.0, 51.0], [7.75, 51.0]]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['coordinates' => 'A route can be up to 400 km.']);
});

it('asks a guest to log in before opening a file', function (): void {
    $this->postJson(route('routes.import'), [])->assertUnauthorized();
});

it('keeps the line as it is', function (): void {
    $routingEngine = tracingEngine();
    $this->app->instance(RoutingEngine::class, $routingEngine);

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.import.redo'), redoPayload('keep'))
        ->assertOk()
        ->assertJsonPath('name', 'Club loop')
        ->assertJsonCount(5, 'coordinates');

    expect($routingEngine->traced)->toBe([]);
});

it('rides the line the other way along the roads', function (): void {
    $routingEngine = tracingEngine();
    $this->app->instance(RoutingEngine::class, $routingEngine);

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.import.redo'), [...redoPayload('reverse'), 'coordinates' => [[4.0, 51.0], [4.02, 51.0]]])
        ->assertOk()
        ->assertJsonPath('coordinates.0', [4.02, 51])
        ->assertJsonPath('distance_metres', 3000);

    expect($routingEngine->traced)->toHaveCount(1);
});

it('rides from the pin to the loop, along it, and home by other roads', function (): void {
    $routingEngine = tracingEngine();
    $this->app->instance(RoutingEngine::class, $routingEngine);

    $response = $this->actingAs(User::factory()->create())
        ->postJson(route('routes.import.redo'), [...redoPayload('from_start'), 'latitude' => 51.02, 'longitude' => 4.03])
        ->assertOk();

    expect(array_last($routingEngine->traced)[0] ?? null)->toBe([4.03, 51.02])
        ->and($routingEngine->closed)->toBeTrue()
        ->and($response->json('coordinates.0'))->toBe([4.03, 51.02])
        ->and(array_last($response->json('coordinates')))->toBe([4.03, 51.02]);
});

it('needs the pin to start from it', function (): void {
    $payload = redoPayload('from_start');
    unset($payload['latitude'], $payload['longitude']);

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.import.redo'), $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['latitude', 'longitude']);
});

it('says so when the roads do not join up', function (): void {
    $this->app->instance(RoutingEngine::class, tracingEngine(fails: true));

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.import.redo'), redoPayload('reverse'))
        ->assertStatus(502);
});

it('rides a file again with an engine that also follows lines, as Valhalla does', function (): void {
    $this->app->instance(RoutingEngine::class, new class implements LineFollower, RoutingEngine
    {
        public function route(RouteQuery $routeQuery): GeneratedRoute
        {
            throw new LogicException('Not used.');
        }

        public function candidates(RouteQuery $routeQuery): array
        {
            throw new LogicException('Not used.');
        }

        public function trace(RouteQuery $routeQuery, array $waypoints): GeneratedRoute
        {
            return new GeneratedRoute($routeQuery, $waypoints, 1_000, 0);
        }

        public function closeLoop(RouteQuery $routeQuery, array $ridden, array $from, array $to): GeneratedRoute
        {
            return new GeneratedRoute($routeQuery, [$from, $to], 1_000, 0);
        }

        public function match(RouteQuery $routeQuery, array $line): GeneratedRoute
        {
            return new GeneratedRoute($routeQuery, $line, (int) round(Distance::along($line)), 0);
        }

        public function follow(RouteQuery $routeQuery, array $points): GeneratedRoute
        {
            throw new LogicException('A snapped line covers the file, so no points are needed.');
        }
    });

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.import.redo'), [...redoPayload('from_start'), 'latitude' => 51.02, 'longitude' => 4.03])
        ->assertOk()
        ->assertJsonPath('coordinates.0', [4.03, 51.02]);
});

it('rides a file again on lit streets first, on foot only', function (string $sport, bool $lit): void {
    $routingEngine = new class implements RoutingEngine
    {
        /** @var list<RouteQuery> */
        public array $asked = [];

        public function route(RouteQuery $routeQuery): GeneratedRoute
        {
            throw new LogicException('Not used.');
        }

        public function candidates(RouteQuery $routeQuery): array
        {
            throw new LogicException('Not used.');
        }

        public function trace(RouteQuery $routeQuery, array $waypoints): GeneratedRoute
        {
            $this->asked[] = $routeQuery;

            return new GeneratedRoute($routeQuery, $waypoints, 3_000, 0);
        }

        public function closeLoop(RouteQuery $routeQuery, array $ridden, array $from, array $to): GeneratedRoute
        {
            $this->asked[] = $routeQuery;

            return new GeneratedRoute($routeQuery, [$from, $to], 2_000, 0);
        }
    };
    $this->app->instance(RoutingEngine::class, $routingEngine);

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.import.redo'), [...redoPayload('from_start'), 'sport' => $sport, 'roads' => 'lit', 'latitude' => 51.02, 'longitude' => 4.03])
        ->assertOk();

    expect(count($routingEngine->asked))->toBeGreaterThan(1);

    foreach ($routingEngine->asked as $routeQuery) {
        expect($routeQuery->preferQuiet)->toBeTrue()
            ->and($routeQuery->preferLit)->toBe($lit);
    }
})->with([
    'a walk' => ['walk', true],
    'a road ride' => ['road', false],
]);
