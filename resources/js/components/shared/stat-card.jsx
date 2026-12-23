import { Sparkline } from '@/components/charts/sparkline';
import { CountUp } from '@/components/shared/count-up';

/** KPI card. Pass `series` (two or more real values) for a trend line; it is never drawn from made-up data. */
export function StatCard({ label, value, hint, featured = false, series }) {
    return (
        <div className={`panel kpi ${featured ? 'featured' : ''}`}>
            <p className="kpi-label">{label}</p>
            <div className="kpi-value">{typeof value === 'number' ? <CountUp value={value} /> : value}</div>
            {hint && <p className={`kpi-change ${featured ? '' : '!text-muted-foreground'}`}>{hint}</p>}
            {series && series.length > 1 && <Sparkline values={series} color={featured ? 'var(--primary-foreground)' : undefined} />}
        </div>
    );
}
