import { Head, Link } from '@inertiajs/react';
import { useEffect, useState, type CSSProperties, type FormEvent, type ReactNode } from 'react';
import { api, ApiError } from '@/api/client';
import { AppHeader } from '@/components/app-header';
import { teams as clubTeams } from '@/routes/clubs';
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

type Counts = {
    users: number;
    clubs: number;
    teams: number;
    tournaments: number;
    games: number;
};

type Person = {
    id: number;
    name: string;
    is_admin: boolean;
    club_name: string | null;
};

type Club = {
    id: number;
    name: string;
    admin_name: string | null;
};

type Tournament = {
    id: number;
    name: string;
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

const tabs = ['Users', 'Clubs', 'Events'] as const;

function formatDate(value: string): string {
    const [year, month, day] = value.split('-');

    return `${Number(day)} ${months[Number(month) - 1]} ${year}`;
}

export default function AdminIndex() {
    const [counts, setCounts] = useState<Counts | null>(null);
    const [users, setUsers] = useState<Person[]>([]);
    const [clubs, setClubs] = useState<Club[]>([]);
    const [tournaments, setTournaments] = useState<Tournament[]>([]);
    const [tab, setTab] = useState<(typeof tabs)[number]>('Users');
    const [name, setName] = useState('');
    const [email, setEmail] = useState('');
    const [saving, setSaving] = useState(false);
    const [formError, setFormError] = useState<string | null>(null);
    const [promoting, setPromoting] = useState<number | null>(null);

    useEffect(() => {
        api<{
            counts: Counts;
            users: Person[];
            clubs: Club[];
            tournaments: Tournament[];
        }>('/api/admin').then((data) => {
            setCounts(data.counts);
            setUsers(data.users);
            setClubs(data.clubs);
            setTournaments(data.tournaments);
        });
    }, []);

    function replaceUser(person: Person) {
        setUsers((current) =>
            [...current.filter((user) => user.id !== person.id), person].sort(
                (a, b) => a.name.localeCompare(b.name),
            ),
        );
    }

    async function addUser(event: FormEvent) {
        event.preventDefault();
        setSaving(true);
        setFormError(null);

        try {
            const person = await api<Person>('/api/admin/users', {
                method: 'POST',
                body: { name, email: email.trim() || null },
            });
            replaceUser(person);
            setCounts((current) =>
                current ? { ...current, users: current.users + 1 } : current,
            );
            setName('');
            setEmail('');
        } catch (error) {
            setFormError(
                error instanceof ApiError
                    ? (error.errors.email ??
                      error.errors.name ??
                      'Could not add that user.')
                    : 'Could not add that user.',
            );
        } finally {
            setSaving(false);
        }
    }

    async function makeAdmin(user: Person) {
        setPromoting(user.id);

        try {
            replaceUser(
                await api<Person>(`/api/admin/users/${user.id}/admin`, {
                    method: 'POST',
                }),
            );
        } finally {
            setPromoting(null);
        }
    }

    return (
        <>
            <Head title="Admin" />
            <div
                className="min-h-screen bg-[var(--tl-bg)] text-[var(--tl-text)]"
                style={themeStyle}
            >
                <AppHeader />
                <main className="mx-auto max-w-6xl px-5 py-12">
                    <p className="text-sm tracking-wide text-[var(--tl-primary)] uppercase">
                        Site admin
                    </p>
                    <h1 className="mt-2 text-4xl font-semibold tracking-tight">
                        Admin
                    </h1>
                    <p className="mt-3 max-w-xl text-[var(--tl-faded)]">
                        Users, clubs, and events across QuadTrack.
                    </p>

                    <dl className="mt-10 grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                        <Stat label="Users" value={counts?.users} />
                        <Stat label="Clubs" value={counts?.clubs} />
                        <Stat label="Teams" value={counts?.teams} />
                        <Stat label="Events" value={counts?.tournaments} />
                        <Stat label="Games" value={counts?.games} />
                    </dl>

                    <div className="mt-8 flex flex-wrap gap-2" role="tablist">
                        {tabs.map((name) => (
                            <button
                                key={name}
                                type="button"
                                role="tab"
                                aria-selected={tab === name}
                                onClick={() => setTab(name)}
                                className={
                                    tab === name
                                        ? 'h-10 rounded-full bg-[var(--tl-primary)] px-5 text-sm font-semibold text-[var(--tl-text)]'
                                        : 'h-10 rounded-full border border-white/15 px-5 text-sm text-[var(--tl-faded)] hover:text-white'
                                }
                            >
                                {name}
                            </button>
                        ))}
                    </div>

                    {tab === 'Users' && (
                        <section className="mt-6 rounded-3xl border border-white/10 bg-[var(--tl-secondary)] p-5">
                            <h2 className="text-sm font-medium tracking-wide text-[var(--tl-primary)] uppercase">
                                Users
                            </h2>
                            <form
                                onSubmit={addUser}
                                className="mt-4 grid gap-3 sm:grid-cols-[1fr_1fr_auto]"
                            >
                                <input
                                    value={name}
                                    onChange={(event) =>
                                        setName(event.target.value)
                                    }
                                    placeholder="Name"
                                    required
                                    className="h-10 rounded-xl border border-white/10 bg-[var(--tl-bg)] px-3 text-sm"
                                />
                                <input
                                    type="email"
                                    value={email}
                                    onChange={(event) =>
                                        setEmail(event.target.value)
                                    }
                                    placeholder="Email address (optional)"
                                    className="h-10 rounded-xl border border-white/10 bg-[var(--tl-bg)] px-3 text-sm"
                                />
                                <button
                                    type="submit"
                                    disabled={saving}
                                    className="h-10 rounded-full bg-[var(--tl-primary)] px-5 text-sm font-semibold text-[var(--tl-text)] hover:bg-[#d4b4d4] disabled:opacity-50"
                                >
                                    Add user
                                </button>
                            </form>
                            {formError && (
                                <p className="mt-3 text-sm text-red-200">
                                    {formError}
                                </p>
                            )}
                            <ul className="mt-4 divide-y divide-white/10">
                                {users.map((user) => (
                                    <li
                                        key={user.id}
                                        className="flex items-center justify-between gap-3 py-3"
                                    >
                                        <div className="min-w-0">
                                            <p>{user.name}</p>
                                            <p className="text-sm text-[var(--tl-faded)]">
                                                {user.club_name ?? 'No club'}
                                            </p>
                                        </div>
                                        {user.is_admin ? (
                                            <span className="shrink-0 rounded-full bg-[color-mix(in_srgb,var(--tl-primary)_15%,transparent)] px-3 py-1 text-xs font-medium text-[var(--tl-primary)]">
                                                Site admin
                                            </span>
                                        ) : (
                                            <button
                                                type="button"
                                                onClick={() => makeAdmin(user)}
                                                disabled={promoting === user.id}
                                                className="h-9 shrink-0 rounded-full border border-white/15 px-4 text-sm hover:bg-white/5 disabled:opacity-50"
                                            >
                                                Make site admin
                                            </button>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}

                    {tab === 'Clubs' && (
                        <Panel title="Clubs">
                            {clubs.map((club) => (
                                <li key={club.id} className="py-3">
                                    <Link
                                        href={clubTeams(club.id)}
                                        className="hover:text-[var(--tl-primary)]"
                                    >
                                        {club.name}
                                    </Link>
                                    <p className="text-sm text-[var(--tl-faded)]">
                                        {club.admin_name ?? 'No club admin'}
                                    </p>
                                </li>
                            ))}
                        </Panel>
                    )}
                    {tab === 'Events' && (
                        <Panel title="Events">
                            {tournaments.map((tournament) => (
                                <li key={tournament.id} className="py-3">
                                    <Link
                                        href={tournamentShow(tournament.id)}
                                        className="hover:text-[var(--tl-primary)]"
                                    >
                                        {tournament.name}
                                    </Link>
                                    <p className="text-sm text-[var(--tl-faded)]">
                                        {formatDate(tournament.date_start)}
                                        <span className="mx-2 text-[var(--tl-dark)]">
                                            –
                                        </span>
                                        {formatDate(tournament.date_end)}
                                    </p>
                                </li>
                            ))}
                        </Panel>
                    )}
                </main>
            </div>
        </>
    );
}

function Stat({ label, value }: { label: string; value?: number }) {
    return (
        <div className="rounded-3xl border border-white/10 bg-[var(--tl-secondary)] px-5 py-4">
            <dt className="text-sm text-[var(--tl-faded)]">{label}</dt>
            <dd className="mt-1 text-2xl font-semibold">{value ?? '–'}</dd>
        </div>
    );
}

function Panel({
    title,
    children,
}: {
    title: string;
    children: ReactNode;
}) {
    return (
        <section className="mt-6 rounded-3xl border border-white/10 bg-[var(--tl-secondary)] p-5">
            <h2 className="text-sm font-medium tracking-wide text-[var(--tl-primary)] uppercase">
                {title}
            </h2>
            <ul className="mt-4 divide-y divide-white/10">{children}</ul>
        </section>
    );
}
