import { Link, useForm } from '@inertiajs/react';

import { SelectField, TextareaField, TextField, Toggle } from '@/components/forms/fields';
import { Button } from '@/components/ui/button';

/** Create or edit a school calendar event (holiday, school event, meeting…). */
export function CalendarEventForm({ event, types }) {
    const form = useForm({
        title: event?.title ?? '',
        event_type: event?.eventType ?? 'school_event',
        starts_on: event?.startsOn ?? '',
        ends_on: event?.endsOn ?? '',
        is_school_closed: event?.isSchoolClosed ?? false,
        description: event?.description ?? '',
    });
    const set = (key) => (value) => form.setData(key, value);

    const submit = (e) => {
        e.preventDefault();

        if (event) {
            form.put(`/school/calendar/${event.id}`);
        } else {
            form.post('/school/calendar');
        }
    };

    return (
        <form className="space-y-5" onSubmit={submit}>
            <div className="grid gap-4 md:grid-cols-2">
                <TextField
                    id="title"
                    label="Title"
                    required
                    maxLength={150}
                    value={form.data.title}
                    onChange={set('title')}
                    error={form.errors.title}
                />
                <SelectField
                    id="event_type"
                    label="Type"
                    options={types}
                    value={form.data.event_type}
                    onChange={set('event_type')}
                    error={form.errors.event_type}
                />
                <TextField
                    id="starts_on"
                    label="Starts on"
                    type="date"
                    required
                    value={form.data.starts_on}
                    onChange={set('starts_on')}
                    error={form.errors.starts_on}
                />
                <TextField
                    id="ends_on"
                    label="Ends on"
                    type="date"
                    optional
                    hint="Leave blank for a one-day event."
                    value={form.data.ends_on}
                    onChange={set('ends_on')}
                    error={form.errors.ends_on}
                />
            </div>
            <Toggle
                id="is_school_closed"
                label="School is closed"
                description="Registers cannot be taken on these days (for example a public holiday or mid-term break)."
                checked={form.data.is_school_closed}
                onChange={set('is_school_closed')}
                error={form.errors.is_school_closed}
            />
            <TextareaField
                id="description"
                label="Description"
                optional
                maxLength={1000}
                rows={4}
                value={form.data.description}
                onChange={set('description')}
                error={form.errors.description}
            />
            <div className="flex justify-end gap-2">
                <Button variant="outline" asChild>
                    <Link href={event ? `/school/calendar/${event.id}` : '/school/calendar'}>Cancel</Link>
                </Button>
                <Button type="submit" disabled={form.processing}>
                    {form.processing ? 'Saving…' : event ? 'Save event' : 'Add event'}
                </Button>
            </div>
        </form>
    );
}
