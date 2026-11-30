import { metresBetween } from '@/lib/route-arrows';
import type { Coordinate } from '@/lib/route-details';

export type { Coordinate };

/**
 * How far apart a line's first and last points are before it counts as ending somewhere else: it then says
 * "there" rather than "back". The same as Shape::ONE_WAY_GAP_METRES in app/Domain/Routing/Shape.php.
 */
export const oneWayGapMetres = 300;

const second = 1000;
const minute = 60 * second;
const fiveMinutes = 5 * minute;

/**
 * The local solar day of an instant at a longitude, as whole days since 1970-01-01: the calendar day the sun keeps
 * there, which can differ from the day on the clock by an hour or so either way.
 */
export function solarDay(atMs: number, longitude: number): number {
    return Math.floor((atMs / 1000 + longitude * 240) / 86_400);
}

/**
 * One day's sun at a place. Sunrise and sunset are when the sun's upper edge crosses the horizon, with the air's
 * bending counted; dusk is the end of civil twilight, with the sun 6° down, and null on a white night that never
 * gets that dark. Times are epoch milliseconds.
 */
export type SunDay =
    | { kind: 'day'; sunrise: number; sunset: number; dusk: number | null }
    | { kind: 'polar_day' }
    | { kind: 'polar_night' };

const degrees = 180 / Math.PI;
const radians = Math.PI / 180;
const oneOver360 = 1 / 360;

const sind = (x: number) => Math.sin(x * radians);
const cosd = (x: number) => Math.cos(x * radians);
const atan2d = (y: number, x: number) => degrees * Math.atan2(y, x);
const acosd = (x: number) => degrees * Math.acos(x);
/** An angle reduced to 0..360. */
const revolution = (x: number) => x - 360 * Math.floor(x * oneOver360);
/** An angle reduced to -180..180. */
const rev180 = (x: number) => x - 360 * Math.floor(x * oneOver360 + 0.5);

/**
 * When the sun crosses an altitude on a day: rise and set as epoch seconds, or whether it stays below (-1) or
 * above (1) it all day. A line-by-line port of timelib_astro_rise_set_altitude (timelib's astro.c, after Paul
 * Schlyter's sunriset.c), which PHP's date_sun_info() uses, so the planner and the server read the same minute,
 * except for the sun's noon near the date line, where timelib's is a day off.
 */
function riseAndSet(
    day: number,
    latitude: number,
    longitude: number,
    altitude: number,
    upperLimb: boolean,
): { rise: number; set: number } | -1 | 1 {
    const midnight = day * 86_400;
    // timelib_ts_to_j2000(00:00 UTC) + 2 - lon / 360
    const d = midnight / 86_400 + 2440587.5 - 2451545 + 2 - longitude / 360;

    // astro_GMST0(d) + 180 + lon
    const sidtime = revolution(
        revolution(180 + 356.047 + 282.9404 + (0.9856002585 + 4.70935e-5) * d) +
            180 +
            longitude,
    );

    // astro_sunpos(d)
    const meanAnomaly = revolution(356.047 + 0.9856002585 * d);
    const perihelion = 282.9404 + 4.70935e-5 * d;
    const eccentricity = 0.016709 - 1.151e-9 * d;
    const eccentricAnomaly =
        meanAnomaly +
        eccentricity *
            degrees *
            sind(meanAnomaly) *
            (1 + eccentricity * cosd(meanAnomaly));
    const ox = cosd(eccentricAnomaly) - eccentricity;
    const oy =
        Math.sqrt(1 - eccentricity * eccentricity) * sind(eccentricAnomaly);
    const distance = Math.sqrt(ox * ox + oy * oy);
    let sunLongitude = atan2d(oy, ox) + perihelion;

    if (sunLongitude >= 360) {
        sunLongitude -= 360;
    }

    // astro_sun_RA_dec(d)
    const ex = distance * cosd(sunLongitude);
    const ey = distance * sind(sunLongitude);
    const obliquity = 23.4393 - 3.563e-7 * d;
    const ez = ey * sind(obliquity);
    const ny = ey * cosd(obliquity);
    const rightAscension = atan2d(ny, ex);
    const declination = atan2d(ez, Math.sqrt(ex * ex + ny * ny));

    // timelib has 12 - rev180(sidtime - RA) / 15. Where the longitude and the equation of time pass ±180°, that
    // wraps, and the sun's noon lands a whole day off. Reducing the hour angle without the longitude keeps the
    // noon on this day, and gives the same second everywhere else.
    const tsouth =
        12 - (longitude + rev180(sidtime - rightAscension - longitude)) / 15;
    const target = upperLimb ? altitude - 0.2666 / distance : altitude;
    const cost =
        (sind(target) - sind(latitude) * sind(declination)) /
        (cosd(latitude) * cosd(declination));

    if (cost >= 1) {
        return -1;
    }

    if (cost <= -1) {
        return 1;
    }

    const arc = acosd(cost) / 15;

    // C stores the double in a 64-bit integer, which drops the fraction.
    return {
        rise: Math.trunc((tsouth - arc) * 3600 + midnight),
        set: Math.trunc((tsouth + arc) * 3600 + midnight),
    };
}

