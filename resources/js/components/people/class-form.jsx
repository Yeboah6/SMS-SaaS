import { Link, useForm } from '@inertiajs/react';

import { SelectField, TextareaField, TextField } from '@/components/forms/fields';
import { Button } from '@/components/ui/button';

export function ClassForm({ schoolClass, options }) {
    const form = useForm({
        name: schoolClass?.name ?? '',
        code: schoolClass?.code ?? '',
        level: String(schoolClass?.level ?? 1),
        education_level: schoolClass?.educationLevel ?? '',
        description: schoolClass?.description ?? '',
        capacity: schoolClass?.capacity ? String(schoolClass.capacity) : '',
        status: schoolClass?.status ?? 'active',
        class_teacher_id: schoolClass?.classTeacherId ?? '',
    });
    const set = (key) => (value) => form.setData((previous) => ({ ...previous, [key]: value }));

    const submit = (event) => {
        event.preventDefault();

        if (schoolClass) {
            form.put(`/school/classes/${schoolClass.id}`);
        } else {
            form.post('/school/classes');
        }
    };

    return (
        <form className="space-y-6" onSubmit={submit}>
            <div className="grid gap-4 md:grid-cols-3">
                <TextField
                    id="name"
                    label="Name"
                    required
                    maxLength={60}
                    placeholder="Basic 4"
                    value={form.data.name}
                    onChange={set('name')}
                    error={form.errors.name}
                />
                <TextField
                    id="code"
                    label="Code"
                    required
                    maxLength={20}
                    placeholder="B4"
                    hint="Used in imports."
                    value={form.data.code}
                    onChange={(v) => form.setData('code', v.toUpperCase())}
                    error={form.errors.code}
                />
                <TextField
                    id="level"
                    label="Order"
                    required
                    type="number"
                    min={1}
                    max={30}
                    hint="Position in the school's progression."
                    value={form.data.level}
                    onChange={set('level')}
                    error={form.errors.level}
                />
                <SelectField
                    id="education_level"
                    label="Education level"
                    optional
                    placeholder="Not set"
                    options={options.educationLevels}
                    value={form.data.education_level}
                    onChange={set('education_level')}
                    error={form.errors.education_level}
                />
                <TextField
                    id="capacity"
                    label="Room capacity"
                    optional
                    type="number"
                    min={1}
                    max={1000}
                    hint="Maximum students in this class. Separate from the subscription capacity."
                    value={form.data.capacity}
                    onChange={set('capacity')}
                    error={form.errors.capacity}
                />
                <SelectField
                    id="class_teacher_id"
                    label="Class teacher"
                    optional
                    placeholder="None"
                    options={options.teachers}
                    value={form.data.class_teacher_id}
                    onChange={set('class_teacher_id')}
                    error={form.errors.class_teacher_id}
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
                    <Link href={schoolClass ? `/school/classes/${schoolClass.id}` : '/school/classes'}>Cancel</Link>
                </Button>
                <Button type="submit" disabled={form.processing}>
                    {form.processing ? 'Saving…' : 'Save'}
                </Button>
            </div>
        </form>
    );
}
