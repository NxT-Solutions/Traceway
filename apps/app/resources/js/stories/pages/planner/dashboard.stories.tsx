import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, screen, userEvent, waitFor, within } from 'storybook/test';
import type { ServiceNoticeProps } from '@/components/service-notice';
import type { AvoidedRoad } from '@/lib/avoided-roads';
import { plannerDraftKey, recentPlacesKey } from '@/lib/planner-draft';
import type { Coordinate } from '@/lib/route-details';
import Dashboard from '@/pages/dashboard';
import { rider } from '../../support/fixtures';
import { InertiaPage, sharedProps } from '../../support/inertia-page';
import { catchDownloads } from '../../support/planner-downloads';
import {
    avoidedRoads,
    detailsAlong,
    movingSeconds,
    type PlannerDraftOptions,
    plannerDraft,
    plannerDraftDefaults,
    plannerDraftFor,
    routeServices,
    sportSurfaces,
    stopsAlong,
} from '../../support/planner-pages';
import {
    noLoopFromThatPin,
    type PlannerServer,
    plannerServer,
} from '../../support/planner-server';
import { HttpResponse, http } from '../../support/server';

/** What the `dashboard` route in routes/web.php renders the planner with, besides the shared props. */
type DashboardProps = {
    serviceNotice: ServiceNoticeProps | null;
    routingDown: boolean;
    sportSurfaces: Record<string, string>;
    showTour: boolean;
    avoided: AvoidedRoad[];
    near: string | null;
    litStreets: boolean;
};

type PlannerArgs = PlannerDraftOptions & {
    /** Off: a new rider with nothing kept in this browser, on the default start in Ghent. */
    draft: boolean;
    /** The line above the map when route drawing is down. */
    serviceNotice: boolean;
    /** On: a rider's first visit, when the planner shows them around. */
    showTour: boolean;
    /** On: the rider avoids Zandstraat, a sandy track near Westerlo. */
    avoided: boolean;
    /** The town typed on the home page, which the planner looks up on arrival. Empty: none. */
    near: string;
};

const draftKey = plannerDraftKey(rider.id);
/** Keys the planner keeps in this browser besides the draft: the places picked lately and the device brand. */
const keptKeys = [recentPlacesKey(rider.id), 'traceway.send-to-device.brand'];

function forget(keys: string[]): void {
    try {
        for (const key of keys) {
            window.localStorage.removeItem(key);
        }
    } catch {
        // Storage can be blocked. Then nothing was kept.
    }
}

/** Writes the draft the planner opens on, the way it reopens after a rider drew a route and came back later. */
function keepDraft(args: PlannerArgs): void {
    try {
        if (args.draft) {
            window.localStorage.setItem(
                draftKey,
                JSON.stringify(plannerDraftFor(args)),
            );
        } else {
            window.localStorage.removeItem(draftKey);
        }
    } catch {
        // Storage can be blocked. The planner then opens empty.
    }
}

const notice: ServiceNoticeProps = {
    title: 'Route drawing is down right now.',
    body: 'It is a problem on the map server, not on your side. Please try again in a few minutes.',
};

/**
 * The planner, opened on the draft the Controls describe. A new draft remounts the page, since the planner reads
 * its draft once, on load.
 */
function Planner({
    serviceNotice,
    showTour,
    avoided,
    near,
    ...args
}: PlannerArgs) {
    keepDraft({ serviceNotice, showTour, avoided, near, ...args });

    return (
        <InertiaPage<DashboardProps>
            key={JSON.stringify({ ...args, showTour, avoided, near })}
            name="dashboard"
            component={Dashboard}
            url="/dashboard"
            props={{
                serviceNotice: serviceNotice ? notice : null,
                // The notice is about route drawing, so drawing is down too.
                routingDown: serviceNotice,
                sportSurfaces,
                showTour,
                avoided: avoided ? avoidedRoads : [],
                near: near === '' ? null : near,
                litStreets: true,
            }}
            shared={{ ...sharedProps(), routeServices }}
        />
    );
}

/** The mock server of the story that runs now, so its play function can check what the planner sent. */
let server: PlannerServer = plannerServer();

const sports = ['run', 'trail_run', 'walk', 'hike', 'road', 'gravel', 'mtb'];

/**
 * The planner at `/dashboard`: the map, the start pin, and the panel that sets the sport, the length, and the
 * roads. Mock Service Worker plays its server (`stories/support/planner-server.ts`): place search, snapping, three
 * loops scaled to the asked length, the climb and stops, saving, sending to a device, and course files. The loops
 * are one sketch of a loop near Westerlo, moved and scaled, never a plan from the routing engine. The Controls set
 * the draft the planner opens on. The map tiles come from OpenFreeMap, so the map needs a connection; the play
 * functions check the panel, not the map.
 */
const meta = {
    title: 'Pages/Planner/Dashboard',
    component: Planner,
    parameters: { layout: 'fullscreen' },
    args: {
        ...plannerDraftDefaults,
        draft: true,
        serviceNotice: false,
        showTour: false,
        avoided: false,
        near: '',
    },
    argTypes: {
        sport: { control: 'select', options: sports },
        distanceKm: {
            name: 'distance (km)',
            control: { type: 'range', min: 5, max: 200, step: 1 },
        },
        surface: {
            control: 'inline-radio',
            options: ['paved', 'mixed', 'dirt'],
        },
        elevation: {
            control: 'inline-radio',
            options: ['neutral', 'minimize', 'maximize'],
        },
        shape: { control: 'inline-radio', options: ['loop', 'out_and_back'] },
        roads: { control: 'inline-radio', options: ['quiet', 'any', 'lit'] },
        mapStyle: {
            name: 'map style',
            control: 'select',
            options: ['auto', 'streets', 'light', 'dark'],
        },
        name: { control: 'text' },
        nameFrom: {
            name: 'name from',
            control: 'inline-radio',
            options: ['rider', 'file'],
        },
        loops: { control: { type: 'range', min: 0, max: 3, step: 1 } },
        routeIndex: {
            name: 'chosen loop',
            control: { type: 'range', min: 0, max: 2, step: 1 },
        },
    },
    beforeEach: ({ msw, args }) => {
        server = plannerServer({ avoided: args.avoided ? avoidedRoads : [] });
        msw.use(...server.handlers);
        forget(keptKeys);

        return () => forget([draftKey, ...keptKeys]);
    },
} satisfies Meta<typeof Planner>;

export default meta;

type Story = StoryObj<typeof meta>;

/** How long to wait for the mock server, while the map loads its tiles over the same connection. */
const answer = { timeout: 5000 };
/** How long to wait for a save, which also draws a picture of the map. */
const slowAnswer = { timeout: 15_000 };

/** The panel, where every check of the planner happens. */
async function panelOf(canvasElement: HTMLElement): Promise<HTMLElement> {
    return within(canvasElement).findByRole(
        'complementary',
        { name: 'Route plan' },
        { timeout: 10_000 },
    );
}

/** A rider with no draft: the pin on the default start, nothing drawn yet. */
export const Empty: Story = {
    args: { draft: false },
};

/** The tour's card, which driver.js puts on the page body, outside the canvas. */
function tourCard(): Promise<HTMLElement> {
    return screen.findByRole('dialog', {}, { timeout: 10_000 });
}

/**
 * A new rider's first visit: the planner shows them around, one stop at a time, with the part it talks about lit
 * up. On a phone or a tablet the plan panel opens for the stops inside it and closes for the map and the header.
 * Finishing, or closing it early, tells the server, so the tour does not come back on its own. The question mark in
 * the header opens it again.
 */
export const FirstVisit: Story = {
    args: { draft: false, showTour: true },
    play: async ({ step }) => {
        await step('The tour opens on its own, focus on Show me', async () => {
            const card = await tourCard();
            await expect(card).toHaveAccessibleName('Welcome to Traceway');
            // The card fades in.
            await waitFor(() =>
                expect(within(card).getByText('1 of 10')).toBeVisible(),
            );
            await waitFor(() =>
                expect(
                    within(card).getByRole('button', { name: 'Show me' }),
                ).toHaveFocus(),
            );
        });

        await step('Next and Back step through the planner', async () => {
            await userEvent.click(
                within(await tourCard()).getByRole('button', {
                    name: 'Show me',
                }),
            );
            await waitFor(() =>
                expect(screen.getByRole('dialog')).toHaveTextContent(
                    'Find a place',
                ),
            );
            await userEvent.click(screen.getByRole('button', { name: 'Next' }));
            await waitFor(() =>
                expect(screen.getByRole('dialog')).toHaveTextContent(
                    'Or tap the map',
                ),
            );
            await userEvent.click(screen.getByRole('button', { name: 'Back' }));
            await waitFor(() =>
                expect(screen.getByRole('dialog')).toHaveTextContent(
                    'Find a place',
                ),
            );
        });

        await step('Every stop, to the end', async () => {
            for (const title of [
                'Or tap the map',
                'Three ways to plan',
                'Say what you want',
                'Draw your route',
                'Take it with you',
                'Your saved routes',
                'Your account',
                'Need it again?',
            ]) {
                await userEvent.click(
                    await screen.findByRole('button', { name: 'Next' }),
                );
                await waitFor(
                    () =>
                        expect(screen.getByRole('dialog')).toHaveTextContent(
                            title,
                        ),
                    answer,
                );
            }
            await userEvent.click(
                screen.getByRole('button', { name: 'Start planning' }),
            );
            await waitFor(() =>
                expect(screen.queryByRole('dialog')).toBeNull(),
            );
            await waitFor(() =>
                expect(server.sent('POST', '/dashboard/tour')).toHaveLength(1),
            );
        });

        await step('The question mark opens it again', async () => {
            await userEvent.click(
                screen.getByRole('button', { name: 'Show me around' }),
            );
            await expect(await tourCard()).toHaveAccessibleName(
                'Welcome to Traceway',
            );
            await userEvent.keyboard('{Escape}');
            await waitFor(() =>
                expect(screen.queryByRole('dialog')).toBeNull(),
            );
            // It was already noted once.
            await expect(server.sent('POST', '/dashboard/tour')).toHaveLength(
                1,
            );
        });
    },
};

/** The tour on a phone, where the plan panel is a drawer under the map. */
export const FirstVisitOnAPhone: Story = {
    args: { draft: false, showTour: true },
    globals: { viewport: { value: 'phone', isRotated: false } },
    play: async ({ canvasElement, step }) => {
        await step('The panel opens for the stops inside it', async () => {
            await userEvent.click(
                within(await tourCard()).getByRole('button', {
                    name: 'Show me',
                }),
            );
            for (const title of ['Or tap the map', 'Three ways to plan']) {
                await userEvent.click(
                    await screen.findByRole('button', { name: 'Next' }),
                );
                await waitFor(
                    () =>
                        expect(screen.getByRole('dialog')).toHaveTextContent(
                            title,
                        ),
                    answer,
                );
            }
            await expect(
                canvasElement.querySelector('[aria-label="Route plan"]'),
            ).toHaveClass('open');
        });
    },
};

/**
 * Three loops of about 10 km from Westerlo, the first one chosen. The planner asks the mock server for the climb,
 * the turns, and the stops along it.
 */
