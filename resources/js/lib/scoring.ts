import { ApiError } from '@/api/client';
import { clockMs, maxClockMs, runMs } from '@/components/game-clock';
import type { GameClockState } from '@/components/game-clock';

export type GameEvent = {
    id: number;
    type: 'goal' | 'card' | 'timeout' | 'flag_catch';
    team_id: number;
    team_name: string;
    player_id: number | null;
    // The roster player's name, or one typed in for a player not on the roster.
    player_name: string | null;
    shirt_number: number | null;
    // Why a card was given; null on everything else.
    reason: string | null;
    // Run time (seconds the clock had actually run) when it was recorded, and when a
    // scorer released the carded player early.
    run_second: number;
    released_second: number | null;
    card: 'yellow' | 'red' | 'blue' | null;
    minute: number;
    second: number;
    recorded_at: string | null;
};

/** Who an event is credited to, and a card's reason. */
export type Credit = Pick<
    GameEvent,
    'player_id' | 'shirt_number' | 'player_name' | 'reason'
>;

/** A clock and the client time it was read at. */
type ClockReading = { clock: GameClockState; since: number };

/** Something the scorer did, at a client time, that the server doesn't have yet. */
export type Change = {
    at: number;
    // Whether the game was still going on this device's screen.
    playing?: boolean;
    // For a change an admin sends for another device: trusted as if made offline after this game change.
    seen?: number;
} & (
    | { kind: 'clock'; clock: GameClockState }
    | { kind: 'record'; event: GameEvent }
    | { kind: 'edit'; id: number; credit: Credit }
    | { kind: 'release'; id: number; released_second: number }
    | { kind: 'remove'; id: number }
);

/** A change the server put aside, as it sends it to admins: how long ago it was made, and what was sent. */
export type Held = { held_id: number; ago: number } & (
    | ({ kind: 'clock' } & GameClockState)
    | ({ kind: 'record'; client_id: number } & Pick<
          GameEvent,
          'type' | 'team_id' | 'card' | 'minute' | 'second' | 'run_second'
      >)
    | ({ kind: 'edit'; id: number } & Credit)
    | { kind: 'release'; id: number; released_second: number }
    | { kind: 'remove'; id: number }
);

/** What this device knew when it lost its connection: the last game change, and the events. */
export type Offline = { seen: number; known: number[] };

/** What the scoring screen shows: the server's copy with the waiting changes on top. */
export type Scoring = {
    clock: ClockReading;
    events: GameEvent[];
    waiting: Change[];
    // Newer than the last copy loaded, so the server's word on the score or the end is out of date.
    ahead: boolean;
    offline: boolean;
    // Why the server refused changes made offline or signed out, while they're kept.
    refused: string | null;
    // Events someone else added while this device was offline.
    added: GameEvent[];
};

type Listeners = {
    onChange: (scoring: Scoring) => void;
    // Everything is sent, or stuck: time to load the server's copy.
    onSettled: () => void;
    onRefused: (message: string) => void;
};

export const emptyScoring: Scoring = {
    clock: { clock: { elapsed: 0, running: false, run: 0 }, since: 0 },
    events: [],
    waiting: [],
    ahead: false,
    offline: false,
    refused: null,
    added: [],
};

// Points per scoring event. Keep in sync with App\Support\GameScores::POINTS.
export const gameEventPoints: Partial<Record<GameEvent['type'], number>> = {
    goal: 1,
    flag_catch: 3,
};

function points(events: GameEvent[]): number {
    return events.reduce(
        (total, event) => total + (gameEventPoints[event.type] ?? 0),
        0,
    );
}

export function teamScore(events: GameEvent[], teamId: number): number {
    return points(events.filter((event) => event.team_id === teamId));
}

/**
 * Whether the events end the game, and the score that will after a flag catch.
 * Keep in sync with gameOutcome in app/Http/Controllers/GamesController.php.
 */
export function gameOutcome(events: GameEvent[]): {
    finished: boolean;
    target: number | null;
} {
    const caught = events.find((event) => event.type === 'flag_catch');

    if (!caught) {
        return { finished: false, target: null };
    }

    const catcher = events.filter((event) => event.team_id === caught.team_id);
    const other = events.filter((event) => event.team_id !== caught.team_id);
    const atCatch = (event: GameEvent) =>
        event.run_second < caught.run_second ||
        (event.run_second === caught.run_second && event.id <= caught.id);
    const otherAtCatch = points(other.filter(atCatch));

    if (points(catcher.filter(atCatch)) > otherAtCatch) {
        return { finished: true, target: null };
    }

    const target = otherAtCatch + 3;

    return {
        finished: Math.max(points(catcher), points(other)) >= target,
        target,
    };
}

