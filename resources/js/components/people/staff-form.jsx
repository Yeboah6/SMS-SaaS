import { Link, useForm } from '@inertiajs/react';

import { SelectField, TextareaField, TextField, Toggle } from '@/components/forms/fields';
import { Button } from '@/components/ui/button';

/** Teacher or staff record. Creating it never creates a login account; that is offered separately by invitation. */
export function StaffForm({ category, member, options, numberExample, identityDomain }) {
    const teaching = category.value === 'teaching';
    const form = useForm({
        staff_number: member?.staffNumber ?? '',
        first_name: member?.firstName ?? '',
        middle_name: member?.middleName ?? '',
        last_name: member?.lastName ?? '',
        gender: member?.gender ?? '',
        date_of_birth: member?.dateOfBirth ?? '',
        phone: member?.phone ?? '',
        email: member?.email ?? '',
        address_line: member?.addressLine ?? '',
        city: member?.city ?? '',
        region: member?.region ?? '',
        employment_date: member?.employmentDate ?? '',
        employment_type: member?.employmentTypeValue ?? 'full_time',
        job_title: member?.jobTitle ?? (teaching ? 'Teacher' : ''),
        department: member?.department ?? '',
        qualifications: member?.qualifications ?? '',
        certifications: member?.certifications ?? '',
        previous_experience: member?.previousExperience ?? '',
        specializations: (member?.specializations ?? []).join(', '),
        emergency_contact_name: member?.emergencyContactName ?? '',
        emergency_contact_phone: member?.emergencyContactPhone ?? '',
        emergency_contact_relationship: member?.emergencyContactRelationship ?? '',
        notes: member?.notes ?? '',
        create_identity: false,
    });
    const errors = form.errors;
    const set = (key) => (value) => form.setData((previous) => ({ ...previous, [key]: value }));

    const submit = (event) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            specializations: data.specializations
                .split(',')
                .map((s) => s.trim())
                .filter(Boolean),
        }));

        if (member?.id) {
            form.put(`${category.base}/${member.id}`);
        } else {
            form.post(category.base);
        }
    };

    return (
        <form className="space-y-8" onSubmit={submit}>
            <section className="grid gap-4 md:grid-cols-3">
                <TextField
                    id="first_name"
                    label="First name"
                    required
                    maxLength={60}
                    value={form.data.first_name}
                    onChange={set('first_name')}
                    error={errors.first_name}
                />
                <TextField
                    id="middle_name"
                    label="Middle name"
                    optional
                    maxLength={60}
                    value={form.data.middle_name}
                    onChange={set('middle_name')}
                    error={errors.middle_name}
                />
                <TextField
                    id="last_name"
                    label="Last name"
                    required
                    maxLength={60}
                    value={form.data.last_name}
                    onChange={set('last_name')}
                    error={errors.last_name}
                />
                <SelectField
                    id="gender"
                    label="Gender"
                    optional
                    placeholder="Not specified"
                    options={options.genders}
                    value={form.data.gender}
                    onChange={set('gender')}
                    error={errors.gender}
                />
                <TextField
                    id="date_of_birth"
                    label="Date of birth"
                    optional
                    type="date"
                    value={form.data.date_of_birth}
                    onChange={set('date_of_birth')}
                    error={errors.date_of_birth}
                />
                <TextField
                    id="staff_number"
                    label="Staff ID"
                    optional
                    maxLength={30}
                    hint={
                        member
                            ? undefined
                            : `Leave empty to generate one${numberExample ? ` (e.g. ${numberExample})` : ''}, or enter an existing ID such as a government staff number.`
                    }
                    value={form.data.staff_number}
                    onChange={(v) => form.setData('staff_number', v.toUpperCase())}
                    error={errors.staff_number}
                />
                <TextField
                    id="phone"
                    label="Phone"
                    optional
                    type="tel"
                    maxLength={32}
                    value={form.data.phone}
                    onChange={set('phone')}
                    error={errors.phone}
                />
                <TextField
                    id="email"
                    label="Personal email"
                    optional
                    type="email"
                    hint="The person's real email address, used for invitations."
                    value={form.data.email}
                    onChange={set('email')}
                    error={errors.email}
                />
                <TextField
                    id="address_line"
                    label="Address"
                    optional
                    value={form.data.address_line}
                    onChange={set('address_line')}
                    error={errors.address_line}
                />
                <TextField id="city" label="City / town" optional value={form.data.city} onChange={set('city')} error={errors.city} />
                <TextField id="region" label="Region" optional value={form.data.region} onChange={set('region')} error={errors.region} />
            </section>

            <section className="space-y-4">
                <h2 className="text-sm font-semibold">Employment</h2>
                <div className="grid gap-4 md:grid-cols-3">
                    <TextField
                        id="job_title"
                        label="Job title"
                        optional
                        maxLength={100}
                        value={form.data.job_title}
                        onChange={set('job_title')}
                        error={errors.job_title}
                    />
                    <TextField
                        id="department"
                        label="Department"
                        optional
                        maxLength={100}
                        value={form.data.department}
                        onChange={set('department')}
                        error={errors.department}
                    />
                    <SelectField
                        id="employment_type"
                        label="Employment type"
                        options={options.employmentTypes}
                        value={form.data.employment_type}
                        onChange={set('employment_type')}
                        error={errors.employment_type}
                    />
                    <TextField
                        id="employment_date"
                        label="Employment date"
                        optional
                        type="date"
                        value={form.data.employment_date}
                        onChange={set('employment_date')}
                        error={errors.employment_date}
                    />
                    <TextField
                        id="specializations"
                        label={teaching ? 'Subject specialisations' : 'Skills'}
                        optional
                        hint="Separate with commas."
                        value={form.data.specializations}
                        onChange={set('specializations')}
                        error={errors.specializations}
                    />
                </div>
                <div className="grid gap-4 md:grid-cols-3">
                    <TextareaField
                        id="qualifications"
                        label="Qualifications"
                        optional
                        rows={3}
                        maxLength={2000}
                        value={form.data.qualifications}
                        onChange={set('qualifications')}
                        error={errors.qualifications}
                    />
                    <TextareaField
                        id="certifications"
                        label="Certifications"
                        optional
                        rows={3}
                        maxLength={2000}
                        value={form.data.certifications}
                        onChange={set('certifications')}
                        error={errors.certifications}
                    />
                    <TextareaField
                        id="previous_experience"
                        label="Previous experience"
                        optional
                        rows={3}
                        maxLength={2000}
                        value={form.data.previous_experience}
                        onChange={set('previous_experience')}
                        error={errors.previous_experience}
                    />
                </div>
            </section>

            <section className="space-y-4">
                <h2 className="text-sm font-semibold">Emergency contact</h2>
                <div className="grid gap-4 md:grid-cols-3">
                    <TextField
                        id="emergency_contact_name"
                        label="Name"
                        optional
                        value={form.data.emergency_contact_name}
                        onChange={set('emergency_contact_name')}
                        error={errors.emergency_contact_name}
                    />
                    <TextField
                        id="emergency_contact_phone"
                        label="Phone"
                        optional
                        type="tel"
                        value={form.data.emergency_contact_phone}
                        onChange={set('emergency_contact_phone')}
                        error={errors.emergency_contact_phone}
                    />
                    <TextField
                        id="emergency_contact_relationship"
                        label="Relationship"
                        optional
                        value={form.data.emergency_contact_relationship}
                        onChange={set('emergency_contact_relationship')}
                        error={errors.emergency_contact_relationship}
                    />
                </div>
                <TextareaField
                    id="notes"
                    label="Notes"
                    optional
                    rows={2}
                    maxLength={2000}
                    value={form.data.notes}
                    onChange={set('notes')}
                    error={errors.notes}
                />
            </section>

            {!member && (
                <p className="rounded-xl border p-3 text-xs text-muted-foreground">
                    {teaching
                        ? `The teacher gets an internal school identity such as firstname.lastname@${identityDomain}. It identifies them inside the school system and is not an email inbox.`
                        : 'No login account is created. You can invite the person from their record.'}
                </p>
            )}
            {!member && !teaching && (
                <Toggle
                    id="create_identity"
                    label="Give an internal identity"
                    description={`For example firstname.lastname@${identityDomain}. Not an email inbox.`}
                    checked={form.data.create_identity}
                    onChange={(v) => form.setData('create_identity', v)}
                />
            )}

            <div className="flex justify-end gap-2 border-t pt-4">
                <Button variant="outline" asChild>
                    <Link href={member?.id ? `${category.base}/${member.id}` : category.base}>Cancel</Link>
                </Button>
                <Button type="submit" disabled={form.processing}>
                    {form.processing ? 'Saving…' : 'Save'}
                </Button>
            </div>
        </form>
    );
}
