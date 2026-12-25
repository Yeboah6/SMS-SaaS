import { CategoryManager } from '@/components/finance/category-manager';

export default function FeeCategories({ categories, statuses }) {
    return (
        <CategoryManager
            title="Fee categories"
            description="The kinds of fees the school charges (tuition, ICT, PTA levy…). Fee structures set the amounts."
            breadcrumbs={[{ title: 'School finance', href: '/school/finance' }, { title: 'Fee categories' }]}
            categories={categories}
            statuses={statuses}
            baseUrl="/school/finance/fee-categories"
            permission="finance.fee_categories.manage"
            withCode
            countLabel="Fee structures"
            countKey="structures"
        />
    );
}