export function applyChange(events: GameEvent[], change: Change): GameEvent[] {
    switch (change.kind) {
        case 'clock':
            return events;
        case 'record':
            // The server may have it already, with only its reply lost.
            if (events.some((event) => event.id === change.event.id)) {
                return events;
            }

            return [
                // The flag is only caught once: like the server, the one sent takes the other's place.
                ...events.filter(
                    (event) =>
                        change.event.type !== 'flag_catch' ||
                        event.type !== 'flag_catch',
                ),
                change.event,
            ];
        case 'edit':
            return events.map((event) =>
                event.id === change.id ? { ...event, ...change.credit } : event,
            );
        case 'release':
            return events.map((event) =>
                event.id === change.id
                    ? { ...event, released_second: change.released_second }
                    : event,
            );
        case 'remove':
            return events.filter((event) => event.id !== change.id);
    }
}

/**
 * The held changes as this device's own, to show or send. They end with the clock stopped at the
 * last time the other device gave, as nobody has been running it since.
 */
export function heldChanges(
    held: Held[],
    teamNames: Record<number, string>,
    now: number,
): Change[] {
    const changes = held.flatMap((item): Change[] => {
        const at = now - item.ago;

        switch (item.kind) {
            case 'clock':
                return [];
            case 'record': {
                const { client_id, type, team_id, card } = item;
                const { minute, second, run_second } = item;

                return [
                    {
                        kind: 'record',
                        at,
                        event: {
                            id: client_id,
                            type,
                            team_id,
                            team_name: teamNames[team_id],
                            player_id: null,
                            player_name: null,
                            shirt_number: null,
                            reason: null,
                            run_second,
                            released_second: null,
                            card: card ?? null,
                            minute,
                            second,
                            recorded_at: new Date(at).toISOString(),
                        },
                    },
                ];
            }
            case 'edit': {
                const { player_id, shirt_number, player_name, reason } = item;

                return [
                    {
                        kind: 'edit',
                        at,
                        id: item.id,
                        credit: {
                            player_id,
                            shirt_number,
                            player_name,
                            reason,
                        },
                    },
                ];
            }
            case 'release':
                return [
                    {
                        kind: 'release',
                        at,
                        id: item.id,
                        released_second: item.released_second,
                    },
                ];
            case 'remove':
                return [{ kind: 'remove', at, id: item.id }];
        }
    });
    const last = held.findLast(
        (item) => item.kind === 'clock' || item.kind === 'record',
    );

    if (last?.kind === 'clock' || last?.kind === 'record') {
        changes.push({
            kind: 'clock',
            at: now - last.ago,
            clock:
                last.kind === 'clock'
                    ? { elapsed: last.elapsed, run: last.run, running: false }
                    : {
                          elapsed: (last.minute * 60 + last.second) * 1000,
                          run: last.run_second * 1000,
                          running: false,
                      },
        });
    }

    return changes;
}

// The server takes changes up to 30 days old.
const maxAgoMs = 30 * 24 * 60 * 60 * 1000;

/** The request, under the game's own URL, that saves a change. */
export function changeRequest(
    change: Change,
    offline: Offline | null,
): { method: string; path: string; body: Record<string, unknown> } {
    const seen = offline?.seen ?? change.seen;
    const stamp = {
        // How long ago, not when: this device's clock may be wrong.
        ago: Math.min(maxAgoMs, Math.max(0, Date.now() - change.at)),
        // Only on changes made offline: it asks the server to trust them over what it has.
        ...(seen !== undefined && { seen }),
        // Lets the server tell that the game finished without this device knowing.
        ...(offline &&
            change.playing !== undefined && { playing: change.playing }),
    };

    switch (change.kind) {
        case 'clock':
            return {
                method: 'PUT',
                path: '/clock',
                body: { ...change.clock, ...stamp },
            };
        case 'record': {
            const { id, type, team_id, card, minute, second, run_second } =
                change.event;

            return {
                method: 'POST',
                path: '/events',
                body: {
                    client_id: id,
                    type,
                    team_id,
                    card,
                    minute,
                    second,
                    run_second,
                    ...stamp,
                },
            };
        }
        case 'edit':
            return {
                method: 'PATCH',
                path: `/events/${change.id}`,
                body: { ...change.credit, ...stamp },
            };
        case 'release':
            return {
                method: 'POST',
                path: `/events/${change.id}/release`,
                body: { released_second: change.released_second, ...stamp },
            };
        case 'remove':
            return {
                method: 'DELETE',
                path: `/events/${change.id}`,
                body: stamp,
            };
    }
}

function refusal(error: ApiError, fallback: string): string {
    return Object.values(error.errors).join(' ') || fallback;
}

/**
 * Scoring that works without a signal. Each press shows at once and joins one queue, sent in
 * order and again every two seconds until it arrives. The queue is stored, so it outlives the page.
 */
