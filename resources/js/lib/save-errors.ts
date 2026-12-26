import { ApiError } from '@/api/client';

/**
 * The first thing the server said was wrong, or the fallback when it gave no reason. `about`
 * starts it with who it concerns, except when the problem is the reader's own sign-in.
 */
export function errorMessage(
    error: unknown,
    fallback: string,
    about?: string,
): string {
    // 419 is an expired page session, which is what a save usually meets first.
    if (error instanceof ApiError && [401, 419].includes(error.status)) {
        return 'You have been signed out. Sign in again, then try again.';
    }

    const message =
        (error instanceof ApiError && Object.values(error.errors)[0]) ||
        fallback;

    return about ? `${about}: ${message}` : message;
}

/** Why a page has nothing to show, or may be showing old data when it had `loaded` before. */
export function loadErrorMessage(
    error: unknown,
    what: string,
    loaded: boolean,
): string {
    if (loaded) {
        return 'The latest changes could not be loaded, so this page may be out of date. Please refresh the page.';
    }

    return error instanceof ApiError && error.status === 404
        ? `${what} could not be found.`
        : `${what} could not be loaded. Please refresh the page.`;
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
            : {
                  form: errorMessage(
                      error,
                      'That could not be saved. Please try again.',
                  ),
              };

    for (const [field, message] of Object.entries(errors)) {
        form.setError(field as never, message);
    }
}
