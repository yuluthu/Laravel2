import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { AppHeader } from '@/components/app-header';

/** The frame most pages share: browser title, site header and centred content. */
export function Page({
    title,
    children,
}: {
    title: string;
    children?: ReactNode;
}) {
    return (
        <>
            <Head title={title} />
            <div className="min-h-screen bg-[var(--tl-bg)] text-[var(--tl-text)]">
                <AppHeader />
                <main className="mx-auto max-w-6xl px-5 py-12">{children}</main>
            </div>
        </>
    );
}
