import { InputError } from '@/components/shared/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/utils/cn';
import { Switch } from '@/components/ui/switch';

/** Label, control, hint and server validation message. */
export function Field({ id, label, error, hint, optional, className, children }) {
    return (
        <div className={cn('space-y-2', className)}>
            <Label htmlFor={id}>
                {label}
                {optional && <span className="ml-1 font-normal text-muted-foreground">(optional)</span>}
            </Label>
            {children}
            {hint && !error && <p className="text-xs text-muted-foreground">{hint}</p>}
            <InputError message={error} />
        </div>
    );
}

export function TextField({ id, label, error, hint, optional, className, value, onChange, ...props }) {
    return (
        <Field id={id} label={label} error={error} hint={hint} optional={optional} className={className}>
            <Input
                id={id}
                value={value ?? ''}
                onChange={(event) => onChange(event.target.value)}
                aria-invalid={Boolean(error)}
                {...props}
            />
        </Field>
    );
}

export function TextareaField({ id, label, error, hint, optional, className, value, onChange, maxLength, rows }) {
    return (
        <Field id={id} label={label} error={error} hint={hint} optional={optional} className={className}>
            <textarea
                id={id}
                className="field"
                rows={rows}
                maxLength={maxLength}
                value={value ?? ''}
                onChange={(event) => onChange(event.target.value)}
                aria-invalid={Boolean(error)}
            />
        </Field>
    );
}

export function SelectField({ id, label, error, hint, optional, className, value, onChange, options, placeholder, required }) {
    return (
        <Field id={id} label={label} error={error} hint={hint} optional={optional} className={className}>
            <select
                id={id}
                className="field"
                value={value ?? ''}
                required={required}
                onChange={(event) => onChange(event.target.value)}
                aria-invalid={Boolean(error)}
            >
                {placeholder !== undefined && <option value="">{placeholder}</option>}
                {options.map((option) => (
                    <option key={option.value} value={option.value}>
                        {option.label}
                    </option>
                ))}
            </select>
        </Field>
    );
}

export function CheckboxGroup({ id, label, options, value, onChange, error, hint, disabled }) {
    const toggle = (option, checked) => onChange(checked ? [...value, option] : value.filter((item) => item !== option));

    return (
        <fieldset className="space-y-2" aria-describedby={error ? `${id}-error` : undefined}>
            <legend className="text-sm font-medium">{label}</legend>
            <div className="flex flex-wrap gap-2">
                {options.map((option) => (
                    <label
                        key={option.value}
                        className={cn(
                            'inline-flex cursor-pointer items-center gap-2 rounded-full border px-3 py-1.5 text-xs',
                            value.includes(option.value) && 'border-primary bg-accent text-primary',
                        )}
                    >
                        <input
                            type="checkbox"
                            className="accent-[var(--primary)]"
                            checked={value.includes(option.value)}
                            disabled={disabled?.(option.value)}
                            onChange={(event) => toggle(option.value, event.target.checked)}
                        />
                        {option.label}
                    </label>
                ))}
            </div>
            {hint && !error && <p className="text-xs text-muted-foreground">{hint}</p>}
            <InputError message={error} />
        </fieldset>
    );
}

export function Toggle({ id, label, description, checked, onChange, error }) {
    return (
        <div className="flex items-start gap-3 rounded-xl border p-3">
            <Switch id={id} className="mt-0.5" checked={checked} onCheckedChange={onChange} />
            <div className="min-w-0">
                <label htmlFor={id} className="text-sm font-medium">
                    {label}
                </label>
                {description && <p className="mt-0.5 text-xs text-muted-foreground">{description}</p>}
                <InputError message={error} />
            </div>
        </div>
    );
}

/** Errors of a list field ("terms.0.name") for one row, keyed by the column name. */
export function rowErrors(errors, prefix, index) {
    const start = `${prefix}.${index}.`;

    return Object.fromEntries(
        Object.entries(errors)
            .filter(([key]) => key.startsWith(start))
            .map(([key, message]) => [key.slice(start.length), message]),
    );
}
