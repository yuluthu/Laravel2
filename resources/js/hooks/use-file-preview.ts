import { useEffect, useMemo } from 'react';

/** A temporary URL showing the chosen file, or null while none is chosen. */
export function useFilePreview(file: File | null): string | null {
    const url = useMemo(
        () => (file ? URL.createObjectURL(file) : null),
        [file],
    );

    useEffect(() => {
        if (url) {
            return () => URL.revokeObjectURL(url);
        }
    }, [url]);

    return url;
}
