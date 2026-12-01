import { Head, Link } from '@inertiajs/react';
import {
    CalendarDays,
    Flag,
    Shield,
    Trophy,
    Users,
} from 'lucide-react';
import type { CSSProperties } from 'react';
import { AppHeader } from '@/components/app-header';
import Board, { type BoardData } from '@/components/board';
import { login } from '@/routes';
import Dashboard from './dashboard';

const theme = {
    colour_background: '120b12',
    colour_dark: '8f988c',
    colour_primary: 'c8a2c8',
    colour_secondary: '372137',
    colour_text: 'f4f1ea',
    colour_text_faded: 'c5ccc0',
    colour_highlight: '5c375c',
}

type Board = BoardData;

const themeStyle = {
    '--tl-bg': `#${theme.colour_background}`,
    '--tl-dark': `#${theme.colour_dark}`,
    '--tl-primary': `#${theme.colour_primary}`,
    '--tl-secondary': `#${theme.colour_secondary}`,
    '--tl-text': `#${theme.colour_text}`,
    '--tl-faded': `#${theme.colour_text_faded}`,
    '--tl-highlight': `#${theme.colour_highlight}`,
} as CSSProperties;

const features = [
    {
        icon: Shield,
        title: 'Clubs and squads',
        copy: 'Keep every club, team, and contact in one roster instead of a stack of spreadsheets.',
    },
    {
        icon: Trophy,
        title: 'Draws that stay fair',
        copy: 'Set the format, dates, and groups, then publish a draw people can actually follow.',
    },
    {
        icon: CalendarDays,
        title: 'Fixtures with kickoff times',
        copy: 'Pair teams, lock the schedule, and move a match without rewriting the whole weekend.',
    },
    {
        icon: Flag,
        title: 'Match events as they happen',
        copy: 'Record goals, cards, and the final score so the table updates from the touchline.',
    },
];

export default function Welcome({
    board,
}: {
    canRegister?: boolean;
    board: Board;
}) {
    return (
        <>
            <Head title="QuadTrack" />
            <div
                className="min-h-screen bg-[var(--tl-bg)] text-[var(--tl-text)]"
                style={themeStyle}
            >
                <AppHeader />

                <main id="top">
                    <section className={`mx-auto grid max-w-6xl items-center gap-12 px-5 py-16 lg:grid-cols-[1.1fr_0.9fr] lg:py-24`}>
                        <div>
                            <p className={`mb-4 inline-flex items-center gap-2 rounded-full border border-[color-mix(in_srgb,var(--tl-primary)_30%,transparent)] bg-[color-mix(in_srgb,var(--tl-primary)_10%,transparent)] px-3 py-1 text-xs font-medium tracking-wide text-[var(--tl-primary)] uppercase`}>
                                For clubs, leagues, and one-off cups
                            </p>
                            <h1 className="max-w-xl text-4xl leading-[1.05] font-semibold tracking-tight text-balance sm:text-6xl">
                                QuadTrack
                            </h1>
                            <p className={`mt-5 max-w-lg text-lg leading-relaxed text-[var(--tl-text)]`}>
                                Bazinga
                            </p>
                            <div className="mt-8 flex flex-wrap items-center gap-3">
                                <Link
                                    href={login()}
                                    className={`rounded-full bg-[var(--tl-primary)] px-5 py-3 text-sm font-semibold text-[var(--tl-text)] hover:bg-[var(--tl-primary)]`}
                                >
                                    View Tournaments
                                </Link>
                                <a
                                    href="#draw"
                                    className={`rounded-full border border-white/15 px-5 py-3 text-sm font-medium text-[var(--tl-text)] hover:border-white/40`}
                                >
                                    See a sample draw
                                </a>
                            </div>
                        </div>

                            <Board initial={board} />
                    </section>

                </main>

                <footer className="border-t border-white/10">
                    <div className={`mx-auto flex max-w-6xl flex-col gap-2 px-5 py-8 text-sm text-[var(--tl-faded)] sm:flex-row sm:items-center sm:justify-between`}>
                        <p>QuadTrack</p>
                        <p>Clubs, teams, fixtures.</p>
                    </div>
                </footer>
            </div>
        </>
    );
}
