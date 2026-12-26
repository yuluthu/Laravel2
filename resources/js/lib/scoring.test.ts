import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/api/client';
import { clockMs } from '@/components/game-clock';
import {
    applyChange,
    changeRequest,
    createScoring,
    gameOutcome,
    heldChanges,
} from './scoring';
import type { Change, GameEvent, Held, Offline, Scoring } from './scoring';

const stopped = { elapsed: 0, running: false, run: 0 };
const lost = new TypeError('Failed to fetch');
const home = 1;
const away = 2;

const send =
    vi.fn<(change: Change, offline: Offline | null) => Promise<unknown>>();
const onSettled = vi.fn();
// Clears the held changes from the server.
const clear = vi.fn<() => Promise<unknown>>();
const onRefused = vi.fn<(message: string) => void>();
// Stands in for the browser's own storage.
let stored: string | null;

const store = {
    read: () => stored,
    write: (value: string | null) => {
        stored = value;
    },
};

function setUp() {
    let shown!: Scoring;
    const scoring = createScoring({ send, store });
    const leave = scoring.connect({
        onChange: (next) => (shown = next),
        onSettled,
        onRefused,
    });

    return { scoring, leave, shown: () => shown };
}

function event(changes: Partial<GameEvent> = {}): GameEvent {
    return {
        id: 5,
        type: 'goal',
        team_id: home,
        team_name: 'Home',
        player_id: null,
        player_name: null,
        shirt_number: null,
        reason: null,
        run_second: 60,
        released_second: null,
        card: null,
        minute: 1,
        second: 0,
        recorded_at: null,
        ...changes,
    };
}

const goal: Pick<GameEvent, 'type' | 'team_id' | 'team_name' | 'card'> = {
    type: 'goal',
    team_id: home,
    team_name: 'Home',
    card: null,
};

function ids(scoring: Scoring) {
    return scoring.events.map((item) => item.id);
}

/** A send the test answers when it chooses. */
function heldSend() {
    let finish = () => {};
    send.mockReturnValueOnce(
        new Promise<void>((resolve) => (finish = resolve)),
    );

    return () => finish();
}

const kinds = () => send.mock.calls.map(([change]) => change.kind);

beforeEach(() => {
    vi.useFakeTimers();
    stored = null;
    send.mockResolvedValue(undefined);
});

afterEach(() => {
    vi.useRealTimers();
    vi.resetAllMocks();
});

