import { Head } from '@inertiajs/react';
import DeleteUser from '@/components/delete-user';
import { edit } from '@/routes/account';

export default function Account() {
    return (
        <>
            <Head title="Account settings" />

            <h1 className="sr-only">Account settings</h1>

            <DeleteUser />
        </>
    );
}

Account.layout = {
    breadcrumbs: [
        {
            title: 'Account settings',
            href: edit(),
        },
    ],
};
