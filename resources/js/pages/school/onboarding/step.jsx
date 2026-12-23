import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Check, CircleDashed, CircleDot, SkipForward } from 'lucide-react';
import { useState } from 'react';

import { AcademicYearForm } from '@/components/school-settings/academic-year-form';
import { DomainForm } from '@/components/school-settings/domain-form';
import { GradingForm } from '@/components/school-settings/grading-form';
import { InformationFields } from '@/components/school-settings/information-fields';
import { LogoUploader } from '@/components/school-settings/logo-uploader';
import { PlanPicker } from '@/components/school-settings/plan-picker';
import { PreferencesForm } from '@/components/school-settings/preferences-form';
import { ProfileFields } from '@/components/school-settings/profile-fields';

import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';

import { Button } from '@/components/ui/button';

import { cn } from '@/utils/cn';
import { formatDate, formatMoney } from '@/utils/format';

const base = '/school/onboarding';

export default function OnboardingStep({ step, steps, status, progress, outstanding, data, options }) {
    const index = steps.findIndex((s) => s.key === step);
    const current = steps[index];
    const previous = index > 0 ? steps[index - 1] : null;

    return (
        <>
            <Head title={`Set-up: ${current.label}`} />
            <PageHeader
                title="Set up your school"
                description="Required steps must be finished before you enter the school workspace. Optional steps can be skipped and finished later under Settings."
                breadcrumbs={[{ title: 'School' }, { title: 'Set-up' }, { title: current.label }]}
                actions={<StatusBadge value={status} />}
            />
            <div className="grid gap-5 lg:grid-cols-[260px_minmax(0,1fr)]">
                <aside className="panel h-fit lg:sticky lg:top-24">
                    <div className="mb-4">
                        <div className="flex justify-between text-xs text-muted-foreground">
                            <span>Progress</span>
                            <span>{progress}%</span>
                        </div>
                        <div className="progress-track mt-2">
                            <div className="progress-fill" style={{ width: `${progress}%` }} />
                        </div>
                    </div>
                    <nav aria-label="Set-up steps">
                        <ol className="space-y-1">
                            {steps.map((s, i) => (
                                <li key={s.key}>
                                    <Link
                                        href={`${base}/${s.key}`}
                                        aria-current={s.key === step ? 'step' : undefined}
                                        className={cn(
                                            'flex items-center gap-2.5 rounded-lg px-2.5 py-2 text-xs hover:bg-accent',
                                            s.key === step && 'bg-accent font-semibold text-primary',
                                        )}
                                    >
                                        {s.state === 'completed' ? (
                                            <Check className="size-4 text-success" aria-label="Completed" />
                                        ) : s.state === 'skipped' ? (
                                            <SkipForward className="size-4 text-muted-foreground" aria-label="Skipped" />
                                        ) : s.state === 'current' ? (
                                            <CircleDot className="size-4 text-primary" aria-label="Next" />
                                        ) : (
                                            <CircleDashed className="size-4 text-muted-foreground" aria-label="Pending" />
                                        )}
                                        <span className="min-w-0 flex-1 truncate">
                                            {i + 1}. {s.label}
                                        </span>
                                        {s.required && s.state !== 'completed' && (
                                            <span className="text-[10px] text-warning">Required</span>
                                        )}
                                    </Link>
                                </li>
                            ))}
                        </ol>
                    </nav>
                </aside>

                <section className="panel min-w-0 space-y-5">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h2 className="text-lg font-semibold">{current.label}</h2>
                            <p className="text-xs text-muted-foreground">
                                Step {index + 1} of {steps.length} ·{' '}
                                {current.required ? 'Required' : current.skippable ? 'Optional' : 'Final step'}
                                {current.state === 'skipped' && ' · Skipped for now'}
                            </p>
                        </div>
                        {previous && (
                            <Button asChild variant="ghost" size="sm">
                                <Link href={`${base}/${previous.key}`}>
                                    <ArrowLeft />
                                    {previous.label}
                                </Link>
                            </Button>
                        )}
                    </div>
                    <StepBody step={current} data={data} options={options} steps={steps} outstanding={outstanding} />
                </section>
            </div>
        </>
    );
}

