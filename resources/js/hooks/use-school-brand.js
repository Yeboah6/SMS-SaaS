import { usePage } from '@inertiajs/react';

/** Brand for the school and portal layouts: the current school's name, with a neutral fallback. */
export function useSchoolBrand(caption) {
    const { tenant } = usePage().props;

    return {
        name: tenant.school?.name ?? 'Your school',
        caption,
        logoUrl: tenant.school?.logoUrl ?? null,
        color: tenant.school?.primaryColor ?? null,
    };
}
