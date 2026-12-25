import { Head } from '@inertiajs/react';

import { ExpenseForm } from '@/components/finance/expense-form';
import { PageHeader } from '@/components/shared/page-header';

export default function EditExpense({ expense, options, today, currency }) {
    return (
        <>
            <Head title={`Edit ${expense.reference}`} />
            <PageHeader
                title={`Edit ${expense.reference}`}
                description="An expense can be changed only while it waits for approval. Every change is recorded in the audit log."
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Expenses', href: '/school/finance/expenses' },
                    { title: expense.reference, href: `/school/finance/expenses/${expense.id}` },
                    { title: 'Edit' },
                ]}
            />
            <ExpenseForm
                initial={expense.form}
                options={options}
                today={today}
                currency={currency}
                url={`/school/finance/expenses/${expense.id}`}
                method="put"
                cancelHref={`/school/finance/expenses/${expense.id}`}
                submitLabel="Save expense"
            />
        </>
    );
}