function SkipButton({ step }) {
    if (!step.skippable) return null;

    return (
        <Button variant="ghost" onClick={() => router.post(`${base}/${step.key}/skip`)}>
            <SkipForward />
            Skip for now
        </Button>
    );
}

function ContinueForm({ step, label = 'Continue', children }) {
    const form = useForm({});
    const error = form.errors.step;

    return (
        <div className="space-y-2 border-t pt-4">
            <div className="flex flex-wrap items-center justify-end gap-2">
                {children}
                <SkipButton step={step} />
                <Button disabled={form.processing} onClick={() => form.put(`${base}/${step.key}`, { preserveScroll: true })}>
                    {form.processing ? 'Saving…' : label}
                </Button>
            </div>
            <InputError message={error} className="text-right" />
        </div>
    );
}

function StepBody({ step, data, options, steps, outstanding }) {
    switch (step.key) {
        case 'school':
            return <SchoolStep step={step} information={data.information} options={options} />;
        case 'administrator':
            return <AdministratorStep step={step} administrators={data.administrators} canInvite={data.canInvite} />;
        case 'plan':
            return <PlanStep step={step} data={data} />;
        case 'identity':
            return <DomainForm domain={data.domain} action={`${base}/identity`} submitLabel="Keep this address and continue" />;
        case 'profile':
            return <ProfileStep step={step} profile={data.profile} />;
        case 'academic':
            return <AcademicStep step={step} years={data.years} />;
        case 'grading':
            return <GradingStep step={step} systems={data.systems} />;
        case 'attendance':
        case 'finance':
        case 'notifications':
            return (
                <div className="space-y-3">
                    {!data.configured && (
                        <p className="rounded-xl bg-accent p-3 text-xs text-muted-foreground">
                            Not configured yet. Review the suggested values below, or skip this step and set it up later.
                        </p>
                    )}
                    <PreferencesForm
                        category={step.key}
                        values={data.values}
                        options={options}
                        action={`${base}/${step.key}`}
                        submitLabel="Save and continue"
                        secondary={<SkipButton step={step} />}
                    />
                </div>
            );
        default:
            return <ReviewStep steps={steps} outstanding={outstanding} data={data} />;
    }
}

function SchoolStep({ step, information, options }) {
    const form = useForm({ ...information, category: information.category ?? '', education_levels: information.education_levels ?? [] });
    const submit = (event) => {
        event.preventDefault();
        form.put(`${base}/${step.key}`, { preserveScroll: true });
    };

    return (
        <form className="space-y-5" onSubmit={submit}>
            <InformationFields
                data={form.data}
                set={(key, value) => form.setData((previous) => ({ ...previous, [key]: value }))}
                errors={form.errors}
                options={options}
            />
            <div className="flex justify-end border-t pt-4">
                <Button type="submit" disabled={form.processing}>
                    {form.processing ? 'Saving…' : 'Save and continue'}
                </Button>
            </div>
            <InputError message={form.errors.step} />
        </form>
    );
}

function AdministratorStep({ step, administrators, canInvite }) {
    return (
        <div className="space-y-4">
            <p className="text-sm text-muted-foreground">
                These people can manage the school's settings. Invite more administrators or staff any time from Access.
            </p>
            <ul className="divide-y rounded-xl border">
                {administrators.map((a) => (
                    <li key={a.email} className="flex flex-wrap items-center justify-between gap-2 p-3 text-sm">
                        <span>
                            <b>{a.name}</b> <span className="text-muted-foreground">{a.email}</span>
                        </span>
                        <span className="text-xs text-muted-foreground">{a.roles.join(', ')}</span>
                    </li>
                ))}
            </ul>
            <ContinueForm step={step}>
                {canInvite && (
                    <Button asChild variant="outline">
                        <Link href="/school/access">Invite people</Link>
                    </Button>
                )}
            </ContinueForm>
        </div>
    );
}

