import { Link, router, usePage } from '@inertiajs/react';
import { ChevronDown, LogOut } from 'lucide-react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { routes } from '@/constants/routes';
import { useAuthorization } from '@/hooks/use-authorization';

function initials(name) {
    return name
        .split(' ')
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0].toUpperCase())
        .join('');
}

export function UserMenu() {
    const { auth, tenant, portal } = usePage().props;
    const user = auth.user;
    const { roles, can } = useAuthorization();
    const inSchool = tenant?.context === 'school';

    if (!user) {
        return null;
    }

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <button type="button" className="flex cursor-pointer items-center gap-2" aria-label="Account menu">
                    <span className="avatar">{initials(user.name)}</span>
                    <span className="profile-name max-w-32 truncate text-xs font-medium">{user.name}</span>
                    <ChevronDown size={13} className="profile-name text-muted-foreground" />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-60">
                <DropdownMenuLabel>
                    <p className="truncate">{user.name}</p>
                    <p className="mt-1 truncate font-normal text-muted-foreground">{user.email}</p>
                    {roles.length > 0 && <p className="mt-1 truncate font-normal text-primary">{roles.join(', ')}</p>}
                </DropdownMenuLabel>
                <DropdownMenuSeparator />
                {/* Phase 12: only the areas of the current site the member can open (the platform has its own address). */}
                {inSchool ? (
                    <>
                        {can('school.dashboard.view') && (
                            <DropdownMenuItem asChild>
                                <Link href={routes.school}>School administration</Link>
                            </DropdownMenuItem>
                        )}
                        {can('portal.access') && (
                            <DropdownMenuItem asChild>
                                <Link href={routes.portal}>Portal</Link>
                            </DropdownMenuItem>
                        )}
                        <DropdownMenuItem asChild>
                            <Link href={`${portal?.usesPortal ? routes.portal : routes.school}/account`}>My account</Link>
                        </DropdownMenuItem>
                    </>
                ) : (
                    <DropdownMenuItem asChild>
                        <Link href={routes.platform}>Platform administration</Link>
                    </DropdownMenuItem>
                )}
                <DropdownMenuSeparator />
                <DropdownMenuItem onSelect={() => router.post(routes.logout)}>
                    <LogOut />
                    Sign out
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
