import { Link, useForm } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { api } from '@/api/client';
import { ClubMark } from '@/components/club-mark';
import { EventOfficials } from '@/components/event-officials';
import { FormError } from '@/components/form-error';
import {
    GameClock,
    newestClock,
    useLiveGames,
    useReloadOnConnect,
} from '@/components/game-clock';
import type { GameClockState, LiveGame } from '@/components/game-clock';
import InputError from '@/components/input-error';
import { LoadError, useLoadError } from '@/components/load-error';
import { Page } from '@/components/page';
import { PillButton } from '@/components/pill-button';
import { Tabs } from '@/components/tabs';
import { Spinner } from '@/components/ui/spinner';
import { UserSearch } from '@/components/user-search';
import { useFilePreview } from '@/hooks/use-file-preview';
import { formatDate } from '@/lib/dates';
import { eventTypeLabel, eventTypeOptions } from '@/lib/event-types';
import { fieldClass, fileClass, raisedFieldClass } from '@/lib/field-styles';
import { flagMark } from '@/lib/flag-catch';
import { errorMessage, showSaveErrors } from '@/lib/save-errors';
import { index as events } from '@/routes/events';

type EventInfo = {
    id: number;
    name: string;
    logo: string | null;
    event_type: number;
    date_start: string;
    date_end: string;
    pitches: number;
    timeouts: number;
    // Stream links by pitch number; only sent to admins.
    streams: Record<string, string> | null;
};

type Person = { id: number; name: string };

/** An admin of this event, with their team here if they're on a roster. */
type EventAdmin = Person & { team: string | null; global_role: string | null };

