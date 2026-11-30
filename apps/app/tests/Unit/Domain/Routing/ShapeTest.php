<?php

declare(strict_types=1);

use App\Domain\Routing\Distance;
use App\Domain\Routing\Shape;

it('reads how a finished line goes', function (): void {
    $loop = [[4.0, 51.0], [4.02, 51.0], [4.02, 51.02], [4.0, 51.02], [4.0, 51.0]];
    $outAndBack = [[4.0, 51.0], [4.01, 51.0], [4.02, 51.0], [4.01, 51.0], [4.0, 51.0]];
    $oneWay = [[4.0, 51.0], [4.01, 51.0], [4.02, 51.01]];

    expect(Shape::of($loop))->toBe(Shape::Loop)
        ->and(Shape::of($outAndBack))->toBe(Shape::OutAndBack)
        ->and(Shape::of($oneWay))->toBe(Shape::PointToPoint)
        ->and(Shape::of([]))->toBe(Shape::Loop);
});

it('goes one way once its ends are further apart than the gap', function (): void {
    // About 111 km to a degree of latitude, so these ends are 301 m and 299 m apart.
    $metresPerDegree = Distance::metres([4.0, 51.0], [4.0, 52.0]);
    $oneWay = [[4.0, 51.0], [4.001, 51.0], [4.0, 51.0 + 301.0 / $metresPerDegree]];
    $loop = [[4.0, 51.0], [4.001, 51.0], [4.0, 51.0 + 299.0 / $metresPerDegree]];

    expect(Shape::ONE_WAY_GAP_METRES)->toBe(300.0)
        ->and(Distance::metres($oneWay[0], $oneWay[2]))->toBeGreaterThan(Shape::ONE_WAY_GAP_METRES)
        ->and(Distance::metres($loop[0], $loop[2]))->toBeLessThan(Shape::ONE_WAY_GAP_METRES)
        ->and(Shape::of($oneWay))->toBe(Shape::PointToPoint)
        ->and(Shape::of($loop))->toBe(Shape::Loop);
});
