import { CategoryManager } from '@/components/finance/category-manager';

export default function ExpenseCategories({ categories, statuses }) {
    return (
        <CategoryManager
            title="Expense categories"
            description="How the school groups its spending (utilities, maintenance, stationery…)."
            breadcrumbs={[
                { title: 'School finance', href: '/school/finance' },
                { title: 'Expenses', href: '/school/finance/expenses' },
                { title: 'Categories' },
            ]}
            categories={categories}
            statuses={statuses}
            baseUrl="/school/finance/expense-categories"
            permission="finance.expenses.manage"
            countLabel="Expenses"
            countKey="expenses"
        />
    );
}
