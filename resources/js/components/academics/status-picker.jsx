const TONES = {
    present: 'border-success bg-success-soft text-foreground',
    late: 'border-warning bg-warning-soft text-foreground',
    absent: 'border-destructive bg-danger-soft text-destructive',
    excused: 'border-primary bg-accent text-primary',
    sick: 'border-warning bg-warning-soft text-foreground',
};

/** One button per attendance status (the school's own list); the chosen one is highlighted. */
export function StatusPicker({ name, statuses, value, onChange, disabled = false }) {
    return (
        <div className="flex flex-wrap gap-1" role="radiogroup" aria-label={name}>
            {statuses.map((s) => (
                <button
                    key={s.value}
                    type="button"
                    role="radio"
                    aria-checked={value === s.value}
                    disabled={disabled}
                    onClick={() => onChange(s.value)}
                    className={`rounded-full border px-2.5 py-1 text-xs font-medium transition disabled:cursor-not-allowed disabled:opacity-60 ${
                        value === s.value ? (TONES[s.value] ?? 'border-primary bg-accent text-primary') : 'hover:bg-muted'
                    }`}
                >
                    {s.label}
                </button>
            ))}
        </div>
    );
}
