import {
    type ExpressionSpecification,
    type GeoJSONSource,
    type Map as MapLibreMap,
    Marker as MapLibreMarker,
    type Marker,
} from 'maplibre-gl';

export type Coordinate = [number, number];

export type RoadSurface = 'paved' | 'gravel' | 'dirt' | 'unknown';

export type Turn =
    | 'left'
    | 'right'
    | 'slight_left'
    | 'slight_right'
    | 'sharp_left'
    | 'sharp_right'
    | 'u_turn'
    | 'straight';

export type StopKind = 'water' | 'toilet' | 'cafe';

export type Cue = {
    distance_metres: number;
    longitude: number;
    latitude: number;
    turn: Turn;
    street: string | null;
};

export type Stop = {
    distance_metres: number;
    longitude: number;
    latitude: number;
    kind: StopKind;
    name: string | null;
};

/**
 * On foot, the metres with street lights on the map, of the metres the map
 * server matched.
 */
export type StreetLights = { lit_metres: number; measured_metres: number };

/**
 * How a finished line climbs, what it runs on, where it turns, and where to
 * stop. The profile is pairs of metres from the start and height in metres.
 * Street lights come only on foot, and not on rides or older routes.
 */
export type RouteDetails = {
    profile: [number, number][];
    ascent_metres: number;
    descent_metres: number;
    surfaces: { surface: RoadSurface; metres: number }[];
    cues: Cue[];
    stops: Stop[];
    street_lights?: StreetLights | null;
};

/**
 * The details of a line in the planner, with about how long it takes at an
 * easy pace, in seconds. The time is null when the climb did not load.
 */
export type PlannedRouteDetails = RouteDetails & {
    moving_seconds?: number | null;
};

const isCount = (value: unknown): value is number =>
    typeof value === 'number' && Number.isFinite(value) && value >= 0;

/**
 * The street lights of a route, when they were read and make sense: some
 * metres matched, and no more lit than matched. Null otherwise.
 */
export function readStreetLights(details: RouteDetails): StreetLights | null {
    const lights: unknown = details.street_lights;

    if (typeof lights !== 'object' || lights === null) {
        return null;
    }

    const { lit_metres: lit, measured_metres: measured } = lights as Record<
        string,
        unknown
    >;

    return isCount(lit) && isCount(measured) && measured > 0 && lit <= measured
        ? { lit_metres: lit, measured_metres: measured }
        : null;
}

/**
 * About how long a route takes at an easy pace, in seconds, from an answer
 * that carries moving_seconds. Null when it is missing or not a time.
 */
export function readMovingSeconds(value: unknown): number | null {
    if (typeof value !== 'object' || value === null) {
        return null;
    }

    const seconds = (value as Record<string, unknown>).moving_seconds;

    return isCount(seconds) ? seconds : null;
}

/**
 * What the street-light line says: at least so many kilometres of the
 * route's, none on the map, or that they could not be checked.
 */
export type StreetLightsLine =
    | { kind: 'at_least'; lit: string; total: string }
    | { kind: 'none' }
    | { kind: 'unchecked' };

/**
 * The street-light line for a route of so many metres, rounded down to
 * 0.1 km. None only when most of the route was read; otherwise it could not
 * be checked. With nothing read, it says so only when Lit streets first was
 * chosen, and otherwise nothing.
 */
export function streetLightsLine(
    details: RouteDetails,
    totalMetres: number,
    litChosen: boolean,
): StreetLightsLine | null {
    const lights = readStreetLights(details);

    if (lights === null) {
        return litChosen ? { kind: 'unchecked' } : null;
    }

    const lit = Math.floor(Math.min(lights.lit_metres, totalMetres) / 100) / 10;

    if (lit >= 0.1) {
        return {
            kind: 'at_least',
            lit: lit.toFixed(1),
            total: (totalMetres / 1000).toFixed(1),
        };
    }

    return lights.measured_metres >= 0.8 * totalMetres
        ? { kind: 'none' }
        : { kind: 'unchecked' };
}

