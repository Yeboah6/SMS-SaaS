import { Head, router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { TabList } from '@/components/shared/tab-list';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';

export default function PlatformSettings({ values, logoUrl, platform, timezones }) {
    const form = useForm({
        general_platform_name: String(values.general_platform_name ?? ''),
        general_platform_description: String(values.general_platform_description ?? ''),
        general_support_email: String(values.general_support_email ?? ''),
        general_support_phone: String(values.general_support_phone ?? ''),
        general_default_timezone: String(values.general_default_timezone ?? ''),
        general_default_currency: String(values.general_default_currency ?? 'GHS'),
        regional_default_country: String(values.regional_default_country ?? 'GH'),
        regional_default_locale: String(values.regional_default_locale ?? 'en'),
        regional_supported_currencies: values.regional_supported_currencies ?? ['GHS'],
        notifications_school_registration: Boolean(values.notifications_school_registration),
        notifications_school_status: Boolean(values.notifications_school_status),
        notifications_support: Boolean(values.notifications_support),
        notifications_admin_email: String(values.notifications_admin_email ?? ''),
    });
    const file = useRef(null);
    const [tab, setTab] = useState('General');
    const tabs = ['General', 'Regional', 'Notifications', 'Platform'];
    const tabOf = (field) =>
        field.startsWith('notifications_')
            ? 'Notifications'
            : field.startsWith('regional_') || field === 'general_default_currency'
              ? 'Regional'
              : 'General';
    const marks = [...new Set(Object.keys(form.errors).map(tabOf))].filter((name) => name !== tab);

    const submit = (event) => {
        event.preventDefault();
        form.put('/platform/settings', { preserveScroll: true });
    };

    const text = (name, label, props = {}) => (
        <div className="space-y-2">
            <Label htmlFor={name}>{label}</Label>
            <Input
                id={name}
                value={String(form.data[name])}
                onChange={(event) => form.setData(name, event.target.value)}
                aria-invalid={Boolean(form.errors[name])}
                {...props}
            />
            <InputError message={form.errors[name]} />
        </div>
    );

    const toggle = (name, label) => (
        <div className="flex items-center justify-between gap-4 border-b py-3 text-xs last:border-0">
            <Label htmlFor={name} className="text-xs font-normal">
                {label}
            </Label>
            <Switch id={name} checked={form.data[name]} onCheckedChange={(checked) => form.setData(name, checked)} />
        </div>
    );

    return (
        <>
            <Head title="Platform settings" />
            <PageHeader
                title="Platform settings"
                description="Platform-wide defaults. Payment and SMS provider credentials are not stored here."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Settings' }]}
            />
            <TabList tabs={tabs} value={tab} onChange={setTab} marks={marks} label="Settings sections" />

            <form
                onSubmit={submit}
                hidden={tab === 'Platform'}
                onInvalidCapture={(event) => {
                    const section = event.target.closest('[data-tab]');
                    if (section) setTab(section.dataset.tab);
                }}
            >
                <div className="grid max-w-5xl gap-4 md:grid-cols-2">
                    <section className="panel space-y-4" data-tab="General" hidden={tab !== 'General'}>
                        <h2 className="panel-title">Platform identity</h2>
                        {text('general_platform_name', 'Platform name', { required: true })}
                        <div className="space-y-2">
                            <Label htmlFor="general_platform_description">Description</Label>
                            <textarea
                                id="general_platform_description"
                                className="field min-h-20 w-full !py-3"
                                value={form.data.general_platform_description}
                                onChange={(e) => form.setData('general_platform_description', e.target.value)}
                            />
                            <InputError message={form.errors.general_platform_description} />
                        </div>
                    </section>
                    <section className="panel space-y-4" data-tab="General" hidden={tab !== 'General'}>
                        <h2 className="panel-title">Support and time</h2>
                        {text('general_support_email', 'Support email', { type: 'email' })}
                        {text('general_support_phone', 'Support phone')}
                        <div className="space-y-2">
                            <Label htmlFor="general_default_timezone">Default timezone</Label>
                            <select
                                id="general_default_timezone"
                                className="field w-full"
                                value={form.data.general_default_timezone}
                                onChange={(e) => form.setData('general_default_timezone', e.target.value)}
                            >
                                {timezones.map((zone) => (
                                    <option key={zone}>{zone}</option>
                                ))}
                            </select>
                            <InputError message={form.errors.general_default_timezone} />
                        </div>
                    </section>
                    <section className="panel space-y-4" data-tab="Regional" hidden={tab !== 'Regional'}>
                        <h2 className="panel-title">Country and language</h2>
                        {text('regional_default_country', 'Default country (ISO code)', { maxLength: 2 })}
                        {text('regional_default_locale', 'Default locale', { placeholder: 'en' })}
                    </section>
                    <section className="panel space-y-4" data-tab="Regional" hidden={tab !== 'Regional'}>
                        <h2 className="panel-title">Currency</h2>
                        {text('general_default_currency', 'Default currency', { maxLength: 3 })}
                        <div className="space-y-2">
                            <Label htmlFor="currencies">Supported currencies (comma separated)</Label>
                            <Input
                                id="currencies"
                                value={form.data.regional_supported_currencies.join(', ')}
                                onChange={(e) =>
                                    form.setData(
                                        'regional_supported_currencies',
                                        e.target.value
                                            .split(',')
                                            .map((c) => c.trim().toUpperCase())
                                            .filter(Boolean),
                                    )
                                }
                            />
                            <InputError message={form.errors.regional_supported_currencies} />
                        </div>
                    </section>
                    <section className="panel" data-tab="Notifications" hidden={tab !== 'Notifications'}>
                        <h2 className="panel-title">Alerts</h2>
                        <p className="mt-1 text-xs text-muted-foreground">Choose which events notify platform administrators.</p>
                        <div className="mt-3">
                            {toggle('notifications_school_registration', 'New school registrations')}
                            {toggle('notifications_school_status', 'School suspensions and reactivations')}
                            {toggle('notifications_support', 'New support tickets')}
                        </div>
                    </section>
                    <section className="panel space-y-4" data-tab="Notifications" hidden={tab !== 'Notifications'}>
                        <h2 className="panel-title">Delivery</h2>
                        {text('notifications_admin_email', 'Administrative notification email', { type: 'email' })}
                    </section>
                </div>
                <div className="mt-4 flex max-w-5xl justify-end">
                    <Button type="submit" disabled={form.processing}>
                        {form.processing ? 'Saving…' : 'Save settings'}
                    </Button>
                </div>
            </form>

            {tab === 'Platform' && (
                <div className="grid max-w-5xl gap-4 md:grid-cols-2">
                    <section className="panel">
                        <h2 className="panel-title">Platform logo</h2>
                        <div className="mt-4 flex items-center gap-4">
                            {logoUrl ? (
                                <img src={logoUrl} alt="Platform logo" className="size-16 rounded-xl object-cover" />
                            ) : (
                                <span className="grid size-16 place-items-center rounded-xl bg-accent text-xs text-muted-foreground">
                                    No logo
                                </span>
                            )}
                            <div className="space-y-2">
                                <input
                                    ref={file}
                                    type="file"
                                    accept="image/png,image/jpeg,image/webp"
                                    className="hidden"
                                    onChange={(e) =>
                                        e.target.files?.[0] &&
                                        router.post(
                                            '/platform/settings/logo',
                                            { logo: e.target.files[0] },
                                            { forceFormData: true, preserveScroll: true },
                                        )
                                    }
                                />
                                <Button type="button" variant="outline" size="sm" onClick={() => file.current?.click()}>
                                    Upload logo
                                </Button>
                                {logoUrl && (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        onClick={() => router.delete('/platform/settings/logo', { preserveScroll: true })}
                                    >
                                        Remove
                                    </Button>
                                )}
                                <p className="text-[10px] text-muted-foreground">PNG, JPG or WebP, up to 2 MB.</p>
                            </div>
                        </div>
                    </section>
                    <section className="panel text-xs">
                        <h2 className="panel-title">Platform configuration</h2>
                        <p className="mt-2 text-[11px] text-muted-foreground">
                            Set in the server environment (.env) together with DNS and certificates; shown here for reference.
                        </p>
                        <div className="mt-3 space-y-2">
                            <div className="flex justify-between">
                                <span className="text-muted-foreground">Central domain</span>
                                <span>{platform.domain}</span>
                            </div>
                            <div className="flex justify-between">
                                <span className="text-muted-foreground">Admin host</span>
                                <span>{platform.adminHost}</span>
                            </div>
                            <div className="flex justify-between">
                                <span className="text-muted-foreground">School subdomains</span>
                                <span>*.{platform.schoolSuffix}</span>
                            </div>
                            <div className="flex justify-between gap-3">
                                <span className="text-muted-foreground">Reserved names</span>
                                <span className="text-right">{platform.reserved.join(', ')}</span>
                            </div>
                        </div>
                    </section>
                </div>
            )}
        </>
    );
}
