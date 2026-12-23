import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { chartColors } from '@/components/charts/colors';

/** Scholaris bar chart for counts per category or period. */
export function BarTrend({ data, xKey, dataKey, name, ariaLabel, small = false }) {
    return (
        <div role="img" aria-label={ariaLabel} className={`chart ${small ? 'small' : ''}`}>
            <ResponsiveContainer width="100%" height="100%">
                <BarChart data={data} margin={{ top: 10, right: 8, left: 0, bottom: 0 }}>
                    <CartesianGrid vertical={false} stroke="var(--border)" strokeDasharray="3 5" />
                    <XAxis dataKey={xKey} axisLine={false} tickLine={false} dy={10} interval={0} />
                    <YAxis hide domain={[0, (max) => Math.max(4, Math.ceil(max * 1.25))]} allowDecimals={false} />
                    <Tooltip cursor={{ fill: 'var(--accent)' }} />
                    <Bar
                        dataKey={dataKey}
                        name={name}
                        fill={chartColors.primary}
                        radius={[6, 6, 0, 0]}
                        maxBarSize={44}
                        animationDuration={900}
                    />
                </BarChart>
            </ResponsiveContainer>
        </div>
    );
}
