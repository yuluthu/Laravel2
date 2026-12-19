import { ApiError } from '@/api/client';

/** The first thing the server said was wrong, or the fallback when it gave no reason. */
export function errorMessage(error: unknown, fallback: string): string {
    return (
        (error instanceof ApiError && Object.values(error.errors)[0]) ||
        fallback
    );
}

/**
 * Puts a failed save's messages on its form: each under its field, or under `form`, shown by
 * <FormError>, when no field is to blame (the server or the connection failed).
 */
export function showSaveErrors(
    form: { setError: (field: never, message: string) => void },
    error: unknown,
): void {
    const errors =
        error instanceof ApiError && Object.keys(error.errors).length > 0
            ? error.errors
            : { form: 'That could not be saved. Please try again.' };

    for (const [field, message] of Object.entries(errors)) {
        form.setError(field as never, message);
    }
}
