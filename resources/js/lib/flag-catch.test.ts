import { expect, it } from 'vitest';
import { flagMark } from './flag-catch';

it('marks both scores once the flag is caught, and neither before', () => {
    expect(flagMark(1, 1)).toBe('*');
    expect(flagMark(2, 1)).toBe('°');
    expect(flagMark(1, null)).toBe('');
    expect(flagMark(1, undefined)).toBe('');
});
