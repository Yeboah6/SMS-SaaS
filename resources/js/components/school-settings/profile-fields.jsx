import { Field, TextareaField, TextField } from '@/components/forms/fields';
import { Input } from '@/components/ui/input';

function ColourField({ id, label, value, onChange, error }) {
    return (
        <Field id={id} label={label} optional error={error} hint="Used for your school's name and logo placeholder in its workspace.">
            <div className="flex items-center gap-2">
                <input
                    type="color"
                    aria-label={`${label} picker`}
                    className="h-10 w-12 cursor-pointer rounded-lg border bg-card p-1"
                    value={value ?? '#4f46e5'}
                    onChange={(event) => onChange(event.target.value)}
                />
                <Input
                    id={id}
                    value={value ?? ''}
                    placeholder="#rrggbb"
                    maxLength={7}
                    onChange={(event) => onChange(event.target.value || null)}
                    aria-invalid={Boolean(error)}
                />
                {value && (
                    <button type="button" className="text-xs text-muted-foreground hover:text-primary" onClick={() => onChange(null)}>
                        Clear
                    </button>
                )}
            </div>
        </Field>
    );
}

/** Profile details and brand colours. The logo is uploaded separately (LogoUploader). */
export function ProfileFields({ data, set, errors }) {
    return (
        <div className="grid gap-4 md:grid-cols-2">
            <TextField
                id="motto"
                label="Motto"
                optional
                maxLength={255}
                value={data.motto}
                onChange={(v) => set('motto', v)}
                error={errors.motto}
                className="md:col-span-2"
            />
            <TextareaField
                id="description"
                label="Description"
                optional
                maxLength={2000}
                value={data.description}
                onChange={(v) => set('description', v)}
                error={errors.description}
                className="md:col-span-2"
            />
            <TextField
                id="postal_address"
                label="Postal address"
                optional
                maxLength={255}
                placeholder="P.O. Box …"
                value={data.postal_address}
                onChange={(v) => set('postal_address', v)}
                error={errors.postal_address}
                className="md:col-span-2"
            />
            <ColourField
                id="primary_color"
                label="Primary brand colour"
                value={data.primary_color}
                onChange={(v) => set('primary_color', v)}
                error={errors.primary_color}
            />
            <ColourField
                id="secondary_color"
                label="Secondary brand colour"
                value={data.secondary_color}
                onChange={(v) => set('secondary_color', v)}
                error={errors.secondary_color}
            />
        </div>
    );
}
