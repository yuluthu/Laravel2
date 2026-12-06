/**
 * Card timers count run time: the seconds the game clock has actually run. Nudging the
 * game clock with the +/- buttons doesn't change run time, so it can't bring back a card
 * that has run out or been released.
 */
export type TimedEvent = {
    id: number;
    type: string;
    card: 'yellow' | 'red' | 'blue' | null;
    team_id: number;
    // Run time when the event was recorded.
    run_second: number;
    // Run time when a scorer released the carded player early, if they did.
    released_second: number | null;
};

export const cardTimerSeconds = 60;

/** How long a card ended by a score stays up, struck out, as a reminder to release the player. */
export const releaseNoticeSeconds = 10;

/** Seconds left on a card's timer at the given run time. */
export function cardSecondsLeft(card: TimedEvent, runSeconds: number): number {
    const served = runSeconds - card.run_second;

    // Clamped in case the screen's run time is a moment behind the server's stamp.
    return Math.min(cardTimerSeconds, cardTimerSeconds - served);
}

// Which running card a score against that team ends first.
const cancelOrder = { blue: 0, yellow: 1, red: 2 };

/**
 * Cards whose timer was ended early by the other team scoring, by card id, with the run
 * second of that score. Each score ends one running card: blue before yellow before red,
 * and the earliest given within a colour. Worked out from the events as they stand, so
 * removing a score brings back the card it ended, if that card still has time left.
 */
export function cancelledCards(
    events: TimedEvent[],
    scores: (event: TimedEvent) => boolean,
): Map<number, number> {
    const cancelled = new Map<number, number>();
    const cards: TimedEvent[] = [];
    const inRunOrder = [...events].sort(
        (a, b) => a.run_second - b.run_second || a.id - b.id,
    );

    for (const event of inRunOrder) {
        if (event.type === 'card') {
            cards.push(event);

            continue;
        }

        if (!scores(event)) {
            continue;
        }

        const at = event.run_second;
        // A stable sort keeps cards of one colour in the order they were given.
        const ended = cards
            .filter(
                (card) =>
                    card.team_id !== event.team_id &&
                    !cancelled.has(card.id) &&
                    // Already let back on by hand before this score.
                    !(
                        card.released_second !== null &&
                        card.released_second <= at
                    ) &&
                    cardSecondsLeft(card, at) > 0,
            )
            .sort(
                (a, b) =>
                    cancelOrder[a.card ?? 'yellow'] -
                    cancelOrder[b.card ?? 'yellow'],
            )[0];

        if (ended) {
            cancelled.set(ended.id, at);
        }
    }

    return cancelled;
}
