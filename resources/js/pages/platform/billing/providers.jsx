import { Head, useForm } from '@inertiajs/react';

import { BillingNav } from '@/components/billing/billing-nav';
import { methodLabel } from '@/components/billing/tables';

import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { Panel, Row } from '@/components/subscriptions/panels';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';

/** Provider status and the non-secret choices. Keys and secrets are set in the server environment only, never here. */
export default function BillingProviders({ providers, settings, can }) {
    const form = useForm({
        default_provider: settings.defaultProvider,
        allow_provider_choice: settings.allowProviderChoice,
        enabled: Object.fromEntries(providers.map((p) => [p.name, p.enabled])),
    });

    const submit = (event) => {
        event.preventDefault();
        form.put('/platform/billing/providers', { preserveScroll: true });
    };

    return (
        <>
            <Head title="Payment providers" />
            <PageHeader
                title="Payment providers"
                description="Which providers schools can pay with. Credentials are configured in the server environment and are never shown here."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Billing', href: '/platform/billing' }, { title: 'Providers' }]}
            />
            <BillingNav />

            <div className="grid gap-4 md:grid-cols-2">
                {providers.map((provider) => (
                    <Panel
                        key={provider.name}
                        title={provider.label}
                        actions={
                            <span className="space-x-1">
                                <Badge variant={provider.mode === 'live' ? 'warning' : 'muted'}>{provider.mode} mode</Badge>
                                {provider.configured ? (
                                    <Badge variant="success">Configured</Badge>
                                ) : (
                                    <Badge variant="danger">Not configured</Badge>
                                )}
                            </span>
                        }
                    >
                        <Row label="Methods (GHS)">{provider.methods.length ? provider.methods.map(methodLabel).join(', ') : 'None'}</Row>
                        <Row label="Refunds">
                            {provider.refunds ? (provider.partialRefunds ? 'Full and partial' : 'Full only') : 'Not supported'}
                        </Row>
                        <Row label="Webhook URL">
                            <code className="break-all text-[11px]">{provider.webhookUrl}</code>
                        </Row>
                        {provider.problems.length > 0 && (
                            <ul className="mt-3 list-disc pl-4 text-xs text-muted-foreground">
                                {provider.problems.map((problem) => (
                                    <li key={problem}>{problem}</li>
                                ))}
                            </ul>
                        )}
                    </Panel>
                ))}
            </div>

            {can.manage && (
                <div className="section-gap">
                    <Panel title="Settings">
                        <form onSubmit={submit} className="space-y-4 text-xs">
                            <div className="space-y-2">
                                <Label htmlFor="default_provider">Default provider</Label>
                                <select
                                    id="default_provider"
                                    className="field max-w-xs"
                                    value={form.data.default_provider}
                                    onChange={(e) => form.setData('default_provider', e.target.value)}
                                >
                                    {providers.map((p) => (
                                        <option key={p.name} value={p.name}>
                                            {p.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={form.errors.default_provider} />
                            </div>
                            <label className="flex items-center gap-3">
                                <Switch
                                    checked={form.data.allow_provider_choice}
                                    onCheckedChange={(checked) => form.setData('allow_provider_choice', checked)}
                                />
                                Let schools choose between available providers
                            </label>
                            {providers.map((p) => (
                                <label key={p.name} className="flex items-center gap-3">
                                    <Switch
                                        checked={form.data.enabled[p.name] ?? false}
                                        onCheckedChange={(checked) => form.setData('enabled', { ...form.data.enabled, [p.name]: checked })}
                                    />
                                    Offer {p.label} at checkout
                                </label>
                            ))}
                            <Button type="submit" disabled={form.processing}>
                                {form.processing ? 'Saving…' : 'Save settings'}
                            </Button>
                        </form>
                    </Panel>
                </div>
            )}
        </>
    );
}