function PlanStep({ step, data }) {
    const { authorization } = usePage().props;
    const changeable = data.canManage && (data.subscription === null || ['trial', 'pending_payment'].includes(data.subscription.status));
    const [choice, setChoice] = useState({
        plan: data.selection.plan ?? '',
        option: data.selection.option ?? '',
        frequency: data.selection.frequency ?? '',
    });
    const form = useForm({});
    const errors = form.errors;
    const canPay = authorization.permissions.includes('subscription.pay');

    return (
        <div className="space-y-5">
            {data.subscription ? (
                <div className="flex flex-wrap items-center gap-2 rounded-xl border p-4 text-sm">
                    <b>{data.subscription.plan}</b> <StatusBadge value={data.subscription.status} />
                    {data.subscription.trialEndsAt && (
                        <span className="text-xs text-muted-foreground">Trial ends {formatDate(data.subscription.trialEndsAt)}</span>
                    )}
                    <Link href="/school/subscription" className="ml-auto text-xs text-primary hover:underline">
                        Subscription details
                    </Link>
                </div>
            ) : data.selection.option === 'custom' ? (
                <p className="rounded-xl border p-4 text-sm">
                    You asked for a custom plan. Our team will contact you to arrange it; you can continue setting up meanwhile.
                </p>
            ) : (
                <p className="rounded-xl bg-accent p-3 text-xs">This school has no subscription yet.</p>
            )}

            {data.pendingInvoice && (
                <div className="rounded-xl border border-warning p-4 text-sm">
                    <p>
                        Invoice <b>{data.pendingInvoice.number}</b> for{' '}
                        <b>{formatMoney(data.pendingInvoice.amount, data.pendingInvoice.currency)}</b> is waiting for payment. The plan
                        becomes active only after the payment provider confirms it.
                    </p>
                    {canPay && data.paymentsAvailable ? (
                        <Button asChild size="sm" className="mt-3">
                            <Link href={`/school/billing/invoices/${data.pendingInvoice.publicId}`}>Pay invoice</Link>
                        </Button>
                    ) : (
                        <p className="mt-2 text-xs text-muted-foreground">
                            {data.paymentsAvailable
                                ? 'Someone with billing access can pay it from Billing.'
                                : 'Online payment is not available yet. Contact us to pay.'}
                        </p>
                    )}
                </div>
            )}

            {data.problem && <p className="rounded-xl bg-warning-soft p-3 text-xs text-warning">{data.problem}</p>}

            {changeable && (
                <>
                    <PlanPicker
                        plans={data.plans}
                        frequencies={data.frequencies}
                        trialDays={data.trialDays}
                        value={choice}
                        onChange={setChoice}
                        errors={errors}
                        trialAvailable={data.trialAvailable}
                    />
                    <div className="flex justify-end">
                        <Button
                            variant="outline"
                            disabled={form.processing || !choice.plan || !choice.option}
                            onClick={() => {
                                form.transform(() => ({
                                    plan: choice.plan,
                                    option: choice.option,
                                    billing_frequency: choice.frequency || null,
                                }));
                                form.post(`${base}/plan`, { preserveScroll: true });
                            }}
                        >
                            {form.processing ? 'Applying…' : 'Apply this plan'}
                        </Button>
                    </div>
                </>
            )}
            {!data.canManage && (
                <p className="text-xs text-muted-foreground">Only people who manage the subscription can change the plan.</p>
            )}

            <ContinueForm step={step} />
        </div>
    );
}

function ProfileStep({ step, profile }) {
    const { tenant } = usePage().props;
    const form = useForm({
        motto: profile.motto,
        description: profile.description,
        postal_address: profile.postal_address,
        primary_color: profile.primary_color,
        secondary_color: profile.secondary_color,
    });
    const submit = (event) => {
        event.preventDefault();
        form.put(`${base}/${step.key}`, { preserveScroll: true });
    };

    return (
        <div className="space-y-6">
            <LogoUploader logoUrl={profile.logo_url} name={tenant.school?.name ?? 'School'} />
            <form className="space-y-5" onSubmit={submit}>
                <ProfileFields
                    data={form.data}
                    set={(key, value) => form.setData((previous) => ({ ...previous, [key]: value }))}
                    errors={form.errors}
                />
                <div className="flex flex-wrap justify-end gap-2 border-t pt-4">
                    <SkipButton step={step} />
                    <Button type="submit" disabled={form.processing}>
                        {form.processing ? 'Saving…' : 'Save and continue'}
                    </Button>
                </div>
            </form>
        </div>
    );
}

