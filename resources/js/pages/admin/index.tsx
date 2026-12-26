import { Link } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { api } from '@/api/client';
import { LoadError, useLoadError } from '@/components/load-error';
import { Page } from '@/components/page';
import { PillButton } from '@/components/pill-button';
import { Tabs } from '@/components/tabs';
import { formatDate } from '@/lib/dates';
import { fieldClass } from '@/lib/field-styles';
import { errorMessage } from '@/lib/save-errors';
import { teams as clubTeams } from '@/routes/clubs';
import { show as eventShow } from '@/routes/events';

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
    email: string | null;
    is_admin: boolean;
    is_event_admin: boolean;
    club_name: string | null;
};

type Roles = {
    is_admin: boolean;
    is_event_admin: boolean;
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

const tabs = ['Users', 'Clubs', 'Events'] as const;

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

    const [loadError, trackLoad] = useLoadError('The admin page');

    function load() {
        return trackLoad(
            api<{
                counts: Counts;
                users: Person[];
                clubs: Club[];
                events: EventInfo[];
            }>('/api/admin').then((data) => {
                setCounts(data.counts);
                setUsers(data.users);
                setClubs(data.clubs);
                setEvents(data.events);
            }),
        );
    }

    useEffect(() => {
        load();
        // eslint-disable-next-line react-hooks/exhaustive-deps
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
            setFormError(errorMessage(error, 'Could not add that user.'));
        } finally {
            setSaving(false);
        }
    }

    async function saveRoles(user: Person, change: Partial<Roles>) {
        const roles: Roles = {
            is_admin: user.is_admin,
            is_event_admin: user.is_event_admin,
            ...change,
        };

        setSavingRoles(user.id);
        setRoleErrors((current) => {
            const next = { ...current };
            delete next[user.id];

            return next;
        });

        try {
            const saved = await api<Person>(
                `/api/admin/users/${user.id}/roles`,
                { method: 'PUT', body: roles },
            );
            replaceUser(saved);
            await load();
        } catch (error) {
            setRoleErrors((current) => ({
                ...current,
                [user.id]: errorMessage(error, 'Could not save those roles.'),
            }));
        } finally {
            setSavingRoles(null);
        }
    }

    return (
        <Page title="Admin">
            <p className="text-sm tracking-wide text-[var(--tl-primary)] uppercase">
                Site admin
            </p>
            <h1 className="mt-2 text-4xl font-semibold tracking-tight">
                Admin
            </h1>
            <p className="mt-3 max-w-xl text-[var(--tl-faded)]">
                Users, clubs, and events across QuadTrack.
            </p>
            <LoadError message={loadError} />

            <dl className="mt-10 grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                <Stat label="Users" value={counts?.users} />
                <Stat label="Clubs" value={counts?.clubs} />
                <Stat label="Teams" value={counts?.teams} />
                <Stat label="Events" value={counts?.events} />
                <Stat label="Games" value={counts?.games} />
            </dl>

            <Tabs
                tabs={tabs.map((name) => ({ name, label: name }))}
                selected={tab}
                onSelect={setTab}
            />

            {tab === 'Users' && (
                <section className="mt-6 rounded-3xl border border-ink/10 bg-[var(--tl-secondary)] p-5">
                    <h2 className="text-sm font-medium tracking-wide text-[var(--tl-primary)] uppercase">
                        Users
                    </h2>
                    <form
                        onSubmit={addUser}
                        className="mt-4 grid gap-3 sm:grid-cols-[1fr_1fr_auto]"
                    >
                        <input
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            placeholder="Name"
                            required
                            className={fieldClass}
                        />
                        <input
                            type="email"
                            value={email}
                            onChange={(e) => setEmail(e.target.value)}
                            placeholder="Email address (optional)"
                            className={fieldClass}
                        />
                        <PillButton type="submit" disabled={saving}>
                            Add user
                        </PillButton>
                    </form>
                    {formError && (
                        <p role="alert" className="mt-3 text-sm text-red-200">
                            {formError}
                        </p>
                    )}
                    <ul className="mt-4 divide-y divide-ink/10">
                        {users.map((user) => (
                            <li key={user.id} className="py-3">
                                <UserRoles
                                    user={user}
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
        </Page>
    );
}

function UserRoles({
    user,
    saving,
    error,
    onChange,
}: {
    user: Person;
    saving: boolean;
    error?: string;
    onChange: (change: Partial<Roles>) => void;
}) {
    return (
        <div className="grid gap-3 md:grid-cols-[minmax(0,1fr)_auto] md:items-start">
            <div className="min-w-0">
                <p>{user.name}</p>
                <p className="text-sm text-[var(--tl-faded)]">
                    {user.club_name ?? 'No club'}
                </p>
                <p className="text-sm break-words text-[var(--tl-faded)]">
                    {user.email ?? 'No email'}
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
                    label="Event admin"
                    on={user.is_event_admin}
                    disabled={saving}
                    onToggle={() =>
                        onChange({
                            is_event_admin: !user.is_event_admin,
                        })
                    }
                />
            </div>
            {error && (
                <p role="alert" className="text-sm text-red-200 md:col-span-2">
                    {error}
                </p>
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
            // Only the colours change with the state, so the button never resizes.
            className={`h-9 rounded-full border px-4 text-sm font-semibold disabled:opacity-50 ${
                on
                    ? 'border-[var(--tl-primary)] bg-[var(--tl-primary)] text-[var(--tl-on-primary)]'
                    : 'border-ink/15 text-[var(--tl-faded)] hover:text-ink'
            }`}
        >
            {label}
        </button>
    );
}

function Stat({ label, value }: { label: string; value?: number }) {
    return (
        <div className="rounded-3xl border border-ink/10 bg-[var(--tl-secondary)] px-5 py-4">
            <dt className="text-sm text-[var(--tl-faded)]">{label}</dt>
            <dd className="mt-1 text-2xl font-semibold">{value ?? '–'}</dd>
        </div>
    );
}

function Panel({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="mt-6 rounded-3xl border border-ink/10 bg-[var(--tl-secondary)] p-5">
            <h2 className="text-sm font-medium tracking-wide text-[var(--tl-primary)] uppercase">
                {title}
            </h2>
            <ul className="mt-4 divide-y divide-ink/10">{children}</ul>
        </section>
    );
}
