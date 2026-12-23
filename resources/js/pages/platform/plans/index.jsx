import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { PageHeader } from '@/components/shared/page-header';
import { EmptyState } from '@/components/shared/empty-state';
import { PlanCard } from '@/components/subscriptions/panels';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

export default function PlansIndex({ plans, currency, discount, can }) {
    const unpriced = plans.filter((plan) => plan.active && !plan.customCapacity && !plan.prices.monthly && !plan.prices.termly);

    return (
        <>
            <Head title="Plans and pricing" />
            <PageHeader
                title="Plans and pricing"
                description={`Subscription plans, their entitlements and prices in ${currency}. Annual prices are derived from the monthly price with a ${discount}% discount.`}
                breadcrumbs={[{ title: 'Platform' }, { title: 'Plans and pricing' }]}
                actions={
                    can.manage && (
                        <Button asChild>
                            <Link href="/platform/plans/create">
                                <Plus />
                                New plan
                            </Link>
                        </Button>
                    )
                }
            />

            {unpriced.length > 0 && (
                <p className="mb-4 rounded-md border border-dashed p-3 text-[11px] text-muted-foreground">
                    Prices have not been set for {unpriced.map((plan) => plan.name).join(', ')}. Schools can start a free trial, but no paid
                    subscription can be created until a price is configured.
                </p>
            )}

            {plans.length === 0 ? (
                <EmptyState title="No plans yet" description="Create the first subscription plan." />
            ) : (
                <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                    {plans.map((plan) => (
                        <PlanCard key={plan.publicId} plan={plan}>
                            <Button asChild variant="outline" size="sm">
                                <Link href={`/platform/plans/${plan.publicId}`}>{can.manage ? 'Manage' : 'View'}</Link>
                            </Button>
                            <Badge variant={plan.active ? 'success' : 'muted'}>{plan.active ? 'Active' : 'Inactive'}</Badge>
                            <Badge variant="muted">
                                {plan.subscriptions} {plan.subscriptions === 1 ? 'school' : 'schools'}
                            </Badge>
                        </PlanCard>
                    ))}
                </div>
            )}
        </>
    );
}
