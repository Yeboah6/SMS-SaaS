import { Head, useForm } from '@inertiajs/react';

import { SelectField, TextField, Toggle } from '@/components/forms/fields';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';

/**
 * The SMS policy. The allowance per term itself is set on each plan; this decides how credits are charged and what
 * happens to an allowance that is not used up. No secrets here.
 */
export default function SmsSettings({ settings, can }) {
    const form = useForm({
        credits_per_segment: String(settings.credits_per_segment),
        refund_undelivered: settings.refund_undelivered,
        allowance_expiry: settings.allowance_expiry,
        allowance_during_trial: settings.allowance_during_trial,
        automatic_max_segments: String(settings.automatic_max_segments),
        bulk_max_segments: String(settings.bulk_max_segments),
        bulk_max_recipients: String(settings.bulk_max_recipients),
        delivery_report_window_hours: String(settings.delivery_report_window_hours),
    });
    const readOnly = !can.manage;
    const field = (key, label, hint) => (
        <TextField
            id={key}
            label={label}
            inputMode="numeric"
            value={form.data[key]}
            onChange={(v) => form.setData(key, v)}
            error={form.errors[key]}
            hint={hint}
            disabled={readOnly}
        />
    );

    return (
        <>
            <Head title="SMS policy" />
            <PageHeader
                title="SMS policy"
                description="How texts are charged, what happens to unused term allowances, and the limits of a send."
                breadcrumbs={[{ title: 'Platform' }, { title: 'SMS', href: '/platform/sms' }, { title: 'Policy' }]}
            />
            <form
                className="grid max-w-4xl gap-4 lg:grid-cols-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.put('/platform/sms/settings', { preserveScroll: true });
                }}
            >
                <section className="panel space-y-4">
                    <h2 className="panel-title">Charging</h2>
                    {field('credits_per_segment', 'Credits per SMS segment')}
                    <Toggle
                        id="refund_undelivered"
                        label="Return credits for undelivered texts"
                        description="When off, a text the provider accepted stays charged even if it is later reported as not delivered. Refused texts are always returned."
                        checked={form.data.refund_undelivered}
                        onChange={(v) => !readOnly && form.setData('refund_undelivered', v)}
                        error={form.errors.refund_undelivered}
                    />
                </section>
                <section className="panel space-y-4">
                    <h2 className="panel-title">Term allowance</h2>
                    <SelectField
                        id="allowance_expiry"
                        label="Unused allowance at the end of a term"
                        value={form.data.allowance_expiry}
                        options={[
                            { value: 'term_end', label: 'Expires when the term ends (default)' },
                            { value: 'carry_over', label: 'Carries over to the next term' },
                        ]}
                        onChange={(v) => !readOnly && form.setData('allowance_expiry', v)}
                        error={form.errors.allowance_expiry}
                        hint="A term ends when the school closes it or moves to the next term, or after its end date. Purchased credits never expire. Expiry is recorded in each school's ledger."
                    />
                    <Toggle
                        id="allowance_during_trial"
                        label="Give the allowance during a free trial"
                        checked={form.data.allowance_during_trial}
                        onChange={(v) => !readOnly && form.setData('allowance_during_trial', v)}
                        error={form.errors.allowance_during_trial}
                    />
                </section>
                <section className="panel space-y-4 lg:col-span-2">
                    <h2 className="panel-title">Limits</h2>
                    <div className="grid gap-4 sm:grid-cols-2">
                        {field('automatic_max_segments', 'Longest automatic text (segments)', 'Alerts and reminders are shortened to fit.')}
                        {field('bulk_max_segments', 'Longest bulk text (segments)')}
                        {field('bulk_max_recipients', 'Most numbers in one bulk send')}
                        {field(
                            'delivery_report_window_hours',
                            'Wait for a delivery report (hours)',
                            'After this, the delivery is recorded as not reported.',
                        )}
                    </div>
                </section>
                {can.manage && (
                    <div className="flex justify-end lg:col-span-2">
                        <Button type="submit" disabled={form.processing}>
                            Save policy
                        </Button>
                    </div>
                )}
            </form>
        </>
    );
}
