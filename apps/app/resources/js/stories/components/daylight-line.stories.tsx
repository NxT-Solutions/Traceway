import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, fn, within } from 'storybook/test';
import { DaylightLine } from '@/components/daylight-line';
import type { Coordinate } from '@/lib/daylight';
import { PlannerScene } from '../support/planner-scene';

/** The Grote Markt in Brussels, where the loop starts and ends. */
const brussels: Coordinate = [4.3517, 50.8503];
/** Five kilometres east of it, where a one-way run ends. */
const fiveKilometresEast: Coordinate = [4.4227, 50.8503];
/** Tromsø, well north of the Arctic Circle. */
const tromso: Coordinate = [18.9553, 69.6492];
/** Suva, in Fiji, close to the date line. */
const suva: Coordinate = [178.4419, -18.1416];

/** The time a story reads as now, in the zone its times are shown in. */
function clockAt(now: string, timeZone = 'Europe/Brussels') {
    return { clock: { now, timeZone } };
}

/** Matches the whole text of a line, not a part of it. */
function exactly(text: string): RegExp {
    return new RegExp(`^${text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}$`);
}

/** The block's own lines, in order: the time, then the sun. The nudge's line is not one of them. */
function lines(canvasElement: HTMLElement): HTMLElement[] {
    const section = within(canvasElement).getByRole('region', {
        name: 'Daylight',
    });

    return Array.from(section.querySelectorAll<HTMLElement>(':scope > p'));
}

/** Checks that the block says exactly these lines, and nothing else. */
async function expectLines(canvasElement: HTMLElement, expected: string[]) {
    const found = lines(canvasElement);

    await expect(found).toHaveLength(expected.length);

    for (const [index, text] of expected.entries()) {
        await expect(found[index]).toHaveTextContent(exactly(text));
    }
}

/** How tall the empty line that keeps the sun's room is, in lines of the block's text. */
function waitLines(canvasElement: HTMLElement): number {
    const section = within(canvasElement).getByRole('region', {
        name: 'Daylight',
    });
    const wait = section.querySelector<HTMLElement>(
        ':scope > p.tw-daylight-wait',
    );

    return (
        (wait?.getBoundingClientRect().height ?? 0) /
        Number.parseFloat(getComputedStyle(section).lineHeight)
    );
}

const nudge =
    'Out after dark? Lit streets first keeps to streets with street lights on the map.';

/**
 * About how long a route takes at an easy pace for the sport, and whether there is daylight for it. Before sunset
 * it gives the latest time to start; once the sun is down, the times to start in daylight. Times are on a 24-hour
 * clock, in the device's time zone, and the line keeps up with the clock once a minute. On foot, when the run ends
 * in the dark, a nudge offers Lit streets first. On a bike, it says to take your lights.
 */
const meta = {
    title: 'Components/DaylightLine',
    component: DaylightLine,
    args: {
        at: brussels,
        movingSeconds: 4655,
        time: 'ready',
        endsAway: false,
        onFoot: true,
        onUseLit: fn(),
        busy: false,
    },
    argTypes: {
        at: {
            control: 'object',
            description:
                "Where the sun is read, as [longitude, latitude]: the line's last point, which is the start of a loop and the finish of a one-way route.",
        },
        movingSeconds: {
            control: 'number',
            description:
                'About how long the route takes at an easy pace, in seconds, with the climbs counted and no stops. Null when there is no time.',
        },
        time: {
            control: 'inline-radio',
            options: ['loading', 'waiting', 'ready', 'failed'],
            description:
                'Whether the time is still coming with the climb, waits on a busy map, has come, or did not come.',
        },
        endsAway: {
            control: 'boolean',
            description:
                'The route ends more than 300 m from its start, so it says "there" rather than "back".',
        },
        onFoot: {
            control: 'boolean',
            description:
                'A run, trail run, walk, or hike. Off for a bike, which is told to take its lights.',
        },
        sunOnly: {
            control: 'boolean',
            description:
                'Only the sunset or the sunrise, with no time: a multisport plan.',
        },
        hydrated: {
            control: 'boolean',
            description:
                'Off while a page the server drew is being taken over, so the sun waits for the time and zone of the device.',
        },
        onUseLit: {
            description:
                'Use lit streets first was chosen from the nudge. Without it, there is no nudge.',
        },
        busy: {
            control: 'boolean',
            description: 'A route is being drawn, so the nudge waits.',
        },
    },
    parameters: {
        layout: 'fullscreen',
        ...clockAt('2026-11-29T09:00:00Z'),
    },
    decorators: [
        (Story) => (
            <PlannerScene>
                <div style={{ maxWidth: 360 }}>
                    <Story />
                </div>
            </PlannerScene>
        ),
    ],
} satisfies Meta<typeof DaylightLine>;

