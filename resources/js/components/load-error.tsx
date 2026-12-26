import { useCallback, useRef, useState } from 'react';
import { loadErrorMessage } from '@/lib/save-errors';

/**
 * Follows a page's loads: gives the message for <LoadError>, null once a load works, and the
 * function to pass each load to. That never throws, so a failed reload can't look like a failed save.
 */
export function useLoadError(what: string) {
    const [message, setMessage] = useState<string | null>(null);
    const loaded = useRef(false);

    const track = useCallback(
        async (load: Promise<unknown>): Promise<void> => {
            try {
                await load;
                loaded.current = true;
                setMessage(null);
            } catch (error) {
                setMessage(loadErrorMessage(error, what, loaded.current));
            }
        },
        [what],
    );

    return [message, track] as const;
}

/** Stays in view under the site header, as what was pressed can be far down the page. */
export function LoadError({ message }: { message: string | null }) {
    return message ? (
        <p
            role="alert"
            className="sticky top-20 z-10 mt-6 rounded-xl border border-red-300/40 bg-[var(--tl-bg)] px-4 py-2 text-center text-sm text-red-200"
        >
            {message}
        </p>
    ) : null;
}
