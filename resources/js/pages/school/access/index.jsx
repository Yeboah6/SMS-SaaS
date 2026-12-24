import { Head, router, useForm } from '@inertiajs/react';
import { PageHeader } from '@/components/shared/page-header';
import { InputError } from '@/components/shared/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';

const statusVariant = { active: 'success', invited: 'warning', suspended: 'muted', revoked: 'danger' };

export default function AccessIndex({ roles, members, invitations }) {
    // Only the roles this user may give out; the server checks again.
    const assignable = roles.filter((role) => role.assignable);
    const form = useForm({ email: '', role_id: assignable[0]?.id ?? '' });

    return (
        <>
            <Head title="Access" />
            <PageHeader
                title="Access"
                description="Members, roles and invitations for this school."
                breadcrumbs={[{ title: 'School' }, { title: 'Access' }]}
            />

            <section className="panel">
                <h2 className="panel-title">Invite someone</h2>
                <form
                    className="mt-4 flex flex-wrap items-end gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post('/school/invitations', { preserveScroll: true, onSuccess: () => form.reset('email') });
                    }}
                >
                    <div className="min-w-64 flex-1 space-y-2">
                        <Label htmlFor="invite-email">Email address</Label>
                        <Input
                            id="invite-email"
                            type="email"
                            required
                            value={form.data.email}
                            onChange={(e) => form.setData('email', e.target.value)}
                        />
                        <InputError message={form.errors.email} />
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="invite-role">Role</Label>
                        <select
                            id="invite-role"
                            className="field"
                            value={form.data.role_id}
                            onChange={(e) => form.setData('role_id', Number(e.target.value))}
                        >
                            {assignable.map((role) => (
                                <option key={role.id} value={role.id}>
                                    {role.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <Button type="submit" disabled={form.processing}>
                        Send invitation
                    </Button>
                </form>
            </section>

            <section className="panel section-gap">
                <h2 className="panel-title">Members</h2>
                <div className="table-wrap mt-4">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Name</TableHead>
                                <TableHead>Roles</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {members.map((member) => (
                                <TableRow key={member.id}>
                                    <TableCell>
                                        <p className="font-medium">{member.name}</p>
                                        <p className="text-muted-foreground">{member.email}</p>
                                    </TableCell>
                                    <TableCell>{member.roles.join(', ') || '—'}</TableCell>
                                    <TableCell>
                                        <Badge variant={statusVariant[member.status] ?? 'muted'}>{member.status}</Badge>
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {member.status === 'active' && (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() =>
                                                    router.post(`/school/members/${member.id}/suspend`, {}, { preserveScroll: true })
                                                }
                                            >
                                                Suspend
                                            </Button>
                                        )}
                                        {member.status === 'suspended' && (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() =>
                                                    router.post(`/school/members/${member.id}/reinstate`, {}, { preserveScroll: true })
                                                }
                                            >
                                                Reinstate
                                            </Button>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </section>

            <section className="panel section-gap">
                <h2 className="panel-title">Pending invitations</h2>
                {invitations.length === 0 ? (
                    <p className="mt-3 text-xs text-muted-foreground">No pending invitations.</p>
                ) : (
                    <ul className="mt-3 divide-y">
                        {invitations.map((invitation) => (
                            <li key={invitation.id} className="flex items-center justify-between gap-3 py-3">
                                <span>
                                    {invitation.email} <span className="text-muted-foreground">· {invitation.role}</span>
                                    {invitation.expired && (
                                        <Badge variant="danger" className="ml-2">
                                            Expired
                                        </Badge>
                                    )}
                                </span>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() => router.delete(`/school/invitations/${invitation.id}`, { preserveScroll: true })}
                                >
                                    Revoke
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <section className="panel section-gap">
                <h2 className="panel-title">Roles</h2>
                <div className="table-wrap mt-4">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Role</TableHead>
                                <TableHead>Permissions</TableHead>
                                <TableHead>Members</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {roles.map((role) => (
                                <TableRow key={role.id}>
                                    <TableCell>
                                        {role.name} {role.system && <Badge variant="muted">System</Badge>}
                                    </TableCell>
                                    <TableCell>{role.permissions.length}</TableCell>
                                    <TableCell>{role.members}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </section>
        </>
    );
}
