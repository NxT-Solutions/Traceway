<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Routing\Details\RouteDetailsSource;
use App\Domain\Routing\LineDistance;
use App\Domain\Routing\MovingTime;
use App\Http\Requests\RouteDetailsRequest;
use App\Http\Responses\PlannedRouteDetailsResponse;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes\JsonContent;
use OpenApi\Attributes\Post;
use OpenApi\Attributes\RequestBody;
use OpenApi\Attributes\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

class RouteDetailsController extends Controller
{
    #[Post(
        path: '/routes/details',
        operationId: 'routeDetails',
        description: 'Stops come from POST /routes/stops, since they can take longer.',
        summary: 'Read the climb, surfaces, and turns of a finished line',
        security: [['session' => []]],
        tags: ['Routes'],
    )]
    #[RequestBody(
        ref: '#/components/requestBodies/RouteDetailsRequest',
        description: 'A finished line to describe.',
        required: true,
    )]
    #[Response(
        response: HttpResponse::HTTP_OK,
        description: 'The details of the line, with how long it takes.',
        content: new JsonContent(ref: '#/components/schemas/PlannedRouteDetails'),
    )]
    #[Response(
        response: HttpResponse::HTTP_UNAUTHORIZED,
        description: 'No signed-in person.',
        content: new JsonContent(ref: '#/components/schemas/Error'),
    )]
    #[Response(
        response: HttpResponse::HTTP_UNPROCESSABLE_ENTITY,
        description: 'The line is not valid.',
        content: new JsonContent(ref: '#/components/schemas/Error'),
    )]
    #[Response(
        response: HttpResponse::HTTP_BAD_GATEWAY,
        description: 'The map server did not answer.',
        content: new JsonContent(ref: '#/components/schemas/Error'),
    )]
    public function __invoke(RouteDetailsRequest $routeDetailsRequest, RouteDetailsSource $routeDetailsSource): JsonResponse
    {
        $sport = $routeDetailsRequest->sport();
        $coordinates = $routeDetailsRequest->coordinates();

        try {
            $routeDetails = $routeDetailsSource->road($sport, $coordinates);
        } catch (Throwable $throwable) {
            report($throwable);

            return response()->json([
                'message' => 'The climb and the turns did not load. The route still works.',
            ], 502);
        }

        // The time waits for the heights: without them the climb is unknown, not flat.
        $movingSeconds = $routeDetails->hasClimb()
            ? MovingTime::seconds($sport, (int) round(LineDistance::of($coordinates)->totalMetres()), $routeDetails->ascentMetres)
            : null;

        return response()->json(new PlannedRouteDetailsResponse($routeDetails, $movingSeconds)->toArray());
    }
}
