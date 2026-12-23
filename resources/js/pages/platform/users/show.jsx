import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';

import { formatDate, formatRelative } from '@/utils/format';

export default function PlatformUserShow({ user, activity, roles, can, isSelf }) {
    const [role, setRole] = useState(roles.find((r) => !user.roles.includes(r)) ?? '');
    const base = `/platform/users/${user.id}`;
    const assignable = roles.filter((r) => !user.roles.includes(r));
    const suspended = user.status === 'suspended';

    return (
        <>
            <Head title={user.name} />
            <PageHeader
                title={user.name}
                description={user.email}
                breadcrumbs={[{ title: 'Platform' }, { title: 'Platform users', href: '/platform/users' }, { title: user.name }]}
            />
            <div className="grid gap-4 md:grid-cols-2">
                <section className="panel">
                    <h2 className="panel-title">Account</h2>
                    <div className="mt-3 text-xs">
                        <div className="flex justify-between border-b py-3">
                            <span className="text-muted-foreground">Status</span>
                            <StatusBadge value={user.status} />
                        </div>
                        <div className="flex justify-between border-b py-3">
                            <span className="text-muted-foreground">Last login</span>
                            <span>{formatDate(user.lastLoginAt, true)}</span>
                        </div>
                        <div className="flex justify-between py-3">
                            <span className="text-muted-foreground">Created</span>
                            <span>{formatDate(user.createdAt)}</span>
                        </div>
                    </div>
                    {can.manageAccount && (
                        <div className="mt-4">
                            {suspended ? (
                                <Button
                                    variant="outline"
                                    onClick={() => router.post(`${base}/status`, { status: 'active' }, { preserveScroll: true })}
                                >
                                    Reactivate account
                                </Button>
                            ) : (
                                <ConfirmDialog
                                    trigger={<Button variant="destructive">Suspend account</Button>}
                                    title="Suspend account"
                                    description={`${user.name} will be signed out and unable to sign in until reactivated.`}
                                    confirmLabel="Suspend"
                                    destructive
                                    onConfirm={(_, close) =>
                                        router.post(`${base}/status`, { status: 'suspended' }, { preserveScroll: true, onSuccess: close })
                                    }
                                />
                            )}
                        </div>
                    )}
                    {isSelf && (
                        <p className="mt-4 text-[11px] text-muted-foreground">
                            This is your own account. You cannot change your own roles or status.
                        </p>
                    )}
                </section>

                <section className="panel">
                    <h2 className="panel-title">Platform roles</h2>
                    <ul className="mt-3 divide-y">
                        {user.roles.map((name) => (
                            <li key={name} className="flex items-center justify-between py-3 text-xs">
                                <span className="font-medium">{name}</span>
                                {can.assignRoles && !isSelf && user.roles.length > 1 && (
                                    <ConfirmDialog
                                        trigger={
                                            <Button size="sm" variant="outline">
                                                Remove
                                            </Button>
                                        }
                                        title={`Remove ${name}`}
                                        description={`${user.name} will lose the permissions of this role.`}
                                        confirmLabel="Remove role"
                                        destructive
                                        onConfirm={(_, close) =>
                                            router.delete(`${base}/roles/${encodeURIComponent(name)}`, {
                                                preserveScroll: true,
                                                onSuccess: close,
                                            })
                                        }
                                    />
                                )}
                            </li>
                        ))}
                    </ul>
                    {can.assignRoles && !isSelf && assignable.length > 0 && (
                        <div className="mt-4 flex gap-2">
                            <select
                                className="field flex-1"
                                aria-label="Role to assign"
                                value={role}
                                onChange={(event) => setRole(event.target.value)}
                            >
                                {assignable.map((name) => (
                                    <option key={name}>{name}</option>
                                ))}
                            </select>
                            <Button disabled={!role} onClick={() => router.post(`${base}/roles`, { role }, { preserveScroll: true })}>
                                Assign
                            </Button>
                        </div>
                    )}
                </section>
            </div>

            <section className="panel section-gap">
                <h2 className="panel-title">Audit activity</h2>
                {activity.data.length === 0 ? (
                    <EmptyState title="No activity recorded" />
                ) : (
                    <>
                        <ul className="mt-3 divide-y">
                            {activity.data.map((log) => (
                                <li key={log.id} className="py-3 text-xs">
                                    <p className="font-medium">{log.label}</p>
                                    <p className="mt-1 text-[10px] text-muted-foreground">
                                        {log.actor?.name ?? 'System'} · {formatRelative(log.at)}
                                    </p>
                                </li>
                            ))}
                        </ul>
                        <Pagination
                            meta={activity.meta}
                            onPage={(page) => router.get(base, { activity_page: page }, { preserveScroll: true, preserveState: true })}
                        />
                    </>
                )}
            </section>
        </>
    );
}
