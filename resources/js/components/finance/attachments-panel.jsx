import { useForm } from '@inertiajs/react';
import { Paperclip } from 'lucide-react';

import { TextField } from '@/components/forms/fields';
import { InputError } from '@/components/shared/input-error';
import { Panel } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { fileSize, formatDate } from '@/utils/format';

/** Supporting documents (receipts, supplier invoices) of an expense or purchase. Files are stored privately. */
export function AttachmentsPanel({ attachments, uploadUrl, canAttach }) {
    const form = useForm({ title: '', file: null });

    const submit = (event) => {
        event.preventDefault();
        form.post(uploadUrl, { preserveScroll: true, forceFormData: true, onSuccess: () => form.reset() });
    };

    return (
        <Panel title="Supporting documents">
            {attachments.length === 0 ? (
                <p className="text-xs text-muted-foreground">No documents yet.</p>
            ) : (
                <ul className="divide-y">
                    {attachments.map((a) => (
                        <li key={a.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                            <div className="min-w-0">
                                <a href={a.url} className="font-medium hover:text-primary">
                                    <Paperclip className="mr-1 inline size-3.5" />
                                    {a.title}
                                </a>
                                <p className="text-xs text-muted-foreground">
                                    {a.name} · {fileSize(a.size)} · {a.uploadedBy ?? '—'} · {formatDate(a.uploadedAt)}
                                </p>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            {canAttach && (
                <form onSubmit={submit} className="mt-4 space-y-3 border-t pt-4">
                    <TextField
                        id="attachment-title"
                        label="Title"
                        value={form.data.title}
                        onChange={(v) => form.setData('title', v)}
                        error={form.errors.title}
                        maxLength={150}
                        required
                    />
                    <div className="space-y-2">
                        <input
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png,.webp"
                            className="field"
                            aria-label="File"
                            onChange={(event) => form.setData('file', event.target.files?.[0] ?? null)}
                        />
                        <InputError message={form.errors.file} />
                    </div>
                    <Button type="submit" size="sm" disabled={form.processing || !form.data.file}>
                        {form.processing ? 'Uploading…' : 'Add document'}
                    </Button>
                </form>
            )}
        </Panel>
    );
}