export default meta;

type Story = StoryObj<typeof meta>;

/** 10:00 in Brussels, for a run of about 1 h 20 min: the latest time to start, and no nudge. */
export const Daylight: Story = {
    play: async ({ canvas, canvasElement }) => {
        await expectLines(canvasElement, [
            'About 1 h 20 min at an easy pace, plus stops.',
            'Start by 15:20 to be back before sunset at 16:41.',
        ]);
        await expect(lines(canvasElement)[1]).not.toHaveClass('warn');
        await expect(
            canvas.queryByRole('button', { name: 'Use lit streets first' }),
        ).not.toBeInTheDocument();
    },
};

/** 15:15: back within twenty minutes of sunset, so the nudge shows. */
export const JustBeforeSunset: Story = {
    parameters: clockAt('2026-11-29T14:15:00Z'),
    play: async ({ canvas, canvasElement }) => {
        await expectLines(canvasElement, [
            'About 1 h 20 min at an easy pace, plus stops.',
            'Start now and you are back about 16:35, just before sunset at 16:41.',
        ]);
        await expect(lines(canvasElement)[1]).toHaveClass('warn');
        await expect(canvas.getByText(nudge)).toBeVisible();
        await expect(
            canvas.getByRole('button', { name: 'Use lit streets first' }),
        ).toBeEnabled();
    },
};

/** 15:40: back after sunset, but before the end of dusk. */
export const AsItGetsDark: Story = {
    parameters: clockAt('2026-11-29T14:40:00Z'),
    play: async ({ canvas, canvasElement }) => {
        await expectLines(canvasElement, [
            'About 1 h 20 min at an easy pace, plus stops.',
            'Sunset is at 16:41. Start now and you are back about 17:00, as it gets dark.',
        ]);
        await expect(canvas.getByText(nudge)).toBeVisible();
    },
};

/**
 * 16:15: back after dusk. Use lit streets first asks the planner for a route on lit streets. That takes the nudge
 * away, button and all, so focus moves to the block rather than to the page.
 */
export const AfterDark: Story = {
    parameters: clockAt('2026-11-29T15:15:00Z'),
    play: async ({ canvas, canvasElement, args, userEvent }) => {
        await expectLines(canvasElement, [
            'About 1 h 20 min at an easy pace, plus stops.',
            'Sunset is at 16:41. Start now and you are back about 17:35, after dark.',
        ]);
        await expect(lines(canvasElement)[1]).toHaveClass('warn');
        await userEvent.click(
            canvas.getByRole('button', { name: 'Use lit streets first' }),
        );
        await expect(args.onUseLit).toHaveBeenCalledTimes(1);
        await expect(
            canvas.getByRole('region', { name: 'Daylight' }),
        ).toHaveFocus();
    },
};

/** While a route is drawn, the nudge's button waits. */
export const AfterDarkWhileDrawing: Story = {
    args: { busy: true },
    parameters: clockAt('2026-11-29T15:15:00Z'),
    play: async ({ canvas }) => {
        await expect(
            canvas.getByRole('button', { name: 'Use lit streets first' }),
        ).toBeDisabled();
    },
};

/** 19:00: the sun is down, so it gives tomorrow's times to start. */
export const SunDownEvening: Story = {
    parameters: clockAt('2026-11-29T18:00:00Z'),
    play: async ({ canvas, canvasElement }) => {
        await expectLines(canvasElement, [
            'About 1 h 20 min at an easy pace, plus stops.',
            'The sun is down. Tomorrow, start between 08:21 and 15:20 to be back in daylight.',
        ]);
        await expect(canvas.getByText(nudge)).toBeVisible();
    },
};

/** 06:30: before sunrise, so it gives today's times to start. */
export const SunDownMorning: Story = {
    parameters: clockAt('2026-11-29T05:30:00Z'),
    play: async ({ canvasElement }) => {
        await expectLines(canvasElement, [
            'About 1 h 20 min at an easy pace, plus stops.',
            'The sun is down. Start between 08:20 and 15:20 to be back in daylight.',
        ]);
    },
};

