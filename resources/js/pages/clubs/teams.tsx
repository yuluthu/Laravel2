import { Head, Link, useForm } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useEffect, useState, type CSSProperties, type FormEvent } from 'react';
import { ApiError, api } from '@/api/client';
import { AppHeader } from '@/components/app-header';
import InputError from '@/components/input-error';
import { Spinner } from '@/components/ui/spinner';
import { clubTypeLabel, clubTypeOptions } from '@/lib/club-types';
import { index as clubs } from '@/routes/clubs';

const themeStyle = {
    '--tl-bg': '#120b12',
    '--tl-dark': '#8f988c',
    '--tl-primary': '#c8a2c8',
    '--tl-secondary': '#372137',
    '--tl-text': '#f4f1ea',
    '--tl-faded': '#c5ccc0',
    '--tl-highlight': '#5c375c',
} as CSSProperties;

type Club = {
    id: number;
    name: string;
    logo: string | null;
    club_type: number;
    location: string | null;
    active: boolean;
};

type Team = {
    id: number;
    name: string;
    club_id: number;
};

type Person = {
    id: number;
    name: string;
    email: string | null;
};

const fieldClass =
    'h-10 rounded-xl border border-white/15 bg-[var(--tl-bg)] px-3 text-sm text-[var(--tl-text)] outline-none focus:border-[var(--tl-primary)]';

const fileClass =
    'block w-full text-sm text-[var(--tl-faded)] file:mr-3 file:h-10 file:rounded-full file:border-0 file:bg-[var(--tl-primary)] file:px-4 file:text-sm file:font-semibold file:text-[var(--tl-text)]';

type ClubPayload = {
    club: Club;
    teams: Team[];
    canEdit: boolean;
    members: Person[];
    users: Person[];
    locations: string[];
};

export default function ClubTeams({ clubId }: { clubId: number }) {
    const [payload, setPayload] = useState<ClubPayload | null>(null);

    function loadClub() {
        return api<ClubPayload>(`/api/clubs/${clubId}`).then(setPayload);
    }

    useEffect(() => {
        loadClub();
    }, [clubId]);

    if (payload === null) {
        return (
            <>
                <Head title="Club" />
                <div
                    className="min-h-screen bg-[var(--tl-bg)] text-[var(--tl-text)]"
                    style={themeStyle}
                >
                    <AppHeader />
                </div>
            </>
        );
    }

    return (
        <ClubTeamsEditor
            key={`${payload.club.id}-${payload.club.name}-${payload.club.logo}-${payload.club.club_type}-${payload.club.location}-${payload.club.active}-${payload.teams.map((team) => team.id).join('.')}-${payload.members.map((member) => member.id).join('.')}`}
            club={payload.club}
            teams={payload.teams}
            canEdit={payload.canEdit}
            members={payload.members}
            users={payload.users}
            locations={payload.locations}
            onChanged={loadClub}
        />
    );
}

