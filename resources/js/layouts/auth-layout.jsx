import { usePage } from '@inertiajs/react';
import { LockKeyhole, Moon, Sun } from 'lucide-react';

import { AppLogo } from '@/components/shared/app-logo';
import { Button } from '@/components/ui/button';
import { useAppearance } from '@/hooks/use-appearance';

export function AuthLayout({ title, description, children }) {
    const { appearance, toggle } = useAppearance();
    const { tenant } = usePage().props;
    const school = tenant.school;

    return (
        <main className="min-h-svh bg-background px-6 py-8">
            <header className="mx-auto flex max-w-5xl items-center justify-between">
                <AppLogo
                    name={school?.name ?? 'School Management System'}
                    caption={school ? 'Sign in to your school' : 'by KEKStudios'}
                    logoUrl={school?.logoUrl}
                />
                <Button variant="ghost" size="icon" aria-label="Toggle appearance" onClick={toggle}>
                    {appearance === 'dark' ? <Sun /> : <Moon />}
                </Button>
            </header>
            <div className="mx-auto my-12 w-full max-w-sm sm:my-16">
                <div className="mb-8">
                    <LockKeyhole size={28} className="mb-5 text-primary" />
                    <h1 className="text-3xl font-semibold">{title}</h1>
                    <p className="mt-3 text-sm leading-6 text-muted-foreground">{description}</p>
                </div>
                {children}
            </div>
            <footer className="text-center text-xs text-muted-foreground">© KEKStudios</footer>
        </main>
    );
}
