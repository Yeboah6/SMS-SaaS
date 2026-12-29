import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { PlatformOnboardingPanel } from '@/components/onboarding/platform-onboarding-panel';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { EmptyState } from '@/components/shared/empty-state';
import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { NoAccessPanel } from '@/components/shared/no-access-panel';
import { formatBytes } from '@/components/sms/panels';
import { StatusBadge } from '@/components/shared/status-badge';
import { CapacityPanel, EntitlementsPanel, SubscriptionOverview } from '@/components/subscriptions/panels';
import { PlanRequestDialog } from '@/components/subscriptions/plan-request-dialog';

import { TabList } from '@/components/shared/tab-list';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDate, formatRelative, titleCase } from '@/utils/format';

const tabs = ['Overview', 'Onboarding', 'Domains', 'Configuration', 'Memberships', 'Subscription', 'Usage', 'Activity'];

function Row({ label, children }) {
    return (
        <div className="flex justify-between gap-4 border-b py-3 text-xs last:border-0">
            <span className="text-muted-foreground">{label}</span>
            <span className="text-right font-medium">{children}</span>
        </div>
    );
}

export default function SchoolShow({ school, domains, details, activity, subscription, onboarding, usage, types, can, adminRoles }) {
    const [tab, setTab] = useState('Overview');
    const [editing, setEditing] = useState(false);
    const [processing, setProcessing] = useState(false);
    const [reasonError, setReasonError] = useState();
    const base = `/platform/schools/${school.publicId}`;

    const form = useForm({
        name: school.name,
        type: school.type,
        email: school.email ?? '',
        phone: school.phone ?? '',
        country: school.country,
        region: school.region ?? '',
        district: school.district ?? '',
    });

    const save = (event) => {
        event.preventDefault();
        form.patch(base, { preserveScroll: true, onSuccess: () => setEditing(false) });
    };

    const act = (path, data, close) => {
        router.post(`${base}/${path}`, data, {
            preserveScroll: true,
            onStart: () => {
                setProcessing(true);
                setReasonError(undefined);
            },
            onSuccess: close,
            onError: (errors) => setReasonError(errors.reason ?? errors.status),
            onFinish: () => setProcessing(false),
        });
    };

    const actions = (
        <>
            {can.activate && (
                <ConfirmDialog
                    trigger={<Button>Activate</Button>}
                    title="Activate school"
                    description={`${school.name} will become active and its subdomain will be fully available.`}
                    confirmLabel="Activate"
                    processing={processing}
                    onConfirm={(_, close) => act('activate', {}, close)}
                />
            )}
            {can.suspend && (
                <ConfirmDialog
                    trigger={<Button variant="destructive">Suspend</Button>}
                    title="Suspend school"
                    description="People will be unable to open this school's domain until it is reactivated. No data is deleted."
                    confirmLabel="Suspend school"
                    destructive
                    requireReason
                    processing={processing}
                    error={reasonError}
                    onConfirm={(reason, close) => act('suspend', { reason }, close)}
                />
            )}
            {can.reactivate && (
                <ConfirmDialog
                    trigger={<Button>Reactivate</Button>}
                    title="Reactivate school"
                    description="The school's domain will become available again."
                    confirmLabel="Reactivate"
                    processing={processing}
                    onConfirm={(_, close) => act('reactivate', {}, close)}
                />
            )}
        </>
    );

    return (
        <>
            <Head title={school.name} />
            <PageHeader
                title={school.name}
                description={`${school.code ?? 'No code'} · ${titleCase(school.type)}`}
                breadcrumbs={[{ title: 'Platform' }, { title: 'Schools', href: '/platform/schools' }, { title: school.name }]}
                actions={actions}
            />
            <div className="mb-4 flex items-center gap-2">
                <StatusBadge value={school.status} />
                {school.suspendedAt && (
                    <span className="text-[11px] text-muted-foreground">Suspended {formatDate(school.suspendedAt, true)}</span>
                )}
            </div>

            <TabList tabs={tabs} value={tab} onChange={setTab} />

            {tab === 'Onboarding' && (
                <PlatformOnboardingPanel base={base} onboarding={onboarding} canAssist={can.assistOnboarding} adminRoles={adminRoles} />
            )}

            {tab === 'Overview' && (
                <div className="grid gap-4 md:grid-cols-2">
                    <section className="panel">
                        <div className="flex items-center justify-between">
                            <h2 className="panel-title">School identity</h2>
                            {can.update && !editing && (
                                <Button variant="outline" size="sm" onClick={() => setEditing(true)}>
                                    Edit
                                </Button>
                            )}
                        </div>
                        {editing ? (
                            <form className="mt-4 space-y-3" onSubmit={save}>
                                {['name', 'email', 'phone', 'country', 'region', 'district'].map((name) => (
                                    <div key={name} className="space-y-1">
                                        <Label htmlFor={`edit-${name}`}>{titleCase(name)}</Label>
                                        <Input
                                            id={`edit-${name}`}
                                            value={form.data[name]}
                                            onChange={(event) => form.setData(name, event.target.value)}
                                        />
                                        <InputError message={form.errors[name]} />
                                    </div>
                                ))}
                                <div className="space-y-1">
                                    <Label htmlFor="edit-type">Type</Label>
                                    <select
                                        id="edit-type"
                                        className="field w-full"
                                        value={form.data.type}
                                        onChange={(event) => form.setData('type', event.target.value)}
                                    >
                                        {types.map((type) => (
                                            <option key={type} value={type}>
                                                {titleCase(type)}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="flex justify-end gap-2">
                                    <Button type="button" variant="outline" onClick={() => setEditing(false)}>
                                        Cancel
                                    </Button>
                                    <Button type="submit" disabled={form.processing}>
                                        Save
                                    </Button>
                                </div>
                            </form>
                        ) : (
                            <div className="mt-3">
                                <Row label="Code">{school.code ?? '—'}</Row>
                                <Row label="Type">{titleCase(school.type)}</Row>
                                <Row label="Email">{school.email ?? '—'}</Row>
                                <Row label="Phone">{school.phone ?? '—'}</Row>
                                <Row label="Location">{[school.district, school.region, school.country].filter(Boolean).join(', ')}</Row>
                                <Row label="Timezone">{school.timezone}</Row>
                                <Row label="Currency">{school.currency}</Row>
                            </div>
                        )}
                    </section>
                    <section className="panel">
                        <h2 className="panel-title">Account</h2>
                        <div className="mt-3">
                            <Row label="Status">
                                <StatusBadge value={school.status} />
                            </Row>
                            <Row label="Registered">{formatDate(school.createdAt, true)}</Row>
                            <Row label="Activated">{formatDate(school.activatedAt, true)}</Row>
                            {school.logoUrl && (
                                <Row label="Logo">
                                    <img src={school.logoUrl} alt="" className="size-10 rounded-md object-cover" />
                                </Row>
                            )}
                        </div>
                    </section>
                </div>
            )}

            {tab === 'Domains' && (
                <section className="panel">
                    <h2 className="panel-title">Domains</h2>
                    <div className="table-wrap mt-3">
                        <table className="data-table compact">
                            <thead>
                                <tr>
                                    {['Domain', 'Type', 'Primary', 'Status', 'Verification'].map((h) => (
                                        <th key={h}>{h}</th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {domains.map((domain) => (
                                    <tr key={domain.domain}>
                                        <td className="font-medium">{domain.domain}</td>
                                        <td>{titleCase(domain.type)}</td>
                                        <td>{domain.primary ? 'Yes' : 'No'}</td>
                                        <td>
                                            <StatusBadge value={domain.active ? 'active' : 'inactive'} />
                                        </td>
                                        <td>
                                            <StatusBadge value={domain.verification} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}

            {tab === 'Configuration' &&
                (details ? (
                    <div className="grid gap-4 md:grid-cols-2">
                        <section className="panel">
                            <h2 className="panel-title">Profile</h2>
                            <div className="mt-3">
                                <Row label="Motto">{details.configuration.profile.motto ?? '—'}</Row>
                                <Row label="Founded">{details.configuration.profile.foundedYear ?? '—'}</Row>
                                <Row label="Registration number">{details.configuration.profile.registrationNumber ?? '—'}</Row>
                                <Row label="Website">{details.configuration.profile.website ?? '—'}</Row>
                            </div>
                        </section>
                        <section className="panel">
                            <h2 className="panel-title">Academic configuration</h2>
                            <div className="mt-3">
                                <Row label="Academic years">{details.configuration.academic.years}</Row>
                                <Row label="Active year">{details.configuration.academic.activeYear?.name ?? '—'}</Row>
                                <Row label="Active term">{details.configuration.academic.activeTerm?.name ?? '—'}</Row>
                            </div>
                        </section>
                        <section className="panel md:col-span-2">
                            <h2 className="panel-title">Settings</h2>
                            {details.configuration.settings.length === 0 ? (
                                <p className="mt-3 text-xs text-muted-foreground">No settings stored.</p>
                            ) : (
                                <div className="mt-3">
                                    {details.configuration.settings.map((setting) => (
                                        <Row key={`${setting.category}.${setting.key}`} label={`${setting.category}.${setting.key}`}>
                                            {setting.value ?? '—'}
                                        </Row>
                                    ))}
                                </div>
                            )}
                        </section>
                    </div>
                ) : (
                    <EmptyState title="Restricted" description="You do not have permission to view this school's private configuration." />
                ))}

            {tab === 'Memberships' &&
                (details ? (
                    <section className="panel">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 className="panel-title">Members ({details.memberships.total})</h2>
                            <div className="flex gap-2 text-[11px] text-muted-foreground">
                                {Object.entries(details.memberships.byStatus).map(([status, total]) => (
                                    <span key={status}>
                                        {titleCase(status)}: {total}
                                    </span>
                                ))}
                            </div>
                        </div>
                        {details.memberships.members.length === 0 ? (
                            <EmptyState title="No members yet" />
                        ) : (
                            <div className="table-wrap mt-3">
                                <table className="data-table compact">
                                    <thead>
                                        <tr>
                                            {['Name', 'Email', 'Roles', 'Status', 'Joined'].map((h) => (
                                                <th key={h}>{h}</th>
                                            ))}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {details.memberships.members.map((member) => (
                                            <tr key={member.email}>
                                                <td className="font-medium">{member.name}</td>
                                                <td className="text-muted-foreground">{member.email}</td>
                                                <td>{member.roles.join(', ') || '—'}</td>
                                                <td>
                                                    <StatusBadge value={member.status} />
                                                </td>
                                                <td className="text-muted-foreground">{formatDate(member.joinedAt)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </section>
                ) : (
                    <EmptyState title="Restricted" description="You do not have permission to view this school's members." />
                ))}

            {tab === 'Subscription' &&
                (subscription.summary && subscription.entitlements ? (
                    <>
                        <div className="grid gap-4 md:grid-cols-2">
                            <SubscriptionOverview subscription={subscription.summary} entitlements={subscription.entitlements} />
                            <EntitlementsPanel entitlements={subscription.entitlements} />
                        </div>
                        <div className="mt-4">
                            <Button asChild variant="outline">
                                <Link href={`/platform/subscriptions/${subscription.summary.publicId}`}>Open subscription</Link>
                            </Button>
                        </div>
                    </>
                ) : (
                    <section className="panel">
                        <h2 className="panel-title">Subscription</h2>
                        <p className="mt-3 text-xs text-muted-foreground">{subscription.message}</p>
                        {subscription.canManage && subscription.plans.length > 0 && (
                            <div className="mt-4 flex flex-wrap gap-2">
                                <PlanRequestDialog
                                    trigger={<Button>Start free trial</Button>}
                                    title="Start a free trial"
                                    description="A school can use one free trial, ever. It gives full access to the chosen plan for the trial period at no cost."
                                    url={`${base}/subscription/trial`}
                                    plans={subscription.plans}
                                    confirmLabel="Start trial"
                                    withTerms
                                />
                                <PlanRequestDialog
                                    trigger={<Button variant="outline">Create paid subscription</Button>}
                                    title="Create a paid subscription"
                                    description="A payment request is created for the configured price. The subscription becomes active only after the payment is confirmed by the payment provider."
                                    url={`${base}/subscription`}
                                    plans={subscription.plans}
                                    confirmLabel="Create payment request"
                                    withFrequency
                                    withTerms
                                    withPrice={subscription.canSetPrice}
                                />
                            </div>
                        )}
                    </section>
                ))}

            {tab === 'Usage' && (
                <div className="grid gap-4 md:grid-cols-3">
                    {usage.students.available ? (
                        <CapacityPanel capacity={usage.students} />
                    ) : (
                        <NoAccessPanel title="Student capacity" message={usage.students.message} />
                    )}
                    {usage.storage.available ? (
                        <section className="panel">
                            <div className="flex items-center justify-between">
                                <h2 className="panel-title">Storage</h2>
                                <Button asChild variant="ghost" size="sm" className="text-primary">
                                    <Link href={`/platform/storage?search=${encodeURIComponent(school.name)}`}>All schools</Link>
                                </Button>
                            </div>
                            <div className="mt-3 space-y-3 text-xs">
                                <div className="flex items-center justify-between">
                                    <span>Used</span>
                                    <b>{formatBytes(usage.storage.usedBytes)}</b>
                                </div>
                                <div className="flex items-center justify-between">
                                    <span>Quota</span>
                                    <b className={usage.storage.configured ? '' : 'text-destructive'}>
                                        {usage.storage.configured ? formatBytes(usage.storage.quotaBytes) : 'Not configured'}
                                    </b>
                                </div>
                                {!usage.storage.configured && (
                                    <p className="text-[11px] text-muted-foreground">
                                        New uploads are refused until a storage allowance is configured. Existing files stay available.
                                    </p>
                                )}
                                <div className="flex items-center justify-between">
                                    <span>Files</span>
                                    <b>{usage.storage.files}</b>
                                </div>
                            </div>
                        </section>
                    ) : (
                        <NoAccessPanel title="Storage" message={usage.storage.message} />
                    )}
                    {usage.sms.available ? (
                        <section className="panel">
                            <div className="flex items-center justify-between">
                                <h2 className="panel-title">SMS</h2>
                                <Button asChild variant="ghost" size="sm" className="text-primary">
                                    <Link href={`/platform/sms/schools/${school.publicId}`}>Wallet</Link>
                                </Button>
                            </div>
                            <div className="mt-3 space-y-3 text-xs">
                                <div className="flex items-center justify-between">
                                    <span>Credits</span>
                                    <b>{usage.sms.balance}</b>
                                </div>
                                <div className="flex items-center justify-between">
                                    <span>Included / purchased</span>
                                    <b>
                                        {usage.sms.includedRemaining} / {usage.sms.purchasedRemaining}
                                    </b>
                                </div>
                                <div className="flex items-center justify-between">
                                    <span>Texts, last 30 days</span>
                                    <b>{usage.sms.messages30d}</b>
                                </div>
                                <div className="flex items-center justify-between">
                                    <span>Credits used, last 30 days</span>
                                    <b>{usage.sms.credits30d}</b>
                                </div>
                            </div>
                        </section>
                    ) : (
                        <NoAccessPanel title="SMS" message={usage.sms.message} />
                    )}
                </div>
            )}

            {tab === 'Activity' && (
                <section className="panel">
                    <h2 className="panel-title">Recent administrative activity</h2>
                    {activity.length === 0 ? (
                        <EmptyState title="No activity yet" />
                    ) : (
                        <ul className="mt-3 divide-y">
                            {activity.map((log) => (
                                <li key={log.id} className="py-3 text-xs">
                                    <p className="font-medium">{log.label}</p>
                                    <p className="mt-1 text-[10px] text-muted-foreground">
                                        {log.actor?.name ?? 'System'} · {formatRelative(log.at)}
                                        {Object.keys(log.context).length > 0 &&
                                            ` · ${Object.entries(log.context)
                                                .map(([k, v]) => `${titleCase(k)}: ${v}`)
                                                .join(' · ')}`}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            )}
        </>
    );
}
