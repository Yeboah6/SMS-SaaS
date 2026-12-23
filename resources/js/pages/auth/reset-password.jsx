import { Head, useForm } from '@inertiajs/react';

import { PasswordInput } from '@/components/forms/password-input';
import { InputError } from '@/components/shared/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { routes } from '@/constants/routes';
import { AuthLayout } from '@/layouts/auth-layout';

export default function ResetPassword({ token, email }) {
    const form = useForm({ token, email, password: '', password_confirmation: '' });

    const submit = (event) => {
        event.preventDefault();
        form.post(routes.resetPassword, { onFinish: () => form.reset('password', 'password_confirmation') });
    };

    return (
        <AuthLayout title="Reset your password" description="Choose a new password for your account.">
            <Head title="Reset password" />
            <form className="space-y-4" onSubmit={submit}>
                <div className="space-y-2">
                    <Label htmlFor="email">Email address</Label>
                    <Input
                        id="email"
                        type="email"
                        autoComplete="username"
                        required
                        value={form.data.email}
                        onChange={(e) => form.setData('email', e.target.value)}
                        aria-invalid={Boolean(form.errors.email)}
                    />
                    <InputError message={form.errors.email} />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="password">New password</Label>
                    <PasswordInput
                        id="password"
                        autoComplete="new-password"
                        autoFocus
                        required
                        value={form.data.password}
                        onChange={(e) => form.setData('password', e.target.value)}
                        aria-invalid={Boolean(form.errors.password)}
                    />
                    <InputError message={form.errors.password} />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="password_confirmation">Confirm new password</Label>
                    <PasswordInput
                        id="password_confirmation"
                        autoComplete="new-password"
                        required
                        value={form.data.password_confirmation}
                        onChange={(e) => form.setData('password_confirmation', e.target.value)}
                    />
                </div>
                <Button className="w-full" type="submit" disabled={form.processing}>
                    {form.processing ? 'Saving…' : 'Reset password'}
                </Button>
            </form>
        </AuthLayout>
    );
}
