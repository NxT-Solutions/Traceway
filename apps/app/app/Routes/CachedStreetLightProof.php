<?php

declare(strict_types=1);

namespace App\Routes;

use App\Domain\Routing\Details\StreetLightProof;
use Illuminate\Contracts\Cache\Repository;
use Throwable;

/**
 * Remembers for a day, in the cache every rider's request shares, that a
 * line on foot proved this map server prices a way with no lit tag at 8
 * times its cost. Every line that proves it again starts the day over, so
 * the proof lasts while ordinary lines keep proving it, and lines lit
 * nearly everywhere get their reading.
 *
 * Each server address keeps its own proof. A server swapped behind the same
 * address for one that ignores use_lit would keep the old proof for up to a
 * day, and read a line lit everywhere as lit for that long.
 *
 * The cache is never a reason for details to fail: a proof that cannot be
 * read is not proven, and one that cannot be kept is skipped.
 */
final readonly class CachedStreetLightProof implements StreetLightProof
{
    public const int SECONDS = 86_400;

    /**
     * @param  string  $server  The map server's address, the one its connector sends to.
     */
    public function __construct(
        private Repository $repository,
        private string $server,
    ) {}

    public function proven(): bool
    {
        try {
            return $this->repository->has($this->key());
        } catch (Throwable) {
            return false;
        }
    }

    public function remember(): void
    {
        try {
            $this->repository->put($this->key(), value: true, ttl: self::SECONDS);
        } catch (Throwable) {
            // Not kept: the next line that proves it tries again.
        }
    }

    private function key(): string
    {
        return 'street-lights:proven:'.sha1($this->server);
    }
}
