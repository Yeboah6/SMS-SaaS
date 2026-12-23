import { router } from '@inertiajs/react';
import { Camera } from 'lucide-react';
import { useRef } from 'react';

/** Photo or initials, with an upload button for staff allowed to change it. */
export function PersonPhoto({ base, name, hasPhoto, canChange }) {
    const input = useRef(null);
    const initials = name
        .split(' ')
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0])
        .join('')
        .toUpperCase();

    return (
        <div className="relative size-16 shrink-0">
            {hasPhoto ? (
                <img src={`${base}/photo`} alt={name} className="size-16 rounded-2xl object-cover" />
            ) : (
                <div className="flex size-16 items-center justify-center rounded-2xl bg-accent text-lg font-semibold text-primary">
                    {initials}
                </div>
            )}
            {canChange && (
                <>
                    <button
                        type="button"
                        className="absolute -right-1 -bottom-1 rounded-full border bg-background p-1.5 shadow-sm"
                        aria-label="Change photo"
                        onClick={() => input.current?.click()}
                    >
                        <Camera className="size-3.5" />
                    </button>
                    <input
                        ref={input}
                        type="file"
                        accept="image/png,image/jpeg,image/webp"
                        className="hidden"
                        onChange={(e) =>
                            e.target.files?.[0] &&
                            router.post(`${base}/photo`, { photo: e.target.files[0] }, { forceFormData: true, preserveScroll: true })
                        }
                    />
                </>
            )}
        </div>
    );
}
