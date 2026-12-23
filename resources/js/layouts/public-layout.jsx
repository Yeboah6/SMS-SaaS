import { Link, usePage } from '@inertiajs/react';
import { Moon, Sun } from 'lucide-react';

import { AppLogo } from '@/components/shared/app-logo';
import { Button } from '@/components/ui/button';
import { Toaster } from '@/components/ui/sonner';
import { routes } from '@/constants/routes';
import { useAppearance } from '@/hooks/use-appearance';
import { useFlashToasts } from '@/hooks/use-flash-toasts';

/** Public pages of the platform (school registration). */
export function PublicLayout({ children, wide = false }) {
    const { appearance, toggle } = useAppearance();
    const { platform, auth } = usePage().props;
    useFlashToasts();

    return (
        <main className="min-h-svh bg-background px-4 py-6 sm:px-6">
            <header className="mx-auto flex max-w-5xl items-center justify-between gap-3">
                <Link href={routes.home}>
                    <AppLogo name={platform.name} caption="by KEKStudios" logoUrl={platform.logoUrl} />
                </Link>
                <div className="flex items-center gap-2">
                    {!auth.user && (
                        <Button asChild variant="ghost" size="sm">
                            <Link href={routes.login}>Sign in</Link>
                        </Button>
                    )}
                    <Button variant="ghost" size="icon" aria-label="Toggle appearance" onClick={toggle}>
                        {appearance === 'dark' ? <Sun /> : <Moon />}
                    </Button>
                </div>
            </header>
            <div className={wide ? 'mx-auto my-8 w-full max-w-5xl' : 'mx-auto my-12 w-full max-w-lg'}>{children}</div>
            <footer className="text-center text-xs text-muted-foreground">© KEKStudios</footer>
            <Toaster />
        </main>
    );
}
