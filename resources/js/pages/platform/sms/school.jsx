import { Head, router, useForm } from '@inertiajs/react';
import { useEffect } from 'react';

import { SelectField, TextField } from '@/components/forms/fields';
import { AllowanceList, LedgerTable, WalletCards } from '@/components/sms/panels';
import { PageHeader } from '@/components/shared/page-header';
import { StatCard } from '@/components/shared/stat-card';
import { Button } from '@/components/ui/button';

/**
 * One school's SMS wallet. A correction is a ledger entry with a reason (audited), never an edit of the balance; the
 * form carries a one-time key so a double click records it once.
 */
export default function PlatformSchoolSms({ school, wallet, check, counts, ledger, allowances, adjustKey, can }) {
    const form = useForm({ credits: '', bucket: 'purchased', reason: '', key: adjustKey });

    // Each page load brings a new key, so the next adjustment is a new entry while a resubmission is not.
    useEffect(() => {
        form.setData('key', adjustKey);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [adjustKey]);

    const submit = (event) => {
        event.preventDefault();
        form.post(`/platform/sms/schools/${school.id}/adjust`, {
            preserveScroll: true,
            onSuccess: () => form.reset('credits', 'reason'),
        });
    };

    return (
        <>
            <Head title={`SMS · ${school.name}`} />
            <PageHeader
                title={school.name}
                description="SMS wallet, term allowances and the ledger."
                breadcrumbs={[{ title: 'Platform' }, { title: 'SMS', href: '/platform/sms' }, { title: school.name }]}
            />
            <WalletCards wallet={wallet} />
            <div className="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard label="Texts (30 days)" value={Object.values(counts.status).reduce((a, b) => a + b, 0)} />
                <StatCard label="Credits used (30 days)" value={counts.credits} />
                <StatCard
                    label="Ledger check"
                    value={check.consistent ? 'Matches' : 'Differs'}
                    hint={`Balance ${check.balance} · ledger ${check.ledger}`}
                />
                <StatCard label="Received in total" value={(wallet.included + wallet.purchased).toLocaleString('en-GB')} />
            </div>

            <div className="section-gap grid gap-4 lg:grid-cols-2">
                <section className="panel">
                    <h2 className="panel-title mb-3">Term allowances</h2>
                    <AllowanceList allowances={allowances} />
                </section>
                {can.adjust && (
                    <section className="panel">
                        <h2 className="panel-title">Adjust credits</h2>
                        <p className="mt-1 text-xs text-muted-foreground">
                            For corrections only. A negative number removes credits; a bucket can never go below zero. The reason is kept in
                            the ledger and the audit log.
                        </p>
                        <form className="mt-3 space-y-3" onSubmit={submit}>
                            <div className="grid gap-3 sm:grid-cols-2">
                                <TextField
                                    id="credits"
                                    label="Credits"
                                    inputMode="numeric"
                                    value={form.data.credits}
                                    onChange={(v) => form.setData('credits', v)}
                                    error={form.errors.credits}
                                />
                                <SelectField
                                    id="bucket"
                                    label="Bucket"
                                    value={form.data.bucket}
                                    options={[
                                        { value: 'purchased', label: 'Purchased credits' },
                                        { value: 'included', label: 'Included allowance' },
                                    ]}
                                    onChange={(v) => form.setData('bucket', v)}
                                    error={form.errors.bucket}
                                />
                            </div>
                            <TextField
                                id="reason"
                                label="Reason"
                                maxLength={250}
                                value={form.data.reason}
                                onChange={(v) => form.setData('reason', v)}
                                error={form.errors.reason ?? form.errors.key}
                            />
                            <div className="flex justify-end">
                                <Button type="submit" disabled={form.processing}>
                                    Record adjustment
                                </Button>
                            </div>
                        </form>
                    </section>
                )}
            </div>

            <section className="panel section-gap !p-0">
                <h2 className="panel-title p-4">Ledger</h2>
                <LedgerTable
                    ledger={ledger}
                    onPage={(page) =>
                        router.get(`/platform/sms/schools/${school.id}`, { page }, { preserveScroll: true, preserveState: true })
                    }
                />
            </section>
        </>
    );
}
