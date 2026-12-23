import { Link, usePage } from '@inertiajs/react';

const tabs = [
    { href: '/platform/billing', label: 'Overview' },
    { href: '/platform/billing/payments', label: 'Transactions' },
    { href: '/platform/billing/invoices', label: 'Invoices' },
    { href: '/platform/billing/refunds', label: 'Refunds' },
    { href: '/platform/billing/reconciliation', label: 'Reconciliation' },
    { href: '/platform/billing/providers', label: 'Providers' },
];

/** Section tabs shared by the platform billing pages. */
export function BillingNav() {
    const { url } = usePage();
    const path = url.split('?')[0];

    return (
        <nav className="mb-6 flex flex-wrap gap-1 border-b" aria-label="Billing sections">
            {tabs.map((tab) => {
                const active = tab.href === '/platform/billing' ? path === tab.href : path.startsWith(tab.href);

                return (
                    <Link
                        key={tab.href}
                        href={tab.href}
                        aria-current={active ? 'page' : undefined}
                        className={`-mb-px border-b-2 px-3 py-2 text-xs ${active ? 'border-primary font-medium text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground'}`}
                    >
                        {tab.label}
                    </Link>
                );
            })}
        </nav>
    );
}
