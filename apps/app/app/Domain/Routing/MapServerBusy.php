<?php

declare(strict_types=1);

namespace App\Domain\Routing;

use RuntimeException;
use Throwable;

/**
 * The map server did not answer at all: it could not be reached, it timed
 * out, or it turned every request away as busy. Nothing is wrong with the
 * rider's pin or points, and asking again in a little while works.
 */
final class MapServerBusy extends RuntimeException
{
    /** How long to wait before asking again, when nothing says how long the server is busy for. */
    public const int RETRY_SECONDS = 30;

    /**
     * @param  int  $retryAfterSeconds  How long to wait before asking again: what is left of Traceway's rest, the time
     *                                  until this minute's share has room, or RETRY_SECONDS when that is not known.
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly int $retryAfterSeconds = self::RETRY_SECONDS,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /** Busy for about this long: ask again after this many seconds. */
    public static function after(int $retryAfterSeconds, string $message): self
    {
        return new self($message, retryAfterSeconds: $retryAfterSeconds);
    }
}
