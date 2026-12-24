/** A select of terms grouped by academic year (years from PresentsAcademics::yearOptions). */
export function TermSelect({ id = 'term', years, value, onChange, placeholder = 'Choose a term', className = 'field', label }) {
    return (
        <select
            id={id}
            aria-label={label ?? placeholder}
            className={className}
            value={value ?? ''}
            onChange={(event) => onChange(event.target.value)}
        >
            <option value="">{placeholder}</option>
            {years.map((year) => (
                <optgroup key={year.value} label={year.label}>
                    {year.terms.map((term) => (
                        <option key={term.value} value={term.value}>
                            {term.label} · {year.label}
                            {term.status === 'active' ? ' (current)' : term.status === 'closed' ? ' (closed)' : ''}
                        </option>
                    ))}
                </optgroup>
            ))}
        </select>
    );
}

/** Finds a term option (with its year label) by id. */
export function findTerm(years, id) {
    for (const year of years) {
        const term = year.terms.find((t) => t.value === String(id));

        if (term) {
            return { ...term, year: year.label };
        }
    }

    return null;
}
