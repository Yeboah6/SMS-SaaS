import { Head, useForm, usePage } from '@inertiajs/react';

import { LogoUploader } from '@/components/school-settings/logo-uploader';
import { ProfileFields } from '@/components/school-settings/profile-fields';

import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';

export default function BrandingSettings({ profile }) {
    const { tenant } = usePage().props;
    const form = useForm({
        motto: profile.motto,
        description: profile.description,
        postal_address: profile.postal_address,
        primary_color: profile.primary_color,
        secondary_color: profile.secondary_color,
    });
    const submit = (event) => {
        event.preventDefault();
        form.put('/school/settings/branding', { preserveScroll: true });
    };

    return (
        <>
            <Head title="Profile and branding" />
            <PageHeader
                title="Profile and branding"
                description="Shown in your school's workspace only."
                breadcrumbs={[{ title: 'School' }, { title: 'Settings', href: '/school/settings' }, { title: 'Profile and branding' }]}
            />
            <div className="max-w-4xl space-y-5">
                <section className="panel space-y-3">
                    <h2 className="panel-title">Logo</h2>
                    <LogoUploader logoUrl={profile.logo_url} name={tenant.school?.name ?? 'School'} />
                </section>
                <form className="panel space-y-5" onSubmit={submit}>
                    <ProfileFields
                        data={form.data}
                        set={(key, value) => form.setData((previous) => ({ ...previous, [key]: value }))}
                        errors={form.errors}
                    />
                    <div className="flex justify-end border-t pt-4">
                        <Button type="submit" disabled={form.processing}>
                            {form.processing ? 'Saving…' : 'Save'}
                        </Button>
                    </div>
                </form>
            </div>
        </>
    );
}
