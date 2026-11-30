<?php

declare(strict_types=1);

namespace App\Domain\Routing\Details;

use InvalidArgumentException;

/**
 * How much of a route on foot has street lights on the map: the metres
 * known to be lit, of the metres the map server matched. A way with no lit
 * tag counts as not lit, so this is the least the route has.
 */
final readonly class StreetLights
{
    public function __construct(
        public int $litMetres,
        public int $measuredMetres,
    ) {
        if ($measuredMetres <= 0 || $litMetres < 0 || $litMetres > $measuredMetres) {
            throw new InvalidArgumentException('Street lights need some metres measured, and no more lit than measured.');
        }
    }

    /**
     * @return array{lit_metres: int, measured_metres: int}
     */
    public function toArray(): array
    {
        return [
            'lit_metres' => $this->litMetres,
            'measured_metres' => $this->measuredMetres,
        ];
    }

    /**
     * Reads back what {@see toArray()} wrote. Anything else, or nothing, is
     * not measured: it never throws, so a bad value cannot hide the rest of
     * the details.
     */
    public static function fromArray(mixed $value): ?self
    {
        if (! is_array($value)) {
            return null;
        }

        $lit = $value['lit_metres'] ?? null;
        $measured = $value['measured_metres'] ?? null;

        if (! is_int($lit) || ! is_int($measured) || $measured <= 0 || $lit < 0 || $lit > $measured) {
            return null;
        }

        return new self($lit, $measured);
    }
}
