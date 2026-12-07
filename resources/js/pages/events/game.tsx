import { Head, Link } from '@inertiajs/react';
import { Pencil, Trash2 } from 'lucide-react';
import { Fragment, useEffect, useRef, useState } from 'react';
import type { CSSProperties, FormEvent } from 'react';
import { ApiError, api } from '@/api/client';
import { AppHeader } from '@/components/app-header';
import {
    clockMs,
    maxClockMs,
    runMs,
    useGameUpdates,
    useNow,
} from '@/components/game-clock';
import type { GameClockState } from '@/components/game-clock';
import { GameOfficials } from '@/components/game-officials';
import { Spinner } from '@/components/ui/spinner';
import {
    cancelledCards,
    cardSecondsLeft,
    releaseNoticeSeconds,
    runningTimeout,
    timeoutWarningSeconds,
} from '@/lib/card-timers';
import { flagMark } from '@/lib/flag-catch';
import { releasePrompt } from '@/lib/release-prompts';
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
    // The roster player's name, or one typed in for a player not on the roster.
    player_name: string | null;
    shirt_number: number | null;
    // Why a card was given; null on everything else.
    reason: string | null;
    // Run time (seconds the clock had actually run) when it was recorded, and when a
    // scorer released the carded player early.
    run_second: number;
    released_second: number | null;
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
        .reduce(
            (total, gameEvent) =>
                total + (gameEventPoints[gameEvent.type] ?? 0),
            0,
        );
}

function playerLabel(shirtNumber: number | null, name: string | null): string {
    return [shirtNumber !== null && `#${shirtNumber}`, name]
        .filter(Boolean)
        .join(' ');
}

const cardColours = {
    yellow: {
        label: 'Yellow',
        className: 'border-yellow-300/50 text-yellow-200',
    },
    red: { label: 'Red', className: 'border-red-300/50 text-red-200' },
    blue: { label: 'Blue', className: 'border-sky-300/50 text-sky-200' },
};

function clock(minute: number, second: number): string {
    return `${minute}:${String(second).padStart(2, '0')}`;
}

