import { Head, Link, usePage } from '@inertiajs/react';
import {
    Check,
    ChevronDown,
    ChevronUp,
    Pause,
    Pencil,
    Play,
    Trash2,
} from 'lucide-react';
import {
    Fragment,
    useEffect,
    useEffectEvent,
    useMemo,
    useRef,
    useState,
} from 'react';
import type { FormEvent } from 'react';
import { ApiError, api, keepTrying } from '@/api/client';
import { AppHeader } from '@/components/app-header';
import { ClubMark } from '@/components/club-mark';
import { GameAnnouncer, spokenNames } from '@/components/game-announcer';
import {
    clockMs,
    runMs,
    useGameUpdates,
    useNow,
    useReloadOnConnect,
} from '@/components/game-clock';
import type { GameClockState } from '@/components/game-clock';
import { GameOfficials } from '@/components/game-officials';
import { PillButton } from '@/components/pill-button';
import { StreamLink } from '@/components/stream-link';
import type { StreamLinks } from '@/components/stream-link';
import { Tabs } from '@/components/tabs';
import {
    cancelledCards,
    cardSecondsLeft,
    releaseNoticeSeconds,
    runningTimeout,
    timeoutWarningSeconds,
} from '@/lib/card-timers';
import { formatDate } from '@/lib/dates';
import { fieldClass } from '@/lib/field-styles';
import { flagMark } from '@/lib/flag-catch';
import { releasePrompt } from '@/lib/release-prompts';
import { errorMessage } from '@/lib/save-errors';
import {
    applyChange,
    changeRequest,
    createScoring,
    emptyScoring,
    gameEventPoints,
    gameOutcome,
    heldChanges,
    teamScore,
} from '@/lib/scoring';
import type { Change, Credit, GameEvent, Held } from '@/lib/scoring';
import { show as eventShow } from '@/routes/events';

