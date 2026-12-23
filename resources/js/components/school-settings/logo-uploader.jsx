import { router, useForm } from '@inertiajs/react';
import { ImageUp, Trash2 } from 'lucide-react';
import { InputError } from '@/components/shared/input-error';
import { Button } from '@/components/ui/button';

/** Uploads the school logo straight away (PNG, JPG or WebP, at most 1 MB and 1000 × 1000 px). */
export function LogoUploader({ logoUrl, name }) {
    const form = useForm({ logo: null });

    const upload = (file) => {
        if (!file) return;
        form.transform(() => ({ logo: file }));
        form.post('/school/settings/branding/logo', { forceFormData: true, preserveScroll: true, onFinish: () => form.reset() });
    };

    return (
        <div className="flex flex-wrap items-center gap-4">
            {logoUrl ? (
                <img src={logoUrl} alt={`${name} logo`} className="size-20 rounded-2xl border object-cover" />
            ) : (
                <div className="grid size-20 place-items-center rounded-2xl border border-dashed text-xs text-muted-foreground">
                    No logo
                </div>
            )}
            <div className="space-y-2">
                <div className="flex flex-wrap gap-2">
                    <Button asChild variant="outline" size="sm">
                        <label className="cursor-pointer">
                            <ImageUp />
                            {form.processing ? 'Uploading…' : logoUrl ? 'Replace logo' : 'Upload logo'}
                            <input
                                type="file"
                                accept="image/png,image/jpeg,image/webp"
                                className="sr-only"
                                disabled={form.processing}
                                onChange={(event) => upload(event.target.files?.[0] ?? null)}
                            />
                        </label>
                    </Button>
                    {logoUrl && (
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => router.delete('/school/settings/branding/logo', { preserveScroll: true })}
                        >
                            <Trash2 />
                            Remove
                        </Button>
                    )}
                </div>
                <p className="text-xs text-muted-foreground">PNG, JPG or WebP, square works best. At most 1 MB and 1000 × 1000 pixels.</p>
                <InputError message={form.errors.logo} />
            </div>
        </div>
    );
}
