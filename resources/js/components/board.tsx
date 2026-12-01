import { RefreshCw } from 'lucide-react';
import { useCallback, useEffect, useState, type ReactNode } from 'react';
import Query from '@/api/Query';

export type BoardTeam = {
    id: number;
    name: string;
};

export type BoardFixture = {
    group: string;
    team_a_id: number;
    team_b_id: number;
    team_a_score: number | null;
    team_b_score: number | null;
    when: string;
    live: boolean;
};

export type BoardData = {
    tournament: string;
    polled_at: string;
    source: string;
    teams: BoardTeam[];
    fixtures: BoardFixture[];
};

type BoardProps = {
    initial?: BoardData | null;
    summary?: boolean;
    heading?: 'tournament' | 'weekend';
    className?: string;
};

export default function Board({
    initial = null,
    summary = false,
    heading = '',
    className = '',
}: BoardProps) {
    const { board, status, refresh } = useBoardState(initial);

    return (
        <div className={className}>
            {summary && (
                <dl className="mb-8 grid gap-4 sm:grid-cols-3">
                    <Stat label="Tournament" value={board?.tournament ?? '—'} />
                    <Stat label="Teams" value={String(board?.teams.length ?? 0)} />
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
                                    Latest Tournament:
                                </p>
                                <p className="text-lg font-semibold">
                                    {board.tournament}
                                </p>
                            </>
                        ) : (
                            <h2 className="text-lg font-semibold">This weekend</h2>
                        )}
                    </div>
                    <div className="flex items-center gap-2">
                        <span className="rounded-full bg-[color-mix(in_srgb,var(--tl-primary)_15%,transparent)] px-3 py-1 text-xs font-medium text-[var(--tl-primary)]">
                            {statusLabel(status, board)}
                        </span>
                        <button
                            type="button"
                            className="rounded-full bg-[color-mix(in_srgb,var(--tl-primary)_15%,transparent)] p-2 text-[var(--tl-primary)]"
                            aria-label="Refresh the board"
                            onClick={() => void refresh()}
                        >
                            <RefreshCw className="size-4" />
                        </button>
                    </div>
                </div>
                <ul className="space-y-2">
                    {(board?.fixtures ?? []).map((fixture) => (
                        <li
                            key={`${fixture.team_a_id}-${fixture.team_b_id}-${fixture.when}`}
                            className="grid grid-cols-[1fr_auto] items-center gap-3 rounded-2xl bg-[var(--tl-bg)] px-4 py-3"
                        >
                            <div>
                                <p className="text-xs text-[var(--tl-dark)]">
                                    {fixture.group}
                                </p>
                                <p className="font-medium">
                                    {teamName(board?.teams ?? [], fixture.team_a_id)}
                                    <span className="mx-2 text-[var(--tl-dark)]">vs</span>
                                    {teamName(board?.teams ?? [], fixture.team_b_id)}
                                </p>
                            </div>
                            <div className="text-right">
                                <p className="font-semibold tabular-nums">
                                    {scoreLabel(fixture)}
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
                    ))}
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

function useBoardState(initial: BoardData | null): {
    board: BoardData | null;
    status: 'live' | 'error';
    refresh: () => Promise<void>;
} {
    const [board, setBoard] = useState<BoardData | null>(initial);
    const [status, setStatus] = useState<'live' | 'error'>('live');

    const refresh = useCallback(async () => {
        try {
            const next = (await Query('board')) as BoardData;

            setBoard(next);
            setStatus('live');
        } catch {
            setStatus('error');
        }
    }, []);

    useEffect(() => {
        void refresh();
    }, [refresh]);

    return { board, status, refresh };
}

function statusLabel(status: 'live' | 'error', board: BoardData | null): ReactNode {
    if (status === 'error') {
        return 'Offline';
    }

    if (!board) {
        return 'Loading';
    }

    return `Updated ${formatPolledAt(board.polled_at)}`;
}

function teamName(teams: BoardTeam[], id: number): string {
    return teams.find((team) => team.id === id)?.name ?? 'Unknown';
}

function scoreLabel(fixture: BoardFixture): string {
    if (fixture.team_a_score === null || fixture.team_b_score === null) {
        return '—';
    }

    return `${fixture.team_a_score}–${fixture.team_b_score}`;
}

function formatPolledAt(value: string): string {
    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return 'just now';
    }

    return date.toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    });
}
