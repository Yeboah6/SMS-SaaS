import { useForm } from '@inertiajs/react';

import { CheckboxGroup, SelectField, TextareaField, TextField, Toggle } from '@/components/forms/fields';
import { Button } from '@/components/ui/button';
import { titleCase } from '@/utils/format';

const DAY_LABELS = { mon: 'Mon', tue: 'Tue', wed: 'Wed', thu: 'Thu', fri: 'Fri', sat: 'Sat', sun: 'Sun' };
const CHANNEL_LABELS = { in_app: 'In-app', email: 'Email', sms: 'SMS' };
const REFERENCE_LABELS = { student_number: 'Student number', invoice_number: 'Invoice number', student_name: 'Student name' };
const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

/** Attendance, academic, financial or notification preferences, saved to the school's settings (PUT to `action`). */
export function PreferencesForm({ category, values, options, action, submitLabel = 'Save settings', secondary }) {
    const form = useForm({ ...values });
    const errors = form.errors;
    const text = (key) => form.data[key] ?? '';
    const list = (key) => form.data[key] ?? [];
    const flag = (key) => Boolean(form.data[key]);
    const set = (key, value) => form.setData(key, value);

    const submit = (event) => {
        event.preventDefault();
        form.put(action, { preserveScroll: true });
    };

    const channels = options.channels.map((c) => ({ value: c, label: CHANNEL_LABELS[c] ?? titleCase(c) }));

    return (
        <form className="space-y-5" onSubmit={submit}>
            {category === 'attendance' && (
                <>
                    <Toggle
                        id="tracking_enabled"
                        label="Track attendance"
                        description="When on, class registers and the staff register can be taken on the attendance days below."
                        checked={flag('tracking_enabled')}
                        onChange={(v) => set('tracking_enabled', v)}
                    />
                    <CheckboxGroup
                        id="days"
                        label="Attendance days"
                        options={options.weekdays.map((d) => ({ value: d, label: DAY_LABELS[d] ?? d }))}
                        value={list('days')}
                        onChange={(v) => set('days', v)}
                        error={errors.days}
                    />
                    <div className="grid gap-4 md:grid-cols-3">
                        <TextField
                            id="opening_time"
                            label="School opens"
                            type="time"
                            value={text('opening_time')}
                            onChange={(v) => set('opening_time', v || null)}
                            error={errors.opening_time}
                        />
                        <TextField
                            id="closing_time"
                            label="School closes"
                            type="time"
                            value={text('closing_time')}
                            onChange={(v) => set('closing_time', v || null)}
                            error={errors.closing_time}
                        />
                        <TextField
                            id="late_after_time"
                            label="Late after"
                            optional
                            type="time"
                            value={text('late_after_time')}
                            onChange={(v) => set('late_after_time', v || null)}
                            error={errors.late_after_time}
                        />
                        <TextField
                            id="recording_start_time"
                            label="Recording opens"
                            optional
                            type="time"
                            value={text('recording_start_time')}
                            onChange={(v) => set('recording_start_time', v || null)}
                            error={errors.recording_start_time}
                        />
                        <TextField
                            id="recording_cutoff_time"
                            label="Recording cut-off"
                            optional
                            type="time"
                            value={text('recording_cutoff_time')}
                            onChange={(v) => set('recording_cutoff_time', v || null)}
                            error={errors.recording_cutoff_time}
                        />
                    </div>
                    <CheckboxGroup
                        id="statuses"
                        label="Attendance statuses"
                        hint="Present and Absent are always available."
                        options={options.attendanceStatuses.map((s) => ({ value: s, label: titleCase(s) }))}
                        value={list('statuses')}
                        onChange={(v) => set('statuses', v)}
                        disabled={(v) => v === 'present' || v === 'absent'}
                        error={errors.statuses}
                    />
                    <Toggle
                        id="notifications_enabled"
                        label="Attendance notifications"
                        description="Lets the school alert parents when their child is marked absent. Choose the channels under Notifications."
                        checked={flag('notifications_enabled')}
                        onChange={(v) => set('notifications_enabled', v)}
                    />
                </>
            )}

            {category === 'finance' && (
                <>
                    <p className="rounded-xl bg-accent p-3 text-xs text-muted-foreground">
                        These settings are used by the school's fees: invoice and receipt numbers, the payment reference and what students
                        see. They are separate from the platform subscription you pay.
                    </p>
                    <div className="grid gap-4 md:grid-cols-2">
                        <TextField
                            id="currency"
                            label="Default currency"
                            required
                            maxLength={3}
                            value={text('currency')}
                            onChange={(v) => set('currency', v.toUpperCase())}
                            error={errors.currency}
                        />
                        <SelectField
                            id="payment_reference"
                            label="Fee payment reference"
                            value={text('payment_reference')}
                            onChange={(v) => set('payment_reference', v)}
                            options={options.referencePreferences.map((r) => ({ value: r, label: REFERENCE_LABELS[r] ?? titleCase(r) }))}
                            error={errors.payment_reference}
                        />
                        <TextField
                            id="invoice_prefix"
                            label="Invoice number prefix"
                            optional
                            maxLength={10}
                            placeholder="FEE"
                            value={text('invoice_prefix')}
                            onChange={(v) => set('invoice_prefix', v.toUpperCase() || null)}
                            error={errors.invoice_prefix}
                        />
                        <TextField
                            id="invoice_number_digits"
                            label="Invoice number digits"
                            type="number"
                            min={3}
                            max={10}
                            value={String(form.data.invoice_number_digits ?? '')}
                            onChange={(v) => set('invoice_number_digits', v === '' ? null : Number(v))}
                            error={errors.invoice_number_digits}
                        />
                        <TextField
                            id="receipt_prefix"
                            label="Receipt number prefix"
                            optional
                            maxLength={10}
                            placeholder="RCP"
                            value={text('receipt_prefix')}
                            onChange={(v) => set('receipt_prefix', v.toUpperCase() || null)}
                            error={errors.receipt_prefix}
                        />
                        <SelectField
                            id="financial_year_start_month"
                            label="Financial year starts in"
                            optional
                            placeholder="Not set"
                            value={
                                form.data.financial_year_start_month === null || form.data.financial_year_start_month === undefined
                                    ? ''
                                    : String(form.data.financial_year_start_month)
                            }
                            onChange={(v) => set('financial_year_start_month', v === '' ? null : Number(v))}
                            options={MONTHS.map((m, i) => ({ value: String(i + 1), label: m }))}
                            error={errors.financial_year_start_month}
                        />
                    </div>
                    <TextareaField
                        id="payment_instructions"
                        label="Fee payment instructions"
                        optional
                        maxLength={2000}
                        hint="Shown to parents with fee invoices (bank, Mobile Money, office hours)."
                        value={text('payment_instructions')}
                        onChange={(v) => set('payment_instructions', v || null)}
                        error={errors.payment_instructions}
                    />
                    <TextField
                        id="receipt_footer"
                        label="Receipt footer"
                        optional
                        maxLength={500}
                        value={text('receipt_footer')}
                        onChange={(v) => set('receipt_footer', v || null)}
                        error={errors.receipt_footer}
                    />
                    <Toggle
                        id="receipt_show_logo"
                        label="Show the school logo on receipts"
                        checked={flag('receipt_show_logo')}
                        onChange={(v) => set('receipt_show_logo', v)}
                    />
                    <Toggle
                        id="show_fees_to_students"
                        label="Show fees to students"
                        description="Students see their own fee balance, invoices and receipts in the student portal. Parents always see their children's fees."
                        checked={flag('show_fees_to_students')}
                        onChange={(v) => set('show_fees_to_students', v)}
                    />
                </>
            )}

            {category === 'academics' && (
                <>
                    <Toggle
                        id="shared_subject_teaching"
                        label="Allow shared subject teaching"
                        description="More than one teacher may hold the same subject in the same class or stream at the same time."
                        checked={flag('shared_subject_teaching')}
                        onChange={(v) => set('shared_subject_teaching', v)}
                    />
                    <Toggle
                        id="publish_incomplete_results"
                        label="Allow publishing incomplete results"
                        description="Staff who publish results may publish with missing marks, giving a reason that is recorded. When off, every mark is needed."
                        checked={flag('publish_incomplete_results')}
                        onChange={(v) => set('publish_incomplete_results', v)}
                    />
                    <Toggle
                        id="show_positions"
                        label="Show positions"
                        description="Class and subject positions on results and report cards."
                        checked={flag('show_positions')}
                        onChange={(v) => set('show_positions', v)}
                    />
                    <div className="grid gap-4 md:grid-cols-2">
                        <TextField
                            id="promotion_minimum_average"
                            label="Promotion: minimum average (%)"
                            optional
                            type="number"
                            min={1}
                            max={100}
                            hint="Students below this are flagged in the promotion preview. Leave blank to not check."
                            value={text('promotion_minimum_average')}
                            onChange={(v) => set('promotion_minimum_average', v === '' ? null : v)}
                            error={errors.promotion_minimum_average}
                        />
                        <TextField
                            id="promotion_minimum_attendance"
                            label="Promotion: minimum attendance (%)"
                            optional
                            type="number"
                            min={1}
                            max={100}
                            hint="Students below this are flagged in the promotion preview. Leave blank to not check."
                            value={text('promotion_minimum_attendance')}
                            onChange={(v) => set('promotion_minimum_attendance', v === '' ? null : v)}
                            error={errors.promotion_minimum_attendance}
                        />
                    </div>
                </>
            )}

            {category === 'notifications' && (
                <>
                    <div className="grid gap-3 md:grid-cols-3">
                        <Toggle
                            id="in_app_enabled"
                            label="In-app notifications"
                            checked={flag('in_app_enabled')}
                            onChange={(v) => set('in_app_enabled', v)}
                        />
                        <Toggle
                            id="email_enabled"
                            label="Email notifications"
                            checked={flag('email_enabled')}
                            onChange={(v) => set('email_enabled', v)}
                        />
                        <Toggle
                            id="sms_enabled"
                            label="SMS notifications"
                            description="Texts are sent only when a text message provider is set up. Each text uses the school's SMS credits."
                            checked={flag('sms_enabled')}
                            onChange={(v) => set('sms_enabled', v)}
                        />
                    </div>
                    <CheckboxGroup
                        id="parent_channels"
                        label="How to reach parents"
                        options={channels}
                        value={list('parent_channels')}
                        onChange={(v) => set('parent_channels', v)}
                        error={errors.parent_channels}
                    />
                    <Toggle
                        id="attendance_alerts_enabled"
                        label="Attendance alerts"
                        checked={flag('attendance_alerts_enabled')}
                        onChange={(v) => set('attendance_alerts_enabled', v)}
                    />
                    <CheckboxGroup
                        id="attendance_alert_channels"
                        label="Attendance alert channels"
                        options={channels}
                        value={list('attendance_alert_channels')}
                        onChange={(v) => set('attendance_alert_channels', v)}
                        error={errors.attendance_alert_channels}
                    />
                    <Toggle
                        id="announcements_enabled"
                        label="General school announcements"
                        checked={flag('announcements_enabled')}
                        onChange={(v) => set('announcements_enabled', v)}
                    />
                    <CheckboxGroup
                        id="announcement_channels"
                        label="Announcement channels"
                        options={channels}
                        value={list('announcement_channels')}
                        onChange={(v) => set('announcement_channels', v)}
                        error={errors.announcement_channels}
                    />
                    <div className="grid gap-4 md:grid-cols-2">
                        <TextField
                            id="contact_email"
                            label="Notification contact email"
                            optional
                            type="email"
                            value={text('contact_email')}
                            onChange={(v) => set('contact_email', v || null)}
                            error={errors.contact_email}
                        />
                        <TextField
                            id="contact_phone"
                            label="Notification contact phone"
                            optional
                            type="tel"
                            value={text('contact_phone')}
                            onChange={(v) => set('contact_phone', v || null)}
                            error={errors.contact_phone}
                        />
                    </div>
                </>
            )}

            <div className="flex flex-wrap justify-end gap-2">
                {secondary}
                <Button type="submit" disabled={form.processing}>
                    {form.processing ? 'Saving…' : submitLabel}
                </Button>
            </div>
        </form>
    );
}