export const surfaceLabels: Record<RoadSurface, string> = {
    paved: 'Paved',
    gravel: 'Gravel',
    dirt: 'Dirt and trail',
    unknown: 'Not known',
};

export const surfaceColours: Record<RoadSurface, string> = {
    paved: '#5b6b73',
    gravel: '#b08d57',
    dirt: '#7a5a3a',
    unknown: '#c9ced1',
};

export const stopLabels: Record<StopKind, string> = {
    water: 'Water',
    toilet: 'Toilet',
    cafe: 'Café',
};

export const stopColours: Record<StopKind, string> = {
    water: '#1d4ed8',
    toilet: '#6d28d9',
    cafe: '#0f766e',
};

export const turnLabels: Record<Turn, string> = {
    left: 'Left',
    right: 'Right',
    slight_left: 'Bear left',
    slight_right: 'Bear right',
    sharp_left: 'Sharp left',
    sharp_right: 'Sharp right',
    u_turn: 'U-turn',
    straight: 'Roundabout',
};

/**
 * Steepness bands, by the rise over a short stretch. A descent reads as flat:
 * it is the climbs a rider wants to see coming.
 */
export const gradeBands = [
    { below: 3, colour: '#3f8f5f', label: 'Under 3%' },
    { below: 6, colour: '#c9a227', label: '3 to 6%' },
    { below: 9, colour: '#d97706', label: '6 to 9%' },
    { below: Number.POSITIVE_INFINITY, colour: '#b91c1c', label: '9% and up' },
] as const;

export function gradeColour(grade: number): string {
    for (const band of gradeBands) {
        if (grade < band.below) {
            return band.colour;
        }
    }

    return '#b91c1c';
}

function isNumberPair(value: unknown): value is [number, number] {
    return (
        Array.isArray(value) &&
        value.length === 2 &&
        typeof value[0] === 'number' &&
        typeof value[1] === 'number'
    );
}

export function isRouteDetails(value: unknown): value is RouteDetails {
    if (typeof value !== 'object' || value === null) {
        return false;
    }

    const record = value as Record<string, unknown>;

    return (
        Array.isArray(record.profile) &&
        record.profile.every(isNumberPair) &&
        typeof record.ascent_metres === 'number' &&
        typeof record.descent_metres === 'number' &&
        Array.isArray(record.surfaces) &&
        Array.isArray(record.cues) &&
        Array.isArray(record.stops)
    );
}

function csrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    const token = match?.[1];

    return token === undefined ? '' : decodeURIComponent(token);
}

/** The map server was busy: ask again after this many seconds. */
export type DetailsBusy = { busy: true; retryAfterSeconds: number };

/** How long to wait when a busy answer does not say. */
const BUSY_RETRY_SECONDS = 30;

/** The longest wait a busy answer is taken at: Traceway's rest from the map server. */
const BUSY_RETRY_MOST_SECONDS = 120;

export function isDetailsBusy(
    answer: PlannedRouteDetails | DetailsBusy | null,
): answer is DetailsBusy {
    return answer !== null && 'busy' in answer;
}

/** The seconds in a Retry-After header, kept between one second and Traceway's rest. */
function retryAfterSeconds(header: string | null): number {
    const seconds = header === null ? Number.NaN : Number(header);

    return Number.isFinite(seconds)
        ? Math.min(BUSY_RETRY_MOST_SECONDS, Math.max(1, Math.round(seconds)))
        : BUSY_RETRY_SECONDS;
}

/**
 * Asks the planner for the details of a finished line, with its time at an
 * easy pace (read it with readMovingSeconds). Busy, with how long to wait,
 * when the map server is busy for a moment. Null when they did not come for
 * another reason: the route still works without them.
 */
