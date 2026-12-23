import { usePage } from '@inertiajs/react';

/**
 * Display helpers for the current user's access. They only decide what is shown: the server
 * checks every request again, so hiding a button is never a security control.
 */
export function useAuthorization() {
    const { authorization } = usePage().props;

    return buildAuthorization(authorization);
}

export function buildAuthorization(authorization) {
    return {
        can: (permission) => authorization.permissions.includes(permission),
        hasRole: (role) => authorization.roles.includes(role),
        isPlatformUser: authorization.isPlatformUser,
        currentMembership: authorization.membership,
        roles: authorization.roles,
    };
}
