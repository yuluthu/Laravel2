import { Head, Link, useForm } from '@inertiajs/react';
import { useEffect, useState, type CSSProperties, type FormEvent } from 'react';
import { ApiError, api } from '@/api/client';
import { AppHeader } from '@/components/app-header';
import InputError from '@/components/input-error';
import {
    tournamentTypeLabel,
    tournamentTypeOptions,
} from '@/lib/tournament-types';
import { show as tournamentShow } from '@/routes/tournaments';

const themeStyle = {
    '--tl-bg': '#120b12',
    '--tl-dark': '#8f988c',
    '--tl-primary': '#c8a2c8',
    '--tl-secondary': '#372137',
    '--tl-text': '#f4f1ea',
    '--tl-faded': '#c5ccc0',
    '--tl-highlight': '#5c375c',
} as CSSProperties;

type Tournament = {
    id: number;
    name: string;
    logo: string | null;
    tournament_type: number;
    date_start: string;
    date_end: string;
};

const months = [
    'Jan',
    'Feb',
    'Mar',
    'Apr',
    'May',
    'Jun',
    'Jul',
    'Aug',
    'Sep',
    'Oct',
    'Nov',
    'Dec',
];

const fieldClass =
    'h-10 rounded-xl border border-white/15 bg-[var(--tl-bg)] px-3 text-sm text-[var(--tl-text)] outline-none focus:border-[var(--tl-primary)]';

const fileClass =
    'block w-full text-sm text-[var(--tl-faded)] file:mr-3 file:h-10 file:rounded-full file:border-0 file:bg-[var(--tl-primary)] file:px-4 file:text-sm file:font-semibold file:text-[var(--tl-text)]';

function formatDate(value: string): string {
    const [year, month, day] = value.split('-');

    return `${Number(day)} ${months[Number(month) - 1]} ${year}`;
}