export async function askDetails(
    sport: string,
    coordinates: Coordinate[],
    signal: AbortSignal,
): Promise<PlannedRouteDetails | DetailsBusy | null> {
    const response = await fetch('/routes/details', {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': csrfToken(),
        },
        body: JSON.stringify({ sport, coordinates }),
        signal,
    });

    if (response.status === 503) {
        return {
            busy: true,
            retryAfterSeconds: retryAfterSeconds(
                response.headers.get('Retry-After'),
            ),
        };
    }

    if (!response.ok) {
        return null;
    }

    const body: unknown = await response.json();

    return isRouteDetails(body) ? body : null;
}

/**
 * The details of a finished line, asked once. Null when they did not come,
 * busy or not: the route still works without them.
 */
export async function fetchDetails(
    sport: string,
    coordinates: Coordinate[],
    signal: AbortSignal,
): Promise<PlannedRouteDetails | null> {
    const answer = await askDetails(sport, coordinates, signal);

    return isDetailsBusy(answer) ? null : answer;
}

function isStop(value: unknown): value is Stop {
    if (typeof value !== 'object' || value === null) {
        return false;
    }

    const record = value as Record<string, unknown>;

    return (
        typeof record.distance_metres === 'number' &&
        typeof record.longitude === 'number' &&
        typeof record.latitude === 'number' &&
        (record.kind === 'water' ||
            record.kind === 'toilet' ||
            record.kind === 'cafe')
    );
}

/**
 * Asks for water, toilets, and cafés along a finished line. They come
 * apart from the climb, since the map server can take longer to find them.
 * Null when it did not answer.
 */
export async function fetchStops(
    sport: string,
    coordinates: Coordinate[],
    signal: AbortSignal,
): Promise<Stop[] | null> {
    const response = await fetch('/routes/stops', {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': csrfToken(),
        },
        body: JSON.stringify({ sport, coordinates }),
        signal,
    });

    if (!response.ok) {
        return null;
    }

    const body: unknown = await response.json();
    const stops =
        typeof body === 'object' && body !== null && 'stops' in body
            ? body.stops
            : null;

    return Array.isArray(stops) && stops.every(isStop) ? stops : null;
}

/**
 * The height of the ground after so many metres, between the two samples
 * either side.
 */
export function elevationAt(
    profile: [number, number][],
    metres: number,
): number | null {
    const first = profile[0];
    const last = profile[profile.length - 1];

    if (first === undefined || last === undefined) {
        return null;
    }

    if (metres <= first[0]) {
        return first[1];
    }

    if (metres >= last[0]) {
        return last[1];
    }

    let low = 0;
    let high = profile.length - 1;

    while (high - low > 1) {
        const middle = Math.floor((low + high) / 2);

        if ((profile[middle]?.[0] ?? 0) <= metres) {
            low = middle;
        } else {
            high = middle;
        }
    }

    const from = profile[low] ?? first;
    const to = profile[high] ?? last;
    const span = to[0] - from[0];
    const share = span > 0 ? (metres - from[0]) / span : 0;

    return from[1] + (to[1] - from[1]) * share;
}

/**
 * The steepness of each stretch of the profile, as a percentage, over about
 * a hundred metres, so one noisy sample does not paint a wall.
 */
export function grades(
    profile: [number, number][],
): { from: number; to: number; grade: number }[] {
    const total = profile[profile.length - 1]?.[0] ?? 0;
    const stretch = Math.max(100, total / 300);
    const result: { from: number; to: number; grade: number }[] = [];

    for (let start = 0; start < total; start += stretch) {
        const end = Math.min(total, start + stretch);
        const rise =
            (elevationAt(profile, end) ?? 0) -
            (elevationAt(profile, start) ?? 0);
        result.push({
            from: start,
            to: end,
            grade: end > start ? (rise / (end - start)) * 100 : 0,
        });
    }

    return result;
}

