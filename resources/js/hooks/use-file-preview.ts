import { useEffect, useState } from 'react';

/** A data URL showing the chosen file, or null while none is chosen or it is still being read. */
export function useFilePreview(file: File | null): string | null {
    const [preview, setPreview] = useState<{ file: File; url: string } | null>(
        null,
    );

    // A data URL needs no revoking, so StrictMode's extra cleanup cannot break the preview.
    useEffect(() => {
        if (!file) {
            return;
        }

        const reader = new FileReader();
        reader.onload = () => setPreview({ file, url: String(reader.result) });
        reader.readAsDataURL(file);

        return () => reader.abort();
    }, [file]);

    return preview?.file === file ? preview.url : null;
}
