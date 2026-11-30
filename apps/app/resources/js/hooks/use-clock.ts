import { createContext, useContext, useEffect, useState } from 'react';

/** Where the time now comes from, and the zone times are shown in. */
export type Clock = { now: () => Date; timeZone?: string };

/**
 * The time now and the zone to show times in: the device's own by default. Storybook pins both, so a story reads
 * the same minute in every run (parameters.clock in .storybook/preview.tsx).
 */
export const ClockContext = createContext<Clock>({ now: () => new Date() });

/**
 * The time now, as epoch milliseconds, read again every minute and whenever the page comes back into view, and
 * the zone to show it in (undefined is the device's own).
 */
export function useClock(everyMs = 60_000): {
    now: number;
    timeZone: string | undefined;
} {
    const clock = useContext(ClockContext);
    const [now, setNow] = useState(() => clock.now().getTime());

    useEffect(() => {
        const read = () => setNow(clock.now().getTime());
        const whenVisible = () => {
            if (document.visibilityState === 'visible') {
                read();
            }
        };

        read();
        const timer = window.setInterval(read, everyMs);
        document.addEventListener('visibilitychange', whenVisible);

        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', whenVisible);
        };
    }, [clock, everyMs]);

    return { now, timeZone: clock.timeZone };
}