export const WithRoute: Story = {
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));

        await step('The first of three loops is chosen', async () => {
            await expect(panel.getByText('Loop 1 of 3')).toBeVisible();
        });

        await step('The climb, the turns and the stops arrive', async () => {
            await expect(
                await panel.findByRole(
                    'slider',
                    { name: 'Height along the route' },
                    answer,
                ),
            ).toBeVisible();
            await expect(
                await panel.findByText('Turns (5)', {}, answer),
            ).toBeVisible();
            await expect(
                await panel.findByText('Stops on the way (3)', {}, answer),
            ).toBeVisible();
            await expect(
                server.sent('POST', '/routes/details'),
            ).not.toHaveLength(0);
            await expect(server.sent('POST', '/routes/stops')).not.toHaveLength(
                0,
            );
        });

        await step(
            'The time and the street lights come with the climb',
            async () => {
                const daylight = within(
                    await panel.findByRole(
                        'region',
                        { name: 'Daylight' },
                        answer,
                    ),
                );
                await expect(
                    await daylight.findByText(
                        /^About .* at an easy pace, plus stops\.$/,
                        {},
                        answer,
                    ),
                ).toBeVisible();
                // 10:00 in Brussels: a run of about 1 h 20 min has time to spare.
                await expect(
                    daylight.getByText(
                        /^Start by \d\d:\d\d to be back before sunset at \d\d:\d\d\.$/,
                    ),
                ).toBeVisible();
                await expect(
                    panel.getByText(
                        /^Street lights: at least \d+\.\d km of \d+\.\d km\.$/,
                    ),
                ).toBeVisible();
            },
        );
    },
};

/** The same loops in Ink, with the dark map. */
export const WithRouteInInk: Story = {
    globals: { appearance: 'dark' },
};

/** Draw again, once its busy look has eased: the accessibility check then reads its colours at rest. */
async function drawnAgain(panel: ReturnType<typeof within>): Promise<void> {
    const drawAgain = await panel.findByRole(
        'button',
        { name: 'Draw again' },
        answer,
    );
    await waitFor(() => expect(drawAgain).toBeEnabled(), answer);
    await waitFor(
        () => expect(getComputedStyle(drawAgain).opacity).toBe('1'),
        answer,
    );
}

/**
 * On a run, Roads offers a third choice, Lit streets first, which says what it costs: fewer park paths, and a route
 * that can be longer. Picking it draws the loops again with it.
 */
export const PickLitStreets: Story = {
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));
        const row = panel.getByRole('button', { name: /^Roads/ });

        await step('Roads on a run has three choices', async () => {
            await userEvent.click(row);
            const sheet = within(
                await screen.findByRole('dialog', { name: 'Roads' }),
            );
            await expect(sheet.getAllByRole('radio')).toHaveLength(3);
            await expect(
                sheet.getByRole('radio', { name: /^Quiet first/ }),
            ).toHaveTextContent(
                'Walkways first, and streets where walkers have right of way.',
            );
            await expect(
                sheet.getByRole('radio', { name: /^Lit streets first/ }),
            ).toHaveTextContent(
                'Streets with street lights on the map first, for after dark. Fewer park paths, and the route can be longer.',
            );
        });

        await step('Pick Lit streets first', async () => {
            const before = server.sent('POST', '/routes/preview').length;
            await userEvent.click(
                within(screen.getByRole('dialog', { name: 'Roads' })).getByRole(
                    'radio',
                    { name: /^Lit streets first/ },
                ),
            );
            await expect(row).toHaveTextContent('Lit streets first');
            await waitFor(
                () =>
                    expect(server.sent('POST', '/routes/preview')).toHaveLength(
                        before + 1,
                    ),
                answer,
            );
            await expect(
                server.sent('POST', '/routes/preview').at(-1)?.body,
            ).toMatchObject({ sport: 'run', roads: 'lit' });
            await drawnAgain(panel);
        });
    },
};

/**
 * Lit streets first is for runs, walks, and hikes. A ride kept with it in the draft opens on Quiet first, its Roads
 * has two choices, and a run with it that turns into a ride is drawn on Quiet first.
 */
export const NoLitStreetsOnABike: Story = {
    args: { sport: 'road', surface: 'paved', roads: 'lit' },
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));
        const row = panel.getByRole('button', { name: /^Roads/ });
        const pickSport = async (name: RegExp) => {
            await userEvent.click(
                panel.getByRole('button', { name: /^Sport/ }),
            );
            const sheet = within(
                await screen.findByRole('dialog', { name: 'Choose a sport' }),
            );
            await userEvent.click(sheet.getByRole('button', { name }));
        };
        const nextPreview = async (before: number) => {
            await waitFor(
                () =>
                    expect(server.sent('POST', '/routes/preview')).toHaveLength(
                        before + 1,
                    ),
                answer,
            );

            return server.sent('POST', '/routes/preview').at(-1)?.body;
        };

        await step(
            'A ride opens on Quiet first, with two choices',
            async () => {
                await expect(row).toHaveTextContent('Quiet first');
                await userEvent.click(row);
                const sheet = within(
                    await screen.findByRole('dialog', { name: 'Roads' }),
                );
                await expect(
                    sheet
                        .getAllByRole('radio')
                        .map((radio) => radio.querySelector('b')?.textContent),
                ).toEqual(['Quiet first', 'Any road']);
                await userEvent.keyboard('{Escape}');
                await waitFor(() =>
                    expect(
                        screen.queryByRole('dialog', { name: 'Roads' }),
                    ).toBeNull(),
                );
            },
        );

        await step('A run takes Lit streets first', async () => {
            let before = server.sent('POST', '/routes/preview').length;
            await pickSport(/^Run/);
            await nextPreview(before);
            await drawnAgain(panel);
            before = server.sent('POST', '/routes/preview').length;
            await userEvent.click(row);
            await userEvent.click(
                within(
                    await screen.findByRole('dialog', { name: 'Roads' }),
                ).getByRole('radio', { name: /^Lit streets first/ }),
            );
            await expect(await nextPreview(before)).toMatchObject({
                sport: 'run',
                roads: 'lit',
            });
            await drawnAgain(panel);
        });

        await step('Back on the bike, it is Quiet first again', async () => {
            const before = server.sent('POST', '/routes/preview').length;
            await pickSport(/^Road/);
            await expect(await nextPreview(before)).toMatchObject({
                sport: 'road',
                roads: 'quiet',
            });
            await expect(row).toHaveTextContent('Quiet first');
            await drawnAgain(panel);
        });
    },
};

/** A multisport leg on foot keeps two choices under Roads: Lit streets first is for one sport at a time. */
export const NoLitStreetsInMultisport: Story = {
    args: { loops: 0 },
    play: async ({ canvasElement }) => {
        const panel = within(await panelOf(canvasElement));

        await userEvent.click(panel.getByRole('tab', { name: 'Multisport' }));
        await userEvent.click(
            await panel.findByRole('button', { name: /^Run.*Edit this leg$/ }),
        );
        const leg = within(panel.getByRole('region', { name: 'Leg 2' }));
        await userEvent.click(leg.getByRole('button', { name: /^Roads/ }));
        const sheet = within(
            await screen.findByRole('dialog', { name: 'Roads' }),
        );
        await expect(
            sheet
                .getAllByRole('radio')
                .map((radio) => radio.querySelector('b')?.textContent),
        ).toEqual(['Quiet first', 'Any road']);
        await expect(
            sheet.getByRole('radio', { name: /^Quiet first/ }),
        ).toHaveTextContent('Walkways first');
        await userEvent.keyboard('{Escape}');
        await waitFor(() =>
            expect(screen.queryByRole('dialog', { name: 'Roads' })).toBeNull(),
        );
    },
};

/**
 * Late on a November afternoon (16:15 in Brussels), a run of about 1 h 20 min ends after dark. Under the daylight
 * line, a nudge offers Lit streets first, and its button draws the loops again with it. The button goes with the
 * nudge, so focus stays on the daylight block.
 */
export const UseLitStreetsFromTheNudge: Story = {
    parameters: {
        clock: { now: '2026-11-29T15:15:00Z', timeZone: 'Europe/Brussels' },
    },
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));
        const region = await panel.findByRole(
            'region',
            { name: 'Daylight' },
            answer,
        );
        const daylight = within(region);
        let detailsBefore = 0;

        await step('The run ends after dark', async () => {
            await expect(
                await daylight.findByText(
                    /^Sunset is at \d\d:\d\d\. Start now and you are back about \d\d:\d\d, after dark\.$/,
                    {},
                    answer,
                ),
            ).toBeVisible();
            await expect(
                daylight.getByText(
                    'Out after dark? Lit streets first keeps to streets with street lights on the map.',
                ),
            ).toBeVisible();
        });

        await step('Use lit streets first draws again with it', async () => {
            const before = server.sent('POST', '/routes/preview').length;
            detailsBefore = server.sent('POST', '/routes/details').length;
            await userEvent.click(
                daylight.getByRole('button', { name: 'Use lit streets first' }),
            );
            await expect(region).toHaveFocus();
            await waitFor(
                () =>
                    expect(server.sent('POST', '/routes/preview')).toHaveLength(
                        before + 1,
                    ),
                answer,
            );
            await expect(
                server.sent('POST', '/routes/preview').at(-1)?.body,
            ).toMatchObject({ sport: 'run', roads: 'lit' });
            await expect(
                daylight.queryByRole('button', {
                    name: 'Use lit streets first',
                }),
            ).toBeNull();
            await expect(
                panel.getByRole('button', { name: /^Roads/ }),
            ).toHaveTextContent('Lit streets first');
        });

        await step('The new loop shows its street lights', async () => {
            // The old loop's line goes once the new loop is drawn and its climb is asked for.
            await waitFor(
                () =>
                    expect(
                        server.sent('POST', '/routes/details').length,
                    ).toBeGreaterThan(detailsBefore),
                answer,
            );
            await expect(
                server.sent('POST', '/routes/details').at(-1)?.body,
            ).toMatchObject({ sport: 'run' });
            await expect(
                await panel.findByText(/^Street lights: at least/, {}, answer),
            ).toBeVisible();
            await drawnAgain(panel);
            await expect(region).toHaveFocus();
        });
    },
};

/** Lets the climb of the story that runs now come back, so a play function sees the planner before and after. */
let answerTheClimb: () => void = () => {};

/**
 * The time at an easy pace comes with the climb. Until the details answer, the daylight line gives the sun alone,
 * never a time for the line before.
 */
