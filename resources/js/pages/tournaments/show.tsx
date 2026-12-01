import { Head, Link, useForm } from '@inertiajs/react';
import { useEffect, useState, type CSSProperties, type FormEvent } from 'react';
import { ApiError, api } from '@/api/client';
import { AppHeader } from '@/components/app-header';
import InputError from '@/components/input-error';
import { tournamentTypeLabel } from '@/lib/tournament-types';
import { index as tournaments } from '@/routes/tournaments';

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

type SignedUpTeam = {
    id: number;
    name: string;
    club_name: string | null;
    active: boolean;
};

type AvailableTeam = {
    id: number;
    name: string;
    club_name: string | null;
};

const fieldClass =
    'h-10 rounded-xl border border-white/15 bg-[var(--tl-highlight)] px-3 text-sm text-[var(--tl-text)] outline-none focus:border-[var(--tl-primary)]';

const fileClass =
    'block w-full text-sm text-[var(--tl-faded)] file:mr-3 file:h-10 file:rounded-full file:border-0 file:bg-[var(--tl-primary)] file:px-4 file:text-sm file:font-semibold file:text-[var(--tl-text)]';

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

function formatDate(value: string): string {
    const [year, month, day] = value.split('-');

    return `${Number(day)} ${months[Number(month) - 1]} ${year}`;
}

