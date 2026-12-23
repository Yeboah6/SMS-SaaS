import { Button } from '@/components/ui/button';

/**
 * Scholaris tab strip for switching content in place. `marks` lists tabs that need attention (for example a
 * validation error in a tab that is not showing), which get a small dot.
 */
export function TabList({ tabs, value, onChange, marks = [], label }) {
    return (
        <div className="tabs" role="tablist" aria-label={label}>
            {tabs.map((name) => (
                <Button
                    key={name}
                    type="button"
                    role="tab"
                    aria-selected={value === name}
                    className={`tab ${value === name ? 'active' : ''}`}
                    onClick={() => onChange(name)}
                >
                    {name}
                    {marks.includes(name) && <span className="size-1.5 rounded-full bg-destructive" aria-label="Needs attention" />}
                </Button>
            ))}
        </div>
    );
}
