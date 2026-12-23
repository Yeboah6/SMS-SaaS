import { Head, Link, useForm, usePage } from '@inertiajs/react';

import { InputError } from '@/components/shared/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { routes } from '@/constants/routes';
import { AuthLayout } from '@/layouts/auth-layout';

export default function ForgotPassword() {
    const { flash } = usePage().props;
    const form = useForm({ email: '' });

    const submit = (event) => {
        event.preventDefault();
        form.post(routes.forgotPassword);
    };

    return (
        <AuthLayout title="Forgot your password?" description="Enter your email and we will send you a reset link.">
            <Head title="Forgot password" />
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
                        autoComplete="email"
                        autoFocus
                        required
                        value={form.data.email}
                        onChange={(e) => form.setData('email', e.target.value)}
                        aria-invalid={Boolean(form.errors.email)}
                    />
                    <InputError message={form.errors.email} />
                </div>
                <Button className="w-full" type="submit" disabled={form.processing}>
                    {form.processing ? 'Sending…' : 'Email reset link'}
                </Button>
            </form>
            <Link href={routes.login} className="mt-5 block text-center text-xs text-primary hover:underline">
                Back to sign in
            </Link>
        </AuthLayout>
    );
}
