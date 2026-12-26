import { Link, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { api } from '@/api/client';
import { FormError } from '@/components/form-error';
import InputError from '@/components/input-error';
import { LoadError, useLoadError } from '@/components/load-error';
import { Page } from '@/components/page';
import { PillButton } from '@/components/pill-button';
import { formatDate } from '@/lib/dates';
import { eventTypeLabel, eventTypeOptions } from '@/lib/event-types';
import { fieldClass, fileClass } from '@/lib/field-styles';
import { showSaveErrors } from '@/lib/save-errors';
import { show as eventShow } from '@/routes/events';

type EventInfo = {
    id: number;
    name: string;
    logo: string | null;
    event_type: number;
    date_start: string;
    date_end: string;
};

export default function EventsIndex() {
    const [events, setEvents] = useState<EventInfo[]>([]);
    const [canCreate, setCanCreate] = useState(false);
    const [saving, setSaving] = useState(false);
    const [logo, setLogo] = useState<File | null>(null);
    const [logoKey, setLogoKey] = useState(0);
    const add = useForm({
        name: '',
        event_type: '1',
        date_start: '',
        date_end: '',
        logo: '',
    });

    const [loadError, trackLoad] = useLoadError('The events');

    function loadEvents() {
        return trackLoad(
            api<{ events: EventInfo[]; canCreate: boolean }>(
                '/api/events',
            ).then((data) => {
                setEvents(data.events);
                setCanCreate(data.canCreate);
            }),
        );
    }

    useEffect(() => {
        loadEvents();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    async function createEvent(e: FormEvent) {
        e.preventDefault();
        add.clearErrors();
        setSaving(true);

        try {
            const body = new FormData();
            body.append('name', add.data.name);
            body.append('event_type', add.data.event_type);
            body.append('date_start', add.data.date_start);
            body.append('date_end', add.data.date_end);

            if (logo) {
                body.append('logo', logo);
            }

            const created = await api<EventInfo>('/api/events', {
                method: 'POST',
                body,
            });
            add.reset('name', 'date_start', 'date_end');
            setLogo(null);
            setLogoKey((key) => key + 1);
            setEvents((current) =>
                [...current, created].sort((left, right) => {
                    const byDate = right.date_start.localeCompare(
                        left.date_start,
                    );

                    return byDate !== 0
                        ? byDate
                        : left.name.localeCompare(right.name);
                }),
            );
            loadEvents();
        } catch (error) {
            showSaveErrors(add, error);
        } finally {
            setSaving(false);
        }
    }

    return (
        <Page title="Events">
            <h1 className="mt-2 text-4xl font-semibold tracking-tight">
                Events
            </h1>
            <LoadError message={loadError} />

            {canCreate && (
                <form
                    onSubmit={createEvent}
                    className="mt-10 rounded-3xl border border-ink/10 bg-[var(--tl-highlight)] p-6"
                >
                    <h2 className="text-lg font-semibold">Add an event</h2>
                    <div className="mt-4 grid gap-3 md:grid-cols-2 xl:grid-cols-[1.4fr_11rem_11rem_11rem_auto] xl:items-start">
                        <div>
                            <input
                                value={add.data.name}
                                onChange={(e) =>
                                    add.setData('name', e.target.value)
                                }
                                placeholder="Event name"
                                className={`${fieldClass} w-full`}
                                required
                                minLength={5}
                                maxLength={255}
                            />
                            <InputError
                                message={add.errors.name}
                                className="mt-2"
                            />
                        </div>
                        <div>
                            <select
                                value={add.data.event_type}
                                onChange={(e) =>
                                    add.setData('event_type', e.target.value)
                                }
                                aria-label="Event type"
                                className={`${fieldClass} w-full`}
                            >
                                {eventTypeOptions.map((option) => (
                                    <option
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </option>
                                ))}
                            </select>
                            <InputError
                                message={add.errors.event_type}
                                className="mt-2"
                            />
                        </div>
                        <div>
                            <input
                                type="date"
                                value={add.data.date_start}
                                onChange={(e) =>
                                    add.setData('date_start', e.target.value)
                                }
                                aria-label="Start date"
                                className={`${fieldClass} w-full`}
                                required
                            />
                            <InputError
                                message={add.errors.date_start}
                                className="mt-2"
                            />
                        </div>
                        <div>
                            <input
                                type="date"
                                value={add.data.date_end}
                                onChange={(e) =>
                                    add.setData('date_end', e.target.value)
                                }
                                aria-label="End date"
                                className={`${fieldClass} w-full`}
                                required
                            />
                            <InputError
                                message={add.errors.date_end}
                                className="mt-2"
                            />
                        </div>
                        <PillButton type="submit" disabled={saving}>
                            Add event
                        </PillButton>
                    </div>
                    <div className="mt-3 max-w-md">
                        <label className="text-sm text-[var(--tl-faded)]">
                            Logo
                        </label>
                        <input
                            key={logoKey}
                            type="file"
                            accept="image/jpeg,image/png,image/webp,image/gif"
                            aria-label="Event logo"
                            onChange={(e) =>
                                setLogo(e.target.files?.[0] ?? null)
                            }
                            className={`${fileClass} mt-1`}
                        />
                        <InputError
                            message={add.errors.logo}
                            className="mt-2"
                        />
                    </div>
                    <FormError errors={add.errors} className="mt-3" />
                </form>
            )}

            <ul className="mt-10 grid gap-4 sm:grid-cols-2">
                {events.map((event) => (
                    <li key={event.id}>
                        <Link
                            href={eventShow(event.id)}
                            className="block rounded-3xl border border-ink/10 bg-[var(--tl-highlight)] p-6 hover:border-[var(--tl-primary)]"
                        >
                            <div className="flex items-start justify-between gap-3">
                                <div className="flex items-center gap-3">
                                    {event.logo && (
                                        <img
                                            src={event.logo}
                                            alt=""
                                            className="h-12 w-12 rounded-2xl object-cover"
                                        />
                                    )}
                                    <h2 className="text-xl font-semibold">
                                        {event.name}
                                    </h2>
                                </div>
                                <span className="rounded-full bg-[color-mix(in_srgb,var(--tl-primary)_15%,transparent)] px-3 py-1 text-xs font-medium text-[var(--tl-primary)]">
                                    {eventTypeLabel(event.event_type)}
                                </span>
                            </div>
                            <p className="mt-3 text-sm text-[var(--tl-faded)]">
                                {formatDate(event.date_start)}
                                <span className="mx-2 text-[var(--tl-dark)]">
                                    –
                                </span>
                                {formatDate(event.date_end)}
                            </p>
                        </Link>
                    </li>
                ))}
            </ul>
        </Page>
    );
}
