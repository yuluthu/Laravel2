import { cn } from '@/lib/utils';

export function tabClass(selected: boolean): string {
    return cn(
        'inline-flex h-10 items-center rounded-full px-5 text-sm',
        selected
            ? 'bg-[var(--tl-primary)] font-semibold text-[var(--tl-on-primary)]'
            : 'border border-ink/15 text-[var(--tl-faded)] hover:text-ink',
    );
}

/** The row of round buttons that switches what a page shows. */
export function Tabs<T extends string>({
    tabs,
    selected,
    onSelect,
    className,
}: {
    tabs: { name: T; label: string }[];
    selected: T;
    onSelect: (name: T) => void;
    className?: string;
}) {
    return (
        <div className={cn('mt-8 flex flex-wrap gap-2', className)}>
            {tabs.map(({ name, label }) => (
                <button
                    key={name}
                    type="button"
                    // Toggle buttons, not role="tab": that promises arrow keys.
                    aria-pressed={selected === name}
                    onClick={() => onSelect(name)}
                    className={tabClass(selected === name)}
                >
                    {label}
                </button>
            ))}
        </div>
    );
}
