import { readFileSync } from 'node:fs';
import { describe, expect, it, vi } from 'vitest';
import {
    clockMs,
    formatClock,
    maxClockMs,
    newestClock,
    onConnected,
    runMs,
} from './game-clock';

const socket = vi.hoisted(() => ({
    status: 'connecting',
    listeners: new Set<(status: string) => void>(),
}));

vi.mock('@laravel/echo-react', () => ({
    echo: () => ({
        connectionStatus: () => socket.status,
        connector: {
            onConnectionChange: (listener: (status: string) => void) => {
                socket.listeners.add(listener);

                return () => socket.listeners.delete(listener);
            },
        },
    }),
}));

/** Echo reports most changes twice: as the change itself, and as "any change". */
function socketBecomes(status: string) {
    socket.status = status;
    socket.listeners.forEach((listener) => listener(status));
    socket.listeners.forEach((listener) => listener(status));
}

const running = { elapsed: 60_000, running: true, run: 50_000 };
const stopped = { ...running, running: false };

describe('clockMs and runMs', () => {
    it('add the time since the reading only while running', () => {
        expect(clockMs(running, 1_000, 6_000)).toBe(65_000);
        expect(runMs(running, 1_000, 6_000)).toBe(55_000);
        expect(clockMs(stopped, 1_000, 6_000)).toBe(60_000);
        expect(runMs(stopped, 1_000, 6_000)).toBe(50_000);
    });

    it('never go backwards when the reading is newer than now', () => {
        expect(clockMs(running, 6_000, 1_000)).toBe(60_000);
        expect(runMs(running, 6_000, 1_000)).toBe(50_000);
    });

    it('stop the clock, but not run time, at the limit', () => {
        const late = { ...running, elapsed: maxClockMs - 1_000 };

        expect(clockMs(late, 0, 5_000)).toBe(maxClockMs);
        expect(runMs(late, 0, 5_000)).toBe(55_000);
    });

    it('share their limit with the server', () => {
        const php = readFileSync('app/Support/GameClock.php', 'utf8');
        const limit = php.match(
            /MAX_MS = \((\d+) \* (\d+) - (\d+)\) \* (\d+);/,
        );

        expect(limit).not.toBeNull();
        const [minutes, seconds, less, ms] = limit!.slice(1).map(Number);
        expect((minutes * seconds - less) * ms).toBe(maxClockMs);
    });
});

describe('formatClock', () => {
    it('shows minutes past the hour and two-digit seconds', () => {
        expect(formatClock(0)).toBe('0:00');
        expect(formatClock(9_999)).toBe('0:09');
        expect(formatClock(65_000)).toBe('1:05');
        expect(formatClock(maxClockMs)).toBe('120:59');
    });
});

describe('newestClock', () => {
    const live = { clock: stopped, since: 2_000, started: true };

    it('takes the live update only when it arrived after the page load', () => {
        expect(newestClock(running, false, 1_000, live)).toBe(live);

        const loaded = { clock: running, started: false, since: 3_000 };
        expect(newestClock(running, false, 3_000, live)).toEqual(loaded);
        expect(newestClock(running, false, 3_000, undefined)).toEqual(loaded);
    });
});

describe('onConnected', () => {
    it('calls back once each time the connection comes up, until stopped', () => {
        const callback = vi.fn();
        const stop = onConnected(callback);

        socketBecomes('connected');
        expect(callback).toHaveBeenCalledTimes(1);

        socketBecomes('connecting');
        socketBecomes('failed');
        expect(callback).toHaveBeenCalledTimes(1);

        socketBecomes('connected');
        expect(callback).toHaveBeenCalledTimes(2);

        stop();
        socketBecomes('connecting');
        socketBecomes('connected');
        expect(callback).toHaveBeenCalledTimes(2);
    });

    it('leaves a page that was connected all along alone', () => {
        socket.status = 'connected';
        const callback = vi.fn();
        const stop = onConnected(callback);

        socketBecomes('connected');
        expect(callback).not.toHaveBeenCalled();
        stop();
    });
});
