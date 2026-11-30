<?php

declare(strict_types=1);

namespace App\Domain\Routing;

/**
 * Which roads the rider wants first: quiet ones, any, or, on foot, streets
 * with street lights on the map.
 */
enum Roads: string
{
    case Quiet = 'quiet';
    case Any = 'any';
    case Lit = 'lit';

    /**
     * Lit streets is for runs, walks and hikes. Valhalla's bicycle costing
     * ignores street lights, so on a bike, or with street lights switched
     * off, it is Quiet first.
     */
    public function for(Sport $sport, bool $litStreets = true): self
    {
        if ($this === self::Lit && (! $sport->onFoot() || ! $litStreets)) {
            return self::Quiet;
        }

        return $this;
    }

    /** Quiet first and Lit streets first both keep to quiet ways. */
    public function preferQuiet(): bool
    {
        return match ($this) {
            self::Quiet, self::Lit => true,
            self::Any => false,
        };
    }

    /** Only Lit streets first makes ways with street lights on the map cost less. */
    public function preferLit(): bool
    {
        return $this === self::Lit;
    }
}
