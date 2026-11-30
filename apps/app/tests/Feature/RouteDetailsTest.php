<?php

declare(strict_types=1);

use App\Domain\Routing\Details\ProfilePoint;
use App\Domain\Routing\Details\RouteDetailer;
use App\Domain\Routing\Details\RouteDetails;
use App\Domain\Routing\Details\RouteDetailsSource;
use App\Domain\Routing\Details\StopFinder;
use App\Domain\Routing\Details\StreetLights;
use App\Domain\Routing\Distance;
use App\Domain\Routing\LineDistance;
use App\Domain\Routing\MapServerBusy;
use App\Domain\Routing\MovingTime;
use App\Domain\Routing\Sport;
use App\Integrations\Valhalla\Polyline;
use App\Integrations\Valhalla\Requests\HeightRequest;
use App\Integrations\Valhalla\Requests\TraceAttributesRequest;
use App\Integrations\Valhalla\Requests\TraceRouteRequest;
use App\Integrations\Valhalla\ValhallaConnector;
use App\Integrations\Valhalla\ValhallaRoadDescriber;
use App\Models\SavedRoute;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Tests\Fakes\FixedRouteDetails;
use Tests\Support\FitMessages;

uses(RefreshDatabase::class);

/**
 * @return list<array{0: float, 1: float}>
 */
function detailsLine(): array
{
    return [[4.9, 51.1], [4.93, 51.12], [4.9, 51.1]];
}

/** How long detailsLine() is, which FixedRouteDetails reads its heights along. */
function detailsMetres(): int
{
    return (int) round(Distance::along(detailsLine()));
}

/**
 * Details kept before a route's heights had to cover the whole of it: a
 * 120 km ride whose first piece got no heights, so they start at 100 km and
 * climb 60 m of its 900.
 *
 * @return array<string, mixed>
 */
function partlyClimbedDetails(): array
{
    $profile = array_map(fn (int $metres): ProfilePoint => new ProfilePoint($metres, 10.0 + ($metres % 2_000) / 100), range(100_000, 120_000, 200));

    return new RouteDetails($profile, 60, 60, [], [], [])->toArray();
}

it('reads the climb, surfaces, turns, and stops of a line', function (): void {
    app()->instance(RouteDetailsSource::class, new FixedRouteDetails);

    $profile = $this->actingAs(User::factory()->create())
        ->postJson(route('routes.details'), ['sport' => 'gravel', 'coordinates' => detailsLine()])
        ->assertOk()
        ->assertJsonPath('ascent_metres', 40)
        ->assertJsonPath('descent_metres', 40)
        ->assertJsonPath('profile.0', [0, 10])
        ->assertJsonPath('surfaces.0.surface', 'paved')
        ->assertJsonPath('cues.0.turn', 'left')
        ->assertJsonPath('cues.0.street', 'Mill Road')
        ->assertJsonCount(0, 'stops')
        ->json('profile');

    expect(max(array_column(is_array($profile) ? $profile : [], 1)))->toBe(50);
});

it('says how long the line takes, from its own length and the climb read', function (): void {
    app()->instance(RouteDetailsSource::class, new FixedRouteDetails);
    $metres = (int) round(LineDistance::of(detailsLine())->totalMetres());

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.details'), ['sport' => 'run', 'coordinates' => detailsLine()])
        ->assertOk()
        ->assertJsonPath('moving_seconds', MovingTime::seconds(Sport::Run, $metres, 40))
        ->assertJsonMissingPath('street_lights');
});

it('gives no time when the heights did not come back', function (): void {
    $fixedRouteDetails = new FixedRouteDetails;
    $fixedRouteDetails->heights = false;

    app()->instance(RouteDetailsSource::class, $fixedRouteDetails);

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.details'), ['sport' => 'walk', 'coordinates' => detailsLine()])
        ->assertOk()
        ->assertJsonPath('moving_seconds', null)
        ->assertJsonPath('ascent_metres', 0);
});

