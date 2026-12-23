import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, CheckCircle2, Loader2 } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { SelectField, TextField } from '@/components/forms/fields';
import { InformationFields } from '@/components/school-settings/information-fields';
import { PlanPicker } from '@/components/school-settings/plan-picker';

import { PasswordInput } from '@/components/forms/password-input';
import { InputError } from '@/components/shared/input-error';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { PublicLayout } from '@/layouts/public-layout';
import { cn } from '@/utils/cn';

const STEPS = [
    { key: 'school', label: 'School' },
    { key: 'administrator', label: 'Administrator' },
    { key: 'plan', label: 'Plan' },
    { key: 'identity', label: 'Address' },
    { key: 'review', label: 'Review' },
];

const STEP_FIELDS = {
    school: [
        'name',
        'category',
        'education_levels',
        'ownership',
        'country',
        'region',
        'district',
        'city',
        'address_line',
        'phone',
        'email',
        'website',
    ],
    administrator: ['first_name', 'last_name', 'admin_email', 'admin_phone', 'admin_role', 'password'],
    plan: ['plan', 'plan_option', 'billing_frequency'],
    identity: ['subdomain'],
};

export default function Register({ draft, account, options, plans, trialDays, suffix, defaults }) {
    const [firstName, ...rest] = (account?.name ?? '').split(' ');
    const form = useForm({
        name: '',
        category: '',
        education_levels: [],
        ownership: options.ownership[1]?.value ?? 'private',
        country: defaults.country,
        region: '',
        district: '',
        city: '',
        address_line: '',
        phone: '',
        email: '',
        website: '',
        first_name: firstName ?? '',
        last_name: rest.join(' '),
        admin_email: '',
        admin_phone: '',
        admin_role: options.adminRoles[0] ?? 'Proprietor',
        password: '',
        password_confirmation: '',
        plan: '',
        plan_option: '',
        billing_frequency: '',
        subdomain: '',
        ...draft,
    });
    const resume = draft.subdomain
        ? 'review'
        : draft.plan
          ? 'identity'
          : draft.first_name
            ? 'plan'
            : draft.name
              ? 'administrator'
              : 'school';
    const [step, setStep] = useState(resume);
    const [availability, setAvailability] = useState(null);
    const [checking, setChecking] = useState(false);
    const index = STEPS.findIndex((s) => s.key === step);
    const errors = form.errors;

    const info = useMemo(
        () => ({
            name: form.data.name,
            category: form.data.category,
            education_levels: form.data.education_levels,
            ownership: form.data.ownership,
            country: form.data.country,
            region: form.data.region,
            district: form.data.district,
            city: form.data.city,
            address_line: form.data.address_line,
            phone: form.data.phone,
            email: form.data.email,
            website: form.data.website,
        }),
        [form.data],
    );

    // Suggest an address from the school name, then check whatever is typed (debounced).
    useEffect(() => {
        if (step !== 'identity') return;
        const query = form.data.subdomain || form.data.name;
        if (!query) return;
        setChecking(true);
        const timer = window.setTimeout(() => {
            fetch(`/register/subdomain?q=${encodeURIComponent(query)}`, { headers: { Accept: 'application/json' } })
                .then((response) => response.json())
                .then((result) => {
                    setAvailability(result);
                    if (!form.data.subdomain)
                        form.setData('subdomain', result.available ? result.subdomain : (result.suggestion ?? result.subdomain));
                })
                .finally(() => setChecking(false));
        }, 350);
        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [step, form.data.subdomain]);

    const next = () => setStep(STEPS[index + 1].key);
    const back = () => setStep(STEPS[Math.max(0, index - 1)].key);

    const submitStep = (event) => {
        event.preventDefault();

        if (step === 'review') {
            form.post('/register', {
                preserveScroll: true,
                preserveState: true,
                onError: (failed) => {
                    const first = Object.keys(STEP_FIELDS).find((key) =>
                        Object.keys(failed).some((f) => STEP_FIELDS[key].some((name) => f === name || f.startsWith(`${name}.`))),
                    );
                    if (first) setStep(first);
                },
            });
            return;
        }

        form.post(`/register/steps/${step}`, { preserveScroll: true, preserveState: true, onSuccess: next });
    };

    const selectedPlan = plans.find((p) => p.code === form.data.plan);

    return (
        <PublicLayout wide>
            <Head title="Register your school" />
            <div className="mb-8">
                <p className="mb-2 text-xs font-medium tracking-wide text-primary uppercase">Register your school</p>
                <h1 className="text-3xl font-semibold">Set up your school in a few minutes</h1>
                <p className="mt-3 max-w-2xl text-sm text-muted-foreground">
                    Tell us about your school and its administrator, choose a plan and pick your school's web address. We email a link to
                    confirm the address before anything is created.
                </p>
            </div>

            <ol className="mb-6 grid grid-cols-5 gap-2" aria-label="Registration steps">
                {STEPS.map((s, i) => (
                    <li key={s.key} aria-current={s.key === step ? 'step' : undefined}>
                        <div className={cn('h-1.5 rounded-full', i < index ? 'bg-primary' : i === index ? 'bg-primary/60' : 'bg-border')} />
                        <span className={cn('mt-2 block text-xs', i === index ? 'font-medium text-foreground' : 'text-muted-foreground')}>
                            {i + 1}. {s.label}
                        </span>
                    </li>
                ))}
            </ol>

            <form className="panel space-y-6" onSubmit={submitStep}>
                {step === 'school' && (
                    <>
                        <h2 className="panel-title">School information</h2>
                        <InformationFields data={info} set={(key, value) => form.setData(key, value)} errors={errors} options={options} />
                    </>
                )}

                {step === 'administrator' && (
                    <>
                        <h2 className="panel-title">School administrator</h2>
                        {account && (
                            <p className="rounded-xl bg-accent p-3 text-xs">
                                You are registering as <b>{account.name}</b> ({account.email}).{' '}
                                {account.verified
                                    ? 'The school is created as soon as you submit.'
                                    : 'We will email a link to confirm your address first.'}
                            </p>
                        )}
                        <div className="grid gap-4 md:grid-cols-2">
                            <TextField
                                id="first_name"
                                label="First name"
                                required
                                maxLength={60}
                                value={form.data.first_name}
                                onChange={(v) => form.setData('first_name', v)}
                                error={errors.first_name}
                            />
                            <TextField
                                id="last_name"
                                label="Last name"
                                required
                                maxLength={60}
                                value={form.data.last_name}
                                onChange={(v) => form.setData('last_name', v)}
                                error={errors.last_name}
                            />
                            {!account && (
                                <TextField
                                    id="admin_email"
                                    label="Email address"
                                    required
                                    type="email"
                                    autoComplete="email"
                                    value={form.data.admin_email}
                                    onChange={(v) => form.setData('admin_email', v)}
                                    error={errors.admin_email}
                                />
                            )}
                            <TextField
                                id="admin_phone"
                                label="Telephone number"
                                required
                                type="tel"
                                placeholder="+233…"
                                value={form.data.admin_phone}
                                onChange={(v) => form.setData('admin_phone', v)}
                                error={errors.admin_phone}
                            />
                            <SelectField
                                id="admin_role"
                                label="Your role at the school"
                                value={form.data.admin_role}
                                onChange={(v) => form.setData('admin_role', v)}
                                options={options.adminRoles.map((r) => ({ value: r, label: r }))}
                                error={errors.admin_role}
                                hint="Either role can manage the whole school, its subscription and billing."
                            />
                        </div>
                        {!account && (
                            <div className="grid gap-4 md:grid-cols-2">
                                <TextField
                                    id="password"
                                    label="Password"
                                    required
                                    autoComplete="new-password"
                                    value={form.data.password}
                                    onChange={(v) => form.setData('password', v)}
                                    error={errors.password}
                                    hint="If this email already has an account, you will sign in with that account's password instead."
                                />
                                <TextField
                                    id="password_confirmation"
                                    label="Confirm password"
                                    required
                                    autoComplete="new-password"
                                    value={form.data.password_confirmation}
                                    onChange={(v) => form.setData('password_confirmation', v)}
                                />
                            </div>
                        )}
                    </>
                )}

                {step === 'plan' && (
                    <>
                        <h2 className="panel-title">Subscription plan</h2>
                        <PlanPicker
                            plans={plans}
                            frequencies={options.frequencies}
                            trialDays={trialDays}
                            value={{ plan: form.data.plan, option: form.data.plan_option, frequency: form.data.billing_frequency }}
                            onChange={(v) =>
                                form.setData((data) => ({ ...data, plan: v.plan, plan_option: v.option, billing_frequency: v.frequency }))
                            }
                            errors={errors}
                        />
                    </>
                )}

                {step === 'identity' && (
                    <>
                        <h2 className="panel-title">Your school's web address</h2>
                        <div className="space-y-2">
                            <Label htmlFor="subdomain">Subdomain</Label>
                            <div className="flex items-center gap-2">
                                <Input
                                    id="subdomain"
                                    required
                                    maxLength={63}
                                    value={form.data.subdomain}
                                    onChange={(event) =>
                                        form.setData('subdomain', event.target.value.toLowerCase().replace(/[^a-z0-9-]/g, ''))
                                    }
                                    aria-invalid={Boolean(errors.subdomain)}
                                />
                                <span className="text-xs whitespace-nowrap text-muted-foreground">.{suffix}</span>
                            </div>
                            <p className="flex items-center gap-1.5 text-xs" aria-live="polite">
                                {checking ? (
                                    <>
                                        <Loader2 className="size-3 animate-spin" /> Checking…
                                    </>
                                ) : availability && availability.subdomain === form.data.subdomain ? (
                                    availability.available ? (
                                        <span className="text-success">{availability.host} is available.</span>
                                    ) : (
                                        <span className="text-destructive">
                                            {availability.message}
                                            {availability.suggestion && (
                                                <>
                                                    {' '}
                                                    <button
                                                        type="button"
                                                        className="underline"
                                                        onClick={() => form.setData('subdomain', availability.suggestion ?? '')}
                                                    >
                                                        Use {availability.suggestion}
                                                    </button>
                                                </>
                                            )}
                                        </span>
                                    )
                                ) : null}
                            </p>
                            <InputError message={errors.subdomain} />
                            <p className="text-xs text-muted-foreground">You can change it later during set-up.</p>
                        </div>
                    </>
                )}

                {step === 'review' && (
                    <>
                        <h2 className="panel-title">Review</h2>
                        <dl className="grid gap-3 text-sm md:grid-cols-2">
                            <Summary label="School" value={`${form.data.name}, ${form.data.city}`} />
                            <Summary label="Type" value={options.categories.find((c) => c.value === form.data.category)?.label ?? '—'} />
                            <Summary
                                label="Administrator"
                                value={`${form.data.first_name} ${form.data.last_name} (${form.data.admin_role})`}
                            />
                            <Summary label="Administrator email" value={account?.email ?? form.data.admin_email} />
                            <Summary
                                label="Plan"
                                value={
                                    selectedPlan
                                        ? `${selectedPlan.name}: ${form.data.plan_option === 'trial' ? `free ${trialDays}-day trial` : form.data.plan_option === 'paid' ? `paid (${form.data.billing_frequency})` : 'we will contact you'}`
                                        : '—'
                                }
                            />
                            <Summary label="Address" value={`${form.data.subdomain}.${suffix}`} />
                        </dl>
                        {!account && <InputError message={errors.password} />}
                        <p className="text-xs text-muted-foreground">
                            By registering you confirm you may act for this school.{' '}
                            {account?.verified
                                ? 'Your school is created when you submit.'
                                : 'We email a confirmation link; the school is created once you open it.'}
                        </p>
                    </>
                )}

                <div className="flex flex-wrap items-center justify-between gap-2 border-t pt-5">
                    {index > 0 ? (
                        <Button variant="outline" onClick={back}>
                            <ArrowLeft />
                            Back
                        </Button>
                    ) : (
                        <span className="text-xs text-muted-foreground">
                            Already registered?{' '}
                            <Link href="/login" className="text-primary hover:underline">
                                Sign in
                            </Link>
                        </span>
                    )}
                    <Button type="submit" disabled={form.processing}>
                        {form.processing ? (
                            'Checking…'
                        ) : step === 'review' ? (
                            <>
                                <CheckCircle2 />
                                Register school
                            </>
                        ) : (
                            <>
                                Continue
                                <ArrowRight />
                            </>
                        )}
                    </Button>
                </div>
            </form>
        </PublicLayout>
    );
}

function Summary({ label, value }) {
    return (
        <div className="rounded-xl border p-3">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="mt-1 font-medium break-words">{value}</dd>
        </div>
    );
}
