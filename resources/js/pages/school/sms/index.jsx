import { Head, Link, router } from '@inertiajs/react';

import { AllowanceList, LedgerTable, PolicyNote, PurchaseTable, WalletCards } from '@/components/sms/panels';
import { PageHeader } from '@/components/shared/page-header';
import { StatCard } from '@/components/shared/stat-card';
import { AddonRequestDialog } from '@/components/subscriptions/plan-request-dialog';
import { Button } from '@/components/ui/button';

/** The school's SMS wallet: balance, term allowances, top-ups and the ledger. Balances come only from the ledger. */
export default function SmsIndex({ wallet, unavailable, counts, ledger, allowances, plan, topUpAddons, topUps, currency, can }) {
    const delivered = counts.delivery.delivered;
    const accepted = counts.status.submitted;

    return (
        <>
            <Head title="SMS" />
            <PageHeader
                title="SMS"
                description="Credits, term allowances and top-ups. Texts are charged from this wallet when they are handed to the SMS provider."
                breadcrumbs={[{ title: 'Communication' }, { title: 'SMS' }]}
                actions={
                    <div className="flex flex-wrap gap-2">
                        <Button asChild variant="outline">
                            <Link href="/school/sms/messages">Message log</Link>
                        </Button>
                        {can.send && (
                            <Button asChild>
                                <Link href="/school/sms/bulk/create">Send bulk SMS</Link>
                            </Button>
                        )}
                    </div>
                }
            />

            {unavailable && (
                <div className="panel mb-5 border-warning/40 bg-warning/5 text-sm" role="status">
                    <p className="font-medium">SMS cannot be sent at the moment</p>
                    <p className="mt-1 text-xs text-muted-foreground">{unavailable}</p>
                </div>
            )}

            <WalletCards wallet={wallet} />

            <div className="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard label="Accepted by the provider (30 days)" value={accepted.toLocaleString('en-GB')} />
                <StatCard label="Reported delivered (30 days)" value={delivered.toLocaleString('en-GB')} />
                <StatCard label="Failed (30 days)" value={counts.status.failed.toLocaleString('en-GB')} />
                <StatCard label="Credits used (30 days)" value={counts.credits.toLocaleString('en-GB')} />
            </div>

            <div className="section-gap grid gap-4 lg:grid-cols-2">
                <section className="panel">
                    <h2 className="panel-title">Term allowance</h2>
                    <p className="mt-1 mb-3 text-xs text-muted-foreground">
                        {plan
                            ? plan.allowancePerTerm === null || plan.allowancePerTerm === undefined
                                ? `The ${plan.name} plan has no SMS allowance set yet.`
                                : `The ${plan.name} plan includes ${plan.allowancePerTerm.toLocaleString('en-GB')} SMS credits per academic term, added once per term.`
                            : 'The school has no subscription, so no allowance is added.'}
                    </p>
                    <AllowanceList allowances={allowances} />
                </section>
                <section className="panel">
                    <h2 className="panel-title">How credits are used</h2>
                    <div className="mt-2">
                        <PolicyNote policy={wallet.policy} />
                    </div>
                </section>
            </div>

            <section className="panel section-gap !p-0">
                <div className="flex flex-wrap items-center justify-between gap-2 p-4">
                    <div>
                        <h2 className="panel-title">SMS top-ups</h2>
                        <p className="text-xs text-muted-foreground">
                            Credits are added after the payment provider confirms the payment, never on return from the payment page.
                        </p>
                    </div>
                    {can.buy && topUpAddons.length > 0 && (
                        <AddonRequestDialog
                            trigger={<Button size="sm">Buy SMS credits</Button>}
                            url="/school/subscription/addons"
                            addons={topUpAddons}
                            currency={currency}
                        />
                    )}
                </div>
                {!can.buy && (
                    <p className="px-4 pb-3 text-xs text-muted-foreground">
                        Top-ups can be bought on an active, paid subscription by people who manage the subscription.
                    </p>
                )}
                <PurchaseTable rows={topUps} can={{ pay: can.pay, withdraw: can.withdraw }} empty="No SMS credits have been bought yet." />
            </section>

            <section className="panel section-gap !p-0">
                <h2 className="panel-title p-4">Wallet history</h2>
                <LedgerTable
                    ledger={ledger}
                    onPage={(page) => router.get('/school/sms', { page }, { preserveScroll: true, preserveState: true })}
                />
            </section>
        </>
    );
}
