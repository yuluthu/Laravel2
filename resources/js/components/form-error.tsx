import { cn } from '@/lib/utils';

/** Why a save failed when no one field is to blame; set by showSaveErrors(). */
export function FormError({
    errors,
    className,
}: {
    errors: Partial<Record<string, string>>;
    className?: string;
}) {
    return errors.form ? (
        <p
            role="alert"
            className={cn('text-sm text-red-600 dark:text-red-400', className)}
        >
            {errors.form}
        </p>
    ) : null;
}
