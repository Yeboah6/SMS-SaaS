import { Line, LineChart, ResponsiveContainer } from 'recharts';
import { chartColors } from '@/components/charts/colors';

/** Decorative trend line for a KPI card. Only render it with real values. */
export function Sparkline({ values, color = chartColors.primary }) {
    const data = values.map((value) => ({ value }));

    return (
        <div className="absolute right-3 bottom-4 h-7 w-[44%]" aria-hidden="true">
            <ResponsiveContainer width="100%" height="100%">
                <LineChart data={data}>
                    <Line type="monotone" dataKey="value" stroke={color} strokeWidth={1.6} dot={false} animationDuration={1000} />
                </LineChart>
            </ResponsiveContainer>
        </div>
    );
}
