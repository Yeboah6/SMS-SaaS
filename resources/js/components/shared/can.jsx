import { useAuthorization } from '@/hooks/use-authorization';

/** Shows its children only when the user has the permission. Display only; the server enforces access. */
export function Can({ permission, children, fallback = null }) {
    const { can } = useAuthorization();

    return <>{can(permission) ? children : fallback}</>;
}