/**
 * Sunrise, sunset and dusk on a day (whole days since 1970-01-01, as solarDay gives) at a place, exactly as PHP's
 * date_sun_info() gives them for that date: sunrise and sunset at 35′ below the horizon less the sun's radius,
 * dusk at 6° below with no radius. A day the sun never rises is a polar night; one it never sets, a polar day.
 * The exception is near the date line, such as Fiji or the east coast of New Zealand in spring, where PHP is a day
 * off: this gives that day's own sun.
 */
export function sunDay(
    day: number,
    latitude: number,
    longitude: number,
): SunDay {
    const sun = riseAndSet(day, latitude, longitude, -35 / 60, true);

    if (sun === -1) {
        return { kind: 'polar_night' };
    }

    if (sun === 1) {
        return { kind: 'polar_day' };
    }

    const twilight = riseAndSet(day, latitude, longitude, -6, false);

    return {
        kind: 'day',
        sunrise: sun.rise * second,
        sunset: sun.set * second,
        dusk: typeof twilight === 'object' ? twilight.set * second : null,
    };
}

/** What the sun is doing now: setting later today, down (with the next sunrise), or not setting or rising today. */
export type SunFact =
    | { kind: 'sunset'; at: number }
    | { kind: 'sun_down'; sunrise: number | null }
    | { kind: 'polar_day' }
    | { kind: 'polar_night' };

/**
 * Whether a route started now ends in daylight. Before sunset: the latest start (daylight), or the finish just
 * before sunset (close), after sunset but before dusk (as_it_gets_dark), or after dusk (after_dark). Once the sun is
 * down: the window to start in the next daylight. None when there is no time, or the next day has no sunrise.
 */
export type Verdict =
    | { kind: 'none' }
    | { kind: 'daylight'; startBy: number; sunset: number }
    | { kind: 'close'; finish: number; sunset: number }
    | { kind: 'as_it_gets_dark'; finish: number; sunset: number }
    | { kind: 'after_dark'; finish: number; sunset: number }
    | { kind: 'sun_down'; from: number; startBy: number; tomorrow: boolean }
    | { kind: 'longer_than_daylight'; tomorrow: boolean };

const up5 = (ms: number) => Math.ceil(ms / fiveMinutes) * fiveMinutes;
const down5 = (ms: number) => Math.floor(ms / fiveMinutes) * fiveMinutes;

const formatters = new Map<string, Intl.DateTimeFormat>();

function makeFormatter(
    kind: 'date' | 'clock',
    timeZone: string | undefined,
): Intl.DateTimeFormat {
    return kind === 'date'
        ? new Intl.DateTimeFormat('en-CA', {
              year: 'numeric',
              month: '2-digit',
              day: '2-digit',
              timeZone,
          })
        : new Intl.DateTimeFormat('en-GB', {
              hour: '2-digit',
              minute: '2-digit',
              hourCycle: 'h23',
              timeZone,
          });
}

/**
 * A formatter for a kind and a zone. One for a named zone is made once, since the line is drawn again on every
 * change in the planner. One for the device's zone is made each time: a formatter keeps the zone it was made in,
 * and a phone that travels with the page open changes zone.
 */
function formatter(
    kind: 'date' | 'clock',
    timeZone: string | undefined,
): Intl.DateTimeFormat {
    if (timeZone === undefined) {
        return makeFormatter(kind, undefined);
    }

    const key = `${kind} ${timeZone}`;
    let made = formatters.get(key);

    if (made === undefined) {
        made = makeFormatter(kind, timeZone);
        formatters.set(key, made);
    }

    return made;
}

/** The calendar date of an instant in a time zone, as YYYY-MM-DD. */
function calendarDate(ms: number, timeZone: string | undefined): string {
    return formatter('date', timeZone).format(ms);
}

/**
 * The sun at a place now, and whether a route of so many seconds started now ends in daylight. The time rounds up
 * to 5 minutes, and so does the finish; a latest start rounds down to 5 minutes. A finish within 20 minutes of
 * sunset, or 15% of the time when that is longer, is just before sunset. "Tomorrow" compares calendar dates in the
 * clock's zone (the device's own when none is given); the verdict itself compares instants.
 */
