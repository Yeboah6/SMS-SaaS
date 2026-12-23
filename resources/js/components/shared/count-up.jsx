import { useEffect, useState } from 'react';

const formatter = (decimals) => new Intl.NumberFormat('en-GB', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });

/** Eases a number up from zero on first paint. Shows the final value straight away when motion is reduced. */
export function CountUp({ value, prefix = '', suffix = '', decimals = 0 }) {
    const [current, setCurrent] = useState(value);

    useEffect(() => {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return undefined;
        }

        let frame = 0;
        const start = performance.now();
        const tick = (now) => {
            const progress = Math.min((now - start) / 900, 1);
            setCurrent(value * (1 - Math.pow(1 - progress, 3)));
            if (progress < 1) frame = requestAnimationFrame(tick);
        };
        frame = requestAnimationFrame(tick);

        return () => cancelAnimationFrame(frame);
    }, [value]);

    return (
        <>
            {prefix}
            {formatter(decimals).format(current)}
            {suffix}
        </>
    );
}
