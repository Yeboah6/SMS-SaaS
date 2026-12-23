import { Link, useForm } from '@inertiajs/react';

import { CheckboxGroup, SelectField, TextareaField, TextField } from '@/components/forms/fields';
import { Button } from '@/components/ui/button';

export function SubjectForm({ subject, options }) {
    const form = useForm({
        name: subject?.name ?? '',
        code: subject?.code ?? '',
        description: subject?.description ?? '',
        category: subject?.category ?? 'core',
        subject_group: subject?.subjectGroup ?? '',
        education_levels: subject?.educationLevels ?? [],
        status: subject?.status ?? 'active',
    });
    const set = (key) => (value) => form.setData(key, value);

    const submit = (event) => {
        event.preventDefault();

        if (subject) {
            form.put(`/school/subjects/${subject.id}`);
        } else {
            form.post('/school/subjects');
        }
    };

    return (
        <form className="space-y-6" onSubmit={submit}>
            <div className="grid gap-4 md:grid-cols-3">
                <TextField
                    id="name"
                    label="Name"
                    required
                    maxLength={100}
                    placeholder="Mathematics"
                    value={form.data.name}
                    onChange={set('name')}
                    error={form.errors.name}
                />
                <TextField
                    id="code"
                    label="Code"
                    required
                    maxLength={20}
                    placeholder="MATH"
                    value={form.data.code}
                    onChange={(v) => form.setData('code', v.toUpperCase())}
                    error={form.errors.code}
                />
                <SelectField
                    id="category"
                    label="Category"
                    options={options.categories}
                    value={form.data.category}
                    onChange={set('category')}
                    error={form.errors.category}
                />
                <TextField
                    id="subject_group"
                    label="Group"
                    optional
                    maxLength={60}
                    placeholder="Sciences"
                    value={form.data.subject_group}
                    onChange={set('subject_group')}
                    error={form.errors.subject_group}
                />
                <SelectField
                    id="status"
                    label="Status"
                    options={options.statuses}
                    value={form.data.status}
                    onChange={set('status')}
                    error={form.errors.status}
                />
            </div>
            <CheckboxGroup
                id="education_levels"
                label="Education levels"
                options={options.educationLevels}
                value={form.data.education_levels}
                onChange={(v) => form.setData('education_levels', v)}
                error={form.errors.education_levels}
            />
            <TextareaField
                id="description"
                label="Description"
                optional
                rows={2}
                maxLength={500}
                value={form.data.description}
                onChange={set('description')}
                error={form.errors.description}
            />
            <div className="flex justify-end gap-2 border-t pt-4">
                <Button variant="outline" asChild>
                    <Link href={subject ? `/school/subjects/${subject.id}` : '/school/subjects'}>Cancel</Link>
                </Button>
                <Button type="submit" disabled={form.processing}>
                    {form.processing ? 'Saving…' : 'Save'}
                </Button>
            </div>
        </form>
    );
}
