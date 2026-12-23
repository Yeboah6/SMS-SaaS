import { Link, useForm } from '@inertiajs/react';

import { SelectField, TextareaField, TextField, Toggle } from '@/components/forms/fields';
import { Button } from '@/components/ui/button';

/** Parent contact record. Possible duplicates (same phone or email) are reported by the server. */
export function GuardianForm({ guardian, options }) {
    const form = useForm({
        first_name: guardian?.firstName ?? '',
        middle_name: guardian?.middleName ?? '',
        last_name: guardian?.lastName ?? '',
        gender: guardian?.gender ?? '',
        phone: guardian?.phone ?? '',
        alternative_phone: guardian?.alternativePhone ?? '',
        email: guardian?.email ?? '',
        address_line: guardian?.addressLine ?? '',
        city: guardian?.city ?? '',
        occupation: guardian?.occupation ?? '',
        preferred_contact_method: guardian?.preferredContactMethod ?? 'phone',
        notes: guardian?.notes ?? '',
        confirm_duplicate: false,
    });
    const set = (key) => (value) => form.setData((previous) => ({ ...previous, [key]: value }));

    const submit = (event) => {
        event.preventDefault();

        if (guardian?.id) {
            form.put(`/school/parents/${guardian.id}`);
        } else {
            form.post('/school/parents');
        }
    };

    return (
        <form className="space-y-6" onSubmit={submit}>
            <div className="grid gap-4 md:grid-cols-3">
                <TextField
                    id="first_name"
                    label="First name"
                    required
                    maxLength={60}
                    value={form.data.first_name}
                    onChange={set('first_name')}
                    error={form.errors.first_name}
                />
                <TextField
                    id="middle_name"
                    label="Middle name"
                    optional
                    maxLength={60}
                    value={form.data.middle_name}
                    onChange={set('middle_name')}
                    error={form.errors.middle_name}
                />
                <TextField
                    id="last_name"
                    label="Last name"
                    required
                    maxLength={60}
                    value={form.data.last_name}
                    onChange={set('last_name')}
                    error={form.errors.last_name}
                />
                <SelectField
                    id="gender"
                    label="Gender"
                    optional
                    placeholder="Not specified"
                    options={options.genders}
                    value={form.data.gender}
                    onChange={set('gender')}
                    error={form.errors.gender}
                />
                <TextField
                    id="phone"
                    label="Phone"
                    required
                    type="tel"
                    maxLength={32}
                    value={form.data.phone}
                    onChange={set('phone')}
                    error={form.errors.phone}
                />
                <TextField
                    id="alternative_phone"
                    label="Alternative phone"
                    optional
                    type="tel"
                    maxLength={32}
                    value={form.data.alternative_phone}
                    onChange={set('alternative_phone')}
                    error={form.errors.alternative_phone}
                />
                <TextField
                    id="email"
                    label="Email"
                    optional
                    type="email"
                    value={form.data.email}
                    onChange={set('email')}
                    error={form.errors.email}
                />
                <SelectField
                    id="preferred_contact_method"
                    label="Preferred contact method"
                    options={options.contactMethods}
                    value={form.data.preferred_contact_method}
                    onChange={set('preferred_contact_method')}
                    error={form.errors.preferred_contact_method}
                />
                <TextField
                    id="occupation"
                    label="Occupation"
                    optional
                    maxLength={100}
                    value={form.data.occupation}
                    onChange={set('occupation')}
                    error={form.errors.occupation}
                />
                <TextField
                    id="address_line"
                    label="Address"
                    optional
                    value={form.data.address_line}
                    onChange={set('address_line')}
                    error={form.errors.address_line}
                />
                <TextField id="city" label="City / town" optional value={form.data.city} onChange={set('city')} error={form.errors.city} />
            </div>
            <TextareaField
                id="notes"
                label="Notes"
                optional
                rows={3}
                maxLength={1000}
                value={form.data.notes}
                onChange={set('notes')}
                error={form.errors.notes}
            />
            {form.errors.phone && (
                <Toggle
                    id="confirm_duplicate"
                    label="This is a different person"
                    description="Save a separate parent record even though the phone number or email is already recorded."
                    checked={form.data.confirm_duplicate}
                    onChange={(v) => form.setData('confirm_duplicate', v)}
                />
            )}
            <div className="flex justify-end gap-2 border-t pt-4">
                <Button variant="outline" asChild>
                    <Link href={guardian?.id ? `/school/parents/${guardian.id}` : '/school/parents'}>Cancel</Link>
                </Button>
                <Button type="submit" disabled={form.processing}>
                    {form.processing ? 'Saving…' : 'Save'}
                </Button>
            </div>
        </form>
    );
}