export default function TournamentShow({
    tournamentId,
}: {
    tournamentId: number;
}) {
    const [tournament, setTournament] = useState<Tournament | null>(null);
    const [teams, setTeams] = useState<SignedUpTeam[]>([]);
    const [canEdit, setCanEdit] = useState(false);
    const [canAddTeams, setCanAddTeams] = useState(false);
    const [logo, setLogo] = useState<File | null>(null);
    const [logoKey, setLogoKey] = useState(0);
    const [savingLogo, setSavingLogo] = useState(false);
    const logoForm = useForm({ logo: '' });
    const [availableTeams, setAvailableTeams] = useState<AvailableTeam[]>([]);
    const [saving, setSaving] = useState(false);
    const add = useForm({ team_id: '' });

    function loadTournament() {
        return api<{
            tournament: Tournament;
            teams: SignedUpTeam[];
            canEdit: boolean;
            canAddTeams: boolean;
            availableTeams: AvailableTeam[];
        }>(`/api/tournaments/${tournamentId}`).then((data) => {
            setTournament(data.tournament);
            setTeams(data.teams);
            setCanEdit(data.canEdit);
            setCanAddTeams(data.canAddTeams);
            setAvailableTeams(data.availableTeams);
            add.setData('team_id', '');
        });
    }

    useEffect(() => {
        loadTournament();
        // Reload fills the team select after the tournament is fetched.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [tournamentId]);

    async function addTeam(event: FormEvent) {
        event.preventDefault();
        add.clearErrors();
        setSaving(true);

        try {
            const created = await api<SignedUpTeam>(
                `/api/tournaments/${tournamentId}/teams`,
                {
                    method: 'POST',
                    body: add.data,
                },
            );
            setTeams((current) =>
                [...current, created].sort((left, right) =>
                    left.name.localeCompare(right.name),
                ),
            );
            setAvailableTeams((current) =>
                current.filter((team) => team.id !== created.id),
            );
            add.setData('team_id', '');
            await loadTournament();
        } catch (error) {
            if (error instanceof ApiError) {
                for (const [field, message] of Object.entries(error.errors)) {
                    add.setError(field as 'team_id', message);
                }
            }
        } finally {
            setSaving(false);
        }
    }

    async function uploadLogo(event: FormEvent) {
        event.preventDefault();
        if (!logo) {
            return;
        }

        logoForm.clearErrors();
        setSavingLogo(true);

        try {
            const body = new FormData();
            body.append('logo', logo);
            const updated = await api<{ logo: string | null }>(
                `/api/tournaments/${tournamentId}/logo`,
                { method: 'POST', body },
            );
            setTournament((current) =>
                current ? { ...current, logo: updated.logo } : current,
            );
            setLogo(null);
            setLogoKey((key) => key + 1);
        } catch (error) {
            if (error instanceof ApiError) {
                logoForm.setError('logo', error.errors.logo ?? '');
            }
        } finally {
            setSavingLogo(false);
        }
    }

    return (
        <>
            <Head title={tournament?.name ?? 'Tournament'} />
            <div
                className="min-h-screen bg-[var(--tl-bg)] text-[var(--tl-text)]"
                style={themeStyle}
            >
                <AppHeader />
                <main className="mx-auto max-w-6xl px-5 py-12">
                    <Link
                        href={tournaments()}
                        className="text-sm text-[var(--tl-primary)] hover:text-white"
                    >
                        All tournaments
                    </Link>
                    {tournament && (
                        <section className="mt-6 overflow-hidden rounded-3xl border border-white/10 bg-[var(--tl-secondary)]">
                            <div className="flex items-start gap-4 px-6 pt-6">
                                {tournament.logo && (
                                    <img
                                        src={tournament.logo}
                                        alt=""
                                        className="h-16 w-16 rounded-2xl object-cover"
                                    />
                                )}
                                <div>
                                    <p className="text-sm tracking-wide text-[var(--tl-primary)] uppercase">
                                        {tournamentTypeLabel(
                                            tournament.tournament_type,
                                        )}
                                    </p>
                                    <h1 className="mt-2 text-4xl font-semibold tracking-tight">
                                        {tournament.name}
                                    </h1>
                                </div>
                            </div>
                            {canEdit && (
                                <form
                                    onSubmit={uploadLogo}
                                    className="mt-6 max-w-md px-6"
                                >
                                    <label className="text-sm text-[var(--tl-faded)]">
                                        Logo
                                    </label>
                                    <input
                                        key={logoKey}
                                        type="file"
                                        accept="image/jpeg,image/png,image/webp,image/gif"
                                        aria-label="Tournament logo"
                                        onChange={(event) =>
                                            setLogo(
                                                event.target.files?.[0] ?? null,
                                            )
                                        }
                                        className={`${fileClass} mt-1`}
                                    />
                                    <InputError
                                        message={logoForm.errors.logo}
                                        className="mt-2"
                                    />
                                    <button
                                        type="submit"
                                        disabled={savingLogo || logo === null}
                                        className="mt-3 h-10 rounded-full bg-[var(--tl-primary)] px-5 text-sm font-semibold text-[var(--tl-text)] hover:bg-[#d4b4d4] disabled:opacity-50"
                                    >
                                        Upload logo
                                    </button>
                                </form>
                            )}
                            <dl className="mt-6 grid gap-6 px-6">
                                <div>
                                    <dt className="text-sm text-[var(--tl-faded)]">
                                        Starts
                                    </dt>
                                    <dd className="mt-1 text-lg">
                                        {formatDate(tournament.date_start)}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-sm text-[var(--tl-faded)]">
                                        Ends
                                    </dt>
                                    <dd className="mt-1 text-lg">
                                        {formatDate(tournament.date_end)}
                                    </dd>
                                </div>
                            </dl>
                            <div className="mt-8 px-6 pb-6">
                                <section className="rounded-2xl border border-white/10 bg-[var(--tl-bg)] p-5">
                                    <h2 className="text-sm font-medium tracking-wide text-[var(--tl-primary)] uppercase">
                                        Signed up teams
                                    </h2>
                                    {canAddTeams && (
                                        <form
                                            onSubmit={addTeam}
                                            className="mt-4 flex flex-col gap-3 sm:flex-row sm:items-start"
                                        >
                                            <div className="min-w-0 flex-1">
                                                <select
                                                    value={add.data.team_id}
                                                    onChange={(event) =>
                                                        add.setData(
                                                            'team_id',
                                                            event.target.value,
                                                        )
                                                    }
                                                    aria-label="Team"
                                                    className={`${fieldClass} w-full`}
                                                    disabled={
                                                        availableTeams.length === 0
                                                    }
                                                    required
                                                >
                                                    <option value="">
                                                        {availableTeams.length === 0
                                                            ? 'No teams left to add'
                                                            : 'Please select'}
                                                    </option>
                                                    {availableTeams.map((team) => (
                                                        <option
                                                            key={team.id}
                                                            value={team.id}
                                                        >
                                                            {team.name}
                                                            {team.club_name
                                                                ? ` (${team.club_name})`
                                                                : ''}
                                                        </option>
                                                    ))}
                                                </select>
                                                <InputError
                                                    message={add.errors.team_id}
                                                    className="mt-2"
                                                />
                                            </div>
                                            <button
                                                type="submit"
                                                disabled={
                                                    saving ||
                                                    add.data.team_id === '' ||
                                                    availableTeams.length === 0
                                                }
                                                className="h-10 rounded-full bg-[var(--tl-primary)] px-5 text-sm font-semibold text-[var(--tl-text)] hover:bg-[#d4b4d4] disabled:opacity-50"
                                            >
                                                Add team
                                            </button>
                                        </form>
                                    )}
                                    {teams.length === 0 ? (
                                        <p className="mt-4 text-sm text-[var(--tl-faded)]">
                                            No teams have signed up yet.
                                        </p>
                                    ) : (
                                        <ul className="mt-4 divide-y divide-white/10">
                                            {teams.map((team) => (
                                                <li
                                                    key={team.id}
                                                    className="flex items-center justify-between gap-3 py-3"
                                                >
                                                    <span>
                                                        {team.name}
                                                        {team.club_name && (
                                                            <span className="ml-2 text-sm text-[var(--tl-faded)]">
                                                                {team.club_name}
                                                            </span>
                                                        )}
                                                    </span>
                                                    <span
                                                        className={
                                                            team.active
                                                                ? 'rounded-full bg-[color-mix(in_srgb,var(--tl-primary)_15%,transparent)] px-3 py-1 text-xs font-medium text-[var(--tl-primary)]'
                                                                : 'rounded-full bg-white/10 px-3 py-1 text-xs font-medium text-[var(--tl-dark)]'
                                                        }
                                                    >
                                                        {team.active
                                                            ? 'Active'
                                                            : 'Inactive'}
                                                    </span>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </section>
                            </div>
                        </section>
                    )}
                </main>
            </div>
        </>
    );
}
