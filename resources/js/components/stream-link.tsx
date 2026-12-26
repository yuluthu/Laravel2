import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { api } from '@/api/client';
import { FormError } from '@/components/form-error';
import InputError from '@/components/input-error';
import { PillButton } from '@/components/pill-button';
import { fieldClass } from '@/lib/field-styles';
import { showSaveErrors } from '@/lib/save-errors';

/** The links as entered: the game's own, and its pitch's, used when the game has none. */
export type StreamLinks = { game: string | null; pitch: string | null };

/** Event admins: a button that opens a box for the game's own stream link. Sits in a wrapping flex row. */
export function StreamLink({
    url,
    links,
    onSaved,
}: {
    url: string;
    links: StreamLinks;
    onSaved: () => void;
}) {
    const [open, setOpen] = useState(false);
    const [saving, setSaving] = useState(false);
    const form = useForm({ url: '' });

    async function save(event: FormEvent) {
        event.preventDefault();
        form.clearErrors();
        setSaving(true);

        try {
            await api(`${url}/stream`, { method: 'PUT', body: form.data });
            setOpen(false);
            onSaved();
        } catch (error) {
            showSaveErrors(form, error);
        } finally {
            setSaving(false);
        }
    }

    return (
        <>
            <button
                type="button"
                aria-expanded={open}
                onClick={() => {
                    form.clearErrors();
                    form.setData('url', links.game ?? '');
                    setOpen(!open);
                }}
                className="h-7 rounded-full border border-ink/15 px-3 text-xs text-[var(--tl-faded)] hover:text-ink"
            >
                Stream link
            </button>
            {open && (
                <form
                    onSubmit={save}
                    className="order-last grid basis-full gap-2 rounded-2xl border border-ink/10 p-4"
                >
                    <label
                        htmlFor="stream-url"
                        className="text-sm text-[var(--tl-faded)]"
                    >
                        This game's YouTube or Twitch link
                    </label>
                    <div className="flex gap-2">
                        <input
                            id="stream-url"
                            value={form.data.url}
                            onChange={(e) =>
                                form.setData('url', e.target.value)
                            }
                            inputMode="url"
                            autoComplete="off"
                            maxLength={500}
                            aria-describedby="stream-url-help"
                            className={`${fieldClass} min-w-0 flex-1`}
                        />
                        <PillButton type="submit" disabled={saving}>
                            Save
                        </PillButton>
                    </div>
                    <InputError message={form.errors.url} />
                    <FormError errors={form.errors} />
                    <p
                        id="stream-url-help"
                        className="text-xs break-words text-[var(--tl-faded)]"
                    >
                        {links.pitch
                            ? `Leave empty to use the pitch's stream: ${links.pitch}`
                            : 'This pitch has no stream. Set one for all its games in the event details.'}
                    </p>
                </form>
            )}
        </>
    );
}
