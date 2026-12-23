import { Cell, Pie, PieChart, ResponsiveContainer, Tooltip } from 'recharts';

/**
 * Ring chart with its total in the middle and a legend underneath.
 * `segments` is a list of `{ name, value, color }`; zero-value segments stay in the legend.
 */
export function Donut({ segments, total, caption, ariaLabel }) {
    const drawn = segments.filter((segment) => segment.value > 0);

    return (
        <div>
            <div role="img" aria-label={ariaLabel} className="relative mx-auto mt-3 h-36 max-w-[190px]">
                <ResponsiveContainer width="100%" height="100%">
                    <PieChart>
                        <Pie
                            data={drawn.length ? drawn : [{ name: 'None', value: 1, color: 'var(--border)' }]}
                            innerRadius={49}
                            outerRadius={64}
                            paddingAngle={drawn.length > 1 ? 2 : 0}
                            dataKey="value"
                            stroke="none"
                            startAngle={90}
                            endAngle={-270}
                            animationDuration={900}
                        >
                            {(drawn.length ? drawn : [{ color: 'var(--border)' }]).map((segment, index) => (
                                <Cell key={index} fill={segment.color} />
                            ))}
                        </Pie>
                        {drawn.length > 0 && <Tooltip />}
                    </PieChart>
                </ResponsiveContainer>
                <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
                    <b className="text-xl font-semibold">{total.toLocaleString('en-GB')}</b>
                    {caption && <span className="mt-1 text-[10px] text-muted-foreground">{caption}</span>}
                </div>
            </div>
            <ul className="mt-2 space-y-3">
                {segments.map((segment) => (
                    <li key={segment.name} className="flex justify-between text-xs">
                        <span className="flex items-center gap-2">
                            <span className="size-1.5 rounded-full" style={{ background: segment.color }} />
                            {segment.name}
                        </span>
                        <b className="font-medium">{segment.value.toLocaleString('en-GB')}</b>
                    </li>
                ))}
            </ul>
        </div>
    );
}