/** 00:30: just after midnight, the next sunrise is today, so it does not say tomorrow. */
export const AfterMidnight: Story = {
    parameters: clockAt('2026-11-29T23:30:00Z'),
    play: async ({ canvasElement }) => {
        await expectLines(canvasElement, [
            'About 1 h 20 min at an easy pace, plus stops.',
            'The sun is down. Start between 08:21 and 15:20 to be back in daylight.',
        ]);
    },
};

/**
 * 21:00 on 2 January, for a hike of about 8 h 5 min. It is shorter than tomorrow's daylight, but only just: the
 * latest start, rounded down to 5 minutes, would come before sunrise, so there is no window to start in.
 */
export const NoStartLeftTomorrow: Story = {
    args: { movingSeconds: 29_100 },
    parameters: clockAt('2026-01-02T20:00:00Z'),
    play: async ({ canvas, canvasElement }) => {
        await expectLines(canvasElement, [
            'About 8 h 5 min at an easy pace, plus stops.',
            'The sun is down. This route takes longer than the daylight tomorrow.',
        ]);
        await expect(canvas.getByText(nudge)).toBeVisible();
    },
};

/**
 * Noon in Suva, Fiji, in early November, for a run of an hour. Near the date line the sun is still read for this
 * day, not the next: it is up, and sets at 18:13.
 */
export const NearTheDateLine: Story = {
    args: { at: suva, movingSeconds: 3600 },
    parameters: clockAt('2026-11-03T00:00:00Z', 'Pacific/Fiji'),
    play: async ({ canvas, canvasElement }) => {
        await expectLines(canvasElement, [
            'About 1 h at an easy pace, plus stops.',
            'Start by 17:10 to be back before sunset at 18:13.',
        ]);
        await expect(lines(canvasElement)[1]).not.toHaveClass('warn');
        await expect(
            canvas.queryByRole('button', { name: 'Use lit streets first' }),
        ).not.toBeInTheDocument();
    },
};

/** A route that ends away from its start says "get there", with the sun read where it ends. */
export const OneWay: Story = {
    args: { at: fiveKilometresEast, endsAway: true },
    play: async ({ canvasElement }) => {
        await expectLines(canvasElement, [
            'About 1 h 20 min at an easy pace, plus stops.',
            'Start by 15:20 to get there before sunset at 16:41.',
        ]);
    },
};

/** A long hike in late November does not fit in the daylight. */
export const LongerThanDaylight: Story = {
    args: { movingSeconds: 31_800 },
    play: async ({ canvas, canvasElement }) => {
        await expectLines(canvasElement, [
            'About 8 h 50 min at an easy pace, plus stops.',
            'Sunset is at 16:41. This route takes longer than the daylight today.',
        ]);
        await expect(canvas.getByText(nudge)).toBeVisible();
    },
};

/** On a bike after dark: take your lights. Lit streets first is for runs, walks, and hikes, so there is no nudge. */
export const BikeAfterDark: Story = {
    args: { onFoot: false, movingSeconds: 6840, onUseLit: undefined },
    parameters: clockAt('2026-11-29T15:15:00Z'),
    play: async ({ canvas, canvasElement }) => {
        await expectLines(canvasElement, [
            'About 1 h 55 min at an easy pace, plus stops.',
            'Sunset is at 16:41. Start now and you are back about 18:10, after dark, so take your lights.',
        ]);
        await expect(canvas.queryByRole('button')).not.toBeInTheDocument();
    },
};

/** On a bike, back just before sunset: take your lights too. */
export const CloseOnABike: Story = {
    args: { onFoot: false, movingSeconds: 4500, onUseLit: undefined },
    parameters: clockAt('2026-11-29T14:20:00Z'),
    play: async ({ canvas, canvasElement }) => {
        await expectLines(canvasElement, [
            'About 1 h 15 min at an easy pace, plus stops.',
            'Start now and you are back about 16:35, just before sunset at 16:41, so take your lights.',
        ]);
        await expect(canvas.queryByRole('button')).not.toBeInTheDocument();
    },
};

/** The time comes with the climb. Until then, only the sunset. */
export const TimeLoading: Story = {
    args: { time: 'loading', movingSeconds: null },
    play: async ({ canvasElement }) => {
        await expectLines(canvasElement, ['Sunset is at 16:41.']);
    },
};

