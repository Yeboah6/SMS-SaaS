import { router, useForm } from '@inertiajs/react';
import { CheckCircle2, Circle, SkipForward } from 'lucide-react';
import { useState } from 'react';
import { SelectField, TextField } from '@/components/forms/fields';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { formatDate, titleCase } from '@/utils/format';

function Row({ label, children }) {
    return (
        <div className="flex justify-between gap-4 border-b py-2.5 text-xs last:border-0">
            <span className="text-muted-foreground">{label}</span>
            <span className="text-right font-medium">{children}</span>
        </div>
    );
}

/**
 * Onboarding progress of one school for platform staff. Read-only apart from two assisted actions that go through the
 * normal workflows: (re)sending the administrator invitation and emailing a set-up reminder. Nothing here edits the
 * school's own configuration.
 */
export function PlatformOnboardingPanel({ base, onboarding, canAssist, adminRoles }) {
    const invite = useForm({ email: onboarding?.administratorEmail ?? '', role: adminRoles[0] ?? '' });
    const [reminding, setReminding] = useState(false);
    const [remindError, setRemindError] = useState();

    if (onboarding === null) {
        return (
            <section className="panel">
                <h2 className="panel-title">Onboarding</h2>
                <p className="mt-2 text-xs text-muted-foreground">
                    This school was created before guided onboarding existed and has no onboarding record.
                </p>
            </section>
        );
    }

    const completed = onboarding.status === 'completed';
    const sendInvite = (event) => {
        event.preventDefault();
        invite.post(`${base}/onboarding/invitation`, { preserveScroll: true });
    };
    const remind = (close) =>
        router.post(
            `${base}/onboarding/reminder`,
            {},
            {
                preserveScroll: true,
                onStart: () => {
                    setReminding(true);
                    setRemindError(undefined);
                },
                onSuccess: close,
                onError: (errors) => setRemindError(errors.onboarding),
                onFinish: () => setReminding(false),
            },
        );

    return (
        <div className="grid gap-4 md:grid-cols-2">
            <section className="panel">
                <div className="flex items-center justify-between gap-2">
                    <h2 className="panel-title">Onboarding</h2>
                    <StatusBadge value={onboarding.status} />
                </div>
                <div
                    className="mt-3 h-2 overflow-hidden rounded-full bg-muted"
                    role="progressbar"
                    aria-valuenow={onboarding.progress}
                    aria-valuemin={0}
                    aria-valuemax={100}
                >
                    <div className="h-full bg-primary" style={{ width: `${onboarding.progress}%` }} />
                </div>
                <p className="mt-1 text-[11px] text-muted-foreground">{onboarding.progress}% of steps done</p>
                <div className="mt-3">
                    <Row label="Source">{onboarding.sourceLabel}</Row>
                    {onboarding.registeredBy && (
                        <Row label="Registered by">
                            {onboarding.registeredBy.name} ({onboarding.registeredBy.email})
                        </Row>
                    )}
                    <Row label="Registered">{formatDate(onboarding.registeredAt, true)}</Row>
                    <Row label="Started">{onboarding.startedAt ? formatDate(onboarding.startedAt, true) : 'Not started'}</Row>
                    <Row label="Last activity">{onboarding.lastActivityAt ? formatDate(onboarding.lastActivityAt, true) : '—'}</Row>
                    {onboarding.reminderSentAt && <Row label="Last reminder">{formatDate(onboarding.reminderSentAt, true)}</Row>}
                    {onboarding.completedAt && (
                        <Row label="Completed">
                            {formatDate(onboarding.completedAt, true)}
                            {onboarding.completedBy ? ` by ${onboarding.completedBy.name}` : ''}
                        </Row>
                    )}
                    {onboarding.abandonedAt && <Row label="Marked abandoned">{formatDate(onboarding.abandonedAt, true)}</Row>}
                    <Row label="Selected plan">
                        {onboarding.plan.name ?? '—'}
                        {onboarding.plan.option ? ` · ${titleCase(onboarding.plan.option)}` : ''}
                        {onboarding.plan.frequency ? ` · ${titleCase(onboarding.plan.frequency)}` : ''}
                    </Row>
                </div>
                {onboarding.plan.problem && (
                    <p className="mt-3 rounded-lg bg-warning-soft p-3 text-xs">Plan problem: {onboarding.plan.problem}</p>
                )}
            </section>

            <section className="panel">
                <h2 className="panel-title">Steps</h2>
                <ul className="mt-3 space-y-2">
                    {onboarding.steps.map((step) => (
                        <li key={step.key} className="flex items-center gap-2 text-xs">
                            {step.state === 'completed' ? (
                                <CheckCircle2 className="size-4 text-success" />
                            ) : step.state === 'skipped' ? (
                                <SkipForward className="size-4 text-muted-foreground" />
                            ) : (
                                <Circle className="size-4 text-muted-foreground" />
                            )}
                            <span className="flex-1">{step.label}</span>
                            {step.required && <span className="text-[10px] text-muted-foreground">Required</span>}
                            <span className="w-20 text-right text-muted-foreground">{titleCase(step.state)}</span>
                        </li>
                    ))}
                </ul>
                {onboarding.outstanding.length > 0 && (
                    <p className="mt-3 text-xs text-muted-foreground">Outstanding: {onboarding.outstanding.join(', ')}</p>
                )}
            </section>

            {!completed && (
                <section className="panel">
                    <h2 className="panel-title">Administrator invitation</h2>
                    {onboarding.invitation ? (
                        <div className="mt-2">
                            <Row label="Invited">{onboarding.administratorEmail}</Row>
                            <Row label="Invitation">
                                <StatusBadge value={onboarding.invitation.status} />
                            </Row>
                            <Row label="Sent">{formatDate(onboarding.invitation.sentAt, true)}</Row>
                            <Row label="Expires">{formatDate(onboarding.invitation.expiresAt, true)}</Row>
                        </div>
                    ) : (
                        <p className="mt-2 text-xs text-muted-foreground">No administrator invitation has been sent.</p>
                    )}
                    {canAssist && (
                        <form className="mt-4 space-y-3" onSubmit={sendInvite}>
                            <div className="grid gap-3 md:grid-cols-2">
                                <TextField
                                    id="invite-email"
                                    label="Administrator email"
                                    type="email"
                                    required
                                    value={invite.data.email}
                                    onChange={(value) => invite.setData('email', value)}
                                    error={invite.errors.email}
                                />
                                <SelectField
                                    id="invite-role"
                                    label="Role"
                                    value={invite.data.role}
                                    onChange={(value) => invite.setData('role', value)}
                                    options={adminRoles.map((r) => ({ value: r, label: titleCase(r) }))}
                                    error={invite.errors.role}
                                />
                            </div>
                            <p className="text-[11px] text-muted-foreground">
                                Uses the normal invitation workflow: a pending invitation to the same email is replaced. The link is emailed
                                by the configured mail transport.
                            </p>
                            <Button type="submit" variant="outline" disabled={invite.processing}>
                                {invite.processing ? 'Sending…' : onboarding.invitation ? 'Resend invitation' : 'Send invitation'}
                            </Button>
                        </form>
                    )}
                </section>
            )}

            {!completed && canAssist && (
                <section className="panel">
                    <h2 className="panel-title">Set-up reminder</h2>
                    <p className="mt-2 text-xs text-muted-foreground">
                        Emails the school's administrators a reminder listing the outstanding steps. It does not change the school.
                    </p>
                    <div className="mt-4">
                        <ConfirmDialog
                            trigger={<Button variant="outline">Send reminder</Button>}
                            title="Send a set-up reminder?"
                            description="The school's active administrators receive an email with the outstanding set-up steps. This is recorded in the activity log."
                            confirmLabel="Send reminder"
                            processing={reminding}
                            onConfirm={(_, close) => remind(close)}
                        />
                    </div>
                    {remindError && <p className="mt-2 text-xs text-destructive">{remindError}</p>}
                </section>
            )}
        </div>
    );
}