it('gives no time when only part of a long line got its heights', function (): void {
    $heightCalls = 0;
    $mock = new MockClient([
        TraceRouteRequest::class => MockResponse::make(['trip' => ['legs' => []]], 200),
        TraceAttributesRequest::class => MockResponse::make(['edges' => [['surface' => 'paved', 'length' => 3.0]]], 200),
        // The first piece starts where the line does, and its heights are turned away twice.
        HeightRequest::class => function (PendingRequest $pendingRequest) use (&$heightCalls): MockResponse {
            $heightCalls++;
            $shape = $pendingRequest->body()?->all()['encoded_polyline'] ?? '';
            $first = Polyline::decode(is_string($shape) ? $shape : '')[0] ?? [0.0, 0.0];

            return abs($first[0] - 4.9) < 0.00001 && abs($first[1] - 51.1) < 0.00001
                ? MockResponse::make(['error_code' => 429, 'error' => 'Too many requests'], 429)
                : MockResponse::make(['range_height' => [[0, 10], [1500, 160], [3000, 160]]], 200);
        },
    ]);
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient($mock);

    // The line is about 6 km, so a 3.5 km limit reads it in two pieces.
    app()->instance(RouteDetailsSource::class, new RouteDetailer(
        new ValhallaRoadDescriber($connector, maxPieceMetres: 3_500, retryPauseMilliseconds: 0),
        new class implements StopFinder
        {
            public function along(Sport $sport, array $line): array
            {
                return [];
            }
        },
    ));

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.details'), ['sport' => 'run', 'coordinates' => detailsLine()])
        ->assertOk()
        ->assertJsonPath('moving_seconds', null)
        ->assertJsonPath('ascent_metres', 0)
        ->assertJsonCount(0, 'profile');

    expect($heightCalls)->toBe(3);
});

it('gives the street lights read on foot', function (): void {
    $fixedRouteDetails = new FixedRouteDetails;
    $fixedRouteDetails->streetLights = new StreetLights(2160, 8350);

    app()->instance(RouteDetailsSource::class, $fixedRouteDetails);

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.details'), ['sport' => 'run', 'coordinates' => detailsLine()])
        ->assertOk()
        ->assertJsonPath('street_lights', ['lit_metres' => 2160, 'measured_metres' => 8350]);
});

it('finds the stops along a line on their own, since they can take longer', function (): void {
    app()->instance(RouteDetailsSource::class, new FixedRouteDetails);

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.stops'), ['sport' => 'walk', 'coordinates' => detailsLine()])
        ->assertOk()
        ->assertJsonPath('stops.0.kind', 'water')
        ->assertJsonPath('stops.0.name', null);
});

it('says so when the stops do not load', function (): void {
    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.stops'), ['sport' => 'walk', 'coordinates' => detailsLine()])
        ->assertStatus(502)
        ->assertJsonPath('message', 'Water and cafés did not load. The route still works.');
});

it('says the map is busy, and when to ask again, when the map server does not answer', function (): void {
    Exceptions::fake();
    $unreached = fn (PendingRequest $pendingRequest): FatalRequestException => new FatalRequestException(new RuntimeException('Connection refused'), $pendingRequest);
    $connector = new ValhallaConnector('https://valhalla.test');
    $connector->withMockClient(new MockClient([
        TraceRouteRequest::class => MockResponse::make()->throw($unreached),
        TraceAttributesRequest::class => MockResponse::make()->throw($unreached),
        HeightRequest::class => MockResponse::make()->throw($unreached),
    ]));
    app()->instance(RouteDetailsSource::class, new RouteDetailer(
        new ValhallaRoadDescriber($connector, retryPauseMilliseconds: 0),
        new class implements StopFinder
        {
            public function along(Sport $sport, array $line): array
            {
                return [];
            }
        },
    ));

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.details'), ['sport' => 'road', 'coordinates' => detailsLine()])
        ->assertServiceUnavailable()
        ->assertHeader('Retry-After', (string) MapServerBusy::RETRY_SECONDS)
        ->assertJsonPath('message', 'The map is busy, so the climb and the turns come a little later.');

    Exceptions::assertNothingReported();
});

