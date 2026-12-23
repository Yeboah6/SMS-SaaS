import { Head, Link, useForm } from '@inertiajs/react';
import { PasswordInput } from '@/components/forms/password-input';
import { InputError } from '@/components/shared/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { AuthLayout } from '@/layouts/auth-layout';

const unavailable = {
    invalid: 'This invitation link is not valid.',
    expired: 'This invitation has expired. Ask the school to send a new one.',
    revoked: 'This invitation was withdrawn by the school.',
    accepted: 'This invitation has already been used.',
};

export default function AcceptInvitation({ token, state, email, roleName, schoolName, accountExists, signedInAs }) {
    const form = useForm({ name: '', password: '', password_confirmation: '' });
    const url = `/invitations/${token}/accept`;

    if (state !== 'valid') {
        return (
            <AuthLayout title="Invitation" description={schoolName}>
                <Head title="Invitation" />
                <p role="alert" className="text-sm text-muted-foreground">
                    {unavailable[state]}
                </p>
            </AuthLayout>
        );
    }

    const needsAccount = !accountExists && !signedInAs;

    return (
        <AuthLayout title={`Join ${schoolName}`} description={`You have been invited as ${roleName ?? 'a member'}.`}>
            <Head title="Accept invitation" />
            <p className="mb-4 text-xs text-muted-foreground">Invitation for {email}</p>
            <form
                className="space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.post(url);
                }}
            >
                {needsAccount && (
                    <>
                        <div className="space-y-2">
                            <Label htmlFor="name">Your name</Label>
                            <Input id="name" required value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                            <InputError message={form.errors.name} />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="password">Password</Label>
                            <PasswordInput
                                id="password"
                                autoComplete="new-password"
                                required
                                value={form.data.password}
                                onChange={(e) => form.setData('password', e.target.value)}
                            />
                            <InputError message={form.errors.password} />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="password_confirmation">Confirm password</Label>
                            <PasswordInput
                                id="password_confirmation"
                                autoComplete="new-password"
                                required
                                value={form.data.password_confirmation}
                                onChange={(e) => form.setData('password_confirmation', e.target.value)}
                            />
                        </div>
                    </>
                )}
                {accountExists && !signedInAs && (
                    <p className="text-sm text-muted-foreground">You already have an account. Sign in to accept.</p>
                )}
                {signedInAs && <p className="text-sm text-muted-foreground">Signed in as {signedInAs}.</p>}
                <InputError message={form.errors.invitation} />
                <Button className="w-full" type="submit" disabled={form.processing}>
                    {accountExists && !signedInAs ? 'Sign in to accept' : 'Accept invitation'}
                </Button>
            </form>
            <Link href="/login" className="mt-5 block text-center text-xs text-primary hover:underline">
                Use a different account
            </Link>
        </AuthLayout>
    );
}
