import { useForm } from '@inertiajs/react';

import { CheckboxGroup, SelectField, TextareaField, TextField, Toggle } from '@/components/forms/fields';
import { InputError } from '@/components/shared/input-error';
import { Button } from '@/components/ui/button';

/**
 * Writing an announcement. The browser only sends the audiences and classes chosen; who receives it is worked out on
 * the server when it is published.
 */
export function AnnouncementForm({ announcement, options, action, method = 'post', submitLabel }) {
    const form = useForm({
        title: announcement?.title ?? '',
        body: announcement?.body ?? '',
        category: announcement?.category ?? 'general',
        is_important: announcement?.is_important ?? false,
        send_email: announcement?.send_email ?? false,
        audiences: announcement?.audiences ?? [],
        targets: announcement?.targets ?? [],
    });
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

    return (
        <form
            className="grid gap-5 xl:grid-cols-[1fr_360px]"
            onSubmit={(event) => {
                event.preventDefault();
                form[method](action, { preserveScroll: true });
            }}
        >
            <section className="panel space-y-4">
                <TextField
                    id="title"
                    label="Title"
                    value={form.data.title}
                    onChange={(v) => form.setData('title', v)}
                    error={form.errors.title}
                    maxLength={160}
                />
                {options.starters.length > 0 && !announcement && (
                    <div className="flex flex-wrap items-center gap-2 text-xs">
                        <span className="text-muted-foreground">Start from:</span>
                        {options.starters.map((starter) => (
                            <Button
                                key={starter.key}
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    form.setData({ ...form.data, title: form.data.title || starter.subject, body: starter.body })
                                }
                            >
                                {starter.label}
                            </Button>
                        ))}
                    </div>
                )}
                <TextareaField
                    id="body"
                    label="Message"
                    hint="Plain text. Line breaks are kept."
                    value={form.data.body}
                    onChange={(v) => form.setData('body', v)}
                    error={form.errors.body}
                    maxLength={5000}
                    rows={10}
                />
                <div className="grid gap-4 sm:grid-cols-2">
                    <SelectField
                        id="category"
                        label="Category"
                        value={form.data.category}
                        options={options.categories}
                        onChange={(v) => form.setData('category', v)}
                        error={form.errors.category}
                    />
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Toggle
                        id="is_important"
                        label="Mark as important"
                        description="Highlighted for recipients."
                        checked={form.data.is_important}
                        onChange={(v) => form.setData('is_important', v)}
                    />
                    <Toggle
                        id="send_email"
                        label="Also send by email"
                        description="Queued to recipients who receive announcements by email."
                        checked={form.data.send_email}
                        onChange={(v) => form.setData('send_email', v)}
                    />
                </div>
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
                        hint="Everyone means every active member of the school."
                    />
                </section>
                <section className={`panel space-y-3 ${everyone || !narrowable ? 'opacity-60' : ''}`}>
                    <div>
                        <h3 className="text-sm font-medium">Only these classes</h3>
                        <p className="text-xs text-muted-foreground">
                            Optional. Narrows teachers, parents and students to the chosen classes or streams. Leave empty for the whole
                            school.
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
                <Button type="submit" className="w-full" disabled={form.processing}>
                    {submitLabel}
                </Button>
            </aside>
        </form>
    );
}