export const DaylightWaitsForTheClimb: Story = {
    beforeEach: ({ msw }) => {
        const climb = new Promise<void>((resolve) => {
            answerTheClimb = resolve;
        });
        msw.use(
            http.post('/routes/details', async ({ request }) => {
                const body = (await request.json()) as {
                    sport: string;
                    coordinates: Coordinate[];
                };
                await climb;

                return HttpResponse.json({
                    ...detailsAlong(body.coordinates, body.sport),
                    moving_seconds: movingSeconds,
                });
            }),
        );

        return () => answerTheClimb();
    },
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));
        const daylight = await panel.findByRole(
            'region',
            { name: 'Daylight' },
            answer,
        );

        await step('While the climb loads, only the sun', async () => {
            await panel.findByRole(
                'status',
                { name: 'Reading the climb and the turns' },
                answer,
            );
            await expect(daylight).toHaveTextContent(
                /^Sunset is at \d\d:\d\d\.$/,
            );
            await expect(daylight).not.toHaveTextContent(/easy pace/);
        });

        await step('The time comes with the climb', async () => {
            answerTheClimb();
            await expect(
                await within(daylight).findByText(
                    /^About .* at an easy pace, plus stops\.$/,
                    {},
                    answer,
                ),
            ).toBeVisible();
        });
    },
};

/** How many times the story that runs now was asked for a climb. */
let climbsAsked = 0;
/** When the story that runs now was asked for a climb, in milliseconds since the page opened. */
let climbAskedAt: number[] = [];

/**
 * The map server could not describe the line: there is no time, and the daylight line says so beside the sun. A
 * fault is not a busy map, so the climb is not asked for again.
 */
export const DetailsFail: Story = {
    beforeEach: ({ msw }) => {
        climbsAsked = 0;
        msw.use(
            http.post('/routes/details', () => {
                climbsAsked += 1;

                return HttpResponse.json(
                    {
                        message:
                            'The climb and the turns did not load. The route still works.',
                    },
                    { status: 502 },
                );
            }),
        );
    },
    play: async ({ canvasElement }) => {
        const panel = within(await panelOf(canvasElement));
        const daylight = within(
            await panel.findByRole('region', { name: 'Daylight' }, answer),
        );

        await expect(
            await daylight.findByText(
                'The climb did not load, so there is no time for this route.',
                {},
                answer,
            ),
        ).toBeVisible();
        await expect(
            daylight.getByText(/^Sunset is at \d\d:\d\d\.$/),
        ).toBeVisible();
        await expect(daylight.queryByText(/^Start by/)).toBeNull();
        await expect(climbsAsked).toBe(1);
    },
};

/** What the details answer while the map server is busy: wait a second, then ask again. */
function busyClimb(): Response {
    return HttpResponse.json(
        {
            message:
                'The map is busy, so the climb and the turns come a little later.',
        },
        { status: 503, headers: { 'Retry-After': '1' } },
    );
}

/**
 * A busy map server says how long to wait. Until then, the daylight line says the map is busy, not that the climb did
 * not load. The planner asks again by itself, and the climb and the time come.
 */
export const DetailsBusyThenLoad: Story = {
    beforeEach: ({ msw }) => {
        climbsAsked = 0;
        msw.use(
            http.post('/routes/details', async ({ request }) => {
                climbsAsked += 1;

                if (climbsAsked === 1) {
                    return busyClimb();
                }

                const body = (await request.json()) as {
                    sport: string;
                    coordinates: Coordinate[];
                };

                return HttpResponse.json({
                    ...detailsAlong(body.coordinates, body.sport),
                    moving_seconds: movingSeconds,
                });
            }),
        );
    },
    play: async ({ canvasElement, step }) => {
        const panelElement = await panelOf(canvasElement);
        const panel = within(panelElement);
        const daylight = within(
            await panel.findByRole('region', { name: 'Daylight' }, answer),
        );
        const watch = watchFor(panelElement, 'The climb did not load');

        await step('The map is busy, so the time waits', async () => {
            await expect(
                await daylight.findByText(
                    'The map is busy, so the climb and the time come a little later.',
                    {},
                    answer,
                ),
            ).toBeVisible();
        });

        await step('The planner asks again, and the time comes', async () => {
            await expect(
                await daylight.findByText(
                    /^About .* at an easy pace, plus stops\.$/,
                    {},
                    answer,
                ),
            ).toBeVisible();
            await expect(
                daylight.queryByText(
                    'The map is busy, so the climb and the time come a little later.',
                ),
            ).toBeNull();
            await expect(climbsAsked).toBeGreaterThanOrEqual(2);
            watch.stop();
            await expect(watch.seen()).toBe(false);
        });
    },
};

/**
 * A map server that stays busy is asked three more times, each after the wait it gives. Then the daylight line says
 * the climb did not load, as for any other failure.
 */
export const DetailsStayBusy: Story = {
    beforeEach: ({ msw }) => {
        climbsAsked = 0;
        climbAskedAt = [];
        msw.use(
            http.post('/routes/details', () => {
                climbsAsked += 1;
                climbAskedAt.push(performance.now());

                return busyClimb();
            }),
        );
    },
    play: async ({ canvasElement }) => {
        const panel = within(await panelOf(canvasElement));
        const daylight = within(
            await panel.findByRole('region', { name: 'Daylight' }, answer),
        );

        await expect(
            await daylight.findByText(
                'The climb did not load, so there is no time for this route.',
                {},
                { timeout: 15_000 },
            ),
        ).toBeVisible();
        await expect(climbsAsked).toBe(4);
        // Each time, the planner waited the second the map server asked for before asking again.
        for (const [index, at] of climbAskedAt.entries()) {
            if (index > 0) {
                await expect(
                    at - (climbAskedAt[index - 1] ?? 0),
                ).toBeGreaterThanOrEqual(1000);
            }
        }
    },
};

/** Lets the loops of the story that runs now be drawn, so a play function sees the planner while they are asked for. */
let drawTheLoops: () => void = () => {};

/** Watches a part of the page for a text from now on, so a step can say it never showed, not only that it is gone. */
function watchFor(
    element: HTMLElement,
    text: string,
): { seen: () => boolean; stop: () => void } {
    let seen = element.textContent?.includes(text) ?? false;
    const observer = new MutationObserver(() => {
        seen ||= element.textContent?.includes(text) ?? false;
    });
    observer.observe(element, {
        childList: true,
        subtree: true,
        characterData: true,
    });

    return { seen: () => seen, stop: () => observer.disconnect() };
}

/**
 * The time belongs to the climb of the line shown. A new sport asks for the climb of the same line again, and a trip
 * to Multisport and back shows the same line again. While the climb is asked for, the daylight line gives the sun
 * alone: it never says the climb did not load.
 */
export const TimeWaitsWhenTheClimbIsAskedAgain: Story = {
    beforeEach: ({ msw }) => {
        const loops = new Promise<void>((resolve) => {
            drawTheLoops = resolve;
        });
        msw.use(
            // Returns nothing once let go, so the planner's own handler draws the loops.
            http.post('/routes/preview', async () => {
                await loops;
            }),
        );

        return () => drawTheLoops();
    },
    play: async ({ canvasElement, step }) => {
        const panelElement = await panelOf(canvasElement);
        const panel = within(panelElement);
        const failed = 'The climb did not load';
        const timeLine = /^About .* at an easy pace, plus stops\.$/;

        await step('The run shows its time', async () => {
            await expect(
                await panel.findByText(timeLine, {}, answer),
            ).toBeVisible();
        });

        await step(
            'A new sport asks for the climb of the line shown again',
            async () => {
                const watch = watchFor(panelElement, failed);
                const before = server.sent('POST', '/routes/details').length;
                await userEvent.click(
                    panel.getByRole('button', { name: /^Sport/ }),
                );
                await userEvent.click(
                    within(
                        await screen.findByRole('dialog', {
                            name: 'Choose a sport',
                        }),
                    ).getByRole('button', { name: /^Walk/ }),
                );
                // The walk's loops wait, so this is the climb of the run's loop, asked for a walk.
                await waitFor(
                    () =>
                        expect(
                            server.sent('POST', '/routes/details').length,
                        ).toBeGreaterThan(before),
                    answer,
                );
                await expect(
                    server.sent('POST', '/routes/details').at(-1)?.body,
                ).toMatchObject({ sport: 'walk' });
                await expect(
                    await panel.findByText(timeLine, {}, answer),
                ).toBeVisible();
                drawTheLoops();
                await drawnAgain(panel);
                await expect(
                    await panel.findByText(timeLine, {}, answer),
                ).toBeVisible();
                watch.stop();
                await expect(watch.seen()).toBe(false);
            },
        );

        await step('Multisport and back shows the same line', async () => {
            const watch = watchFor(panelElement, failed);
            await userEvent.click(
                panel.getByRole('tab', { name: 'Multisport' }),
            );
            await userEvent.click(panel.getByRole('tab', { name: 'Generate' }));
            await expect(
                await panel.findByText(timeLine, {}, answer),
            ).toBeVisible();
            watch.stop();
            await expect(watch.seen()).toBe(false);
        });
    },
};

/** A GPX file of a walk out of Westerlo, one way. */
const fridayWalk = `<?xml version="1.0" encoding="UTF-8"?>
<gpx version="1.1" creator="Storybook">
  <trk><name>Friday walk</name><trkseg>
    <trkpt lat="51.0890" lon="4.9165"></trkpt>
    <trkpt lat="51.0925" lon="4.9260"></trkpt>
    <trkpt lat="51.0950" lon="4.9380"></trkpt>
  </trkseg></trk>
</gpx>`;

/**
 * Late on a November afternoon, the drawn run ends after dark and gets the nudge. A GPX file opened as it is gets
 * none: Lit streets first would swap the file's line for new loops from the pin.
 */
export const NoNudgeForAnOpenedFile: Story = {
    parameters: {
        clock: { now: '2026-11-29T15:15:00Z', timeZone: 'Europe/Brussels' },
    },
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));
        const nudge = { name: 'Use lit streets first' };

        await step('The drawn run gets the nudge', async () => {
            await expect(
                await panel.findByRole('button', nudge, answer),
            ).toBeVisible();
        });

        await step('Open a file and keep it as it is', async () => {
            const input =
                canvasElement.querySelector<HTMLInputElement>(
                    'input[type="file"]',
                );
            await expect(input).not.toBeNull();
            await userEvent.upload(
                input as HTMLInputElement,
                new File([fridayWalk], 'friday-walk.gpx', {
                    type: 'application/gpx+xml',
                }),
            );
            await userEvent.click(
                within(
                    await screen.findByRole(
                        'dialog',
                        { name: 'Friday walk' },
                        answer,
                    ),
                ).getByRole('radio', { name: /^Keep it as it is/ }),
            );
            await expect(
                await panel.findByText('The file as it is.', {}, answer),
            ).toBeVisible();
        });

        await step('The file ends after dark, with no nudge', async () => {
            const daylight = within(
                panel.getByRole('region', { name: 'Daylight' }),
            );
            await expect(
                await daylight.findByText(
                    /^Sunset is at \d\d:\d\d\. Start now and you are there about \d\d:\d\d, after dark\.$/,
                    {},
                    answer,
                ),
            ).toBeVisible();
            await expect(panel.queryByRole('button', nudge)).toBeNull();
        });
    },
};

/**
 * A draft kept before a file's line was marked as one, still on a GPX file opened as it is: its name still comes
 * from the file. Late on a November afternoon the walk ends after dark, and gets no nudge either, so Lit streets
 * first cannot swap the file's line for new loops.
 */