/**
 * A source of details that fails every line with this exception.
 */
function failingDetails(RuntimeException $runtimeException): void
{
    app()->instance(RouteDetailsSource::class, new readonly class($runtimeException) implements RouteDetailsSource
    {
        public function __construct(private RuntimeException $runtimeException) {}

        public function for(Sport $sport, array $line): RouteDetails
        {
            throw $this->runtimeException;
        }

        public function road(Sport $sport, array $line): RouteDetails
        {
            throw $this->runtimeException;
        }

        public function stops(Sport $sport, array $line): array
        {
            return [];
        }
    });
}

it('reports nothing when the map server is busy, and says how long it rests', function (): void {
    Exceptions::fake();
    failingDetails(new MapServerBusy('Traceway is giving the map server a rest.', retryAfterSeconds: 75));

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.details'), ['sport' => 'road', 'coordinates' => detailsLine()])
        ->assertServiceUnavailable()
        ->assertHeader('Retry-After', '75')
        ->assertJsonPath('message', 'The map is busy, so the climb and the turns come a little later.');

    Exceptions::assertNothingReported();
});

it('reports a fault that is not a busy map server, and does not ask for another try', function (): void {
    Exceptions::fake();
    failingDetails(new RuntimeException('The router could not describe that line (route 400).'));

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.details'), ['sport' => 'road', 'coordinates' => detailsLine()])
        ->assertStatus(502)
        ->assertHeaderMissing('Retry-After')
        ->assertJsonPath('message', 'The climb and the turns did not load. The route still works.');

    Exceptions::assertReported(RuntimeException::class);
});

it('refuses a line it cannot read', function (array $payload): void {
    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.details'), $payload)
        ->assertUnprocessable();
})->with([
    'one point' => [['sport' => 'road', 'coordinates' => [[4.9, 51.1]]]],
    'no sport' => [['coordinates' => [[4.9, 51.1], [4.91, 51.1]]]],
    'off the map' => [['sport' => 'road', 'coordinates' => [[4.9, 91.0], [4.91, 51.1]]]],
]);

it('asks a guest to log in first', function (): void {
    $this->postJson(route('routes.details'), [])->assertUnauthorized();
});

it('keeps the details with a saved route and puts them in its course files', function (): void {
    app()->instance(RouteDetailsSource::class, new FixedRouteDetails);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('routes.saved.store'), [
            'name' => 'Morning loop',
            'sport' => 'road',
            'surface' => 'paved',
            'elevation' => 'neutral',
            'roads' => 'quiet',
            'distance_metres' => 9600,
            'ascent_metres' => 0,
            'coordinates' => detailsLine(),
        ])
        ->assertOk();

    $savedRoute = SavedRoute::query()->firstOrFail();

    expect($savedRoute->ascent_metres)->toBe(40)
        ->and($savedRoute->details['cues'] ?? null)->toHaveCount(1);

    $fit = (string) $this->get(URL::signedRoute('routes.share.fit', $savedRoute))->assertOk()->getContent();
    $points = FitMessages::of($fit, 32);

    expect(array_map(fn (array $point): mixed => $point[5], $points))->toBe([3, 6])
        ->and(FitMessages::of($fit, 20)[0])->toHaveKey(2);

    $this->get(URL::signedRoute('routes.share.gpx', $savedRoute))
        ->assertOk()
        ->assertSee('<sym>Drinking Water</sym>', false)
        ->assertSee('<ele>10</ele>', false);
});

it('still saves a route when the map server does not answer', function (): void {
    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.saved.store'), [
            'name' => 'Morning loop',
            'sport' => 'road',
            'surface' => 'paved',
            'elevation' => 'neutral',
            'roads' => 'quiet',
            'distance_metres' => 9600,
            'ascent_metres' => 25,
            'coordinates' => detailsLine(),
        ])
        ->assertOk();

    $savedRoute = SavedRoute::query()->firstOrFail();

    expect($savedRoute->details)->toBeNull()
        ->and($savedRoute->ascent_metres)->toBe(25);
});