export function createScoring({
    send,
    store,
}: {
    send: (change: Change, offline: Offline | null) => Promise<unknown>;
    store: { read: () => string | null; write: (value: string | null) => void };
}) {
    let listeners: Listeners | null = null;
    let server = { clock: emptyScoring.clock, events: emptyScoring.events };
    // The last game change in the server's copy.
    let seen = 0;
    // When a change last arrived: a copy asked for before then is older than the screen.
    let arrivedAt = 0;
    // When the server's copy was asked for.
    let copiedAt = 0;
    let changes: Change[] = [];
    // Something has arrived since the last copy.
    let arrivedSince = false;
    let inFlight: Change | null = null;
    let sending: Promise<void> | null = null;
    // Everything the server has taken, to tell it from what it refused.
    const taken = new WeakSet<Change>();
    let offline: Offline | null = null;
    let refused: string | null = null;
    let added: GameEvent[] = [];
    let restored = false;
    let lastId = 0;

    function shown(): Scoring {
        const clockChange = changes.findLast(
            (change) => change.kind === 'clock',
        );

        return {
            clock: clockChange
                ? { clock: clockChange.clock, since: clockChange.at }
                : server.clock,
            events: changes.reduce(applyChange, server.events),
            waiting: changes,
            ahead: arrivedSince || changes.length > 0,
            offline: offline !== null && changes.length > 0,
            refused,
            added,
        };
    }

    /** What this device knows now, to compare with when it's back. */
    function known(): Offline {
        return {
            seen,
            known: [...server.events, ...shown().events].map(
                (event) => event.id,
            ),
        };
    }

    function changed() {
        store.write(
            changes.length === 0
                ? null
                : JSON.stringify({ changes, offline: offline ?? known() }),
        );
        listeners?.onChange(shown());
    }

    // shortcut: two tabs on the same game share one stored queue, so closing both while offline keeps only the last one's; merge the queues if people do that.
    function restore() {
        restored = true;

        try {
            const saved = JSON.parse(store.read() ?? 'null');

            if (saved) {
                ({ changes, offline } = saved);
            }
        } catch {
            // Unreadable, so there's nothing to bring back.
        }
    }

    function arrived(change: Change) {
        taken.add(change);
        arrivedAt = Date.now();
        arrivedSince = true;
        server = {
            clock:
                change.kind === 'clock'
                    ? { clock: change.clock, since: change.at }
                    : server.clock,
            events: applyChange(server.events, change),
        };
        changes = changes.filter((item) => item !== change);
        changed();
    }

    function refuse(change: Change, error: ApiError) {
        const signedOut = error.status === 401 || error.status === 419;

        if (signedOut) {
            // Sent after signing in again, so it needs trusting like a change made offline.
            offline ??= known();
        }

        if (offline) {
            // Everything behind it would be refused too, and none of it may be lost.
            refused =
                error.status === 403
                    ? "You can't score this game any more. An event admin can let you back in."
                    : signedOut
                      ? 'You have been signed out. Sign in again and open this game.'
                      : refusal(error, 'The server did not accept them.');
            changed();

            return;
        }

        changes = changes.filter(
            (item) =>
                item !== change &&
                // An edit or removal of an event that was never saved goes with it.
                !(
                    change.kind === 'record' &&
                    'id' in item &&
                    item.id === change.event.id
                ),
        );
        changed();
        listeners?.onRefused(
            refusal(error, 'That could not be saved. Please try again.'),
        );
    }

    /** Sends the queue. Done when it's empty or refused, also when it was being sent already. */
    async function flush() {
        if (!sending && refused === null && changes.length > 0) {
            sending = sendAll();
        }

        await sending;
    }

    async function sendAll() {
        while (changes.length > 0 && refused === null) {
            const change = changes[0];
            inFlight = change;

            try {
                await send(change, offline);
                arrived(change);
            } catch (error) {
                // Nothing is being sent through the wait, so a newer clock can take this one's place.
                inFlight = null;

                if (
                    !(error instanceof ApiError) ||
                    error.status >= 500 ||
                    error.status === 429
                ) {
                    offline ??= known();
                    changed();
                    await new Promise((resolve) => setTimeout(resolve, 2_000));
                } else if (change.kind === 'remove' && error.status === 404) {
                    // Already gone.
                    arrived(change);
                } else {
                    refuse(change, error);
                }
            }
        }

        inFlight = null;
        sending = null;
        listeners?.onSettled();
    }

    function add(change: Change) {
        changes = [
            ...changes,
            { ...change, playing: !gameOutcome(shown().events).finished },
        ];

        if (offline && change.kind === 'record') {
            offline.known.push(change.event.id);
        }

        changed();
        flush();
    }

    /** The clock on screen as of now. */
    function clockNow(now: number): GameClockState {
        const { clock, since } = shown().clock;

        return {
            running: clock.running,
            elapsed: clockMs(clock, since, now),
            run: runMs(clock, since, now),
        };
    }

    function changeClock(running: boolean, deltaMs = 0) {
        const at = Date.now();
        const clock = clockNow(at);

        // Only the latest clock matters, so it replaces one still waiting.
        changes = changes.filter(
            (change) => change.kind !== 'clock' || change === inFlight,
        );
        add({
            kind: 'clock',
            at,
            clock: {
                running,
                elapsed: Math.max(
                    0,
                    Math.min(maxClockMs, clock.elapsed + deltaMs),
                ),
                // Nudges move the game time only; the run carries on untouched.
                run: clock.run,
            },
        });
    }

    function pause() {
        if (shown().clock.clock.running) {
            changeClock(false);
        }
    }

    return {
        /** Show it on a page, and pick up what was left unsent. Returns a function that stops showing it. */
        connect: (page: Listeners) => {
            listeners = page;

            if (!restored) {
                restore();
            }

            // Opening the game again, perhaps after signing in, is another try, as a reload is.
            refused = null;
            page.onChange(shown());
            flush();

            return () => {
                // It goes on sending after the page has gone.
                if (listeners === page) {
                    listeners = null;
                }
            };
        },
        /** Take the server's copy, from a request made at askedAt. False if a newer copy is already here. */
        load: (
            clock: GameClockState,
            events: GameEvent[],
            lastChange: number,
            askedAt: number,
        ): boolean => {
            if (askedAt < copiedAt) {
                return false;
            }

            if (askedAt < arrivedAt) {
                return true;
            }

            copiedAt = askedAt;

            server = { clock: { clock, since: Date.now() }, events };
            seen = lastChange;
            arrivedSince = false;

            if (offline && changes.length === 0) {
                const before = new Set(offline.known);
                added = [
                    ...added,
                    ...events.filter((event) => !before.has(event.id)),
                ];
                offline = null;
            }

            changed();

            return true;
        },
        /**
         * Sends what another device recorded, trusted over what the server has, then clears it from the
         * held changes. False, with nothing cleared, unless all of it has arrived.
         */
        adopt: async (
            held: Change[],
            clear: () => Promise<unknown>,
        ): Promise<boolean> => {
            const adopted = held.map((item) => ({ ...item, seen }));
            changes = [...changes, ...adopted];
            // Another try for anything refused, or these would wait behind it.
            refused = null;
            changed();
            await flush();

            if (!adopted.every((change) => taken.has(change))) {
                return false;
            }

            await clear();

            return true;
        },
        /**
         * Throws held changes away. False, with nothing cleared, while changes wait on this device: some
         * may be left from trying to use them, so they would still reach the game.
         */
        discardHeld: async (
            clear: () => Promise<unknown>,
        ): Promise<boolean> => {
            if (changes.length > 0) {
                return false;
            }

            await clear();

            return true;
        },
        /** Records an event at the clock's time and gives its id. The one that ends the game stops the clock. */
        record: (
            event: Pick<GameEvent, 'type' | 'team_id' | 'team_name' | 'card'>,
        ): number => {
            const at = Date.now();
            const clock = clockNow(at);
            const seconds = Math.floor(clock.elapsed / 1000);
            // The time in microseconds, the last three digits at random so two devices don't match.
            lastId = Math.max(
                lastId + 1,
                at * 1000 + Math.floor(Math.random() * 1000),
            );
            add({
                kind: 'record',
                at,
                event: {
                    ...event,
                    id: lastId,
                    player_id: null,
                    player_name: null,
                    shirt_number: null,
                    reason: null,
                    run_second: Math.floor(clock.run / 1000),
                    released_second: null,
                    minute: Math.floor(seconds / 60),
                    second: seconds % 60,
                    recorded_at: new Date(at).toISOString(),
                },
            });

            if (gameOutcome(shown().events).finished) {
                pause();
            }

            return lastId;
        },
        edit: (id: number, credit: Credit) =>
            add({ kind: 'edit', at: Date.now(), id, credit }),
        release: (id: number) => {
            const at = Date.now();
            add({
                kind: 'release',
                at,
                id,
                released_second: Math.floor(clockNow(at).run / 1000),
            });
        },
        remove: (id: number) => add({ kind: 'remove', at: Date.now(), id }),
        start: () => {
            if (!shown().clock.clock.running) {
                changeClock(true);
            }
        },
        pause,
        // Shift the clock forwards or backwards, keeping it within range.
        adjust: (deltaMs: number) =>
            changeClock(shown().clock.clock.running, deltaMs),
        /** Send refused changes again. */
        retry: () => {
            refused = null;
            changed();
            flush();
        },
        /** Throw away refused changes. */
        discard: () => {
            changes = [];
            refused = null;
            changed();
            listeners?.onSettled();
        },
        dismissAdded: () => {
            added = [];
            changed();
        },
    };
}
