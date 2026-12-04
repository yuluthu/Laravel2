import { Link } from '@inertiajs/react';
import { echo } from '@laravel/echo-react';
import type { ConnectionStatus } from 'laravel-echo';
import { useEffect, useState, useSyncExternalStore } from 'react';
import Query from '@/api/Query';
import { GameClock, newestClock, useLiveGames } from '@/components/game-clock';
import type { GameClockState } from '@/components/game-clock';
import { flagMark } from '@/lib/flag-catch';

export type BoardTeam = {
    id: number;
    name: string;
    logo: string | null;
};

export type BoardFixture = {
    // Missing in sample data, which has no game pages to link to.
    game_id?: number;
    tournament_id?: number;
    group: string;
    team_a_id: number;
    team_b_id: number;
    team_a_score: number | null;
    team_b_score: number | null;
    flag_catch_team_id?: number | null;
    when: string;
    live: boolean;
    // Null (or missing in sample data) until the game clock has been started.
    clock?: GameClockState | null;
};

export type BoardData = {
    // Null for sample data.
    tournament_id: number | null;
    tournament: string;
    polled_at: string;
    source: string;
    teams: BoardTeam[];
    fixtures: BoardFixture[];
};

type BoardProps = {
    initial?: BoardData | null;
    summary?: boolean;
    logos?: boolean;
    roster?: boolean;
    heading?: 'tournament' | 'weekend';
    className?: string;
};

export default function Board({
    initial = null,
    summary = false,
    logos = false,
    roster = false,
    heading = '',
    className = '',
}: BoardProps) {
    const { board, loadedAt, failed } = useBoardState(initial, roster);
    const connection = useConnection();
    // Sample data has no tournament; channel 0 never receives anything.
    const liveGames = useLiveGames(board?.tournament_id ?? 0);

    return (
        <div className={className}>
            {summary && (
                <dl className="mb-8 grid gap-4 sm:grid-cols-3">
                    <Stat label="Event" value={board?.tournament ?? '—'} />
                    <Stat
                        label="Teams"
                        value={String(board?.teams.length ?? 0)}
                    />
                    <Stat
                        label="Fixtures"
                        value={String(board?.fixtures.length ?? 0)}
                    />
                </dl>
            )}
            <section className="rounded-3xl border border-white/10 bg-[var(--tl-highlight)] p-5 shadow-[0_30px_80px_-40px_rgba(200,162,200,0.45)]">
                <div className="mb-4 flex items-center justify-between gap-3">
                    <div>
                        {board?.tournament ? (
                            <>
                                <p className="text-xs tracking-wide text-[var(--tl-text)]">
                                    Latest Event:
                                </p>
                                <p className="text-lg font-semibold">
                                    {board.tournament}
                                </p>
                            </>
                        ) : (
                            <h2 className="text-lg font-semibold">
                                This weekend
                            </h2>
                        )}
                    </div>
                    <div className="flex items-center gap-2">
                        <span className="rounded-full bg-[color-mix(in_srgb,var(--tl-primary)_15%,transparent)] px-3 py-1 text-xs font-medium text-[var(--tl-primary)]">
                            {statusLabel(board, failed, connection)}
                        </span>
                    </div>
                </div>
                <ul className="space-y-2">
                    {(board?.fixtures ?? []).map((fixture) => {
                        const live = fixture.game_id
                            ? liveGames[fixture.game_id]
                            : undefined;
                        const shown = newestClock(
                            fixture.clock ?? { elapsed: 0, running: false },
                            Boolean(fixture.clock),
                            loadedAt,
                            live,
                        );
                        // A live update beats the last poll only if it arrived after it.
                        const score =
                            live && live.since > loadedAt ? live : fixture;

                        return (
                            <li
                                key={`${fixture.team_a_id}-${fixture.team_b_id}-${fixture.when}`}
                                className="relative grid grid-cols-[1fr_auto_1fr] items-center gap-3 rounded-2xl bg-[var(--tl-bg)] px-4 py-3 has-[a]:hover:bg-white/5"
                            >
                                {fixture.game_id && fixture.tournament_id && (
                                    // Stretched over the whole tile so any part of it opens the game.
                                    <Link
                                        href={`/events/${fixture.tournament_id}/games/${fixture.game_id}`}
                                        aria-label={`${teamFor(board?.teams ?? [], fixture.team_a_id).name} vs ${teamFor(board?.teams ?? [], fixture.team_b_id).name}`}
                                        className="absolute inset-0 rounded-2xl"
                                    />
                                )}
                                <div>
                                    <p className="text-xs text-[var(--tl-dark)]">
                                        {fixture.group}
                                    </p>
                                    {logos ? (
                                        <p className="mt-2 flex items-center gap-3">
                                            <TeamMark
                                                team={teamFor(
                                                    board?.teams ?? [],
                                                    fixture.team_a_id,
                                                )}
                                            />
                                            <span className="text-sm text-[var(--tl-dark)]">
                                                vs
                                            </span>
                                            <TeamMark
                                                team={teamFor(
                                                    board?.teams ?? [],
                                                    fixture.team_b_id,
                                                )}
                                            />
                                        </p>
                                    ) : (
                                        <p className="font-medium">
                                            {
                                                teamFor(
                                                    board?.teams ?? [],
                                                    fixture.team_a_id,
                                                ).name
                                            }
                                            <span className="mx-2 text-[var(--tl-dark)]">
                                                vs
                                            </span>
                                            {
                                                teamFor(
                                                    board?.teams ?? [],
                                                    fixture.team_b_id,
                                                ).name
                                            }
                                        </p>
                                    )}
                                </div>
                                {/* Empty cell keeps the score on the right before kick-off. */}
                                <div className="text-center">
                                    {shown.started && (
                                        <GameClock
                                            clock={shown.clock}
                                            since={shown.since}
                                            className={`text-2xl font-semibold tracking-tight ${shown.clock.running ? 'text-[var(--tl-primary)]' : 'text-[var(--tl-faded)]'}`}
                                        />
                                    )}
                                </div>
                                <div className="text-right">
                                    <p className="font-semibold tabular-nums">
                                        {scoreLabel(fixture, score)}
                                    </p>
                                    <p
                                        className={
                                            fixture.live
                                                ? 'text-xs text-[var(--tl-primary)]'
                                                : 'text-xs text-[var(--tl-dark)]'
                                        }
                                    >
                                        {fixture.when}
                                    </p>
                                </div>
                            </li>
                        );
                    })}
                </ul>
            </section>
        </div>
    );
}

