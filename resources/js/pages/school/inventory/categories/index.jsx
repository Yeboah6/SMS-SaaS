import { CategoryManager } from '@/components/finance/category-manager';

export default function InventoryCategories({ categories, statuses }) {
    return (
        <CategoryManager
            title="Inventory categories"
            description="Groups of items the school stocks and sells (exercise books, textbooks, stationery…)."
            breadcrumbs={[{ title: 'Inventory', href: '/school/inventory/items' }, { title: 'Categories' }]}
            categories={categories}
            statuses={statuses}
            baseUrl="/school/inventory/categories"
            permission="inventory.manage"
            countLabel="Items"
            countKey="items"
        />
    );
}
