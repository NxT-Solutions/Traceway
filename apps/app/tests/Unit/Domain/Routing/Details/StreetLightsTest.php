<?php

declare(strict_types=1);

use App\Domain\Routing\Details\StreetLights;

covers(StreetLights::class);

it('holds the lit metres of the metres measured', function (): void {
    $streetLights = new StreetLights(2160, 8350);

    expect($streetLights->toArray())->toBe(['lit_metres' => 2160, 'measured_metres' => 8350])
        ->and(new StreetLights(0, 1)->litMetres)->toBe(0)
        ->and(new StreetLights(5, 5)->litMetres)->toBe(5);
});

it('refuses nothing measured, a negative, or more lit than measured', function (int $lit, int $measured): void {
    expect(fn (): StreetLights => new StreetLights($lit, $measured))->toThrow(InvalidArgumentException::class);
})->with([
    'nothing measured' => [0, 0],
    'a negative measure' => [0, -5],
    'a negative lit' => [-1, 100],
    'more lit than measured' => [101, 100],
]);

it('reads back what it wrote', function (): void {
    $streetLights = new StreetLights(2160, 8350);

    expect(StreetLights::fromArray(json_decode((string) json_encode($streetLights->toArray()), associative: true)))->toEqual($streetLights);
});

it('reads anything else as not measured, and never throws', function (mixed $value): void {
    expect(StreetLights::fromArray($value))->toBeNull();
})->with([
    'nothing' => [null],
    'text' => ['x'],
    'a list' => [[2160, 8350]],
    'no lit metres' => [['measured_metres' => 8350]],
    'no measured metres' => [['lit_metres' => 2160]],
    'floats' => [['lit_metres' => 2160.0, 'measured_metres' => 8350.0]],
    'numbers as text' => [['lit_metres' => '2160', 'measured_metres' => '8350']],
    'a negative' => [['lit_metres' => -1, 'measured_metres' => 8350]],
    'nothing measured' => [['lit_metres' => 0, 'measured_metres' => 0]],
    'more lit than measured' => [['lit_metres' => 9000, 'measured_metres' => 8350]],
]);
