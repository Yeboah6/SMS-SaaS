import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';

import { PasswordInput } from '@/components/forms/password-input';
import { InputError } from '@/components/shared/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { routes } from '@/constants/routes';
import { AuthLayout } from '@/layouts/auth-layout';

export default function Login() {
    const { flash } = usePage().props;
    const form = useForm({ email: '', password: '', remember: false });

    const submit = (event) => {
        event.preventDefault();
        form.post(routes.login, { onFinish: () => form.reset('password') });
    };

    return (
        <AuthLayout title="Welcome back" description="Sign in to your account to continue.">
            <Head title="Sign in" />
            {flash.status && (
                <p role="status" className="mb-4 rounded-lg bg-success-soft p-3 text-xs text-success">
                    {flash.status}
                </p>
            )}
            <form className="space-y-4" onSubmit={submit}>
                <div className="space-y-2">
                    <Label htmlFor="email">Email address</Label>
                    <Input
                        id="email"
                        type="email"
                        autoComplete="username"
                        autoFocus
                        required
                        value={form.data.email}
                        onChange={(e) => form.setData('email', e.target.value)}
                        aria-invalid={Boolean(form.errors.email)}
                    />
                    <InputError message={form.errors.email} />
                </div>
                <div className="space-y-2">
                    <div className="flex items-center justify-between">
                        <Label htmlFor="password">Password</Label>
                        <Link href={routes.forgotPassword} className="text-xs text-primary hover:underline">
                            Forgot password?
                        </Link>
                    </div>
                    <PasswordInput
                        id="password"
                        autoComplete="current-password"
                        required
                        value={form.data.password}
                        onChange={(e) => form.setData('password', e.target.value)}
                        aria-invalid={Boolean(form.errors.password)}
                    />
                    <InputError message={form.errors.password} />
                </div>
                <label className="flex items-center gap-2 text-xs">
                    <input
                        type="checkbox"
                        className="size-4 accent-[var(--primary)]"
                        checked={form.data.remember}
                        onChange={(e) => form.setData('remember', e.target.checked)}
                    />
                    Remember me
                </label>
                <Button className="w-full" type="submit" disabled={form.processing}>
                    {form.processing ? 'Signing in…' : 'Sign in'}
                    {!form.processing && <ArrowRight />}
                </Button>
            </form>
        </AuthLayout>
    );
}
