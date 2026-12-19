import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/api/client';
import { createStopwatch } from './stopwatch';

const stoppedOnServer = { elapsed: 0, running: false, run: 0 };
const save = vi.fn<(clock: object) => Promise<unknown>>();
const onError = vi.fn<(message: string | null) => void>();
const offline = new TypeError('Failed to fetch');

/** A stopwatch, and the clock it last put on screen. */
function setUp() {
    const onChange = vi.fn();
    const stopwatch = createStopwatch({ save, onChange, onError });

    return { stopwatch, shown: () => onChange.mock.lastCall?.[0].clock };
}

/** A save the test answers when it chooses. */
function heldSave() {
    let finish = () => {};
    save.mockReturnValueOnce(
        new Promise<void>((resolve) => (finish = resolve)),
    );

    return () => finish();
}

beforeEach(() => {
    vi.useFakeTimers();
    save.mockResolvedValue(undefined);
});

afterEach(() => {
    vi.useRealTimers();
    vi.resetAllMocks();
});

describe('the stopwatch', () => {
    it('sends clicks made during a save together after it', async () => {
        const { stopwatch } = setUp();
        const finish = heldSave();

        stopwatch.start();
        stopwatch.adjust(60_000);
        stopwatch.pause();
        expect(save).toHaveBeenCalledTimes(1);

        finish();
        await vi.advanceTimersByTimeAsync(0);
        expect(save).toHaveBeenCalledTimes(2);
        expect(save).toHaveBeenLastCalledWith(
            expect.objectContaining({ running: false, elapsed: 60_000 }),
        );
    });

    it.each([
        ['the connection drops', offline],
        ['the server is down', new ApiError(503, {})],
    ])(
        'sends a start again, with the time since, when %s',
        async (_, error) => {
            const { stopwatch } = setUp();
            save.mockRejectedValueOnce(error).mockRejectedValueOnce(error);

            stopwatch.start();
            await vi.advanceTimersByTimeAsync(4_000);

            expect(save).toHaveBeenCalledTimes(3);
            expect(save).toHaveBeenLastCalledWith({
                running: true,
                elapsed: 4_000,
                run: 4_000,
            });

            // It arrived, so nothing more is sent.
            await vi.advanceTimersByTimeAsync(60_000);
            expect(save).toHaveBeenCalledTimes(3);
        },
    );

    it('says a save is late only until it arrives', async () => {
        const { stopwatch } = setUp();
        save.mockRejectedValueOnce(offline);

        stopwatch.start();
        await vi.advanceTimersByTimeAsync(0);
        expect(onError).toHaveBeenLastCalledWith(
            expect.stringContaining('not been saved yet'),
        );

        await vi.advanceTimersByTimeAsync(2_000);
        expect(onError).toHaveBeenLastCalledWith(null);
    });

    it('keeps running through a reload while a save waits to be sent again', async () => {
        const { stopwatch, shown } = setUp();
        save.mockRejectedValueOnce(offline);

        stopwatch.start();
        await vi.advanceTimersByTimeAsync(1_000);
        stopwatch.load(stoppedOnServer, Date.now());

        expect(shown().running).toBe(true);
    });

    it('ignores a server copy asked for before the last save arrived', async () => {
        const { stopwatch, shown } = setUp();
        const finish = heldSave();

        stopwatch.start();
        await vi.advanceTimersByTimeAsync(100);
        const asked = Date.now();
        await vi.advanceTimersByTimeAsync(100);
        finish();
        await vi.advanceTimersByTimeAsync(100);

        stopwatch.load(stoppedOnServer, asked);
        expect(shown().running).toBe(true);

        stopwatch.load(stoppedOnServer, Date.now());
        expect(shown().running).toBe(false);
    });

    it('goes back to the server clock when the server refuses a save', async () => {
        const { stopwatch, shown } = setUp();
        stopwatch.load({ ...stoppedOnServer, elapsed: 90_000 }, Date.now());
        save.mockRejectedValueOnce(new ApiError(403, {}));

        stopwatch.start();
        expect(shown().running).toBe(true);
        await vi.advanceTimersByTimeAsync(60_000);

        expect(save).toHaveBeenCalledTimes(1);
        expect(onError).toHaveBeenLastCalledWith(
            'The clock could not be saved. Please try again.',
        );
        expect(shown()).toEqual({ ...stoppedOnServer, elapsed: 90_000 });
    });
});
