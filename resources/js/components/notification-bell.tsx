import { Link, router, usePage } from '@inertiajs/react';
import { useEchoNotification } from '@laravel/echo-react';
import { Bell } from 'lucide-react';
import { notifications } from '@/routes';

/** Links to the signed-in user's notifications, with how many are unread. */
export function NotificationBell({ userId }: { userId: number }) {
    const unread = usePage<{ unreadNotifications: number }>().props
        .unreadNotifications;

    useEchoNotification(`App.Models.User.${userId}`, () =>
        router.reload({ only: ['unreadNotifications'] }),
    );

    return (
        <Link
            href={notifications()}
            aria-label={`Notifications, ${unread} unread`}
            title="Notifications"
            className="relative grid size-9 place-items-center rounded-full text-[var(--tl-faded)] hover:text-ink"
        >
            <Bell className="size-5" />
            {unread > 0 && (
                <span className="absolute -top-0.5 -right-0.5 grid h-4 min-w-4 place-items-center rounded-full bg-[var(--tl-primary)] px-1 text-[10px] font-semibold text-[var(--tl-on-primary)]">
                    {unread}
                </span>
            )}
        </Link>
    );
}