describe('scoring with a signal', () => {
    it('shows a goal at once, stamped with the clock, and sends it', async () => {
        const { scoring, shown } = setUp();
        scoring.load({ elapsed: 90_000, running: true, run: 70_000 }, [], 1, 0);
        await vi.advanceTimersByTimeAsync(5_000);

        const id = scoring.record(goal);
        expect(shown().events).toMatchObject([
            { id, minute: 1, second: 35, run_second: 75 },
        ]);

        await vi.advanceTimersByTimeAsync(0);
        expect(send).toHaveBeenCalledOnce();
        expect(send.mock.lastCall?.[1]).toBeNull();
        expect(onSettled).toHaveBeenCalledOnce();
        // Still there before the next load.
        expect(ids(shown())).toEqual([id]);
        expect(shown().waiting).toEqual([]);
    });

    it('gives every event its own id, in order', () => {
        const { scoring } = setUp();
        const first = scoring.record(goal);
        const second = scoring.record(goal);

        expect(second).toBeGreaterThan(first);
        // The server only takes ids in this range.
        expect(first).toBeGreaterThanOrEqual(1_000_000_000_000_000);
        expect(Number.isSafeInteger(second)).toBe(true);
    });

    it('edits, releases and removes an event in the order pressed', async () => {
        const { scoring, shown } = setUp();
        const finish = heldSend();
        const credit = {
            player_id: 3,
            shirt_number: 7,
            player_name: 'Kim',
            reason: 'Late',
        };

        const card = scoring.record({ ...goal, type: 'card', card: 'red' });
        scoring.edit(card, credit);
        expect(shown().events[0]).toMatchObject(credit);
        scoring.release(card);
        expect(shown().events[0].released_second).toBe(0);
        scoring.remove(card);
        expect(shown().events).toEqual([]);
        expect(send).toHaveBeenCalledOnce();

        finish();
        await vi.advanceTimersByTimeAsync(0);
        expect(kinds()).toEqual(['record', 'edit', 'release', 'remove']);
    });

    it('sends only the latest of the clock changes waiting', async () => {
        const { scoring } = setUp();
        const finish = heldSend();

        scoring.start();
        scoring.adjust(60_000);
        scoring.pause();
        finish();
        await vi.advanceTimersByTimeAsync(0);

        expect(send).toHaveBeenCalledTimes(2);
        expect(send.mock.lastCall?.[0]).toMatchObject({
            clock: { running: false, elapsed: 60_000 },
        });
    });

    it('takes back a change the server refuses, with the ones that need it', async () => {
        const { scoring, shown } = setUp();
        scoring.load({ ...stopped, elapsed: 90_000 }, [], 1, 0);
        send.mockRejectedValueOnce(
            new ApiError(422, { type: 'That game has finished.' }),
        );

        const id = scoring.record(goal);
        scoring.edit(id, {
            player_id: 3,
            shirt_number: 7,
            player_name: 'Kim',
            reason: null,
        });
        await vi.advanceTimersByTimeAsync(60_000);

        expect(send).toHaveBeenCalledOnce();
        expect(shown().events).toEqual([]);
        expect(onRefused).toHaveBeenLastCalledWith('That game has finished.');

        send.mockRejectedValueOnce(new ApiError(403, {}));
        scoring.start();
        expect(shown().clock.clock.running).toBe(true);
        await vi.advanceTimersByTimeAsync(0);
        expect(shown().clock.clock).toEqual({ ...stopped, elapsed: 90_000 });
    });

    it('stops the clock on the event that ends the game', async () => {
        const { scoring, shown } = setUp();
        scoring.start();
        scoring.record(goal);
        expect(shown().clock.clock.running).toBe(true);

        scoring.record({ ...goal, type: 'flag_catch' });
        expect(shown().clock.clock.running).toBe(false);
        await vi.advanceTimersByTimeAsync(0);
        expect(kinds()).toEqual(['clock', 'record', 'record', 'clock']);
    });

    it('is ahead of the server from a press until the next copy', async () => {
        const { scoring, shown } = setUp();
        expect(shown().ahead).toBe(false);
        scoring.record(goal);
        expect(shown().ahead).toBe(true);
        await vi.advanceTimersByTimeAsync(0);
        expect(shown().ahead).toBe(true);
        scoring.load(stopped, [], 1, Date.now());
        expect(shown().ahead).toBe(false);
    });

    it('counts a removal of something already gone as done', async () => {
        const { scoring, shown } = setUp();
        send.mockRejectedValueOnce(new ApiError(404, {}));

        scoring.remove(5);
        await vi.advanceTimersByTimeAsync(0);

        expect(shown().waiting).toEqual([]);
        expect(onRefused).not.toHaveBeenCalled();
    });

    it('ignores a server copy asked for before the last change arrived', async () => {
        const { scoring, shown } = setUp();
        const finish = heldSend();
        const id = scoring.record(goal);
        await vi.advanceTimersByTimeAsync(100);
        const asked = Date.now();
        await vi.advanceTimersByTimeAsync(100);
        finish();
        await vi.advanceTimersByTimeAsync(100);

        scoring.load(stopped, [], 1, asked);
        expect(ids(shown())).toEqual([id]);

        scoring.load(stopped, [], 1, Date.now());
        expect(shown().events).toEqual([]);
    });
});

describe('copies that arrive in the wrong order', () => {
    it('keeps the one asked for last', () => {
        const { scoring, shown } = setUp();

        expect(
            scoring.load(stopped, [event(), event({ id: 6 })], 2, 2_000),
        ).toBe(true);
        expect(scoring.load(stopped, [event()], 1, 1_000)).toBe(false);

        expect(ids(shown())).toEqual([5, 6]);
    });

    it('still takes the next one', () => {
        const { scoring, shown } = setUp();
        scoring.load(stopped, [event()], 1, 1_000);

        expect(
            scoring.load(stopped, [event(), event({ id: 6 })], 2, 2_000),
        ).toBe(true);

        expect(ids(shown())).toEqual([5, 6]);
    });

    it('does not let an older one change what the device last saw', async () => {
        const { scoring } = setUp();
        scoring.load(stopped, [], 9, 2_000);
        scoring.load(stopped, [], 4, 1_000);
        send.mockRejectedValueOnce(lost);

        scoring.record(goal);
        await vi.advanceTimersByTimeAsync(2_000);

        // An older number would flag the game for a change this device had already shown.
        expect(send.mock.lastCall?.[1]?.seen).toBe(9);
    });
});

