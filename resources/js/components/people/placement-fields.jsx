import { SelectField } from '@/components/forms/fields';

/** Academic year, class and stream selects. The server checks that the class and stream belong to the school. */
export function PlacementFields({ options, yearId, classId, streamId, errors, onYear, onClass, onStream }) {
    const streams = options.classes.find((c) => c.value === classId)?.streams ?? [];

    return (
        <>
            {onYear && (
                <SelectField
                    id="academic_year_id"
                    label="Academic year"
                    required
                    placeholder="Choose a year"
                    options={options.years}
                    value={yearId}
                    onChange={onYear}
                    error={errors.academic_year_id}
                />
            )}
            <SelectField
                id="school_class_id"
                label="Class"
                required
                placeholder={options.classes.length ? 'Choose a class' : 'No classes yet: create one under Classes'}
                options={options.classes}
                value={classId}
                onChange={(value) => {
                    onClass(value);
                    onStream('');
                }}
                error={errors.school_class_id}
            />
            {streams.length > 0 && (
                <SelectField
                    id="class_stream_id"
                    label="Stream"
                    required
                    placeholder="Choose a stream"
                    options={streams}
                    value={streamId}
                    onChange={onStream}
                    error={errors.class_stream_id}
                />
            )}
        </>
    );
}

/** The year marked current, to preselect in forms. */
export function currentYear(options) {
    return options.years.find((y) => y.current)?.value ?? options.years[0]?.value ?? '';
}
