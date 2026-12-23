import { Head } from '@inertiajs/react';
import { ArrowRight, PartyPopper } from 'lucide-react';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { PublicLayout } from '@/layouts/public-layout';
import { formatDate, formatMoney } from '@/utils/format';

export default function RegistrationWelcome({ school, continueUrl, plan }) {
    return (
        <PublicLayout>
            <Head title="School registered" />
            <div className="panel space-y-5">
                <PartyPopper className="size-9 text-primary" />
                <h1 className="text-2xl font-semibold">{school.name} is registered</h1>
                <p className="text-sm text-muted-foreground">
                    Your school's address is <b className="text-foreground">{school.address}</b>. Continue there to finish setting up the
                    school. You will sign in again on that address.
                </p>
                <div className="rounded-xl border p-4 text-sm">
                    {plan.subscription ? (
                        <p className="flex flex-wrap items-center gap-2">
                            {plan.subscription.plan} <StatusBadge value={plan.subscription.status} />
                            {plan.subscription.trialEndsAt && (
                                <span className="text-xs text-muted-foreground">until {formatDate(plan.subscription.trialEndsAt)}</span>
                            )}
                        </p>
                    ) : plan.option === 'custom' ? (
                        <p>{plan.selected}: our team will contact you to arrange your plan.</p>
                    ) : (
                        <p>No subscription yet. You can choose one during set-up.</p>
                    )}
                    {plan.pendingInvoice && (
                        <p className="mt-2 text-xs text-muted-foreground">
                            Invoice {plan.pendingInvoice.number} for {formatMoney(plan.pendingInvoice.amount, plan.pendingInvoice.currency)}{' '}
                            is waiting for payment. The plan starts once the payment provider confirms your payment.
                        </p>
                    )}
                    {plan.problem && <p className="mt-2 text-xs text-warning">{plan.problem}</p>}
                </div>
                {continueUrl && (
                    <Button asChild>
                        <a href={continueUrl}>
                            Continue set-up
                            <ArrowRight />
                        </a>
                    </Button>
                )}
            </div>
        </PublicLayout>
    );
}
