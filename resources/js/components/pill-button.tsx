import type { ComponentProps } from 'react';
import { cn } from '@/lib/utils';

const variants = {
    primary:
        'bg-[var(--tl-primary)] font-semibold text-[var(--tl-on-primary)] hover:bg-[var(--tl-primary-hover)]',
    outline: 'border border-ink/15 text-[var(--tl-faded)] hover:text-ink',
    danger: 'border border-red-300/40 text-red-200',
};

/** The site's round button, in its --tl-* theme colours. Forms must ask for type="submit". */
export function PillButton({
    variant = 'primary',
    small = false,
    type = 'button',
    className,
    ...props
}: ComponentProps<'button'> & {
    variant?: keyof typeof variants;
    small?: boolean;
}) {
    return (
        <button
            type={type}
            className={cn(
                'inline-flex items-center justify-center gap-2 rounded-full text-sm disabled:opacity-50',
                small ? 'h-9' : 'h-10',
                variant === 'primary' && !small ? 'px-5' : 'px-4',
                variants[variant],
                className,
            )}
            {...props}
        />
    );
}
