export const tournamentTypeOptions = [
    { value: '1', label: 'Cup' },
    { value: '2', label: 'League' },
    { value: '3', label: 'Friendly' },
] as const;

export function tournamentTypeLabel(type: number): string {
    return (
        tournamentTypeOptions.find((option) => option.value === String(type))
            ?.label ?? 'Cup'
    );
}