describe('changes held for the admins', () => {
    const teams = { [home]: 'Home', [away]: 'Away' };
    const record: Held = {
        kind: 'record',
        held_id: 2,
        ago: 60_000,
        client_id: 77,
        type: 'goal',
        team_id: away,
        card: null,
        minute: 12,
        second: 30,
        run_second: 700,
    };

    it('end with the clock stopped at the last time the device gave', () => {
        const clock: Held = {
            kind: 'clock',
            held_id: 1,
            ago: 90_000,
            elapsed: 600_000,
            run: 600_000,
            running: true,
        };
        const now = Date.now();

        expect(heldChanges([clock, record], teams, now)).toMatchObject([
            {
                kind: 'record',
                at: now - 60_000,
                event: { id: 77, team_name: 'Away', minute: 12 },
            },
            {
                kind: 'clock',
                clock: { elapsed: 750_000, run: 700_000, running: false },
            },
        ]);
        expect(heldChanges([clock], teams, now)).toMatchObject([
            {
                kind: 'clock',
                clock: { elapsed: 600_000, run: 600_000, running: false },
            },
        ]);
        expect(
            heldChanges(
                [{ kind: 'remove', held_id: 3, ago: 0, id: 5 }],
                teams,
                now,
            ),
        ).toEqual([{ kind: 'remove', at: now, id: 5 }]);
    });

    it('are sent by an admin as trusted, without counting as offline', async () => {
        const { scoring, shown } = setUp();
        scoring.load(stopped, [event()], 8, Date.now());

        await scoring.adopt(heldChanges([record], teams, Date.now()), clear);

        expect(shown().offline).toBe(false);
        expect(ids(shown())).toEqual([5, 77]);
        expect(
            send.mock.calls.map(([change, offline]) => [
                change.kind,
                changeRequest(change, offline).body.seen,
            ]),
        ).toEqual([
            ['record', 8],
            ['clock', 8],
        ]);
    });

    it('replace a flag catch with their own', () => {
        const [caught] = heldChanges(
            [{ ...record, type: 'flag_catch' }],
            teams,
            Date.now(),
        );

        expect(
            applyChange(
                [event(), event({ id: 6, type: 'flag_catch' })],
                caught,
            ).map((item) => item.id),
        ).toEqual([5, 77]);
    });

    it('come back to the admin as the device made them', async () => {
        const phone = setUp();
        phone.scoring.load(
            stopped,
            [event({ id: 5, type: 'card', card: 'red' })],
            3,
            Date.now(),
        );
        send.mockRejectedValueOnce(lost);
        phone.scoring.start();
        await vi.advanceTimersByTimeAsync(1_000);
        const id = phone.scoring.record({
            ...goal,
            team_id: away,
            team_name: 'Away',
        });
        phone.scoring.edit(id, {
            player_id: null,
            shirt_number: 9,
            player_name: 'Kim',
            reason: null,
        });
        phone.scoring.release(5);
        const onScreen = phone.shown().events;
        await vi.advanceTimersByTimeAsync(5_000);

        // As the server keeps them: see test_every_kind_of_change_is_held_as_it_was_sent_and_changes_nothing.
        const held = send.mock.calls
            .slice(1)
            .map(([change, offline], index) => {
                const { path, body } = changeRequest(change, offline);
                const { seen, playing, ...sent } = body;
                expect([seen, playing]).toEqual([3, true]);
                const named = path.match(/events\/(\d+)/);

                return {
                    ...sent,
                    kind: change.kind,
                    held_id: index + 1,
                    ...(named && { id: Number(named[1]) }),
                } as unknown as Held;
            });
        expect(held.map((item) => item.kind)).toEqual([
            'clock',
            'record',
            'edit',
            'release',
        ]);

        const changes = heldChanges(held, teams, Date.now());
        const reopened = changes.reduce(applyChange, [
            event({ id: 5, type: 'card', card: 'red' }),
        ]);
        expect(reopened).toEqual(onScreen);
        expect(changes.at(-1)).toMatchObject({
            kind: 'clock',
            clock: { elapsed: 1_000, run: 1_000, running: false },
        });
    });

    it('show the end and the target they would give', () => {
        const before = [
            event({ id: 1, team_id: home, run_second: 10 }),
            event({
                id: 2,
                type: 'flag_catch',
                team_id: home,
                run_second: 1_500,
            }),
        ];
        expect(gameOutcome(before)).toEqual({ finished: true, target: null });

        // Away had scored five by then, so the catch leaves Home behind and the game goes on.
        const late = heldChanges(
            [1, 2, 3, 4, 5].map((number) => ({
                ...record,
                client_id: 70 + number,
                run_second: 100 * number,
            })),
            teams,
            Date.now(),
        );

        expect(gameOutcome(late.reduce(applyChange, before))).toEqual({
            finished: false,
            target: 8,
        });
        expect(before).toHaveLength(2);
    });

    it('are kept and sent on when the admin loses the connection too', async () => {
        const { scoring, shown } = setUp();
        scoring.load(stopped, [], 8, Date.now());
        send.mockRejectedValueOnce(lost);
        const done = vi.fn();

        scoring
            .adopt(heldChanges([record], teams, Date.now()), clear)
            .then(done);
        await vi.advanceTimersByTimeAsync(1_000);
        expect(done).not.toHaveBeenCalled();
        expect(shown().offline).toBe(true);
        expect(JSON.parse(stored!).changes).toHaveLength(2);

        await vi.advanceTimersByTimeAsync(2_000);
        expect(done).toHaveBeenCalled();
        expect(shown().waiting).toEqual([]);
        expect(send.mock.calls.map(([change]) => change.kind)).toEqual([
            'record',
            'record',
            'clock',
        ]);
    });

    it('are sent when the admin tries again after signing back in', async () => {
        const { scoring, shown } = setUp();
        const changes = heldChanges([record], teams, Date.now());
        send.mockRejectedValueOnce(new ApiError(401, {}));
        // Not arrived, so the server's copy must stay.
        expect(await scoring.adopt(changes, clear)).toBe(false);
        expect(shown().waiting).toHaveLength(2);

        // Signed in from another tab, so this page never reopened.
        expect(await scoring.adopt(changes, clear)).toBe(true);

        expect(shown().refused).toBeNull();
        expect(shown().waiting).toEqual([]);
    });

    it('have not all arrived when the server refuses one', async () => {
        const { scoring } = setUp();
        send.mockRejectedValueOnce(new ApiError(422, { type: 'No.' }));

        expect(
            await scoring.adopt(
                heldChanges([record], teams, Date.now()),
                clear,
            ),
        ).toBe(false);
        expect(onRefused).toHaveBeenCalledWith('No.');
        expect(kinds()).toEqual(['record', 'clock']);
    });

    it('wait for something already being sent', async () => {
        const { scoring } = setUp();
        const finish = heldSend();
        const done = vi.fn();
        scoring.record(goal);

        scoring
            .adopt(heldChanges([record], teams, Date.now()), clear)
            .then(done);
        await vi.advanceTimersByTimeAsync(1_000);
        expect(done).not.toHaveBeenCalled();

        finish();
        await vi.advanceTimersByTimeAsync(0);
        expect(done).toHaveBeenCalledWith(true);
        expect(kinds()).toEqual(['record', 'record', 'clock']);
    });

    it('are cleared from the server only once all of them have arrived', async () => {
        const { scoring } = setUp();
        const changes = heldChanges([record], teams, Date.now());
        const finish = heldSend();
        const adopting = scoring.adopt(changes, clear);
        await vi.advanceTimersByTimeAsync(0);
        expect(clear).not.toHaveBeenCalled();

        finish();
        expect(await adopting).toBe(true);
        expect(clear).toHaveBeenCalledOnce();

        send.mockRejectedValue(new ApiError(422, {}));
        expect(await scoring.adopt(changes, clear)).toBe(false);
        expect(clear).toHaveBeenCalledOnce();
    });

    it('are not thrown away while some of them could still be sent', async () => {
        const { scoring } = setUp();
        send.mockRejectedValue(new ApiError(401, {}));
        await scoring.adopt(heldChanges([record], teams, Date.now()), clear);

        expect(await scoring.discardHeld(clear)).toBe(false);
        expect(clear).not.toHaveBeenCalled();

        scoring.discard();
        expect(await scoring.discardHeld(clear)).toBe(true);
        expect(clear).toHaveBeenCalledOnce();
    });

    it('are nothing when there are none', () => {
        expect(heldChanges([], teams, Date.now())).toEqual([]);
    });
});