/** Someone who could be made an event admin; team is their team at this event. */
type AdminChoice = Person & {
    // Only sent to site admins.
    email: string | null;
    team: string | null;
    club: string | null;
    past_admin: boolean;
    global_role: string | null;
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

type GameSide = {
    id: number;
    name: string;
    club_name: string | null;
    club_logo: string | null;
};

type Game = {
    id: number;
    start_time: string;
    pitch: number;
    started: boolean;
    clock: GameClockState;
    finished: boolean;
    team_a_score: number | null;
    team_b_score: number | null;
    flag_catch_team_id: number | null;
    // Only sent to admins, so they can write the day's codes down.
    timekeeper_code?: string;
    // Only sent to admins: changes made offline were flagged and nobody has checked them yet.
    needs_attention?: boolean;
    team_a: GameSide;
    team_b: GameSide;
};

type StatPlayer = {
    id: number;
    name: string;
    team_name: string | null;
    club_logo: string | null;
    goals: number;
    yellow_cards: number;
    red_cards: number;
    blue_cards: number;
};

type StatTeam = {
    id: number;
    name: string;
    club_logo: string | null;
    scored: number;
    conceded: number;
};

type EventStats = {
    players: StatPlayer[];
    teams: StatTeam[];
};

type RosterPlayer = {
    id: number;
    name: string;
    // Only on roster players, not on club members still available to add.
    shirt_number?: number | null;
};

type Roster = {
    team_id: number;
    team_name: string;
    club_name: string | null;
    club_logo: string | null;
    canManage: boolean;
    players: RosterPlayer[];
    available: RosterPlayer[];
};

function todayDate(): string {
    const now = new Date();
    const month = String(now.getMonth() + 1).padStart(2, '0');
    const day = String(now.getDate()).padStart(2, '0');

    return `${now.getFullYear()}-${month}-${day}`;
}

function dateNumber(value: string): number {
    const [year, month, day] = value.slice(0, 10).split('-').map(Number);

    return year * 10000 + month * 100 + day;
}

function defaultGameStart(dateStart: string): string {
    const start = dateStart.slice(0, 10);
    const today = todayDate();
    const date = dateNumber(start) < dateNumber(today) ? today : start;

    return `${date}T09:00`;
}

type Tab = 'event' | 'rosters' | 'stats' | 'staff' | 'officials';

const publicTabs: { name: Tab; label: string }[] = [
    { name: 'event', label: 'Event' },
    { name: 'rosters', label: 'Rosters' },
    { name: 'stats', label: 'Stats' },
];

const adminTabs: { name: Tab; label: string }[] = [
    { name: 'staff', label: 'Staff' },
    { name: 'officials', label: 'Officials' },
];

export default function EventShow({ eventId }: { eventId: number }) {
    const [event, setEvent] = useState<EventInfo | null>(null);
    const [teams, setTeams] = useState<SignedUpTeam[]>([]);
    const [canEdit, setCanEdit] = useState(false);
    const [canAddTeams, setCanAddTeams] = useState(false);
    const [canAddGames, setCanAddGames] = useState(false);
    const [canAssignAdmins, setCanAssignAdmins] = useState(false);
    const [admins, setAdmins] = useState<EventAdmin[]>([]);
    const [adminChoices, setAdminChoices] = useState<AdminChoice[]>([]);
    const [editing, setEditing] = useState(false);
    const [savingDetails, setSavingDetails] = useState(false);
    const [logo, setLogo] = useState<File | null>(null);
    const logoPreview = useFilePreview(logo);
    const [logoKey, setLogoKey] = useState(0);
    const details = useForm({
        name: '',
        event_type: '1',
        date_start: '',
        date_end: '',
        pitches: '1',
        timeouts: '1',
        logo: '',
        streams: {} as Record<string, string>,
    });
    const [availableTeams, setAvailableTeams] = useState<AvailableTeam[]>([]);
    const [games, setGames] = useState<Game[]>([]);
    const [gamesLoadedAt, setGamesLoadedAt] = useState(0);
    const liveGames = useLiveGames(`events.${eventId}`);
    const [rosters, setRosters] = useState<Roster[]>([]);
    const [stats, setStats] = useState<EventStats | null>(null);
    const [tab, setTab] = useState<Tab>('event');
    const [saving, setSaving] = useState(false);
    const [savingGame, setSavingGame] = useState(false);
    const [gameStartOverride, setGameStartOverride] = useState<string | null>(
        null,
    );
    const add = useForm({ team_id: '' });
    const gameForm = useForm({
        team_a_id: '',
        team_b_id: '',
        start_time: '',
        pitch: '1',
    });

    const [loadError, trackLoad] = useLoadError('This event');
    const [statsError, trackStats] = useLoadError('The stats');

    function loadEvent() {
        return trackLoad(
            api<{
                event: EventInfo;
                teams: SignedUpTeam[];
                canEdit: boolean;
                canAddTeams: boolean;
                canAddGames: boolean;
                availableTeams: AvailableTeam[];
                games: Game[];
                rosters: Roster[];
                canAssignAdmins: boolean;
                admins: EventAdmin[];
                adminChoices: AdminChoice[];
            }>(`/api/events/${eventId}`).then((data) => {
                setEvent(data.event);
                setTeams(data.teams);
                setCanEdit(data.canEdit);
                setCanAddTeams(data.canAddTeams);
                setCanAddGames(data.canAddGames);
                setAvailableTeams(data.availableTeams);
                setGames(data.games);
                setGamesLoadedAt(Date.now());
                setRosters(data.rosters);
                setCanAssignAdmins(data.canAssignAdmins);
                setAdmins(data.admins);
                setAdminChoices(data.adminChoices);
                add.setData('team_id', '');
            }),
        );
    }

    // The form's own number, so a pitch being added can have its stream set in the same save.
    const streamPitches = Array.from(
        { length: Math.min(Number(details.data.pitches) || 0, 50) },
        (_, i) => i + 1,
    );

    const gameStartValue =
        gameStartOverride ?? (event ? defaultGameStart(event.date_start) : '');

    useEffect(() => {
        if (tab !== 'stats') {
            return;
        }

        trackStats(
            api<EventStats>(`/api/events/${eventId}/stats`).then(setStats),
        );
    }, [tab, eventId, trackStats]);

    useReloadOnConnect(loadEvent);

    useEffect(() => {
        loadEvent();
        // Reload fills the team select after the event is fetched.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [eventId]);

    async function addTeam(e: FormEvent) {
        e.preventDefault();
        add.clearErrors();
        setSaving(true);

        try {
            const created = await api<SignedUpTeam>(
                `/api/events/${eventId}/teams`,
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
            await loadEvent();
        } catch (error) {
            showSaveErrors(add, error);
        } finally {
            setSaving(false);
        }
    }

    function sortGames(list: Game[]): Game[] {
        return [...list].sort((left, right) =>
            left.start_time.localeCompare(right.start_time),
        );
    }

    async function createGame(e: FormEvent) {
        e.preventDefault();
        gameForm.clearErrors();
        setSavingGame(true);

        try {
            const created = await api<Game>(`/api/events/${eventId}/games`, {
                method: 'POST',
                body: {
                    ...gameForm.data,
                    start_time: gameStartValue,
                },
            });
            setGames((current) => sortGames([...current, created]));
            // The pitch stays, as admins often fill one pitch's day in order.
            gameForm.setData({
                ...gameForm.data,
                team_a_id: '',
                team_b_id: '',
                start_time: '',
            });
            setGameStartOverride(null);
        } catch (error) {
            showSaveErrors(gameForm, error);
        } finally {
            setSavingGame(false);
        }
    }

    function startEdit() {
        if (!event) {
            return;
        }

        details.setData({
            name: event.name,
            event_type: String(event.event_type),
            date_start: event.date_start,
            date_end: event.date_end,
            pitches: String(event.pitches),
            timeouts: String(event.timeouts),
            logo: '',
            streams: event.streams ?? {},
        });
        details.clearErrors();
        setLogo(null);
        setLogoKey((key) => key + 1);
        setEditing(true);
    }

    function cancelEdit() {
        details.clearErrors();
        setLogo(null);
        setLogoKey((key) => key + 1);
        setEditing(false);
    }

    async function saveEvent(e: FormEvent) {
        e.preventDefault();
        details.clearErrors();
        setSavingDetails(true);

        try {
            const body = new FormData();
            body.append('name', details.data.name);
            body.append('event_type', details.data.event_type);
            body.append('date_start', details.data.date_start);
            body.append('date_end', details.data.date_end);
            body.append('pitches', details.data.pitches);
            body.append('timeouts', details.data.timeouts);

            for (const pitch of streamPitches) {
                body.append(
                    `streams[${pitch}]`,
                    details.data.streams[pitch] ?? '',
                );
            }

            if (logo) {
                body.append('logo', logo);
            }

            await api(`/api/events/${eventId}`, {
                method: 'PATCH',
                body,
            });
            setLogo(null);
            setLogoKey((key) => key + 1);
            await loadEvent();
            setEditing(false);
        } catch (error) {
            showSaveErrors(details, error);
        } finally {
            setSavingDetails(false);
        }
    }

    return (
        <Page title={event?.name ?? 'Event'}>
            <Link
                href={events()}
                className="text-sm text-[var(--tl-primary)] hover:text-ink"
            >
                All events
            </Link>
            <LoadError message={loadError} />
            {event && (
                <>
                    <h1 className="mt-2 text-4xl font-semibold tracking-tight">
                        {event.name}
                    </h1>
                    <Tabs
                        tabs={[...publicTabs, ...(canEdit ? adminTabs : [])]}
                        selected={tab}
                        onSelect={setTab}
                    />
                    {tab === 'rosters' ? (
                        <Rosters
                            eventId={eventId}
                            rosters={rosters}
                            onChanged={setRosters}
                        />
                    ) : tab === 'stats' ? (
                        <>
                            <LoadError message={statsError} />
                            {(stats !== null || statsError === null) && (
                                <Stats stats={stats} />
                            )}
                        </>
                    ) : tab === 'officials' ? (
                        <EventOfficials eventId={eventId} />
                    ) : tab === 'staff' ? (
                        <EventAdmins
                            eventId={eventId}
                            admins={admins}
                            choices={adminChoices}
                            canAssign={canAssignAdmins}
                            onChanged={loadEvent}
                        />
                    ) : (
                        <section className="mt-6 overflow-hidden rounded-3xl border border-ink/10 bg-[var(--tl-secondary)]">
                            <div className="flex items-center justify-between gap-3 px-6 pt-6">
                                <h2 className="text-lg font-semibold">
                                    Event details
                                </h2>
                                {canEdit && !editing && (
                                    <PillButton
                                        onClick={startEdit}
                                        variant="outline"
                                    >
                                        Edit
                                    </PillButton>
                                )}
                            </div>
                            {editing ? (
                                <form id="event-details" onSubmit={saveEvent}>
                                    <div className="mt-4 grid gap-4 px-6">
                                        <div>
                                            <label className="text-sm text-[var(--tl-faded)]">
                                                Logo
                                            </label>
                                            {(logoPreview || event.logo) && (
                                                <img
                                                    src={
                                                        logoPreview ??
                                                        event.logo ??
                                                        ''
                                                    }
                                                    alt=""
                                                    className="mt-2 size-40 rounded-2xl object-contain"
                                                />
                                            )}
                                            <input
                                                key={logoKey}
                                                type="file"
                                                accept="image/jpeg,image/png,image/webp,image/gif"
                                                aria-label="Event logo"
                                                onChange={(e) =>
                                                    setLogo(
                                                        e.target.files?.[0] ??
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
                                        <div>
                                            <label className="text-sm text-[var(--tl-faded)]">
                                                Name
                                            </label>
                                            <input
                                                value={details.data.name}
                                                onChange={(e) =>
                                                    details.setData(
                                                        'name',
                                                        e.target.value,
                                                    )
                                                }
                                                aria-label="Event name"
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
                                                value={details.data.event_type}
                                                onChange={(e) =>
                                                    details.setData(
                                                        'event_type',
                                                        e.target.value,
                                                    )
                                                }
                                                aria-label="Event type"
                                                className={`${fieldClass} mt-1 w-full`}
                                            >
                                                {eventTypeOptions.map(
                                                    (option) => (
                                                        <option
                                                            key={option.value}
                                                            value={option.value}
                                                        >
                                                            {option.label}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                            <InputError
                                                message={
                                                    details.errors.event_type
                                                }
                                                className="mt-2"
                                            />
                                        </div>
                                        <div>
                                            <label className="text-sm text-[var(--tl-faded)]">
                                                Starts
                                            </label>
                                            <input
                                                type="date"
                                                value={details.data.date_start}
                                                onChange={(e) =>
                                                    details.setData(
                                                        'date_start',
                                                        e.target.value,
                                                    )
                                                }
                                                aria-label="Start date"
                                                className={`${fieldClass} mt-1 w-full`}
                                                required
                                            />
                                            <InputError
                                                message={
                                                    details.errors.date_start
                                                }
                                                className="mt-2"
                                            />
                                        </div>
                                        <div>
                                            <label className="text-sm text-[var(--tl-faded)]">
                                                Ends
                                            </label>
                                            <input
                                                type="date"
                                                value={details.data.date_end}
                                                onChange={(e) =>
                                                    details.setData(
                                                        'date_end',
                                                        e.target.value,
                                                    )
                                                }
                                                aria-label="End date"
                                                className={`${fieldClass} mt-1 w-full`}
                                                required
                                            />
                                            <InputError
                                                message={
                                                    details.errors.date_end
                                                }
                                                className="mt-2"
                                            />
                                        </div>
                                        <div>
                                            <label className="text-sm text-[var(--tl-faded)]">
                                                Pitches
                                            </label>
                                            <input
                                                type="number"
                                                min={1}
                                                max={50}
                                                value={details.data.pitches}
                                                onChange={(e) =>
                                                    details.setData(
                                                        'pitches',
                                                        e.target.value,
                                                    )
                                                }
                                                aria-label="Pitches"
                                                className={`${fieldClass} mt-1 w-full`}
                                                required
                                            />
                                            <InputError
                                                message={details.errors.pitches}
                                                className="mt-2"
                                            />
                                        </div>
                                        <div>
                                            <label className="text-sm text-[var(--tl-faded)]">
                                                Timeouts per team
                                            </label>
                                            <input
                                                type="number"
                                                min={0}
                                                max={99}
                                                value={details.data.timeouts}
                                                onChange={(e) =>
                                                    details.setData(
                                                        'timeouts',
                                                        e.target.value,
                                                    )
                                                }
                                                aria-label="Timeouts per team"
                                                className={`${fieldClass} mt-1 w-full`}
                                                required
                                            />
                                            <InputError
                                                message={
                                                    details.errors.timeouts
                                                }
                                                className="mt-2"
                                            />
                                        </div>
                                        <fieldset className="grid gap-3">
                                            <legend className="text-sm text-[var(--tl-faded)]">
                                                Streams (YouTube or Twitch
                                                links, optional)
                                            </legend>
                                            {streamPitches.map((pitch) => (
                                                <div key={pitch}>
                                                    <div className="flex items-center gap-3">
                                                        <span className="w-16 shrink-0 text-sm">
                                                            Pitch {pitch}
                                                        </span>
                                                        <input
                                                            value={
                                                                details.data
                                                                    .streams[
                                                                    pitch
                                                                ] ?? ''
                                                            }
                                                            onChange={(e) =>
                                                                details.setData(
                                                                    'streams',
                                                                    {
                                                                        ...details
                                                                            .data
                                                                            .streams,
                                                                        [pitch]:
                                                                            e
                                                                                .target
                                                                                .value,
                                                                    },
                                                                )
                                                            }
                                                            inputMode="url"
                                                            autoComplete="off"
                                                            maxLength={500}
                                                            aria-label={`Pitch ${pitch} stream link`}
                                                            className={`${fieldClass} min-w-0 flex-1`}
                                                        />
                                                    </div>
                                                    <InputError
                                                        message={
                                                            details.errors[
                                                                `streams.${pitch}`
                                                            ]
                                                        }
                                                        className="mt-2"
                                                    />
                                                </div>
                                            ))}
                                        </fieldset>
                                    </div>
                                </form>
                            ) : (
                                <div className="mt-6 flex items-start gap-6 px-6">
                                    <dl className="grid min-w-0 flex-1 gap-6">
                                        <div>
                                            <dt className="text-sm text-[var(--tl-faded)]">
                                                Name
                                            </dt>
                                            <dd className="mt-1 text-lg">
                                                {event.name}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt className="text-sm text-[var(--tl-faded)]">
                                                Type
                                            </dt>
                                            <dd className="mt-1 text-lg">
                                                {eventTypeLabel(
                                                    event.event_type,
                                                )}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt className="text-sm text-[var(--tl-faded)]">
                                                Starts
                                            </dt>
                                            <dd className="mt-1 text-lg">
                                                {formatDate(event.date_start)}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt className="text-sm text-[var(--tl-faded)]">
                                                Ends
                                            </dt>
                                            <dd className="mt-1 text-lg">
                                                {formatDate(event.date_end)}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt className="text-sm text-[var(--tl-faded)]">
                                                Pitches
                                            </dt>
                                            <dd className="mt-1 text-lg">
                                                {event.pitches}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt className="text-sm text-[var(--tl-faded)]">
                                                Timeouts per team
                                            </dt>
                                            <dd className="mt-1 text-lg">
                                                {event.timeouts}
                                            </dd>
                                        </div>
                                    </dl>
                                    {event.logo && (
                                        <img
                                            src={event.logo}
                                            alt=""
                                            className="size-28 shrink-0 rounded-2xl object-contain sm:size-40"
                                        />
                                    )}
                                </div>
                            )}
                            <div className="mt-8 px-6">
                                <section className="rounded-2xl border border-ink/10 bg-[var(--tl-bg)] p-5">
                                    <h2 className="text-sm font-medium tracking-wide text-[var(--tl-primary)] uppercase">
                                        Games
                                    </h2>
                                    {canAddGames && (
                                        <form
                                            onSubmit={createGame}
                                            className="mt-4 grid gap-3 md:grid-cols-2 xl:grid-cols-[1fr_1fr_8rem_13rem_auto] xl:items-start"
                                        >
                                            <TeamChoice
                                                label="First team"
                                                value={gameForm.data.team_a_id}
                                                teams={teams}
                                                excludeId={
                                                    gameForm.data.team_b_id
                                                }
                                                error={
                                                    gameForm.errors.team_a_id
                                                }
                                                onChange={(value) =>
                                                    gameForm.setData({
                                                        ...gameForm.data,
                                                        team_a_id: value,
                                                        team_b_id:
                                                            gameForm.data
                                                                .team_b_id ===
                                                            value
                                                                ? ''
                                                                : gameForm.data
                                                                      .team_b_id,
                                                    })
                                                }
                                            />
                                            <TeamChoice
                                                label="Second team"
                                                value={gameForm.data.team_b_id}
                                                teams={teams}
                                                excludeId={
                                                    gameForm.data.team_a_id
                                                }
                                                error={
                                                    gameForm.errors.team_b_id
                                                }
                                                onChange={(value) =>
                                                    gameForm.setData({
                                                        ...gameForm.data,
                                                        team_b_id: value,
                                                        team_a_id:
                                                            gameForm.data
                                                                .team_a_id ===
                                                            value
                                                                ? ''
                                                                : gameForm.data
                                                                      .team_a_id,
                                                    })
                                                }
                                            />
                                            <PitchChoice
                                                value={gameForm.data.pitch}
                                                pitches={event.pitches}
                                                error={gameForm.errors.pitch}
                                                onChange={(value) =>
                                                    gameForm.setData(
                                                        'pitch',
                                                        value,
                                                    )
                                                }
                                            />
                                            <div>
                                                <input
                                                    type="datetime-local"
                                                    value={gameStartValue}
                                                    onChange={(e) =>
                                                        setGameStartOverride(
                                                            e.target.value,
                                                        )
                                                    }
                                                    aria-label="Date and time"
                                                    className={`${raisedFieldClass} w-full`}
                                                    required
                                                />
                                                <InputError
                                                    message={
                                                        gameForm.errors
                                                            .start_time
                                                    }
                                                    className="mt-2"
                                                />
                                            </div>
                                            <PillButton
                                                type="submit"
                                                disabled={
                                                    savingGame ||
                                                    teams.length < 2
                                                }
                                            >
                                                {savingGame && <Spinner />}
                                                Add game
                                            </PillButton>
                                            <FormError
                                                errors={gameForm.errors}
                                                className="md:col-span-full"
                                            />
                                        </form>
                                    )}
                                    {games.length === 0 ? (
                                        <p className="mt-4 text-sm text-[var(--tl-faded)]">
                                            No games have been added yet.
                                        </p>
                                    ) : (
                                        <ul className="mt-4 grid gap-4 sm:grid-cols-2">
                                            {games.map((game) => (
                                                <GameTile
                                                    key={game.id}
                                                    game={game}
                                                    loadedAt={gamesLoadedAt}
                                                    live={liveGames[game.id]}
                                                    teams={teams}
                                                    pitches={event.pitches}
                                                    eventId={eventId}
                                                    canEdit={canEdit}
                                                    onSaved={(saved) =>
                                                        setGames((current) =>
                                                            sortGames(
                                                                current.map(
                                                                    (item) =>
                                                                        item.id ===
                                                                        saved.id
                                                                            ? saved
                                                                            : item,
                                                                ),
                                                            ),
                                                        )
                                                    }
                                                    onRemoved={() =>
                                                        setGames((current) =>
                                                            current.filter(
                                                                (item) =>
                                                                    item.id !==
                                                                    game.id,
                                                            ),
                                                        )
                                                    }
                                                />
                                            ))}
                                        </ul>
                                    )}
                                </section>
                            </div>
                            <div className="mt-4 px-6 pb-6">
                                <section className="rounded-2xl border border-ink/10 bg-[var(--tl-bg)] p-5">
                                    <h2 className="text-sm font-medium tracking-wide text-[var(--tl-primary)] uppercase">
                                        Signed up teams
                                    </h2>
                                    {editing && canAddTeams && (
                                        <form
                                            onSubmit={addTeam}
                                            className="mt-4 flex flex-col gap-3 sm:flex-row sm:items-start"
                                        >
                                            <div className="min-w-0 flex-1">
                                                <select
                                                    value={add.data.team_id}
                                                    onChange={(e) =>
                                                        add.setData(
                                                            'team_id',
                                                            e.target.value,
                                                        )
                                                    }
                                                    aria-label="Team"
                                                    className={`${raisedFieldClass} w-full`}
                                                    disabled={
                                                        availableTeams.length ===
                                                        0
                                                    }
                                                    required
                                                >
                                                    <option value="">
                                                        {availableTeams.length ===
                                                        0
                                                            ? 'No teams left to add'
                                                            : 'Please select'}
                                                    </option>
                                                    {availableTeams.map(
                                                        (team) => (
                                                            <option
                                                                key={team.id}
                                                                value={team.id}
                                                            >
                                                                {team.name}
                                                                {team.club_name
                                                                    ? ` (${team.club_name})`
                                                                    : ''}
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                                <InputError
                                                    message={add.errors.team_id}
                                                    className="mt-2"
                                                />
                                            </div>
                                            <PillButton
                                                type="submit"
                                                disabled={
                                                    saving ||
                                                    add.data.team_id === '' ||
                                                    availableTeams.length === 0
                                                }
                                            >
                                                {saving && <Spinner />}
                                                Add team
                                            </PillButton>
                                            <FormError
                                                errors={add.errors}
                                                className="self-center"
                                            />
                                        </form>
                                    )}
                                    {teams.length === 0 ? (
                                        <p className="mt-4 text-sm text-[var(--tl-faded)]">
                                            No teams have signed up yet.
                                        </p>
                                    ) : (
                                        <ul className="mt-4 divide-y divide-ink/10">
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
                                                                : 'rounded-full bg-ink/10 px-3 py-1 text-xs font-medium text-[var(--tl-dark)]'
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
                            {editing && (
                                <div className="flex flex-wrap items-center gap-2 border-t border-ink/10 px-6 py-4">
                                    <PillButton
                                        type="submit"
                                        form="event-details"
                                        disabled={savingDetails}
                                    >
                                        {savingDetails && <Spinner />}
                                        Save
                                    </PillButton>
                                    <PillButton
                                        onClick={cancelEdit}
                                        disabled={savingDetails}
                                        variant="outline"
                                    >
                                        Cancel
                                    </PillButton>
                                    <FormError errors={details.errors} />
                                </div>
                            )}
                        </section>
                    )}
                </>
            )}
        </Page>
    );
}

/** Admins of this event only; global event admins are set on the admin page. */
function EventAdmins({
    eventId,
    admins,
    choices,
    canAssign,
    onChanged,
}: {
    eventId: number;
    admins: EventAdmin[];
    choices: AdminChoice[];
    // Per-event admins see the list; only site and global event admins change it.
    canAssign: boolean;
    onChanged: () => Promise<void>;
}) {
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    async function change(request: Promise<unknown>) {
        setSaving(true);
        setError(null);

        try {
            await request;
            await onChanged();
        } catch (failure) {
            setError(errorMessage(failure, 'Could not save that change.'));
        } finally {
            setSaving(false);
        }
    }

    function addAdmin(userId: number) {
        change(
            api(`/api/events/${eventId}/admins`, {
                method: 'POST',
                body: { user_id: userId },
            }),
        );
    }

    return (
        <section className="mt-6 rounded-3xl border border-ink/10 bg-[var(--tl-secondary)] p-5">
            <h2 className="text-sm font-medium tracking-wide text-[var(--tl-primary)] uppercase">
                Event admins
            </h2>
            {canAssign && (
                <div className="mt-4">
                    {/* Choices arrive suggested-first, so suggestions stay on top. */}
                    <UserSearch
                        people={choices}
                        onPick={(person) => addAdmin(person.id)}
                        // Club is searched but not shown.
                        searchText={(person) => [
                            person.name,
                            person.team,
                            person.club,
                            person.email,
                        ]}
                        renderPerson={(person) => (
                            <>
                                <p>
                                    {person.name}
                                    <span className="ml-2 text-sm text-[var(--tl-faded)]">
                                        {[
                                            person.team,
                                            person.past_admin &&
                                                'Past event admin',
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </span>
                                </p>
                                {person.email && (
                                    <p className="text-sm break-words text-[var(--tl-faded)]">
                                        {person.email}
                                    </p>
                                )}
                                {person.global_role && (
                                    <p className="text-sm text-[var(--tl-faded)]">
                                        {person.global_role}
                                    </p>
                                )}
                            </>
                        )}
                        actionAriaLabel={(person) =>
                            `Make ${person.name} an event admin`
                        }
                        disabled={saving}
                        placeholder="Search people to add"
                        ariaLabel="Search for someone to make an event admin"
                    />
                </div>
            )}
            {error && (
                <p role="alert" className="mt-2 text-sm text-red-200">
                    {error}
                </p>
            )}
            {admins.length === 0 ? (
                <p className="mt-4 text-sm text-[var(--tl-faded)]">
                    No admins for this event only.
                </p>
            ) : (
                <ul className="mt-4 divide-y divide-ink/10">
                    {admins.map((person) => (
                        <li
                            key={person.id}
                            className="flex items-center justify-between gap-3 py-3"
                        >
                            <div className="min-w-0">
                                <p>
                                    {person.name}
                                    {person.team && (
                                        <span className="ml-2 text-sm text-[var(--tl-faded)]">
                                            {person.team}
                                        </span>
                                    )}
                                </p>
                                {person.global_role && (
                                    <p className="text-sm text-[var(--tl-faded)]">
                                        {person.global_role}
                                    </p>
                                )}
                            </div>
                            {canAssign && (
                                <PillButton
                                    disabled={saving}
                                    onClick={() =>
                                        change(
                                            api(
                                                `/api/events/${eventId}/admins/${person.id}`,
                                                { method: 'DELETE' },
                                            ),
                                        )
                                    }
                                    aria-label={`Remove ${person.name} as event admin`}
                                    variant="outline"
                                    small
                                >
                                    Remove
                                </PillButton>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function Stats({ stats }: { stats: EventStats | null }) {
    const scorers = stats?.players.filter((player) => player.goals > 0) ?? null;
    const yellow = (
        stats?.players.filter((player) => player.yellow_cards > 0) ?? []
    )
        .slice()
        .sort(
            (left, right) =>
                right.yellow_cards - left.yellow_cards ||
                left.name.localeCompare(right.name),
        );
    const red = (stats?.players.filter((player) => player.red_cards > 0) ?? [])
        .slice()
        .sort(
            (left, right) =>
                right.red_cards - left.red_cards ||
                left.name.localeCompare(right.name),
        );
    const blue = (
        stats?.players.filter((player) => player.blue_cards > 0) ?? []
    )
        .slice()
        .sort(
            (left, right) =>
                right.blue_cards - left.blue_cards ||
                left.name.localeCompare(right.name),
        );

    return (
        <div className="mt-6 grid gap-4">
            <PlayerStatList
                title="Scorers"
                players={scorers}
                empty="No goals have been recorded yet."
                count={(player) => player.goals}
                label={(count) => (count === 1 ? 'goal' : 'goals')}
            />
            <div className="grid gap-4 lg:grid-cols-3">
                <PlayerStatList
                    title="Yellow cards"
                    players={stats === null ? null : yellow}
                    empty="No yellow cards have been recorded yet."
                    count={(player) => player.yellow_cards}
                    label={(count) => (count === 1 ? 'card' : 'cards')}
                />
                <PlayerStatList
                    title="Red cards"
                    players={stats === null ? null : red}
                    empty="No red cards have been recorded yet."
                    count={(player) => player.red_cards}
                    label={(count) => (count === 1 ? 'card' : 'cards')}
                />
                <PlayerStatList
                    title="Blue cards"
                    players={stats === null ? null : blue}
                    empty="No blue cards have been recorded yet."
                    count={(player) => player.blue_cards}
                    label={(count) => (count === 1 ? 'card' : 'cards')}
                />
            </div>
            <TeamStats teams={stats?.teams ?? null} />
        </div>
    );
}

function PlayerStatList({
    title,
    players,
    empty,
    count,
    label,
}: {
    title: string;
    players: StatPlayer[] | null;
    empty: string;
    count: (player: StatPlayer) => number;
    label: (count: number) => string;
}) {
    return (
        <section className="rounded-3xl border border-ink/10 bg-[var(--tl-secondary)] p-5">
            <h2 className="text-sm font-medium tracking-wide text-[var(--tl-primary)] uppercase">
                {title}
            </h2>
            {players === null ? (
                <p className="mt-4 text-sm text-[var(--tl-faded)]">
                    Loading stats.
                </p>
            ) : players.length === 0 ? (
                <p className="mt-4 text-sm text-[var(--tl-faded)]">{empty}</p>
            ) : (
                <ul className="mt-4 divide-y divide-ink/10">
                    {players.map((player) => {
                        const total = count(player);

                        return (
                            <li
                                key={player.id}
                                className="flex items-center justify-between gap-3 py-3"
                            >
                                <span className="flex min-w-0 items-center gap-3">
                                    <ClubMark
                                        logo={player.club_logo}
                                        name={player.team_name ?? player.name}
                                        size="sm"
                                    />
                                    <span className="truncate">
                                        {player.name}
                                    </span>
                                </span>
                                <span className="shrink-0 text-sm text-[var(--tl-faded)]">
                                    {total} {label(total)}
                                </span>
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}

function TeamStats({ teams }: { teams: StatTeam[] | null }) {
    return (
        <section className="rounded-3xl border border-ink/10 bg-[var(--tl-secondary)] p-5">
            <h2 className="text-sm font-medium tracking-wide text-[var(--tl-primary)] uppercase">
                Teams
            </h2>
            {teams === null ? (
                <p className="mt-4 text-sm text-[var(--tl-faded)]">
                    Loading stats.
                </p>
            ) : teams.length === 0 ? (
                <p className="mt-4 text-sm text-[var(--tl-faded)]">
                    No teams are signed up yet.
                </p>
            ) : (
                <ul className="mt-4 divide-y divide-ink/10">
                    <li className="flex items-center justify-between gap-3 py-2 text-xs tracking-wide text-[var(--tl-dark)] uppercase">
                        <span>Team</span>
                        <span className="flex shrink-0 gap-6">
                            <span className="w-16 text-right">Scored</span>
                            <span className="w-16 text-right">Conceded</span>
                        </span>
                    </li>
                    {teams.map((team) => (
                        <li
                            key={team.id}
                            className="flex items-center justify-between gap-3 py-3"
                        >
                            <span className="flex min-w-0 items-center gap-3">
                                <ClubMark
                                    logo={team.club_logo}
                                    name={team.name}
                                    size="sm"
                                />
                                <span className="truncate">{team.name}</span>
                            </span>
                            <span className="flex shrink-0 gap-6 text-sm text-[var(--tl-faded)]">
                                <span className="w-16 text-right">
                                    {team.scored}
                                </span>
                                <span className="w-16 text-right">
                                    {team.conceded}
                                </span>
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function Rosters({
    eventId,
    rosters,
    onChanged,
}: {
    eventId: number;
    rosters: Roster[];
    onChanged: (rosters: Roster[]) => void;
}) {
    if (rosters.length === 0) {
        return (
            <p className="mt-6 text-sm text-[var(--tl-faded)]">
                No teams have signed up yet.
            </p>
        );
    }

    return (
        <div className="mt-6">
            <p className="text-sm text-[var(--tl-faded)]">
                A player can only be on one roster for this event.
            </p>
            <div className="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                {rosters.map((roster) => (
                    <RosterCard
                        key={roster.team_id}
                        eventId={eventId}
                        roster={roster}
                        onChanged={onChanged}
                    />
                ))}
            </div>
        </div>
    );
}

function RosterCard({
    eventId,
    roster,
    onChanged,
}: {
    eventId: number;
    roster: Roster;
    onChanged: (rosters: Roster[]) => void;
}) {
    const [saving, setSaving] = useState(false);
    const [playerError, setPlayerError] = useState<string | null>(null);
    const form = useForm({ user_id: '', shirt_number: '' });

    async function addPlayer(e: FormEvent) {
        e.preventDefault();
        form.clearErrors();
        setSaving(true);

        try {
            const updated = await api<Roster[]>(
                `/api/events/${eventId}/teams/${roster.team_id}/roster`,
                { method: 'POST', body: form.data },
            );
            onChanged(updated);
            form.reset();
        } catch (error) {
            showSaveErrors(form, error);
        } finally {
            setSaving(false);
        }
    }

    async function setShirtNumber(player: RosterPlayer, value: string) {
        if (value === String(player.shirt_number ?? '')) {
            return;
        }

        setPlayerError(null);

        try {
            onChanged(
                await api<Roster[]>(
                    `/api/events/${eventId}/teams/${roster.team_id}/roster/${player.id}`,
                    { method: 'PATCH', body: { shirt_number: value } },
                ),
            );
        } catch (error) {
            setPlayerError(
                errorMessage(
                    error,
                    'the shirt number could not be saved.',
                    player.name,
                ),
            );
        }
    }

    async function removePlayer(player: RosterPlayer) {
        setPlayerError(null);

        try {
            onChanged(
                await api<Roster[]>(
                    `/api/events/${eventId}/teams/${roster.team_id}/roster/${player.id}`,
                    { method: 'DELETE' },
                ),
            );
        } catch (error) {
            setPlayerError(
                errorMessage(error, 'could not be removed.', player.name),
            );
        }
    }

    return (
        <section className="flex max-h-[600px] flex-col overflow-hidden rounded-3xl border border-ink/10 bg-[var(--tl-secondary)] p-5">
            <div className="shrink-0">
                <div className="flex items-center gap-3">
                    {roster.club_logo && (
                        <ClubMark
                            logo={roster.club_logo}
                            name={roster.team_name}
                            size="sm"
                        />
                    )}
                    <div className="min-w-0">
                        <h2 className="text-lg font-semibold">
                            {roster.team_name}
                        </h2>
                    </div>
                </div>
                {roster.canManage && (
                    <form onSubmit={addPlayer} className="mt-4 grid gap-3">
                        <div className="min-w-0">
                            <select
                                value={form.data.user_id}
                                onChange={(e) =>
                                    form.setData('user_id', e.target.value)
                                }
                                aria-label={`Player for ${roster.team_name}`}
                                className={`${raisedFieldClass} w-full`}
                                disabled={roster.available.length === 0}
                                required
                            >
                                <option value="">
                                    {roster.available.length === 0
                                        ? 'No players left to add'
                                        : 'Please select'}
                                </option>
                                {roster.available.map((player) => (
                                    <option key={player.id} value={player.id}>
                                        {player.name}
                                    </option>
                                ))}
                            </select>
                            <InputError
                                message={form.errors.user_id}
                                className="mt-2"
                            />
                        </div>
                        <div>
                            <input
                                type="number"
                                min={0}
                                max={99}
                                value={form.data.shirt_number}
                                onChange={(e) =>
                                    form.setData('shirt_number', e.target.value)
                                }
                                placeholder="Shirt number (optional)"
                                aria-label={`Shirt number for ${roster.team_name}`}
                                className={`${fieldClass} w-full`}
                            />
                            <InputError
                                message={form.errors.shirt_number}
                                className="mt-2"
                            />
                        </div>
                        <PillButton
                            type="submit"
                            disabled={saving || form.data.user_id === ''}
                        >
                            {saving && <Spinner />}
                            Add player
                        </PillButton>
                        <FormError errors={form.errors} />
                    </form>
                )}
            </div>
            <InputError
                role="alert"
                message={playerError ?? undefined}
                className="mt-4"
            />
            {roster.players.length === 0 ? (
                <p className="mt-4 text-sm text-[var(--tl-faded)]">
                    No players on this roster yet.
                </p>
            ) : (
                <ul className="mt-4 min-h-0 flex-1 divide-y divide-ink/10 overflow-y-auto pr-3">
                    {roster.players.map((player) => (
                        <li
                            key={player.id}
                            className="flex items-center justify-between gap-3 py-3 text-sm"
                        >
                            <span className="flex items-center gap-3">
                                {roster.canManage ? (
                                    <input
                                        // Keyed on the saved number so a successful save resets the field.
                                        key={player.shirt_number ?? ''}
                                        type="number"
                                        min={0}
                                        max={99}
                                        defaultValue={player.shirt_number ?? ''}
                                        onBlur={(e) =>
                                            setShirtNumber(
                                                player,
                                                e.target.value,
                                            )
                                        }
                                        placeholder="#"
                                        aria-label={`Shirt number for ${player.name}`}
                                        className={`${fieldClass} w-16`}
                                    />
                                ) : (
                                    <span className="w-8 text-[var(--tl-faded)] tabular-nums">
                                        {player.shirt_number != null &&
                                            `#${player.shirt_number}`}
                                    </span>
                                )}
                                {player.name}
                            </span>
                            {roster.canManage && (
                                <button
                                    type="button"
                                    onClick={() => removePlayer(player)}
                                    aria-label={`Remove ${player.name}`}
                                    className="text-red-200"
                                >
                                    Remove
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function scoreText(score: number | null): string {
    return score === null ? '–' : String(score);
}

function GameTile({
    game,
    loadedAt,
    live,
    teams,
    pitches,
    eventId,
    canEdit,
    onSaved,
    onRemoved,
}: {
    game: Game;
    loadedAt: number;
    live: LiveGame | undefined;
    teams: SignedUpTeam[];
    pitches: number;
    eventId: number;
    canEdit: boolean;
    onSaved: (game: Game) => void;
    onRemoved: () => void;
}) {
    const [editingGame, setEditingGame] = useState(false);
    const [savingGame, setSavingGame] = useState(false);
    const [confirming, setConfirming] = useState(false);
    const [removeError, setRemoveError] = useState<string | null>(null);
    const removeButton = useRef<HTMLButtonElement>(null);
    const shown = newestClock(game.clock, game.started, loadedAt, live);
    // A live update beats the last load only if it arrived after it.
    const score = live && live.since > loadedAt ? live : game;
    const canRemove =
        !shown.started ||
        (!score.finished &&
            score.team_a_score === 0 &&
            score.team_b_score === 0 &&
            score.flag_catch_team_id === null);
    const form = useForm({
        team_a_id: String(game.team_a.id),
        team_b_id: String(game.team_b.id),
        start_time: game.start_time,
        pitch: String(game.pitch),
    });
    const [date, time] = game.start_time.split('T');
    const gameName = `${game.team_a.name} v ${game.team_b.name}`;

    async function save(e: FormEvent) {
        e.preventDefault();
        form.clearErrors();
        setSavingGame(true);

        try {
            const saved = await api<Game>(
                `/api/events/${eventId}/games/${game.id}`,
                { method: 'PATCH', body: form.data },
            );
            onSaved(saved);
            setEditingGame(false);
        } catch (error) {
            showSaveErrors(form, error);
        } finally {
            setSavingGame(false);
        }
    }

    async function remove() {
        setRemoveError(null);

        try {
            await api(`/api/events/${eventId}/games/${game.id}`, {
                method: 'DELETE',
            });
            onRemoved();
        } catch (error) {
            setConfirming(false);
            setRemoveError(
                errorMessage(error, 'That game could not be removed.'),
            );
        }
    }

    return (
        <li className="overflow-hidden rounded-3xl border border-ink/10 bg-[var(--tl-highlight)]">
            {editingGame ? (
                <form onSubmit={save} className="grid gap-3 p-5">
                    <TeamChoice
                        label="First team"
                        value={form.data.team_a_id}
                        teams={teams}
                        error={form.errors.team_a_id}
                        onChange={(value) => form.setData('team_a_id', value)}
                    />
                    <TeamChoice
                        label="Second team"
                        value={form.data.team_b_id}
                        teams={teams}
                        error={form.errors.team_b_id}
                        onChange={(value) => form.setData('team_b_id', value)}
                    />
                    <input
                        type="datetime-local"
                        value={form.data.start_time}
                        onChange={(e) =>
                            form.setData('start_time', e.target.value)
                        }
                        aria-label="Date and time"
                        className={`${raisedFieldClass} w-full`}
                        required
                    />
                    <InputError message={form.errors.start_time} />
                    <PitchChoice
                        value={form.data.pitch}
                        pitches={pitches}
                        error={form.errors.pitch}
                        onChange={(value) => form.setData('pitch', value)}
                    />
                    <div className="flex gap-2">
                        <PillButton type="submit" disabled={savingGame}>
                            {savingGame && <Spinner />}
                            Save
                        </PillButton>
                        <PillButton
                            onClick={() => setEditingGame(false)}
                            variant="outline"
                        >
                            Cancel
                        </PillButton>
                    </div>
                    <FormError errors={form.errors} />
                </form>
            ) : (
                <>
                    <Link
                        href={`/events/${eventId}/games/${game.id}`}
                        className="block p-5 hover:bg-ink/5"
                    >
                        {/* Its own line above the second team, so it never covers a logo. */}
                        {game.needs_attention && (
                            <p className="mb-2 w-fit rounded-full border border-amber-300/50 px-3 py-0.5 text-xs font-semibold">
                                Needs checking
                            </p>
                        )}
                        {game.timekeeper_code && (
                            <p className="-mt-2 mb-1 text-right text-xs text-[var(--tl-faded)]">
                                Code{' '}
                                <span className="font-mono font-semibold tracking-widest text-[var(--tl-text)]">
                                    {game.timekeeper_code}
                                </span>
                            </p>
                        )}
                        <div className="flex items-center justify-between gap-3">
                            <div className="flex min-w-0 flex-1 flex-col items-center gap-2 text-center">
                                <ClubMark
                                    logo={game.team_a.club_logo}
                                    name={
                                        game.team_a.club_name ??
                                        game.team_a.name
                                    }
                                />
                                <p className="text-sm font-medium">
                                    {game.team_a.name}
                                </p>
                            </div>
                            <div className="shrink-0 text-center">
                                <p className="text-3xl font-semibold tracking-tight">
                                    {scoreText(score.team_a_score)}
                                    {flagMark(
                                        game.team_a.id,
                                        score.flag_catch_team_id,
                                    )}
                                    <span className="mx-2 text-[var(--tl-dark)]">
                                        –
                                    </span>
                                    {scoreText(score.team_b_score)}
                                    {flagMark(
                                        game.team_b.id,
                                        score.flag_catch_team_id,
                                    )}
                                </p>
                                {shown.started && (
                                    <GameClock
                                        clock={shown.clock}
                                        since={shown.since}
                                        className={`mt-1 block text-sm ${shown.clock.running ? 'text-[var(--tl-primary)]' : 'text-[var(--tl-faded)]'}`}
                                    />
                                )}
                            </div>
                            <div className="flex min-w-0 flex-1 flex-col items-center gap-2 text-center">
                                <ClubMark
                                    logo={game.team_b.club_logo}
                                    name={
                                        game.team_b.club_name ??
                                        game.team_b.name
                                    }
                                />
                                <p className="text-sm font-medium">
                                    {game.team_b.name}
                                </p>
                            </div>
                        </div>
                        <p className="mt-4 text-center text-sm text-[var(--tl-faded)]">
                            {formatDate(date)}
                            <span className="mx-2 text-[var(--tl-dark)]">
                                ·
                            </span>
                            {time}
                            <span className="mx-2 text-[var(--tl-dark)]">
                                ·
                            </span>
                            Pitch {game.pitch}
                            {score.finished && (
                                <span className="mx-2 text-[var(--tl-dark)]">
                                    ·
                                </span>
                            )}
                            {score.finished && 'Finished'}
                        </p>
                    </Link>
                    {/* A started game can't be edited, only removed while nothing has happened in it; the server checks the rest. */}
                    {canEdit && canRemove && (
                        <div className="flex justify-center gap-2 px-5 pb-5">
                            {/* The same buttons change their labels, so keyboard focus is kept. */}
                            {(confirming || !shown.started) && (
                                <PillButton
                                    onClick={() => {
                                        if (!confirming) {
                                            setEditingGame(true);

                                            return;
                                        }

                                        setConfirming(false);

                                        // This button goes, as a started game has no Edit.
                                        if (shown.started) {
                                            removeButton.current?.focus();
                                        }
                                    }}
                                    aria-label={
                                        confirming
                                            ? `Cancel removing ${gameName}`
                                            : `Edit ${gameName}`
                                    }
                                    variant="outline"
                                    small
                                >
                                    {confirming ? 'Cancel' : 'Edit'}
                                </PillButton>
                            )}
                            <PillButton
                                ref={removeButton}
                                onClick={() =>
                                    confirming ? remove() : setConfirming(true)
                                }
                                aria-label={
                                    confirming
                                        ? `Confirm removing ${gameName}`
                                        : `Remove ${gameName}`
                                }
                                variant={confirming ? 'danger' : 'outline'}
                                small
                            >
                                {confirming ? 'Confirm' : 'Remove'}
                            </PillButton>
                        </div>
                    )}
                    <InputError
                        role="alert"
                        message={removeError ?? undefined}
                        className="px-5 pb-5 text-center"
                    />
                </>
            )}
        </li>
    );
}

function PitchChoice({
    value,
    pitches,
    error,
    onChange,
}: {
    value: string;
    pitches: number;
    error?: string;
    onChange: (value: string) => void;
}) {
    return (
        <div>
            <select
                value={value}
                onChange={(e) => onChange(e.target.value)}
                aria-label="Pitch"
                className={`${raisedFieldClass} w-full`}
                required
            >
                {Array.from({ length: pitches }, (_, i) => (
                    <option key={i + 1} value={i + 1}>
                        Pitch {i + 1}
                    </option>
                ))}
            </select>
            <InputError message={error} className="mt-2" />
        </div>
    );
}

function TeamChoice({
    label,
    value,
    teams,
    excludeId = '',
    error,
    onChange,
}: {
    label: string;
    value: string;
    teams: SignedUpTeam[];
    excludeId?: string;
    error?: string;
    onChange: (value: string) => void;
}) {
    const choices = teams.filter((team) => String(team.id) !== excludeId);

    return (
        <div>
            <select
                value={value}
                onChange={(e) => onChange(e.target.value)}
                aria-label={label}
                className={`${raisedFieldClass} w-full`}
                required
                disabled={choices.length === 0}
            >
                <option value="">
                    {choices.length === 0 ? 'No signed up teams' : label}
                </option>
                {choices.map((team) => (
                    <option key={team.id} value={team.id}>
                        {team.name}
                        {team.club_name ? ` (${team.club_name})` : ''}
                    </option>
                ))}
            </select>
            <InputError message={error} className="mt-2" />
        </div>
    );
}
