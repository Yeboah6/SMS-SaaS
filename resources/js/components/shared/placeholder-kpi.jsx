/** KPI card in the Scholaris style with no figure: the value is withheld until real data exists. */
export function PlaceholderKpi({ label }) {
    return (
        <div className="panel kpi">
            <p className="kpi-label">{label}</p>
            <div className="kpi-value text-muted-foreground" aria-label="No data yet">
                —
            </div>
            <p className="kpi-change text-muted-foreground">Available in a later phase</p>
        </div>
    );
}
