<?php

declare(strict_types=1);

use App\Domain\Routing\Details\StreetLights;
use App\Domain\Routing\Sport;
use App\Mail\AccountMessage;
use App\Models\AvoidedStretch;
use App\Models\ConnectedAccount;
use App\Models\Release;
use App\Models\SavedRoute;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia;
use Tests\Fakes\FixedRouteDetails;

uses(RefreshDatabase::class);

it('keeps the password and sign-in secrets out of the download', function (): void {
    Mail::fake();

    $user = User::factory()->create([
        'email' => 'owner@traceway.test',
        'password' => 'password',
        'remember_token' => 'remember-token-should-stay',
        'two_factor_secret' => 'totp-secret-should-stay',
        'two_factor_recovery_codes' => 'recovery-code-should-stay',
    ]);
    $savedRoute = SavedRoute::factory()->create([
        'user_id' => $user->id,
        'name' => 'Morning loop',
    ]);
    DB::table('sent_routes')->insert([
        'user_id' => $user->id,
        'saved_route_id' => $savedRoute->id,
        'leg' => 0,
        'service' => 'wahoo',
        'external_id' => '4711',
        'external_url' => null,
        'sent_at' => now(),
    ]);
    ConnectedAccount::factory()->for($user)->create([
        'provider_user_id' => '60462',
        'account_label' => 'owner@wahoo.test',
        'access_token' => 'wahoo-token-should-stay',
        'refresh_token' => 'wahoo-refresh-should-stay',
        'scopes' => ['user_read', 'routes_write'],
    ]);
    ConnectedAccount::factory()->signInOnly('google')->for($user)->create([
        'provider_user_id' => '1180',
        'account_label' => 'owner@gmail.test',
    ]);

    $response = $this->actingAs($user)->get(route('privacy.export'));
    $download = $response->streamedContent();
    $stored = $user->fresh();

    $response->assertOk();
    expect($download)->toContain('Morning loop')
        ->toContain('owner@traceway.test')
        ->not->toContain('totp-secret-should-stay')
        ->not->toContain('recovery-code-should-stay')
        ->not->toContain('remember-token-should-stay')
        ->not->toContain('wahoo-token-should-stay')
        ->not->toContain('wahoo-refresh-should-stay')
        ->not->toContain((string) $stored?->password)
        ->not->toContain((string) $stored?->getRawOriginal('two_factor_secret'))
        ->not->toContain((string) $stored?->getRawOriginal('two_factor_recovery_codes'));

    $document = json_decode($download, associative: true);
    expect($document['withheld'])->toBe([
        'password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'remember_token',
        'connection_keys',
    ])->and(array_column($document['connections'], 'service'))->toBe(['google', 'wahoo'])
        ->and(array_keys($document['connections'][1]))->toBe(['service', 'account_number', 'account', 'allowed', 'connected_at', 'last_signed_in_at', 'last_sent_at', 'sent'])
        ->and($document['connections'][0]['account'])->toBe('owner@gmail.test')
        ->and($document['connections'][0]['sent'])->toBe([])
        ->and($document['connections'][1]['account_number'])->toBe('60462')
        ->and($document['connections'][1]['allowed'])->toBe(['user_read', 'routes_write'])
        ->and($document['connections'][1]['sent'][0]['saved_route_id'])->toBe($savedRoute->id)
        ->and(array_keys($document['account']))->not->toContain('password', 'two_factor_secret', 'remember_token');

    Mail::assertQueued(AccountMessage::class, function (AccountMessage $accountMessage) use ($stored): bool {
        $attachment = json_encode($accountMessage->attachment);

        return $accountMessage->template === 'data-export'
            && is_string($attachment)
            && $stored instanceof User
            && ! str_contains($attachment, 'totp-secret-should-stay')
            && ! str_contains($attachment, 'wahoo-token-should-stay')
            && ! str_contains($attachment, 'wahoo-refresh-should-stay')
            && ! str_contains($attachment, (string) $stored->password);
    });
})->group('gdpr');