export const NoNudgeForAFileInAnOlderDraft: Story = {
    args: { sport: 'walk', name: 'Friday walk', nameFrom: 'file', loops: 1 },
    parameters: {
        clock: { now: '2026-11-29T15:15:00Z', timeZone: 'Europe/Brussels' },
    },
    play: async ({ canvasElement }) => {
        const panel = within(await panelOf(canvasElement));
        const daylight = within(
            await panel.findByRole('region', { name: 'Daylight' }, answer),
        );

        await expect(
            await daylight.findByText(
                /^Sunset is at \d\d:\d\d\. Start now and you are back about \d\d:\d\d, after dark\.$/,
                {},
                answer,
            ),
        ).toBeVisible();
        await expect(
            panel.queryByRole('button', { name: 'Use lit streets first' }),
        ).toBeNull();
    },
};

/**
 * Build with Follow roads between points off draws straight lines, which Lit streets first does not change, so a
 * line drawn so gets no nudge. Drawn along the roads, it does.
 */
export const NoNudgeForStraightLines: Story = {
    parameters: {
        clock: { now: '2026-11-29T15:15:00Z', timeZone: 'Europe/Brussels' },
    },
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));
        const follow = () =>
            panel.getByRole('switch', { name: 'Follow roads between points' });
        const afterDark =
            /^Sunset is at \d\d:\d\d\. Start now and you are (back|there) about \d\d:\d\d, after dark\.$/;
        const nudge = { name: 'Use lit streets first' };

        await step('Two points, drawn as straight lines', async () => {
            await userEvent.click(panel.getByRole('tab', { name: 'Build' }));
            await userEvent.click(follow());
            await expect(follow()).toHaveAttribute('aria-checked', 'false');
            await addPoint(canvasElement, 'Tongerlo', /^Tongerlo Westerlo/);
            await addPoint(canvasElement, 'Herselt');
            await userEvent.click(
                panel.getByRole('button', { name: /^Draw (route|again)$/ }),
            );
            await waitFor(
                () =>
                    expect(server.sent('POST', '/routes/build')).toHaveLength(
                        1,
                    ),
                answer,
            );
            await expect(
                server.sent('POST', '/routes/build')[0]?.body,
            ).toMatchObject({ follow: false });
            await drawnAgain(panel);
        });

        await step('It ends after dark, with no nudge', async () => {
            const daylight = within(
                panel.getByRole('region', { name: 'Daylight' }),
            );
            await expect(
                await daylight.findByText(afterDark, {}, answer),
            ).toBeVisible();
            await expect(panel.queryByRole('button', nudge)).toBeNull();
        });

        await step('Drawn along the roads, it gets the nudge', async () => {
            await userEvent.click(follow());
            await userEvent.click(
                panel.getByRole('button', { name: 'Draw again' }),
            );
            await waitFor(
                () =>
                    expect(server.sent('POST', '/routes/build')).toHaveLength(
                        2,
                    ),
                answer,
            );
            await expect(
                await panel.findByRole('button', nudge, answer),
            ).toBeVisible();
            await drawnAgain(panel);
        });
    },
};

/**
 * A café with a water tap outside: two stops at one spot. The map draws them as one pill with both icons, so the
 * water is not hidden under the café. Choosing the café from the list puts the ring round the whole pill.
 */
export const StopsAtOneSpot: Story = {
    beforeEach: ({ msw }) => {
        msw.use(
            http.post('/routes/stops', async ({ request }) => {
                const body = (await request.json()) as {
                    coordinates: Coordinate[];
                };
                const [cafe, water, toilet] = stopsAlong(body.coordinates);

                return HttpResponse.json({
                    stops: [
                        { ...cafe, name: 'Mie Maan' },
                        {
                            ...water,
                            distance_metres: cafe?.distance_metres,
                            longitude: cafe?.longitude,
                            latitude: cafe?.latitude,
                        },
                        toilet,
                    ],
                });
            }),
        );
    },
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));

        await step('The café and the water share a spot', async () => {
            await userEvent.click(
                await panel.findByText('Stops on the way (3)', {}, answer),
            );
            await expect(
                panel.getByRole('button', { name: /Mie Maan/ }),
            ).toHaveTextContent('2.8 km');
            await expect(
                panel.getByRole('button', { name: /Water/ }),
            ).toHaveTextContent('2.8 km');
        });

        // The ring reads the pill the map drew, so this needs the map: two pins in one pill, not one pin over another.
        await step('The ring goes round a pill of two', async () => {
            await userEvent.click(
                panel.getByRole('button', { name: /Mie Maan/ }),
            );
            await waitFor(
                () =>
                    expect(
                        canvasElement
                            .querySelector<HTMLElement>('.tw-chosen')
                            ?.style.getPropertyValue('--pins'),
                    ).toBe('2'),
                { timeout: 15_000 },
            );
        });
    },
};

/**
 * A rider picks a sport and a length. Each choice draws again: three loops come back, scaled to the length asked.
 */
export const PlanALoop: Story = {
    args: { loops: 0, sport: 'road', surface: 'paved', distanceKm: 20 },
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));

        await step('Nothing is drawn yet', async () => {
            await expect(panel.getByText('Loop – of 3')).toBeVisible();
            await expect(
                panel.getByRole('button', { name: 'Draw route' }),
            ).toBeEnabled();
        });

        await step('Pick Trail run from the sports', async () => {
            await userEvent.click(
                panel.getByRole('button', { name: /^Sport/ }),
            );
            const sheet = within(
                await screen.findByRole('dialog', { name: 'Choose a sport' }),
            );
            await userEvent.click(
                sheet.getByRole('button', { name: /^Trail run/ }),
            );
            await expect(
                await panel.findByText('Loop 1 of 3', {}, answer),
            ).toBeVisible();
            const asked = server.sent('POST', '/routes/preview').at(-1)?.body;
            await expect(asked).toMatchObject({
                sport: 'trail_run',
                // A trail run starts on dirt (Sport::defaultSurface).
                surface: 'dirt',
                distance_metres: 20_000,
            });
            await expect(
                panel.getByRole('button', { name: /^Sport/ }),
            ).toHaveTextContent('Trail run');
        });

        await step('Set the length to 12 km', async () => {
            await userEvent.click(
                panel.getByRole('button', { name: /^Length/ }),
            );
            const sheet = within(
                await screen.findByRole('dialog', { name: 'Length' }),
            );
            const field = sheet.getByLabelText('Preferred length');
            await userEvent.clear(field);
            await userEvent.type(field, '12');
            await userEvent.click(sheet.getByRole('button', { name: 'Apply' }));
            await waitFor(
                () =>
                    expect(
                        server.sent('POST', '/routes/preview').at(-1)?.body,
                    ).toMatchObject({ distance_metres: 12_000 }),
                answer,
            );
            await expect(
                panel.getByRole('button', { name: /^Length/ }),
            ).toHaveTextContent('12 km');
            await waitFor(
                () =>
                    expect(
                        panel.getByRole('region', { name: 'Result' }),
                    ).toHaveTextContent(/12\.\d km/),
                answer,
            );
        });

        await step('Draw again asks for three new loops', async () => {
            const before = server.sent('POST', '/routes/preview').length;
            await userEvent.click(
                await panel.findByRole(
                    'button',
                    { name: 'Draw again' },
                    answer,
                ),
            );
            await waitFor(
                () =>
                    expect(server.sent('POST', '/routes/preview')).toHaveLength(
                        before + 1,
                    ),
                answer,
            );
            await expect(
                await panel.findByText('Loop 1 of 3', {}, answer),
            ).toBeVisible();
            // The button reads Drawing… until the new loops land, then eases back from its busy look; the story ends
            // once it has, so the accessibility check reads its colours at rest.
            const drawAgain = await panel.findByRole(
                'button',
                { name: 'Draw again' },
                answer,
            );
            await waitFor(() => expect(drawAgain).toBeEnabled(), answer);
            await waitFor(
                () => expect(getComputedStyle(drawAgain).opacity).toBe('1'),
                answer,
            );
        });
    },
};

/**
 * Three loops that are not what the rider wants: Shuffle, beside Draw, asks for three others, tried in directions
 * turned round from the last.
 */
export const ShuffleLoops: Story = {
    args: { loops: 0, sport: 'road', surface: 'paved', distanceKm: 20 },
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));

        await step('Draw three loops', async () => {
            // Nothing to shuffle yet.
            await expect(
                panel.queryByRole('button', {
                    name: 'Shuffle: three other loops',
                }),
            ).not.toBeInTheDocument();
            await userEvent.click(
                panel.getByRole('button', { name: 'Draw route' }),
            );
            await expect(
                await panel.findByText('Loop 1 of 3', {}, answer),
            ).toBeVisible();
            await expect(
                server.sent('POST', '/routes/preview').at(-1)?.body,
            ).toMatchObject({ turn: 0 });
        });

        await step(
            'Shuffle asks for three others, turned further each time',
            async () => {
                for (const turn of [23, 46]) {
                    const shuffle = await panel.findByRole(
                        'button',
                        { name: 'Shuffle: three other loops' },
                        answer,
                    );
                    await waitFor(() => expect(shuffle).toBeEnabled(), answer);
                    await userEvent.click(shuffle);
                    await waitFor(
                        () =>
                            expect(
                                server.sent('POST', '/routes/preview').at(-1)
                                    ?.body,
                            ).toMatchObject({ turn }),
                        answer,
                    );
                }
                await expect(
                    await panel.findByText('Loop 1 of 3', {}, answer),
                ).toBeVisible();
                // The story ends with Draw and Shuffle at rest, so the accessibility check reads their colours.
                const shuffle = panel.getByRole('button', {
                    name: 'Shuffle: three other loops',
                });
                await waitFor(() => expect(shuffle).toBeEnabled(), answer);
                await waitFor(
                    () => expect(getComputedStyle(shuffle).opacity).toBe('1'),
                    answer,
                );
            },
        );
    },
};

/**
 * A rider who wants no more than 50 km sets the length to At most. The Length row says so, and the loops are asked for
 * at or under it.
 */
export const KeepTheLengthAtMost: Story = {
    args: { loops: 0, sport: 'road', surface: 'paved', distanceKm: 20 },
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));

        await step('Pick At most 50 km', async () => {
            await userEvent.click(
                panel.getByRole('button', { name: /^Length/ }),
            );
            const sheet = within(
                await screen.findByRole('dialog', { name: 'Length' }),
            );
            const keep = within(
                sheet.getByRole('radiogroup', { name: 'Keep the length' }),
            );
            await expect(
                keep.getByRole('radio', { name: /^Close to it/ }),
            ).toBeChecked();
            const field = sheet.getByLabelText('Preferred length');
            await userEvent.clear(field);
            await userEvent.type(field, '50');
            await userEvent.click(
                keep.getByRole('radio', { name: /^At most/ }),
            );
            await userEvent.click(sheet.getByRole('button', { name: 'Apply' }));
        });

        await step('The loops are asked for at most 50 km', async () => {
            await waitFor(
                () =>
                    expect(
                        server.sent('POST', '/routes/preview').at(-1)?.body,
                    ).toMatchObject({
                        distance_metres: 50_000,
                        length_bias: 'at_most',
                    }),
                answer,
            );
            await expect(
                panel.getByRole('button', { name: /^Length/ }),
            ).toHaveTextContent('Up to 50 km');
            await expect(
                await panel.findByText('Loop 1 of 3', {}, answer),
            ).toBeVisible();
        });
    },
};