function ClubTeamsEditor({
    club,
    teams,
    canEdit,
    members,
    users,
    locations,
    onChanged,
}: {
    club: Club;
    teams: Team[];
    canEdit: boolean;
    members: Person[];
    users: Person[];
    locations: string[];
    onChanged: () => void;
}) {
    const [deleteError, setDeleteError] = useState<string>();
    const [draftOpen, setDraftOpen] = useState(false);
    const [editing, setEditing] = useState(false);
    const [saving, setSaving] = useState(false);
    const [logo, setLogo] = useState<File | null>(null);
    const details = useForm({
        name: club.name,
        club_type: String(club.club_type),
        location: club.location ?? '',
        active: club.active ? '1' : '0',
        logo: '',
    });

    function startEdit() {
        details.setData({
            name: club.name,
            club_type: String(club.club_type),
            location: club.location ?? '',
            active: club.active ? '1' : '0',
            logo: '',
        });
        setLogo(null);
        details.clearErrors();
        setEditing(true);
    }

    function cancelEdit() {
        details.clearErrors();
        setLogo(null);
        setDraftOpen(false);
        setEditing(false);
    }

    async function saveClub(event: FormEvent) {
        event.preventDefault();
        details.clearErrors();
        setSaving(true);

        try {
            const body = new FormData();
            body.append('name', details.data.name);
            body.append('club_type', details.data.club_type);
            body.append('location', details.data.location);
            body.append('active', details.data.active);
            if (logo) {
                body.append('logo', logo);
            }

            await api(`/api/clubs/${club.id}`, {
                method: 'PATCH',
                body,
            });
            setLogo(null);
            setDraftOpen(false);
            await onChanged();
            setEditing(false);
        } catch (error) {
            if (error instanceof ApiError) {
                for (const [field, message] of Object.entries(error.errors)) {
                    details.setError(field as 'name', message);
                }
            }
        } finally {
            setSaving(false);
        }
    }

    return (
        <>
            <Head title={`${club.name} teams`} />
            <div
                className="min-h-screen bg-[var(--tl-bg)] text-[var(--tl-text)]"
                style={themeStyle}
            >
                <AppHeader />
                <main className="mx-auto max-w-6xl px-5 py-12">
                    <Link
                        href={clubs()}
                        className="text-sm text-[var(--tl-primary)] hover:text-white"
                    >
                        ← All clubs
                    </Link>
                    <h1 className="mt-2 text-4xl font-semibold tracking-tight">
                        {club.name}
                    </h1>
                    {deleteError && (
                        <p className="mt-4 text-sm text-red-300">
                            {deleteError}
                        </p>
                    )}

                    <section className="mt-10 overflow-hidden rounded-3xl border border-white/10 bg-[var(--tl-secondary)]">
                        <div className="flex items-center justify-between gap-3 px-6 pt-6">
                            <h2 className="text-lg font-semibold">
                                Club details
                            </h2>
                            {canEdit && !editing && (
                                <button
                                    type="button"
                                    onClick={startEdit}
                                    className="h-10 rounded-full border border-white/15 px-4 text-sm text-[var(--tl-faded)] hover:text-white"
                                >
                                    Edit
                                </button>
                            )}
                        </div>
                        {editing ? (
                            <form id="club-details" onSubmit={saveClub}>
                                <div className="mt-4 grid gap-4 px-6">
                                    <div>
                                        <label className="text-sm text-[var(--tl-faded)]">
                                            Name
                                        </label>
                                        <input
                                            value={details.data.name}
                                            onChange={(event) =>
                                                details.setData(
                                                    'name',
                                                    event.target.value,
                                                )
                                            }
                                            aria-label="Club name"
                                            className={`${fieldClass} mt-1 w-full`}
                                            required
                                            minLength={5}
                                            maxLength={255}
                                        />
                                        <InputError
                                            message={details.errors.name}
                                            className="mt-2"
                                        />
                                    </div>
                                    <div>
                                        <label className="text-sm text-[var(--tl-faded)]">
                                            Type
                                        </label>
                                        <select
                                            value={details.data.club_type}
                                            onChange={(event) =>
                                                details.setData(
                                                    'club_type',
                                                    event.target.value,
                                                )
                                            }
                                            aria-label="Club type"
                                            className={`${fieldClass} mt-1 w-full`}
                                        >
                                            {clubTypeOptions.map((option) => (
                                                <option
                                                    key={option.value}
                                                    value={option.value}
                                                >
                                                    {option.label}
                                                </option>
                                            ))}
                                        </select>
                                        <InputError
                                            message={details.errors.club_type}
                                            className="mt-2"
                                        />
                                    </div>
                                    <div>
                                        <label className="text-sm text-[var(--tl-faded)]">
                                            Location
                                        </label>
                                        <select
                                            value={details.data.location}
                                            onChange={(event) =>
                                                details.setData(
                                                    'location',
                                                    event.target.value,
                                                )
                                            }
                                            aria-label="Location"
                                            className={`${fieldClass} mt-1 w-full`}
                                            required
                                        >
                                            <option value="">
                                                Select a town or city
                                            </option>
                                            {locations.map((place) => (
                                                <option key={place} value={place}>
                                                    {place}
                                                </option>
                                            ))}
                                        </select>
                                        <InputError
                                            message={details.errors.location}
                                            className="mt-2"
                                        />
                                    </div>
                                    <div>
                                        <label className="text-sm text-[var(--tl-faded)]">
                                            Status
                                        </label>
                                        <select
                                            value={details.data.active}
                                            onChange={(event) =>
                                                details.setData(
                                                    'active',
                                                    event.target.value,
                                                )
                                            }
                                            aria-label="Club status"
                                            className={`${fieldClass} mt-1 w-full`}
                                        >
                                            <option value="1">Active</option>
                                            <option value="0">Inactive</option>
                                        </select>
                                        <InputError
                                            message={details.errors.active}
                                            className="mt-2"
                                        />
                                    </div>
                                    <div>
                                        <label className="text-sm text-[var(--tl-faded)]">
                                            Logo
                                        </label>
                                        {club.logo && (
                                            <img
                                                src={club.logo}
                                                alt=""
                                                className="mt-2 h-16 w-16 rounded-2xl object-cover"
                                            />
                                        )}
                                        <input
                                            type="file"
                                            accept="image/jpeg,image/png,image/webp,image/gif"
                                            aria-label="Club logo"
                                            onChange={(event) =>
                                                setLogo(
                                                    event.target.files?.[0] ??
                                                        null,
                                                )
                                            }
                                            className={`${fileClass} mt-2`}
                                        />
                                        <InputError
                                            message={details.errors.logo}
                                            className="mt-2"
                                        />
                                    </div>
                                </div>
                            </form>
                        ) : (
                            <dl className="mt-6 grid gap-6 px-6">
                                {club.logo && (
                                    <div>
                                        <dt className="text-sm text-[var(--tl-faded)]">
                                            Logo
                                        </dt>
                                        <dd className="mt-2">
                                            <img
                                                src={club.logo}
                                                alt=""
                                                className="h-16 w-16 rounded-2xl object-cover"
                                            />
                                        </dd>
                                    </div>
                                )}
                                <div>
                                    <dt className="text-sm text-[var(--tl-faded)]">
                                        Name
                                    </dt>
                                    <dd className="mt-1 text-lg">{club.name}</dd>
                                </div>
                                <div>
                                    <dt className="text-sm text-[var(--tl-faded)]">
                                        Type
                                    </dt>
                                    <dd className="mt-1 text-lg">
                                        {clubTypeLabel(club.club_type)}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-sm text-[var(--tl-faded)]">
                                        Location
                                    </dt>
                                    <dd className="mt-1 text-lg">
                                        {club.location ?? 'Not set'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-sm text-[var(--tl-faded)]">
                                        Status
                                    </dt>
                                    <dd className="mt-1 text-lg">
                                        {club.active ? 'Active' : 'Inactive'}
                                    </dd>
                                </div>
                            </dl>
                        )}

                        <div className="mt-8 grid gap-4 px-6 pb-6">
                            <section className="rounded-2xl border border-white/10 bg-[var(--tl-bg)] p-5">
                                <div className="flex items-center justify-between gap-3">
                                    <h3 className="text-sm font-medium tracking-wide text-[var(--tl-primary)] uppercase">
                                        Teams
                                    </h3>
                                    {editing && (
                                        <button
                                            type="button"
                                            onClick={() => setDraftOpen(true)}
                                            disabled={draftOpen}
                                            className="h-10 rounded-full bg-[var(--tl-primary)] px-5 text-sm font-semibold text-[var(--tl-text)] hover:bg-[#d4b4d4] disabled:opacity-50"
                                        >
                                            Add a team
                                        </button>
                                    )}
                                </div>
                                {teams.length === 0 && !draftOpen ? (
                                    <p className="mt-4 text-sm text-[var(--tl-faded)]">
                                        No teams attached yet.
                                    </p>
                                ) : editing ? (
                                    <ul className="mt-4 divide-y divide-white/10">
                                        {teams.map((team) => (
                                            <TeamRow
                                            key={team.id}
                                            team={team}
                                            onChanged={onChanged}
                                            onDeleteError={setDeleteError}
                                        />
                                        ))}
                                        {draftOpen && (
                                            <NewTeamRow
                                                clubId={club.id}
                                                onDone={() => {
                                                    setDraftOpen(false);
                                                    onChanged();
                                                }}
                                            />
                                        )}
                                    </ul>
                                ) : (
                                    <ul className="mt-4 divide-y divide-white/10">
                                        {teams.map((team) => (
                                            <li key={team.id} className="py-3">
                                                {team.name}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </section>

                            <section className="rounded-2xl border border-white/10 bg-[var(--tl-highlight)] p-5">
                                <h3 className="text-sm font-medium tracking-wide text-[var(--tl-primary)] uppercase">
                                    Associated users
                                </h3>
                                {canEdit && editing ? (
                                    <ClubMembers
                                        key={users
                                            .map((person) => person.id)
                                            .join('-')}
                                        clubId={club.id}
                                        members={members}
                                        users={users}
                                        onChanged={onChanged}
                                    />
                                ) : members.length === 0 ? (
                                    <p className="mt-4 text-sm text-[var(--tl-faded)]">
                                        No one is associated with this club yet.
                                    </p>
                                ) : (
                                    <ul className="mt-4 divide-y divide-white/10">
                                        {members.map((member) => (
                                            <li key={member.id} className="py-3">
                                                {member.name}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </section>
                        </div>

                        {editing && (
                            <div className="flex gap-2 border-t border-white/10 px-6 py-4">
                                <button
                                    type="submit"
                                    form="club-details"
                                    disabled={saving}
                                    className="inline-flex h-10 items-center gap-2 rounded-full bg-[var(--tl-primary)] px-5 text-sm font-semibold text-[var(--tl-text)] hover:bg-[#d4b4d4] disabled:opacity-50"
                                >
                                    {saving && <Spinner />}
                                    Save
                                </button>
                                <button
                                    type="button"
                                    onClick={cancelEdit}
                                    disabled={saving}
                                    className="h-10 rounded-full border border-white/15 px-4 text-sm text-[var(--tl-faded)] disabled:opacity-50"
                                >
                                    Cancel
                                </button>
                            </div>
                        )}
                    </section>
                </main>
            </div>
        </>
    );
}

function ClubMembers({
    clubId,
    members,
    users,
    onChanged,
}: {
    clubId: number;
    members: Person[];
    users: Person[];
    onChanged: () => void;
}) {
    const add = useForm({
        user_id: users[0] ? String(users[0].id) : '',
    });

    async function attach(event: FormEvent) {
        event.preventDefault();
        add.clearErrors();

        try {
            await api(`/api/clubs/${clubId}/users`, {
                method: 'POST',
                body: add.data,
            });
            onChanged();
        } catch (error) {
            if (error instanceof ApiError) {
                for (const [field, message] of Object.entries(error.errors)) {
                    add.setError(field as 'user_id', message);
                }
            }
        }
    }

    return (
        <div>
            {members.length === 0 ? (
                <p className="mt-4 text-sm text-[var(--tl-faded)]">
                    No one is associated with this club yet.
                </p>
            ) : (
                <ul className="mt-4 divide-y divide-white/10">
                    {members.map((member) => (
                        <li
                            key={member.id}
                            className="flex items-center justify-between gap-3 py-3"
                        >
                            <span>
                                {member.name}
                                {member.email && (
                                    <span className="ml-2 text-sm text-[var(--tl-faded)]">
                                        {member.email}
                                    </span>
                                )}
                            </span>
                            <button
                                type="button"
                                onClick={() =>
                                    api(
                                        `/api/clubs/${clubId}/users/${member.id}`,
                                        { method: 'DELETE' },
                                    ).then(onChanged)
                                }
                                aria-label={`Remove ${member.name}`}
                                className="grid size-10 place-items-center rounded-full border border-white/15 text-[var(--tl-faded)] hover:text-white"
                            >
                                <Trash2 className="size-4" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            <form
                onSubmit={attach}
                className="mt-4 flex flex-col gap-3 border-t border-white/10 pt-4 sm:flex-row sm:items-start"
            >
                <div className="min-w-0 flex-1">
                    <select
                        value={add.data.user_id}
                        onChange={(event) =>
                            add.setData('user_id', event.target.value)
                        }
                        aria-label="Person"
                        className={`${fieldClass} w-full`}
                        disabled={users.length === 0}
                    >
                        {users.length === 0 && (
                            <option value="">No other users</option>
                        )}
                        {users.map((person) => (
                            <option key={person.id} value={person.id}>
                                {person.name}
                            </option>
                        ))}
                    </select>
                    <InputError message={add.errors.user_id} className="mt-2" />
                </div>
                <button
                    type="submit"
                    disabled={add.processing || users.length === 0}
                    className="h-10 rounded-full bg-[var(--tl-primary)] px-5 text-sm font-semibold text-[var(--tl-text)] hover:bg-[#d4b4d4] disabled:opacity-50"
                >
                    Add person
                </button>
            </form>
        </div>
    );
}

function TeamRow({
    team,
    onChanged,
    onDeleteError,
}: {
    team: Team;
    onChanged: () => void;
    onDeleteError: (message: string) => void;
}) {
    const form = useForm({
        name: team.name,
        club_id: String(team.club_id),
    });
    const [confirming, setConfirming] = useState(false);

    async function save(event: FormEvent) {
        event.preventDefault();
        form.clearErrors();

        try {
            await api(`/api/teams/${team.id}`, {
                method: 'PATCH',
                body: form.data,
            });
            onChanged();
        } catch (error) {
            if (error instanceof ApiError) {
                for (const [field, message] of Object.entries(error.errors)) {
                    form.setError(field as 'name', message);
                }
            }
        }
    }

    async function remove() {
        try {
            await api(`/api/teams/${team.id}`, { method: 'DELETE' });
            onChanged();
        } catch (error) {
            if (error instanceof ApiError) {
                onDeleteError(
                    error.errors.delete ?? 'That team could not be removed.',
                );
            }
        }
    }

    return (
        <li>
            <form
                onSubmit={save}
                className="grid gap-3 py-3 md:grid-cols-[1fr_auto]"
            >
                <div>
                    <input
                        value={form.data.name}
                        onChange={(event) =>
                            form.setData('name', event.target.value)
                        }
                        className={`${fieldClass} w-full`}
                        required
                        minLength={5}
                        maxLength={255}
                    />
                    <InputError message={form.errors.name} className="mt-2" />
                </div>
                <div className="flex gap-2">
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="h-10 rounded-full bg-[var(--tl-primary)] px-4 text-sm font-semibold text-[var(--tl-text)] hover:bg-[#d4b4d4] disabled:opacity-50"
                    >
                        Save
                    </button>
                    {confirming ? (
                        <button
                            type="button"
                            onClick={remove}
                            className="h-10 rounded-full border border-red-300/40 px-4 text-sm text-red-200"
                        >
                            Confirm
                        </button>
                    ) : (
                        <button
                            type="button"
                            onClick={() => setConfirming(true)}
                            className="h-10 rounded-full border border-white/15 px-4 text-sm text-[var(--tl-faded)]"
                        >
                            Remove
                        </button>
                    )}
                </div>
            </form>
        </li>
    );
}

function NewTeamRow({
    clubId,
    onDone,
}: {
    clubId: number;
    onDone: () => void;
}) {
    const form = useForm({
        name: '',
        club_id: String(clubId),
    });

    async function save(event: FormEvent) {
        event.preventDefault();
        form.clearErrors();

        try {
            await api('/api/teams', { method: 'POST', body: form.data });
            onDone();
        } catch (error) {
            if (error instanceof ApiError) {
                for (const [field, message] of Object.entries(error.errors)) {
                    form.setError(field as 'name', message);
                }
            }
        }
    }

    return (
        <li>
            <form
                onSubmit={save}
                className="grid gap-3 py-3 md:grid-cols-[1fr_auto]"
            >
                <div>
                    <input
                        value={form.data.name}
                        onChange={(event) =>
                            form.setData('name', event.target.value)
                        }
                        placeholder="Team name"
                        aria-label="Team name"
                        className={`${fieldClass} w-full`}
                        required
                        minLength={5}
                        maxLength={255}
                        autoFocus
                    />
                    <InputError message={form.errors.name} className="mt-2" />
                    <InputError
                        message={form.errors.club_id}
                        className="mt-2"
                    />
                </div>
                <div className="flex gap-2">
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="h-10 rounded-full bg-[var(--tl-primary)] px-4 text-sm font-semibold text-[var(--tl-text)] hover:bg-[#d4b4d4] disabled:opacity-50"
                    >
                        Save
                    </button>
                    <button
                        type="button"
                        onClick={onDone}
                        className="h-10 rounded-full border border-white/15 px-4 text-sm text-[var(--tl-faded)]"
                    >
                        Cancel
                    </button>
                </div>
            </form>
        </li>
    );
}
