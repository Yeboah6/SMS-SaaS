import { SelectField } from '@/components/forms/fields';

/** Class then stream (when the class has streams) for forms. `classes` from PresentsAcademics::classOptions. */
export function ClassStreamFields({
    classes,
    classId,
    streamId,
    onChange,
    errors = {},
    classField = 'school_class_id',
    streamField = 'class_stream_id',
    streamOptional = true,
    streamPlaceholder = 'Whole class',
}) {
    const streams = classes.find((c) => c.value === String(classId))?.streams ?? [];

    return (
        <>
            <SelectField
                id={classField}
                label="Class"
                placeholder="Choose a class"
                options={classes}
                value={classId}
                onChange={(value) => onChange({ [classField]: value, [streamField]: '' })}
                error={errors[classField]}
            />
            {streams.length > 0 && (
                <SelectField
                    id={streamField}
                    label="Stream"
                    optional={streamOptional}
                    placeholder={streamPlaceholder}
                    options={streams}
                    value={streamId}
                    onChange={(value) => onChange({ [streamField]: value })}
                    error={errors[streamField]}
                />
            )}
        </>
    );
}