/**
 * Next loop steps through the three loops and back to the first; each brings its own climb and turns. Previous loop
 * steps the other way.
 */
export const StepThroughLoops: Story = {
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));
        const next = panel.getByRole('button', { name: 'Next loop' });
        /** The different lines the planner asked details for so far. */
        const linesAsked = () =>
            new Set(
                server
                    .sent('POST', '/routes/details')
                    .map((sent) => JSON.stringify(sent.body?.coordinates)),
            ).size;

        await step('Loop 1 has its climb and turns', async () => {
            await expect(panel.getByText('Loop 1 of 3')).toBeVisible();
            await panel.findByText('Turns (5)', {}, answer);
            await waitFor(() => expect(linesAsked()).toBe(1), answer);
        });

        await step('Next loop: loop 2, with its own details', async () => {
            await userEvent.click(next);
            await expect(panel.getByText('Loop 2 of 3')).toBeVisible();
            await waitFor(() => expect(linesAsked()).toBe(2), answer);
        });

        await step('Loop 3, then round to loop 1', async () => {
            await userEvent.click(next);
            await expect(panel.getByText('Loop 3 of 3')).toBeVisible();
            await waitFor(() => expect(linesAsked()).toBe(3), answer);
            await userEvent.click(next);
            await expect(panel.getByText('Loop 1 of 3')).toBeVisible();
        });

        await step('Previous loop steps back, round to loop 3', async () => {
            const previous = panel.getByRole('button', {
                name: 'Previous loop',
            });

            await userEvent.click(previous);
            await expect(panel.getByText('Loop 3 of 3')).toBeVisible();
            await userEvent.click(previous);
            await expect(panel.getByText('Loop 2 of 3')).toBeVisible();
        });
    },
};

/** The pencil renames the route; Escape takes the old name back. The device name is the first 15 characters. */
export const RenameRoute: Story = {
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));

        await step('Type a new name and press Enter', async () => {
            await userEvent.click(
                panel.getByRole('button', { name: 'Rename route' }),
            );
            const field = panel.getByRole('textbox', { name: 'Route name' });
            await userEvent.clear(field);
            await userEvent.type(field, 'Tongerlo abbey loop{Enter}');
            await expect(
                panel.getByRole('heading', { name: 'Tongerlo abbey loop' }),
            ).toBeVisible();
            await expect(panel.getByText(/15 of 15 characters/)).toBeVisible();
        });

        await step('Escape keeps the name it had', async () => {
            await userEvent.click(
                panel.getByRole('button', { name: 'Rename route' }),
            );
            const field = panel.getByRole('textbox', { name: 'Route name' });
            await userEvent.clear(field);
            await userEvent.type(field, 'Something else{Escape}');
            await expect(
                panel.getByRole('heading', { name: 'Tongerlo abbey loop' }),
            ).toBeVisible();
        });

        await step('The saved route carries the new name', async () => {
            await userEvent.click(
                panel.getByRole('button', { name: 'Save to profile' }),
            );
            await expect(
                await panel.findByRole('button', { name: 'Saved' }, answer),
            ).toBeDisabled();
            await expect(server.library()[0]?.name).toBe('Tongerlo abbey loop');
        });
    },
};

/** Save to profile keeps the chosen loop in the library and makes its share link. */
export const SaveRoute: Story = {
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));

        await step('Save the chosen loop', async () => {
            await userEvent.click(
                panel.getByRole('button', { name: 'Save to profile' }),
            );
            await expect(
                await panel.findByRole('button', { name: 'Saved' }, answer),
            ).toBeDisabled();
            await expect(
                await panel.findByText(
                    'Saved. Share it from Saved routes.',
                    {},
                    answer,
                ),
            ).toBeVisible();
        });

        await step(
            'The server got the route and gave it a share link',
            async () => {
                const [saved] = server.sent('POST', '/routes/saved');
                await expect(saved?.body).toMatchObject({
                    name: 'Westerlo morning run',
                    sport: 'run',
                    surface: 'paved',
                });
                await expect(server.library()[0]?.url).toMatch(
                    /^\/share\/[0-9a-f-]{36}\?expires=\d+&signature=/,
                );
            },
        );
    },
};

/**
 * Send to device, Wahoo: the planner saves the route first, then sends it to the connected Wahoo account. Ride with
 * GPS is not connected, so the Karoo asks to connect it.
 */
export const SendToDevice: Story = {
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));

        await step('Open Send to device and pick Wahoo', async () => {
            await userEvent.click(
                panel.getByRole('button', { name: 'Send to device' }),
            );
            const dialog = within(
                await screen.findByRole('dialog', { name: 'Send to device' }),
            );
            await userEvent.click(
                dialog.getByRole('button', { name: 'Wahoo' }),
            );
            await expect(
                dialog.getByRole('button', { name: 'Wahoo' }),
            ).toHaveAttribute('aria-pressed', 'true');
        });

        await step('Send it in one tap', async () => {
            const dialog = within(
                screen.getByRole('dialog', { name: 'Send to device' }),
            );
            await userEvent.click(
                dialog.getByRole('button', { name: 'Send to Wahoo' }),
            );
            // Saving first draws the shared link's picture of the map in the
            // background, which takes a while on a busy CI runner.
            await expect(
                await dialog.findByText(/In your Wahoo app/, {}, slowAnswer),
            ).toBeVisible();
            const [saved] = server.sent('POST', '/routes/saved');
            const [sent] = server.sent('POST', /\/send\/wahoo$/);
            await expect(saved).toBeDefined();
            await expect(sent?.path).toBe(
                `/routes/saved/${server.library()[0]?.id}/send/wahoo`,
            );
            await expect(
                dialog.getByRole('button', { name: 'Send to Wahoo again' }),
            ).toBeVisible();
        });

        await step('A Karoo needs Ride with GPS connected first', async () => {
            const dialog = within(
                screen.getByRole('dialog', { name: 'Send to device' }),
            );
            await userEvent.click(
                dialog.getByRole('button', { name: 'Hammerhead Karoo' }),
            );
            await expect(
                dialog.getByRole('button', { name: 'Connect Ride with GPS' }),
            ).toBeVisible();
        });
    },
};

let downloads: ReturnType<typeof catchDownloads> = {
    files: [],
    restore: () => {},
};

/**
 * Export GPX builds the file in the browser, with the heights and stops; Download FIT asks the server for the
 * course. The story catches both files instead of saving them.
 */
export const ExportFiles: Story = {
    beforeEach: () => {
        downloads = catchDownloads();

        return downloads.restore;
    },
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));

        await step('Export GPX', async () => {
            await panel.findByText('Turns (5)', {}, answer);
            await userEvent.click(
                panel.getByRole('button', { name: 'Export GPX' }),
            );
            const gpx = downloads.files.find(
                (file) => file.filename === 'traceway.gpx',
            );
            await expect(gpx?.blob?.type).toBe('application/gpx+xml');
            const body = (await gpx?.blob?.text()) ?? '';
            await expect(body).toContain('<name>Westerlo morning run</name>');
            await expect(body.match(/<trkpt /g)).toHaveLength(12);
        });

        await step('Download FIT for a Garmin', async () => {
            await userEvent.click(
                panel.getByRole('button', { name: 'Send to device' }),
            );
            const dialog = within(
                await screen.findByRole('dialog', { name: 'Send to device' }),
            );
            await userEvent.click(
                dialog.getByRole('button', { name: 'Garmin' }),
            );
            await userEvent.click(
                dialog.getByRole('button', { name: 'Download FIT' }),
            );
            await waitFor(
                () =>
                    expect(
                        downloads.files.some(
                            (file) => file.filename === 'traceway.fit',
                        ),
                    ).toBe(true),
                answer,
            );
            await expect(
                server.sent('POST', '/routes/fit')[0]?.body,
            ).toMatchObject({ name: 'Westerlo morning run', sport: 'run' });
            const fit = downloads.files.find(
                (file) => file.filename === 'traceway.fit',
            );
            const bytes = new Uint8Array(
                (await fit?.blob?.arrayBuffer()) ?? new ArrayBuffer(0),
            );
            // A FIT file says so in bytes 8 to 11.
            await expect(String.fromCharCode(...bytes.slice(8, 12))).toBe(
                '.FIT',
            );
            await userEvent.keyboard('{Escape}');
        });

        await step('A file out asks for a hand with the hosting', async () => {
            await expect(
                await panel.findByText(
                    /Glad it helped\? Traceway is free\./,
                    {},
                    answer,
                ),
            ).toBeVisible();
        });
    },
};

/** Search finds Tongerlo through the server; the card on the map moves the start there. */
export const SearchAPlace: Story = {
    args: { loops: 0 },
    play: async ({ canvasElement, step }) => {
        const canvas = within(canvasElement);
        const panel = within(await panelOf(canvasElement));

        await step('Ask for a new start', async () => {
            await userEvent.click(
                panel.getByRole('button', { name: /^Start/ }),
            );
            const search = await canvas.findByRole('combobox', {
                name: 'Search for your start',
            });
            await waitFor(() => expect(search).toHaveFocus());
            await userEvent.type(search, 'Tongerlo{Enter}');
        });

        await step('The server finds the town', async () => {
            await expect(
                await canvas.findByRole(
                    'option',
                    { name: /^Tongerlo Westerlo, Antwerp, Belgium$/ },
                    answer,
                ),
            ).toBeVisible();
            await expect(
                server.sent('POST', '/routes/places')[0]?.body,
            ).toMatchObject({ query: 'Tongerlo' });
        });

        await step('Start there', async () => {
            await userEvent.click(
                canvas.getByRole('option', {
                    name: /^Tongerlo Westerlo, Antwerp, Belgium$/,
                }),
            );
            const card = within(
                await canvas.findByRole('dialog', { name: 'Tongerlo' }, answer),
            );
            await userEvent.click(
                await card.findByRole('button', { name: 'Start here' }, answer),
            );
            await expect(
                panel.getByRole('button', { name: /^Start/ }),
            ).toHaveTextContent('Tongerlo');
        });
    },
};

/**
 * A rider with a loop drawn searches for a place before the map has finished loading. The map frames the loop once
 * it loads, but not over the place the rider asked for, and the card asks what to do there as soon as the road is
 * found. It never waits on a road it stopped looking for.
 */
export const SearchWhileTheMapLoads: Story = {
    play: async ({ canvasElement, step }) => {
        const canvas = within(canvasElement);
        const panel = within(await panelOf(canvasElement));

        await step('Search for Tongerlo at once', async () => {
            await userEvent.click(
                panel.getByRole('button', { name: /^Start/ }),
            );
            const search = await canvas.findByRole('combobox', {
                name: 'Search for your start',
            });
            await userEvent.type(search, 'Tongerlo{Enter}');
            await userEvent.click(
                await canvas.findByRole(
                    'option',
                    { name: /^Tongerlo Westerlo, Antwerp, Belgium$/ },
                    answer,
                ),
            );
        });

        await step('The card offers to start there', async () => {
            const card = within(
                await canvas.findByRole('dialog', { name: 'Tongerlo' }, answer),
            );
            await expect(
                await card.findByRole('button', { name: 'Start here' }, answer),
            ).toBeVisible();
        });
    },
};

