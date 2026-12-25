import { Link } from '@inertiajs/react';

import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { EmptyState } from '@/components/shared/empty-state';
import { Button } from '@/components/ui/button';
import { useAction } from '@/hooks/use-action';
import { formatMoney } from '@/utils/format';

/** An amount from the server (a decimal string), formatted without converting it to a float. */
export function Money({ value, currency, className }) {
    return <span className={`tabular-nums ${className ?? ''}`}>{formatMoney(value, currency)}</span>;
}

/** Student name linking to their financial account, with the admission number underneath. */
export function StudentCell({ student, link = true }) {
    if (!student) {
        return <span className="text-muted-foreground">—</span>;
    }

    return (
        <div className="min-w-0">
            {link ? (
                <Link href={`/school/finance/accounts/${student.id}`} className="font-medium hover:text-primary">
                    {student.name}
                </Link>
            ) : (
                <span className="font-medium">{student.name}</span>
            )}
            <p className="text-xs text-muted-foreground">
                {student.admissionNumber}
                {student.class ? ` · ${student.class}` : ''}
            </p>
        </div>
    );
}

/**
 * A button that asks for confirmation (and usually a reason) and then posts to the server. Validation errors come
 * back into the dialog.
 */
export function ActionButton({
    url,
    label,
    title,
    description,
    confirmLabel,
    field = 'reason',
    requireReason = true,
    destructive = false,
    variant = 'outline',
    size = 'sm',
    extra = {},
}) {
    const action = useAction();

    return (
        <ConfirmDialog
            trigger={
                <Button variant={destructive && variant === 'outline' ? 'outline' : variant} size={size}>
                    {label}
                </Button>
            }
            title={title}
            description={description}
            confirmLabel={confirmLabel ?? label}
            destructive={destructive}
            requireReason={requireReason}
            processing={action.processing}
            error={action.error}
            onConfirm={(reason, close) => action.run(url, { ...extra, [field]: reason }, close)}
        />
    );
}

/**
 * Why a request is still waiting (Phase 11.1): nobody decides on a request they asked for or changed, whatever their
 * role, and nothing is approved automatically. `conflict` is 'requested', 'changed' or null.
 */
export function IndependenceNote({ conflict, noun, className = 'mt-3 text-xs text-muted-foreground' }) {
    const text =
        conflict === 'requested'
            ? `You asked for this ${noun}, so another approver must approve or reject it. It stays pending until then.`
            : conflict === 'changed'
              ? `You changed this ${noun} while it was waiting, so another approver must approve or reject it.`
              : `Waiting for an approver other than the person who asked for this ${noun}.`;

    return <p className={className}>{text}</p>;
}

/** Approve / reject buttons for something waiting on a decision by someone other than the person who asked. */
export function DecisionButtons({ base, noun }) {
    return (
        <div className="flex flex-wrap gap-2">
            <ActionButton
                url={`${base}/approve`}
                label="Approve"
                variant="default"
                title={`Approve this ${noun}?`}
                description="Add a note if you like. The decision is recorded with your name."
                field="note"
                requireReason={false}
            />
            <ActionButton
                url={`${base}/reject`}
                label="Reject"
                destructive
                title={`Reject this ${noun}?`}
                description="Say why, so the person who asked knows what to change."
                field="note"
            />
        </div>
    );
}

/**
 * A plain data table. Columns: { key, label, align, render(row) }. Shows an empty state when there are no rows.
 */
export function SimpleTable({ columns, rows, rowKey = 'id', empty, footer }) {
    if (!rows || rows.length === 0) {
        return <EmptyState title={empty?.title ?? 'Nothing here yet'} description={empty?.description} />;
    }

    return (
        <div className="table-wrap">
            <table className="data-table">
                <thead>
                    <tr>
                        {columns.map((column) => (
                            <th key={column.key} className={column.align === 'right' ? 'text-right' : undefined}>
                                {column.label}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row, index) => (
                        <tr key={row[rowKey] ?? index}>
                            {columns.map((column) => (
                                <td key={column.key} className={column.align === 'right' ? 'text-right tabular-nums' : undefined}>
                                    {column.render ? column.render(row) : (row[column.key] ?? '—')}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
                {footer && <tfoot>{footer}</tfoot>}
            </table>
        </div>
    );
}

/** "10%" for a percentage, "GHS 50.00" for a fixed amount. */
export function reductionLabel(type, value, currency) {
    if (type === 'percentage') {
        return `${String(value).replace(/\.?0+$/, '')}%`;
    }

    return formatMoney(value, currency);
}

/** Adds decimal strings exactly (cents as integers), for totals shown while a form is being filled in. */
export function sumAmounts(values) {
    const cents = values.reduce((total, value) => total + toCents(value), 0);

    return fromCents(cents);
}

export function toCents(value) {
    if (value === null || value === undefined || value === '' || !/^-?\d+(\.\d{0,2})?$/.test(String(value).trim())) {
        return 0;
    }

    const text = String(value).trim();
    const negative = text.startsWith('-');
    const [whole, fraction = ''] = text.replace('-', '').split('.');
    const cents = Number(whole) * 100 + Number(fraction.padEnd(2, '0').slice(0, 2));

    return negative ? -cents : cents;
}

export function fromCents(cents) {
    const negative = cents < 0;
    const absolute = Math.abs(cents);

    return `${negative ? '-' : ''}${Math.floor(absolute / 100)}.${String(absolute % 100).padStart(2, '0')}`;
}

/** Quantity × unit amount as a decimal string (quantities are whole numbers). */
export function lineTotal(quantity, unit) {
    const q = Number.parseInt(quantity, 10);

    return fromCents(Number.isFinite(q) ? q * toCents(unit) : 0);
}
