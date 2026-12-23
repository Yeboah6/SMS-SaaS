import { Button } from '@/components/ui/button';

/** Small segmented control (the Scholaris `.segment`), used to switch a panel between views. */
export function Segmented({ options, value, onChange, label }) {
    return (
        <div className="segment" role="group" aria-label={label}>
            {options.map((option) => (
                <Button
                    key={option}
                    variant="ghost"
                    className={value === option ? 'active' : ''}
                    aria-pressed={value === option}
                    onClick={() => onChange(option)}
                >
                    {option}
                </Button>
            ))}
        </div>
    );
}
