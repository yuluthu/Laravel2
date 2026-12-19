import { usePage } from '@inertiajs/react';
import Board from '@/components/board';
import { Page } from '@/components/page';

export default function Dashboard() {
    const { auth } = usePage().props;
    const name = auth.user?.name ?? 'there';

    return (
        <Page title="Dashboard">
            <h1 className="mt-2 text-4xl font-semibold tracking-tight">
                Good to see you, {name}.
            </h1>

            <Board logos roster className="mt-10" />
        </Page>
    );
}
