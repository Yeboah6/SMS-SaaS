import { useForm } from '@inertiajs/react';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { titleCase } from '@/utils/format';
import { planPrice } from './panels';

/**
 * Chooses a plan (and frequency) and posts the request. The server decides every amount: nothing the browser sends
 * here is trusted as a price, except an agreed custom-plan price from a platform user allowed to set commercial terms.
 */
export function PlanRequestDialog({
    trigger,
    title,
    description,
    url,
    plans,
    confirmLabel,
    withFrequency = false,
    withTerms = false,
    withPrice = false,
    defaultPlan,
}) {
    const [open, setOpen] = useState(false);
    const form = useForm({
        plan: defaultPlan ?? plans[0]?.publicId ?? '',
        billing_frequency: 'monthly',
        student_capacity: '',
        sms_allowance: '',
        storage_quota_mb: '',
        price: '',
    });
    const plan = plans.find((p) => p.publicId === form.data.plan);
    const custom = withTerms && plan?.customCapacity;

    const submit = (event) => {
        event.preventDefault();
        form.transform((data) => {
            const payload = { plan: data.plan };

            if (withFrequency) payload.billing_frequency = data.billing_frequency;
            if (custom) {
                ['student_capacity', 'sms_allowance', 'storage_quota_mb'].forEach((key) => {
                    if (data[key] !== '') payload[key] = data[key];
                });
                if (withPrice && data.price !== '') payload.price = data.price;
            }

            return payload;
        });
        form.post(url, {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                form.reset();
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent>
                <form onSubmit={submit}>
                    <DialogHeader>
                        <DialogTitle>{title}</DialogTitle>
                        <DialogDescription>{description}</DialogDescription>
                    </DialogHeader>
                    <div className="my-4 space-y-3">
                        <div className="space-y-1">
                            <Label htmlFor="request-plan">Plan</Label>
                            <select
                                id="request-plan"
                                className="field w-full"
                                value={form.data.plan}
                                onChange={(e) => form.setData('plan', e.target.value)}
                            >
                                {plans.map((option) => (
                                    <option key={option.publicId} value={option.publicId}>
                                        {option.name}
                                    </option>
                                ))}
                            </select>
                            <InputError message={form.errors.plan} />
                        </div>
                        {withFrequency && (
                            <div className="space-y-1">
                                <Label htmlFor="request-frequency">Billing frequency</Label>
                                <select
                                    id="request-frequency"
                                    className="field w-full"
                                    value={form.data.billing_frequency}
                                    onChange={(e) => form.setData('billing_frequency', e.target.value)}
                                >
                                    {['monthly', 'termly', 'annual'].map((frequency) => (
                                        <option key={frequency} value={frequency}>
                                            {titleCase(frequency)} — {plan ? planPrice(plan, frequency) : ''}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={form.errors.billing_frequency} />
                            </div>
                        )}
                        {custom && (
                            <div className="grid gap-3 sm:grid-cols-3">
                                {[
                                    ['student_capacity', 'Student capacity'],
                                    ['sms_allowance', 'SMS per term'],
                                    ['storage_quota_mb', 'Storage (MB)'],
                                ].map(([key, label]) => (
                                    <div key={key} className="space-y-1">
                                        <Label htmlFor={`request-${key}`}>{label}</Label>
                                        <Input
                                            id={`request-${key}`}
                                            inputMode="numeric"
                                            value={form.data[key]}
                                            onChange={(e) => form.setData(key, e.target.value)}
                                        />
                                        <InputError message={form.errors[key]} />
                                    </div>
                                ))}
                            </div>
                        )}
                        {custom && withPrice && (
                            <div className="space-y-1">
                                <Label htmlFor="request-price">
                                    Agreed price per billing period (leave empty to use the configured plan price)
                                </Label>
                                <Input
                                    id="request-price"
                                    inputMode="decimal"
                                    placeholder="0.00"
                                    value={form.data.price}
                                    onChange={(e) => form.setData('price', e.target.value)}
                                />
                                <InputError message={form.errors.price} />
                            </div>
                        )}
                        {/* Errors the server reports against something not shown as a field (e.g. the subscription state). */}
                        <InputError message={Object.entries(form.errors).find(([key]) => !(key in form.data))?.[1]} />
                    </div>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button type="submit" disabled={form.processing || !form.data.plan}>
                            {form.processing ? 'Please wait…' : confirmLabel}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Requests an add-on. The amount is calculated and stored by the server; the add-on activates only after payment. */
export function AddonRequestDialog({ trigger, url, addons, currency }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ addon: addons[0]?.publicId ?? '', quantity: '1' });
    const addon = addons.find((a) => a.publicId === form.data.addon);
    const prices = addon ? Object.entries(addon.prices) : [];

    const submit = (event) => {
        event.preventDefault();
        form.post(url, {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                form.reset();
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent>
                <form onSubmit={submit}>
                    <DialogHeader>
                        <DialogTitle>Request an add-on</DialogTitle>
                        <DialogDescription>
                            A payment request is created. The add-on becomes active only after the payment is confirmed.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="my-4 space-y-3">
                        <div className="space-y-1">
                            <Label htmlFor="addon-choice">Add-on</Label>
                            <select
                                id="addon-choice"
                                className="field w-full"
                                value={form.data.addon}
                                onChange={(e) => form.setData('addon', e.target.value)}
                            >
                                {addons.map((option) => (
                                    <option key={option.publicId} value={option.publicId}>
                                        {option.name} ({option.typeLabel})
                                    </option>
                                ))}
                            </select>
                            <InputError message={form.errors.addon} />
                        </div>
                        {addon && (
                            <p className="text-[11px] text-muted-foreground">
                                {addon.unitQuantity && addon.unitLabel
                                    ? `Each unit adds ${addon.unitQuantity.toLocaleString('en-GB')} ${addon.unitLabel}. `
                                    : ''}
                                {prices.length === 0
                                    ? 'No price is configured yet, so this add-on cannot be requested.'
                                    : `Price per unit: ${prices.map(([key, amount]) => `${titleCase(key)} ${currency} ${amount}`).join(', ')}.`}
                                {addon.recurring ? ' Prorated to the end of the current period, then renews with the subscription.' : ''}
                            </p>
                        )}
                        <div className="space-y-1">
                            <Label htmlFor="addon-quantity">Quantity</Label>
                            <Input
                                id="addon-quantity"
                                type="number"
                                min={1}
                                max={addon?.maxPerPurchase ?? 1000}
                                value={form.data.quantity}
                                onChange={(e) => form.setData('quantity', e.target.value)}
                            />
                            <InputError message={form.errors.quantity} />
                        </div>
                    </div>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button type="submit" disabled={form.processing || !addon || prices.length === 0}>
                            {form.processing ? 'Please wait…' : 'Request add-on'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