describe('scoring without a signal', () => {
    it.each([
        ['the connection drops', lost],
        ['the server is down', new ApiError(503, {})],
        ['the server is too busy', new ApiError(429, {})],
    ])('keeps scoring and sends it all in order when %s', async (_, error) => {
        const { scoring, shown } = setUp();
        scoring.load(stopped, [event({ id: 5 })], 12, Date.now());
        send.mockRejectedValue(error);

        scoring.start();
        await vi.advanceTimersByTimeAsync(60_000);
        const id = scoring.record(goal);
        scoring.remove(5);

        expect(shown().offline).toBe(true);
        expect(ids(shown())).toEqual([id]);
        expect(shown().waiting).toHaveLength(3);

        send.mockClear();
        send.mockResolvedValue(undefined);
        await vi.advanceTimersByTimeAsync(2_000);

        expect(kinds()).toEqual(['clock', 'record', 'remove']);
        expect(send.mock.calls[0][0]).toMatchObject({
            clock: { running: true, elapsed: 0 },
        });
        expect(send.mock.calls.every((call) => call[1]?.seen === 12)).toBe(
            true,
        );
        expect(shown().offline).toBe(false);
        expect(onSettled).toHaveBeenCalledOnce();
    });

    it('keeps the clock running through a reload while changes wait', async () => {
        const { scoring, shown } = setUp();
        send.mockRejectedValue(lost);
        scoring.start();
        await vi.advanceTimersByTimeAsync(1_000);

        scoring.load(stopped, [], 1, Date.now());

        const { clock, since } = shown().clock;
        expect(clockMs(clock, since, Date.now())).toBe(1_000);
    });

    it('picks up where it left off after the page is closed', async () => {
        const before = setUp();
        before.scoring.load(stopped, [event({ id: 5 })], 12, Date.now());
        send.mockRejectedValue(lost);
        before.scoring.start();
        const id = before.scoring.record(goal);
        await vi.advanceTimersByTimeAsync(0);
        // The closed page sends nothing more.
        send.mockReset();
        send.mockImplementation(() => new Promise(() => {}));
        vi.clearAllTimers();
        await vi.advanceTimersByTimeAsync(30_000);

        const { scoring, shown } = setUp();
        expect(ids(shown())).toEqual([id]);
        const { clock, since } = shown().clock;
        expect(clockMs(clock, since, Date.now())).toBe(30_000);
        // A fresh copy doesn't hide what changed while the page was closed.
        scoring.load(stopped, [event({ id: 5 })], 20, Date.now());
        expect(send.mock.lastCall?.[1]?.seen).toBe(12);
    });

    it('goes on sending after leaving the page', async () => {
        const { scoring, leave } = setUp();
        send.mockRejectedValueOnce(lost);
        scoring.record(goal);
        leave();
        await vi.advanceTimersByTimeAsync(2_000);

        expect(send).toHaveBeenCalledTimes(2);
        expect(stored).toBeNull();
    });

    it('forgets the stored changes once they are sent', async () => {
        const { scoring } = setUp();
        scoring.record(goal);
        expect(stored).not.toBeNull();
        await vi.advanceTimersByTimeAsync(0);
        expect(stored).toBeNull();
    });

    it('ignores stored changes it cannot read', () => {
        stored = '{"changes":';
        expect(setUp().shown().events).toEqual([]);
    });

    it('shows what someone else added meanwhile', async () => {
        const { scoring, shown } = setUp();
        scoring.load(stopped, [event({ id: 5 })], 12, Date.now());
        send.mockRejectedValueOnce(lost);
        const mine = scoring.record(goal);
        await vi.advanceTimersByTimeAsync(2_000);

        scoring.load(
            stopped,
            [event({ id: 5 }), event({ id: 6 }), event({ id: mine })],
            14,
            Date.now(),
        );
        expect(shown().added.map((item) => item.id)).toEqual([6]);

        // Seen now, so the next load leaves them alone and scoring is back to normal.
        scoring.load(stopped, [event({ id: 6 })], 15, Date.now());
        expect(shown().added.map((item) => item.id)).toEqual([6]);
        scoring.record(goal);
        expect(send.mock.lastCall?.[1]).toBeNull();
        scoring.dismissAdded();
        expect(shown().added).toEqual([]);
    });

    it('keeps changes the server refuses until they are sent again or thrown away', async () => {
        const { scoring, shown } = setUp();
        send.mockRejectedValueOnce(lost).mockRejectedValueOnce(
            new ApiError(403, {}),
        );
        const id = scoring.record(goal);
        await vi.advanceTimersByTimeAsync(60_000);

        expect(send).toHaveBeenCalledTimes(2);
        expect(shown().refused).toContain("can't score this game any more");
        expect(shown().waiting).toHaveLength(1);
        expect(stored).not.toBeNull();

        // The admin has let them back in.
        scoring.retry();
        await vi.advanceTimersByTimeAsync(0);
        expect(shown().refused).toBeNull();
        expect(shown().waiting).toEqual([]);
        expect(ids(shown())).toEqual([id]);

        send.mockRejectedValueOnce(lost).mockRejectedValueOnce(
            new ApiError(403, {}),
        );
        scoring.record(goal);
        await vi.advanceTimersByTimeAsync(2_000);
        scoring.discard();
        expect(ids(shown())).toEqual([id]);
        expect(stored).toBeNull();
        expect(shown().refused).toBeNull();
    });
});