/**
 * The map box changes size while a card is open, as it does when the panel beside it fills with the climb and the
 * turns. The map shows the same place, so the card stays and still offers to start there.
 */
export const CardStaysWhenTheMapResizes: Story = {
    args: { loops: 0 },
    play: async ({ canvasElement, step }) => {
        const canvas = within(canvasElement);
        const panel = within(await panelOf(canvasElement));

        await step('Search for Tongerlo', async () => {
            await userEvent.click(
                panel.getByRole('button', { name: /^Start/ }),
            );
            const search = await canvas.findByRole('combobox', {
                name: 'Search for your start',
            });
            await userEvent.type(search, 'Tongerlo{Enter}');
            await userEvent.click(
                await canvas.findByRole(
                    'option',
                    { name: /^Tongerlo Westerlo, Antwerp, Belgium$/ },
                    answer,
                ),
            );
            await expect(
                await within(
                    await canvas.findByRole(
                        'dialog',
                        { name: 'Tongerlo' },
                        answer,
                    ),
                ).findByRole('button', { name: 'Start here' }, answer),
            ).toBeVisible();
        });

        await step('The map box shrinks, and the card stays', async () => {
            const map =
                canvasElement.querySelector<HTMLElement>('.maplibregl-map');
            const height = map?.getBoundingClientRect().height ?? 0;
            map?.style.setProperty(
                'height',
                `${Math.round(height * 0.8)}px`,
                'important',
            );
            // The map resizes on the next frames; the card must still be there after.
            await waitFor(
                () =>
                    expect(
                        canvasElement.querySelector('canvas')?.clientHeight,
                    ).toBe(Math.round(height * 0.8)),
                answer,
            );
            await new Promise((resolve) => setTimeout(resolve, 300));
            await expect(
                within(
                    canvas.getByRole('dialog', { name: 'Tongerlo' }),
                ).getByRole('button', { name: 'Start here' }),
            ).toBeVisible();
            map?.style.removeProperty('height');
        });
    },
};

/** A town typed on the home page: the planner finds it on arrival and opens its card, ready to start there. */
export const ArriveWithATown: Story = {
    name: 'Arrive with a town',
    args: { draft: false, near: 'Tongerlo' },
    play: async ({ canvasElement }) => {
        const canvas = within(canvasElement);
        const card = within(
            await canvas.findByRole('dialog', { name: 'Tongerlo' }, answer),
        );

        await expect(
            await card.findByRole('button', { name: 'Start here' }, answer),
        ).toBeVisible();
        await expect(
            server.sent('POST', '/routes/places')[0]?.body,
        ).toMatchObject({ query: 'Tongerlo' });
    },
};

/**
 * A new rider who typed a town on the home page: the tour goes first, so it never covers the town's card. Closing
 * the tour searches the town and opens its card.
 */
export const ArriveWithATownOnAFirstVisit: Story = {
    name: 'Arrive with a town on a first visit',
    args: { draft: false, showTour: true, near: 'Tongerlo' },
    play: async ({ canvasElement, step }) => {
        const canvas = within(canvasElement);

        await step('The tour opens, and the town waits', async () => {
            await expect(await tourCard()).toHaveAccessibleName(
                'Welcome to Traceway',
            );
            await expect(server.sent('POST', '/routes/places')).toHaveLength(0);
        });

        await step('Closing the tour finds the town', async () => {
            await userEvent.click(
                screen.getByRole('button', { name: 'Close the tour' }),
            );
            const card = within(
                await canvas.findByRole('dialog', { name: 'Tongerlo' }, answer),
            );
            await expect(
                await card.findByRole('button', { name: 'Start here' }, answer),
            ).toBeVisible();
        });
    },
};

/** A town the search cannot find stays in the search, which says so. */
export const ArriveWithATownNotFound: Story = {
    name: 'Arrive with a town not found',
    args: { draft: false, near: 'Qwxzy' },
    play: async ({ canvasElement }) => {
        const canvas = within(canvasElement);

        await expect(
            await canvas.findByText(/Nothing found for “Qwxzy”/, {}, answer),
        ).toBeVisible();
        await expect(
            canvas.getByRole('combobox', { name: /Search/ }),
        ).toHaveValue('Qwxzy');
    },
};

/** Where the rider's device says they are: Tongerlo, a few kilometres from the draft's start in Westerlo. */
const tongerlo = { longitude: 4.9545, latitude: 51.0985 };
/** The points the planner asked a name for, in the story that runs now. */
let named: { longitude: unknown; latitude: unknown }[] = [];
/** How often the planner asked the device where it is. */
let located = 0;

/**
 * A rider opens a draft that starts in Westerlo and taps Find my location. The start moves to Tongerlo and the
 * Start row says Tongerlo. The planner never asks the name of the draft's old start again: that answer could come
 * in last and put the old name back.
 */
export const FindMyLocation: Story = {
    beforeEach: ({ msw }) => {
        named = [];
        located = 0;
        msw.use(
            http.post('/routes/place', async ({ request }) => {
                const body = (await request.json()) as Record<string, unknown>;
                named.push({
                    longitude: body.longitude,
                    latitude: body.latitude,
                });

                return HttpResponse.json({ name: 'Tongerlo' });
            }),
        );
        const geolocation = window.navigator.geolocation;
        const { getCurrentPosition } = geolocation;
        geolocation.getCurrentPosition = (success) => {
            located += 1;
            success({
                coords: {
                    ...tongerlo,
                    accuracy: 10,
                    altitude: null,
                    altitudeAccuracy: null,
                    heading: null,
                    speed: null,
                },
                timestamp: Date.now(),
            } as GeolocationPosition);
        };

        return () => {
            geolocation.getCurrentPosition = getCurrentPosition;
        };
    },
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));
        const ask = within(panel.getByRole('region', { name: 'Ask' }));
        const start = ask.getByRole('button', { name: /^Start/ });

        await step('The draft starts in Westerlo', async () => {
            await expect(start).toHaveTextContent('Westerlo');
        });

        await step('Find my location moves the start to Tongerlo', async () => {
            const locate = await within(canvasElement).findByRole('button', {
                name: 'Find my location',
            });

            // The map's own locate control finishes setting up just after the map is made; until then a tap
            // does nothing, so tap until the device is asked.
            await waitFor(async () => {
                await userEvent.click(locate);
                await expect(located).toBeGreaterThan(0);
            }, answer);
            await waitFor(
                () => expect(start).toHaveTextContent('Tongerlo'),
                answer,
            );
        });

        await step('Only the new start is named', async () => {
            await expect(
                named.filter(
                    (point) =>
                        point.longitude === plannerDraft.longitude &&
                        point.latitude === plannerDraft.latitude,
                ),
            ).toHaveLength(0);
        });
    },
};

/** Multisport draws a brick from the transition: a 40 km ride, then a 5 km run, each leg with its own climb. */
export const Multisport: Story = {
    args: { loops: 0 },
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));

        await step('Switch to Multisport and draw', async () => {
            await userEvent.click(
                panel.getByRole('tab', { name: 'Multisport' }),
            );
            await userEvent.click(
                panel.getByRole('button', { name: 'Draw route' }),
            );
            const asked = await waitFor(() => {
                const [sent] = server.sent('POST', '/routes/multisport');
                expect(sent).toBeDefined();

                return sent?.body;
            }, answer);
            await expect(asked).toMatchObject({
                layout: 'loops',
                legs: [
                    { sport: 'road', distance_metres: 40_000 },
                    { sport: 'run', distance_metres: 5000 },
                ],
            });
        });

        await step('Both legs come back, in order', async () => {
            const result = within(
                panel.getByRole('region', { name: 'Result' }),
            );
            await waitFor(
                () => expect(result.getAllByRole('listitem')).toHaveLength(2),
                answer,
            );
            const [ride, run] = result.getAllByRole('listitem');
            await expect(ride).toHaveTextContent(/Road\s*40\.\d km/);
            await expect(run).toHaveTextContent(/Run\s*5\.\d km/);
        });

        await step('Show the run leg’s climb', async () => {
            const tab = await panel.findByRole(
                'tab',
                { name: '2 Run' },
                answer,
            );
            await userEvent.click(tab);
            await expect(tab).toHaveAttribute('aria-selected', 'true');
        });

        await step('The daylight line gives the sun alone', async () => {
            const daylight = await panel.findByRole(
                'region',
                { name: 'Daylight' },
                answer,
            );
            await expect(daylight).toHaveTextContent(
                /^Sunset is at \d\d:\d\d\.$/,
            );
        });
    },
};

/** The routing engine found nothing: the planner says why, and the rider can try again. */
export const NoLoopCameBack: Story = {
    args: { loops: 0 },
    beforeEach: ({ msw }) => {
        msw.use(noLoopFromThatPin);
    },
    play: async ({ canvasElement }) => {
        const panel = within(await panelOf(canvasElement));

        await userEvent.click(
            panel.getByRole('button', { name: 'Draw route' }),
        );
        await expect(
            await panel.findByText(
                'No loop came back from that pin. Try another spot or a different distance.',
                {},
                answer,
            ),
        ).toBeVisible();
        await expect(
            panel.getByRole('button', { name: 'Draw route' }),
        ).toBeEnabled();
    },
};

/** The map's own keyboard: Enter taps the cross in the middle, wherever a tap would land. */
async function tapMapCentre(canvasElement: HTMLElement): Promise<void> {
    const map = await within(canvasElement).findByLabelText(
        /^Map\. Arrow keys move it/,
        {},
        { timeout: 10_000 },
    );

    map.focus();
    await userEvent.keyboard('{Enter}');
}

/**
 * A track that is mapped fine but rides badly. The rider taps Avoid a road, then the road: Traceway keeps it for
 * them, says so, and plans the loops again around it. Undo lets it back in.
 */
export const AvoidARoad: Story = {
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));

        await expect(
            await panel.findByText('Loop 1 of 3', {}, answer),
        ).toBeVisible();

        await step('Avoid a road waits for a tap on the map', async () => {
            const pick = panel.getByRole('button', { name: 'Avoid a road' });
            await userEvent.click(pick);
            await expect(pick).toHaveAttribute('aria-pressed', 'true');
        });

        await step('A tap on the road avoids it and plans again', async () => {
            const before = server.sent('POST', '/routes/preview').length;
            await tapMapCentre(canvasElement);
            await expect(
                await panel.findByRole(
                    'button',
                    { name: 'Remove Netepad' },
                    answer,
                ),
            ).toBeVisible();
            await expect(
                server.sent('POST', '/routes/avoided').at(-1)?.body,
            ).toMatchObject({
                sport: plannerDraftDefaults.sport,
                surface: plannerDraftDefaults.surface,
            });
            await waitFor(
                () =>
                    expect(server.sent('POST', '/routes/preview')).toHaveLength(
                        before + 1,
                    ),
                answer,
            );
            await expect(
                await within(canvasElement).findByRole(
                    'group',
                    { name: 'Last change' },
                    answer,
                ),
            ).toHaveTextContent('Avoiding Netepad');
        });

        await step('Undo lets the road back in', async () => {
            await userEvent.click(
                await within(canvasElement).findByRole(
                    'button',
                    { name: 'Undo' },
                    answer,
                ),
            );
            await waitFor(
                () =>
                    expect(
                        server.sent('DELETE', /^\/routes\/avoided\//),
                    ).toHaveLength(1),
                answer,
            );
            await waitFor(
                () => expect(server.avoided()).toHaveLength(0),
                answer,
            );
            await expect(
                panel.queryByRole('button', { name: 'Remove Netepad' }),
            ).not.toBeInTheDocument();
        });
    },
};

