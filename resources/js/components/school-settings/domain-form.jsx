import { useForm } from '@inertiajs/react';
import { Globe } from 'lucide-react';

import { Field } from '@/components/forms/fields';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';

/**
 * The school's subdomain. Changing it moves the school to the new address (you sign in again there); the old address
 * stops working but stays reserved for this school, so nobody else can take it.
 */
export function DomainForm({ domain, action, submitLabel = 'Save address', secondary }) {
    const form = useForm({ subdomain: domain.subdomain ?? '' });
    const changed = form.data.subdomain !== (domain.subdomain ?? '');

    const submit = (event) => {
        event.preventDefault();
        form.put(action, { preserveScroll: true });
    };

    return (
        <form className="space-y-5" onSubmit={submit}>
            <div className="flex items-center gap-3 rounded-xl border p-4">
                <Globe className="size-5 text-primary" />
                <div className="min-w-0">
                    <p className="text-xs text-muted-foreground">Current address</p>
                    <p className="truncate font-medium">{domain.host ?? 'Not set'}</p>
                </div>
                {domain.code && <span className="ml-auto text-xs text-muted-foreground">School code {domain.code}</span>}
            </div>
            <Field
                id="subdomain"
                label="Subdomain"
                error={form.errors.subdomain}
                hint="Lower-case letters, numbers and hyphens, 3 to 63 characters."
            >
                <div className="flex items-center gap-2">
                    <Input
                        id="subdomain"
                        required
                        maxLength={63}
                        value={form.data.subdomain}
                        onChange={(event) => form.setData('subdomain', event.target.value.toLowerCase().replace(/[^a-z0-9-]/g, ''))}
                        aria-invalid={Boolean(form.errors.subdomain)}
                    />
                    <span className="text-xs whitespace-nowrap text-muted-foreground">.{domain.suffix}</span>
                </div>
            </Field>
            {changed && (
                <p className="rounded-xl bg-warning-soft p-3 text-xs text-warning">
                    The school will move to {form.data.subdomain || '…'}.{domain.suffix}. The current address stops working, and everyone
                    signs in again at the new one.
                </p>
            )}
            {domain.previous.length > 0 && (
                <div className="text-xs text-muted-foreground">
                    Earlier addresses (reserved for this school): {domain.previous.map((d) => d.host).join(', ')}
                </div>
            )}
            <div className="flex flex-wrap justify-end gap-2">
                {secondary}
                <Button type="submit" disabled={form.processing}>
                    {form.processing ? 'Saving…' : changed ? 'Move to the new address' : submitLabel}
                </Button>
            </div>
        </form>
    );
}
