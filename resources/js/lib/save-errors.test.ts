import { describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/api/client';
import {
    errorMessage,
    loadErrorMessage,
    showSaveErrors,
} from '@/lib/save-errors';

const signedOut = 'You have been signed out. Sign in again, then try again.';

function shown(error: unknown) {
    const form = { setError: vi.fn() };
    showSaveErrors(form, error);

    return form.setError.mock.calls;
}

describe('showSaveErrors', () => {
    it('puts each validation message under its field', () => {
        expect(
            shown(new ApiError(422, { name: 'Too short.', logo: 'Too big.' })),
        ).toEqual([
            ['name', 'Too short.'],
            ['logo', 'Too big.'],
        ]);
    });

    it.each([
        ['a server error', new ApiError(500, {})],
        ['a lost connection', new TypeError('Failed to fetch')],
    ])('says the save failed after %s', (_, error) => {
        expect(shown(error)).toEqual([
            ['form', 'That could not be saved. Please try again.'],
        ]);
    });

    it.each([401, 419])('says to sign in again after a %i', (status) => {
        expect(shown(new ApiError(status, {}))).toEqual([['form', signedOut]]);
    });
});

describe('errorMessage', () => {
    it("uses the server's first message, or the fallback without one", () => {
        expect(
            errorMessage(new ApiError(422, { a: 'A.', b: 'B.' }), 'No.'),
        ).toBe('A.');
        expect(errorMessage(new ApiError(500, {}), 'No.')).toBe('No.');
        expect(errorMessage(new TypeError('offline'), 'No.')).toBe('No.');
    });

    it.each([401, 419])('says to sign in again after a %i', (status) => {
        expect(errorMessage(new ApiError(status, {}), 'No.')).toBe(signedOut);
    });

    it('starts with who it is about, unless the reader is signed out', () => {
        const message = (error: unknown) =>
            errorMessage(error, 'could not be removed.', 'Sam');

        expect(message(new ApiError(422, { a: 'A.' }))).toBe('Sam: A.');
        expect(message(new ApiError(500, {}))).toBe(
            'Sam: could not be removed.',
        );
        expect(message(new ApiError(401, {}))).toBe(signedOut);
    });
});

describe('loadErrorMessage', () => {
    const missing = new ApiError(404, {});
    const offline = new TypeError('Failed to fetch');

    it('says why nothing is shown when the first load fails', () => {
        expect(loadErrorMessage(missing, 'This event', false)).toBe(
            'This event could not be found.',
        );
        expect(loadErrorMessage(offline, 'This event', false)).toBe(
            'This event could not be loaded. Please refresh the page.',
        );
    });

    it('says the page may be out of date when a later load fails', () => {
        for (const error of [missing, offline]) {
            expect(loadErrorMessage(error, 'This event', true)).toBe(
                'The latest changes could not be loaded, so this page may be out of date. Please refresh the page.',
            );
        }
    });
});
