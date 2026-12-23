import { Head, Link, useForm } from '@inertiajs/react';

import { CheckboxGroup, SelectField, TextField } from '@/components/forms/fields';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { InputError } from '@/components/shared/input-error';
import { titleCase } from '@/utils/format';

export default function CreateSchool({ types, defaults, suffix, options }) {
    const form = useForm({
        name: '',
        code: '',
        type: types[0] ?? 'private',
        category: '',
        education_levels: [],
        email: '',
        phone: '',
        website: '',
        country: defaults.country,
        region: '',
        district: '',
        city: '',
        address_line: '',
        slug: '',
        admin_email: '',
        admin_role: options.adminRoles[0] ?? '',
        plan: '',
    });
    const errors = form.errors;
    const text = (name, label, props = {}) => (
        <TextField
            id={name}
            label={label}
            value={form.data[name]}
            onChange={(value) => form.setData(name, value)}
            error={errors[name]}
            {...props}
        />
    );

    const submit = (event) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            category: data.category || null,
            plan: data.plan || null,
            admin_email: data.admin_email || null,
            admin_role: data.admin_email ? data.admin_role : null,
        }));
        form.post('/platform/schools');
    };

    return (
        <>
            <Head title="Add school" />
            <PageHeader
                title="Add school"
                description="Creates the school in the onboarding state with its own subdomain. The school's administrator completes set-up after accepting the invitation."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Schools', href: '/platform/schools' }, { title: 'Add school' }]}
            />
            <form className="max-w-4xl space-y-5" onSubmit={submit}>
                <section className="panel space-y-4">
                    <h2 className="panel-title">School</h2>
                    <div className="grid gap-4 md:grid-cols-2">
                        {text('name', 'School name', { required: true })}
                        {text('code', 'School code', { required: true, placeholder: 'e.g. BFA-001' })}
                        <SelectField
                            id="type"
                            label="Ownership"
                            value={form.data.type}
                            onChange={(value) => form.setData('type', value)}
                            options={types.map((t) => ({ value: t, label: titleCase(t) }))}
                            error={errors.type}
                        />
                        <SelectField
                            id="category"
                            label="School type"
                            optional
                            placeholder="Choose later"
                            value={form.data.category}
                            onChange={(value) => form.setData('category', value)}
                            options={options.categories}
                            error={errors.category}
                        />
                    </div>
                    <CheckboxGroup
                        id="education_levels"
                        label="Education levels (optional)"
                        options={options.levels}
                        value={form.data.education_levels}
                        onChange={(value) => form.setData('education_levels', value)}
                        error={errors.education_levels ?? errors['education_levels.0']}
                    />
                    <div className="grid gap-4 md:grid-cols-2">
                        {text('email', 'Contact email', { type: 'email', required: true })}
                        {text('phone', 'Contact phone', { optional: true })}
                        {text('website', 'Website', { optional: true, type: 'url', placeholder: 'https://' })}
                    </div>
                </section>

                <section className="panel space-y-4">
                    <h2 className="panel-title">Location</h2>
                    <div className="grid gap-4 md:grid-cols-2">
                        {text('country', 'Country (ISO code)', { maxLength: 2, required: true })}
                        {form.data.country.toUpperCase() === 'GH' ? (
                            <SelectField
                                id="region"
                                label="Region"
                                optional
                                placeholder="Select a region"
                                value={form.data.region}
                                onChange={(value) => form.setData('region', value)}
                                options={options.regions.map((r) => ({ value: r, label: r }))}
                                error={errors.region}
                            />
                        ) : (
                            <TextField
                                id="region"
                                label="Region"
                                optional
                                value={form.data.region}
                                onChange={(value) => form.setData('region', value)}
                                error={errors.region}
                            />
                        )}
                        {text('district', 'District', { optional: true })}
                        {text('city', 'Town or city', { optional: true })}
                        {text('address_line', 'Address', { optional: true, className: 'md:col-span-2' })}
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="slug">Subdomain</Label>
                        <div className="flex items-center gap-2">
                            <Input
                                id="slug"
                                required
                                value={form.data.slug}
                                onChange={(event) => form.setData('slug', event.target.value.toLowerCase())}
                                aria-invalid={Boolean(errors.slug)}
                            />
                            <span className="text-xs whitespace-nowrap text-muted-foreground">.{suffix}</span>
                        </div>
                        <InputError message={errors.slug} />
                    </div>
                </section>

                <section className="panel space-y-4">
                    <div>
                        <h2 className="panel-title">First administrator</h2>
                        <p className="text-xs text-muted-foreground">
                            Optional. An invitation is sent through the normal invitation workflow; you can also invite later from the
                            school page.
                        </p>
                    </div>
                    <div className="grid gap-4 md:grid-cols-2">
                        <TextField
                            id="admin_email"
                            label="Administrator email"
                            optional
                            type="email"
                            value={form.data.admin_email}
                            onChange={(value) => form.setData('admin_email', value)}
                            error={errors.admin_email}
                        />
                        <SelectField
                            id="admin_role"
                            label="Role"
                            value={form.data.admin_role}
                            onChange={(value) => form.setData('admin_role', value)}
                            options={options.adminRoles.map((r) => ({ value: r, label: titleCase(r) }))}
                            error={errors.admin_role}
                        />
                    </div>
                </section>

                {options.plans.length > 0 && (
                    <section className="panel space-y-4">
                        <div>
                            <h2 className="panel-title">Plan</h2>
                            <p className="text-xs text-muted-foreground">
                                Optional. Starts the standard free trial of the plan. Paid and Enterprise subscriptions are arranged from
                                the school page afterwards.
                            </p>
                        </div>
                        <SelectField
                            id="plan"
                            label="Trial plan"
                            optional
                            placeholder="No plan yet"
                            value={form.data.plan}
                            onChange={(value) => form.setData('plan', value)}
                            options={options.plans}
                            error={errors.plan}
                            className="max-w-sm"
                        />
                    </section>
                )}

                <div className="flex justify-end gap-2">
                    <Button asChild variant="outline">
                        <Link href="/platform/schools">Cancel</Link>
                    </Button>
                    <Button type="submit" disabled={form.processing}>
                        {form.processing ? 'Creating…' : 'Create school'}
                    </Button>
                </div>
            </form>
        </>
    );
}