describe('scoring after being signed out', () => {
    const signedOut = 'You have been signed out.';

    it.each([401, 419])(
        'keeps what was pressed and sends it as made then, after a %i',
        async (status) => {
            const { scoring, shown } = setUp();
            scoring.load(stopped, [event({ id: 5 })], 12, Date.now());
            send.mockRejectedValueOnce(new ApiError(status, {}));

            const first = scoring.record(goal);
            await vi.advanceTimersByTimeAsync(0);
            expect(shown().refused).toContain(signedOut);
            expect(onRefused).not.toHaveBeenCalled();
            expect(onSettled).toHaveBeenCalledOnce();

            // The page still gets live updates, and the scorer goes on pressing.
            scoring.load(
                stopped,
                [event({ id: 5 }), event({ id: 6 })],
                20,
                Date.now(),
            );
            const second = scoring.record(goal);
            await vi.advanceTimersByTimeAsync(60_000);
            expect(send).toHaveBeenCalledOnce();
            expect(ids(shown())).toEqual([5, 6, first, second]);
            expect(JSON.parse(stored!)).toMatchObject({
                changes: [{ kind: 'record' }, { kind: 'record' }],
                offline: { seen: 12 },
            });

            scoring.retry();
            await vi.advanceTimersByTimeAsync(0);
            expect(shown().refused).toBeNull();
            expect(shown().waiting).toEqual([]);
            expect(stored).toBeNull();
            const [change, offline] = send.mock.calls[1];
            expect(changeRequest(change, offline).body).toMatchObject({
                client_id: first,
                ago: 60_000,
                seen: 12,
                playing: true,
            });

            // Back to normal after the next load.
            scoring.load(
                stopped,
                [5, 6, first, second].map((id) => event({ id })),
                22,
                Date.now(),
            );
            expect(shown().added.map((item) => item.id)).toEqual([6]);
            scoring.record(goal);
            expect(send.mock.lastCall?.[1]).toBeNull();
        },
    );

    it('sends them when the game is opened again after signing in', async () => {
        const { scoring, leave } = setUp();
        send.mockRejectedValueOnce(new ApiError(401, {}));
        scoring.record(goal);
        await vi.advanceTimersByTimeAsync(0);
        leave();

        let shown!: Scoring;
        scoring.connect({
            onChange: (next) => (shown = next),
            onSettled,
            onRefused,
        });
        await vi.advanceTimersByTimeAsync(0);

        expect(send).toHaveBeenCalledTimes(2);
        expect(shown.refused).toBeNull();
        expect(shown.waiting).toEqual([]);
        expect(stored).toBeNull();
    });

    it('sends them after the page is reloaded', async () => {
        const before = setUp();
        before.scoring.load(stopped, [], 12, Date.now());
        send.mockRejectedValueOnce(new ApiError(401, {}));
        const id = before.scoring.record(goal);
        await vi.advanceTimersByTimeAsync(30_000);

        const { shown } = setUp();
        expect(ids(shown())).toEqual([id]);
        await vi.advanceTimersByTimeAsync(0);

        const [change, offline] = send.mock.lastCall!;
        expect(changeRequest(change, offline).body).toMatchObject({
            client_id: id,
            ago: 30_000,
            seen: 12,
        });
        expect(shown().waiting).toEqual([]);
        expect(stored).toBeNull();
    });
});

