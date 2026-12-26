import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';

import { CheckboxGroup, SelectField, TextareaField, TextField } from '@/components/forms/fields';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';
import { smsSegments } from '@/utils/sms';

const number = (value) => (value ?? 0).toLocaleString('en-GB');

/**
 * Bulk SMS in two steps. "Preview" asks the server who would receive the text and what it costs; "Send" confirms
 * exactly that preview (the server checks it again and refuses if anything changed). The browser never sends a list
 * of people or numbers.
 */
export default function BulkSmsCreate({ input, preview, unavailable, wallet, options }) {
    const form = useForm({
        category: input.category ?? 'announcements',
        title: input.title ?? '',
        body: input.body ?? '',
        audiences: input.audiences ?? [],
        targets: input.targets ?? [],
    });
    const [previewed, setPreviewed] = useState(preview ? JSON.stringify(form.data) : null);
    const stale = preview && previewed !== JSON.stringify(form.data);
    const estimate = smsSegments(form.data.body.trim());
    const everyone = form.data.audiences.includes('everyone');
    const narrowable = form.data.audiences.some((a) => ['teachers', 'parents', 'students'].includes(a));
    const hasTarget = (classId, streamId) => form.data.targets.some((t) => t.class_id === classId && (t.stream_id ?? null) === streamId);
    const toggleTarget = (classId, streamId, on) =>
        form.setData(
            'targets',
            on
                ? [...form.data.targets, { class_id: classId, stream_id: streamId }]
                : form.data.targets.filter((t) => !(t.class_id === classId && (t.stream_id ?? null) === streamId)),
        );
    const targetError = Object.entries(form.errors).find(([key]) => key.startsWith('targets'))?.[1];

    const runPreview = (event) => {
        event.preventDefault();
        const snapshot = JSON.stringify(form.data);
        form.transform((data) => data);
        form.post('/school/sms/bulk/create', {
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => setPreviewed(snapshot),
        });
    };

    const confirm = (_, close) => {
        form.transform((data) => ({ ...data, token: preview.token }));
        form.post('/school/sms/bulk', {
            preserveState: true,
            preserveScroll: true,
            onSuccess: close,
            onError: close,
            onFinish: () => form.transform((data) => data),
        });
    };

    const canSend = preview && !stale && preview.problems.length === 0 && !preview.unavailable;

    return (
        <>
            <Head title="Send bulk SMS" />
            <PageHeader
                title="Send bulk SMS"
                description="Write the text and choose who receives it. The preview shows how many numbers, the segments and the credits before anything is sent."
                breadcrumbs={[{ title: 'Communication' }, { title: 'Bulk SMS', href: '/school/sms/bulk' }, { title: 'New' }]}
            />

            {unavailable && (
                <div className="panel mb-5 border-warning/40 bg-warning/5 text-sm" role="status">
                    <p className="font-medium">SMS cannot be sent at the moment</p>
                    <p className="mt-1 text-xs text-muted-foreground">{unavailable}</p>
                </div>
            )}

            <form className="grid gap-5 xl:grid-cols-[1fr_380px]" onSubmit={runPreview}>
                <section className="panel space-y-4">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <SelectField
                            id="category"
                            label="Category"
                            value={form.data.category}
                            options={options.categories}
                            onChange={(v) => form.setData('category', v)}
                            error={form.errors.category}
                            hint="People who switched SMS off for this category are left out."
                        />
                        <TextField
                            id="title"
                            label="Title"
                            value={form.data.title}
                            onChange={(v) => form.setData('title', v)}
                            error={form.errors.title}
                            maxLength={150}
                            hint="For the school’s records only; it is not sent."
                        />
                    </div>
                    <TextareaField
                        id="body"
                        label="Text"
                        rows={7}
                        maxLength={1600}
                        value={form.data.body}
                        onChange={(v) => form.setData('body', v)}
                        error={form.errors.body ?? form.errors.token}
                    />
                    <p className="text-xs text-muted-foreground">
                        {estimate.characters} characters · {estimate.segments} {estimate.segments === 1 ? 'segment' : 'segments'} ·{' '}
                        {estimate.encoding === 'gsm7' ? 'standard characters (GSM-7)' : 'special characters (UCS-2, fewer per segment)'}
                        {estimate.segments > wallet.policy.bulkMaxSegments && (
                            <span className="text-destructive"> · longer than the limit of {wallet.policy.bulkMaxSegments} segments</span>
                        )}
                    </p>

                    {preview && (
                        <div className={`rounded-xl border p-4 ${stale ? 'opacity-60' : ''}`} aria-live="polite">
                            <h2 className="panel-title">Preview</h2>
                            {stale && (
                                <p className="mt-1 text-xs text-destructive">
                                    The text or the audience changed since this preview. Preview again.
                                </p>
                            )}
                            <dl className="mt-3 grid gap-3 text-sm sm:grid-cols-3">
                                <div>
                                    <dt className="text-xs text-muted-foreground">Numbers</dt>
                                    <dd className="text-lg font-semibold">{number(preview.recipients)}</dd>
                                    <dd className="text-xs text-muted-foreground">
                                        {number(preview.byType.guardian)} parents/guardians · {number(preview.byType.staff)} staff ·{' '}
                                        {number(preview.byType.student)} students
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-xs text-muted-foreground">Per text</dt>
                                    <dd className="text-lg font-semibold">
                                        {preview.segments} {preview.segments === 1 ? 'segment' : 'segments'}
                                    </dd>
                                    <dd className="text-xs text-muted-foreground">
                                        {preview.encoding} · {preview.creditsPerMessage}{' '}
                                        {preview.creditsPerMessage === 1 ? 'credit' : 'credits'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-xs text-muted-foreground">Credits needed</dt>
                                    <dd className={`text-lg font-semibold ${preview.enoughCredits ? '' : 'text-destructive'}`}>
                                        {number(preview.totalCredits)}
                                    </dd>
                                    <dd className="text-xs text-muted-foreground">of {number(preview.balance)} available</dd>
                                </div>
                            </dl>
                            <p className="mt-3 text-xs text-muted-foreground">
                                Left out: {number(preview.withoutNumber)} without a usable mobile number, {number(preview.optedOut)} who
                                switched SMS off. Each number receives the text once.
                            </p>
                            {preview.sample.length > 0 && (
                                <ul className="mt-3 grid gap-1 text-xs sm:grid-cols-2">
                                    {preview.sample.map((s) => (
                                        <li key={`${s.phone}-${s.name}`} className="truncate">
                                            {s.name} <span className="text-muted-foreground">({s.type})</span>{' '}
                                            <span className="font-mono text-muted-foreground">{s.phone}</span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {preview.problems.length > 0 && (
                                <ul className="mt-3 space-y-1 text-xs text-destructive">
                                    {preview.problems.map((p) => (
                                        <li key={p}>{p}</li>
                                    ))}
                                </ul>
                            )}
                            {preview.unavailable && <p className="mt-3 text-xs text-destructive">{preview.unavailable}</p>}
                            <div className="mt-4 flex flex-wrap items-center gap-2">
                                <ConfirmDialog
                                    trigger={
                                        <Button disabled={!canSend || form.processing}>Send to {number(preview.recipients)} numbers</Button>
                                    }
                                    title="Send this SMS"
                                    description={`${number(preview.recipients)} texts of ${preview.segments} ${
                                        preview.segments === 1 ? 'segment' : 'segments'
                                    } will be queued, using about ${number(preview.totalCredits)} credits. Sent texts cannot be recalled.`}
                                    confirmLabel="Send"
                                    processing={form.processing}
                                    onConfirm={confirm}
                                />
                                {preview.problems.some((p) => p.startsWith('Not enough')) && (
                                    <Link href="/school/sms" className="text-xs text-primary underline">
                                        Buy SMS credits
                                    </Link>
                                )}
                            </div>
                        </div>
                    )}
                </section>

                <aside className="space-y-5">
                    <section className="panel space-y-4">
                        <CheckboxGroup
                            id="audiences"
                            label="Who receives it"
                            options={options.audiences}
                            value={form.data.audiences}
                            onChange={(v) =>
                                form.setData(
                                    'audiences',
                                    v.includes('everyone') && !form.data.audiences.includes('everyone') ? ['everyone'] : v,
                                )
                            }
                            error={form.errors.audiences ?? form.errors['audiences.0']}
                            hint="Parents/guardians are texted on the number in their record; staff and students on theirs."
                        />
                    </section>
                    <section className={`panel space-y-3 ${everyone || !narrowable ? 'opacity-60' : ''}`}>
                        <div>
                            <h3 className="text-sm font-medium">Only these classes</h3>
                            <p className="text-xs text-muted-foreground">
                                Optional. Narrows teachers, parents and students to the chosen classes.
                            </p>
                        </div>
                        <div className="max-h-72 space-y-2 overflow-y-auto pr-1">
                            {options.classes.map((c) => (
                                <div key={c.id} className="rounded-lg border p-2 text-sm">
                                    <label className="flex items-center gap-2 font-medium">
                                        <input
                                            type="checkbox"
                                            disabled={everyone || !narrowable}
                                            checked={hasTarget(c.id, null)}
                                            onChange={(event) => toggleTarget(c.id, null, event.target.checked)}
                                        />
                                        {c.name} (whole class)
                                    </label>
                                    {c.streams.length > 0 && (
                                        <div className="mt-1 flex flex-wrap gap-x-4 gap-y-1 pl-6 text-xs">
                                            {c.streams.map((s) => (
                                                <label key={s.id} className="flex items-center gap-1.5">
                                                    <input
                                                        type="checkbox"
                                                        disabled={everyone || !narrowable}
                                                        checked={hasTarget(c.id, s.id)}
                                                        onChange={(event) => toggleTarget(c.id, s.id, event.target.checked)}
                                                    />
                                                    {s.name}
                                                </label>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                        <InputError message={targetError} />
                    </section>
                    <section className="panel text-xs text-muted-foreground">
                        Available: <span className="font-medium text-foreground">{number(wallet.balance)}</span> credits (
                        {number(wallet.includedRemaining)} included, {number(wallet.purchasedRemaining)} purchased).
                    </section>
                    <Button type="submit" className="w-full" variant={preview && !stale ? 'outline' : 'default'} disabled={form.processing}>
                        {preview ? 'Preview again' : 'Preview'}
                    </Button>
                </aside>
            </form>
        </>
    );
}
