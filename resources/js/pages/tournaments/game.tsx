import { Head, Link } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { CSSProperties } from 'react';
import { ApiError, api } from '@/api/client';
import { AppHeader } from '@/components/app-header';
import { Spinner } from '@/components/ui/spinner';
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

type GameSide = {
    id: number;
    name: string;
    club_name: string | null;
    club_logo: string | null;
};

type Game = {
    id: number;
    start_time: string;
    finished: boolean;
    team_a_score: number | null;
    team_b_score: number | null;
    team_a: GameSide;
    team_b: GameSide;
};

type GameEvent = {
    id: number;
    type: 'goal' | 'card' | 'timeout' | 'flag_catch';
    team_id: number;
    team_name: string;
    player_id: number | null;
    player_name: string | null;
    card: 'yellow' | 'red' | 'blue' | null;
    minute: number;
    second: number;
    recorded_at: string | null;
};

// Points per scoring event. Keep in sync with App\Support\GameScores::POINTS.
const eventPoints: Partial<Record<GameEvent['type'], number>> = {
    goal: 1,
    flag_catch: 3,
};

function teamScore(events: GameEvent[], teamId: number): number {
    return events
        .filter((event) => event.team_id === teamId)
        .reduce((total, event) => total + (eventPoints[event.type] ?? 0), 0);
}

const minutes = Array.from({ length: 121 }, (_, minute) => minute);

function clock(minute: number, second: number): string {
    return `${minute}:${String(second).padStart(2, '0')}`;
}

type StopwatchState = {
    startedAt: number | null;
    elapsed: number;
};

const maxStopwatchMs = (minutes.length * 60 - 1) * 1000;

function readStopwatch(key: string): StopwatchState {
    try {
        const stored = JSON.parse(localStorage.getItem(key) ?? 'null');

        if (
            stored &&
            typeof stored.elapsed === 'number' &&
            (stored.startedAt === null || typeof stored.startedAt === 'number')
        ) {
            return stored;
        }
    } catch {
        // Storage can be unavailable or hold bad data; start fresh.
    }

    return { startedAt: null, elapsed: 0 };
}

function useStopwatch(gameId: number) {
    const key = `game-stopwatch-${gameId}`;
    const [stored, setStored] = useState(() => ({
        key,
        value: readStopwatch(key),
    }));
    const [now, setNow] = useState(() => Date.now());
    // Reload when navigating between games without remounting.
    const state = stored.key === key ? stored.value : readStopwatch(key);
    const running = state.startedAt !== null;

    function setState(update: (current: StopwatchState) => StopwatchState) {
        setStored((current) => {
            const base =
                current.key === key ? current.value : readStopwatch(key);
            const value = update(base);

            try {
                localStorage.setItem(key, JSON.stringify(value));
            } catch {
                // Ignore storage failures; the stopwatch still works in memory.
            }

            return { key, value };
        });
    }

    useEffect(() => {
        if (!running) {
            return;
        }

        const timer = window.setInterval(() => setNow(Date.now()), 250);

        return () => window.clearInterval(timer);
    }, [running]);

    const elapsedMs = Math.min(
        maxStopwatchMs,
        state.elapsed + (state.startedAt !== null ? now - state.startedAt : 0),
    );
    const totalSeconds = Math.floor(elapsedMs / 1000);

    return {
        running,
        minute: Math.floor(totalSeconds / 60),
        second: totalSeconds % 60,
        start: () => {
            const startedAt = Date.now();
            setNow(startedAt);
            setState((current) =>
                current.startedAt !== null
                    ? current
                    : { ...current, startedAt },
            );
        },
        pause: () =>
            setState((current) =>
                current.startedAt === null
                    ? current
                    : {
                          startedAt: null,
                          elapsed: Math.min(
                              maxStopwatchMs,
                              current.elapsed + Date.now() - current.startedAt,
                          ),
                      },
            ),
        // Shift the clock forwards or backwards, keeping it within range.
        adjust: (deltaMs: number) => {
            const at = Date.now();
            setNow(at);
            setState((current) => {
                const total =
                    current.elapsed +
                    (current.startedAt !== null ? at - current.startedAt : 0);
                const elapsed = Math.max(
                    0,
                    Math.min(maxStopwatchMs, total + deltaMs),
                );

                return {
                    startedAt: current.startedAt !== null ? at : null,
                    elapsed,
                };
            });
        },
    };
}

