import { useId } from 'react';
import { Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { chartColors } from '@/components/charts/colors';

/**
 * Scholaris area chart: soft gradient fill, dashed grid and no Y axis.
 * `series` is a list of `{ key, name, color?, dashed? }`; the first series gets the gradient fill.
 */
export function AreaTrend({ data, xKey, series, ariaLabel, small = false, formatValue }) {
    const gradientId = useId().replace(/:/g, '');

    return (
        <div role="img" aria-label={ariaLabel} className={`chart ${small ? 'small' : ''}`}>
            <ResponsiveContainer width="100%" height="100%">
                <AreaChart data={data} margin={{ top: 10, right: 8, left: 0, bottom: 0 }}>
                    <defs>
                        <linearGradient id={gradientId} x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stopColor={chartColors.primary} stopOpacity={0.28} />
                            <stop offset="100%" stopColor={chartColors.primary} stopOpacity={0.035} />
                        </linearGradient>
                    </defs>
                    <CartesianGrid vertical={false} stroke="var(--border)" strokeDasharray="3 5" />
                    <XAxis dataKey={xKey} axisLine={false} tickLine={false} dy={10} interval={0} padding={{ left: 16, right: 16 }} />
                    <YAxis hide domain={[0, (max) => Math.max(4, Math.ceil(max * 1.25))]} allowDecimals={false} />
                    <Tooltip formatter={formatValue} />
                    {series.map((item, index) => (
                        <Area
                            key={item.key}
                            type="monotone"
                            dataKey={item.key}
                            name={item.name}
                            stroke={item.color ?? chartColors.primary}
                            strokeWidth={index === 0 ? 2.4 : 1.6}
                            strokeDasharray={item.dashed ? '3 4' : undefined}
                            fill={index === 0 ? `url(#${gradientId})` : 'none'}
                            animationDuration={1000}
                        />
                    ))}
                </AreaChart>
            </ResponsiveContainer>
        </div>
    );
}
