<?php

declare(strict_types=1);

use App\Domain\Routing\Details\StreetLights;
use App\Domain\Routing\Details\StreetLightTally;
use App\Domain\Routing\Details\TracedEdge;

covers(StreetLightTally::class);

uses()->group('mutation');

/**
 * Ways in a row, each as its metres, the seconds it took, and the cost it
 * ran up, or null for a way the server gave no end for. The ends are added
 * up from the start of the piece, as Valhalla returns them.
 *
 * @param  list<array{0: float, 1: float, 2: float}|array{0: float, 1: null, 2: null}>  $ways
 * @return list<TracedEdge>
 */
function tracedWays(array $ways): array
{
    $seconds = 0.0;
    $cost = 0.0;
    $tracedEdges = [];

    foreach ($ways as [$metres, $took, $ran]) {
        if ($took === null || $ran === null) {
            $tracedEdges[] = new TracedEdge($metres, elapsedSeconds: null, elapsedCost: null);

            continue;
        }

        $seconds += $took;
        $cost += $ran;
        $tracedEdges[] = new TracedEdge($metres, $seconds, $cost);
    }

    return $tracedEdges;
}

it('reads a way whose cost grows with its time as lit', function (): void {
    $streetLightTally = StreetLightTally::ofPiece(tracedWays([[100.0, 60.0, 60.0]]));

    expect($streetLightTally->litMetres)->toBe(100.0)
        ->and($streetLightTally->measuredMetres)->toBe(100.0)
        ->and($streetLightTally->proofMetres)->toBe(0.0);
});

it('reads a way at 8 times its time as no street lights, and as proof the lit cost applied', function (): void {
    $streetLightTally = StreetLightTally::ofPiece(tracedWays([[100.0, 60.0, 60.0], [40.0, 24.0, 192.0]]));

    expect($streetLightTally->litMetres)->toBe(100.0)
        ->and($streetLightTally->measuredMetres)->toBe(140.0)
        ->and($streetLightTally->proofMetres)->toBe(40.0);
});

it('counts a step just inside the tolerance of 8 times as proof, and one just outside as not', function (): void {
    $inside = StreetLightTally::ofPiece(tracedWays([[30.0, 10.0, 80.4], [30.0, 10.0, 79.6]]));
    $outside = StreetLightTally::ofPiece(tracedWays([[30.0, 10.0, 80.6], [30.0, 10.0, 79.4]]));

    expect($inside->proofMetres)->toBe(60.0)
        ->and($outside->proofMetres)->toBe(0.0)
        ->and($outside->litMetres)->toBe(0.0);
});

it('reads a lit driveway at 5 times as no street lights, and not as proof', function (): void {
    $streetLightTally = StreetLightTally::ofPiece(tracedWays([[50.0, 30.0, 150.0]]));

    expect($streetLightTally->litMetres)->toBe(0.0)
        ->and($streetLightTally->measuredMetres)->toBe(50.0)
        ->and($streetLightTally->proofMetres)->toBe(0.0);
});

it('reads a short unlit way diluted by a turn as lit, as documented', function (): void {
    // 8 times 10 s of walking, plus a 20 s turn the lit price does not scale: 3.27 a second.
    $streetLightTally = StreetLightTally::ofPiece(tracedWays([[15.0, 30.0, 98.0]]));

    expect($streetLightTally->litMetres)->toBe(15.0);
});

it('reads a ratio just under 4.5 as lit and 4.5 itself as not', function (): void {
    expect(StreetLightTally::ofPiece(tracedWays([[10.0, 10.0, 44.9]]))->litMetres)->toBe(10.0)
        ->and(StreetLightTally::ofPiece(tracedWays([[10.0, 10.0, 45.0]]))->litMetres)->toBe(0.0);
});

it('skips a way with no end, and the way after it, whose share is not its own', function (): void {
    $streetLightTally = StreetLightTally::ofPiece(tracedWays([
        [100.0, 60.0, 60.0],
        [70.0, null, null],
        [80.0, 48.0, 384.0],
        [90.0, 54.0, 54.0],
    ]));

    expect($streetLightTally->measuredMetres)->toBe(190.0)
        ->and($streetLightTally->litMetres)->toBe(190.0)
        ->and($streetLightTally->proofMetres)->toBe(0.0);
});

it('skips a way with only one of its ends, and the way after it', function (TracedEdge $halfEnd): void {
    $streetLightTally = StreetLightTally::ofPiece([
        new TracedEdge(100.0, 60.0, 60.0),
        $halfEnd,
        new TracedEdge(40.0, 120.0, 120.0),
        new TracedEdge(30.0, 150.0, 150.0),
    ]);

    expect($streetLightTally->measuredMetres)->toBe(130.0);
})->with([
    'no cost' => [new TracedEdge(50.0, 90.0, elapsedCost: null)],
    'no time' => [new TracedEdge(50.0, elapsedSeconds: null, elapsedCost: 90.0)],
]);

it('measures a ferry but never reads it as lit, since its price leaves use_lit out', function (): void {
    // The Scheldt foot ferry at Sint-Amands: 943 m at 0.74 of its time, with or without street lights.
    $streetLightTally = StreetLightTally::ofPiece([
        new TracedEdge(87.0, 52.2, 52.2),
        new TracedEdge(943.0, 52.2 + 640.5, 52.2 + 474.0, ferry: true),
        new TracedEdge(500.0, 52.2 + 640.5 + 300.0, 52.2 + 474.0 + 2400.0),
    ]);

    expect($streetLightTally->litMetres)->toBe(87.0)
        ->and($streetLightTally->measuredMetres)->toBe(1530.0)
        ->and($streetLightTally->proofMetres)->toBe(500.0);
});

