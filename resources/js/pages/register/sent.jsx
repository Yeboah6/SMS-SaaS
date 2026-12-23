import { Head, Link } from '@inertiajs/react';
import { MailCheck } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { PublicLayout } from '@/layouts/public-layout';

export default function RegistrationSent({ email, hours }) {
    return (
        <PublicLayout>
            <Head title="Confirm your email" />
            <div className="panel space-y-4 text-center">
                <MailCheck className="mx-auto size-10 text-primary" />
                <h1 className="text-2xl font-semibold">Check your email</h1>
                <p className="text-sm text-muted-foreground">
                    If <b className="text-foreground">{email}</b> can receive mail, a confirmation link is on its way. Open it within{' '}
                    {hours} hours to finish registering your school.
                </p>
                <p className="text-xs text-muted-foreground">
                    Nothing has been created yet. If the email does not arrive, check spam or register again.
                </p>
                <Button asChild variant="outline">
                    <Link href="/register">Back to registration</Link>
                </Button>
            </div>
        </PublicLayout>
    );
}