function byClock(left: GameEvent, right: GameEvent): number {
    return left.minute - right.minute || left.second - right.second || left.id - right.id;
}

type Player = {
    id: number;
    name: string;
    team_id: number;
};

const fieldClass =
    'h-10 rounded-xl border border-white/15 bg-[var(--tl-bg)] px-3 text-sm text-[var(--tl-text)] outline-none focus:border-[var(--tl-primary)]';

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

function eventLabel(event: GameEvent): string {
    const team = ` · ${event.team_name}`;

    if (event.type === 'goal') {
        return `Goal${team}`;
    }

    if (event.type === 'card') {
        const colour =
            event.card === 'red'
                ? 'Red card'
                : event.card === 'blue'
                  ? 'Blue card'
                  : 'Yellow card';

        return `${colour}${team}`;
    }

    if (event.type === 'flag_catch') {
        return `Flag catch${team}`;
    }

    return `Timeout${team}`;
}

export default function TournamentGame({
    tournamentId,
    gameId,
}: {
    tournamentId: number;
    gameId: number;
}) {
    const [tournamentName, setTournamentName] = useState('Tournament');
    const [game, setGame] = useState<Game | null>(null);
    const [events, setEvents] = useState<GameEvent[]>([]);
    const [players, setPlayers] = useState<Player[]>([]);
    const [canEdit, setCanEdit] = useState(false);
    const [saving, setSaving] = useState<string | null>(null);
    const [eventError, setEventError] = useState<string | null>(null);
    const [playerFor, setPlayerFor] = useState<Record<number, string>>({});
    const [confirmingFlag, setConfirmingFlag] = useState<number | null>(null);
    const stopwatch = useStopwatch(gameId);

    useEffect(() => {
        if (confirmingFlag === null) {
            return;
        }

        const timer = window.setTimeout(() => setConfirmingFlag(null), 4000);

        return () => window.clearTimeout(timer);
    }, [confirmingFlag]);

    function loadGame() {
        return api<{
            tournament: { id: number; name: string };
            game: Game;
            canEdit: boolean;
            events: GameEvent[];
            players: Player[];
        }>(`/api/tournaments/${tournamentId}/games/${gameId}`).then((data) => {
            setTournamentName(data.tournament.name);
            setGame(data.game);
            setCanEdit(data.canEdit);
            setEvents(data.events);
            setPlayers(data.players);
        });
    }

    useEffect(() => {
        loadGame();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [tournamentId, gameId]);

    async function recordEvent(
        teamId: number,
        type: GameEvent['type'],
        card: 'yellow' | 'red' | 'blue' | null = null,
    ) {
        if (type === 'flag_catch' && confirmingFlag !== teamId) {
            setConfirmingFlag(teamId);

            return;
        }

        setConfirmingFlag(null);
        setEventError(null);
        setSaving(`${teamId}-${type}-${card ?? ''}`);

        try {
            const created = await api<GameEvent>(
                `/api/tournaments/${tournamentId}/games/${gameId}/events`,
                {
                    method: 'POST',
                    body: {
                        type,
                        team_id: teamId,
                        player_id: playerFor[teamId] ?? '',
                        card,
                        // Events are stamped with the stopwatch time.
                        minute: stopwatch.minute,
                        second: stopwatch.second,
                    },
                },
            );
            setEvents((current) => [...current, created].sort(byClock));
            setPlayerFor((current) => ({ ...current, [teamId]: '' }));

            if (created.type === 'flag_catch') {
                setGame((current) =>
                    current ? { ...current, finished: true } : current,
                );
                stopwatch.pause();
            }
        } catch (error) {
            setEventError(
                error instanceof ApiError && Object.keys(error.errors).length > 0
                    ? Object.values(error.errors).join(' ')
                    : 'That event could not be saved. Please try again.',
            );
        } finally {
            setSaving(null);
        }
    }

    async function removeEvent(eventId: number) {
        await api(
            `/api/tournaments/${tournamentId}/games/${gameId}/events/${eventId}`,
            { method: 'DELETE' },
        );
        const removed = events.find((item) => item.id === eventId);
        setEvents((current) => current.filter((item) => item.id !== eventId));

        // Removing the flag catch reopens the game on the server too.
        if (removed?.type === 'flag_catch') {
            setGame((current) =>
                current ? { ...current, finished: false } : current,
            );
        }
    }

    const [date, time] = (game?.start_time ?? 'T').split('T');
    const recording = canEdit && game !== null && !game.finished;

    function teamControls(side: GameSide) {
        if (!recording) {
            return null;
        }

        return (
            <TeamEventButtons
                side={side}
                players={players.filter((player) => player.team_id === side.id)}
                playerId={playerFor[side.id] ?? ''}
                onPlayerChange={(value) =>
                    setPlayerFor((current) => ({ ...current, [side.id]: value }))
                }
                onRecord={(type, card) => recordEvent(side.id, type, card)}
                saving={saving}
                confirmingFlag={confirmingFlag === side.id}
                flagCatchAvailable={stopwatch.minute >= flagCatchMinute}
            />
        );
    }

    return (
        <>
            <Head title={game ? `${game.team_a.name} v ${game.team_b.name}` : 'Game'} />
            <div
                className="min-h-screen bg-[var(--tl-bg)] text-[var(--tl-text)]"
                style={themeStyle}
            >
                <AppHeader />
                <main className="mx-auto max-w-6xl px-5 py-12">
                    <Link
                        href={tournamentShow(tournamentId)}
                        className="text-sm text-[var(--tl-primary)] hover:text-white"
                    >
                        {tournamentName}
                    </Link>
                    {game && (
                        <section className="mt-6 overflow-hidden rounded-3xl border border-white/10 bg-[var(--tl-secondary)]">
                            <div className="flex items-start justify-between gap-3 px-6 pt-6">
                                <div className="flex min-w-0 flex-1 flex-col items-center gap-2 text-center">
                                    <ClubMark
                                        logo={game.team_a.club_logo}
                                        name={game.team_a.club_name ?? game.team_a.name}
                                    />
                                    <p className="text-lg font-semibold">
                                        {game.team_a.name}
                                    </p>
                                    {teamControls(game.team_a)}
                                </div>
                                <p className="shrink-0 pt-4 text-4xl font-semibold tracking-tight">
                                    {teamScore(events, game.team_a.id)}
                                    <span className="mx-2 text-[var(--tl-dark)]">–</span>
                                    {teamScore(events, game.team_b.id)}
                                </p>
                                <div className="flex min-w-0 flex-1 flex-col items-center gap-2 text-center">
                                    <ClubMark
                                        logo={game.team_b.club_logo}
                                        name={game.team_b.club_name ?? game.team_b.name}
                                    />
                                    <p className="text-lg font-semibold">
                                        {game.team_b.name}
                                    </p>
                                    {teamControls(game.team_b)}
                                </div>
                            </div>
                            <p className="mt-4 text-center text-sm text-[var(--tl-faded)]">
                                {formatDate(date)}
                                <span className="mx-2 text-[var(--tl-dark)]">·</span>
                                {time}
                                {game.finished && (
                                    <span className="mx-2 text-[var(--tl-dark)]">·</span>
                                )}
                                {game.finished && 'Finished'}
                            </p>
                            {eventError && (
                                <p
                                    role="alert"
                                    className="mx-6 mt-4 rounded-xl border border-red-300/40 px-4 py-2 text-center text-sm text-red-200"
                                >
                                    {eventError}
                                </p>
                            )}
                            {recording && (
                                <div className="mt-6 flex flex-col items-center gap-3">
                                    <div className="flex flex-wrap items-center justify-center gap-3">
                                        <div className="flex gap-1.5">
                                            {clockSteps
                                                .slice()
                                                .reverse()
                                                .map((step) => (
                                                    <ClockStepButton
                                                        key={`minus-${step.seconds}`}
                                                        label={`−${step.label}`}
                                                        title={`Remove ${step.title}`}
                                                        onClick={() =>
                                                            stopwatch.adjust(
                                                                -step.seconds * 1000,
                                                            )
                                                        }
                                                    />
                                                ))}
                                        </div>
                                        <p
                                            className={`min-w-[6ch] text-center text-5xl font-semibold tabular-nums tracking-tight ${stopwatch.running ? 'text-[var(--tl-text)]' : 'text-[var(--tl-faded)]'}`}
                                            aria-live="off"
                                            aria-label="Match clock"
                                        >
                                            {clock(stopwatch.minute, stopwatch.second)}
                                        </p>
                                        <div className="flex gap-1.5">
                                            {clockSteps.map((step) => (
                                                <ClockStepButton
                                                    key={`plus-${step.seconds}`}
                                                    label={`+${step.label}`}
                                                    title={`Add ${step.title}`}
                                                    onClick={() =>
                                                        stopwatch.adjust(
                                                            step.seconds * 1000,
                                                        )
                                                    }
                                                />
                                            ))}
                                        </div>
                                    </div>
                                    <div className="flex flex-wrap justify-center gap-2">
                                        {stopwatch.running ? (
                                            <button
                                                type="button"
                                                onClick={stopwatch.pause}
                                                className="inline-flex h-10 items-center justify-center rounded-full bg-[var(--tl-highlight)] px-5 text-sm font-semibold text-[var(--tl-text)] hover:bg-[var(--tl-primary)]"
                                            >
                                                Pause
                                            </button>
                                        ) : (
                                            <button
                                                type="button"
                                                onClick={stopwatch.start}
                                                className="inline-flex h-10 items-center justify-center rounded-full bg-[var(--tl-primary)] px-5 text-sm font-semibold text-[var(--tl-text)] hover:bg-[#d4b4d4]"
                                            >
                                                {stopwatch.minute === 0 &&
                                                stopwatch.second === 0
                                                    ? 'Start'
                                                    : 'Resume'}
                                            </button>
                                        )}
                                    </div>
                                </div>
                            )}
                            <div className="mt-8 px-6 pb-6">
                                <section className="rounded-2xl border border-white/10 bg-[var(--tl-bg)] p-5">
                                    <h2 className="text-sm font-medium tracking-wide text-[var(--tl-primary)] uppercase">
                                        Match events
                                    </h2>
                                    {events.length === 0 ? (
                                        <p className="mt-4 text-sm text-[var(--tl-faded)]">
                                            No match events yet.
                                        </p>
                                    ) : (
                                        <ul className="mt-4 divide-y divide-white/10">
                                            {events.map((item) => (
                                                <li
                                                    key={item.id}
                                                    className="flex items-center justify-between gap-3 py-3"
                                                >
                                                    <span>
                                                        <span className="mr-3 tabular-nums text-[var(--tl-faded)]">
                                                            {clock(item.minute, item.second)}
                                                        </span>
                                                        {eventLabel(item)}
                                                        {item.player_name && (
                                                            <span className="ml-2 text-sm text-[var(--tl-faded)]">
                                                                {item.player_name}
                                                            </span>
                                                        )}                                                    </span>
                                                    {canEdit && (
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                removeEvent(item.id)
                                                            }
                                                            className="h-9 rounded-full border border-red-300/40 px-4 text-sm text-red-200"
                                                        >
                                                            Remove
                                                        </button>
                                                    )}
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

// The flag can only be caught once this much game time has passed. Keep in
// sync with FLAG_CATCH_MINUTE in TournamentsController.
const flagCatchMinute = 20;

const eventButtons: {
    type: GameEvent['type'];
    card: 'yellow' | 'red' | 'blue' | null;
    label: string;
    className: string;
}[] = [
    {
        type: 'goal',
        card: null,
        label: 'Goal',
        className:
            'bg-[var(--tl-primary)] font-semibold text-[var(--tl-text)] hover:bg-[#d4b4d4]',
    },
    {
        type: 'card',
        card: 'yellow',
        label: 'Yellow card',
        className:
            'border border-yellow-300/50 text-yellow-200 hover:bg-yellow-300/10',
    },
    {
        type: 'card',
        card: 'red',
        label: 'Red card',
        className: 'border border-red-300/50 text-red-200 hover:bg-red-300/10',
    },
    {
        type: 'card',
        card: 'blue',
        label: 'Blue card',
        className:
            'border border-sky-300/50 text-sky-200 hover:bg-sky-300/10',
    },
    {
        type: 'timeout',
        card: null,
        label: 'Timeout',
        className:
            'border border-white/15 text-[var(--tl-faded)] hover:text-white',
    },
    {
        type: 'flag_catch',
        card: null,
        label: 'Flag catch',
        className:
            'border border-[var(--tl-primary)] text-[var(--tl-primary)] hover:bg-[var(--tl-highlight)]',
    },
];

function TeamEventButtons({
    side,
    players,
    playerId,
    onPlayerChange,
    onRecord,
    saving,
    confirmingFlag,
    flagCatchAvailable,
}: {
    side: GameSide;
    players: Player[];
    playerId: string;
    onPlayerChange: (value: string) => void;
    onRecord: (type: GameEvent['type'], card: 'yellow' | 'red' | 'blue' | null) => void;
    saving: string | null;
    confirmingFlag: boolean;
    flagCatchAvailable: boolean;
}) {
    return (
        <div className="mt-2 flex w-full max-w-xs flex-col gap-2">
            <select
                value={playerId}
                onChange={(event) => onPlayerChange(event.target.value)}
                aria-label={`${side.name} player`}
                className={`${fieldClass} w-full`}
            >
                <option value="">No player</option>
                {players.map((player) => (
                    <option key={player.id} value={player.id}>
                        {player.name}
                    </option>
                ))}
            </select>
            <div className="grid grid-cols-2 gap-2">
                {eventButtons
                    .filter(
                        (button) =>
                            button.type !== 'flag_catch' || flagCatchAvailable,
                    )
                    .map((button) => {
                    const key = `${side.id}-${button.type}-${button.card ?? ''}`;
                    const confirming =
                        button.type === 'flag_catch' && confirmingFlag;

                    return (
                        <button
                            key={key}
                            type="button"
                            onClick={() => onRecord(button.type, button.card)}
                            disabled={saving !== null}
                            className={`inline-flex min-h-10 items-center justify-center gap-2 rounded-full px-3 py-2 text-sm disabled:opacity-50 ${
                                button.type === 'goal' ||
                                button.type === 'flag_catch'
                                    ? 'col-span-2'
                                    : ''
                            } ${
                                confirming
                                    ? 'bg-[var(--tl-primary)] font-semibold text-[var(--tl-text)]'
                                    : button.className
                            }`}
                        >
                            {saving === key && <Spinner />}
                            {confirming
                                ? 'Confirm — ends game'
                                : button.label}
                        </button>
                    );
                })}
            </div>
        </div>
    );
}

// Increments for nudging the match clock, smallest first.
const clockSteps = [
    { seconds: 1, label: '1s', title: '1 second' },
    { seconds: 10, label: '10s', title: '10 seconds' },
    { seconds: 60, label: '1m', title: '1 minute' },
];

function ClockStepButton({
    label,
    title,
    onClick,
}: {
    label: string;
    title: string;
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            title={title}
            aria-label={title}
            className="inline-flex h-9 min-w-11 items-center justify-center rounded-full border border-white/15 px-2.5 text-xs font-medium tabular-nums text-[var(--tl-faded)] hover:border-[var(--tl-primary)] hover:text-white"
        >
            {label}
        </button>
    );
}

function ClubMark({ logo, name }: { logo: string | null; name: string }) {
    if (logo) {
        return (
            <img
                src={logo}
                alt=""
                className="size-16 rounded-2xl object-contain"
            />
        );
    }

    return (
        <div className="grid size-16 place-items-center rounded-2xl bg-white/10 text-lg font-semibold">
            {name.slice(0, 1)}
        </div>
    );
}
