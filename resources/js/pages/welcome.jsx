import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { AppLogo } from '@/components/shared/app-logo';
import { Button } from '@/components/ui/button';
import { routes } from '@/constants/routes';

export default function Welcome() {
    const { auth, name, tenant } = usePage().props;
    const school = tenant.school;
    const workspace = school ? routes.school : routes.platform;

    return (
        <>
            <Head title="Welcome" />
            <div className="flex min-h-svh flex-col bg-background">
                <header className="mx-auto flex w-full max-w-5xl items-center justify-between px-6 py-6">
                    <AppLogo
                        name={school?.name ?? name}
                        caption={school ? 'School management' : 'by KEKStudios'}
                        logoUrl={school?.logoUrl}
                    />
                    {auth.user ? (
                        <Button asChild variant="outline">
                            <Link href={workspace}>Open workspace</Link>
                        </Button>
                    ) : (
                        <Button asChild variant="outline">
                            <Link href={routes.login}>Sign in</Link>
                        </Button>
                    )}
                </header>
                <main className="mx-auto flex w-full max-w-5xl flex-1 flex-col justify-center px-6 pb-20">
                    <p className="mb-4 text-xs font-medium tracking-wide text-primary uppercase">
                        {school ? 'Welcome' : 'For schools in Ghana'}
                    </p>
                    <h1 className="max-w-2xl text-4xl leading-tight font-semibold sm:text-5xl">
                        {school ? school.name : 'One platform to run every part of your school.'}
                    </h1>
                    <p className="mt-5 max-w-xl text-sm leading-7 text-muted-foreground">
                        A modern school management system from KEKStudios. Students and admissions, staff, attendance, timetables,
                        examinations and report cards, fees and payments, messages to families, and portals for parents and students, in one
                        place.
                    </p>
                    <div className="mt-8 flex flex-wrap gap-3">
                        <Button asChild size="lg">
                            <Link href={auth.user ? workspace : routes.login}>
                                {auth.user ? 'Open workspace' : 'Sign in'}
                                <ArrowRight />
                            </Link>
                        </Button>
                        {!school && (
                            <Button asChild size="lg" variant="outline">
                                <Link href="/register">Register your school</Link>
                            </Button>
                        )}
                    </div>
                </main>
                <footer className="px-6 py-6 text-center text-xs text-muted-foreground">© KEKStudios</footer>
            </div>
        </>
    );
}
