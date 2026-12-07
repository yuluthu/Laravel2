import { useEffect, useState } from 'react';
import { api } from '@/api/client';

type RefereeTest = { id: number; name: string };

type Person = {
    id: number;
    name: string;
    /** Their team at this event, if they're on a roster. */
    team: string | null;
    /** Searched but not shown. */
    club: string | null;
    tests: number[];
    /** Games they're scheduled to officiate at this event. */
    scheduled: number;
};

const fieldClass =
    'h-10 rounded-xl border border-white/15 bg-[var(--tl-highlight)] px-3 text-sm text-[var(--tl-text)] outline-none focus:border-[var(--tl-primary)]';

/** Everyone who could officiate at an event, searchable and filterable, for its admins to plan with. */
export function EventOfficials({ eventId }: { eventId: number }) {
    const [data, setData] = useState<{
        tests: RefereeTest[];
        people: Person[];
    } | null>(null);
    const [query, setQuery] = useState('');
    // Show only people who have passed every ticked test.
    const [needed, setNeeded] = useState<number[]>([]);
    const [notPlaying, setNotPlaying] = useState(false);
    const [notScheduled, setNotScheduled] = useState(false);

    useEffect(() => {
        api<{ tests: RefereeTest[]; people: Person[] }>(
            `/api/events/${eventId}/officials`,
        ).then(setData);
    }, [eventId]);

    if (data === null) {
        return null;
    }

    const needle = query.trim().toLowerCase();
    const shown = data.people.filter(
        (person) =>
            (needle === '' ||
                [person.name, person.team, person.club].some((text) =>
                    text?.toLowerCase().includes(needle),
                )) &&
            needed.every((test) => person.tests.includes(test)) &&
            (!notPlaying || person.team === null) &&
            (!notScheduled || person.scheduled === 0),
    );

    function toggleTest(test: number) {
        setNeeded((current) =>
            current.includes(test)
                ? current.filter((id) => id !== test)
                : [...current, test],
        );
    }

    return (
        <section className="mt-6 rounded-3xl border border-white/10 bg-[var(--tl-secondary)] p-5">
            <h2 className="text-sm font-medium tracking-wide text-[var(--tl-primary)] uppercase">
                Available officials
            </h2>
            <div className="mt-4 flex flex-col gap-3">
                <input
                    type="search"
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    placeholder="Search by name, team or club"
                    aria-label="Search officials by name, team or club"
                    className={`${fieldClass} w-full`}
                />
                <fieldset className="flex flex-wrap items-center gap-x-5 gap-y-2 text-sm">
                    <legend className="sr-only">Filters</legend>
                    {data.tests.map((test) => (
                        <label
                            key={test.id}
                            className="flex items-center gap-2"
                        >
                            <input
                                type="checkbox"
                                checked={needed.includes(test.id)}
                                onChange={() => toggleTest(test.id)}
                                className="size-4 accent-[var(--tl-primary)]"
                            />
                            Passed {test.name.toLowerCase()}
                        </label>
                    ))}
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={notPlaying}
                            onChange={(e) => setNotPlaying(e.target.checked)}
                            className="size-4 accent-[var(--tl-primary)]"
                        />
                        Not playing at this event
                    </label>
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={notScheduled}
                            onChange={(e) => setNotScheduled(e.target.checked)}
                            className="size-4 accent-[var(--tl-primary)]"
                        />
                        Not scheduled yet
                    </label>
                </fieldset>
                <p
                    className="text-sm text-[var(--tl-faded)]"
                    aria-live="polite"
                >
                    Showing {shown.length} of {data.people.length}
                </p>
            </div>
            <div className="mt-3 overflow-x-auto">
                <table className="w-full text-left text-sm">
                    <thead className="text-[var(--tl-faded)]">
                        <tr className="border-b border-white/10">
                            <th scope="col" className="py-2 pr-4 font-medium">
                                Name
                            </th>
                            <th scope="col" className="py-2 pr-4 font-medium">
                                Team at this event
                            </th>
                            {data.tests.map((test) => (
                                <th
                                    key={test.id}
                                    scope="col"
                                    className="py-2 pr-4 text-center font-medium"
                                >
                                    {test.name}
                                </th>
                            ))}
                            <th
                                scope="col"
                                className="py-2 text-right font-medium"
                            >
                                Games scheduled
                            </th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-white/10">
                        {shown.map((person) => (
                            <tr key={person.id}>
                                <td className="py-2 pr-4">{person.name}</td>
                                <td className="py-2 pr-4 text-[var(--tl-faded)]">
                                    {person.team ?? '–'}
                                </td>
                                {data.tests.map((test) => (
                                    <td
                                        key={test.id}
                                        className="py-2 pr-4 text-center"
                                    >
                                        {person.tests.includes(test.id) ? (
                                            <span className="text-[var(--tl-primary)]">
                                                ✓
                                                <span className="sr-only">
                                                    Passed
                                                </span>
                                            </span>
                                        ) : (
                                            <span className="sr-only">
                                                Not passed
                                            </span>
                                        )}
                                    </td>
                                ))}
                                <td className="py-2 text-right tabular-nums">
                                    {person.scheduled}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                {shown.length === 0 && (
                    <p className="mt-3 text-sm text-[var(--tl-faded)]">
                        No one matches those filters.
                    </p>
                )}
            </div>
        </section>
    );
}
