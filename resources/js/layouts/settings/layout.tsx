import { Link } from '@inertiajs/react';
import { useEffect } from 'react';
import type { CSSProperties, PropsWithChildren } from 'react';
import { AppHeader } from '@/components/app-header';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { toUrl } from '@/lib/utils';
import { edit as editAccount } from '@/routes/account';
import { edit as editAppearance } from '@/routes/appearance';
import { edit } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';

const themeStyle = {
    '--tl-bg': '#120b12',
    '--tl-dark': '#8f988c',
    '--tl-primary': '#c8a2c8',
    '--tl-secondary': '#372137',
    '--tl-text': '#f4f1ea',
    '--tl-faded': '#c5ccc0',
    '--tl-highlight': '#5c375c',
    '--background': '#120b12',
    '--foreground': '#f4f1ea',
    '--card': '#372137',
    '--card-foreground': '#f4f1ea',
    '--popover': '#372137',
    '--popover-foreground': '#f4f1ea',
    '--primary': '#c8a2c8',
    '--primary-foreground': '#f4f1ea',
    '--secondary': '#5c375c',
    '--secondary-foreground': '#f4f1ea',
    '--muted': '#5c375c',
    '--muted-foreground': '#c5ccc0',
    '--accent': '#5c375c',
    '--accent-foreground': '#f4f1ea',
    '--border': 'rgba(255, 255, 255, 0.15)',
    '--input': 'rgba(255, 255, 255, 0.15)',
    '--ring': '#c8a2c8',
} as CSSProperties;

const themeTokens = Object.entries(themeStyle).filter(
    ([key]) => key.startsWith('--') && !key.startsWith('--tl-'),
);

const sections = [
    { title: 'Profile', href: edit() },
    { title: 'Security', href: editSecurity() },
    { title: 'Appearance', href: editAppearance() },
    { title: 'Account', href: editAccount() },
];

export default function SettingsLayout({ children }: PropsWithChildren) {
    const { isCurrentOrParentUrl } = useCurrentUrl();

    useEffect(() => {
        const root = document.documentElement;
        const previous = themeTokens.map(([key]) => [
            key,
            root.style.getPropertyValue(key),
        ]);

        for (const [key, value] of themeTokens) {
            root.style.setProperty(key, String(value));
        }

        return () => {
            for (const [key, value] of previous) {
                if (value) {
                    root.style.setProperty(key, value);
                } else {
                    root.style.removeProperty(key);
                }
            }
        };
    }, []);

    return (
        <div
            className="min-h-screen bg-[var(--tl-bg)] text-[var(--tl-text)]"
            style={themeStyle}
        >
            <AppHeader />
            <main className="mx-auto max-w-6xl px-5 py-12">
                <h1 className="text-4xl font-semibold tracking-tight">
                    Settings
                </h1>
                <p className="mt-3 max-w-xl text-[var(--tl-faded)]">
                    Manage your profile and account settings.
                </p>
                <div
                    className="mt-8 flex flex-wrap gap-2"
                    role="tablist"
                    aria-label="Settings"
                >
                    {sections.map((item) => {
                        const current = isCurrentOrParentUrl(item.href);

                        return (
                            <Link
                                key={toUrl(item.href)}
                                href={item.href}
                                role="tab"
                                aria-selected={current}
                                className={
                                    current
                                        ? 'inline-flex h-10 items-center rounded-full bg-[var(--tl-primary)] px-5 text-sm font-semibold text-[var(--tl-text)]'
                                        : 'inline-flex h-10 items-center rounded-full border border-white/15 px-5 text-sm text-[var(--tl-faded)] hover:text-white'
                                }
                            >
                                {item.title}
                            </Link>
                        );
                    })}
                </div>
                <section className="mt-6 max-w-2xl rounded-3xl border border-white/10 bg-[var(--tl-secondary)] px-6 py-6 [&_button]:rounded-full [&_input]:h-10 [&_input]:rounded-xl [&_input]:bg-[var(--tl-bg)]">
                    {children}
                </section>
            </main>
        </div>
    );
}
