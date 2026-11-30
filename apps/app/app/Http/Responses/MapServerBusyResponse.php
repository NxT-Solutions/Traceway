<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Domain\Routing\MapServerBusy;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The answer while the map server is busy: 503, with how long to wait in Retry-After, so the planner can ask again by
 * itself. It is not reported, as there is nothing to fix. Why it was busy is logged, which tells Traceway's own share,
 * its rest, a server that turned Traceway away, and one that could not be reached apart. The reason never holds where
 * the rider is.
 */
final readonly class MapServerBusyResponse
{
    public function __construct(
        private MapServerBusy $mapServerBusy,
        private string $message,
    ) {}

    public function json(): JsonResponse
    {
        Log::info('The map server was busy.', [
            'reason' => $this->mapServerBusy->getMessage(),
            'retry_after' => $this->mapServerBusy->retryAfterSeconds,
        ]);

        return response()->json(['message' => $this->message], HttpResponse::HTTP_SERVICE_UNAVAILABLE)
            ->header('Retry-After', (string) $this->mapServerBusy->retryAfterSeconds);
    }
}
