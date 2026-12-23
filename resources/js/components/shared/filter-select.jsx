import { titleCase } from '@/utils/format';

export function FilterSelect({ label, value, options, onChange }) {
    return (
        <select className="field !w-auto" aria-label={label} value={value} onChange={(event) => onChange(event.target.value)}>
            <option value="">{label}</option>
            {options.map((option) => {
                const item = typeof option === 'string' ? { value: option, label: titleCase(option) } : option;

                return (
                    <option key={item.value} value={item.value}>
                        {item.label}
                    </option>
                );
            })}
        </select>
    );
}
