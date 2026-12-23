import { Head, Link, router, useForm } from '@inertiajs/react';
import { Building2 } from 'lucide-react';
import { InputError } from '@/components/shared/input-error';
import { Button } from '@/components/ui/button';
import { PublicLayout } from '@/layouts/public-layout';

export default function ConfirmRegistration({ token, state, schoolName, address, email, accountExists, signedInAs }) {
    const form = useForm({});
    const mismatch = signedInAs !== null && email !== null && signedInAs.toLowerCase() !== email.toLowerCase();

    return (
        <PublicLayout>
            <Head title="Confirm registration" />
            <div className="panel space-y-5">
                <Building2 className="size-9 text-primary" />
                {state !== 'valid' ? (
                    <>
                        <h1 className="text-2xl font-semibold">
                            {state === 'completed'
                                ? 'Already confirmed'
                                : state === 'expired'
                                  ? 'This link has expired'
                                  : 'This link is not valid'}
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            {state === 'completed'
                                ? 'This registration has been completed. Sign in at your school address to continue.'
                                : 'Register again to receive a new link.'}
                        </p>
                        <Button asChild>
                            <Link href={state === 'completed' ? '/login' : '/register'}>
                                {state === 'completed' ? 'Sign in' : 'Register again'}
                            </Link>
                        </Button>
                    </>
                ) : (
                    <>
                        <h1 className="text-2xl font-semibold">Create {schoolName}</h1>
                        <dl className="space-y-1 text-sm">
                            <div>
                                <dt className="inline text-muted-foreground">Address: </dt>
                                <dd className="inline font-medium">{address}</dd>
                            </div>
                            <div>
                                <dt className="inline text-muted-foreground">Administrator: </dt>
                                <dd className="inline font-medium">{email}</dd>
                            </div>
                        </dl>
                        {accountExists && signedInAs === null ? (
                            <>
                                <p className="text-sm text-muted-foreground">
                                    This email address already has an account. Sign in with it to continue; you will come back here
                                    afterwards.
                                </p>
                                <Button asChild>
                                    <Link href="/login">Sign in to continue</Link>
                                </Button>
                            </>
                        ) : mismatch ? (
                            <>
                                <p className="text-sm text-destructive">
                                    You are signed in as {signedInAs}. Sign out, then open the link again.
                                </p>
                                <Button variant="outline" onClick={() => router.post('/logout')}>
                                    Sign out
                                </Button>
                            </>
                        ) : (
                            <>
                                <p className="text-sm text-muted-foreground">
                                    {accountExists
                                        ? 'Your existing account becomes the administrator of the new school.'
                                        : 'This confirms your email address and creates your account and your school.'}
                                </p>
                                <Button disabled={form.processing} onClick={() => form.post(`/register/confirm/${token}`)}>
                                    {form.processing ? 'Creating your school…' : 'Confirm and create the school'}
                                </Button>
                            </>
                        )}
                        <InputError message={form.errors.registration} />
                    </>
                )}
            </div>
        </PublicLayout>
    );
}