function AcademicStep({ step, years }) {
    const [adding, setAdding] = useState(years.length === 0);

    return (
        <div className="space-y-5">
            {years.map((year) => (
                <div key={year.id} className="rounded-xl border p-4 text-sm">
                    <div className="flex flex-wrap items-center gap-2">
                        <b>{year.name}</b> <span className="text-xs text-muted-foreground">{year.code}</span>{' '}
                        <StatusBadge value={year.status} />
                        <span className="text-xs text-muted-foreground">
                            {formatDate(year.startDate)} – {formatDate(year.endDate)}
                        </span>
                        <Link href={`/school/settings/academic-years/${year.id}`} className="ml-auto text-xs text-primary hover:underline">
                            Manage
                        </Link>
                    </div>
                    <p className="mt-2 text-xs text-muted-foreground">
                        {year.terms.map((t) => `${t.name} (${formatDate(t.startDate)} – ${formatDate(t.endDate)})`).join(' · ')}
                    </p>
                </div>
            ))}
            {adding ? (
                <div className="rounded-xl border border-dashed p-4">
                    <h3 className="mb-4 text-sm font-semibold">
                        {years.length === 0 ? 'Add your first academic year' : 'Add another academic year'}
                    </h3>
                    <AcademicYearForm returnTo="onboarding" />
                </div>
            ) : (
                <Button variant="outline" onClick={() => setAdding(true)}>
                    Add another academic year
                </Button>
            )}
            {years.length > 0 && <ContinueForm step={step} />}
        </div>
    );
}

function GradingStep({ step, systems }) {
    const [adding, setAdding] = useState(systems.length === 0);

    return (
        <div className="space-y-5">
            {systems.map((system) => (
                <div key={system.publicId} className="flex flex-wrap items-center gap-2 rounded-xl border p-4 text-sm">
                    <b>{system.name}</b> {system.isDefault && <StatusBadge value="default" />}
                    <span className="text-xs text-muted-foreground">
                        {system.bands.map((b) => `${b.code} ${b.minScore}–${b.maxScore}`).join(' · ')}
                    </span>
                </div>
            ))}
            {adding ? (
                <div className="rounded-xl border border-dashed p-4">
                    <h3 className="mb-4 text-sm font-semibold">Define a grading scale</h3>
                    <GradingForm returnTo="onboarding" />
                </div>
            ) : (
                <Button variant="outline" onClick={() => setAdding(true)}>
                    Add another grading system
                </Button>
            )}
            {systems.length > 0 ? (
                <ContinueForm step={step} />
            ) : (
                <div className="flex justify-end border-t pt-4">
                    <SkipButton step={step} />
                </div>
            )}
        </div>
    );
}

function ReviewStep({ steps, outstanding, data }) {
    const form = useForm({});

    return (
        <div className="space-y-5">
            <ul className="divide-y rounded-xl border">
                {steps
                    .filter((s) => s.key !== 'review')
                    .map((s) => (
                        <li key={s.key} className="flex items-center justify-between gap-3 p-3 text-sm">
                            <Link href={`${base}/${s.key}`} className="hover:text-primary">
                                {s.label} {s.required && <span className="text-xs text-muted-foreground">(required)</span>}
                            </Link>
                            <StatusBadge value={s.state === 'current' ? 'pending' : s.state === 'skipped' ? 'not_configured' : s.state} />
                        </li>
                    ))}
            </ul>
            {data.completed ? (
                <p className="rounded-xl bg-success-soft p-3 text-sm text-success">Set-up is complete.</p>
            ) : outstanding.length > 0 ? (
                <p className="rounded-xl bg-warning-soft p-3 text-xs text-warning">Still required: {outstanding.join(', ')}.</p>
            ) : (
                <p className="text-xs text-muted-foreground">
                    Every required step is done. Skipped settings show as not configured until you set them under Settings.
                </p>
            )}
            <InputError message={form.errors.step} />
            <div className="flex justify-end border-t pt-4">
                {data.completed ? (
                    <Button asChild>
                        <Link href="/school">Go to the dashboard</Link>
                    </Button>
                ) : (
                    <Button disabled={!data.canComplete || form.processing} onClick={() => form.post(`${base}/complete`)}>
                        {form.processing ? 'Completing…' : 'Complete set-up'}
                    </Button>
                )}
            </div>
        </div>
    );
}