it('reads each land leg of a multisport plan and adds up their climbs', function (): void {
    $fixedRouteDetails = new FixedRouteDetails;
    app()->instance(RouteDetailsSource::class, $fixedRouteDetails);

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.saved.store'), [
            'name' => 'Sunday brick',
            'sport' => 'road',
            'surface' => 'paved',
            'elevation' => 'neutral',
            'roads' => 'quiet',
            'distance_metres' => 25_750,
            'ascent_metres' => 0,
            'coordinates' => detailsLine(),
            'layout' => 'loops',
            'legs' => [
                ['discipline' => 'swim', 'distance_metres' => 750, 'ascent_metres' => 0, 'coordinates' => [[4.89, 51.1], [4.895, 51.103]]],
                ['discipline' => 'road', 'distance_metres' => 20_000, 'ascent_metres' => 0, 'coordinates' => detailsLine()],
                ['discipline' => 'run', 'distance_metres' => 5_000, 'ascent_metres' => 0, 'coordinates' => [[4.9, 51.1], [4.91, 51.11], [4.9, 51.1]]],
            ],
        ])
        ->assertOk();

    $savedRoute = SavedRoute::query()->firstOrFail();
    $legs = $savedRoute->legs ?? [];

    expect($fixedRouteDetails->asked)->toHaveCount(2)
        ->and($savedRoute->ascent_metres)->toBe(80)
        ->and($savedRoute->details)->toBeNull()
        ->and($legs[0]['details'] ?? null)->toBeNull()
        ->and($legs[1]['ascent_metres'] ?? null)->toBe(40)
        ->and($legs[2]['details']['stops'] ?? null)->toHaveCount(1);

    $fit = (string) $this->get(URL::signedRoute('routes.share.fit.leg', ['savedRoute' => $savedRoute->id, 'leg' => 3]))->assertOk()->getContent();

    expect(FitMessages::of($fit, 32))->toHaveCount(2);
});

it('puts the turns into a course downloaded from the planner', function (): void {
    app()->instance(RouteDetailsSource::class, new FixedRouteDetails);

    $fit = (string) $this->actingAs(User::factory()->create())
        ->post(route('routes.fit'), ['name' => 'Morning loop', 'sport' => 'road', 'coordinates' => detailsLine()])
        ->assertOk()
        ->getContent();

    expect(FitMessages::of($fit, 32))->toHaveCount(2);
});

it('gives the owner the details kept with a saved route or one of its legs', function (): void {
    app()->instance(RouteDetailsSource::class, new FixedRouteDetails);
    $user = User::factory()->create();
    $savedRoute = SavedRoute::factory()->for($user)->create([
        'details' => new FixedRouteDetails()->for(Sport::Road, detailsLine())->toArray(),
    ]);

    $this->actingAs($user)
        ->getJson(route('routes.saved.details', $savedRoute))
        ->assertOk()
        ->assertJsonPath('details.ascent_metres', 40)
        ->assertJsonPath('details.cues.0.street', 'Mill Road');

    $this->actingAs(User::factory()->create())
        ->getJson(route('routes.saved.details', $savedRoute))
        ->assertNotFound();

    $this->actingAs($user)
        ->getJson(route('routes.saved.details', SavedRoute::factory()->for($user)->create()))
        ->assertOk()
        ->assertJsonPath('details', null)
        ->assertJsonPath('moving_seconds', null);
});

it('says how long a saved run takes, from its distance and the climb kept with it', function (): void {
    $user = User::factory()->create();
    $savedRoute = SavedRoute::factory()->for($user)->create([
        'sport' => 'run',
        'distance_metres' => detailsMetres(),
        'details' => new FixedRouteDetails()->for(Sport::Run, detailsLine())->toArray(),
    ]);
    $withoutHeights = new FixedRouteDetails;
    $withoutHeights->heights = false;

    $flat = SavedRoute::factory()->for($user)->create([
        'sport' => 'run',
        'details' => $withoutHeights->for(Sport::Run, detailsLine())->toArray(),
    ]);

    $this->actingAs($user)
        ->getJson(route('routes.saved.details', $savedRoute))
        ->assertOk()
        ->assertJsonPath('moving_seconds', MovingTime::seconds(Sport::Run, detailsMetres(), 40));

    $this->actingAs($user)
        ->getJson(route('routes.saved.details', $flat))
        ->assertOk()
        ->assertJsonPath('details.ascent_metres', 0)
        ->assertJsonPath('moving_seconds', null);
});