/**
 * A rider who avoids Zandstraat lets it back in from the panel, and the legs of the loop that pass it are planned
 * again, as they are when a road is avoided. Undo avoids it once more, for the gravel ride it was first found on,
 * whatever the planner is set to now.
 */
export const StopAvoiding: Story = {
    args: { avoided: true },
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));

        // Loops the server drew carry their stops, so only the legs by the road are planned again.
        await drawFreshLoops(canvasElement);

        await step(
            'Remove lets it back in, and the legs by it are planned again',
            async () => {
                const previews = server.sent('POST', '/routes/preview').length;
                const reshapes = server.sent('POST', '/routes/reshape').length;
                const result = panel.getByRole('region', { name: 'Result' });
                const tall = result.getBoundingClientRect().height;
                await userEvent.click(
                    panel.getByRole('button', { name: 'Remove Zandstraat' }),
                );
                // While the climb and the turns load again, their place keeps its height, so the panel does
                // not jump and a second click does not land on Save.
                await panel.findByRole(
                    'status',
                    { name: 'Reading the climb and the turns' },
                    answer,
                );
                await expect(
                    result.getBoundingClientRect().height,
                ).toBeGreaterThanOrEqual(tall - 1);
                await expect(
                    await within(canvasElement).findByRole(
                        'group',
                        { name: 'Last change' },
                        answer,
                    ),
                ).toHaveTextContent('Zandstraat back in your plans');
                await expect(server.avoided()).toHaveLength(0);
                // The legs that go round the road are planned again, so the loop may use it now. The other
                // loops stay.
                await waitFor(
                    () =>
                        expect(
                            server.sent('POST', '/routes/reshape'),
                        ).toHaveLength(reshapes + 1),
                    answer,
                );
                await expect(
                    server.sent('POST', '/routes/reshape').at(-1)?.body,
                ).toMatchObject({ change: { kind: 'reroute' } });
                await expect(
                    server.sent('POST', '/routes/preview'),
                ).toHaveLength(previews);
                await expect(
                    panel.getByText(
                        /Avoid it, and Traceway skips it on every plan/,
                    ),
                ).toBeVisible();
            },
        );

        await step(
            'Undo avoids it again, for the sport it was found for',
            async () => {
                await userEvent.click(
                    await within(canvasElement).findByRole(
                        'button',
                        { name: 'Undo' },
                        answer,
                    ),
                );
                await expect(
                    await panel.findByRole(
                        'button',
                        { name: 'Remove Zandstraat' },
                        answer,
                    ),
                ).toBeVisible();
                await waitFor(
                    () =>
                        expect(
                            server.sent('POST', '/routes/avoided').at(-1)?.body,
                        ).toMatchObject({ sport: 'gravel', surface: 'mixed' }),
                    answer,
                );
                await waitFor(
                    () => expect(server.avoided()).toHaveLength(1),
                    answer,
                );
            },
        );
    },
};

/**
 * Draws the loops again, so they come from the mock server with the stops they were planned through. A loop kept
 * from before Traceway kept its stops is drawn again whole instead of bent.
 */
async function drawFreshLoops(canvasElement: HTMLElement): Promise<void> {
    const panel = within(await panelOf(canvasElement));
    const before = server.sent('POST', '/routes/preview').length;

    await userEvent.click(
        await panel.findByRole(
            'button',
            { name: /^Draw (route|again)$/ },
            answer,
        ),
    );
    await waitFor(
        () =>
            expect(server.sent('POST', '/routes/preview')).toHaveLength(
                before + 1,
            ),
        answer,
    );
    await expect(
        await panel.findByText('Loop 1 of 3', {}, answer),
    ).toBeVisible();
    await waitFor(
        () =>
            expect(
                panel.getByRole('button', { name: 'Draw again' }),
            ).toBeEnabled(),
        answer,
    );
}

/**
 * Picks a place to pass from the search, and the button the tap card offers once it found the road. The card is
 * drawn again when the road is found, so the button is looked up in the card on the page then, not the first one.
 */
async function placeToPass(
    canvasElement: HTMLElement,
    place: string,
    action: string,
    option: RegExp = new RegExp(`^${place} `),
): Promise<HTMLElement> {
    const canvas = within(canvasElement);
    const panel = within(await panelOf(canvasElement));

    await userEvent.click(panel.getByRole('button', { name: /^Via/ }));
    const search = await canvas.findByRole('combobox', {
        name: 'Search for a place to pass',
    });
    await userEvent.clear(search);
    await userEvent.type(search, `${place}{Enter}`);
    await userEvent.click(
        await canvas.findByRole('option', { name: option }, answer),
    );

    return cardButton(canvasElement, place, action);
}

/** A button on the tap card for a place, as the card is now. */
function cardButton(
    canvasElement: HTMLElement,
    place: string,
    action: string,
): Promise<HTMLElement> {
    const canvas = within(canvasElement);

    return waitFor(
        () =>
            within(canvas.getByRole('dialog', { name: place })).getByRole(
                'button',
                { name: action },
            ),
        answer,
    );
}

/**
 * Go via here bends the loop that is drawn: the stop nearest Tongerlo moves there, and only the roads on either
 * side of it are planned again. The rest of the loop stays, and no new loops are asked for. New loops through here,
 * on the same card, is there for a rider who wants fresh ones.
 */
export const NudgeTheLoop: Story = {
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));

        await drawFreshLoops(canvasElement);
        const before = server.sent('POST', '/routes/preview').length;

        await step('Go via Tongerlo', async () => {
            const go = await placeToPass(
                canvasElement,
                'Tongerlo',
                'Go via here',
                /^Tongerlo Westerlo/,
            );
            await expect(
                await cardButton(
                    canvasElement,
                    'Tongerlo',
                    'New loops through here',
                ),
            ).toBeVisible();
            await userEvent.click(go);
        });

        await step('Only the stop and its two legs change', async () => {
            await waitFor(
                () =>
                    expect(server.sent('POST', '/routes/reshape')).toHaveLength(
                        1,
                    ),
                answer,
            );
            const asked = server.sent('POST', '/routes/reshape')[0]?.body;
            await expect(asked).toMatchObject({
                mode: 'loop',
                change: { kind: 'move' },
            });
            await expect(
                await panel.findByText(
                    'Only the roads around it changed. The rest of the loop stays.',
                    {},
                    answer,
                ),
            ).toBeVisible();
            await expect(server.sent('POST', '/routes/preview')).toHaveLength(
                before,
            );
        });

        await step('No via keeps the loop as it is', async () => {
            const canvas = within(canvasElement);
            await userEvent.click(panel.getByRole('button', { name: /^Via/ }));
            const search = await canvas.findByRole('combobox', {
                name: 'Search for a place to pass',
            });
            await userEvent.clear(search);
            await userEvent.click(
                await canvas.findByRole('option', { name: /^No via/ }, answer),
            );
            await expect(
                await panel.findByText(
                    'Via removed. The loop stays as it is: Draw again for new loops.',
                    {},
                    answer,
                ),
            ).toBeVisible();
            await expect(server.sent('POST', '/routes/preview')).toHaveLength(
                before,
            );
        });

        await step(
            'Undo brings the via back, without asking the server',
            async () => {
                await userEvent.click(
                    within(canvasElement).getByRole('button', { name: 'Undo' }),
                );
                await expect(
                    within(canvasElement).getByRole('group', {
                        name: 'Last change',
                    }),
                ).toHaveTextContent('Undone: Via removed');
                await expect(
                    panel.getByRole('button', { name: /^Via/ }),
                ).toHaveTextContent('Tongerlo');
                await expect(
                    server.sent('POST', '/routes/reshape'),
                ).toHaveLength(1);
            },
        );
    },
};

/** The routing engine could not bend the loop there: new loops through the place are drawn instead. */
export const NudgeFails: Story = {
    beforeEach: ({ msw }) => {
        msw.use(
            http.post('/routes/reshape', () =>
                HttpResponse.json(
                    {
                        message:
                            'The roads around that point did not join up. Try a spot closer to a road.',
                    },
                    { status: 502 },
                ),
            ),
        );
    },
    play: async ({ canvasElement }) => {
        await drawFreshLoops(canvasElement);
        const before = server.sent('POST', '/routes/preview').length;
        await userEvent.click(
            await placeToPass(canvasElement, 'Herselt', 'Go via here'),
        );
        await waitFor(
            () =>
                expect(server.sent('POST', '/routes/preview')).toHaveLength(
                    before + 1,
                ),
            answer,
        );
        await expect(
            server.sent('POST', '/routes/preview').at(-1)?.body,
        ).toHaveProperty('via_latitude');
    },
};

/**
 * Bending the loop to a place out of its way makes it much longer than asked: the planner says so, and New loops through here
 * asks for fresh loops that pass it.
 */
export const NudgeTooFar: Story = {
    beforeEach: ({ msw }) => {
        msw.use(
            http.post('/routes/reshape', async ({ request }) => {
                const body = (await request.json()) as {
                    line: [number, number][];
                    waypoints: [number, number][];
                };

                return HttpResponse.json({
                    distance_metres: 41_000,
                    ascent_metres: 0,
                    coordinates: body.line,
                    waypoints: body.waypoints,
                    changed_legs: [1, 2],
                    reverse_share: 0,
                    doubled_metres: 0,
                    crosses_avoided: [],
                });
            }),
        );
    },
    play: async ({ canvasElement, args, step }) => {
        const panel = within(await panelOf(canvasElement));

        await drawFreshLoops(canvasElement);

        await step('Go via Herselt, to the south', async () => {
            await userEvent.click(
                await placeToPass(canvasElement, 'Herselt', 'Go via here'),
            );
        });

        await step('The planner says the loop grew', async () => {
            await expect(
                await panel.findByText(
                    `This loop is now 41.0 km. New loops through here keep closer to ${args.distanceKm} km.`,
                    {},
                    answer,
                ),
            ).toBeVisible();
        });

        await step('New loops through here asks for fresh loops', async () => {
            const before = server.sent('POST', '/routes/preview').length;
            await userEvent.click(
                panel.getByRole('button', { name: 'New loops through here' }),
            );
            await waitFor(
                () =>
                    expect(server.sent('POST', '/routes/preview')).toHaveLength(
                        before + 1,
                    ),
                answer,
            );
            await expect(
                server.sent('POST', '/routes/preview').at(-1)?.body,
            ).toHaveProperty('via_latitude');
        });
    },
};

