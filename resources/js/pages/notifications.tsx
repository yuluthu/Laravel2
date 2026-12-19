import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { api } from '@/api/client';
import { Page } from '@/components/page';

type Notification = {
    id: string;
    title: string;
    text: string;
    url: string;
    read: boolean;
    sent_at: string;
};

export default function Notifications() {
    // Goes up when one arrives while the page is open, which loads the list again.
    const unread = usePage<{ unreadNotifications: number }>().props
        .unreadNotifications;
    const [items, setItems] = useState<Notification[] | null>(null);
    const [failed, setFailed] = useState(false);
    const opened = useRef(false);

    useEffect(() => {
        // Marking them as read brings this back to 0: nothing new to load.
        if (opened.current && unread === 0) {
            return;
        }

        opened.current = true;
        api<Notification[]>('/api/notifications')
            .then(async (loaded) => {
                setItems(loaded);

                // Shown counts as read; the list keeps its "New" marks until the page is left.
                if (loaded.some((item) => !item.read)) {
                    await api('/api/notifications/read', { method: 'POST' });
                    router.reload({ only: ['unreadNotifications'] });
                }
            })
            .catch(() => setFailed(true));
    }, [unread]);

    return (
        <Page title="Notifications">
            <h1 className="text-3xl font-semibold tracking-tight">
                Notifications
            </h1>
            {failed && (
                <p role="alert" className="mt-6 text-red-200">
                    Your notifications could not be loaded. Please refresh the
                    page.
                </p>
            )}
            {items?.length === 0 && (
                <p className="mt-6 text-[var(--tl-faded)]">
                    No notifications yet.
                </p>
            )}
            <ul className="mt-6 space-y-3">
                {items?.map((item) => (
                    <li key={item.id}>
                        <Link
                            href={item.url}
                            className="block rounded-2xl border border-ink/10 bg-[var(--tl-secondary)] p-5 hover:bg-ink/5"
                        >
                            <span className="flex flex-wrap items-baseline justify-between gap-2">
                                <span className="font-semibold">
                                    {item.title}
                                    {!item.read && (
                                        <span className="ml-2 rounded-full bg-[var(--tl-primary)] px-2 py-0.5 text-xs text-[var(--tl-on-primary)]">
                                            New
                                        </span>
                                    )}
                                </span>
                                <span className="text-xs text-[var(--tl-faded)]">
                                    {new Date(item.sent_at).toLocaleString(
                                        'en-GB',
                                        {
                                            dateStyle: 'medium',
                                            timeStyle: 'short',
                                        },
                                    )}
                                </span>
                            </span>
                            <span className="mt-1 block text-sm">
                                {item.text}
                            </span>
                        </Link>
                    </li>
                ))}
            </ul>
        </Page>
    );
}
