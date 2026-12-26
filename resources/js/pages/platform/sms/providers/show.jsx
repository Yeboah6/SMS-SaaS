import { Head } from '@inertiajs/react';

import { ProviderForm } from '@/components/sms/provider-form';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useAction } from '@/hooks/use-action';

/** One SMS provider. Stored credentials are shown masked only; switching on needs every credential. */
export default function SmsProviderShow({ provider, can }) {
    const action = useAction();
    const base = `/platform/sms/providers/${provider.id}`;

    return (
        <>
            <Head title={provider.name} />
            <PageHeader
                title={provider.name}
                description={provider.driverLabel}
                breadcrumbs={[
                    { title: 'Platform' },
                    { title: 'SMS', href: '/platform/sms' },
                    { title: 'Providers', href: '/platform/sms/providers' },
                    { title: provider.name },
                ]}
                actions={
                    can.manage && (
                        <div className="flex flex-wrap gap-2">
                            {provider.isActive && !provider.isDefault && (
                                <ConfirmDialog
                                    trigger={<Button variant="outline">Make default</Button>}
                                    title="Send with this provider"
                                    description="Every school's new texts will be sent through this provider."
                                    confirmLabel="Make default"
                                    processing={action.processing}
                                    error={action.error}
                                    onConfirm={(_, close) => action.run(`${base}/default`, {}, close)}
                                />
                            )}
                            <ConfirmDialog
                                trigger={
                                    <Button variant={provider.isActive ? 'outline' : 'default'}>
                                        {provider.isActive ? 'Switch off' : 'Switch on'}
                                    </Button>
                                }
                                title={provider.isActive ? 'Switch the provider off' : 'Switch the provider on'}
                                description={
                                    provider.isActive
                                        ? 'Texts can no longer be sent through it. If it is the default, no SMS can be sent until another provider is set.'
                                        : 'It can then be made the default provider.'
                                }
                                confirmLabel={provider.isActive ? 'Switch off' : 'Switch on'}
                                destructive={provider.isActive}
                                processing={action.processing}
                                error={action.error}
                                onConfirm={(_, close) => action.run(`${base}/status`, { active: provider.isActive ? '0' : '1' }, close)}
                            />
                        </div>
                    )
                }
            />
            <div className="mb-4 flex flex-wrap items-center gap-2">
                <StatusBadge value={provider.isActive ? 'active' : 'inactive'} />
                {provider.isDefault && <span className="text-xs font-medium">Default provider</span>}
                {provider.testDriver && <span className="text-xs text-destructive">Test adapter: sends nothing.</span>}
                {provider.missingCredentials.length > 0 && (
                    <span className="text-xs text-muted-foreground">Missing credentials: {provider.missingCredentials.join(', ')}</span>
                )}
            </div>
            <div className="grid gap-4 xl:grid-cols-[1fr_360px]">
                <section className="panel">
                    <ProviderForm provider={provider} drivers={[]} action={base} method="patch" readOnly={!can.manage} />
                </section>
                <section className="panel text-sm">
                    <h2 className="panel-title">Delivery reports</h2>
                    <p className="mt-2 text-xs text-muted-foreground">Give this address to the provider for delivery reports:</p>
                    <p className="mt-1 break-all font-mono text-xs">{provider.webhookUrl}</p>
                    <p className="mt-3 text-xs text-muted-foreground">
                        Reports are {provider.deliveryReports ? 'accepted when correctly signed' : 'switched off'}. Webhook secret:{' '}
                        {provider.webhookSecret ?? 'not set'}.
                    </p>
                </section>
            </div>
        </>
    );
}
