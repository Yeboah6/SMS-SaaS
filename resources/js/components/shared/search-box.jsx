import { Search } from 'lucide-react';

export function SearchBox({ value, onChange, placeholder }) {
    return (
        <label className="searchbox flex-1">
            <Search size={16} />
            <input aria-label={placeholder} placeholder={placeholder} value={value} onChange={(event) => onChange(event.target.value)} />
        </label>
    );
}
