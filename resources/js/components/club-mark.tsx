/** A club's logo, or its initial when it has none. */
export function ClubMark({
    logo,
    name,
}: {
    logo: string | null;
    name: string;
}) {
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
        <div className="grid size-16 place-items-center rounded-2xl bg-ink/10 text-lg font-semibold">
            {name.slice(0, 1)}
        </div>
    );
}