it('puts the release notes a person has read in the download', function (): void {
    Mail::fake();

    $user = User::factory()->create(['created_at' => now()->subYear()]);
    $other = User::factory()->create(['created_at' => now()->subYear()]);
    $read = Release::factory()->create(['tag' => 'v0.2.0']);
    $othersOnly = Release::factory()->create(['tag' => 'v0.1.0']);
    $this->actingAs($user)->post(route('releases.read', $read->id));
    $this->actingAs($other)->post(route('releases.read', $othersOnly->id));

    $document = json_decode($this->actingAs($user)->get(route('privacy.export'))->streamedContent(), associative: true);

    expect($document['release_notes_read'])->toHaveCount(1)
        ->and($document['release_notes_read'][0]['tag'])->toBe('v0.2.0');
})->group('gdpr');

it('forgets which release notes a person read when the account is deleted', function (): void {
    Mail::fake();

    $user = User::factory()->create();
    $other = User::factory()->create();
    $release = Release::factory()->create();
    $this->actingAs($other)->post(route('releases.read', $release->id));
    $this->actingAs($user)->post(route('releases.read', $release->id));

    $this->actingAs($user)->delete(route('profile.destroy'), [
        'password' => 'password',
    ])->assertRedirect('/');

    $this->assertDatabaseMissing('release_reads', ['user_id' => $user->id]);
    $this->assertDatabaseHas('release_reads', ['user_id' => $other->id]);
})->group('gdpr');

it('gives a person only their own download', function (): void {
    $owner = User::factory()->create(['email' => 'owner-private@traceway.test']);
    $other = User::factory()->create(['email' => 'other@traceway.test']);
    SavedRoute::factory()->create([
        'user_id' => $owner->id,
        'name' => 'Private loop',
    ]);

    $download = $this->actingAs($other)->get(route('privacy.export'))->assertOk()->streamedContent();

    expect($download)->toContain('other@traceway.test')
        ->not->toContain('owner-private@traceway.test')
        ->not->toContain('Private loop');
})->group('gdpr');

it('sends a guest away from the download', function (): void {
    $this->get(route('privacy.export'))->assertRedirect();
})->group('gdpr');

it('deletes that account and leaves everyone else in place', function (): void {
    Mail::fake();

    $user = User::factory()->create();
    $other = User::factory()->create();
    $ownRoute = SavedRoute::factory()->create(['user_id' => $user->id]);
    $otherRoute = SavedRoute::factory()->create(['user_id' => $other->id, 'name' => 'Kept loop']);

    $this->actingAs($user)->delete(route('profile.destroy'), [
        'password' => 'password',
    ])->assertRedirect('/');

    expect(User::query()->find($user->id))->toBeNull()
        ->and(SavedRoute::query()->find($ownRoute->id))->toBeNull()
        ->and(User::query()->find($other->id))->not->toBeNull()
        ->and(SavedRoute::query()->find($otherRoute->id)?->name)->toBe('Kept loop');
})->group('gdpr');

it('does not put the owner on a shared course', function (): void {
    $user = User::factory()->create(['email' => 'owner-private@traceway.test', 'name' => 'Owner']);
    $route = SavedRoute::factory()->create([
        'user_id' => $user->id,
        'name' => 'Morning loop',
    ]);

    $this->get(URL::signedRoute('routes.share', $route))
        ->assertOk()
        ->assertDontSee('owner-private@traceway.test', false)
        ->assertInertia(fn ($page) => $page
            ->missing('route.email')
            ->missing('route.user_id'));

    expect($this->get(URL::signedRoute('routes.share.gpx', $route))->getContent())
        ->not->toContain('owner-private@traceway.test');
})->group('gdpr');

it('does not put the new password in the welcome message', function (): void {
    Mail::fake();

    $this->post(route('register.store'), [
        'name' => 'New person',
        'email' => 'new-person@traceway.test',
        'password' => 'a-secret-password',
        'password_confirmation' => 'a-secret-password',
    ])->assertSessionHasNoErrors();

    $user = User::query()->where('email', 'new-person@traceway.test')->firstOrFail();

    $this->get(URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
        'id' => $user->id,
        'hash' => sha1($user->email),
    ]))->assertRedirect();

    Mail::assertQueued(AccountMessage::class, function (AccountMessage $accountMessage): bool {
        $encoded = json_encode($accountMessage->values);

        return $accountMessage->template === 'welcome'
            && is_string($encoded)
            && ! str_contains($encoded, 'a-secret-password');
    });
})->group('gdpr');

