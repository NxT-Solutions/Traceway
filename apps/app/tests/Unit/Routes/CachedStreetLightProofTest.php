<?php

declare(strict_types=1);

use App\Routes\CachedStreetLightProof;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Date;

covers(CachedStreetLightProof::class);

beforeEach(function (): void {
    Date::setTestNow('2026-11-30 18:00:00');
});

afterEach(function (): void {
    Date::setTestNow();
});

it('starts unproven, and keeps a proof for every rider on the same server', function (): void {
    $repository = new Repository(new ArrayStore);
    $before = new CachedStreetLightProof($repository, 'http://valhalla:8002')->proven();

    new CachedStreetLightProof($repository, 'http://valhalla:8002')->remember();

    expect($before)->toBeFalse()
        ->and(new CachedStreetLightProof($repository, 'http://valhalla:8002')->proven())->toBeTrue()
        ->and($repository->get('street-lights:proven:'.sha1('http://valhalla:8002')))->toBeTrue();
});

it('keeps each server proof apart, so a server that ignores the lit price is never proven by another', function (): void {
    $repository = new Repository(new ArrayStore);

    new CachedStreetLightProof($repository, 'http://valhalla:8002')->remember();

    expect(new CachedStreetLightProof($repository, 'https://valhalla.example')->proven())->toBeFalse()
        ->and(new CachedStreetLightProof($repository, 'http://valhalla:8003')->proven())->toBeFalse();
});

it('keeps a proof for one day, and starts the day over each time a line proves it again', function (): void {
    $repository = new Repository(new ArrayStore);
    $cachedStreetLightProof = new CachedStreetLightProof($repository, 'http://valhalla:8002');

    $cachedStreetLightProof->remember();
    Date::setTestNow('2026-12-01 17:59:59');
    $lastSecond = $cachedStreetLightProof->proven();
    Date::setTestNow('2026-12-01 18:00:00');
    $dayLater = $cachedStreetLightProof->proven();

    // Proved again at 18:00, and again at 06:00: the day runs from 06:00.
    $cachedStreetLightProof->remember();
    Date::setTestNow('2026-12-02 06:00:00');
    $cachedStreetLightProof->remember();
    Date::setTestNow('2026-12-02 18:00:00');
    $renewed = $cachedStreetLightProof->proven();
    Date::setTestNow('2026-12-03 05:59:59');
    $renewedLastSecond = $cachedStreetLightProof->proven();
    Date::setTestNow('2026-12-03 06:00:00');

    expect($lastSecond)->toBeTrue()
        ->and($dayLater)->toBeFalse()
        ->and($renewed)->toBeTrue()
        ->and($renewedLastSecond)->toBeTrue()
        ->and($cachedStreetLightProof->proven())->toBeFalse();
});

it('treats a cache that fails as unproven, and does not fail when it cannot keep the proof', function (): void {
    $broken = new class extends ArrayStore
    {
        public function get($key): never
        {
            throw new RuntimeException('The cache is down.');
        }

        public function put($key, $value, $seconds): never
        {
            throw new RuntimeException('The cache is down.');
        }
    };
    $cachedStreetLightProof = new CachedStreetLightProof(new Repository($broken), 'http://valhalla:8002');

    $cachedStreetLightProof->remember();

    expect($cachedStreetLightProof->proven())->toBeFalse();
});