describe('what a change says about the game', () => {
    it('is whether it was still being played on this device', () => {
        const { scoring } = setUp();
        send.mockRejectedValue(lost);

        scoring.start();
        scoring.record({ ...goal, type: 'flag_catch' });

        // The catch ends the game, which then pauses the clock.
        const { changes } = JSON.parse(stored!) as { changes: Change[] };
        expect(changes.map(({ kind, playing }) => [kind, playing])).toEqual([
            ['clock', true],
            ['record', true],
            ['clock', false],
        ]);
        expect(
            changeRequest(changes[0], { seen: 3, known: [] }).body,
        ).toMatchObject({ seen: 3, playing: true });
    });

    it('is not sent with a signal', () => {
        const { scoring } = setUp();

        scoring.record(goal);

        const [change, offline] = send.mock.lastCall!;
        expect(changeRequest(change, offline).body).not.toHaveProperty(
            'playing',
        );
    });

    it('is remembered through a closed page, even if the game has ended by then', async () => {
        const phone = setUp();
        phone.scoring.load(stopped, [], 3, Date.now());
        send.mockRejectedValue(lost);
        phone.scoring.record(goal);
        await vi.advanceTimersByTimeAsync(0);

        send.mockReset();
        const finish = heldSend();
        const again = setUp();
        again.scoring.load(
            stopped,
            [event({ type: 'flag_catch', run_second: 1_500 })],
            7,
            Date.now(),
        );
        finish();
        await vi.advanceTimersByTimeAsync(0);

        const [change, offline] = send.mock.calls[0];
        expect(changeRequest(change, offline).body).toMatchObject({
            seen: 3,
            playing: true,
        });
    });
});

