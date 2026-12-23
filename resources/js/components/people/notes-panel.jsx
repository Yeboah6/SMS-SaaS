import { router, useForm } from '@inertiajs/react';
import { Paperclip, Pencil, Plus, Trash2 } from 'lucide-react';
import { SelectField, TextareaField, TextField } from '@/components/forms/fields';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { InputError } from '@/components/shared/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';
import { FormDialog } from './form-dialog';

/** Notes the viewer is allowed to read. Edits keep the previous version; deleted notes stay in the audit trail. */
export function NotesPanel({ studentId, notes, categories, visibilities, canCreate }) {
    const base = `/school/students/${studentId}/notes`;

    return (
        <section className="panel space-y-4">
            <div className="flex items-center justify-between gap-3">
                <div>
                    <h2 className="panel-title">Notes</h2>
                    <p className="text-xs text-muted-foreground">Only notes you are allowed to read are shown.</p>
                </div>
                {canCreate && <NoteDialog base={base} categories={categories} visibilities={visibilities} />}
            </div>
            {notes.length === 0 ? (
                <p className="text-xs text-muted-foreground">No notes.</p>
            ) : (
                <ul className="space-y-3">
                    {notes.map((n) => (
                        <li key={n.id} className="rounded-xl border p-3 text-sm">
                            <div className="flex flex-wrap items-start justify-between gap-2">
                                <div>
                                    <p className="font-medium">{n.title}</p>
                                    <p className="text-xs text-muted-foreground">
                                        {n.author ?? 'Unknown'} · {n.createdAt ? formatDate(n.createdAt, true) : ''}
                                        {n.revisions > 0 &&
                                            ` · edited${n.editor ? ` by ${n.editor}` : ''} (${n.revisions} earlier version${n.revisions > 1 ? 's' : ''})`}
                                    </p>
                                </div>
                                <div className="flex flex-wrap items-center gap-1">
                                    <Badge variant="muted">{n.categoryLabel}</Badge>
                                    {n.visibility !== 'general' && (
                                        <Badge variant={n.visibility === 'restricted' ? 'danger' : 'warning'}>
                                            {n.visibility === 'restricted' ? 'Restricted' : 'Academic staff'}
                                        </Badge>
                                    )}
                                    {n.canManage && (
                                        <>
                                            <NoteDialog base={base} categories={categories} visibilities={visibilities} note={n} />
                                            <ConfirmDialog
                                                trigger={
                                                    <Button size="sm" variant="outline" aria-label={`Delete ${n.title}`}>
                                                        <Trash2 className="size-4" />
                                                    </Button>
                                                }
                                                title="Delete note"
                                                description="The note is removed from the record. The deletion is recorded in the activity log."
                                                confirmLabel="Delete"
                                                destructive
                                                onConfirm={(_, close) =>
                                                    router.delete(`${base}/${n.id}`, { preserveScroll: true, onSuccess: close })
                                                }
                                            />
                                        </>
                                    )}
                                </div>
                            </div>
                            <p className="mt-2 text-sm whitespace-pre-line">{n.body}</p>
                            <div className="mt-2 flex flex-wrap gap-3 text-xs text-muted-foreground">
                                {n.followUpOn && <span>Follow up on {formatDate(n.followUpOn)}</span>}
                                {n.hasAttachment && (
                                    <a href={`${base}/${n.id}/attachment`} className="inline-flex items-center gap-1 hover:text-primary">
                                        <Paperclip className="size-3" /> {n.attachmentName}
                                    </a>
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function NoteDialog({ base, categories, visibilities, note }) {
    const form = useForm({
        title: note?.title ?? '',
        body: note?.body ?? '',
        category: note?.category ?? categories[0]?.value ?? 'general',
        visibility: note?.visibility ?? visibilities[0]?.value ?? 'general',
        follow_up_on: note?.followUpOn ?? '',
        attachment: null,
    });

    const submit = (close) => {
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                if (!note) form.reset();
                close();
            },
        };

        if (note) {
            form.transform(({ attachment: _attachment, ...data }) => data);
            form.put(`${base}/${note.id}`, options);
        } else {
            form.post(base, { ...options, forceFormData: true });
        }
    };

    return (
        <FormDialog
            trigger={
                note ? (
                    <Button size="sm" variant="outline" aria-label={`Edit ${note.title}`}>
                        <Pencil className="size-4" />
                    </Button>
                ) : (
                    <Button size="sm">
                        <Plus className="size-4" /> Add note
                    </Button>
                )
            }
            title={note ? 'Edit note' : 'Add note'}
            description={note ? 'The current version is kept in the note history.' : undefined}
            submitLabel={note ? 'Save' : 'Add note'}
            processing={form.processing}
            onSubmit={submit}
        >
            <TextField
                id="note-title"
                label="Title"
                required
                maxLength={150}
                value={form.data.title}
                onChange={(v) => form.setData('title', v)}
                error={form.errors.title}
            />
            <TextareaField
                id="note-body"
                label="Note"
                rows={5}
                maxLength={10000}
                value={form.data.body}
                onChange={(v) => form.setData('body', v)}
                error={form.errors.body}
            />
            <div className="grid gap-3 md:grid-cols-2">
                <SelectField
                    id="note-category"
                    label="Category"
                    options={categories}
                    value={form.data.category}
                    onChange={(v) => form.setData('category', v)}
                    error={form.errors.category}
                />
                <SelectField
                    id="note-visibility"
                    label="Who can read it"
                    options={visibilities}
                    value={form.data.visibility}
                    onChange={(v) => form.setData('visibility', v)}
                    error={form.errors.visibility}
                />
                <TextField
                    id="note-follow-up"
                    label="Follow-up date"
                    optional
                    type="date"
                    value={form.data.follow_up_on}
                    onChange={(v) => form.setData('follow_up_on', v)}
                    error={form.errors.follow_up_on}
                />
            </div>
            {!note && (
                <div className="space-y-1">
                    <input
                        type="file"
                        aria-label="Attachment"
                        accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx"
                        onChange={(e) => form.setData('attachment', e.target.files?.[0] ?? null)}
                    />
                    <InputError message={form.errors.attachment} />
                </div>
            )}
        </FormDialog>
    );
}
