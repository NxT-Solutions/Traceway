import { Moon, Sunset } from 'lucide-react';
import { useMemo, useRef } from 'react';
import { useClock } from '@/hooks/use-clock';
import {
    type Coordinate,
    clock,
    daylight,
    duration,
    inTheDark,
    type SunFact,
    type Verdict,
} from '@/lib/daylight';

type Reading = { sun: SunFact; verdict: Verdict };

/** The sun alone, when there is no verdict to give. */
function sunText(sun: SunFact, timeZone: string | undefined): string {
    switch (sun.kind) {
        case 'sunset':
            return `Sunset is at ${clock(sun.at, timeZone)}.`;
        case 'sun_down':
            return sun.sunrise === null
                ? 'The sun is down.'
                : `The sun is down. Sunrise is at ${clock(sun.sunrise, timeZone)}.`;
        case 'polar_day':
            return 'The sun does not set here today.';
        case 'polar_night':
            return 'The sun does not rise here today.';
    }
}

/**
 * The verdict as one sentence or two, always with the sun's time. A route that ends away from its start is "there"
 * rather than "back", and a bike that ends near or after dark is told to take its lights.
 */
function verdictText(
    reading: Reading,
    endsAway: boolean,
    onFoot: boolean,
    timeZone: string | undefined,
): string {
    const { sun, verdict } = reading;
    const at = (ms: number) => clock(ms, timeZone);
    const youAre = endsAway ? 'you are there' : 'you are back';
    const toBe = endsAway ? 'to get there' : 'to be back';
    const lights = onFoot ? '' : ', so take your lights';

    switch (verdict.kind) {
        case 'none':
            return sunText(sun, timeZone);
        case 'daylight':
            return `Start by ${at(verdict.startBy)} ${toBe} before sunset at ${at(verdict.sunset)}.`;
        case 'close':
            return `Start now and ${youAre} about ${at(verdict.finish)}, just before sunset at ${at(verdict.sunset)}${lights}.`;
        case 'as_it_gets_dark':
            return `Sunset is at ${at(verdict.sunset)}. Start now and ${youAre} about ${at(verdict.finish)}, as it gets dark${lights}.`;
        case 'after_dark':
            return `Sunset is at ${at(verdict.sunset)}. Start now and ${youAre} about ${at(verdict.finish)}, after dark${lights}.`;
        case 'sun_down':
            return `The sun is down. ${verdict.tomorrow ? 'Tomorrow, start' : 'Start'} between ${at(verdict.from)} and ${at(verdict.startBy)} ${toBe} in daylight.`;
        case 'longer_than_daylight':
            return sun.kind === 'sunset'
                ? `Sunset is at ${at(sun.at)}. This route takes longer than the daylight today.`
                : `The sun is down. This route takes longer than the daylight ${verdict.tomorrow ? 'tomorrow' : 'today'}.`;
    }
}

/**
 * About how long a route takes at an easy pace, and whether a start now ends in daylight. The time comes with the
 * climb, so it waits for the details; the sun needs only the place and the clock, which it reads again once a
 * minute. On foot, when the route ends in the dark, a nudge offers Lit streets first. It has no live region, so the
 * minute's tick is never read out. Choosing Lit streets first takes the nudge away, so focus stays on the block.
 */
export function DaylightLine({
    at,
    movingSeconds,
    time,
    endsAway,
    onFoot,
    sunOnly = false,
    hydrated = true,
    onUseLit,
    busy = false,
}: {
    /** Where the sun is read, as [longitude, latitude]: a line's last point, or a multisport plan's start. */
    at: Coordinate;
    /** About how long the route takes at an easy pace, in seconds, with the climbs and no stops. */
    movingSeconds: number | null;
    /** Whether the time is still coming with the climb, waits on a busy map, has come, or did not come. */
    time: 'loading' | 'waiting' | 'ready' | 'failed';
    /** The route ends more than 300 m from its start. */
    endsAway: boolean;
    /** A run, trail run, walk, or hike. */
    onFoot: boolean;
    /** Only the sun, with no time or verdict: a multisport plan. */
    sunOnly?: boolean;
    /** False while a page the server drew is taken over: the sun waits for the device's clock and zone. */
    hydrated?: boolean;
    /** Asks for Lit streets first. Without it, there is no nudge. */
    onUseLit?: () => void;
    /** A route is being drawn, so the nudge's button waits. */
    busy?: boolean;
}) {
    const { now, timeZone } = useClock();
    const section = useRef<HTMLElement>(null);
    const [longitude, latitude] = at;
    const seconds =
        time === 'ready' && movingSeconds !== null ? movingSeconds : null;
    const reading = useMemo(
        () =>
            hydrated
                ? daylight({
                      now,
                      at: [longitude, latitude],
                      movingSeconds: sunOnly ? null : seconds,
                      timeZone,
                  })
                : null,
        [hydrated, now, longitude, latitude, sunOnly, seconds, timeZone],
    );

    const timeLine = sunOnly
        ? null
        : seconds !== null
          ? `About ${duration(seconds)} at an easy pace, plus stops.`
          : time === 'loading'
            ? null
            : time === 'waiting'
              ? 'The map is busy, so the climb and the time come a little later.'
              : 'The climb did not load, so there is no time for this route.';
    const dark = reading !== null && inTheDark(reading);
    const Icon =
        reading?.sun.kind === 'sun_down' || reading?.sun.kind === 'polar_night'
            ? Moon
            : Sunset;

    return (
        <section
            ref={section}
            tabIndex={-1}
            className="tw-daylight"
            aria-label="Daylight"
        >
            {timeLine === null ? null : <p className="time">{timeLine}</p>}
            {reading === null ? (
                // Room for what comes: the sun alone takes one line, a verdict two.
                <p
                    className={
                        sunOnly || seconds === null
                            ? 'tw-daylight-wait short'
                            : 'tw-daylight-wait'
                    }
                    aria-hidden="true"
                />
            ) : (
                <p className={dark ? 'warn' : undefined}>
                    <Icon size={16} aria-hidden="true" />
                    {verdictText(reading, endsAway, onFoot, timeZone)}
                </p>
            )}
            {onUseLit !== undefined && onFoot && !sunOnly && dark ? (
                <div className="nudge">
                    <p className="small">
                        Out after dark? Lit streets first keeps to streets with
                        street lights on the map.
                    </p>
                    <button
                        type="button"
                        className="outline"
                        disabled={busy}
                        onClick={() => {
                            onUseLit();
                            // The nudge goes once Lit streets first is chosen, and its button with it.
                            section.current?.focus();
                        }}
                    >
                        Use lit streets first
                    </button>
                </div>
            ) : null}
        </section>
    );
}
