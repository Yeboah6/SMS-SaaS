import { router } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

import { ClassStreamFields } from '@/components/academics/class-stream-fields';
import { SelectField, TextField } from '@/components/forms/fields';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';

const xsrf = () =>
    decodeURIComponent(
        document.cookie
            .split('; ')
            .find((c) => c.startsWith('XSRF-TOKEN='))
            ?.split('=')[1] ?? '',
    );

/**
 * Add or edit a lesson. As values change, the server checks for teacher, class and room clashes (and warns when the
 * teacher has no assignment for the subject) so the problem shows before saving; saving checks again. Mount it with a
 * `key` per lesson or slot so its state starts from `initial`.
 */
export function LessonDialog({ open, onOpenChange, initial, lesson, termId, days, periods, classes, classSubjects, teachers, rooms }) {
    const [data, setData] = useState(initial);
    const [errors, setErrors] = useState({});
    const [check, setCheck] = useState(null);
    const [processing, setProcessing] = useState(false);
    const timer = useRef(null);

    const payload = { ...data, academic_term_id: termId };
    const complete = payload.weekday && payload.timetable_period_id && payload.school_class_id && payload.subject_id;

    useEffect(() => {
        if (!open || !complete) return undefined;
        clearTimeout(timer.current);
        timer.current = setTimeout(() => {
            fetch('/school/timetable/lessons/check', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': xsrf(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ ...payload, ignore: lesson?.id ?? null }),
            })
                .then((r) => (r.ok ? r.json() : null))
                .then(setCheck)
                .catch(() => setCheck(null));
        }, 250);

        return () => clearTimeout(timer.current);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, JSON.stringify(payload)]);

    const set = (patch) => setData((d) => ({ ...d, ...patch }));
    const subjects = classSubjects[data.school_class_id] ?? [];
    const clashes = check ? Object.values(check.errors) : [];

    const save = (e) => {
        e.preventDefault();
        const options = {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onError: setErrors,
            onSuccess: () => onOpenChange(false),
        };

        if (lesson) router.put(`/school/timetable/lessons/${lesson.id}`, payload, options);
        else router.post('/school/timetable/lessons', payload, options);
    };

    const remove = () => {
        router.delete(`/school/timetable/lessons/${lesson.id}`, {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
            onError: setErrors,
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-w-xl">
                <form onSubmit={save} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>{lesson ? 'Edit lesson' : 'Add lesson'}</DialogTitle>
                        <DialogDescription>
                            Clashes are checked as you choose; the lesson cannot be saved while one remains.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <SelectField
                            id="weekday"
                            label="Day"
                            options={days.map((d) => ({ value: String(d.day), label: d.name }))}
                            value={String(data.weekday ?? '')}
                            onChange={(v) => set({ weekday: v })}
                            error={errors.weekday}
                        />
                        <SelectField
                            id="timetable_period_id"
                            label="Period"
                            options={periods
                                .filter((p) => !p.isBreak)
                                .map((p) => ({ value: p.id, label: `${p.name} (${p.startsAt}–${p.endsAt})` }))}
                            value={data.timetable_period_id}
                            onChange={(v) => set({ timetable_period_id: v })}
                            error={errors.timetable_period_id}
                        />
                        <ClassStreamFields
                            classes={classes}
                            classId={data.school_class_id}
                            streamId={data.class_stream_id}
                            onChange={(patch) => set({ ...patch, ...(patch.school_class_id !== undefined ? { subject_id: '' } : {}) })}
                            errors={errors}
                        />
                        <SelectField
                            id="subject_id"
                            label="Subject"
                            placeholder="Choose a subject"
                            options={subjects}
                            value={data.subject_id}
                            onChange={(v) => set({ subject_id: v })}
                            error={errors.subject_id}
                        />
                        <SelectField
                            id="staff_member_id"
                            label="Teacher"
                            optional
                            placeholder="No teacher yet"
                            options={teachers}
                            value={data.staff_member_id}
                            onChange={(v) => set({ staff_member_id: v })}
                            error={errors.staff_member_id}
                        />
                        <SelectField
                            id="timetable_room_id"
                            label="Room"
                            optional
                            placeholder="No room"
                            options={rooms}
                            value={data.timetable_room_id}
                            onChange={(v) => set({ timetable_room_id: v })}
                            error={errors.timetable_room_id}
                        />
                    </div>
                    <TextField
                        id="notes"
                        label="Notes"
                        optional
                        maxLength={255}
                        value={data.notes}
                        onChange={(v) => set({ notes: v })}
                        error={errors.notes}
                    />
                    {complete && check && (
                        <div className="space-y-1 text-sm" aria-live="polite">
                            {clashes.map((m) => (
                                <p key={m} className="flex gap-2 text-destructive">
                                    <AlertTriangle className="mt-0.5 size-4 shrink-0" /> {m}
                                </p>
                            ))}
                            {check.warnings.map((m) => (
                                <p key={m} className="flex gap-2 text-warning">
                                    <AlertTriangle className="mt-0.5 size-4 shrink-0" /> {m}
                                </p>
                            ))}
                            {clashes.length === 0 && check.warnings.length === 0 && (
                                <p className="flex gap-2 text-success">
                                    <CheckCircle2 className="mt-0.5 size-4 shrink-0" /> No clashes.
                                </p>
                            )}
                        </div>
                    )}
                    {errors.academic_term_id && <p className="text-sm text-destructive">{errors.academic_term_id}</p>}
                    <DialogFooter className="flex-wrap">
                        {lesson && (
                            <Button type="button" variant="outline" className="mr-auto" onClick={remove}>
                                Remove lesson
                            </Button>
                        )}
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            Cancel
                        </Button>
                        <Button type="submit" disabled={processing || !complete || clashes.length > 0}>
                            {processing ? 'Saving…' : lesson ? 'Save lesson' : 'Add lesson'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