function metresBetween(from: Coordinate, to: Coordinate): number {
    const radius = 6_371_000;
    const lat1 = (from[1] * Math.PI) / 180;
    const lat2 = (to[1] * Math.PI) / 180;
    const dLat = lat2 - lat1;
    const dLon = ((to[0] - from[0]) * Math.PI) / 180;
    const a =
        Math.sin(dLat / 2) ** 2 +
        Math.cos(lat1) * Math.cos(lat2) * Math.sin(dLon / 2) ** 2;

    return 2 * radius * Math.asin(Math.min(1, Math.sqrt(a)));
}

/**
 * The point on the line after so many metres.
 */
export function pointAlong(
    coordinates: Coordinate[],
    metres: number,
): Coordinate | null {
    let travelled = 0;

    for (let index = 1; index < coordinates.length; index++) {
        const from = coordinates[index - 1];
        const to = coordinates[index];

        if (from === undefined || to === undefined) {
            continue;
        }

        const hop = metresBetween(from, to);

        if (travelled + hop >= metres) {
            const share = hop > 0 ? (metres - travelled) / hop : 0;

            return [
                from[0] + (to[0] - from[0]) * share,
                from[1] + (to[1] - from[1]) * share,
            ];
        }

        travelled += hop;
    }

    return coordinates[coordinates.length - 1] ?? null;
}

function xml(value: string): string {
    return value
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;');
}

const stopSymbols: Record<StopKind, string> = {
    water: 'Drinking Water',
    toilet: 'Restroom',
    cafe: 'Restaurant',
};

/**
 * The track points of one line. With details, each has its height.
 */
export function gpxTrackPoints(
    coordinates: Coordinate[],
    details: RouteDetails | null,
): string {
    let travelled = 0;
    let previous: Coordinate | null = null;

    return coordinates
        .map((point) => {
            if (previous !== null) {
                travelled += metresBetween(previous, point);
            }

            previous = point;
            const height =
                details === null || details.profile.length === 0
                    ? null
                    : elevationAt(details.profile, travelled);

            return `<trkpt lat="${point[1]}" lon="${point[0]}">${height === null ? '' : `<ele>${Math.round(height * 10) / 10}</ele>`}</trkpt>`;
        })
        .join('');
}

/**
 * A waypoint for each stop on the line.
 */
export function gpxStopWaypoints(details: RouteDetails | null): string {
    return (details?.stops ?? [])
        .map(
            (stop) =>
                `<wpt lat="${stop.latitude}" lon="${stop.longitude}"><name>${xml(stop.name ?? stopLabels[stop.kind])}</name><sym>${stopSymbols[stop.kind]}</sym><type>${stop.kind}</type></wpt>`,
        )
        .join('');
}

/**
 * A GPX track for one line. With details, each point has its height and
 * each stop is a waypoint, as in the course files Traceway serves.
 */
export function routeGpx(
    name: string,
    coordinates: Coordinate[],
    details: RouteDetails | null,
): string {
    return `<?xml version="1.0" encoding="UTF-8"?><gpx version="1.1" creator="Traceway">${gpxStopWaypoints(details)}<trk><name>${xml(name)}</name><trkseg>${gpxTrackPoints(coordinates, details)}</trkseg></trk></gpx>`;
}

const detailSources = ['route-steepness', 'route-stops', 'route-hover'];

const stopKinds = Object.keys(stopColours) as StopKind[];

// A pin is 44 pixels at twice the density. Pins side by side in one pill sit
// this far apart, so each keeps its white edge.
const stopSize = 44;
const stopStep = 38;

/**
 * Every set of kinds that can share one spot, in the same order as the
 * pill draws them: one kind alone is a round pin.
 */
function stopKindSets(): StopKind[][] {
    return Array.from({ length: 2 ** stopKinds.length - 1 }, (_, index) =>
        stopKinds.filter((_, bit) => ((index + 1) >> bit) & 1),
    );
}

/**
 * One white pill with a pin for each kind of stop at one spot. A single
 * kind is a round pin.
 */