export function daylight(input: {
    now: number;
    at: Coordinate;
    movingSeconds: number | null;
    timeZone?: string;
}): { sun: SunFact; verdict: Verdict } {
    const { now, at, movingSeconds, timeZone } = input;
    const [longitude, latitude] = at;
    const day = solarDay(now, longitude);
    const today = sunDay(day, latitude, longitude);

    if (today.kind !== 'day') {
        return { sun: { kind: today.kind }, verdict: { kind: 'none' } };
    }

    const sunUp = today.sunrise <= now && now < today.sunset;
    const next =
        now < today.sunrise ? today : sunDay(day + 1, latitude, longitude);
    const sun: SunFact = sunUp
        ? { kind: 'sunset', at: today.sunset }
        : {
              kind: 'sun_down',
              sunrise: next.kind === 'day' ? next.sunrise : null,
          };

    if (movingSeconds === null) {
        return { sun, verdict: { kind: 'none' } };
    }

    const moving = Math.max(
        fiveMinutes,
        Math.ceil((movingSeconds * second) / fiveMinutes) * fiveMinutes,
    );

    if (sunUp) {
        if (moving > today.sunset - today.sunrise) {
            return {
                sun,
                verdict: { kind: 'longer_than_daylight', tomorrow: false },
            };
        }

        const finish = up5(now + moving);
        const margin = Math.max(20 * minute, 0.15 * moving);
        const sunset = today.sunset;

        if (finish <= sunset - margin) {
            return {
                sun,
                verdict: {
                    kind: 'daylight',
                    startBy: down5(sunset - moving),
                    sunset,
                },
            };
        }

        if (finish <= sunset) {
            return { sun, verdict: { kind: 'close', finish, sunset } };
        }

        if (today.dusk === null || finish <= today.dusk) {
            return {
                sun,
                verdict: { kind: 'as_it_gets_dark', finish, sunset },
            };
        }

        return { sun, verdict: { kind: 'after_dark', finish, sunset } };
    }

    if (next.kind !== 'day') {
        return { sun, verdict: { kind: 'none' } };
    }

    const tomorrow =
        calendarDate(next.sunrise, timeZone) !== calendarDate(now, timeZone);

    // The latest start rounds down, so a time that only just fits the daylight can have no start left after sunrise.
    const startBy = down5(next.sunset - moving);

    if (startBy < next.sunrise) {
        return { sun, verdict: { kind: 'longer_than_daylight', tomorrow } };
    }

    return {
        sun,
        verdict: { kind: 'sun_down', from: next.sunrise, startBy, tomorrow },
    };
}

/**
 * Whether the route ends in the dark, or near it: back just before sunset or later, the sun already down, a route
 * longer than the daylight, or a day the sun does not rise. A run then gets the nudge to Lit streets first.
 */
export function inTheDark(result: { sun: SunFact; verdict: Verdict }): boolean {
    switch (result.verdict.kind) {
        case 'close':
        case 'as_it_gets_dark':
        case 'after_dark':
        case 'sun_down':
        case 'longer_than_daylight':
            return true;
        default:
            return result.sun.kind === 'polar_night';
    }
}

/** Whether a line ends more than oneWayGapMetres from where it starts, so it gets "there" rather than "back". */
export function endsAway(line: Coordinate[]): boolean {
    const first = line[0];
    const last = line.at(-1);

    return (
        first !== undefined &&
        last !== undefined &&
        metresBetween(first, last) > oneWayGapMetres
    );
}

const footSports = new Set(['run', 'trail_run', 'walk', 'hike']);

/** A run, trail run, walk, or hike: the sports on foot, which Lit streets first and the street-light line are for. */
export function isFootSport(sport: string): boolean {
    return footSports.has(sport);
}

/** A time in plain words, rounded up to 5 minutes and at least 5: '45 min', '2 h' or '1 h 20 min'. */
export function duration(seconds: number): string {
    const minutes = Math.max(5, Math.ceil(seconds / 300) * 5);
    const hours = Math.floor(minutes / 60);
    const rest = minutes % 60;

    if (hours === 0) {
        return `${rest} min`;
    }

    return rest === 0 ? `${hours} h` : `${hours} h ${rest} min`;
}

/** A time of day on the 24-hour clock, such as '08:20', in a time zone (the device's own when none is given). */
export function clock(ms: number, timeZone?: string): string {
    return formatter('clock', timeZone).format(ms);
}