export default function TournamentsIndex() {
    const [tournaments, setTournaments] = useState<Tournament[]>([]);
    const [canCreate, setCanCreate] = useState(false);
    const [saving, setSaving] = useState(false);
    const [logo, setLogo] = useState<File | null>(null);
    const [logoKey, setLogoKey] = useState(0);
    const add = useForm({
        name: '',
        tournament_type: '1',
        date_start: '',
        date_end: '',
        logo: '',
    });

    function loadTournaments() {
        api<{ tournaments: Tournament[]; canCreate: boolean }>(
            '/api/tournaments',
        ).then((data) => {
            setTournaments(data.tournaments);
            setCanCreate(data.canCreate);
        });
    }

    useEffect(() => {
        loadTournaments();
    }, []);

    async function createTournament(event: FormEvent) {
        event.preventDefault();
        add.clearErrors();
        setSaving(true);

        try {
            const body = new FormData();
            body.append('name', add.data.name);
            body.append('tournament_type', add.data.tournament_type);
            body.append('date_start', add.data.date_start);
            body.append('date_end', add.data.date_end);
            if (logo) {
                body.append('logo', logo);
            }

            const created = await api<Tournament>('/api/tournaments', {
                method: 'POST',
                body,
            });
            add.reset('name', 'date_start', 'date_end');
            setLogo(null);
            setLogoKey((key) => key + 1);
            setTournaments((current) =>
                [...current, created].sort((left, right) => {
                    const byDate = right.date_start.localeCompare(
                        left.date_start,
                    );

                    return byDate !== 0
                        ? byDate
                        : left.name.localeCompare(right.name);
                }),
            );
            loadTournaments();
        } catch (error) {
            if (error instanceof ApiError) {
                for (const [field, message] of Object.entries(error.errors)) {
                    add.setError(field as 'name', message);
                }
            }
        } finally {
            setSaving(false);
        }
    }

    return (
        <>
            <Head title="Tournaments" />
            <div
                className="min-h-screen bg-[var(--tl-bg)] text-[var(--tl-text)]"
                style={themeStyle}
            >
                <AppHeader />
                <main className="mx-auto max-w-6xl px-5 py-12">
                    <p className="text-sm tracking-wide text-[var(--tl-primary)] uppercase">
                        Tournaments
                    </p>
                    <h1 className="mt-2 text-4xl font-semibold tracking-tight">
                        Fixtures on the calendar.
                    </h1>
                    <p className="mt-3 max-w-xl text-[var(--tl-faded)]">
                        {tournaments.length === 0
                            ? 'No tournaments have been added yet.'
                            : `${tournaments.length} ${tournaments.length === 1 ? 'tournament' : 'tournaments'} on the books.`}
                    </p>

                    {canCreate && (
                        <form
                            onSubmit={createTournament}
                            className="mt-10 rounded-3xl border border-white/10 bg-[var(--tl-highlight)] p-6"
                        >
                            <h2 className="text-lg font-semibold">
                                Add a tournament
                            </h2>
                            <div className="mt-4 grid gap-3 md:grid-cols-2 xl:grid-cols-[1.4fr_11rem_11rem_11rem_auto] xl:items-start">
                                <div>
                                    <input
                                        value={add.data.name}
                                        onChange={(event) =>
                                            add.setData(
                                                'name',
                                                event.target.value,
                                            )
                                        }
                                        placeholder="Tournament name"
                                        className={`${fieldClass} w-full`}
                                        required
                                        minLength={5}
                                        maxLength={255}
                                    />
                                    <InputError
                                        message={add.errors.name}
                                        className="mt-2"
                                    />
                                </div>
                                <div>
                                    <select
                                        value={add.data.tournament_type}
                                        onChange={(event) =>
                                            add.setData(
                                                'tournament_type',
                                                event.target.value,
                                            )
                                        }
                                        aria-label="Tournament type"
                                        className={`${fieldClass} w-full`}
                                    >
                                        {tournamentTypeOptions.map((option) => (
                                            <option
                                                key={option.value}
                                                value={option.value}
                                            >
                                                {option.label}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError
                                        message={add.errors.tournament_type}
                                        className="mt-2"
                                    />
                                </div>
                                <div>
                                    <input
                                        type="date"
                                        value={add.data.date_start}
                                        onChange={(event) =>
                                            add.setData(
                                                'date_start',
                                                event.target.value,
                                            )
                                        }
                                        aria-label="Start date"
                                        className={`${fieldClass} w-full`}
                                        required
                                    />
                                    <InputError
                                        message={add.errors.date_start}
                                        className="mt-2"
                                    />
                                </div>
                                <div>
                                    <input
                                        type="date"
                                        value={add.data.date_end}
                                        onChange={(event) =>
                                            add.setData(
                                                'date_end',
                                                event.target.value,
                                            )
                                        }
                                        aria-label="End date"
                                        className={`${fieldClass} w-full`}
                                        required
                                    />
                                    <InputError
                                        message={add.errors.date_end}
                                        className="mt-2"
                                    />
                                </div>
                                <button
                                    type="submit"
                                    disabled={saving}
                                    className="h-10 rounded-full bg-[var(--tl-primary)] px-5 text-sm font-semibold text-[var(--tl-text)] hover:bg-[#d4b4d4] disabled:opacity-50"
                                >
                                    Add tournament
                                </button>
                            </div>
                            <div className="mt-3 max-w-md">
                                <label className="text-sm text-[var(--tl-faded)]">
                                    Logo
                                </label>
                                <input
                                    key={logoKey}
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp,image/gif"
                                    aria-label="Tournament logo"
                                    onChange={(event) =>
                                        setLogo(event.target.files?.[0] ?? null)
                                    }
                                    className={`${fileClass} mt-1`}
                                />
                                <InputError
                                    message={add.errors.logo}
                                    className="mt-2"
                                />
                            </div>
                        </form>
                    )}

                    <ul className="mt-10 grid gap-4 sm:grid-cols-2">
                        {tournaments.map((tournament) => (
                            <li key={tournament.id}>
                                <Link
                                    href={tournamentShow(tournament.id)}
                                    className="block rounded-3xl border border-white/10 bg-[var(--tl-highlight)] p-6 hover:border-[var(--tl-primary)]"
                                >
                                <div className="flex items-start justify-between gap-3">
                                    <div className="flex items-center gap-3">
                                        {tournament.logo && (
                                            <img
                                                src={tournament.logo}
                                                alt=""
                                                className="h-12 w-12 rounded-2xl object-cover"
                                            />
                                        )}
                                        <h2 className="text-xl font-semibold">
                                            {tournament.name}
                                        </h2>
                                    </div>
                                    <span className="rounded-full bg-[color-mix(in_srgb,var(--tl-primary)_15%,transparent)] px-3 py-1 text-xs font-medium text-[var(--tl-primary)]">
                                        {tournamentTypeLabel(
                                            tournament.tournament_type,
                                        )}
                                    </span>
                                </div>
                                <p className="mt-3 text-sm text-[var(--tl-faded)]">
                                    {formatDate(tournament.date_start)}
                                    <span className="mx-2 text-[var(--tl-dark)]">
                                        –
                                    </span>
                                    {formatDate(tournament.date_end)}
                                </p>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </main>
            </div>
        </>
    );
}
