import { Head, usePage } from '@inertiajs/react';
import type { CSSProperties } from 'react';
import { AppHeader } from '@/components/app-header';
import Board from '@/components/board';

const themeStyle = {
    '--tl-bg': '#120b12',
    '--tl-dark': '#8f988c',
    '--tl-primary': '#c8a2c8',
    '--tl-secondary': '#372137',
    '--tl-text': '#f4f1ea',
    '--tl-faded': '#c5ccc0',
    '--tl-highlight': '#5c375c',
} as CSSProperties;

export default function Dashboard() {
    const { auth } = usePage().props;
    const name = auth.user?.name ?? 'there';

    return (
        <>
            <Head title="Dashboard" />
            <div
                className="min-h-screen bg-[var(--tl-bg)] text-[var(--tl-text)]"
                style={themeStyle}
            >
                <AppHeader />

                <main className="mx-auto max-w-6xl px-5 py-12">
                    <h1 className="mt-2 text-4xl font-semibold tracking-tight">
                        Good to see you, {name}.
                    </h1>

                    <Board logos roster className="mt-10" />
                </main>
            </div>
        </>
    );
}