/** The map server is busy, so the climb is asked for again in a moment. Until then, the line says so beside the sun. */
export const TimeWaiting: Story = {
    args: { time: 'waiting', movingSeconds: null },
    play: async ({ canvas, canvasElement }) => {
        await expectLines(canvasElement, [
            'The map is busy, so the climb and the time come a little later.',
            'Sunset is at 16:41.',
        ]);
        await expect(canvas.queryByRole('button')).not.toBeInTheDocument();
    },
};

/** Without the climb there is no time, so no verdict either: only the sunset. */
export const TimeDidNotLoad: Story = {
    args: { time: 'failed', movingSeconds: null },
    play: async ({ canvas, canvasElement }) => {
        await expectLines(canvasElement, [
            'The climb did not load, so there is no time for this route.',
            'Sunset is at 16:41.',
        ]);
        await expect(canvas.queryByRole('button')).not.toBeInTheDocument();
    },
};

/** A multisport plan shows the sun alone, read at its start. */
export const Multisport: Story = {
    args: { sunOnly: true, movingSeconds: null },
    parameters: clockAt('2026-11-29T18:00:00Z'),
    play: async ({ canvas, canvasElement }) => {
        await expectLines(canvasElement, [
            'The sun is down. Sunrise is at 08:21.',
        ]);
        await expect(canvas.queryByRole('button')).not.toBeInTheDocument();
    },
};

/** In Tromsø in December the sun does not rise at all: the nudge shows. */
export const PolarNight: Story = {
    args: { at: tromso },
    parameters: clockAt('2026-12-21T11:00:00Z', 'Europe/Oslo'),
    play: async ({ canvas, canvasElement }) => {
        await expectLines(canvasElement, [
            'About 1 h 20 min at an easy pace, plus stops.',
            'The sun does not rise here today.',
        ]);
        await expect(lines(canvasElement)[1]).toHaveClass('warn');
        await expect(canvas.getByText(nudge)).toBeVisible();
    },
};

/** In Tromsø in June the sun does not set. */
export const MidnightSun: Story = {
    args: { at: tromso },
    parameters: clockAt('2026-06-21T11:00:00Z', 'Europe/Oslo'),
    play: async ({ canvas, canvasElement }) => {
        await expectLines(canvasElement, [
            'About 1 h 20 min at an easy pace, plus stops.',
            'The sun does not set here today.',
        ]);
        await expect(
            canvas.queryByRole('button', { name: 'Use lit streets first' }),
        ).not.toBeInTheDocument();
    },
};

/**
 * The share page is drawn on the server, which knows neither the time nor the reader's zone. Until the browser
 * takes over, only the time shows, and an empty line keeps the room for the sun: two lines, for a verdict.
 */
export const NotYetHydrated: Story = {
    args: { hydrated: false },
    play: async ({ canvas, canvasElement }) => {
        const found = lines(canvasElement);

        await expect(found).toHaveLength(2);
        await expect(found[0]).toHaveTextContent(
            exactly('About 1 h 20 min at an easy pace, plus stops.'),
        );
        await expect(found[1]).toHaveClass('tw-daylight-wait');
        await expect(found[1]).toHaveAttribute('aria-hidden', 'true');
        await expect(found[1]).toBeEmptyDOMElement();
        await expect(waitLines(canvasElement)).toBeCloseTo(2, 1);
        await expect(canvas.queryByText(/Sunset/)).not.toBeInTheDocument();
    },
};

/**
 * A shared multisport plan gets the sun alone, which takes one line, so the room kept for it is one line: the legs
 * below do not move up when the browser takes over.
 */
export const NotYetHydratedMultisport: Story = {
    args: { hydrated: false, sunOnly: true, movingSeconds: null },
    play: async ({ canvasElement }) => {
        const found = lines(canvasElement);

        await expect(found).toHaveLength(1);
        await expect(found[0]).toHaveClass('tw-daylight-wait');
        await expect(found[0]).toBeEmptyDOMElement();
        await expect(waitLines(canvasElement)).toBeCloseTo(1, 1);
    },
};

/** A shared route with no time gets no verdict, only the sun, so it also keeps one line. */
export const NotYetHydratedWithoutTime: Story = {
    args: { hydrated: false, time: 'failed', movingSeconds: null },
    play: async ({ canvasElement }) => {
        const found = lines(canvasElement);

        await expect(found).toHaveLength(2);
        await expect(found[0]).toHaveTextContent(
            exactly(
                'The climb did not load, so there is no time for this route.',
            ),
        );
        await expect(found[1]).toHaveClass('tw-daylight-wait');
        await expect(waitLines(canvasElement)).toBeCloseTo(1, 1);
    },
};
