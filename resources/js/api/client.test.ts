import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api, ApiError, keepTrying } from './client';
import Query from './Query';

const live = vi.hoisted(() => ({ socketId: undefined as string | undefined }));

vi.mock('@laravel/echo-react', () => ({
    echoIsConfigured: () => live.socketId !== undefined,
    echo: () => ({ socketId: () => live.socketId }),
}));

const fetchMock = vi.fn<typeof fetch>();

function respond(status: number, body?: unknown) {
    fetchMock.mockResolvedValueOnce(
        new Response(body === undefined ? null : JSON.stringify(body), {
            status,
        }),
    );
}

/** The options the last fetch was called with. */
function sent() {
    const options = fetchMock.mock.lastCall?.[1];

    return { ...options, headers: options?.headers as Record<string, string> };
}

beforeEach(() => {
    vi.stubGlobal('fetch', fetchMock);
    vi.stubGlobal('document', { cookie: '' });
});

afterEach(() => {
    vi.unstubAllGlobals();
    fetchMock.mockReset();
    live.socketId = undefined;
});

describe('api', () => {
    it('sends JSON with the decoded XSRF token and returns the reply', async () => {
        document.cookie = 'font=default; XSRF-TOKEN=abc%3D%3D; other=1';
        respond(201, { id: 5 });

        expect(
            await api('/api/teams', { method: 'POST', body: { name: 'Owls' } }),
        ).toEqual({ id: 5 });

        expect(sent().method).toBe('POST');
        expect(sent().body).toBe('{"name":"Owls"}');
        expect(sent().headers).toMatchObject({
            'X-XSRF-TOKEN': 'abc==',
            'Content-Type': 'application/json',
        });
    });

    it('sends the socket id only once live updates are connected', async () => {
        respond(200, {});
        await api('/api/board');
        expect(sent().headers).not.toHaveProperty('X-Socket-ID');

        live.socketId = '12.34';
        respond(200, {});
        await api('/api/board');
        expect(sent().headers['X-Socket-ID']).toBe('12.34');
    });

    it('sends a file PATCH as a POST with the real method in a header', async () => {
        const body = new FormData();
        respond(204);

        await api('/api/clubs/1', { method: 'PATCH', body });

        expect(sent().method).toBe('POST');
        expect(sent().body).toBe(body);
        expect(sent().headers['X-HTTP-METHOD-OVERRIDE']).toBe('PATCH');
        // The browser sets this itself, with the form's boundary.
        expect(sent().headers).not.toHaveProperty('Content-Type');
    });

    it('leaves a file POST alone', async () => {
        respond(201, {});

        await api('/api/clubs', { method: 'POST', body: new FormData() });

        expect(sent().headers).not.toHaveProperty('X-HTTP-METHOD-OVERRIDE');
    });

    it('returns undefined for an empty 204', async () => {
        respond(204);

        expect(await api('/api/teams/1', { method: 'DELETE' })).toBeUndefined();
    });

    it('turns a 422 into the first message for each field', async () => {
        respond(422, {
            errors: { name: ['Too short.', 'Taken.'], code: 'Wrong.' },
        });

        const error = await api('/api/teams').catch((e: unknown) => e);

        expect(error).toBeInstanceOf(ApiError);
        expect(error).toMatchObject({
            status: 422,
            errors: { name: 'Too short.', code: 'Wrong.' },
        });
    });

    it('throws the status of any other failure', async () => {
        respond(403, { message: 'Forbidden' });

        await expect(api('/api/admin')).rejects.toMatchObject({
            status: 403,
            errors: {},
        });
    });
});

describe('Query', () => {
    it('resolves short, absolute-path and full addresses', async () => {
        vi.stubGlobal('location', { origin: 'https://scores.test' });

        for (const [endpoint, url] of [
            ['clubs', 'https://scores.test/api/clubs'],
            ['/clubs', 'https://scores.test/api/clubs'],
            ['/api/board', 'https://scores.test/api/board'],
            ['https://other.test/x', 'https://other.test/x'],
        ]) {
            respond(200, { ok: true });
            expect(await Query(endpoint)).toEqual({ ok: true });
            expect(fetchMock.mock.lastCall?.[0]).toBe(url);
        }
    });

    it('throws the status when the request fails', async () => {
        respond(500);

        await expect(Query('clubs')).rejects.toThrow('500');
    });
});

describe('keepTrying', () => {
    beforeEach(() => void vi.useFakeTimers());
    afterEach(() => void vi.useRealTimers());

    it('asks again until the request gets through', async () => {
        fetchMock.mockRejectedValueOnce(new TypeError('Failed to fetch'));
        respond(502);
        respond(200, { id: 5 });
        const onLost = vi.fn();

        const reply = keepTrying(() => api('/api/games/5'), onLost);
        await vi.advanceTimersByTimeAsync(4_000);

        expect(await reply).toEqual({ id: 5 });
        expect(onLost).toHaveBeenCalledTimes(2);
    });

    it('gives up when the server refuses', async () => {
        respond(404);

        await expect(
            keepTrying(() => api('/api/games/5'), vi.fn()),
        ).rejects.toMatchObject({ status: 404 });
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });
});
