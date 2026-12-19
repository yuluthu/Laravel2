import { describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/api/client';
import { errorMessage, showSaveErrors } from '@/lib/save-errors';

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
});

describe('errorMessage', () => {
    it("uses the server's first message, or the fallback without one", () => {
        expect(
            errorMessage(new ApiError(422, { a: 'A.', b: 'B.' }), 'No.'),
        ).toBe('A.');
        expect(errorMessage(new ApiError(500, {}), 'No.')).toBe('No.');
        expect(errorMessage(new TypeError('offline'), 'No.')).toBe('No.');
    });
});
