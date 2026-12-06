import { Head, Link } from '@inertiajs/react';
import { useEffect, useState    } from 'react';
import type {CSSProperties, FormEvent, ReactNode} from 'react';
import { api, ApiError } from '@/api/client';
import { AppHeader } from '@/components/app-header';
import { teams as clubTeams } from '@/routes/clubs';
import { show as eventShow } from '@/routes/events';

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
    events: number;
    games: number;
};

type Person = {
    id: number;
    name: string;
    is_admin: boolean;
    is_tournament_admin: boolean;
    club_name: string | null;
    admin_clubs: { id: number; name: string }[];
};

type Roles = {
    is_admin: boolean;
    is_tournament_admin: boolean;
    club_ids: number[];
};

type Club = {
    id: number;
    name: string;
    admin_names: string[];
};

type EventInfo = {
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
    const [events, setEvents] = useState<EventInfo[]>([]);
    const [tab, setTab] = useState<(typeof tabs)[number]>('Users');
    const [name, setName] = useState('');
    const [email, setEmail] = useState('');
    const [saving, setSaving] = useState(false);
    const [formError, setFormError] = useState<string | null>(null);
    const [savingRoles, setSavingRoles] = useState<number | null>(null);
    const [roleErrors, setRoleErrors] = useState<Record<number, string>>({});

    function load() {
        return api<{
            counts: Counts;
            users: Person[];
            clubs: Club[];
            events: EventInfo[];
        }>('/api/admin').then((data) => {
            setCounts(data.counts);
            setUsers(data.users);
            setClubs(data.clubs);
            setEvents(data.events);
        });
    }

    useEffect(() => {
        load();
    }, []);

    function replaceUser(person: Person) {
        setUsers((current) =>
            [...current.filter((user) => user.id !== person.id), person].sort(
                (a, b) => a.name.localeCompare(b.name),
            ),
        );
    }

    async function addUser(e: FormEvent) {
        e.preventDefault();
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

    async function saveRoles(user: Person, change: Partial<Roles>) {
        const roles: Roles = {
            is_admin: user.is_admin,
            is_tournament_admin: user.is_tournament_admin,
            club_ids: user.admin_clubs.map((club) => club.id),
            ...change,
        };

        setSavingRoles(user.id);
        setRoleErrors((current) => {
            const next = { ...current };
            delete next[user.id];

            return next;
        });

        try {
            await api(`/api/admin/users/${user.id}/roles`, {
                method: 'PUT',
                body: roles,
            });
            // The clubs tab lists each club's admins, so reload both lists.
            await load();
        } catch (error) {
            setRoleErrors((current) => ({
                ...current,
                [user.id]:
                    error instanceof ApiError
                        ? (Object.values(error.errors)[0] ??
                          'Could not save those roles.')
                        : 'Could not save those roles.',
            }));
        } finally {
            setSavingRoles(null);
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
                        <Stat label="Events" value={counts?.events} />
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
                                    onChange={(e) =>
                                        setName(e.target.value)
                                    }
                                    placeholder="Name"
                                    required
                                    className="h-10 rounded-xl border border-white/10 bg-[var(--tl-bg)] px-3 text-sm"
                                />
                                <input
                                    type="email"
                                    value={email}
                                    onChange={(e) =>
                                        setEmail(e.target.value)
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
                                    <li key={user.id} className="py-3">
                                        <UserRoles
                                            user={user}
                                            clubs={clubs}
                                            saving={savingRoles === user.id}
                                            error={roleErrors[user.id]}
                                            onChange={(change) =>
                                                saveRoles(user, change)
                                            }
                                        />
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
                                        {club.admin_names.length > 0
                                            ? club.admin_names.join(', ')
                                            : 'No club admin'}
                                    </p>
                                </li>
                            ))}
                        </Panel>
                    )}
                    {tab === 'Events' && (
                        <Panel title="Events">
                            {events.map((event) => (
                                <li key={event.id} className="py-3">
                                    <Link
                                        href={eventShow(event.id)}
                                        className="hover:text-[var(--tl-primary)]"
                                    >
                                        {event.name}
                                    </Link>
                                    <p className="text-sm text-[var(--tl-faded)]">
                                        {formatDate(event.date_start)}
                                        <span className="mx-2 text-[var(--tl-dark)]">
                                            –
                                        </span>
                                        {formatDate(event.date_end)}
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

function UserRoles({
    user,
    clubs,
    saving,
    error,
    onChange,
}: {
    user: Person;
    clubs: Club[];
    saving: boolean;
    error?: string;
    onChange: (change: Partial<Roles>) => void;
}) {
    const clubIds = user.admin_clubs.map((club) => club.id);
    const addable = clubs.filter((club) => !clubIds.includes(club.id));

    return (
        <div className="grid gap-3 md:grid-cols-[minmax(0,1fr)_auto] md:items-start">
            <div className="min-w-0">
                <p>{user.name}</p>
                <p className="text-sm text-[var(--tl-faded)]">
                    {user.club_name ?? 'No club'}
                </p>
            </div>
            <div className="flex flex-wrap items-center gap-2 md:justify-end">
                <RoleToggle
                    label="Site admin"
                    on={user.is_admin}
                    disabled={saving}
                    onToggle={() => onChange({ is_admin: !user.is_admin })}
                />
                <RoleToggle
                    label="Tournament admin"
                    on={user.is_tournament_admin}
                    disabled={saving}
                    onToggle={() =>
                        onChange({
                            is_tournament_admin: !user.is_tournament_admin,
                        })
                    }
                />
                {user.admin_clubs.map((club) => (
                    <span
                        key={club.id}
                        className="inline-flex h-9 items-center gap-1 rounded-full bg-[color-mix(in_srgb,var(--tl-primary)_15%,transparent)] pr-1 pl-3 text-sm text-[var(--tl-primary)]"
                    >
                        Club admin: {club.name}
                        <button
                            type="button"
                            disabled={saving}
                            onClick={() =>
                                onChange({
                                    club_ids: clubIds.filter(
                                        (id) => id !== club.id,
                                    ),
                                })
                            }
                            aria-label={`Remove ${user.name} as club admin of ${club.name}`}
                            className="grid size-7 place-items-center rounded-full hover:bg-white/10 disabled:opacity-50"
                        >
                            ×
                        </button>
                    </span>
                ))}
                {addable.length > 0 && (
                    <select
                        value=""
                        disabled={saving}
                        onChange={(e) =>
                            onChange({
                                club_ids: [...clubIds, Number(e.target.value)],
                            })
                        }
                        aria-label={`Make ${user.name} a club admin`}
                        className="h-9 rounded-full border border-white/15 bg-[var(--tl-bg)] px-3 text-sm text-[var(--tl-faded)] disabled:opacity-50"
                    >
                        <option value="">Add club admin…</option>
                        {addable.map((club) => (
                            <option key={club.id} value={club.id}>
                                {club.name}
                            </option>
                        ))}
                    </select>
                )}
            </div>
            {error && (
                <p className="text-sm text-red-200 md:col-span-2">{error}</p>
            )}
        </div>
    );
}

function RoleToggle({
    label,
    on,
    disabled,
    onToggle,
}: {
    label: string;
    on: boolean;
    disabled: boolean;
    onToggle: () => void;
}) {
    return (
        <button
            type="button"
            aria-pressed={on}
            disabled={disabled}
            onClick={onToggle}
            className={
                on
                    ? 'h-9 rounded-full bg-[var(--tl-primary)] px-4 text-sm font-semibold text-[var(--tl-text)] disabled:opacity-50'
                    : 'h-9 rounded-full border border-white/15 px-4 text-sm text-[var(--tl-faded)] hover:text-white disabled:opacity-50'
            }
        >
            {label}
        </button>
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
