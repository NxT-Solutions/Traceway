<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Routing\MapServerBusy;
use App\Domain\Routing\ValhallaCosting;
use App\Http\Requests\SnapPointRequest;
use App\Http\Responses\MapServerBusyResponse;
use App\Integrations\Valhalla\Requests\LocateRequest;
use App\Integrations\Valhalla\ValhallaConnector;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes\Header;
use OpenApi\Attributes\JsonContent;
use OpenApi\Attributes\Post;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\RequestBody;
use OpenApi\Attributes\Response;
use OpenApi\Attributes\Schema;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

class SnapPointController extends Controller
{
    #[Post(
        path: '/routes/snap',
        operationId: 'snapPoint',
        summary: 'Move a point onto the nearest road or path',
        security: [['session' => []]],
        tags: ['Routes'],
    )]
    #[RequestBody(
        ref: '#/components/requestBodies/SnapPointRequest',
        description: 'A point, and the sport and surface used to choose a road or a path.',
        required: true,
    )]
    #[Response(
        response: HttpResponse::HTTP_OK,
        description: 'The snapped point.',
        content: new JsonContent(
            required: ['latitude', 'longitude'],
            properties: [
                new Property(property: 'latitude', type: 'number'),
                new Property(property: 'longitude', type: 'number'),
            ],
            type: 'object',
        ),
    )]
    #[Response(
        response: HttpResponse::HTTP_UNAUTHORIZED,
        description: 'No signed-in person.',
        content: new JsonContent(ref: '#/components/schemas/Error'),
    )]
    #[Response(
        response: HttpResponse::HTTP_UNPROCESSABLE_ENTITY,
        description: 'Nothing is close enough.',
        content: new JsonContent(ref: '#/components/schemas/Error'),
    )]
    #[Response(
        response: HttpResponse::HTTP_SERVICE_UNAVAILABLE,
        description: 'The routing engine is busy or did not answer. Try again in a moment. Retry-After says how long to wait, when it is known.',
        headers: [new Header(header: 'Retry-After', description: 'Seconds to wait before asking again. Sent when the map server is busy or could not be reached.', schema: new Schema(type: 'integer'))],
        content: new JsonContent(ref: '#/components/schemas/Error'),
    )]
    public function __invoke(SnapPointRequest $snapPointRequest, ValhallaConnector $valhallaConnector): JsonResponse
    {
        $latitude = $snapPointRequest->float('latitude');
        $longitude = $snapPointRequest->float('longitude');
        // The route's own costing: a hike may snap onto a mountain path its
        // route may use, and a road bike on Paved only onto a way it rides.
        $costing = ValhallaCosting::locate($snapPointRequest->sport(), $snapPointRequest->surface());

        // A router that did not answer is not a spot without roads: the
        // rider tries again rather than looking for another spot.
        try {
            $response = $valhallaConnector->send(new LocateRequest(
                latitude: $latitude,
                longitude: $longitude,
                costing: $costing['costing'],
                costingOptions: $costing['costing_options'],
            ));

            // Turned away, or broken after one more try a second later: busy, and logged like any busy server.
            if ($response->status() === 429 || $response->serverError()) {
                return new MapServerBusyResponse(new MapServerBusy('The map server did not answer the snap ('.$response->status().').'), 'The map is busy. Try again in a moment.')->json();
            }

            if ($response->failed()) {
                return $this->busy();
            }

            $latitude = $response->json('0.edges.0.correlated_lat');
            $longitude = $response->json('0.edges.0.correlated_lon');
        } catch (MapServerBusy $mapServerBusy) {
            // Traceway's own pace, or a server that could not be reached or
            // gave no answer in time. Not reported: there is nothing to fix.
            return new MapServerBusyResponse($mapServerBusy, 'The map is busy. Try again in a moment.')->json();
        } catch (Throwable $throwable) {
            // An answer Traceway could not read, or a fault of its own. Only
            // the kind of failure: the request holds where the rider is.
            report(new RuntimeException('The road snap failed with '.$throwable::class.'.'));

            return $this->busy();
        }

        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            return $this->miss();
        }

        return response()->json([
            'latitude' => (float) $latitude,
            'longitude' => (float) $longitude,
        ]);
    }

    private function miss(): JsonResponse
    {
        return response()->json([
            'message' => 'No road or path is close enough to put a point there.',
        ], HttpResponse::HTTP_UNPROCESSABLE_ENTITY);
    }

    private function busy(): JsonResponse
    {
        return response()->json([
            'message' => 'The map is busy. Try again in a moment.',
        ], HttpResponse::HTTP_SERVICE_UNAVAILABLE);
    }
}
