import { useState } from 'react';
import type { ReactNode } from 'react';
import { PillButton } from '@/components/pill-button';
import { raisedFieldClass } from '@/lib/field-styles';

type SearchablePerson = { id: number; name: string };

/**
 * A search box that lists matching people, each with an action button.
 * Nothing is listed until something is typed; people keep the order they are given in,
 * so pass the likeliest first. Uses the page's --tl-* theme colours.
 */
export function UserSearch<T extends SearchablePerson>({
    people,
    onPick,
    searchText = (person) => [person.name],
    renderPerson = (person) => person.name,
    actionLabel = 'Add',
    actionAriaLabel,
    confirmPick = () => null,
    disabled = false,
    placeholder = 'Search people',
    ariaLabel = 'Search people',
    limit = 8,
}: {
    people: T[];
    onPick: (person: T) => void;
    /** Text a search can match; defaults to the name. */
    searchText?: (person: T) => (string | null | undefined)[];
    /** How each result is shown; defaults to the name. */
    renderPerson?: (person: T) => ReactNode;
    actionLabel?: string;
    actionAriaLabel?: (person: T) => string;
    /** A message to confirm before picking this person, or null to pick straight away. */
    confirmPick?: (person: T) => string | null;
    disabled?: boolean;
    placeholder?: string;
    ariaLabel?: string;
    limit?: number;
}) {
    const [query, setQuery] = useState('');
    const [confirming, setConfirming] = useState<number | null>(null);
    const needle = query.trim().toLowerCase();
    const matches =
        needle === ''
            ? []
            : people
                  .filter((person) =>
                      searchText(person).some((text) =>
                          text?.toLowerCase().includes(needle),
                      ),
                  )
                  .slice(0, limit);

    return (
        <div>
            <input
                type="search"
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder={placeholder}
                aria-label={ariaLabel}
                className={`${raisedFieldClass} w-full`}
            />
            {matches.length === 0 ? (
                <p className="mt-3 text-sm text-[var(--tl-faded)]">
                    {needle === ''
                        ? 'Type a name to find someone.'
                        : 'No one matches that search.'}
                </p>
            ) : (
                <ul className="mt-2 divide-y divide-ink/10">
                    {matches.map((person) => {
                        const warning = confirmPick(person);

                        return (
                            <li key={person.id} className="py-2">
                                <div className="flex items-center justify-between gap-3">
                                    <div className="min-w-0">
                                        {renderPerson(person)}
                                    </div>
                                    <PillButton
                                        disabled={disabled}
                                        onClick={() =>
                                            warning === null
                                                ? onPick(person)
                                                : setConfirming(person.id)
                                        }
                                        aria-label={actionAriaLabel?.(person)}
                                        aria-expanded={
                                            warning === null
                                                ? undefined
                                                : confirming === person.id
                                        }
                                        small
                                        className="shrink-0"
                                    >
                                        {actionLabel}
                                    </PillButton>
                                </div>
                                {warning !== null &&
                                    confirming === person.id && (
                                        <div
                                            role="alert"
                                            className="mt-2 rounded-xl border border-yellow-300/40 px-4 py-3 text-sm"
                                        >
                                            <p className="text-yellow-100">
                                                {warning}
                                            </p>
                                            <div className="mt-3 flex gap-2">
                                                <PillButton
                                                    disabled={disabled}
                                                    onClick={() => {
                                                        setConfirming(null);
                                                        onPick(person);
                                                    }}
                                                    small
                                                >
                                                    {actionLabel} anyway
                                                </PillButton>
                                                <PillButton
                                                    onClick={() =>
                                                        setConfirming(null)
                                                    }
                                                    variant="outline"
                                                    small
                                                >
                                                    Cancel
                                                </PillButton>
                                            </div>
                                        </div>
                                    )}
                            </li>
                        );
                    })}
                </ul>
            )}
        </div>
    );
}
