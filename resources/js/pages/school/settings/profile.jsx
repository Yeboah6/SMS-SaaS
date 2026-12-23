import { Head, useForm } from '@inertiajs/react';

import { InformationFields } from '@/components/school-settings/information-fields';

import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';

export default function SchoolProfileSettings({ information, options }) {
    const form = useForm({ ...information, category: information.category ?? '', education_levels: information.education_levels ?? [] });
    const submit = (event) => {
        event.preventDefault();
        form.put('/school/settings/profile', { preserveScroll: true });
    };

    return (
        <>
            <Head title="School profile" />
            <PageHeader
                title="School profile"
                breadcrumbs={[{ title: 'School' }, { title: 'Settings', href: '/school/settings' }, { title: 'School profile' }]}
            />
            <form className="panel max-w-4xl space-y-5" onSubmit={submit}>
                <InformationFields
                    data={form.data}
                    set={(key, value) => form.setData((previous) => ({ ...previous, [key]: value }))}
                    errors={form.errors}
                    options={options}
                />
                <div className="flex justify-end border-t pt-4">
                    <Button type="submit" disabled={form.processing}>
                        {form.processing ? 'Saving…' : 'Save profile'}
                    </Button>
                </div>
            </form>
        </>
    );
}
