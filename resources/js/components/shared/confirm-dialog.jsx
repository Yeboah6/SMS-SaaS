import { useState } from 'react';
import { InputError } from '@/components/shared/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';

/** Confirmation step for sensitive actions, optionally collecting a reason. */
export function ConfirmDialog({
    trigger,
    title,
    description,
    confirmLabel,
    destructive = false,
    requireReason = false,
    processing = false,
    error,
    onConfirm,
}) {
    const [open, setOpen] = useState(false);
    const [reason, setReason] = useState('');
    const tooShort = requireReason && reason.trim().length < 5;

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>
                {requireReason && (
                    <div className="space-y-2">
                        <Label htmlFor="confirm-reason">Reason</Label>
                        <textarea
                            id="confirm-reason"
                            className="field min-h-24 w-full !py-3"
                            value={reason}
                            onChange={(event) => setReason(event.target.value)}
                            maxLength={500}
                        />
                        <InputError message={error} />
                    </div>
                )}
                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="outline">Cancel</Button>
                    </DialogClose>
                    <Button
                        variant={destructive ? 'destructive' : 'default'}
                        disabled={processing || tooShort}
                        onClick={() =>
                            onConfirm(reason.trim(), () => {
                                setOpen(false);
                                setReason('');
                            })
                        }
                    >
                        {processing ? 'Please wait…' : confirmLabel}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