it('gives a saved route no time from heights kept for only part of it', function (): void {
    $user = User::factory()->create();
    $savedRoute = SavedRoute::factory()->for($user)->create([
        'sport' => 'road',
        'distance_metres' => 120_000,
        'ascent_metres' => 60,
        'details' => partlyClimbedDetails(),
    ]);

    $this->actingAs($user)
        ->getJson(route('routes.saved.details', $savedRoute))
        ->assertOk()
        ->assertJsonPath('details.ascent_metres', 60)
        ->assertJsonPath('moving_seconds', null);
});

it('gives a leg of a multisport plan its details and no time', function (): void {
    $user = User::factory()->create();
    $savedRoute = SavedRoute::factory()->for($user)->create([
        'layout' => 'loops',
        'legs' => [
            ['discipline' => 'swim', 'distance_metres' => 750, 'ascent_metres' => 0, 'coordinates' => [[4.89, 51.1], [4.895, 51.103]]],
            ['discipline' => 'run', 'distance_metres' => 5_000, 'ascent_metres' => 40, 'coordinates' => detailsLine(), 'details' => new FixedRouteDetails()->for(Sport::Run, detailsLine())->toArray()],
        ],
    ]);

    $this->actingAs($user)
        ->getJson(route('routes.saved.details', $savedRoute).'?leg=2')
        ->assertOk()
        ->assertJsonPath('details.ascent_metres', 40)
        ->assertJsonPath('moving_seconds', null);

    $this->actingAs($user)
        ->getJson(route('routes.saved.details', $savedRoute))
        ->assertOk()
        ->assertJsonPath('details', null)
        ->assertJsonPath('moving_seconds', null);
});

it('shows the climb and the stops on a shared route', function (): void {
    $savedRoute = SavedRoute::factory()->create([
        'distance_metres' => detailsMetres(),
        'details' => new FixedRouteDetails()->for(Sport::Road, detailsLine())->toArray(),
    ]);

    $this->get(URL::signedRoute('routes.share', $savedRoute))
        ->assertOk()
        ->assertInertia(fn (Assert $assert): Assert => $assert
            ->component('share')
            ->where('route.details.ascent_metres', 40)
            ->has('route.details.stops', 1)
            ->where('route.moving_seconds', MovingTime::seconds(Sport::Road, detailsMetres(), 40))
            ->missing('route.details.street_lights'));
});

it('shows how long a shared run takes, and its street lights', function (): void {
    $fixedRouteDetails = new FixedRouteDetails;
    $fixedRouteDetails->streetLights = new StreetLights(2160, 8350);

    $savedRoute = SavedRoute::factory()->create([
        'sport' => 'run',
        'roads' => 'lit',
        'distance_metres' => detailsMetres(),
        'details' => $fixedRouteDetails->for(Sport::Run, detailsLine())->toArray(),
    ]);

    $this->get(URL::signedRoute('routes.share', $savedRoute))
        ->assertOk()
        ->assertInertia(fn (Assert $assert): Assert => $assert
            ->where('route.moving_seconds', MovingTime::seconds(Sport::Run, detailsMetres(), 40))
            ->where('route.details.street_lights.lit_metres', 2160)
            ->where('route.details.street_lights.measured_metres', 8350));
});

it('gives a shared route no time without its heights', function (): void {
    $savedRoute = SavedRoute::factory()->create();

    $this->get(URL::signedRoute('routes.share', $savedRoute))
        ->assertOk()
        ->assertInertia(fn (Assert $assert): Assert => $assert
            ->where('route.details', expected: null)
            ->where('route.moving_seconds', expected: null));
});