function stopIcon(kinds: StopKind[]): ImageData {
    const size = stopSize;
    const width = size + (kinds.length - 1) * stopStep;
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = size;
    const context = canvas.getContext('2d');

    if (context === null) {
        return new ImageData(width, size);
    }

    context.fillStyle = '#ffffff';
    context.beginPath();
    context.arc(size / 2, size / 2, size / 2 - 1, Math.PI / 2, Math.PI * 1.5);
    context.arc(
        width - size / 2,
        size / 2,
        size / 2 - 1,
        -Math.PI / 2,
        Math.PI / 2,
    );
    context.closePath();
    context.fill();

    kinds.forEach((kind, index) => {
        context.save();
        context.translate(index * stopStep, 0);
        drawStop(context, kind);
        context.restore();
    });

    return context.getImageData(0, 0, width, size);
}

/**
 * The coloured disc and white symbol of one kind of stop.
 */
function drawStop(context: CanvasRenderingContext2D, kind: StopKind): void {
    const size = stopSize;
    context.fillStyle = stopColours[kind];
    context.beginPath();
    context.arc(size / 2, size / 2, size / 2 - 5, 0, Math.PI * 2);
    context.fill();
    context.fillStyle = '#ffffff';
    context.strokeStyle = '#ffffff';
    context.lineWidth = 2.5;

    if (kind === 'water') {
        context.beginPath();
        context.moveTo(22, 11);
        context.bezierCurveTo(22, 11, 13, 21, 13, 26);
        context.arc(22, 26, 9, Math.PI, 0, true);
        context.bezierCurveTo(31, 21, 22, 11, 22, 11);
        context.fill();
    } else if (kind === 'cafe') {
        context.fillRect(12, 17, 15, 12);
        context.beginPath();
        context.arc(29, 23, 4, -Math.PI / 2, Math.PI / 2);
        context.stroke();
        context.fillRect(11, 31, 18, 2.5);
    } else {
        context.font = 'bold 15px system-ui, sans-serif';
        context.textAlign = 'center';
        context.textBaseline = 'middle';
        context.fillText('WC', size / 2, size / 2 + 1);
    }
}

/**
 * Adds the steepness line, the stop pins, and the dot that follows the
 * profile chart. They sit above the route so a stop is never hidden by it.
 */
export function addDetailLayers(map: MapLibreMap): void {
    if (map.getSource('route-steepness') === undefined) {
        map.addSource('route-steepness', {
            type: 'geojson',
            lineMetrics: true,
            data: {
                type: 'Feature',
                properties: {},
                geometry: { type: 'LineString', coordinates: [] },
            },
        });
    }

    if (map.getLayer('route-steepness') === undefined) {
        map.addLayer(
            {
                id: 'route-steepness',
                type: 'line',
                source: 'route-steepness',
                layout: {
                    'line-cap': 'round',
                    'line-join': 'round',
                    visibility: 'none',
                },
                paint: { 'line-width': 6, 'line-color': '#3f8f5f' },
            },
            map.getLayer('route-arrows') === undefined
                ? undefined
                : 'route-arrows',
        );
    }

    for (const kinds of stopKindSets()) {
        const id = `stops-${kinds.join('-')}`;

        if (!map.hasImage(id)) {
            map.addImage(id, stopIcon(kinds), { pixelRatio: 2 });
        }
    }

    // Stops within a pin's width of each other on screen join into one pill
    // with a pin for each kind. A café with a tap outside is one pill, not a
    // café hiding the water. Zoomed out, stops a few hundred metres apart
    // join too, and the pill sits between them; they part as the map zooms
    // in. Two stops of one kind show one pin.
    if (map.getSource('route-stops') === undefined) {
        map.addSource('route-stops', {
            type: 'geojson',
            data: { type: 'FeatureCollection', features: [] },
            cluster: true,
            clusterRadius: 22,
            maxzoom: 24,
            clusterMaxZoom: 23,
            clusterProperties: Object.fromEntries(
                stopKinds.map((kind) => [kind, ['max', ['get', kind]]]),
            ),
        });
    }

    if (map.getLayer('route-stops') === undefined) {
        map.addLayer({
            id: 'route-stops',
            type: 'symbol',
            source: 'route-stops',
            layout: {
                'icon-image': [
                    'concat',
                    'stops',
                    ...stopKinds.map(
                        (kind): ExpressionSpecification => [
                            'case',
                            ['==', ['get', kind], 1],
                            `-${kind}`,
                            '',
                        ],
                    ),
                ],
                'icon-allow-overlap': true,
                'icon-size': [
                    'interpolate',
                    ['linear'],
                    ['zoom'],
                    9,
                    0.7,
                    14,
                    1,
                ],
            },
        });
    }

    if (map.getSource('route-hover') === undefined) {
        map.addSource('route-hover', {
            type: 'geojson',
            data: { type: 'FeatureCollection', features: [] },
        });
    }

    // The dot that follows the chart sits under the stop icons, so pointing
    // at the chart never hides one.
    if (map.getLayer('route-hover') === undefined) {
        map.addLayer(
            {
                id: 'route-hover',
                type: 'circle',
                source: 'route-hover',
                paint: {
                    'circle-radius': 7,
                    'circle-color': '#16303a',
                    'circle-stroke-color': '#ffffff',
                    'circle-stroke-width': 3,
                },
            },
            'route-stops',
        );
    }
}

