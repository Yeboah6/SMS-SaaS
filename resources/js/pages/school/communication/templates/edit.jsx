import { Head, router, useForm } from '@inertiajs/react';
import { RotateCcw } from 'lucide-react';

import { TextareaField, TextField } from '@/components/forms/fields';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';

/** Fills placeholders with the sample values, for the preview only (the server fills real values when sending). */
function fill(text, samples) {
    return text.replace(/\{\{\s*([a-z_]+)\s*\}\}/g, (match, name) => (name in samples ? samples[name] : ''));
}

export default function TemplateEdit({ template: t }) {
    const form = useForm({ subject: t.subject, body: t.body });

    return (
        <>
            <Head title={t.label} />
            <PageHeader
                title={t.label}
                description={t.description}
                breadcrumbs={[
                    { title: 'Communication' },
                    { title: 'Message templates', href: '/school/communication/templates' },
                    { title: t.label },
                ]}
                actions={
                    t.customised && (
                        <ConfirmDialog
                            trigger={
                                <Button variant="outline">
                                    <RotateCcw className="size-4" /> Use the standard wording
                                </Button>
                            }
                            title="Go back to the standard wording?"
                            description="The school's changes to this template are removed."
                            confirmLabel="Use standard wording"
                            onConfirm={(_, close) => router.delete(`/school/communication/templates/${t.key}`, { onSuccess: close })}
                        />
                    )
                }
            />
            <div className="grid gap-5 xl:grid-cols-[1fr_380px]">
                <form
                    className="panel space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.put(`/school/communication/templates/${t.key}`, { preserveScroll: true });
                    }}
                >
                    <TextField
                        id="subject"
                        label="Subject"
                        value={form.data.subject}
                        onChange={(v) => form.setData('subject', v)}
                        error={form.errors.subject}
                        maxLength={200}
                    />
                    <TextareaField
                        id="body"
                        label="Message"
                        hint="Plain text only: HTML and code are not allowed. Line breaks are kept."
                        value={form.data.body}
                        onChange={(v) => form.setData('body', v)}
                        error={form.errors.body}
                        maxLength={2000}
                        rows={10}
                    />
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" disabled={form.processing || !form.isDirty}>
                            Save template
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => form.setData({ subject: t.defaultSubject, body: t.defaultBody })}
                        >
                            Load the standard wording
                        </Button>
                    </div>
                </form>
                <aside className="space-y-5">
                    <section className="panel">
                        <h2 className="panel-title mb-2">Placeholders</h2>
                        <ul className="grid gap-2 text-sm">
                            {t.variables.map((v) => (
                                <li key={v.name}>
                                    <code className="rounded bg-muted px-1.5 py-0.5 text-xs">{`{{ ${v.name} }}`}</code>
                                    <p className="text-xs text-muted-foreground">{v.description}</p>
                                </li>
                            ))}
                        </ul>
                    </section>
                    <section className="panel">
                        <h2 className="panel-title mb-2">Preview with sample details</h2>
                        <p className="text-sm font-semibold">{fill(form.data.subject, t.samples)}</p>
                        <p className="mt-2 text-sm whitespace-pre-line text-muted-foreground">{fill(form.data.body, t.samples)}</p>
                    </section>
                </aside>
            </div>
        </>
    );
}