function Stat({ label, value }: { label: string; value: string }) {
    return (
        <div className="rounded-3xl border border-white/10 bg-[var(--tl-secondary)] px-5 py-4">
            <dt className="text-sm text-[var(--tl-faded)]">{label}</dt>
            <dd className="mt-1 text-2xl font-semibold">{value}</dd>
        </div>
    );
}

/** Loads the board once; after that, clocks and scores arrive over the websocket. */
function useBoardState(
    initial: BoardData | null,
    roster: boolean,
): {
    board: BoardData | null;
    loadedAt: number;
    failed: boolean;
} {
    const [board, setBoard] = useState<BoardData | null>(initial);
    // When the board data arrived; running clocks count on from here.
    const [loadedAt, setLoadedAt] = useState(() => Date.now());
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        // The welcome page already renders with board data from the server.
        if (initial) {
            return;
        }

        Query(roster ? 'board?roster=1' : 'board')
            .then((next) => {
                setBoard(next as BoardData);
                setLoadedAt(Date.now());
            })
            .catch(() => setFailed(true));
    }, [initial, roster]);

    return { board, loadedAt, failed };
}

/**
 * The websocket's status, or null while server rendering. echo-react's useConnectionStatus
 * opens the socket during render, which crashes Inertia SSR.
 */
function useConnection(): ConnectionStatus | null {
    return useSyncExternalStore(
        (onChange) => echo().connector.onConnectionChange(onChange),
        () => echo().connectionStatus(),
        () => null,
    );
}

function statusLabel(
    board: BoardData | null,
    failed: boolean,
    connection: ConnectionStatus | null,
): string {
    if (!board) {
        return failed ? 'Offline' : 'Loading';
    }

    if (connection === 'connected') {
        return 'Live';
    }

    if (connection === null || connection === 'connecting') {
        return 'Connecting';
    }

    return connection === 'reconnecting' ? 'Reconnecting' : 'Offline';
}

function teamFor(teams: BoardTeam[], id: number): BoardTeam {
    return (
        teams.find((team) => team.id === id) ?? {
            id,
            name: 'Unknown',
            logo: null,
        }
    );
}

function TeamMark({ team }: { team: BoardTeam }) {
    if (team.logo) {
        return (
            <img
                src={team.logo}
                alt={team.name}
                title={team.name}
                className="size-12 rounded-xl object-contain"
            />
        );
    }

    return (
        <div
            title={team.name}
            aria-label={team.name}
            className="grid size-12 place-items-center rounded-xl bg-white/10 text-lg font-semibold"
        >
            {team.name.slice(0, 1)}
        </div>
    );
}

function scoreLabel(
    fixture: BoardFixture,
    score: Pick<
        BoardFixture,
        'team_a_score' | 'team_b_score' | 'flag_catch_team_id'
    >,
): string {
    if (score.team_a_score === null || score.team_b_score === null) {
        return '—';
    }

    const flag = score.flag_catch_team_id;

    return `${score.team_a_score}${flagMark(fixture.team_a_id, flag)}–${score.team_b_score}${flagMark(fixture.team_b_id, flag)}`;
}
