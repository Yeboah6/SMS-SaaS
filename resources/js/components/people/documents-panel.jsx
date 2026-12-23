import { router, useForm } from '@inertiajs/react';
import { Download, Trash2, Upload } from 'lucide-react';
import { SelectField, TextField } from '@/components/forms/fields';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { InputError } from '@/components/shared/input-error';
import { Button } from '@/components/ui/button';
import { fileSize, formatDate } from '@/utils/format';
import { FormDialog } from './form-dialog';

/** Private documents: uploaded to school storage, downloaded only through the authorised route. */
export function DocumentsPanel({ base, documents, types, canManage }) {
    const form = useForm({ type: types[0]?.value ?? '', title: '', file: null });

    return (
        <section className="panel space-y-4">
            <div className="flex items-center justify-between gap-3">
                <div>
                    <h2 className="panel-title">Documents</h2>
                    <p className="text-xs text-muted-foreground">Stored privately. Each download is recorded in the activity log.</p>
                </div>
                {canManage && (
                    <FormDialog
                        trigger={
                            <Button size="sm">
                                <Upload className="size-4" /> Upload
                            </Button>
                        }
                        title="Upload document"
                        description="PDF, Word or image files."
                        submitLabel="Upload"
                        processing={form.processing}
                        onSubmit={(close) =>
                            form.post(`${base}/documents`, {
                                forceFormData: true,
                                preserveScroll: true,
                                onSuccess: () => {
                                    form.reset();
                                    close();
                                },
                            })
                        }
                    >
                        <SelectField
                            id="doc-type"
                            label="Type"
                            options={types}
                            value={form.data.type}
                            onChange={(v) => form.setData('type', v)}
                            error={form.errors.type}
                        />
                        <TextField
                            id="doc-title"
                            label="Title"
                            required
                            maxLength={150}
                            value={form.data.title}
                            onChange={(v) => form.setData('title', v)}
                            error={form.errors.title}
                        />
                        <div className="space-y-2">
                            <input
                                type="file"
                                aria-label="File"
                                accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx"
                                onChange={(e) => form.setData('file', e.target.files?.[0] ?? null)}
                            />
                            <InputError message={form.errors.file} />
                        </div>
                    </FormDialog>
                )}
            </div>
            {documents.length === 0 ? (
                <p className="text-xs text-muted-foreground">No documents yet.</p>
            ) : (
                <ul className="divide-y">
                    {documents.map((d) => (
                        <li key={d.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                            <div className="min-w-0">
                                <p className="truncate font-medium">{d.title}</p>
                                <p className="text-xs text-muted-foreground">
                                    {d.type} · {d.name} · {fileSize(d.size)} · {d.uploadedBy ?? 'Unknown'}{' '}
                                    {d.uploadedAt ? `· ${formatDate(d.uploadedAt)}` : ''}
                                </p>
                            </div>
                            <div className="flex shrink-0 gap-1">
                                <Button size="sm" variant="outline" asChild>
                                    <a href={`${base}/documents/${d.id}`} aria-label={`Download ${d.title}`}>
                                        <Download className="size-4" />
                                    </a>
                                </Button>
                                {canManage && (
                                    <ConfirmDialog
                                        trigger={
                                            <Button size="sm" variant="outline" aria-label={`Delete ${d.title}`}>
                                                <Trash2 className="size-4" />
                                            </Button>
                                        }
                                        title="Delete document"
                                        description="The document is removed from the record. The deletion is recorded."
                                        confirmLabel="Delete"
                                        destructive
                                        onConfirm={(_, close) =>
                                            router.delete(`${base}/documents/${d.id}`, { preserveScroll: true, onSuccess: close })
                                        }
                                    />
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
