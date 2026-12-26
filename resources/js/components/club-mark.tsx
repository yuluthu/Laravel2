const sizes = {
    // On a card's colour, which the initial shouldn't take.
    xs: 'size-6 rounded-md text-xs text-[var(--tl-text)]',
    sm: 'size-10 rounded-xl text-sm',
    md: 'size-12 rounded-xl text-lg',
    lg: 'size-16 rounded-2xl text-lg',
};

/** A club's logo, or its initial when it has none. */
export function ClubMark({
    logo,
    name,
    size = 'lg',
}: {
    logo: string | null;
    name: string;
    size?: keyof typeof sizes;
}) {
    if (logo) {
        return (
            <img
                src={logo}
                alt=""
                className={`shrink-0 object-contain ${sizes[size]}`}
            />
        );
    }

    return (
        <span
            className={`grid shrink-0 place-items-center bg-ink/10 font-semibold ${sizes[size]}`}
        >
            {name.slice(0, 1)}
        </span>
    );
}
