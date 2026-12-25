import { TermSelect } from '@/components/academics/term-select';
import { FilterSelect } from '@/components/shared/filter-select';
import { Input } from '@/components/ui/input';

/**
 * Year / term / date range filters. Choosing a term clears the year and dates (the term sets the period), and the
 * other way round, so the server never gets two conflicting periods.
 */
export function PeriodFilter({ values, years, onChange, show = ['year', 'term', 'from', 'to'] }) {
    const yearOptions = years.map((y) => ({ value: y.value, label: y.label }));

    return (
        <>
            {show.includes('year') && (
                <FilterSelect
                    label="Any year"
                    value={values.year ?? ''}
                    options={yearOptions}
                    onChange={(v) => onChange({ year: v, term: '', from: '', to: '' })}
                />
            )}
            {show.includes('term') && (
                <TermSelect
                    id="filter-term"
                    years={years}
                    value={values.term ?? ''}
                    placeholder="Any term"
                    className="field !w-auto"
                    onChange={(v) => onChange({ term: v, year: '', from: '', to: '' })}
                />
            )}
            {show.includes('from') && (
                <Input
                    type="date"
                    aria-label="From"
                    className="!w-auto"
                    value={values.from ?? ''}
                    onChange={(event) => onChange({ from: event.target.value, term: '', year: '' })}
                />
            )}
            {show.includes('to') && (
                <Input
                    type="date"
                    aria-label="To"
                    className="!w-auto"
                    value={values.to ?? ''}
                    onChange={(event) => onChange({ to: event.target.value, term: '', year: '' })}
                />
            )}
        </>
    );
}
