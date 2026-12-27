import { Link } from '@inertiajs/react';

import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { EmptyState } from '@/components/shared/empty-state';
import { Pagination } from '@/components/shared/pagination';
import { ProgressBar } from '@/components/shared/progress-bar';
import { StatCard } from '@/components/shared/stat-card';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useAction } from '@/hooks/use-action';
import { formatDate, formatMoney } from '@/utils/format';

const number = (value) => (value ?? 0).toLocaleString('en-GB');

export function formatBytes(bytes) {
    if (bytes === null || bytes === undefined) {
        return '—';
    }
    if (bytes >= 1073741824) {
        return `${(bytes / 1073741824).toFixed(2)} GB`;
    }
    if (bytes >= 1048576) {
        return `${(bytes / 1048576).toFixed(1)} MB`;
    }

    return `${Math.round(bytes / 1024)} KB`;
}

/** Balance of the SMS wallet: what is left of the included allowance and of purchased credits. */
export function WalletCards({ wallet }) {
    return (
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard label="Credits available" value={number(wallet.balance)} featured />
            <StatCard label="Included allowance left" value={number(wallet.includedRemaining)} />
            <StatCard label="Purchased credits left" value={number(wallet.purchasedRemaining)} />
            <StatCard label="Used to date" value={number(wallet.consumed - wallet.returned)} />
        </div>
    );
}

/** How credits are charged and what happens to an unused allowance: the platform policy, in plain words. */
export function PolicyNote({ policy }) {
    return (
        <ul className="space-y-1 text-[11px] text-muted-foreground">
            <li>
                One SMS segment costs {policy.creditsPerSegment} {policy.creditsPerSegment === 1 ? 'credit' : 'credits'}. A text is charged
                when it is handed to the SMS provider; if the provider refuses it or cannot be reached, the credits are returned.
            </li>
            <li>
                {policy.refundUndelivered
                    ? 'Credits are also returned when the provider reports that a text could not be delivered.'
                    : 'A text the provider accepted stays charged, even if it is later reported as not delivered.'}
            </li>
            <li>Included allowance credits are used before purchased credits.</li>
            <li>
                {policy.allowanceExpiry === 'term_end'
                    ? 'What is left of a term’s allowance expires when the term ends (when the term is closed or the next term starts, or after its end date). Purchased credits do not expire.'
                    : 'What is left of a term’s allowance carries over to the next term. Purchased credits do not expire.'}
            </li>
        </ul>
    );
}

