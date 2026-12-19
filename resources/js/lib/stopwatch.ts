import { keepTrying } from '@/api/client';
import { clockMs, maxClockMs, runMs } from '@/components/game-clock';
import type { GameClockState } from '@/components/game-clock';

/** A clock and the client time it was read at. */
export type ClockReading = { clock: GameClockState; since: number };

export const clockAtZero: ClockReading = {
    clock: { elapsed: 0, running: false, run: 0 },
    since: 0,
};

/** The timekeeper's clock: it changes on screen at once, and each change is then saved. */
export function createStopwatch({
    save,
    onChange,
    onError,
}: {
    save: (clock: GameClockState) => Promise<unknown>;
    onChange: (reading: ClockReading) => void;
    // Null once a save gets through.
    onError: (message: string | null) => void;
}) {
    let latest = clockAtZero;
    // What the server last had, to go back to if it refuses a change.
    let onServer = clockAtZero;
    // One save in flight at a time; clicks made meanwhile are sent together after it.
    let saving = false;
    let unsaved = false;
    let savedAt = 0;

    function show(reading: ClockReading) {
        latest = reading;
        onChange(reading);
    }

    /** The clock on screen as of now, so a late save doesn't lose the time it waited. */
    function current(): ClockReading {
        const { clock, since } = latest;
        const now = Date.now();

        return {
            clock: {
                running: clock.running,
                elapsed: clockMs(clock, since, now),
                run: runMs(clock, since, now),
            },
            since: now,
        };
    }

    async function send() {
        if (saving) {
            unsaved = true;

            return;
        }

        saving = true;

        do {
            try {
                await keepTrying(
                    async () => {
                        unsaved = false;
                        const sent = current();
                        await save(sent.clock);
                        onServer = sent;
                    },
                    () =>
                        onError(
                            'The clock has not been saved yet. Keep this page open; it will keep trying.',
                        ),
                );
                onError(null);
            } catch {
                onError('The clock could not be saved. Please try again.');

                // Trying again only works from the server's clock: Start does nothing on a running one.
                if (!unsaved) {
                    show(onServer);
                }
            }
        } while (unsaved);

        saving = false;
        savedAt = Date.now();
    }

    function change(running: boolean, deltaMs = 0) {
        const { clock, since } = current();
        show({
            clock: {
                running,
                elapsed: Math.max(
                    0,
                    Math.min(maxClockMs, clock.elapsed + deltaMs),
                ),
                // Nudges move the game time only; the run carries on untouched.
                run: clock.run,
            },
            since,
        });
        send();
    }

    return {
        /** Take the server's clock, from a request made at askedAt. */
        load: (clock: GameClockState, askedAt: number) => {
            // Asked for before the last save arrived, so older than the screen: it would make the clock jump back.
            if (askedAt < savedAt) {
                return;
            }

            onServer = { clock, since: Date.now() };

            if (!saving) {
                show(onServer);
            }
        },
        start: () => {
            if (!latest.clock.running) {
                change(true);
            }
        },
        pause: () => {
            if (latest.clock.running) {
                change(false);
            }
        },
        // Shift the clock forwards or backwards, keeping it within range.
        adjust: (deltaMs: number) => change(latest.clock.running, deltaMs),
    };
}