it('gives a shared route no time from heights kept for only part of it', function (): void {
    $savedRoute = SavedRoute::factory()->create([
        'sport' => 'road',
        'distance_metres' => 120_000,
        'ascent_metres' => 60,
        'details' => partlyClimbedDetails(),
    ]);

    $this->get(URL::signedRoute('routes.share', $savedRoute))
        ->assertOk()
        ->assertInertia(fn (Assert $assert): Assert => $assert
            ->where('route.details.ascent_metres', 60)
            ->where('route.moving_seconds', expected: null));
});

it('still shows the climb and the turns of a route kept before street lights', function (): void {
    $older = new FixedRouteDetails()->for(Sport::Run, detailsLine())->toArray();

    expect($older)->not->toHaveKey('street_lights');

    $savedRoute = SavedRoute::factory()->create(['sport' => 'run', 'details' => $older]);

    $this->get(URL::signedRoute('routes.share', $savedRoute))
        ->assertOk()
        ->assertInertia(fn (Assert $assert): Assert => $assert
            ->where('route.details.ascent_metres', 40)
            ->has('route.details.cues', 1)
            ->missing('route.details.street_lights'));
});

it('reads the details of routes saved before they were kept', function (): void {
    $fixedRouteDetails = new FixedRouteDetails;
    app()->instance(RouteDetailsSource::class, $fixedRouteDetails);
    $older = SavedRoute::factory()->create(['ascent_metres' => 0]);
    SavedRoute::factory()->create(['details' => $fixedRouteDetails->for(Sport::Road, detailsLine())->toArray()]);
    $fixedRouteDetails->asked = [];

    $this->artisan('routes:details')
        ->expectsOutputToContain('1 of 1 routes')
        ->assertSuccessful();

    $older->refresh();

    expect($fixedRouteDetails->asked)->toHaveCount(1)
        ->and($older->ascent_metres)->toBe(40)
        ->and($older->details)->not->toBeNull();
});

it('shows the climb of each land leg on a shared multisport plan', function (): void {
    $legDetails = new FixedRouteDetails()->for(Sport::Run, detailsLine())->toArray();
    $savedRoute = SavedRoute::factory()->create([
        'layout' => 'loops',
        'legs' => [
            ['discipline' => 'swim', 'distance_metres' => 750, 'ascent_metres' => 0, 'coordinates' => [[4.89, 51.1], [4.895, 51.103]]],
            ['discipline' => 'run', 'distance_metres' => 5_000, 'ascent_metres' => 40, 'coordinates' => detailsLine(), 'details' => $legDetails],
        ],
    ]);

    $this->get(URL::signedRoute('routes.share', $savedRoute))
        ->assertOk()
        ->assertInertia(fn (Assert $assert): Assert => $assert
            ->where('route.moving_seconds', expected: null)
            ->where('route.legs.0.details', expected: null)
            ->where('route.legs.1.details.ascent_metres', 40)
            ->has('route.legs.1.details.cues', 1));
});

it('keeps the planner climb when the heights do not come back', function (): void {
    $fixedRouteDetails = new FixedRouteDetails;
    $fixedRouteDetails->heights = false;

    app()->instance(RouteDetailsSource::class, $fixedRouteDetails);
    $user = User::factory()->create();

    $this->actingAs($user)->postJson(route('routes.saved.store'), [
        'name' => 'Hills without heights',
        'sport' => 'road',
        'surface' => 'paved',
        'elevation' => 'neutral',
        'roads' => 'quiet',
        'distance_metres' => 5_000,
        'ascent_metres' => 450,
        'coordinates' => detailsLine(),
    ])->assertSuccessful();

    expect(SavedRoute::query()->sole()->ascent_metres)->toBe(450);
});

it('refuses a line too long for the map servers', function (): void {
    $line = [[3.0, 51.0], [12.0, 51.0], [3.0, 51.0]];

    $this->actingAs(User::factory()->create())
        ->postJson(route('routes.details'), ['sport' => 'road', 'coordinates' => $line])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['coordinates']);
});