/**
 * The line-progress colour stops for a line painted by steepness. Stretches
 * of one colour join, so a long flat road is one stop, not hundreds. A step
 * needs at least one stop, so a line of one colour ends on that colour.
 */
function steepnessPaint(profile: [number, number][]): ExpressionSpecification {
    const stretches = grades(profile);
    const total = profile[profile.length - 1]?.[0] ?? 0;
    const first = stretches[0];

    if (first === undefined || total <= 0) {
        const flat = gradeBands[0].colour;

        return ['step', ['line-progress'], flat, 1, flat];
    }

    const expression: unknown[] = [
        'step',
        ['line-progress'],
        gradeColour(first.grade),
    ];
    let current = gradeColour(first.grade);
    let lastStop = 0;

    for (const stretch of stretches.slice(1)) {
        const colour = gradeColour(stretch.grade);
        const progress = stretch.from / total;

        if (colour !== current && progress > lastStop) {
            expression.push(progress, colour);
            current = colour;
            lastStop = progress;
        }
    }

    if (lastStop === 0) {
        expression.push(1, current);
    }

    return expression as ExpressionSpecification;
}

/**
 * Shows the details of the line on the map: its stops, and its steepness
 * when the rider asks for it. Without details, the layers are empty.
 */
export function syncDetailLayers(
    map: MapLibreMap,
    coordinates: Coordinate[],
    details: RouteDetails | null,
    steepness: boolean,
): void {
    if (detailSources.some((id) => map.getSource(id) === undefined)) {
        return;
    }

    const showSteepness =
        steepness && details !== null && details.profile.length > 1;

    (map.getSource('route-steepness') as GeoJSONSource).setData({
        type: 'Feature',
        properties: {},
        geometry: {
            type: 'LineString',
            coordinates: showSteepness ? coordinates : [],
        },
    });
    map.setLayoutProperty(
        'route-steepness',
        'visibility',
        showSteepness ? 'visible' : 'none',
    );

    if (showSteepness) {
        map.setPaintProperty(
            'route-steepness',
            'line-gradient',
            steepnessPaint(details.profile),
        );
    }

    const stops = details?.stops ?? [];
    shownStops.set(map, stops);

    // Each stop says which kinds it holds, as a pill of joined stops does, so
    // one icon expression draws both.
    (map.getSource('route-stops') as GeoJSONSource).setData({
        type: 'FeatureCollection',
        features: stops.map((stop) => ({
            type: 'Feature' as const,
            properties: Object.fromEntries(
                stopKinds.map((kind) => [kind, kind === stop.kind ? 1 : 0]),
            ),
            geometry: {
                type: 'Point' as const,
                coordinates: [stop.longitude, stop.latitude],
            },
        })),
    });
}