/** The game clock, kept on the server so the event page and board can show it. */
function useStopwatch(url: string, onError: (message: string) => void) {
    const [anchor, setAnchor] = useState({
        clock: { elapsed: 0, running: false, run: 0 } as GameClockState,
        since: 0,
    });
    // Handlers read the latest clock even from a stale render (e.g. after an await).
    const latest = useRef(anchor);
    // One save in flight at a time; clicks made meanwhile are sent together after it.
    const saving = useRef(false);
    const unsaved = useRef(false);
    const now = useNow(anchor.clock.running);
    const totalSeconds = Math.floor(
        clockMs(anchor.clock, anchor.since, now) / 1000,
    );

    function show(clock: GameClockState) {
        latest.current = { clock, since: Date.now() };
        setAnchor(latest.current);
    }

    // Server copies that arrive mid-save are older than the screen, so showing them makes the clock jump back.
    function load(clock: GameClockState) {
        if (!saving.current) {
            show(clock);
        }
    }

    async function send() {
        if (saving.current) {
            unsaved.current = true;

            return;
        }

        saving.current = true;

        do {
            unsaved.current = false;
            const { clock, since } = latest.current;

            try {
                // Elapsed as of sending, so a queued save doesn't lose the time it waited.
                await api(url, {
                    method: 'PUT',
                    body: {
                        running: clock.running,
                        elapsed: clockMs(clock, since, Date.now()),
                    },
                });
            } catch {
                onError('The clock could not be saved. Please try again.');
            }
        } while (unsaved.current);

        saving.current = false;
    }

    function save(running: boolean, deltaMs = 0) {
        const { clock, since } = latest.current;
        show({
            running,
            elapsed: Math.max(
                0,
                Math.min(
                    maxClockMs,
                    clockMs(clock, since, Date.now()) + deltaMs,
                ),
            ),
            // Nudges move the game time only; the run carries on untouched.
            run: runMs(clock, since, Date.now()),
        });
        send();
    }

    return {
        running: anchor.clock.running,
        minute: Math.floor(totalSeconds / 60),
        second: totalSeconds % 60,
        // Seconds the clock has actually run; card timers count against this.
        runSeconds: Math.floor(runMs(anchor.clock, anchor.since, now) / 1000),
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
    shirt_number: number | null;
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
    // Timeouts each team gets per game at this event.
    const [timeoutsPerTeam, setTimeoutsPerTeam] = useState(1);
    const [game, setGame] = useState<Game | null>(null);
    const [gameEvents, setGameEvents] = useState<GameEvent[]>([]);
    const [players, setPlayers] = useState<Player[]>([]);
    const [canEdit, setCanEdit] = useState(false);
    const [canClaim, setCanClaim] = useState(false);
    // Admins only: the game's code, and who holds the game (null while it's free).
    const [timekeeper, setTimekeeper] = useState<{
        code: string;
        name: string | null;
    } | null>(null);
    const [code, setCode] = useState('');
    const [codeError, setCodeError] = useState<string | null>(null);
    const [targetScore, setTargetScore] = useState<number | null>(null);
    const [saving, setSaving] = useState<string | null>(null);
    const [pageError, setPageError] = useState<string | null>(null);
    const [playerFor, setPlayerFor] = useState<Record<number, string>>({});
    // A flag catch or timeout waiting for its second press, as "teamId-type". It waits
    // until answered; a timeout's is also dropped when play resumes.
    const [confirming, setConfirming] = useState<string | null>(null);
    // Ticks while a timeout runs; real time, as the game clock is paused through it.
    const [now, setNow] = useState(() => Date.now());
    // Reminders the timekeeper has dismissed: a release prompt's text, or "timeout-<id>".
    const [dismissed, setDismissed] = useState<string[]>([]);
    const [editing, setEditing] = useState<number | null>(null);
    const [tab, setTab] = useState<'game' | 'officials'>('game');
    const stopwatch = useStopwatch(
        `/api/events/${eventId}/games/${gameId}/clock`,
        setPageError,
    );

    useEffect(() => {
        if (runningTimeout(gameEvents, Date.now()) === null) {
            return;
        }

        const timer = window.setInterval(() => {
            setNow(Date.now());

            if (runningTimeout(gameEvents, Date.now()) === null) {
                window.clearInterval(timer);
            }
        }, 250);

        return () => window.clearInterval(timer);
    }, [gameEvents]);

    function loadGame() {
        return api<{
            event: { id: number; name: string; timeouts: number };
            game: Game;
            targetScore: number | null;
            canEdit: boolean;
            canClaim: boolean;
            timekeeper: { code: string; name: string | null } | null;
            gameEvents: GameEvent[];
            players: Player[];
        }>(`/api/events/${eventId}/games/${gameId}`).then((data) => {
            setEventName(data.event.name);
            setTimeoutsPerTeam(data.event.timeouts);
            setGame(data.game);
            stopwatch.load(data.game.clock);
            setTargetScore(data.targetScore);
            setCanEdit(data.canEdit);
            setCanClaim(data.canClaim);
            setTimekeeper(data.timekeeper);
            setGameEvents(data.gameEvents);
            setPlayers(data.players);

            return data;
        });
    }

    // Reload on any change from any scorer's screen (including this one's echo):
    // the update carries the clock but not the event list the score is counted from.
    useGameUpdates(`events.${eventId}`, (update) => {
        if (update.game_id === gameId) {
            loadGame();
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
        if (
            (type === 'flag_catch' || type === 'timeout') &&
            confirming !== `${teamId}-${type}`
        ) {
            setConfirming(`${teamId}-${type}`);

            return;
        }

        // Only the confirmation just answered goes; another one still waiting stays.
        setConfirming((current) =>
            current === `${teamId}-${type}` ? null : current,
        );
        setPageError(null);
        setSaving(`${teamId}-${type}-${card ?? ''}`);

        try {
            const created = await api<GameEvent>(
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

            // Open the new card straight away so the scorer can note the reason.
            if (type === 'card') {
                setEditing(created.id);
            }
        } catch (error) {
            setPageError(
                error instanceof ApiError &&
                    Object.keys(error.errors).length > 0
                    ? Object.values(error.errors).join(' ')
                    : 'That event could not be saved. Please try again.',
            );
        } finally {
            setSaving(null);
        }
    }

    async function releaseCard(card: GameEvent) {
        // Ended on screen at once; the save follows and the server stamps its own run time.
        setGameEvents((current) =>
            current.map((item) =>
                item.id === card.id
                    ? { ...item, released_second: stopwatch.runSeconds }
                    : item,
            ),
        );

        try {
            await api(
                `/api/events/${eventId}/games/${gameId}/events/${card.id}/release`,
                { method: 'POST' },
            );
        } catch {
            setPageError('The release could not be saved. Please try again.');
            // Put the timer back as the server has it.
            loadGame();
        }
    }

    async function claimGame(event: FormEvent) {
        event.preventDefault();
        setCodeError(null);

        try {
            await api(`/api/events/${eventId}/games/${gameId}/timekeeper`, {
                method: 'POST',
                body: { code },
            });
            setCode('');
            await loadGame();
        } catch (error) {
            setCodeError(
                error instanceof ApiError && error.status === 429
                    ? 'Too many tries. Wait a minute and try again.'
                    : error instanceof ApiError && error.errors.code
                      ? error.errors.code
                      : 'That code could not be checked. Please try again.',
            );
            // Someone else may have taken the game meanwhile; that hides the box.
            loadGame();
        }
    }

    async function unlockGame() {
        await api(`/api/events/${eventId}/games/${gameId}/timekeeper`, {
            method: 'DELETE',
        });
        await loadGame();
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
                    setPlayerFor((current) => ({
                        ...current,
                        [side.id]: value,
                    }))
                }
                onRecord={(type, card) => recordGameEvent(side.id, type, card)}
                onCancel={() => setConfirming(null)}
                saving={saving}
                confirming={
                    confirming?.startsWith(`${side.id}-`)
                        ? confirming.slice(`${side.id}-`.length)
                        : null
                }
                flagCatchAvailable={
                    stopwatch.minute >= flagCatchMinute &&
                    !gameEvents.some((item) => item.type === 'flag_catch')
                }
                timeoutsLeft={
                    timeoutsPerTeam -
                    gameEvents.filter(
                        (item) =>
                            item.type === 'timeout' && item.team_id === side.id,
                    ).length
                }
            />
        );
    }

    // Card timers use run time, so taking time off the game clock can't bring a card back.
    const runSeconds = stopwatch.runSeconds;
    const endedByScore = cancelledCards(
        gameEvents,
        (item) => (gameEventPoints[item.type as GameEvent['type']] ?? 0) > 0,
    );
    const cardTimers = gameEvents
        .filter((item) => item.type === 'card')
        .map((card) => {
            const endedAt = endedByScore.get(card.id);

            return {
                card,
                // Frozen at the moment the score ended it.
                left: cardSecondsLeft(card, endedAt ?? runSeconds),
                released: endedAt !== undefined,
                shown:
                    endedAt === undefined
                        ? card.released_second === null &&
                          cardSecondsLeft(card, runSeconds) > 0
                        : runSeconds - endedAt < releaseNoticeSeconds,
            };
        })
        .filter(({ shown }) => shown);

    function teamCardTimers(side: GameSide) {
        const timers = cardTimers.filter(
            ({ card }) => card.team_id === side.id,
        );

        if (timers.length === 0) {
            return null;
        }

        return (
            <ul
                aria-label={`${side.name} card timers`}
                className="mx-auto flex w-full max-w-xs flex-col gap-2"
            >
                <li className="text-center text-xs font-medium tracking-wide text-[var(--tl-faded)] uppercase">
                    {side.name}
                </li>
                {timers.map(({ card, left, released }) => (
                    <li
                        key={card.id}
                        className={`rounded-2xl border px-3 py-1.5 text-sm ${cardColours[card.card ?? 'yellow'].className}`}
                    >
                        <span
                            className={`flex items-center justify-between gap-2 ${released ? 'line-through opacity-60' : ''}`}
                        >
                            {cardColours[card.card ?? 'yellow'].label}
                            <span className="min-w-0 truncate text-[var(--tl-faded)]">
                                {playerLabel(
                                    card.shirt_number,
                                    card.player_name,
                                )}
                            </span>
                            <span className="font-semibold tabular-nums">
                                {clock(Math.floor(left / 60), left % 60)}
                            </span>
                            {recording && !released && (
                                <button
                                    type="button"
                                    onClick={() => releaseCard(card)}
                                    aria-label={`Release ${playerLabel(card.shirt_number, card.player_name) || 'the player'} now`}
                                    className="rounded-full border border-current px-2 text-xs font-semibold hover:bg-white/10"
                                >
                                    Release
                                </button>
                            )}
                        </span>
                        {released && (
                            <span
                                role="status"
                                className="mt-1 block font-semibold text-[var(--tl-text)]"
                            >
                                Release{' '}
                                {playerLabel(
                                    card.shirt_number,
                                    card.player_name,
                                ) || 'the player'}
                            </span>
                        )}
                    </li>
                ))}
            </ul>
        );
    }

    const timeout = runningTimeout(gameEvents, now);

    // Removed events aren't in the list, so this is the catch that counts.
    const flagCatchTeamId = gameEvents.find(
        (item) => item.type === 'flag_catch',
    )?.team_id;

    // Release and handicap calls, for the timekeeper only; none once the flag is caught.
    const due =
        recording && flagCatchTeamId === undefined
            ? releasePrompt(stopwatch.minute * 60 + stopwatch.second)
            : null;
    const prompt = due !== null && !dismissed.includes(due) ? due : null;
    const timeoutReminder =
        timeout !== null &&
        canEdit &&
        timeout.left <= timeoutWarningSeconds &&
        !dismissed.includes(`timeout-${timeout.timeout.id}`);
    const dismiss = (key: string) =>
        setDismissed((current) => [...current, key]);

    return (
        <>
            <Head
                title={
                    game ? `${game.team_a.name} v ${game.team_b.name}` : 'Game'
                }
            />
            <div
                className="min-h-screen bg-[var(--tl-bg)] text-[var(--tl-text)]"
                style={themeStyle}
            >
                <AppHeader />
                <main className="mx-auto max-w-6xl px-5 py-12">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <Link
                            href={eventShow(eventId)}
                            className="text-sm text-[var(--tl-primary)] hover:text-white"
                        >
                            {eventName}
                        </Link>
                        {timekeeper && (
                            <p className="flex flex-wrap items-center gap-2 text-xs text-[var(--tl-faded)]">
                                <span>
                                    Code{' '}
                                    <span className="font-mono font-semibold tracking-widest text-[var(--tl-text)]">
                                        {timekeeper.code}
                                    </span>
                                </span>
                                {timekeeper.name && (
                                    <>
                                        <span className="text-[var(--tl-dark)]">
                                            ·
                                        </span>
                                        <span>
                                            Timekept by {timekeeper.name}
                                        </span>
                                        <button
                                            type="button"
                                            onClick={unlockGame}
                                            className="h-7 rounded-full border border-white/15 px-3 hover:text-white"
                                        >
                                            Unlock
                                        </button>
                                    </>
                                )}
                            </p>
                        )}
                    </div>
                    <div className="mt-8 flex gap-2" role="tablist">
                        <button
                            type="button"
                            role="tab"
                            aria-selected={tab === 'game'}
                            onClick={() => setTab('game')}
                            className={
                                tab === 'game'
                                    ? 'h-10 rounded-full bg-[var(--tl-primary)] px-5 text-sm font-semibold text-[var(--tl-text)]'
                                    : 'h-10 rounded-full border border-white/15 px-5 text-sm text-[var(--tl-faded)] hover:text-white'
                            }
                        >
                            Game
                        </button>
                        <button
                            type="button"
                            role="tab"
                            aria-selected={tab === 'officials'}
                            onClick={() => setTab('officials')}
                            className={
                                tab === 'officials'
                                    ? 'h-10 rounded-full bg-[var(--tl-primary)] px-5 text-sm font-semibold text-[var(--tl-text)]'
                                    : 'h-10 rounded-full border border-white/15 px-5 text-sm text-[var(--tl-faded)] hover:text-white'
                            }
                        >
                            Officials
                        </button>
                    </div>
                    {tab === 'officials' && (
                        <GameOfficials eventId={eventId} gameId={gameId} />
                    )}
                    {game && tab === 'game' && (
                        <section className="mt-6 overflow-hidden rounded-3xl border border-white/10 bg-[var(--tl-secondary)]">
                            <div className="flex items-start justify-between gap-3 px-6 pt-6">
                                <div className="flex min-w-0 flex-1 flex-col items-center gap-2 text-center">
                                    <ClubMark
                                        logo={game.team_a.club_logo}
                                        name={
                                            game.team_a.club_name ??
                                            game.team_a.name
                                        }
                                    />
                                    <p className="text-lg font-semibold">
                                        {game.team_a.name}
                                    </p>
                                    {teamControls(game.team_a)}
                                </div>
                                <div className="shrink-0 pt-4 text-center">
                                    <p className="text-4xl font-semibold tracking-tight">
                                        {teamScore(gameEvents, game.team_a.id)}
                                        {flagMark(
                                            game.team_a.id,
                                            flagCatchTeamId,
                                        )}
                                        <span className="mx-2 text-[var(--tl-dark)]">
                                            –
                                        </span>
                                        {teamScore(gameEvents, game.team_b.id)}
                                        {flagMark(
                                            game.team_b.id,
                                            flagCatchTeamId,
                                        )}
                                    </p>
                                    {/* Scorers get the full clock with controls further down. */}
                                    {!recording && game.started && (
                                        <p
                                            className={`mt-1 text-lg font-semibold tabular-nums ${stopwatch.running ? 'text-[var(--tl-primary)]' : 'text-[var(--tl-faded)]'}`}
                                        >
                                            {clock(
                                                stopwatch.minute,
                                                stopwatch.second,
                                            )}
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
                                        name={
                                            game.team_b.club_name ??
                                            game.team_b.name
                                        }
                                    />
                                    <p className="text-lg font-semibold">
                                        {game.team_b.name}
                                    </p>
                                    {teamControls(game.team_b)}
                                </div>
                            </div>
                            <p className="mt-4 text-center text-sm text-[var(--tl-faded)]">
                                {formatDate(date)}
                                <span className="mx-2 text-[var(--tl-dark)]">
                                    ·
                                </span>
                                {time}
                                {game.finished && (
                                    <span className="mx-2 text-[var(--tl-dark)]">
                                        ·
                                    </span>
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
                            {canClaim && (
                                <form
                                    onSubmit={claimGame}
                                    className="mt-6 flex flex-col items-center gap-2"
                                >
                                    <label
                                        htmlFor="timekeeper-code"
                                        className="text-sm text-[var(--tl-faded)]"
                                    >
                                        Enter the timekeeper code
                                    </label>
                                    <div className="flex gap-2">
                                        <input
                                            id="timekeeper-code"
                                            value={code}
                                            onChange={(e) =>
                                                setCode(e.target.value)
                                            }
                                            autoComplete="off"
                                            autoCapitalize="characters"
                                            className={`${fieldClass} w-32 text-center font-mono tracking-widest uppercase`}
                                        />
                                        <button
                                            type="submit"
                                            disabled={code.trim() === ''}
                                            className="inline-flex h-10 items-center justify-center rounded-full bg-[var(--tl-primary)] px-5 text-sm font-semibold text-[var(--tl-text)] hover:bg-[#d4b4d4] disabled:opacity-50"
                                        >
                                            Timekeep
                                        </button>
                                    </div>
                                    {codeError && (
                                        <p
                                            role="alert"
                                            className="text-sm text-red-200"
                                        >
                                            {codeError}
                                        </p>
                                    )}
                                </form>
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
                                                                -step.seconds *
                                                                    1000,
                                                            )
                                                        }
                                                    />
                                                ))}
                                        </div>
                                        <p
                                            className={`min-w-[6ch] text-center text-5xl font-semibold tracking-tight tabular-nums ${stopwatch.running ? 'text-[var(--tl-text)]' : 'text-[var(--tl-faded)]'}`}
                                            aria-live="off"
                                            aria-label="Match clock"
                                        >
                                            {clock(
                                                stopwatch.minute,
                                                stopwatch.second,
                                            )}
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
                                                onClick={() => {
                                                    setConfirming((current) =>
                                                        current?.endsWith(
                                                            '-timeout',
                                                        )
                                                            ? null
                                                            : current,
                                                    );
                                                    stopwatch.start();
                                                }}
                                                // Play waits for the timeout's minute to run out.
                                                disabled={timeout !== null}
                                                className="inline-flex h-10 items-center justify-center rounded-full bg-[var(--tl-primary)] px-5 text-sm font-semibold text-[var(--tl-text)] hover:bg-[#d4b4d4] disabled:opacity-50"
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
                            {prompt && (
                                <div
                                    role="alert"
                                    className="mx-6 mt-6 flex items-center justify-between gap-3 rounded-2xl bg-[var(--tl-primary)] px-4 py-3 text-lg font-semibold text-[var(--tl-text)]"
                                >
                                    {prompt}
                                    <DismissButton
                                        onClick={() => dismiss(prompt)}
                                    />
                                </div>
                            )}
                            {timeout && (
                                <div className="mx-6 mt-6 rounded-2xl border border-white/15 bg-[var(--tl-highlight)] px-4 py-3 text-center">
                                    <p className="text-xs font-medium tracking-wide text-[var(--tl-faded)] uppercase">
                                        Timeout · {timeout.timeout.team_name}
                                    </p>
                                    <p className="text-3xl font-semibold tabular-nums">
                                        {clock(
                                            Math.floor(timeout.left / 60),
                                            timeout.left % 60,
                                        )}
                                    </p>
                                    {timeoutReminder && (
                                        <div
                                            role="alert"
                                            className="mt-1 flex items-center justify-between gap-3 text-left font-semibold text-[var(--tl-primary)]"
                                        >
                                            <span>
                                                Tell the head referee:{' '}
                                                {timeoutWarningSeconds} seconds
                                                left
                                            </span>
                                            <DismissButton
                                                onClick={() =>
                                                    dismiss(
                                                        `timeout-${timeout.timeout.id}`,
                                                    )
                                                }
                                            />
                                        </div>
                                    )}
                                    {recording && (
                                        <button
                                            type="button"
                                            // Removing it gives the team its timeout back.
                                            onClick={() =>
                                                removeGameEvent(
                                                    timeout.timeout.id,
                                                )
                                            }
                                            className="mt-2 h-9 rounded-full border border-white/15 px-4 text-sm text-[var(--tl-faded)] hover:text-white"
                                        >
                                            Cancel timeout
                                        </button>
                                    )}
                                </div>
                            )}
                            {cardTimers.length > 0 && (
                                // One column per team, lined up under the teams above.
                                <div className="mt-6 grid grid-cols-2 gap-3 px-6">
                                    <div>{teamCardTimers(game.team_a)}</div>
                                    <div>{teamCardTimers(game.team_b)}</div>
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
                                                    className="py-3"
                                                >
                                                    {editing === item.id ? (
                                                        <GameEventEditor
                                                            url={`/api/events/${eventId}/games/${gameId}/events/${item.id}`}
                                                            gameEvent={item}
                                                            players={players.filter(
                                                                (player) =>
                                                                    player.team_id ===
                                                                    item.team_id,
                                                            )}
                                                            onSaved={() => {
                                                                setEditing(
                                                                    null,
                                                                );
                                                                loadGame();
                                                            }}
                                                            onCancel={() =>
                                                                setEditing(null)
                                                            }
                                                        />
                                                    ) : (
                                                        <div className="flex items-center justify-between gap-3">
                                                            <span>
                                                                <span className="mr-3 text-[var(--tl-faded)] tabular-nums">
                                                                    {clock(
                                                                        item.minute,
                                                                        item.second,
                                                                    )}
                                                                </span>
                                                                {gameEventLabel(
                                                                    item,
                                                                )}
                                                                <span className="ml-2 text-sm text-[var(--tl-faded)]">
                                                                    {playerLabel(
                                                                        item.shirt_number,
                                                                        item.player_name,
                                                                    )}
                                                                </span>
                                                                {item.reason && (
                                                                    <span className="mt-1 block text-sm text-[var(--tl-faded)] italic">
                                                                        {
                                                                            item.reason
                                                                        }
                                                                    </span>
                                                                )}
                                                            </span>
                                                            {canEdit && (
                                                                <span className="flex shrink-0 gap-2">
                                                                    {item.type !==
                                                                        'timeout' && (
                                                                        <button
                                                                            type="button"
                                                                            onClick={() =>
                                                                                setEditing(
                                                                                    item.id,
                                                                                )
                                                                            }
                                                                            aria-label={`Edit ${gameEventLabel(item)}`}
                                                                            title="Edit player"
                                                                            className="grid size-9 place-items-center rounded-full border border-white/15 text-[var(--tl-faded)] hover:text-white"
                                                                        >
                                                                            <Pencil className="size-4" />
                                                                        </button>
                                                                    )}
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            removeGameEvent(
                                                                                item.id,
                                                                            )
                                                                        }
                                                                        aria-label={`Remove ${gameEventLabel(item)}`}
                                                                        title="Remove"
                                                                        className="grid size-9 place-items-center rounded-full border border-red-300/40 text-red-200 hover:bg-red-300/10"
                                                                    >
                                                                        <Trash2 className="size-4" />
                                                                    </button>
                                                                </span>
                                                            )}
                                                        </div>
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

function DismissButton({ onClick }: { onClick: () => void }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className="shrink-0 rounded-full border border-current px-3 py-1 text-xs font-semibold hover:bg-white/10"
        >
            Dismiss
        </button>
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
        className: 'border border-sky-300/50 text-sky-200 hover:bg-sky-300/10',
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
    onCancel,
    saving,
    confirming,
    flagCatchAvailable,
    timeoutsLeft,
}: {
    side: GameSide;
    players: Player[];
    playerId: string;
    onPlayerChange: (value: string) => void;
    // Drops a waiting confirmation without recording anything.
    onCancel: () => void;
    onRecord: (
        type: GameEvent['type'],
        card: 'yellow' | 'red' | 'blue' | null,
    ) => void;
    saving: string | null;
    // The button type waiting for its second press, if any.
    confirming: string | null;
    flagCatchAvailable: boolean;
    // The event sets how many each team gets a game; the server refuses one more too.
    timeoutsLeft: number;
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
                        {playerLabel(player.shirt_number, player.name)}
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
                        const confirmingThis = button.type === confirming;
                        const used =
                            button.type === 'timeout' && timeoutsLeft <= 0;

                        // The referee's call on a catch: both stay up until one is pressed.
                        if (button.type === 'flag_catch' && confirmingThis) {
                            return (
                                <Fragment key={key}>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            onRecord(button.type, null)
                                        }
                                        disabled={saving !== null}
                                        className="inline-flex min-h-10 items-center justify-center gap-2 rounded-full bg-[var(--tl-primary)] px-3 py-2 text-sm font-semibold text-[var(--tl-text)] disabled:opacity-50"
                                    >
                                        {saving === key && <Spinner />}
                                        Catch is good
                                    </button>
                                    <button
                                        type="button"
                                        onClick={onCancel}
                                        disabled={saving !== null}
                                        className="inline-flex min-h-10 items-center justify-center rounded-full border border-red-300/50 px-3 py-2 text-sm text-red-200 hover:bg-red-300/10 disabled:opacity-50"
                                    >
                                        Catch is no good
                                    </button>
                                </Fragment>
                            );
                        }

                        return (
                            <button
                                key={key}
                                type="button"
                                onClick={() =>
                                    onRecord(button.type, button.card)
                                }
                                disabled={saving !== null || used}
                                className={`inline-flex min-h-10 items-center justify-center gap-2 rounded-full px-3 py-2 text-sm ${
                                    // Out of timeouts fades further than the brief disable while saving.
                                    used
                                        ? 'cursor-not-allowed opacity-30'
                                        : 'disabled:opacity-50'
                                } ${
                                    button.type === 'goal' ||
                                    button.type === 'flag_catch'
                                        ? 'col-span-2'
                                        : ''
                                } ${
                                    confirmingThis
                                        ? 'bg-[var(--tl-primary)] font-semibold text-[var(--tl-text)]'
                                        : button.className
                                }`}
                            >
                                {saving === key && <Spinner />}
                                {confirmingThis
                                    ? 'Confirm — starts 1:00'
                                    : used
                                      ? 'No timeouts left'
                                      : button.type === 'timeout'
                                        ? `Timeout (${timeoutsLeft} left)`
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
            className="inline-flex h-9 min-w-11 items-center justify-center rounded-full border border-white/15 px-2.5 text-xs font-medium text-[var(--tl-faded)] tabular-nums hover:border-[var(--tl-primary)] hover:text-white"
        >
            {label}
        </button>
    );
}

/** Credit an event to a roster player, or to a shirt number and name for someone not on it. */
function GameEventEditor({
    url,
    gameEvent,
    players,
    onSaved,
    onCancel,
}: {
    url: string;
    gameEvent: GameEvent;
    players: Player[];
    onSaved: () => void;
    onCancel: () => void;
}) {
    const [playerId, setPlayerId] = useState(String(gameEvent.player_id ?? ''));
    const [shirtNumber, setShirtNumber] = useState(
        String(gameEvent.shirt_number ?? ''),
    );
    const [name, setName] = useState(
        gameEvent.player_id === null ? (gameEvent.player_name ?? '') : '',
    );
    const [reason, setReason] = useState(gameEvent.reason ?? '');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    function chooseNumber(value: string) {
        setShirtNumber(value);
        const match = players.find(
            (player) => value !== '' && String(player.shirt_number) === value,
        );

        if (match) {
            setPlayerId(String(match.id));
        } else if (
            players.find((player) => String(player.id) === playerId)
                ?.shirt_number != null
        ) {
            // The number no longer matches the chosen player's own.
            setPlayerId('');
        }
    }

    function choosePlayer(value: string) {
        setPlayerId(value);
        const number = players.find(
            (player) => String(player.id) === value,
        )?.shirt_number;

        if (number != null) {
            setShirtNumber(String(number));
        }
    }

    async function save(e: FormEvent) {
        e.preventDefault();
        setSaving(true);
        setError(null);

        try {
            await api(url, {
                method: 'PATCH',
                body: {
                    player_id: playerId,
                    shirt_number: shirtNumber,
                    player_name: playerId === '' ? name : '',
                    reason,
                },
            });
            onSaved();
        } catch (caught) {
            setError(
                caught instanceof ApiError &&
                    Object.keys(caught.errors).length > 0
                    ? Object.values(caught.errors).join(' ')
                    : 'The change could not be saved. Please try again.',
            );
            setSaving(false);
        }
    }

    return (
        <form onSubmit={save} className="flex flex-col gap-3">
            <p className="text-sm">
                <span className="mr-3 text-[var(--tl-faded)] tabular-nums">
                    {clock(gameEvent.minute, gameEvent.second)}
                </span>
                {gameEventLabel(gameEvent)}
            </p>
            <div className="flex flex-wrap gap-2">
                <input
                    type="number"
                    min={0}
                    max={99}
                    value={shirtNumber}
                    onChange={(e) => chooseNumber(e.target.value)}
                    placeholder="#"
                    aria-label="Shirt number"
                    className={`${fieldClass} w-20`}
                />
                <select
                    value={playerId}
                    onChange={(e) => choosePlayer(e.target.value)}
                    aria-label="Player"
                    className={`${fieldClass} min-w-0 flex-1`}
                >
                    <option value="">Not on the roster</option>
                    {players.map((player) => (
                        <option key={player.id} value={player.id}>
                            {playerLabel(player.shirt_number, player.name)}
                        </option>
                    ))}
                </select>
                {playerId === '' && (
                    <input
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        maxLength={255}
                        placeholder="Player name"
                        aria-label="Player name"
                        className={`${fieldClass} min-w-0 flex-1`}
                    />
                )}
            </div>
            {gameEvent.type === 'card' && (
                <textarea
                    value={reason}
                    onChange={(e) => setReason(e.target.value)}
                    maxLength={255}
                    rows={2}
                    placeholder="Reason for the card"
                    aria-label="Reason for the card"
                    className={`${fieldClass} h-auto py-2`}
                />
            )}
            {error && (
                <p role="alert" className="text-sm text-red-200">
                    {error}
                </p>
            )}
            <div className="flex gap-2">
                <button
                    type="submit"
                    disabled={saving}
                    className="inline-flex h-9 items-center justify-center gap-2 rounded-full bg-[var(--tl-primary)] px-4 text-sm font-semibold text-[var(--tl-text)] hover:bg-[#d4b4d4] disabled:opacity-50"
                >
                    {saving && <Spinner />}
                    Save
                </button>
                <button
                    type="button"
                    onClick={onCancel}
                    className="inline-flex h-9 items-center justify-center rounded-full border border-white/15 px-4 text-sm text-[var(--tl-faded)] hover:text-white"
                >
                    Cancel
                </button>
            </div>
        </form>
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