type GameSide = {
    id: number;
    name: string;
    club_name: string | null;
    club_logo: string | null;
    // What screen readers call the team; null falls back to its initials.
    shorthand_name: string | null;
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

// Kept after leaving a game's page: its queue goes on sending, and coming back must find the same one.
const openGames = new Map<string, ReturnType<typeof createScoring>>();

function scoringFor(url: string, key: string) {
    const open = openGames.get(key);

    if (open) {
        return open;
    }

    const scoring = createScoring({
        send: (change, offline) => {
            const { method, path, body } = changeRequest(change, offline);

            return api(url + path, {
                method,
                body,
                // A request stuck on a dead connection would hold up the queue.
                signal: AbortSignal.timeout(15_000),
            });
        },
        store: {
            read: () => localStorage.getItem(key),
            write: (value) => {
                try {
                    if (value === null) {
                        localStorage.removeItem(key);
                    } else {
                        localStorage.setItem(key, value);
                    }
                } catch {
                    // Storage is full or blocked: the queue still works while the page is open.
                }
            },
        },
    });

    // On the server the map would be shared between visitors.
    if (typeof window !== 'undefined') {
        openGames.set(key, scoring);
    }

    return scoring;
}

/** The game's clock and events as this device has them, with or without a signal. */
function useScoring(
    url: string,
    key: string,
    onSettled: () => void,
    onRefused: (message: string) => void,
) {
    const scoring = useMemo(() => scoringFor(url, key), [url, key]);
    const [shown, setShown] = useState(emptyScoring);
    const settled = useEffectEvent(onSettled);
    const refused = useEffectEvent(onRefused);

    useEffect(
        () =>
            scoring.connect({
                onChange: setShown,
                onSettled: () => settled(),
                onRefused: (message) => refused(message),
            }),
        [scoring],
    );

    const { clock: reading, since } = shown.clock;
    const now = useNow(reading.running);
    const totalSeconds = Math.floor(clockMs(reading, since, now) / 1000);

    return {
        ...scoring,
        ...shown,
        running: reading.running,
        minute: Math.floor(totalSeconds / 60),
        second: totalSeconds % 60,
        // Seconds the clock has actually run; card timers count against this.
        runSeconds: Math.floor(runMs(reading, since, now) / 1000),
    };
}

type Player = {
    id: number;
    name: string;
    team_id: number;
    shirt_number: number | null;
};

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
    watching = false,
}: {
    eventId: number;
    gameId: number;
    // The stream's page: the same live game under a player, with nothing to score or manage.
    watching?: boolean;
}) {
    const [eventName, setEventName] = useState('Event');
    // Timeouts each team gets per game at this event.
    const [timeoutsPerTeam, setTimeoutsPerTeam] = useState(1);
    const [loaded, setLoaded] = useState<Game | null>(null);
    const [players, setPlayers] = useState<Player[]>([]);
    const [canScore, setCanScore] = useState(false);
    const [canClaim, setCanClaim] = useState(false);
    // Admins only: the game's code, and who holds the game (null while it's free).
    const [timekeeper, setTimekeeper] = useState<{
        code: string;
        name: string | null;
    } | null>(null);
    const [code, setCode] = useState('');
    const [codeError, setCodeError] = useState<string | null>(null);
    const [loadedTarget, setLoadedTarget] = useState<number | null>(null);
    // Admins only: why this game should be checked; null for everyone else.
    const [attention, setAttention] = useState<string[] | null>(null);
    // Admins only: what a device recorded offline after the game had finished, kept out of the game.
    const [held, setHeld] = useState<Change[]>([]);
    const [lastHeld, setLastHeld] = useState(0);
    // This user's own changes were put aside like that.
    const [sentToAdmins, setSentToAdmins] = useState(false);
    // An admin is looking at the game as it would be with the held changes.
    const [reopened, setReopened] = useState(false);
    // Waiting for a second press to throw the held changes away, up to this one: any later one asks again.
    const [discarding, setDiscarding] = useState<number | null>(null);
    // The player's address; null while there's nothing to watch.
    const [stream, setStream] = useState<string | null>(null);
    // Admins only.
    const [streamLinks, setStreamLinks] = useState<StreamLinks | null>(null);
    const [pageError, setPageError] = useState<string | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [adminError, setAdminError] = useState<string | null>(null);
    // A flag catch or timeout waiting for its second press, as "teamId-type". It waits
    // until answered; a timeout's is also dropped when play resumes.
    const [confirming, setConfirming] = useState<string | null>(null);
    // Ticks while a timeout runs; real time, as the game clock is paused through it.
    const [now, setNow] = useState(() => Date.now());
    // Reminders the timekeeper has dismissed: a release prompt's text, or "timeout-<id>".
    const [dismissed, setDismissed] = useState<string[]>([]);
    const [editing, setEditing] = useState<number | null>(null);
    // Phones: the team whose name is showing over its logo, after a tap.
    const [nameShown, setNameShown] = useState<number | null>(null);

    useEffect(() => {
        if (nameShown === null) {
            return;
        }

        const timer = window.setTimeout(() => setNameShown(null), 3000);

        return () => window.clearTimeout(timer);
    }, [nameShown]);

    // A card timer waiting for its second press to release the player.
    const [releasing, setReleasing] = useState<number | null>(null);

    // An unanswered release goes back to the bin after 5 seconds.
    useEffect(() => {
        if (releasing === null) {
            return;
        }

        const timer = window.setTimeout(() => setReleasing(null), 5000);

        return () => window.clearTimeout(timer);
    }, [releasing]);
    const [tab, setTab] = useState<'game' | 'officials'>('game');
    // Phones: hide the page's surroundings (back link, code, tabs) and keep only the game.
    const [focus, setFocus] = useState(false);
    const focusHidden = focus ? 'max-md:hidden' : '';
    const userId = usePage().props.auth.user?.id;
    const url = `/api/events/${eventId}/games/${gameId}`;
    const scoring = useScoring(
        url,
        // Per user, so someone else signing in on this device doesn't send them as their own.
        `scoring-${userId ?? 'guest'}-${gameId}`,
        async () => {
            // Null when the server refuses, as for a deleted game.
            const data = await keepTrying(loadGame, () => {}).catch(() => null);

            // Someone else's goal may have ended the game before the one just sent.
            if (data?.canEdit && data.game.finished) {
                scoring.pause();
            }
        },
        setPageError,
    );
    const draft = reopened && held.length > 0;
    const gameEvents = draft
        ? held.reduce(applyChange, scoring.events)
        : scoring.events;
    const heldClock = held.findLast((change) => change.kind === 'clock')?.clock;
    const shownClock =
        draft && heldClock
            ? {
                  running: false,
                  minute: Math.floor(heldClock.elapsed / 60_000),
                  second: Math.floor(heldClock.elapsed / 1000) % 60,
                  runSeconds: Math.floor(heldClock.run / 1000),
              }
            : scoring;
    // A reopened game is only for looking at: the buttons change the real one.
    const canEdit = canScore && !draft && !watching;
    const needsChecking =
        !watching && ((attention?.length ?? 0) > 0 || held.length > 0);
    const outcome = gameOutcome(gameEvents);
    const game = loaded && {
        ...loaded,
        finished: scoring.ahead || draft ? outcome.finished : loaded.finished,
    };
    const targetScore = scoring.ahead || draft ? outcome.target : loadedTarget;
    // The last press that changed the events, to leave out the second half of a double tap.
    const pressedAt = useRef(0);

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
        const askedAt = Date.now();

        return api<{
            event: { id: number; name: string; timeouts: number };
            game: Game;
            targetScore: number | null;
            stream: string | null;
            streamLinks: StreamLinks | null;
            canEdit: boolean;
            canClaim: boolean;
            timekeeper: { code: string; name: string | null } | null;
            attention: string[] | null;
            held: Held[] | null;
            sentToAdmins: boolean;
            lastChange: number;
            gameEvents: GameEvent[];
            players: Player[];
        }>(url).then((data) => {
            // Replies can arrive in the wrong order: leave a newer one alone.
            if (
                !scoring.load(
                    data.game.clock,
                    data.gameEvents,
                    data.lastChange,
                    askedAt,
                )
            ) {
                return data;
            }

            const { team_a, team_b } = data.game;
            setEventName(data.event.name);
            setTimeoutsPerTeam(data.event.timeouts);
            setLoaded(data.game);
            setHeld(
                heldChanges(
                    data.held ?? [],
                    { [team_a.id]: team_a.name, [team_b.id]: team_b.name },
                    Date.now(),
                ),
            );
            setLastHeld(data.held?.at(-1)?.held_id ?? 0);
            setSentToAdmins(data.sentToAdmins);
            setLoadedTarget(data.targetScore);
            setStream(data.stream);
            setStreamLinks(data.streamLinks);
            setAttention(data.attention);
            setCanScore(data.canEdit);
            setCanClaim(data.canClaim);
            setTimekeeper(data.timekeeper);
            setPlayers(data.players);

            return data;
        });
    }

    const lastReload = useRef(0);

    /**
     * Loads the game again, trying until there's a signal. Never fails, so a save before it can't look
     * failed, and never asks for a page refresh: without a signal that would lose the page.
     */
    async function reload() {
        const reloadId = ++lastReload.current;

        try {
            await keepTrying(
                async () => {
                    // A newer reload has taken over, so they don't pile up while offline.
                    if (reloadId === lastReload.current) {
                        await loadGame();
                    }
                },
                () => {},
            );
        } catch {
            // Refused, as for a deleted game: what's on screen stays.
        }
    }

    // Reload on any change from any scorer's screen (including this one's echo):
    // the update carries the clock but not the event list the score is counted from.
    useGameUpdates(`events.${eventId}`, (update) => {
        if (update.game_id === gameId) {
            reload();
        }
    });

    useReloadOnConnect(reload);

    useEffect(() => {
        loadGame().catch((error: unknown) =>
            setLoadError(
                error instanceof ApiError && error.status === 404
                    ? 'This game could not be found.'
                    : 'This game could not be loaded. Please refresh the page.',
            ),
        );
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [eventId, gameId]);

    function doubleTap(): boolean {
        const now = Date.now();

        if (now - pressedAt.current < 400) {
            return true;
        }

        pressedAt.current = now;

        return false;
    }

    function recordGameEvent(
        team: GameSide,
        type: GameEvent['type'],
        card: 'yellow' | 'red' | 'blue' | null = null,
    ) {
        if (
            (type === 'flag_catch' || type === 'timeout') &&
            confirming !== `${team.id}-${type}`
        ) {
            setConfirming(`${team.id}-${type}`);

            return;
        }

        if (doubleTap()) {
            return;
        }

        // Only the confirmation just answered goes; another one still waiting stays.
        setConfirming((current) =>
            current === `${team.id}-${type}` ? null : current,
        );
        setPageError(null);

        // Play stops for a timeout, in case the clock was left running.
        if (type === 'timeout') {
            scoring.pause();
        }

        const id = scoring.record({
            type,
            team_id: team.id,
            team_name: team.name,
            card,
        });

        // Open the new event in the list straight away so the scorer can credit a
        // player (and note a card's reason). Timeouts aren't credited to anyone.
        if (type !== 'timeout') {
            setEditing(id);
        }
    }

    function removeGameEvent(id: number) {
        if (!doubleTap()) {
            setPageError(null);
            scoring.remove(id);
        }
    }

    async function claimGame(event: FormEvent) {
        event.preventDefault();
        setCodeError(null);

        try {
            await api(`${url}/timekeeper`, {
                method: 'POST',
                body: { code },
            });
            setCode('');
            // Claimed, so trying the code again would only be refused.
            setCanClaim(false);
            // Anything refused while someone else could hold the game can be sent now.
            scoring.retry();
        } catch (error) {
            setCodeError(
                error instanceof ApiError && error.status === 429
                    ? 'Too many tries. Wait a minute and try again.'
                    : error instanceof ApiError && error.errors.code
                      ? error.errors.code
                      : 'That code could not be checked. Please try again.',
            );
        }

        // Shows the scoring buttons, or hides the box if someone else has taken the game meanwhile.
        reload();
    }

    /** Something an admin pressed above the game: what went wrong is shown there too. */
    async function adminAction(action: () => Promise<unknown>) {
        setAdminError(null);

        try {
            await action();
        } catch (error) {
            setAdminError(
                errorMessage(
                    error,
                    'That did not work. Check your connection and try again.',
                ),
            );
        }
    }

    const unlockGame = () =>
        adminAction(async () => {
            await api(`${url}/timekeeper`, { method: 'DELETE' });
            reload();
        });

    const markChecked = () =>
        adminAction(async () => {
            await api(`${url}/attention`, {
                method: 'DELETE',
                body: { reasons: attention ?? [] },
            });
            // Another reason may have been added since the page was loaded.
            reload();
        });

    const reopenGame = () =>
        adminAction(async () => {
            // More may have arrived since the page was loaded.
            await loadGame();
            setDiscarding(null);
            setReopened(true);
        });

    const clearHeldChanges = () =>
        api(`${url}/attention`, {
            method: 'DELETE',
            body: { used: lastHeld, reasons: attention ?? [] },
        });

    const acceptHeldChanges = () =>
        adminAction(async () => {
            setReopened(false);

            if (!(await scoring.adopt(held, clearHeldChanges))) {
                setAdminError(
                    'Not all of these changes were saved. They are still kept, so you can reopen the game to try again or throw them away.',
                );

                return;
            }

            reload();
        });

    const discardHeldChanges = () =>
        adminAction(async () => {
            setDiscarding(null);

            if (!(await scoring.discardHeld(clearHeldChanges))) {
                setAdminError(
                    'Changes to this game are still waiting on this device: see below. Once they have been sent or thrown away, try again.',
                );

                return;
            }

            setReopened(false);
            reload();
        });

    const [date, time] = (game?.start_time ?? 'T').split('T');
    const recording = canEdit && game !== null && !game.finished;
    const startLabel =
        scoring.minute === 0 && scoring.second === 0 ? 'Start' : 'Resume';

    // Under the big clock, and (phones) in the pinned bar once that clock has scrolled away.
    const playPauseButton = (size: string) =>
        scoring.running ? (
            <button
                type="button"
                onClick={scoring.pause}
                aria-label="Pause"
                title="Pause"
                className={`grid ${size} shrink-0 place-items-center rounded-full bg-[var(--tl-highlight)] text-[var(--tl-text)] hover:bg-[var(--tl-primary)] hover:text-[var(--tl-on-primary)]`}
            >
                <Pause className="size-5 fill-current" />
            </button>
        ) : (
            <button
                type="button"
                onClick={() => {
                    setConfirming((current) =>
                        current?.endsWith('-timeout') ? null : current,
                    );
                    scoring.start();
                }}
                // Play waits for the timeout's minute to run out.
                disabled={timeout !== null}
                aria-label={startLabel}
                title={startLabel}
                className={`grid ${size} shrink-0 place-items-center rounded-full bg-[var(--tl-primary)] text-[var(--tl-on-primary)] hover:bg-[var(--tl-primary-hover)] disabled:opacity-50`}
            >
                <Play className="size-5 fill-current" />
            </button>
        );

    // Phones: the pinned bar shows a small copy of the clock, and of the card timers, only
    // once the real ones have scrolled up under it.
    const pinnedBar = useRef<HTMLDivElement>(null);
    const bigClock = useRef<HTMLParagraphElement>(null);
    const [bigClockInView, setBigClockInView] = useState(true);
    // A state ref, so the watcher below starts once the cards appear.
    const [cardsSection, setCardsSection] = useState<HTMLDivElement | null>(
        null,
    );
    const [cardsPassed, setCardsPassed] = useState(false);
    const gameLoaded = game !== null;

    useEffect(() => {
        const bar = pinnedBar.current;
        const clockShown = bigClock.current;

        if (!bar) {
            return;
        }

        let observer: IntersectionObserver | null = null;

        // The site header and the bar cover the top of the screen; the bar grows and
        // shrinks (the small clock), so measure again whenever it does.
        const watch = () => {
            observer?.disconnect();
            const covered =
                bar.offsetHeight + (parseFloat(getComputedStyle(bar).top) || 0);
            observer = new IntersectionObserver(
                (entries) => {
                    for (const entry of entries) {
                        if (entry.target === clockShown) {
                            setBigClockInView(entry.isIntersecting);
                        } else {
                            // Passed means its top has started under the bar, not still waiting further down.
                            setCardsPassed(
                                entry.boundingClientRect.top <
                                    (entry.rootBounds?.top ?? 0),
                            );
                        }
                    }
                },
                // threshold 1 fires as the cards' top edge slips under the bar.
                // shortcut: a card list taller than the visible screen never reaches ratio 1, so it pins late; add finer thresholds if that happens.
                { rootMargin: `-${covered}px 0px 0px 0px`, threshold: [0, 1] },
            );

            if (clockShown) {
                observer.observe(clockShown);
            }

            if (cardsSection) {
                observer.observe(cardsSection);
            }
        };
        const resized = new ResizeObserver(watch);
        resized.observe(bar);

        return () => {
            resized.disconnect();
            observer?.disconnect();
        };
    }, [recording, tab, cardsSection, gameLoaded, focus]);

    /**
     * A team's logo. Phones hide the team names, so tapping the logo shows the name in a
     * box over it for a few seconds.
     */
    function teamMark(side: GameSide, edge: 'left' | 'right') {
        return (
            <button
                type="button"
                onClick={() =>
                    setNameShown((current) =>
                        current === side.id ? null : side.id,
                    )
                }
                aria-label={side.name}
                className="sm:pointer-events-none"
            >
                <ClubMark
                    logo={side.club_logo}
                    name={side.club_name ?? side.name}
                />
                {nameShown === side.id && (
                    <span
                        role="status"
                        // Spans the team's half of the bar and its outer padding, out towards the screen edge, so it never covers the score.
                        className={`absolute top-1/2 z-20 -translate-y-1/2 rounded-xl border border-ink/15 bg-[var(--tl-bg)] px-3 py-1.5 text-sm font-semibold shadow-lg sm:hidden ${edge === 'left' ? 'right-0 -left-5 text-left' : 'right-[-1.25rem] left-0 text-right'}`}
                    >
                        {side.name}
                    </span>
                )}
            </button>
        );
    }

    /** A team's score; the timekeeper gets an up arrow to add a goal and a down arrow to take the last one off. */
    function teamScoreControls(side: GameSide) {
        const score = (
            <span>
                {teamScore(gameEvents, side.id)}
                {flagMark(side.id, flagCatchTeamId)}
            </span>
        );

        if (!recording) {
            return score;
        }

        const lastGoal = gameEvents
            .filter((item) => item.type === 'goal' && item.team_id === side.id)
            .reduce<GameEvent | null>(
                (latest, item) =>
                    latest === null || item.id > latest.id ? item : latest,
                null,
            );

        return (
            <span className="flex flex-col items-center">
                <button
                    type="button"
                    onClick={() => recordGameEvent(side, 'goal')}
                    aria-label={`Goal for ${side.name}`}
                    title="Goal"
                    className="grid size-10 place-items-center rounded-full text-[var(--tl-primary)] hover:bg-ink/10"
                >
                    <ChevronUp className="size-7" />
                </button>
                {score}
                <button
                    type="button"
                    onClick={() => lastGoal && removeGameEvent(lastGoal.id)}
                    // Hidden but kept in place while there's no goal to take off, so the score doesn't move.
                    disabled={lastGoal === null}
                    aria-hidden={lastGoal === null}
                    aria-label={`Remove the last goal for ${side.name}`}
                    title="Remove the last goal"
                    className={`grid size-10 place-items-center rounded-full text-[var(--tl-faded)] hover:bg-ink/10 ${lastGoal === null ? 'invisible' : ''}`}
                >
                    <ChevronDown className="size-7" />
                </button>
            </span>
        );
    }

    function teamControls(side: GameSide) {
        if (!recording) {
            return null;
        }

        return (
            <TeamGameEventButtons
                side={side}
                onRecord={(type, card) => recordGameEvent(side, type, card)}
                onCancel={() => setConfirming(null)}
                confirming={
                    confirming?.startsWith(`${side.id}-`)
                        ? confirming.slice(`${side.id}-`.length)
                        : null
                }
                flagCatchAvailable={
                    scoring.minute >= flagCatchMinute &&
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
    const runSeconds = shownClock.runSeconds;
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
        // A finished game has no time left to serve.
        .filter(({ shown }) => shown && !game?.finished);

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
                className="mx-auto flex w-full flex-col gap-2 sm:max-w-xs"
            >
                {timers.map(({ card, left, released }) => (
                    <li
                        key={card.id}
                        className={`rounded-2xl border px-3 py-1.5 text-sm ${cardColours[card.card ?? 'yellow'].className}`}
                    >
                        <span
                            className={`flex items-center justify-between gap-2 ${released ? 'line-through opacity-60' : ''}`}
                        >
                            <span className="shrink-0 sm:hidden">
                                <ClubMark
                                    logo={side.club_logo}
                                    name={side.club_name ?? side.name}
                                    size="xs"
                                />
                            </span>
                            {releasing === card.id && !released ? (
                                <span className="font-semibold">Confirm?</span>
                            ) : (
                                <>
                                    {/* Phones: just the player, in the card's colour; the type stays for
                                        screen readers, and on screen when no player is credited. */}
                                    <span
                                        className={
                                            playerLabel(
                                                card.shirt_number,
                                                card.player_name,
                                            )
                                                ? 'max-sm:sr-only'
                                                : ''
                                        }
                                    >
                                        {
                                            cardColours[card.card ?? 'yellow']
                                                .label
                                        }
                                    </span>
                                    <span className="min-w-0 truncate sm:text-[var(--tl-faded)]">
                                        {playerLabel(
                                            card.shirt_number,
                                            card.player_name,
                                        )}
                                    </span>
                                </>
                            )}
                            <span className="font-semibold tabular-nums max-sm:ml-auto">
                                {clock(Math.floor(left / 60), left % 60)}
                            </span>
                            {recording && !released && (
                                <button
                                    type="button"
                                    // First press asks; the second (on the tick) releases.
                                    onClick={() => {
                                        if (releasing === card.id) {
                                            setReleasing(null);
                                            scoring.release(card.id);
                                        } else {
                                            setReleasing(card.id);
                                        }
                                    }}
                                    aria-label={
                                        releasing === card.id
                                            ? `Confirm releasing ${playerLabel(card.shirt_number, card.player_name) || 'the player'}`
                                            : `Release ${playerLabel(card.shirt_number, card.player_name) || 'the player'} now`
                                    }
                                    title={
                                        releasing === card.id
                                            ? 'Confirm release'
                                            : 'Release now'
                                    }
                                    className="grid size-7 shrink-0 place-items-center rounded-full border border-current hover:bg-ink/10"
                                >
                                    {releasing === card.id ? (
                                        <Check className="size-3.5" />
                                    ) : (
                                        <Trash2 className="size-3.5" />
                                    )}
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
            ? releasePrompt(scoring.minute * 60 + scoring.second)
            : null;
    const prompt = due !== null && !dismissed.includes(due) ? due : null;
    const timeoutReminder =
        timeout !== null &&
        canEdit &&
        timeout.left <= timeoutWarningSeconds &&
        !dismissed.includes(`timeout-${timeout.timeout.id}`);
    const dismiss = (key: string) =>
        setDismissed((current) => [...current, key]);
    const [spokenA, spokenB] = game
        ? spokenNames(game.team_a, game.team_b)
        : ['', ''];
    const spokenName = (teamId: number) =>
        teamId === game?.team_a.id ? spokenA : spokenB;

    return (
        <>
            <Head
                title={
                    game ? `${game.team_a.name} v ${game.team_b.name}` : 'Game'
                }
            />
            <div className="min-h-screen bg-[var(--tl-bg)] text-[var(--tl-text)]">
                <GameAnnouncer
                    score={
                        game && {
                            teamA: spokenA,
                            scoreA: teamScore(gameEvents, game.team_a.id),
                            teamB: spokenB,
                            scoreB: teamScore(gameEvents, game.team_b.id),
                            finished: game.finished,
                            flagCaughtBy:
                                flagCatchTeamId === undefined
                                    ? null
                                    : spokenName(flagCatchTeamId),
                        }
                    }
                    timeout={
                        timeout && {
                            team: spokenName(timeout.timeout.team_id),
                            left: timeout.left,
                        }
                    }
                    timekeeper={canEdit}
                    releaseCall={due}
                />
                <AppHeader
                    focused={focus}
                    actions={
                        <button
                            type="button"
                            aria-pressed={focus}
                            onClick={() => {
                                setFocus(!focus);
                                setTab('game');
                            }}
                            className={
                                focus
                                    ? 'rounded-md bg-[var(--tl-primary)] px-3 py-1.5 text-sm font-semibold text-[var(--tl-on-primary)]'
                                    : 'rounded-md border border-ink/15 px-3 py-1.5 text-sm'
                            }
                        >
                            {focus ? 'Exit focus' : 'Focus'}
                        </button>
                    }
                />
                <main
                    // Phones: narrow sides always; focus mode trims the top and bottom too.
                    className={`mx-auto max-w-6xl px-5 py-12 max-md:px-[5px] ${focus ? 'max-md:py-[5px]' : ''}`}
                >
                    <div
                        className={`flex flex-wrap items-center justify-between gap-3 ${focusHidden}`}
                    >
                        <Link
                            href={eventShow(eventId)}
                            className="mr-auto text-sm text-[var(--tl-primary)] hover:text-ink"
                        >
                            {eventName}
                        </Link>
                        {(watching || stream) && (
                            <Link
                                href={`/events/${eventId}/games/${gameId}${watching ? '' : '/stream'}`}
                                className="text-sm font-semibold text-[var(--tl-primary)] hover:text-ink"
                            >
                                {watching ? 'Back to game' : 'View stream'}
                            </Link>
                        )}
                        {!watching && streamLinks && (
                            <StreamLink
                                url={url}
                                links={streamLinks}
                                onSaved={reload}
                            />
                        )}
                        {!watching && timekeeper && (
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
                                            className="h-7 rounded-full border border-ink/15 px-3 hover:text-ink"
                                        >
                                            Unlock
                                        </button>
                                    </>
                                )}
                            </p>
                        )}
                    </div>
                    {needsChecking && (
                        <section className="mt-6 rounded-2xl border border-amber-300/50 p-5">
                            <h2 className="font-semibold">
                                {draft
                                    ? 'Reopened: only admins can see this'
                                    : attention && attention.length > 0
                                      ? 'This game needs checking'
                                      : 'Scored offline after the end'}
                            </h2>
                            {draft && (
                                <p className="mt-2 text-sm" role="status">
                                    The score, clock and events below include
                                    what was sent by the device that was
                                    offline. Everyone else still sees the
                                    finished game. Throwing these changes away
                                    deletes them for good; anything already
                                    saved stays in the game.
                                </p>
                            )}
                            {/* Reopened too: using that version, or throwing it away, marks every reason listed here as checked. */}
                            <ul className="mt-2 list-disc space-y-1 pl-5 text-sm">
                                {attention?.map((reason) => (
                                    <li key={reason}>{reason}</li>
                                ))}
                            </ul>
                            <div className="mt-3 flex flex-wrap gap-2">
                                {draft && (
                                    <PillButton
                                        onClick={acceptHeldChanges}
                                        small
                                    >
                                        Use this version for everyone
                                    </PillButton>
                                )}
                                {held.length > 0 && (
                                    <PillButton
                                        onClick={
                                            draft
                                                ? () => setReopened(false)
                                                : reopenGame
                                        }
                                        variant={draft ? 'outline' : undefined}
                                        small
                                    >
                                        {draft
                                            ? 'Back to the finished game'
                                            : 'Reopen game'}
                                    </PillButton>
                                )}
                                {draft && (
                                    <PillButton
                                        onClick={() =>
                                            discarding === lastHeld
                                                ? discardHeldChanges()
                                                : setDiscarding(lastHeld)
                                        }
                                        variant="danger"
                                        small
                                    >
                                        {discarding === lastHeld
                                            ? 'Confirm: throw away'
                                            : 'Throw away'}
                                    </PillButton>
                                )}
                                {!draft &&
                                    attention &&
                                    attention.length > 0 && (
                                        <PillButton
                                            onClick={markChecked}
                                            variant="outline"
                                            small
                                        >
                                            Mark as checked
                                        </PillButton>
                                    )}
                            </div>
                        </section>
                    )}
                    {(adminError ?? (game === null && loadError)) && (
                        <p
                            role="alert"
                            className="mt-6 rounded-xl border border-red-300/40 px-4 py-2 text-center text-sm text-red-200"
                        >
                            {adminError ?? loadError}
                        </p>
                    )}
                    <Tabs
                        tabs={[
                            { name: 'game', label: 'Game' },
                            { name: 'officials', label: 'Officials' },
                        ]}
                        selected={tab}
                        onSelect={setTab}
                        className={focusHidden}
                    />
                    {watching &&
                        game &&
                        (stream ? (
                            <iframe
                                // A new link gets a new frame, so Back leaves the page rather than stepping back to the old video.
                                key={stream}
                                src={stream}
                                title={`Stream of ${game.team_a.name} v ${game.team_b.name}`}
                                allow="autoplay; encrypted-media; fullscreen; picture-in-picture"
                                // YouTube refuses to play without knowing the site.
                                referrerPolicy="strict-origin-when-cross-origin"
                                // Short enough to keep the score in view below it.
                                className={`mx-auto mt-6 aspect-video w-full max-w-[calc(45vh*16/9)] rounded-3xl max-md:rounded-xl ${focus ? 'max-md:mt-0' : ''}`}
                            />
                        ) : (
                            <p
                                role="status"
                                className="mt-6 text-center text-sm text-[var(--tl-faded)]"
                            >
                                There is no stream for this game at the moment.
                            </p>
                        ))}
                    {tab === 'officials' && (
                        <GameOfficials eventId={eventId} gameId={gameId} />
                    )}
                    {game && tab === 'game' && (
                        // overflow-clip, not hidden: hidden would stop the score bar sticking.
                        <section
                            className={`mt-6 overflow-clip rounded-3xl border border-ink/10 bg-[var(--tl-secondary)] ${focus ? 'max-md:mt-0' : ''}`}
                        >
                            {/* On phones the teams and score stay in view (below the site header) while scrolling. */}
                            <div
                                ref={pinnedBar}
                                // Sits just under the site header: shorter in focus mode (just the Exit focus button).
                                className={`sticky z-10 bg-[var(--tl-secondary)] px-6 pt-6 pb-2 sm:static ${focus ? 'top-10 max-md:py-0' : 'top-16'}`}
                            >
                                {/* Centred, so the logos sit level with the score. A finished game has no
                                    goal arrows above the score, so the logos get a little room. */}
                                <div
                                    className={`flex items-center justify-between gap-3 ${game.finished ? 'pt-[5px]' : ''}`}
                                >
                                    <div className="relative flex min-w-0 flex-1 flex-col items-center gap-2 text-center">
                                        {teamMark(game.team_a, 'left')}
                                        <p
                                            className={`text-lg font-semibold max-sm:hidden ${focusHidden}`}
                                        >
                                            {game.team_a.name}
                                        </p>
                                    </div>
                                    <div className="shrink-0 text-center">
                                        <div className="flex items-center justify-center text-4xl font-semibold tracking-tight">
                                            {teamScoreControls(game.team_a)}
                                            <span className="mx-2 text-[var(--tl-dark)]">
                                                –
                                            </span>
                                            {teamScoreControls(game.team_b)}
                                        </div>
                                    </div>
                                    <div className="relative flex min-w-0 flex-1 flex-col items-center gap-2 text-center">
                                        {teamMark(game.team_b, 'right')}
                                        <p
                                            className={`text-lg font-semibold max-sm:hidden ${focusHidden}`}
                                        >
                                            {game.team_b.name}
                                        </p>
                                    </div>
                                </div>
                                {/* Below the row, not in the score column, so they don't pull the score off centre.
                                    Scorers get the full clock further down; on phones this copy keeps the
                                    time in view once that has scrolled away. */}
                                {targetScore !== null && (
                                    <p className="mx-auto mt-2 w-fit rounded-full border border-[var(--tl-primary)] px-3 py-1 text-sm text-[var(--tl-primary)]">
                                        Target score {targetScore}
                                    </p>
                                )}
                                {(recording
                                    ? !bigClockInView
                                    : game.started) && (
                                    <div
                                        className={`mt-1 flex items-center justify-center gap-3 text-lg font-semibold tabular-nums ${recording ? 'sm:hidden' : ''} ${shownClock.running ? 'text-[var(--tl-primary)]' : 'text-[var(--tl-faded)]'}`}
                                    >
                                        {clock(
                                            shownClock.minute,
                                            shownClock.second,
                                        )}
                                        {/* The timekeeper can pause/resume without scrolling back up. */}
                                        {recording &&
                                            playPauseButton('size-11')}
                                    </div>
                                )}
                                {/* Phones: once the card timers below start under the bar, a copy hangs just below it,
                                    covering the real list as it passes. Overlaid, not in flow, so the bar's height
                                    doesn't change and it pins and unpins at the same scroll point. */}
                                {cardTimers.length > 0 &&
                                    cardsSection !== null &&
                                    cardsPassed && (
                                        <div className="absolute inset-x-0 top-full flex flex-col gap-2 bg-[var(--tl-secondary)] px-6 pt-2 pb-[5px] sm:hidden">
                                            {teamCardTimers(game.team_a)}
                                            {teamCardTimers(game.team_b)}
                                        </div>
                                    )}
                            </div>
                            {recording && (
                                <div className="flex flex-col items-center gap-3 sm:mt-6">
                                    {/* Minus steps left of the clock, plus steps right; stacked in columns on phones. */}
                                    <div className="flex items-center justify-center gap-3 sm:flex-wrap">
                                        <div className="flex flex-col-reverse gap-1.5 sm:flex-row">
                                            {clockSteps
                                                .slice()
                                                .reverse()
                                                .map((step) => (
                                                    <ClockStepButton
                                                        key={`minus-${step.seconds}`}
                                                        label={`−${step.label}`}
                                                        title={`Remove ${step.title}`}
                                                        onClick={() =>
                                                            scoring.adjust(
                                                                -step.seconds *
                                                                    1000,
                                                            )
                                                        }
                                                    />
                                                ))}
                                        </div>
                                        {/* Phones: clock with play/pause under it, between the − and + columns.
                                            Wider: the column dissolves and the button takes its own line below. */}
                                        <div className="flex flex-col items-center gap-2 sm:contents">
                                            <p
                                                className={`game-clock-box min-w-[6ch] text-center text-5xl font-semibold tracking-tight tabular-nums ${scoring.running ? 'text-[var(--tl-text)]' : 'text-[var(--tl-faded)]'}`}
                                                ref={bigClock}
                                                aria-live="off"
                                                aria-label="Match clock"
                                            >
                                                {clock(
                                                    scoring.minute,
                                                    scoring.second,
                                                )}
                                            </p>
                                            <div className="flex justify-center sm:order-last sm:basis-full">
                                                {playPauseButton('size-12')}
                                            </div>
                                        </div>
                                        <div className="flex flex-col gap-1.5 sm:flex-row">
                                            {clockSteps.map((step) => (
                                                <ClockStepButton
                                                    key={`plus-${step.seconds}`}
                                                    label={`+${step.label}`}
                                                    title={`Add ${step.title}`}
                                                    onClick={() =>
                                                        scoring.adjust(
                                                            step.seconds * 1000,
                                                        )
                                                    }
                                                />
                                            ))}
                                        </div>
                                    </div>
                                </div>
                            )}
                            {recording && (
                                // Larger text: less padding and gap around the buttons, so they get wider.
                                <div className="grid grid-cols-2 gap-3 px-6 in-[.text-scale-larger]:gap-2 in-[.text-scale-larger]:px-[5px] sm:mt-4">
                                    <div className="flex justify-center">
                                        {teamControls(game.team_a)}
                                    </div>
                                    <div className="flex justify-center">
                                        {teamControls(game.team_b)}
                                    </div>
                                </div>
                            )}
                            {/* Phones drop the kick-off date and time once the game has started, to save room. */}
                            <p
                                className={`mt-4 text-center text-sm text-[var(--tl-faded)] ${game.started && !game.finished ? 'max-sm:hidden' : ''}`}
                            >
                                {game.finished ? (
                                    'Finished'
                                ) : (
                                    <>
                                        {formatDate(date)}
                                        <span className="mx-2 text-[var(--tl-dark)]">
                                            ·
                                        </span>
                                        {time}
                                    </>
                                )}
                            </p>
                            {pageError && (
                                <p
                                    role="alert"
                                    className="mx-6 mt-4 rounded-xl border border-red-300/40 px-4 py-2 text-center text-sm text-red-200"
                                >
                                    {pageError}
                                </p>
                            )}
                            <OfflineNotice
                                waiting={scoring.waiting}
                                offline={scoring.offline}
                                refused={scoring.refused}
                                // With nothing of theirs counted, there is nothing to have counted twice.
                                added={sentToAdmins ? [] : scoring.added}
                                gameEvents={gameEvents}
                                onRetry={scoring.retry}
                                onDiscard={scoring.discard}
                                onDismissAdded={scoring.dismissAdded}
                            />
                            {sentToAdmins && (
                                <p
                                    role="status"
                                    className="mx-6 mt-4 rounded-xl border border-amber-300/50 px-4 py-3 text-center text-sm"
                                >
                                    This game was finished on another screen
                                    while you were offline. What you recorded
                                    offline was kept and sent to the event
                                    admins, who can reopen the game.
                                </p>
                            )}
                            {canClaim && !watching && (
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
                                        <PillButton
                                            type="submit"
                                            disabled={code.trim() === ''}
                                        >
                                            Timekeep
                                        </PillButton>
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
                            {/* Read out by GameAnnouncer, which also catches it before it's dismissed. */}
                            {prompt && (
                                <div className="mx-6 mt-6 flex items-center justify-between gap-3 rounded-2xl bg-[var(--tl-primary)] px-4 py-3 text-lg font-semibold text-[var(--tl-on-primary)]">
                                    {prompt}
                                    <DismissButton
                                        onClick={() => dismiss(prompt)}
                                    />
                                </div>
                            )}
                            {timeout && (
                                <div className="mx-6 mt-6 rounded-2xl border border-ink/15 bg-[var(--tl-highlight)] px-4 py-3 text-center">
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
                                        <div className="mt-1 flex items-center justify-between gap-3 text-left font-semibold text-[var(--tl-primary)]">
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
                                        <PillButton
                                            // Removing it gives the team its timeout back.
                                            onClick={() =>
                                                removeGameEvent(
                                                    timeout.timeout.id,
                                                )
                                            }
                                            variant="outline"
                                            small
                                            className="mt-2"
                                        >
                                            Cancel timeout
                                        </PillButton>
                                    )}
                                </div>
                            )}
                            {cardTimers.length > 0 && (
                                // One column per team, lined up under the teams above.
                                // Phones: one full-width list, each card marked with its club's logo.
                                <div
                                    ref={setCardsSection}
                                    className="mt-2 grid grid-cols-1 gap-2 px-6 sm:mt-6 sm:grid-cols-2 sm:gap-3"
                                >
                                    <div>{teamCardTimers(game.team_a)}</div>
                                    <div>{teamCardTimers(game.team_b)}</div>
                                </div>
                            )}
                            <div className="mt-2 px-6 pb-6 sm:mt-8">
                                <section className="rounded-2xl border border-ink/10 bg-[var(--tl-bg)] p-5">
                                    <h2 className="text-sm font-medium tracking-wide text-[var(--tl-primary)] uppercase">
                                        Match events
                                    </h2>
                                    {gameEvents.length === 0 ? (
                                        <p className="mt-4 text-sm text-[var(--tl-faded)]">
                                            No match events yet.
                                        </p>
                                    ) : (
                                        <ul className="mt-4 divide-y divide-ink/10">
                                            {/* Newest recorded first, whatever the game time on them: ids go up as they're saved. */}
                                            {gameEvents
                                                .slice()
                                                .sort((a, b) => b.id - a.id)
                                                .map((item) => (
                                                    <li
                                                        key={item.id}
                                                        className="py-3"
                                                    >
                                                        {editing === item.id ? (
                                                            <GameEventEditor
                                                                gameEvent={item}
                                                                players={players.filter(
                                                                    (player) =>
                                                                        player.team_id ===
                                                                        item.team_id,
                                                                )}
                                                                onSave={(
                                                                    credit,
                                                                ) =>
                                                                    scoring.edit(
                                                                        item.id,
                                                                        credit,
                                                                    )
                                                                }
                                                                onClose={() =>
                                                                    setEditing(
                                                                        null,
                                                                    )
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
                                                                                className="grid size-9 place-items-center rounded-full border border-ink/15 text-[var(--tl-faded)] hover:text-ink"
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

function gameEventText(item: GameEvent): string {
    return [
        clock(item.minute, item.second),
        gameEventLabel(item),
        playerLabel(item.shirt_number, item.player_name),
    ].join(' ');
}

/** A change that was refused, so whoever runs the game now can enter it by hand. */
function changeText(change: Change, gameEvents: GameEvent[]): string {
    if (change.kind === 'clock') {
        const seconds = Math.floor(change.clock.elapsed / 1000);

        return `Clock ${change.clock.running ? 'started' : 'stopped'} at ${clock(Math.floor(seconds / 60), seconds % 60)}`;
    }

    if (change.kind === 'record') {
        return gameEventText(change.event);
    }

    const changed = gameEvents.find((item) => item.id === change.id);
    const verb = { edit: 'Edited', release: 'Released', remove: 'Removed' }[
        change.kind
    ];

    return `${verb} ${changed ? gameEventText(changed) : 'an event'}`;
}

/** What the timekeeper needs to know about changes made without a signal, or while signed out. */
function OfflineNotice({
    waiting,
    offline,
    refused,
    added,
    gameEvents,
    onRetry,
    onDiscard,
    onDismissAdded,
}: {
    waiting: Change[];
    offline: boolean;
    refused: string | null;
    added: GameEvent[];
    gameEvents: GameEvent[];
    onRetry: () => void;
    onDiscard: () => void;
    onDismissAdded: () => void;
}) {
    const [discarding, setDiscarding] = useState(false);
    const box = 'mx-6 mt-4 rounded-xl border px-4 py-3 text-sm';

    return (
        <>
            {offline && refused === null && (
                <div className={`${box} border-amber-300/50 text-center`}>
                    {/* The count stays out of the status, or every press would be read out twice. */}
                    <p role="status">
                        Offline. Keep scoring, and keep this page open: your
                        changes will be sent when the signal is back.
                    </p>
                    <p className="mt-1 text-[var(--tl-faded)]">
                        {waiting.length}{' '}
                        {waiting.length === 1 ? 'change' : 'changes'} waiting
                    </p>
                </div>
            )}
            {refused !== null && (
                <div className={`${box} border-red-300/40`}>
                    <p role="alert" className="text-red-200">
                        Your latest changes were not saved. {refused}
                    </p>
                    <p className="mt-2">They are kept on this device:</p>
                    <ul className="mt-1 list-disc pl-5">
                        {waiting.map((change, index) => (
                            <li key={index}>
                                {changeText(change, gameEvents)}
                            </li>
                        ))}
                    </ul>
                    <div className="mt-3 flex gap-2">
                        <PillButton onClick={onRetry} small>
                            Try again
                        </PillButton>
                        <PillButton
                            // First press asks; the second throws them away.
                            onClick={() => {
                                if (discarding) {
                                    onDiscard();
                                }

                                setDiscarding(!discarding);
                            }}
                            variant="danger"
                            small
                        >
                            {discarding ? 'Confirm: throw away' : 'Throw away'}
                        </PillButton>
                    </div>
                </div>
            )}
            {added.length > 0 && (
                <div className={`${box} border-amber-300/50`}>
                    <div role="status">
                        <p>
                            Added from another screen while your changes were
                            waiting. If you recorded one of these too, remove
                            one of the two:
                        </p>
                        <ul className="mt-1 list-disc pl-5">
                            {added.map((item) => (
                                <li key={item.id}>{gameEventText(item)}</li>
                            ))}
                        </ul>
                    </div>
                    <div className="mt-2">
                        <DismissButton onClick={onDismissAdded} />
                    </div>
                </div>
            )}
        </>
    );
}

function DismissButton({ onClick }: { onClick: () => void }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className="shrink-0 rounded-full border border-current px-3 py-1 text-xs font-semibold hover:bg-ink/10"
        >
            Dismiss
        </button>
    );
}

// The flag can only be caught once this much game time has passed. Keep in
// sync with FLAG_CATCH_MINUTE in GamesController.
const flagCatchMinute = 20;

const gameEventButtons: {
    type: GameEvent['type'];
    card: 'yellow' | 'red' | 'blue' | null;
    label: string;
    className: string;
}[] = [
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
        className: 'border border-ink/15 text-[var(--tl-faded)] hover:text-ink',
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
    onRecord,
    onCancel,
    confirming,
    flagCatchAvailable,
    timeoutsLeft,
}: {
    side: GameSide;
    // Drops a waiting confirmation without recording anything.
    onCancel: () => void;
    onRecord: (
        type: GameEvent['type'],
        card: 'yellow' | 'red' | 'blue' | null,
    ) => void;
    // The button type waiting for its second press, if any.
    confirming: string | null;
    flagCatchAvailable: boolean;
    // The event sets how many each team gets a game; the server refuses one more too.
    timeoutsLeft: number;
}) {
    return (
        <div className="mt-2 flex w-full max-w-xs flex-col gap-2">
            {/* One per row on phones, like the goal button; pairs from tablet width up. */}
            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                {gameEventButtons
                    .filter(
                        (button) =>
                            (button.type !== 'flag_catch' ||
                                flagCatchAvailable) &&
                            // A team out of timeouts loses the button.
                            (button.type !== 'timeout' || timeoutsLeft > 0),
                    )
                    .map((button) => {
                        const key = `${side.id}-${button.type}-${button.card ?? ''}`;
                        const confirmingThis = button.type === confirming;

                        // The referee's call on a catch: both stay up until one is pressed.
                        if (button.type === 'flag_catch' && confirmingThis) {
                            return (
                                <Fragment key={key}>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            onRecord(button.type, null)
                                        }
                                        className="inline-flex min-h-10 items-center justify-center gap-2 rounded-full bg-[var(--tl-primary)] px-3 py-2 text-sm font-semibold text-[var(--tl-on-primary)]"
                                    >
                                        Catch is good
                                    </button>
                                    <button
                                        type="button"
                                        onClick={onCancel}
                                        className="inline-flex min-h-10 items-center justify-center rounded-full border border-red-300/50 px-3 py-2 text-sm text-red-200 hover:bg-red-300/10"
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
                                className={`inline-flex min-h-10 items-center justify-center gap-2 rounded-full px-3 py-2 text-sm ${
                                    button.type === 'flag_catch'
                                        ? 'sm:col-span-2'
                                        : ''
                                } ${
                                    confirmingThis
                                        ? 'bg-[var(--tl-primary)] font-semibold text-[var(--tl-on-primary)]'
                                        : button.className
                                }`}
                            >
                                {confirmingThis ? (
                                    'Confirm — starts 1:00'
                                ) : button.type === 'timeout' ? (
                                    // Phones: just "Timeout (2)".
                                    <span>
                                        Timeout ({timeoutsLeft}
                                        <span className="max-sm:hidden">
                                            {' '}
                                            left
                                        </span>
                                        )
                                    </span>
                                ) : (
                                    button.label
                                )}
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
            className="inline-flex h-9 min-w-11 items-center justify-center rounded-full border border-ink/15 px-2.5 text-xs font-medium text-[var(--tl-faded)] tabular-nums hover:border-[var(--tl-primary)] hover:text-ink"
        >
            {label}
        </button>
    );
}

/** Credit an event to a roster player, or to a shirt number and name for someone not on it. */
function GameEventEditor({
    gameEvent,
    players,
    onSave,
    onClose,
}: {
    gameEvent: GameEvent;
    players: Player[];
    onSave: (credit: Credit) => void;
    onClose: () => void;
}) {
    const [playerId, setPlayerId] = useState(String(gameEvent.player_id ?? ''));
    const [shirtNumber, setShirtNumber] = useState(
        String(gameEvent.shirt_number ?? ''),
    );
    const [name, setName] = useState(
        gameEvent.player_id === null ? (gameEvent.player_name ?? '') : '',
    );
    const [reason, setReason] = useState(gameEvent.reason ?? '');
    const chosen = (id: string) =>
        players.find((player) => String(player.id) === id);

    function chooseNumber(value: string) {
        setShirtNumber(value);
        const match = players.find(
            (player) => value !== '' && String(player.shirt_number) === value,
        );

        if (match) {
            setPlayerId(String(match.id));
        } else if (chosen(playerId)?.shirt_number != null) {
            // The number no longer matches the chosen player's own.
            setPlayerId('');
        }
    }

    function choosePlayer(value: string) {
        setPlayerId(value);
        const player = chosen(value);

        if (player?.shirt_number != null) {
            setShirtNumber(String(player.shirt_number));
        }

        // A card's player is saved as soon as they're picked; the editor stays open for the reason.
        if (gameEvent.type === 'card' && player) {
            onSave({
                player_id: player.id,
                shirt_number: player.shirt_number,
                player_name: player.name,
                // The reason as last saved; what's being typed waits for Save.
                reason: gameEvent.reason,
            });
        }
    }

    function save(e: FormEvent) {
        e.preventDefault();
        onSave({
            player_id: playerId === '' ? null : Number(playerId),
            shirt_number: shirtNumber === '' ? null : Number(shirtNumber),
            // The server uses the roster's own name; this one is for the screen, and for a player who has left it.
            player_name: chosen(playerId)?.name ?? (name.trim() || null),
            reason: gameEvent.type === 'card' ? reason.trim() || null : null,
        });
        onClose();
    }

    return (
        <form onSubmit={save} className="flex flex-col gap-3">
            <p className="text-sm">
                <span className="mr-3 text-[var(--tl-faded)] tabular-nums">
                    {clock(gameEvent.minute, gameEvent.second)}
                </span>
                {gameEventLabel(gameEvent)}
                <span className="ml-2 text-[var(--tl-faded)]">
                    {playerLabel(gameEvent.shirt_number, gameEvent.player_name)}
                </span>
            </p>
            <div className="flex flex-wrap gap-2">
                <input
                    type="number"
                    min={0}
                    max={99}
                    value={shirtNumber}
                    // Shirt numbers are two digits at most.
                    onChange={(e) => chooseNumber(e.target.value.slice(0, 2))}
                    placeholder="#"
                    aria-label="Shirt number"
                    className={`${fieldClass} w-[calc(2ch+3rem)]`}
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
                        // Its own line at the Larger text size, where the row gets cramped.
                        className={`${fieldClass} min-w-0 flex-1 in-[.text-scale-larger]:basis-full`}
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
            <div className="flex gap-2">
                <PillButton type="submit" small>
                    Save
                </PillButton>
                <PillButton onClick={onClose} variant="outline" small>
                    Cancel
                </PillButton>
            </div>
        </form>
    );
}