/**
 * Moves the dot that marks where the rider is looking on the profile, or
 * hides it.
 */
export function syncHoverPoint(
    map: MapLibreMap,
    point: Coordinate | null,
): void {
    const source = map.getSource('route-hover');

    if (source === undefined || source.type !== 'geojson') {
        return;
    }

    (source as GeoJSONSource).setData({
        type: 'FeatureCollection',
        features:
            point === null
                ? []
                : [
                      {
                          type: 'Feature',
                          properties: {},
                          geometry: { type: 'Point', coordinates: point },
                      },
                  ],
    });
}

const shownStops = new WeakMap<MapLibreMap, Stop[]>();
const chosenMarkers = new WeakMap<MapLibreMap, Marker>();
const chosenPoints = new WeakMap<MapLibreMap, Coordinate>();
const fittedMaps = new WeakSet<MapLibreMap>();

/**
 * Marks the stop or turn the rider chose with a ring that pulses around it.
 * The middle stays open, so the stop's own icon shows through. Null takes
 * the ring away.
 */
export function markChosen(map: MapLibreMap, point: Coordinate | null): void {
    const marker = chosenMarkers.get(map);

    if (point === null) {
        marker?.remove();
        chosenMarkers.delete(map);
        chosenPoints.delete(map);

        return;
    }

    chosenPoints.set(map, point);

    if (!fittedMaps.has(map)) {
        fittedMaps.add(map);
        map.on('idle', () => fitChosen(map));
    }

    if (marker !== undefined) {
        marker.setLngLat(point);
        fitChosen(map);

        return;
    }

    const element = document.createElement('div');
    element.className = 'tw-chosen';
    element.setAttribute('aria-hidden', 'true');
    chosenMarkers.set(
        map,
        new MapLibreMarker({ element }).setLngLat(point).addTo(map),
    );
    fitChosen(map);
}

/**
 * Fits the ring to what the chosen stop is drawn as. Stops that share a
 * spot are one pill, so the ring goes round the whole pill, not through it.
 * A turn keeps a round ring on its own spot.
 */
function fitChosen(map: MapLibreMap): void {
    const marker = chosenMarkers.get(map);
    const point = chosenPoints.get(map);

    if (marker === undefined || point === undefined) {
        return;
    }

    const isStop = (shownStops.get(map) ?? []).some(
        (stop) => stop.longitude === point[0] && stop.latitude === point[1],
    );
    const at = map.project(point);
    const reach = 24;
    let drawnAt: Coordinate = point;
    let pins = 1;
    let nearest = reach;

    const drawn =
        isStop && map.getLayer('route-stops') !== undefined
            ? map.queryRenderedFeatures(
                  [
                      [at.x - reach, at.y - reach],
                      [at.x + reach, at.y + reach],
                  ],
                  { layers: ['route-stops'] },
              )
            : [];

    for (const feature of drawn) {
        const [longitude, latitude] =
            feature.geometry.type === 'Point'
                ? feature.geometry.coordinates
                : [];

        if (longitude === undefined || latitude === undefined) {
            continue;
        }

        const spot = map.project([longitude, latitude]);
        const distance = Math.hypot(spot.x - at.x, spot.y - at.y);

        if (distance <= nearest) {
            nearest = distance;
            drawnAt = [longitude, latitude];
            pins = Math.max(
                1,
                stopKinds.filter((kind) => feature.properties[kind] === 1)
                    .length,
            );
        }
    }

    marker.setLngLat(drawnAt);
    marker.getElement().style.setProperty('--pins', String(pins));
}