it('puts every leg of a multisport plan, swim included, in the download', function (): void {
    Mail::fake();

    $user = User::factory()->create();
    SavedRoute::factory()->create([
        'user_id' => $user->id,
        'name' => 'Sunday triathlon',
        'layout' => 'chain',
        'legs' => [
            ['discipline' => 'swim', 'distance_metres' => 750, 'ascent_metres' => 0, 'coordinates' => [[4.891, 51.101], [4.895, 51.103]], 'color' => null],
            ['discipline' => 'road', 'distance_metres' => 20_000, 'ascent_metres' => 40, 'coordinates' => [[4.9, 51.1], [4.93, 51.12]], 'color' => '#db2777'],
        ],
    ]);

    $document = json_decode($this->actingAs($user)->get(route('privacy.export'))->assertOk()->streamedContent(), associative: true);
    $route = $document['saved_routes'][0];

    expect($route['layout'])->toBe('chain')
        ->and($route['legs'])->toHaveCount(2)
        ->and($route['legs'][0]['discipline'])->toBe('swim')
        ->and($route['legs'][0]['coordinates'])->toBe([[4.891, 51.101], [4.895, 51.103]])
        ->and($route['legs'][1]['color'])->toBe('#db2777');
})->group('gdpr');

it('does not put the owner on a shared multisport course or its leg files', function (): void {
    $user = User::factory()->create(['email' => 'owner-private@traceway.test', 'name' => 'Owner']);
    $route = SavedRoute::factory()->create([
        'user_id' => $user->id,
        'layout' => 'loops',
        'legs' => [
            ['discipline' => 'road', 'distance_metres' => 20_000, 'ascent_metres' => 40, 'coordinates' => [[4.9, 51.1], [4.93, 51.12], [4.9, 51.1]]],
            ['discipline' => 'run', 'distance_metres' => 5_000, 'ascent_metres' => 10, 'coordinates' => [[4.9, 51.1], [4.91, 51.11], [4.9, 51.1]]],
        ],
    ]);

    $this->get(URL::signedRoute('routes.share', $route))
        ->assertOk()
        ->assertDontSee('owner-private@traceway.test', false)
        ->assertDontSee('Owner', false);

    expect($this->get(URL::signedRoute('routes.share.fit.leg', ['savedRoute' => $route->id, 'leg' => 2]))->getContent())
        ->not->toContain('owner-private@traceway.test')
        ->not->toContain('Owner');
})->group('gdpr');

it('has the browser talk only to Traceway, apart from the map itself', function (): void {
    // MapLibre loads the map from OpenFreeMap. Anything else the planner or
    // the chat card needs, such as a place name, goes through Traceway, so
    // no other company sees the rider's pins. The other hosts are links a
    // rider can follow, or code comments. A new host belongs here only once
    // it is in the privacy policy, or when it is only a link.
    $map = ['tiles.openfreemap.org'];
    // Turnstile runs in the browser on the sign-up and password reset forms
    // only. The privacy policy names Cloudflare for it.
    $personCheck = ['challenges.cloudflare.com'];
    $links = ['github.com', 'www.paypal.com', 'paypal.me', 'claude.ai', 'chatgpt.com', 'laravel.com', 'usehooks-ts.com', 'www.w3.org', 'localhost', 'www.cloudflarestatus.com', 'connect.garmin.com', 'apps.garmin.com', 'dash.cloudflare.com'];
    // The stories' example data (resources/js/stories): links a connected service's page shows, a sent route's
    // address, and the assistant address on this site. Storybook shows them; it never fetches them.
    $storyLinks = ['discord.com', 'myaccount.google.com', 'ridewithgps.com', 'example.com', 'traceway.online', 'traceway.ddev.site'];
    $files = [...File::allFiles(resource_path('js')), ...File::allFiles(resource_path('mcp'))];
    $hosts = [];

    foreach ($files as $file) {
        preg_match_all('/https?:\/\/([a-z0-9.-]+)/i', $file->getContents(), $matches);

        foreach ($matches[1] as $host) {
            $hosts[strtolower($host)] = $file->getRelativePathname();
        }
    }

    expect(array_diff(array_keys($hosts), [...$map, ...$personCheck, ...$links, ...$storyLinks]))->toBe([]);
})->group('gdpr');

