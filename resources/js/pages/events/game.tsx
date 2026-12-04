import { Head, Link } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { CSSProperties } from 'react';
import { ApiError, api } from '@/api/client';
import { AppHeader } from '@/components/app-header';
import {
    clockMs,
    maxClockMs,
    useGameUpdates,
    useNow,
} from '@/components/game-clock';
import type { GameClockState } from '@/components/game-clock';
import { Spinner } from '@/components/ui/spinner';
import { flagMark } from '@/lib/flag-catch';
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

type GameSide = {
    id: number;
    name: string;
    club_name: string | null;
    club_logo: string | null;
};

type Game = {
    id: number;
    start_time: string;
    started: boolean;
    clock: GameClockState;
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
const gameEventPoints: Partial<Record<GameEvent['type'], number>> = {
    goal: 1,
    flag_catch: 3,
};

function teamScore(gameEvents: GameEvent[], teamId: number): number {
    return gameEvents
        .filter((gameEvent) => gameEvent.team_id === teamId)
        .reduce((total, gameEvent) => total + (gameEventPoints[gameEvent.type] ?? 0), 0);
}

function clock(minute: number, second: number): string {
    return `${minute}:${String(second).padStart(2, '0')}`;
}

/** The game clock, kept on the server so the event page and board can show it. */
function useStopwatch(url: string, onError: (message: string) => void) {
    const [anchor, setAnchor] = useState({
        clock: { elapsed: 0, running: false } as GameClockState,
        since: 0,
    });
    // Handlers read the latest clock even from a stale render (e.g. after an await).
    const latest = useRef(anchor);
    const now = useNow(anchor.clock.running);
    const totalSeconds = Math.floor(
        clockMs(anchor.clock, anchor.since, now) / 1000,
    );

    function load(clock: GameClockState) {
        latest.current = { clock, since: Date.now() };
        setAnchor(latest.current);
    }

    function save(running: boolean, deltaMs = 0) {
        const { clock, since } = latest.current;
        const next = {
            running,
            elapsed: Math.max(
                0,
                Math.min(maxClockMs, clockMs(clock, since, Date.now()) + deltaMs),
            ),
        };
        load(next);
        // shortcut: last write wins; rapid clicks could land out of order on a slow link, fine for one scorer per game.
        api(url, { method: 'PUT', body: next }).catch(() =>
            onError('The clock could not be saved. Please try again.'),
        );
    }

    return {
        running: anchor.clock.running,
        minute: Math.floor(totalSeconds / 60),
        second: totalSeconds % 60,
        load,
        start: () => {
            if (!latest.current.clock.running) {
                save(true);
            }
        },
        pause: () => {
            if (latest.current.clock.running) {
                save(false);
            }
        },
        // Shift the clock forwards or backwards, keeping it within range.
        adjust: (deltaMs: number) =>
            save(latest.current.clock.running, deltaMs),
    };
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

function gameEventLabel(gameEvent: GameEvent): string {
    const team = ` · ${gameEvent.team_name}`;

    if (gameEvent.type === 'goal') {
        return `Goal${team}`;
    }

    if (gameEvent.type === 'card') {
        const colour =
            gameEvent.card === 'red'
                ? 'Red card'
                : gameEvent.card === 'blue'
                  ? 'Blue card'
                  : 'Yellow card';

        return `${colour}${team}`;
    }

    if (gameEvent.type === 'flag_catch') {
        return `Flag catch${team}`;
    }

    return `Timeout${team}`;
}

export default function EventGame({
    eventId,
    gameId,
}: {
    eventId: number;
    gameId: number;
}) {
    const [eventName, setEventName] = useState('Event');
    const [game, setGame] = useState<Game | null>(null);
    const [gameEvents, setGameEvents] = useState<GameEvent[]>([]);
    const [players, setPlayers] = useState<Player[]>([]);
    const [canEdit, setCanEdit] = useState(false);
    const [targetScore, setTargetScore] = useState<number | null>(null);
    const [saving, setSaving] = useState<string | null>(null);
    const [pageError, setPageError] = useState<string | null>(null);
    const [playerFor, setPlayerFor] = useState<Record<number, string>>({});
    const [confirmingFlag, setConfirmingFlag] = useState<number | null>(null);
    const stopwatch = useStopwatch(
        `/api/events/${eventId}/games/${gameId}/clock`,
        setPageError,
    );

    useEffect(() => {
        if (confirmingFlag === null) {
            return;
        }

        const timer = window.setTimeout(() => setConfirmingFlag(null), 4000);

        return () => window.clearTimeout(timer);
    }, [confirmingFlag]);

    function loadGame() {
        return api<{
            event: { id: number; name: string };
            game: Game;
            targetScore: number | null;
            canEdit: boolean;
            gameEvents: GameEvent[];
            players: Player[];
        }>(`/api/events/${eventId}/games/${gameId}`).then((data) => {
            setEventName(data.event.name);
            setGame(data.game);
            stopwatch.load(data.game.clock);
            setTargetScore(data.targetScore);
            setCanEdit(data.canEdit);
            setGameEvents(data.gameEvents);
            setPlayers(data.players);

            return data;
        });
    }

    // Follow clock changes made on any scorer's screen, including this one's echo.
    useGameUpdates(eventId, (update) => {
        if (update.game_id === gameId) {
            stopwatch.load(update.clock);
            setGame((current) =>
                current ? { ...current, started: update.started } : current,
            );
        }
    });

    useEffect(() => {
        loadGame();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [eventId, gameId]);

    async function recordGameEvent(
        teamId: number,
        type: GameEvent['type'],
        card: 'yellow' | 'red' | 'blue' | null = null,
    ) {
        if (type === 'flag_catch' && confirmingFlag !== teamId) {
            setConfirmingFlag(teamId);

            return;
        }

        setConfirmingFlag(null);
        setPageError(null);
        setSaving(`${teamId}-${type}-${card ?? ''}`);

        try {
            await api(
                `/api/events/${eventId}/games/${gameId}/events`,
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
            setPlayerFor((current) => ({ ...current, [teamId]: '' }));

            // The server decides whether this event ended the game.
            if ((await loadGame()).game.finished) {
                stopwatch.pause();
            }
        } catch (error) {
            setPageError(
                error instanceof ApiError && Object.keys(error.errors).length > 0
                    ? Object.values(error.errors).join(' ')
                    : 'That event could not be saved. Please try again.',
            );
        } finally {
            setSaving(null);
        }
    }

    async function removeGameEvent(gameEventId: number) {
        await api(
            `/api/events/${eventId}/games/${gameId}/events/${gameEventId}`,
            { method: 'DELETE' },
        );
        // Removing an event can reopen the game or clear the target score.
        await loadGame();
    }

    const [date, time] = (game?.start_time ?? 'T').split('T');
    const recording = canEdit && game !== null && !game.finished;

    function teamControls(side: GameSide) {
        if (!recording) {
            return null;
        }

        return (
            <TeamGameEventButtons
                side={side}
                players={players.filter((player) => player.team_id === side.id)}
                playerId={playerFor[side.id] ?? ''}
                onPlayerChange={(value) =>
                    setPlayerFor((current) => ({ ...current, [side.id]: value }))
                }
                onRecord={(type, card) => recordGameEvent(side.id, type, card)}
                saving={saving}
                confirmingFlag={confirmingFlag === side.id}
                flagCatchAvailable={
                    stopwatch.minute >= flagCatchMinute &&
                    !gameEvents.some((item) => item.type === 'flag_catch')
                }
            />
        );
    }

    // Removed events aren't in the list, so this is the catch that counts.
    const flagCatchTeamId = gameEvents.find(
        (item) => item.type === 'flag_catch',
    )?.team_id;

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
                        href={eventShow(eventId)}
                        className="text-sm text-[var(--tl-primary)] hover:text-white"
                    >
                        {eventName}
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
                                <div className="shrink-0 pt-4 text-center">
                                    <p className="text-4xl font-semibold tracking-tight">
                                        {teamScore(gameEvents, game.team_a.id)}
                                        {flagMark(game.team_a.id, flagCatchTeamId)}
                                        <span className="mx-2 text-[var(--tl-dark)]">–</span>
                                        {teamScore(gameEvents, game.team_b.id)}
                                        {flagMark(game.team_b.id, flagCatchTeamId)}
                                    </p>
                                    {/* Scorers get the full clock with controls further down. */}
                                    {!recording && game.started && (
                                        <p
                                            className={`mt-1 text-lg font-semibold tabular-nums ${stopwatch.running ? 'text-[var(--tl-primary)]' : 'text-[var(--tl-faded)]'}`}
                                        >
                                            {clock(stopwatch.minute, stopwatch.second)}
                                        </p>
                                    )}
                                    {targetScore !== null && (
                                        <p className="mt-2 rounded-full border border-[var(--tl-primary)] px-3 py-1 text-sm text-[var(--tl-primary)]">
                                            Target score {targetScore}
                                        </p>
                                    )}
                                </div>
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
                            {pageError && (
                                <p
                                    role="alert"
                                    className="mx-6 mt-4 rounded-xl border border-red-300/40 px-4 py-2 text-center text-sm text-red-200"
                                >
                                    {pageError}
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
                                    {gameEvents.length === 0 ? (
                                        <p className="mt-4 text-sm text-[var(--tl-faded)]">
                                            No match events yet.
                                        </p>
                                    ) : (
                                        <ul className="mt-4 divide-y divide-white/10">
                                            {gameEvents.map((item) => (
                                                <li
                                                    key={item.id}
                                                    className="flex items-center justify-between gap-3 py-3"
                                                >
                                                    <span>
                                                        <span className="mr-3 tabular-nums text-[var(--tl-faded)]">
                                                            {clock(item.minute, item.second)}
                                                        </span>
                                                        {gameEventLabel(item)}
                                                        {item.player_name && (
                                                            <span className="ml-2 text-sm text-[var(--tl-faded)]">
                                                                {item.player_name}
                                                            </span>
                                                        )}                                                    </span>
                                                    {canEdit && (
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                removeGameEvent(item.id)
                                                            }
                                                            aria-label={`Remove ${gameEventLabel(item)}`}
                                                            title="Remove"
                                                            className="grid size-9 shrink-0 place-items-center rounded-full border border-red-300/40 text-red-200 hover:bg-red-300/10"
                                                        >
                                                            <Trash2 className="size-4" />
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
// sync with FLAG_CATCH_MINUTE in EventsController.
const flagCatchMinute = 20;

const gameEventButtons: {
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

function TeamGameEventButtons({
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
                onChange={(e) => onPlayerChange(e.target.value)}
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
                {gameEventButtons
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
