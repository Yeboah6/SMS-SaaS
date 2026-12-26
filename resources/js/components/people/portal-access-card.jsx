import { Send, UserX } from 'lucide-react';

import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useAction } from '@/hooks/use-action';
import { formatDate } from '@/utils/format';

/**
 * Portal access for a guardian or student record. Access is given only by an emailed invitation to the address on the
 * record, and starts when the person accepts it. Accounts are never created automatically.
 */
export function PortalAccessCard({ access, base, who }) {
    const invite = useAction();
    const remove = useAction();

    if (!access) {
        return null;
    }

    return (
        <section className="panel space-y-3 text-sm">
            <div className="flex items-center justify-between gap-2">
                <h2 className="panel-title">Portal access</h2>
                {access.linked ? (
                    <Badge variant="success">Active</Badge>
                ) : access.pending ? (
                    <Badge variant="warning">Invited</Badge>
                ) : (
                    <Badge variant="muted">None</Badge>
                )}
            </div>

            {access.linked && (
                <p>
                    Signs in as <b>{access.account.name}</b> ({access.account.email}).
                </p>
            )}
            {!access.linked && access.pending && (
                <p>
                    Invitation sent to <b>{access.pending.email}</b>. It expires on {formatDate(access.pending.expiresAt, true)}.
                </p>
            )}
            {!access.linked && !access.pending && (
                <p className="text-muted-foreground">
                    {access.email
                        ? `An invitation goes to ${access.email}, the address on this record. Access starts only when it is accepted.`
                        : 'Add an email address to this record before sending a portal invitation.'}
                </p>
            )}

            {access.canManage && (
                <div className="flex flex-wrap gap-2">
                    {!access.linked && access.email && (
                        <ConfirmDialog
                            trigger={
                                <Button size="sm">
                                    <Send className="size-4" /> {access.pending ? 'Send a new invitation' : 'Invite to the portal'}
                                </Button>
                            }
                            title="Send a portal invitation?"
                            description={`${access.email} receives an invitation to sign in to the ${who} portal. Any earlier invitation for this record stops working.`}
                            confirmLabel="Send invitation"
                            processing={invite.processing}
                            error={invite.error}
                            onConfirm={(_, close) => invite.run(`${base}/portal-invitation`, {}, close)}
                        />
                    )}
                    {access.linked && (
                        <ConfirmDialog
                            trigger={
                                <Button size="sm" variant="outline">
                                    <UserX className="size-4" /> Remove portal access
                                </Button>
                            }
                            title="Remove portal access?"
                            description="The account stops seeing this record in the portal. The account itself and any other roles it has are kept."
                            confirmLabel="Remove access"
                            destructive
                            processing={remove.processing}
                            error={remove.error}
                            onConfirm={(_, close) => remove.run(`${base}/portal-access`, {}, close, 'delete')}
                        />
                    )}
                </div>
            )}
        </section>
    );
}