export function LedgerTable({ ledger, onPage, empty = 'No credits have been received or used yet.' }) {
    if (ledger.data.length === 0) {
        return <EmptyState title="No wallet history" description={empty} />;
    }

    return (
        <>
            <div className="table-wrap">
                <table className="data-table">
                    <thead>
                        <tr>
                            <th>When</th>
                            <th>Entry</th>
                            <th className="text-right">Credits</th>
                            <th className="text-right">Balance after</th>
                            <th>Reference</th>
                        </tr>
                    </thead>
                    <tbody>
                        {ledger.data.map((t) => (
                            <tr key={t.id}>
                                <td className="text-xs">{formatDate(t.createdAt, true)}</td>
                                <td>
                                    <p className="font-medium">{t.typeLabel}</p>
                                    <p className="text-xs text-muted-foreground">
                                        {t.description ?? ''}
                                        {t.term ? ` · ${t.term}` : ''}
                                    </p>
                                </td>
                                <td className={`text-right tabular-nums ${t.credits < 0 ? 'text-destructive' : ''}`}>
                                    {t.credits > 0 ? '+' : ''}
                                    {number(t.credits)}
                                </td>
                                <td className="text-right tabular-nums">{number(t.balanceAfter)}</td>
                                <td className="max-w-[14rem] truncate font-mono text-[11px] text-muted-foreground">{t.reference ?? '—'}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {onPage && <Pagination meta={ledger.meta} onPage={onPage} />}
        </>
    );
}

/** Term allowances received (and any that expired under the term-end policy). */
export function AllowanceList({ allowances }) {
    if (allowances.length === 0) {
        return (
            <p className="text-xs text-muted-foreground">
                No term allowance yet. The plan’s allowance is added once per academic term, when the term becomes active.
            </p>
        );
    }

    return (
        <ul className="divide-y">
            {allowances.map((a) => (
                <li key={a.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                    <div>
                        <p className="font-medium">{a.type === 'allowance' ? (a.term ?? 'Term allowance') : a.typeLabel}</p>
                        <p className="text-xs text-muted-foreground">
                            {formatDate(a.createdAt)}
                            {a.description ? ` · ${a.description}` : ''}
                        </p>
                    </div>
                    <span className={`tabular-nums ${a.credits < 0 ? 'text-destructive' : ''}`}>
                        {a.credits > 0 ? '+' : ''}
                        {number(a.credits)}
                    </span>
                </li>
            ))}
        </ul>
    );
}

/**
 * Add-on purchase requests with their payment state. Payment happens on the invoice (provider-hosted checkout); an
 * unpaid request can be withdrawn. Nothing here can mark anything as paid.
 */
export function PurchaseTable({ rows, can, showSchool = false, empty = 'Nothing has been bought yet.' }) {
    const action = useAction();

    if (rows.length === 0) {
        return <EmptyState title="No purchases" description={empty} />;
    }

    return (
        <div className="table-wrap">
            <table className="data-table">
                <thead>
                    <tr>
                        {showSchool && <th>School</th>}
                        <th>Add-on</th>
                        <th>Quantity</th>
                        <th>Amount</th>
                        <th>Payment</th>
                        <th>Status</th>
                        <th>Requested</th>
                        {can && <th className="text-right">Action</th>}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((p) => (
                        <tr key={p.id}>
                            {showSchool && <td>{p.school?.name ?? '—'}</td>}
                            <td>
                                <p className="font-medium">{p.name}</p>
                                <p className="text-xs text-muted-foreground">
                                    {p.typeLabel}
                                    {p.reference ? ` · ${p.reference}` : ''}
                                </p>
                            </td>
                            <td>
                                {p.quantity}
                                {p.units && p.unitLabel ? (
                                    <p className="text-xs text-muted-foreground">
                                        {number(p.units)} {p.unitLabel}
                                    </p>
                                ) : null}
                            </td>
                            <td className="tabular-nums">{formatMoney(p.amount, p.currency)}</td>
                            <td>
                                {p.invoice ? (
                                    <>
                                        {showSchool ? (
                                            <span className="text-xs">{p.invoice.number}</span>
                                        ) : (
                                            <Link
                                                href={`/school/billing/invoices/${p.invoice.id}`}
                                                className="text-xs text-primary underline"
                                            >
                                                {p.invoice.number}
                                            </Link>
                                        )}
                                        <div className="mt-1">
                                            <StatusBadge value={p.payment?.status ?? p.invoice.status} />
                                        </div>
                                        {p.payment?.reference && (
                                            <p className="font-mono text-[11px] text-muted-foreground">{p.payment.reference}</p>
                                        )}
                                    </>
                                ) : (
                                    '—'
                                )}
                            </td>
                            <td>
                                <StatusBadge value={p.status} />
                                {p.service && p.status === 'active' && (
                                    <p className="mt-1 text-xs text-muted-foreground">Delivery: {p.fulfilmentStatus.replace(/_/g, ' ')}</p>
                                )}
                                {p.activatedAt && <p className="text-xs text-muted-foreground">From {formatDate(p.activatedAt)}</p>}
                                {p.expiresAt && <p className="text-xs text-muted-foreground">Until {formatDate(p.expiresAt)}</p>}
                            </td>
                            <td className="text-xs">{formatDate(p.requestedAt)}</td>
                            {can && (
                                <td className="text-right">
                                    {p.open && (
                                        <div className="flex justify-end gap-2">
                                            {can.pay && p.invoice && (
                                                <Button asChild size="sm">
                                                    <Link href={`/school/billing/invoices/${p.invoice.id}`}>Pay</Link>
                                                </Button>
                                            )}
                                            {can.withdraw && (
                                                <ConfirmDialog
                                                    trigger={
                                                        <Button size="sm" variant="outline">
                                                            Withdraw
                                                        </Button>
                                                    }
                                                    title="Withdraw this request"
                                                    description="The request and its invoice are cancelled. Nothing has been paid for it."
                                                    confirmLabel="Withdraw"
                                                    processing={action.processing}
                                                    error={action.error}
                                                    onConfirm={(_, close) =>
                                                        action.run(`/school/subscription/addons/${p.id}/withdraw`, {}, close)
                                                    }
                                                />
                                            )}
                                        </div>
                                    )}
                                </td>
                            )}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

/** Storage used against the quota, with the warning, full and not-configured states. */
export function StorageMeter({ storage }) {
    if (!storage.configured) {
        return (
            <div>
                <p className="text-2xl font-semibold">{formatBytes(storage.usedBytes)}</p>
                <p className="mt-1 text-xs text-muted-foreground">{storage.files.toLocaleString('en-GB')} files</p>
                <p className="mt-2 text-xs text-destructive">{storage.notice}</p>
            </div>
        );
    }

    return (
        <div className="space-y-2">
            <div className="flex items-baseline justify-between gap-2">
                <p className="text-2xl font-semibold">{formatBytes(storage.usedBytes)}</p>
                <p className="text-xs text-muted-foreground">of {formatBytes(storage.quotaBytes)}</p>
            </div>
            <ProgressBar value={storage.percent ?? 0} warning={storage.state !== 'ok'} label="Storage used" />
            <p className={`text-xs ${storage.state === 'ok' ? 'text-muted-foreground' : 'text-destructive'}`}>
                {storage.state === 'full'
                    ? 'Storage is full. New uploads are refused until files are removed or storage is added.'
                    : storage.state === 'warning'
                      ? `${storage.percent}% used. Uploads stop when the storage is full.`
                      : `${formatBytes(storage.availableBytes)} available · ${storage.files.toLocaleString('en-GB')} files`}
            </p>
        </div>
    );
}