it('answers a malformed route id with not found', function (): void {
    $this->actingAs(User::factory()->create())
        ->getJson('/routes/saved/not-a-route/details')
        ->assertNotFound();
});

it('does not let routes that cannot be read hold back the ones that can', function (): void {
    $fixedRouteDetails = new FixedRouteDetails;
    app()->instance(RouteDetailsSource::class, $fixedRouteDetails);
    $legDetails = $fixedRouteDetails->for(Sport::Run, detailsLine())->toArray();
    SavedRoute::factory()->create([
        'layout' => 'loops',
        'legs' => [['discipline' => 'run', 'distance_metres' => 5_000, 'ascent_metres' => 40, 'coordinates' => detailsLine(), 'details' => $legDetails]],
    ]);
    $failing = SavedRoute::factory()->create();
    $waiting = SavedRoute::factory()->create();
    $fixedRouteDetails->complete = false;

    $this->artisan('routes:details', ['--limit' => 1])->assertSuccessful();

    $fixedRouteDetails->complete = true;

    $this->artisan('routes:details', ['--limit' => 1])
        ->expectsOutputToContain('1 of 1 routes')
        ->assertSuccessful();

    expect($failing->refresh()->details)->toBeNull()
        ->and($waiting->refresh()->details)->not->toBeNull();
});

it('stops at a busy map server, and leaves the routes for the next run', function (): void {
    $asked = 0;
    app()->instance(RouteDetailsSource::class, new class($asked) implements RouteDetailsSource
    {
        public function __construct(private int &$asked) {}

        public function for(Sport $sport, array $line): RouteDetails
        {
            $this->asked++;

            throw new MapServerBusy('Traceway asked the map server for enough this minute.');
        }

        public function road(Sport $sport, array $line): RouteDetails
        {
            return $this->for($sport, $line);
        }

        public function stops(Sport $sport, array $line): array
        {
            return [];
        }
    });
    $routes = SavedRoute::factory()->count(2)->create();

    $this->artisan('routes:details')
        ->expectsOutputToContain('The map server is busy')
        ->assertSuccessful();

    expect($asked)->toBe(1)
        ->and($routes->map(fn (SavedRoute $savedRoute): mixed => $savedRoute->refresh()->details_tried_at)->filter()->all())->toBe([]);
});

it('reads unread routes on the production scheduler, a few at a time, never twice at once', function (): void {
    $events = collect(resolve(Schedule::class)->events())
        ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'routes:details'));

    expect($events)->toHaveCount(1)
        ->and($events->first()?->expression)->toBe('*/10 * * * *')
        ->and((string) $events->first()?->command)->toContain('--limit=5')
        ->and($events->first()?->withoutOverlapping)->toBeTrue();
});

it('tries a route the map servers failed on again only after a while', function (): void {
    $fixedRouteDetails = new FixedRouteDetails;
    app()->instance(RouteDetailsSource::class, $fixedRouteDetails);
    $recent = SavedRoute::factory()->create(['details_tried_at' => now()->subHour()]);
    $earlier = SavedRoute::factory()->create(['details_tried_at' => now()->subHours(7)]);

    $this->artisan('routes:details')
        ->expectsOutputToContain('1 of 1 routes')
        ->assertSuccessful();

    expect($recent->refresh()->details)->toBeNull()
        ->and($earlier->refresh()->details)->not->toBeNull();
});

it('reads lines up to 400 km and turns away a longer one', function (float $east, bool $taken): void {
    app()->instance(RouteDetailsSource::class, new FixedRouteDetails);

    $response = $this->actingAs(User::factory()->create())
        ->postJson(route('routes.details'), ['sport' => 'road', 'coordinates' => [[2.0, 51.0], [5.0, 51.0], [$east, 51.0]]]);

    $taken
        ? $response->assertOk()
        : $response->assertJsonValidationErrors(['coordinates' => 'A route can be up to 400 km.']);
})->with([
    '399 km' => [7.7, true],
    '402 km' => [7.75, false],
]);
