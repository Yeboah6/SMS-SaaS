/** Thin Scholaris progress track. `value` is a percentage from 0 to 100. */
export function ProgressBar({ value, warning = false, label }) {
    const percent = Math.max(0, Math.min(100, Math.round(value)));

    return (
        <div className="progress-track" role="progressbar" aria-label={label} aria-valuenow={percent} aria-valuemin={0} aria-valuemax={100}>
            <div className={`progress-fill ${warning ? 'warning' : ''}`} style={{ width: `${percent}%` }} />
        </div>
    );
}