/**
 * The bent loop keeps its length but now rides 1.2 km back down a road it already used. That is a small share of
 * the loop, yet more than the start street may ride twice, so the planner says so.
 */
export const NudgeRidesBack: Story = {
    beforeEach: ({ msw, args }) => {
        msw.use(
            http.post('/routes/reshape', async ({ request }) => {
                const body = (await request.json()) as {
                    line: [number, number][];
                    waypoints: [number, number][];
                };

                return HttpResponse.json({
                    distance_metres: args.distanceKm * 1000 + 500,
                    ascent_metres: 0,
                    coordinates: body.line,
                    waypoints: body.waypoints,
                    changed_legs: [1, 2],
                    reverse_share: 0.05,
                    doubled_metres: 1_200,
                    crosses_avoided: [],
                });
            }),
        );
    },
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));

        await drawFreshLoops(canvasElement);

        await step('Go via Herselt', async () => {
            await userEvent.click(
                await placeToPass(canvasElement, 'Herselt', 'Go via here'),
            );
        });

        await step('The planner says the loop rides back', async () => {
            await expect(
                await panel.findByText(
                    'This loop now rides back on itself for part of the way. New loops through here may not.',
                    {},
                    answer,
                ),
            ).toBeVisible();
            await expect(
                panel.getByRole('button', { name: 'New loops through here' }),
            ).toBeVisible();
        });
    },
};

/**
 * Avoiding a road the chosen loop rides plans again only the leg that uses it. The road here is a short stretch
 * half way along the loop's second leg.
 */
export const AvoidKeepsTheLoop: Story = {
    beforeEach: ({ msw }) => {
        msw.use(
            http.post('/routes/avoided', () => {
                const loop = server.drawn()[0] ?? [];
                const last = loop.length - 1;
                const at = Math.round(last * 0.375);
                const from = loop[at] ?? [0, 0];
                const to = loop[at + 1] ?? from;
                const middle: [number, number] = [
                    (from[0] + to[0]) / 2,
                    (from[1] + to[1]) / 2,
                ];

                return HttpResponse.json(
                    {
                        id: '0199f2a4-6c1b-7d3e-9a8f-4b4c6d8e0f31',
                        name: 'Kempenweg',
                        latitude: middle[1],
                        longitude: middle[0],
                        shape: [from, middle],
                        sport: 'road',
                        surface: 'paved',
                    },
                    { status: 201 },
                );
            }),
        );
    },
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));

        await drawFreshLoops(canvasElement);
        const before = server.sent('POST', '/routes/preview').length;

        await step('Avoid the road', async () => {
            await userEvent.click(
                panel.getByRole('button', { name: 'Avoid a road' }),
            );
            await tapMapCentre(canvasElement);
            await expect(
                await panel.findByRole(
                    'button',
                    { name: 'Remove Kempenweg' },
                    answer,
                ),
            ).toBeVisible();
        });

        await step('Only the leg that uses it is planned again', async () => {
            await waitFor(
                () =>
                    expect(server.sent('POST', '/routes/reshape')).toHaveLength(
                        1,
                    ),
                answer,
            );
            await expect(
                server.sent('POST', '/routes/reshape')[0]?.body,
            ).toMatchObject({
                mode: 'loop',
                change: { kind: 'reroute', legs: [1] },
            });
            await expect(server.sent('POST', '/routes/preview')).toHaveLength(
                before,
            );
        });
    },
};

/** Adds a Build point from the search. */
async function addPoint(
    canvasElement: HTMLElement,
    place: string,
    option: RegExp = new RegExp(`^${place} `),
): Promise<void> {
    const canvas = within(canvasElement);
    const search = await canvas.findByRole('combobox', {
        name: 'Search for a point to add',
    });
    await userEvent.clear(search);
    await userEvent.type(search, `${place}{Enter}`);
    await userEvent.click(
        await canvas.findByRole('option', { name: option }, answer),
    );
    await userEvent.click(
        await cardButton(canvasElement, place, 'Add a point here'),
    );
}

/** Build with two points from the search, drawn along the roads. */
async function drawTwoPoints(canvasElement: HTMLElement): Promise<void> {
    const panel = within(await panelOf(canvasElement));

    await userEvent.click(panel.getByRole('tab', { name: 'Build' }));
    await addPoint(canvasElement, 'Tongerlo', /^Tongerlo Westerlo/);
    await addPoint(canvasElement, 'Herselt');
    await userEvent.click(
        panel.getByRole('button', { name: /^Draw (route|again)$/ }),
    );
    await waitFor(
        () => expect(server.sent('POST', '/routes/build')).toHaveLength(1),
        answer,
    );
    await waitFor(
        () =>
            expect(
                panel.getByRole('button', { name: 'Draw again' }),
            ).toBeEnabled(),
        answer,
    );
}

/**
 * Build keeps the roads it drew. Once a route is drawn, a new point plans only the way to it and home from it; the
 * whole route is not asked for again.
 */
export const BuildKeepsTheRoute: Story = {
    play: async ({ canvasElement, step }) => {
        const panel = within(await panelOf(canvasElement));

        await step('Two points, then Draw', async () => {
            await drawTwoPoints(canvasElement);
        });

        await step('A third point plans only its own legs', async () => {
            await addPoint(canvasElement, 'Westerlo');
            await waitFor(
                () =>
                    expect(server.sent('POST', '/routes/reshape')).toHaveLength(
                        1,
                    ),
                answer,
            );
            await expect(
                server.sent('POST', '/routes/reshape')[0]?.body,
            ).toMatchObject({
                mode: 'build',
                change: { kind: 'insert', index: 3 },
            });
            await expect(
                await panel.findByText(
                    'Only the roads around that point changed.',
                    {},
                    answer,
                ),
            ).toBeVisible();
        });
    },
};

/** Build: a removed point joins its two neighbours, and only the leg between them is planned again. */
export const BuildRemovesAPoint: Story = {
    play: async ({ canvasElement, step }) => {
        const canvas = within(canvasElement);
        const panel = within(await panelOf(canvasElement));

        await step('Two points, then Draw', async () => {
            await drawTwoPoints(canvasElement);
        });

        await step(
            'Removing the first point joins its neighbours',
            async () => {
                await userEvent.click(
                    panel.getByRole('button', { name: 'Remove point 1' }),
                );
                await waitFor(
                    () =>
                        expect(
                            server.sent('POST', '/routes/reshape'),
                        ).toHaveLength(1),
                    answer,
                );
                await expect(
                    server.sent('POST', '/routes/reshape')[0]?.body,
                ).toMatchObject({ change: { kind: 'remove', index: 1 } });
                await expect(
                    await canvas.findByRole(
                        'group',
                        { name: 'Last change' },
                        answer,
                    ),
                ).toHaveTextContent('Point removed');
                await expect(server.sent('POST', '/routes/build')).toHaveLength(
                    1,
                );
            },
        );
    },
};

/**
 * Undo in Build goes back one change at a time and Redo puts a change back, from the bar or with Ctrl+Z and
 * Ctrl+Shift+Z. Neither asks the server for anything: the route each change drew comes back with it.
 */
export const UndoAndRedoInBuild: Story = {
    play: async ({ canvasElement, step }) => {
        const canvas = within(canvasElement);
        const panel = within(await panelOf(canvasElement));
        const second = () =>
            panel.queryByRole('button', { name: 'Remove point 2' });

        await step('Two points, drawn, and the first removed', async () => {
            await drawTwoPoints(canvasElement);
            await userEvent.click(
                panel.getByRole('button', { name: 'Remove point 1' }),
            );
            await waitFor(() => expect(second()).not.toBeInTheDocument());
        });

        await step('Undo twice, then Redo once', async () => {
            await userEvent.click(canvas.getByRole('button', { name: 'Undo' }));
            await waitFor(() => expect(second()).toBeVisible(), answer);
            await userEvent.click(canvas.getByRole('button', { name: 'Undo' }));
            await waitFor(() => expect(second()).not.toBeInTheDocument());
            await userEvent.click(canvas.getByRole('button', { name: 'Redo' }));
            await waitFor(() => expect(second()).toBeVisible(), answer);
        });

        await step('Ctrl+Z and Ctrl+Shift+Z from the keyboard', async () => {
            (
                canvasElement.ownerDocument.activeElement as HTMLElement | null
            )?.blur();
            await userEvent.keyboard('{Control>}z{/Control}');
            await waitFor(() => expect(second()).not.toBeInTheDocument());
            await userEvent.keyboard('{Control>}{Shift>}z{/Shift}{/Control}');
            await waitFor(() => expect(second()).toBeVisible(), answer);
            await expect(server.sent('POST', '/routes/build')).toHaveLength(1);
        });
    },
};

/** Far from any road the rider can use: the planner says so and keeps the loops as they were. */
export const NoRoadToAvoid: Story = {
    beforeEach: ({ msw }) => {
        msw.use(
            http.post('/routes/avoided', () =>
                HttpResponse.json(
                    {
                        message:
                            'No road or path is close enough there. Tap right on the road.',
                    },
                    { status: 422 },
                ),
            ),
        );
    },
    play: async ({ canvasElement }) => {
        const panel = within(await panelOf(canvasElement));

        await expect(
            await panel.findByText('Loop 1 of 3', {}, answer),
        ).toBeVisible();
        const before = server.sent('POST', '/routes/preview').length;
        await userEvent.click(
            panel.getByRole('button', { name: 'Avoid a road' }),
        );
        await tapMapCentre(canvasElement);
        await expect(
            await panel.findByText(
                'No road or path is close enough there. Tap right on the road.',
                {},
                answer,
            ),
        ).toBeVisible();
        await expect(server.sent('POST', '/routes/preview')).toHaveLength(
            before,
        );
    },
};

/** On a phone the panel becomes a sheet under the map; its handle opens and closes it. */
export const Phone: Story = {
    globals: { viewport: { value: 'phone', isRotated: false } },
    play: async ({ canvasElement }) => {
        const panel = within(await panelOf(canvasElement));
        const handle = panel.getByRole('button', {
            name: /^(Expand|Collapse) the plan$/,
        });
        const open = handle.getAttribute('aria-expanded') === 'true';

        await expect(
            panel.getByRole('button', { name: /Loop 1 of 3/ }),
        ).toBeVisible();
        await userEvent.click(handle);
        await waitFor(() =>
            expect(handle).toHaveAttribute('aria-expanded', String(!open)),
        );
    },
};

/** A line above the map when route drawing is down, from the status checks. */
export const ServiceNotice: Story = {
    args: { serviceNotice: true },
    play: async ({ canvasElement }) => {
        const panel = within(await panelOf(canvasElement));

        // Drawing would only fail, so Draw waits for the map server instead of being pressed again and again.
        await expect(
            panel.getByRole('button', { name: /^Draw (route|again)$/ }),
        ).toBeDisabled();
        const shuffle = panel.queryByRole('button', {
            name: 'Shuffle: three other loops',
        });

        if (shuffle !== null) {
            await expect(shuffle).toBeDisabled();
        }
        await expect(
            panel.getByText(
                /Route drawing is down\. Draw comes back by itself/,
            ),
        ).toBeVisible();
    },
};
