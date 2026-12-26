import { useForm } from '@inertiajs/react';

import { SelectField, TextField, Toggle } from '@/components/forms/fields';
import { Button } from '@/components/ui/button';

/**
 * SMS provider settings. Credentials and the webhook secret are write-only: the fields start empty, show only the
 * masked stored value as a hint, and an empty field keeps what is stored. Nothing typed here is ever sent back.
 */
export function ProviderForm({ provider, drivers, action, method = 'post', readOnly = false }) {
    const form = useForm({
        driver: provider?.driver ?? drivers[0]?.value ?? '',
        name: provider?.name ?? '',
        sender_id: provider?.senderId ?? '',
        endpoint: provider?.endpoint ?? '',
        timeout_seconds: String(provider?.timeoutSeconds ?? 10),
        max_attempts: String(provider?.maxAttempts ?? 3),
        retry_backoff_seconds: String(provider?.retryBackoffSeconds ?? 60),
        delivery_reports_enabled: provider?.deliveryReports ?? false,
        credentials: {},
        webhook_secret: '',
    });
    const driver = drivers.find((d) => d.value === form.data.driver);
    const fields = provider ? provider.credentials : (driver?.fields ?? []);

    const submit = (event) => {
        event.preventDefault();
        form[method](action, {
            preserveScroll: true,
            onSuccess: () => form.setData((data) => ({ ...data, credentials: {}, webhook_secret: '' })),
        });
    };

    return (
        <form className="space-y-4" onSubmit={submit} autoComplete="off">
            {!provider && (
                <SelectField
                    id="driver"
                    label="Adapter"
                    value={form.data.driver}
                    options={drivers.map((d) => ({ value: d.value, label: d.label }))}
                    onChange={(v) => form.setData('driver', v)}
                    error={form.errors.driver}
                    hint={driver?.test ? 'The test adapter sends nothing. It is not available in production.' : undefined}
                />
            )}
            <div className="grid gap-4 sm:grid-cols-2">
                <TextField
                    id="name"
                    label="Name"
                    value={form.data.name}
                    onChange={(v) => form.setData('name', v)}
                    error={form.errors.name}
                    disabled={readOnly}
                />
                <TextField
                    id="sender_id"
                    label="Sender ID"
                    optional
                    value={form.data.sender_id}
                    onChange={(v) => form.setData('sender_id', v)}
                    error={form.errors.sender_id}
                    hint="Up to 11 letters and digits, or a number. Must be registered with the provider."
                    disabled={readOnly}
                />
            </div>
            <TextField
                id="endpoint"
                label="API endpoint"
                optional
                value={form.data.endpoint}
                onChange={(v) => form.setData('endpoint', v)}
                error={form.errors.endpoint}
                hint="HTTPS only. Leave empty to use the adapter’s own address."
                disabled={readOnly}
            />
            <div className="grid gap-4 sm:grid-cols-3">
                <TextField
                    id="timeout_seconds"
                    label="Timeout (seconds)"
                    inputMode="numeric"
                    value={form.data.timeout_seconds}
                    onChange={(v) => form.setData('timeout_seconds', v)}
                    error={form.errors.timeout_seconds}
                    disabled={readOnly}
                />
                <TextField
                    id="max_attempts"
                    label="Attempts per text"
                    inputMode="numeric"
                    value={form.data.max_attempts}
                    onChange={(v) => form.setData('max_attempts', v)}
                    error={form.errors.max_attempts}
                    disabled={readOnly}
                />
                <TextField
                    id="retry_backoff_seconds"
                    label="Wait between attempts (seconds)"
                    inputMode="numeric"
                    value={form.data.retry_backoff_seconds}
                    onChange={(v) => form.setData('retry_backoff_seconds', v)}
                    error={form.errors.retry_backoff_seconds}
                    disabled={readOnly}
                />
            </div>
            <Toggle
                id="delivery_reports_enabled"
                label="Accept delivery reports"
                description="Reports must be signed with the webhook secret; unsigned or wrongly signed reports are refused and logged."
                checked={form.data.delivery_reports_enabled}
                onChange={(v) => !readOnly && form.setData('delivery_reports_enabled', v)}
                error={form.errors.delivery_reports_enabled}
            />
            {!readOnly && (
                <fieldset className="space-y-3 rounded-xl border p-4">
                    <legend className="px-1 text-sm font-medium">Credentials</legend>
                    <p className="text-xs text-muted-foreground">
                        Stored encrypted. They are never shown again; leave a field empty to keep the stored value.
                    </p>
                    {fields.map((field) => (
                        <TextField
                            key={field.key}
                            id={`credential-${field.key}`}
                            label={field.label}
                            type="password"
                            autoComplete="new-password"
                            value={form.data.credentials[field.key] ?? ''}
                            onChange={(v) => form.setData('credentials', { ...form.data.credentials, [field.key]: v })}
                            error={form.errors[`credentials.${field.key}`]}
                            hint={field.value ? `Stored: ${field.value}` : 'Not set'}
                        />
                    ))}
                    <TextField
                        id="webhook_secret"
                        label="Webhook secret"
                        type="password"
                        autoComplete="new-password"
                        value={form.data.webhook_secret}
                        onChange={(v) => form.setData('webhook_secret', v)}
                        error={form.errors.webhook_secret}
                        hint={
                            provider?.webhookSecret
                                ? `Stored: ${provider.webhookSecret}`
                                : 'At least 16 characters. Used to check delivery reports.'
                        }
                    />
                </fieldset>
            )}
            {!readOnly && (
                <div className="flex justify-end">
                    <Button type="submit" disabled={form.processing}>
                        {provider ? 'Save provider' : 'Add provider'}
                    </Button>
                </div>
            )}
        </form>
    );
}
