<?php

declare(strict_types=1);

use App\Domain\Routing\Roads;
use App\Domain\Routing\Sport;

covers(Roads::class);

it('reads each choice the planner sends', function (string $value, Roads $roads): void {
    expect(Roads::from($value))->toBe($roads);
})->with([
    'quiet first' => ['quiet', Roads::Quiet],
    'any roads' => ['any', Roads::Any],
    'lit streets first' => ['lit', Roads::Lit],
]);

it('keeps lit streets on quiet ways too', function (Roads $roads, bool $quiet, bool $lit): void {
    expect($roads->preferQuiet())->toBe($quiet)
        ->and($roads->preferLit())->toBe($lit);
})->with([
    'quiet first' => [Roads::Quiet, true, false],
    'any roads' => [Roads::Any, false, false],
    'lit streets first' => [Roads::Lit, true, true],
]);

it('turns lit streets into quiet first on a bike', function (Sport $sport): void {
    expect(Roads::Lit->for($sport))->toBe(Roads::Quiet);
})->with([
    'road' => [Sport::Road],
    'gravel' => [Sport::Gravel],
    'mountain bike' => [Sport::Mtb],
]);

it('keeps lit streets on foot', function (Sport $sport): void {
    expect(Roads::Lit->for($sport))->toBe(Roads::Lit)
        ->and(Roads::Lit->for($sport, litStreets: true))->toBe(Roads::Lit);
})->with([
    'run' => [Sport::Run],
    'trail run' => [Sport::TrailRun],
    'walk' => [Sport::Walk],
    'hike' => [Sport::Hike],
]);

it('turns lit streets into quiet first when street lights are switched off', function (): void {
    expect(Roads::Lit->for(Sport::Run, litStreets: false))->toBe(Roads::Quiet)
        ->and(Roads::Lit->for(Sport::Road, litStreets: false))->toBe(Roads::Quiet);
});

it('leaves quiet first and any roads alone', function (Roads $roads, Sport $sport, bool $litStreets): void {
    expect($roads->for($sport, $litStreets))->toBe($roads);
})->with([
    'quiet on a run' => [Roads::Quiet, Sport::Run, true],
    'quiet on a road ride' => [Roads::Quiet, Sport::Road, true],
    'quiet with lights off' => [Roads::Quiet, Sport::Walk, false],
    'any on a hike' => [Roads::Any, Sport::Hike, true],
    'any on gravel' => [Roads::Any, Sport::Gravel, true],
    'any with lights off' => [Roads::Any, Sport::Mtb, false],
]);