it('never takes a ferry for proof, even at 8 times its time', function (): void {
    $streetLightTally = StreetLightTally::ofPiece([new TracedEdge(100.0, 60.0, 480.0, ferry: true)]);

    expect($streetLightTally->measuredMetres)->toBe(100.0)
        ->and($streetLightTally->litMetres)->toBe(0.0)
        ->and($streetLightTally->proofMetres)->toBe(0.0);
});

it('reads on the server proof only when it measured something it could not prove itself', function (): void {
    expect(new StreetLightTally(900.0, 900.0, 0.0)->readsOnServerProof())->toBeTrue()
        ->and(new StreetLightTally(0.0, 1.0, 19.9)->readsOnServerProof())->toBeTrue()
        ->and(new StreetLightTally(900.0, 1000.0, 20.0)->readsOnServerProof())->toBeFalse()
        ->and(new StreetLightTally(0.0, 0.9, 0.0)->readsOnServerProof())->toBeFalse()
        ->and(new StreetLightTally()->readsOnServerProof())->toBeFalse();
});

it('measures a short way that took under a second', function (): void {
    expect(StreetLightTally::ofPiece(tracedWays([[5.0, 0.5, 0.5]]))->measuredMetres)->toBe(5.0);
});

it('skips a way that took no time or whose cost fell', function (): void {
    $streetLightTally = StreetLightTally::ofPiece(tracedWays([
        [10.0, 0.0, 5.0],
        [20.0, -1.0, 5.0],
        [30.0, 10.0, -1.0],
        [40.0, 10.0, 0.0],
    ]));

    expect($streetLightTally->measuredMetres)->toBe(40.0)
        ->and($streetLightTally->litMetres)->toBe(40.0);
});

it('starts each piece at nothing', function (): void {
    expect(StreetLightTally::ofPiece([]))->toEqual(new StreetLightTally);
});

it('adds the pieces up', function (): void {
    $streetLightTally = new StreetLightTally(1.0, 2.0, 3.0)->plus(new StreetLightTally(10.0, 20.0, 30.0));

    expect($streetLightTally)->toEqual(new StreetLightTally(11.0, 22.0, 33.0));
});

it('gives the street lights once the lit cost proved it applied', function (): void {
    expect(new StreetLightTally(2159.6, 8350.4, 20.0)->reading())->toEqual(new StreetLights(2160, 8350))
        ->and(new StreetLightTally(2159.4, 8350.6, 20.0)->reading())->toEqual(new StreetLights(2159, 8351))
        ->and(new StreetLightTally(0.0, 1.0, 20.0)->reading())->toEqual(new StreetLights(0, 1));
});

it('proves the server on its own from 20 m stepped at 8 times, and not from less', function (): void {
    $proving = StreetLightTally::ofPiece(tracedWays([[500.0, 300.0, 300.0], [20.0, 12.0, 96.0]]));

    expect($proving->provesServer())->toBeTrue()
        ->and(new StreetLightTally(0.0, 20.0, 20.0)->provesServer())->toBeTrue()
        ->and(new StreetLightTally(500.0, 1000.0, 19.9)->provesServer())->toBeFalse()
        ->and(new StreetLightTally()->provesServer())->toBeFalse();
});

it('reads a line lit everywhere on the proof of another line on the same server', function (): void {
    // Lit streets first: every way's cost grows with its time, so nothing steps at 8 times.
    $allLit = StreetLightTally::ofPiece(tracedWays([[500.0, 300.0, 300.0], [400.0, 240.0, 240.0]]));

    expect($allLit->provesServer())->toBeFalse()
        ->and($allLit->reading(serverProven: true))->toEqual(new StreetLights(900, 900))
        ->and($allLit->reading(serverProven: false))->toBeNull()
        ->and($allLit->reading())->toBeNull();
});

it('reads a line on its own proof whether or not the server proved it', function (): void {
    $proving = new StreetLightTally(980.0, 1000.0, 20.0);

    expect($proving->reading(serverProven: true))->toEqual(new StreetLights(980, 1000))
        ->and($proving->reading(serverProven: false))->toEqual(new StreetLights(980, 1000));
});

it('gives nothing for under a metre measured, even on the server proof', function (StreetLightTally $streetLightTally): void {
    expect($streetLightTally->reading(serverProven: true))->toBeNull();
})->with([
    'nothing measured' => [new StreetLightTally],
    'under a metre' => [new StreetLightTally(0.9, 0.9, 0.0)],
    'under a metre, with proof' => [new StreetLightTally(0.0, 0.9, 25.0)],
]);

it('gives nothing for too little measured, or no proof the lit cost applied', function (StreetLightTally $streetLightTally): void {
    expect($streetLightTally->reading())->toBeNull();
})->with([
    'under a metre measured' => [new StreetLightTally(0.0, 0.9, 25.0)],
    'under 20 m of proof' => [new StreetLightTally(500.0, 1000.0, 19.9)],
    // A server that ignores use_lit prices every way at its plain cost.
    'every way lit' => [StreetLightTally::ofPiece(tracedWays([[500.0, 300.0, 300.0], [500.0, 300.0, 300.0]]))],
    // Steps, tracks, and the like cost more than their time, but not 8 times.
    'base factors only' => [StreetLightTally::ofPiece(tracedWays([[500.0, 300.0, 300.0], [60.0, 36.0, 180.0]]))],
]);
