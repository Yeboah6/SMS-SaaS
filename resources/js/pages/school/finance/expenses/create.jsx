import { Head } from '@inertiajs/react';

import { ExpenseForm } from '@/components/finance/expense-form';
import { PageHeader } from '@/components/shared/page-header';

export default function CreateExpense({ options, today, currency }) {
    return (
        <>
            <Head title="Record expense" />
            <PageHeader
                title="Record expense"
                description="It counts in reports once approved by someone other than you. Receipts can be attached after saving."
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Expenses', href: '/school/finance/expenses' },
                    { title: 'Record' },
                ]}
            />
            <ExpenseForm
                options={options}
                today={today}
                currency={currency}
                url="/school/finance/expenses"
                cancelHref="/school/finance/expenses"
                submitLabel="Record expense"
            />
        </>
    );
}
