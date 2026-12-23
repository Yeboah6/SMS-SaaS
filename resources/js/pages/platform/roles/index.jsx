import { Head } from '@inertiajs/react';
import { PageHeader } from '@/components/shared/page-header';
import { Badge } from '@/components/ui/badge';

export default function PlatformRoles({ roles, permissions }) {
    return (
        <>
            <Head title="Roles and permissions" />
            <PageHeader
                title="Roles and permissions"
                description="Platform roles are defined by the application. Assign them from a platform user's page."
                breadcrumbs={[{ title: 'Platform' }, { title: 'Roles and permissions' }]}
            />
            <div className="grid gap-4 md:grid-cols-2">
                {roles.map((role) => (
                    <section key={role.name} className="panel">
                        <div className="flex items-center justify-between gap-3">
                            <h2 className="panel-title">{role.name}</h2>
                            <span className="text-[11px] text-muted-foreground">
                                {role.users} {role.users === 1 ? 'user' : 'users'}
                            </span>
                        </div>
                        <div className="mt-3 flex flex-wrap gap-1.5">
                            {role.permissions.map((permission) => (
                                <Badge key={permission} variant="default">
                                    {permission}
                                </Badge>
                            ))}
                        </div>
                    </section>
                ))}
            </div>
            <section className="panel section-gap">
                <h2 className="panel-title">Available platform permissions</h2>
                <div className="mt-3 flex flex-wrap gap-1.5">
                    {permissions.map((permission) => (
                        <Badge key={permission} variant="muted">
                            {permission}
                        </Badge>
                    ))}
                </div>
                <p className="mt-4 text-[11px] text-muted-foreground">
                    Role contents are read-only here. Editing them from the interface is deliberately not offered until it can be done
                    without risking privilege escalation. School roles are separate and managed inside each school.
                </p>
            </section>
        </>
    );
}