describe('the request for a change', () => {
    it('says how long ago it was made, and what the device last saw if it was offline', () => {
        const change: Change = { kind: 'remove', id: 5, at: Date.now() - 7000 };

        expect(changeRequest(change, null)).toEqual({
            method: 'DELETE',
            path: '/events/5',
            body: { ago: 7000 },
        });
        expect(changeRequest(change, { seen: 12, known: [] }).body).toEqual({
            ago: 7000,
            seen: 12,
        });
        // A device clock put back meanwhile.
        expect(
            changeRequest({ ...change, at: Date.now() + 7000 }, null).body.ago,
        ).toBe(0);
    });
});

// The same cases as the server's: see test_a_flag_catch_* in GameEventsTest.
describe('the end of a game', () => {
    const goals = (team_id: number, count: number, run_second = 60) =>
        Array.from({ length: count }, (_, index) =>
            event({ id: 100 * team_id + index, team_id, run_second }),
        );
    const catchBy = (team_id: number) =>
        event({ id: 900, type: 'flag_catch', team_id, run_second: 1500 });

    it('waits for the flag', () => {
        expect(gameOutcome(goals(home, 20))).toEqual({
            finished: false,
            target: null,
        });
    });

    it('comes with a catch that puts the catcher ahead', () => {
        expect(gameOutcome([...goals(away, 2), catchBy(home)]).finished).toBe(
            true,
        );
    });

    it('comes when either team reaches the other score at the catch plus 3', () => {
        const level = [...goals(away, 3), catchBy(home)];
        expect(gameOutcome(level)).toEqual({ finished: false, target: 6 });

        const late = goals(home, 3, 1600);
        expect(gameOutcome([...level, ...late.slice(1)]).finished).toBe(false);
        expect(gameOutcome([...late, ...level]).finished).toBe(true);
    });
});
