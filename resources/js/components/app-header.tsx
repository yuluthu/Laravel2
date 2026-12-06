import { Link, usePage } from '@inertiajs/react';
import { Trophy } from 'lucide-react';
import { useState } from 'react';
import type { CSSProperties } from 'react';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { dashboard, home, login, logout, register } from '@/routes';
import { index as clubs } from '@/routes/clubs';
import { index as events } from '@/routes/events';
import { edit } from '@/routes/profile';
import type { BreadcrumbItem } from '@/types';

type Props = {
    breadcrumbs?: BreadcrumbItem[];
};

const themeStyle = {
    '--tl-bg': '#120b12',
    '--tl-primary': '#c8a2c8',
    '--tl-text': '#f4f1ea',
    '--tl-faded': '#c5ccc0',
} as CSSProperties;

export function AppHeader({ breadcrumbs = [] }: Props) {
    const { auth, canRegister = true } = usePage<{
        canRegister?: boolean;
    }>().props;
    const signedIn = Boolean(auth.user);
    const [open, setOpen] = useState(false);

    return (
        <>
            <header
                className="sticky top-0 z-20 border-b border-white/10 bg-[color-mix(in_srgb,var(--tl-bg)_90%,transparent)] text-[var(--tl-text)] backdrop-blur"
                style={themeStyle}
            >
                <div className="mx-auto flex max-w-6xl items-center justify-between gap-4 px-5 py-4">
                    <div className="flex items-center gap-6">
                        <Link
                            href={home()}
                            className="flex items-center gap-2 font-semibold tracking-tight"
                        >
                            <span className="grid size-8 place-items-center rounded-full bg-[var(--tl-primary)] text-[var(--tl-text)]">
                                <Trophy className="size-4" />
                            </span>
                            {import.meta.env.VITE_APP_NAME}
                        </Link>
                        <nav className="hidden items-center gap-1 text-sm md:flex">
                            <SiteLinks
                                signedIn={signedIn}
                                siteAdmin={Boolean(auth.user?.is_admin)}
                            />
                        </nav>
                    </div>
                    <div className="flex items-center gap-3">
                        <nav className="hidden items-center gap-3 text-sm md:flex">
                            <AccountLinks
                                signedIn={signedIn}
                                canRegister={canRegister}
                            />
                        </nav>
                        <button
                            type="button"
                            className="rounded-md border border-white/15 px-3 py-1.5 text-sm md:hidden"
                            aria-expanded={open}
                            onClick={() => setOpen((value) => !value)}
                        >
                            Menu
                        </button>
                    </div>
                </div>
                {open && (
                    <div className="flex flex-col gap-3 border-t border-white/10 px-5 py-4 text-sm md:hidden">
                        <SiteLinks
                            signedIn={signedIn}
                            siteAdmin={Boolean(auth.user?.is_admin)}
                            onNavigate={() => setOpen(false)}
                        />
                        <div className="border-t border-white/10" />
                        <AccountLinks
                            signedIn={signedIn}
                            canRegister={canRegister}
                            onNavigate={() => setOpen(false)}
                        />
                    </div>
                )}
            </header>
            {breadcrumbs.length > 1 && (
                <div
                    className="border-b border-white/10 text-[var(--tl-faded)]"
                    style={themeStyle}
                >
                    <div className="mx-auto flex h-12 w-full items-center px-5 md:max-w-6xl">
                        <Breadcrumbs breadcrumbs={breadcrumbs} />
                    </div>
                </div>
            )}
        </>
    );
}

function SiteLinks({
    signedIn,
    siteAdmin,
    onNavigate,
}: {
    signedIn: boolean;
    siteAdmin: boolean;
    onNavigate?: () => void;
}) {
    return (
        <>
            {signedIn && (
                <Link
                    href={dashboard()}
                    className="px-3 py-2 text-[var(--tl-faded)] hover:text-white"
                    onClick={onNavigate}
                >
                    Dashboard
                </Link>
            )}
            <Link
                href={clubs()}
                className="px-3 py-2 text-[var(--tl-faded)] hover:text-white"
                onClick={onNavigate}
            >
                Clubs
            </Link>
            <Link
                href={events()}
                className="px-3 py-2 text-[var(--tl-faded)] hover:text-white"
                onClick={onNavigate}
            >
                Events
            </Link>
            {signedIn && siteAdmin && (
                <Link
                    href="/admin"
                    className="px-3 py-2 text-[var(--tl-faded)] hover:text-white"
                    onClick={onNavigate}
                >
                    Admin
                </Link>
            )}
        </>
    );
}

function AccountLinks({
    signedIn,
    canRegister,
    onNavigate,
}: {
    signedIn: boolean;
    canRegister: boolean;
    onNavigate?: () => void;
}) {
    if (signedIn) {
        return (
            <>
                <Link
                    href={edit()}
                    className="px-3 py-2 text-[var(--tl-faded)] hover:text-white"
                    onClick={onNavigate}
                >
                    Settings
                </Link>
                <Link
                    href={logout()}
                    as="button"
                    className="rounded-full bg-[var(--tl-primary)] px-4 py-2 text-left font-semibold text-[var(--tl-text)] hover:bg-[#d4b4d4]"
                    onClick={onNavigate}
                >
                    Log out
                </Link>
            </>
        );
    }

    return (
        <>
            {canRegister && (
                <Link
                    href={register()}
                    className="px-3 py-2 text-[var(--tl-text)] hover:text-white"
                    onClick={onNavigate}
                >
                    Register
                </Link>
            )}
            <Link
                href={login()}
                className="rounded-full bg-[var(--tl-primary)] px-4 py-2 font-semibold text-[var(--tl-text)] hover:bg-[#d4b4d4]"
                onClick={onNavigate}
            >
                Login
            </Link>
        </>
    );
}