it('names the sign-up check in the privacy policy', function (): void {
    $legal = file_get_contents(dirname(base_path(), 1).'/web/src/legal.ts') ?: '';

    expect($legal)->toContain('checks that a person, not a script, fills in the sign-up and password reset forms');
})->group('gdpr');

it('puts the roads a person avoids in the download, and only theirs', function (): void {
    Mail::fake();

    $user = User::factory()->create(['created_at' => now()->subYear()]);
    AvoidedStretch::factory()->for($user)->create(['name' => 'Bosweg', 'way_id' => 4242]);
    AvoidedStretch::factory()->create(['name' => 'Somebody else']);

    $document = json_decode($this->actingAs($user)->get(route('privacy.export'))->streamedContent(), associative: true);

    expect($document['avoided_stretches'])->toHaveCount(1)
        ->and($document['avoided_stretches'][0])->toMatchArray([
            'name' => 'Bosweg',
            'way_id' => 4242,
            'latitude' => 51.05,
            'longitude' => 3.722,
            'shape' => [[3.72, 51.05], [3.724, 51.05]],
        ]);
})->group('gdpr');

it('lists the roads a person avoids on Your data', function (): void {
    $user = User::factory()->create();
    AvoidedStretch::factory()->for($user)->create(['name' => 'Bosweg']);

    $this->actingAs($user)
        ->get(route('privacy.edit'))
        ->assertInertia(fn (AssertableInertia $assertableInertia): AssertableInertia => $assertableInertia
            ->has('avoided', 1)
            ->where('avoided.0.name', 'Bosweg'));
})->group('gdpr');

it('forgets the roads a person avoids when the account is deleted', function (): void {
    Mail::fake();

    $user = User::factory()->create();
    $other = User::factory()->create();
    AvoidedStretch::factory()->for($user)->create();
    $kept = AvoidedStretch::factory()->for($other)->create();

    $this->actingAs($user)->delete(route('profile.destroy'), [
        'password' => 'password',
    ])->assertRedirect('/');

    expect(AvoidedStretch::query()->pluck('id')->all())->toBe([$kept->id]);
})->group('gdpr');

it('puts the climb, surfaces, and street lights a route keeps in the download', function (): void {
    Mail::fake();

    $fixedRouteDetails = new FixedRouteDetails;
    $fixedRouteDetails->streetLights = new StreetLights(2160, 8350);

    $line = [[4.9, 51.1], [4.93, 51.12], [4.9, 51.1]];
    $details = $fixedRouteDetails->for(Sport::Run, $line)->toArray();

    $user = User::factory()->create();
    SavedRoute::factory()->create([
        'user_id' => $user->id,
        'sport' => 'run',
        'roads' => 'lit',
        'details' => $details,
        'legs' => [
            ['discipline' => 'run', 'distance_metres' => 8350, 'ascent_metres' => 40, 'coordinates' => $line, 'color' => null, 'details' => $details],
        ],
    ]);

    $document = json_decode($this->actingAs($user)->get(route('privacy.export'))->assertOk()->streamedContent(), associative: true);
    $route = $document['saved_routes'][0];

    // The download writes a height of 10.0 as 10, so the details are compared by value.
    expect($route['details'])->toEqual($details)
        ->and($route['details']['street_lights'])->toBe(['lit_metres' => 2160, 'measured_metres' => 8350])
        ->and($route['legs'][0]['details']['street_lights'])->toBe(['lit_metres' => 2160, 'measured_metres' => 8350]);
})->group('gdpr');

it('leaves the details out of the download for a route saved before they were read', function (): void {
    Mail::fake();

    $user = User::factory()->create();
    SavedRoute::factory()->create(['user_id' => $user->id, 'details' => null]);

    $document = json_decode($this->actingAs($user)->get(route('privacy.export'))->assertOk()->streamedContent(), associative: true);

    expect($document['saved_routes'][0])->toHaveKey('details')
        ->and($document['saved_routes'][0]['details'])->toBeNull();
})->group('gdpr');
