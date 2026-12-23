import { Head, Link } from '@inertiajs/react';

import { AppLogo } from '@/components/shared/app-logo';
import { Button } from '@/components/ui/button';
import { routes } from '@/constants/routes';

/** Full-page status screen (404, 403, 410…). Styled after Scholaris' not-found page. */
export function ErrorPage({ status, title, description, brandName, action = true }) {
    return (
        <main className="grid min-h-svh place-items-center bg-background p-6 text-center">
            <Head title={title} />
            <div className="max-w-md">
                {brandName && <AppLogo name={brandName} className="mb-10 justify-center" />}
                <p className="text-7xl font-bold tracking-tight text-foreground">{status}</p>
                <h1 className="mt-4 text-xl font-semibold">{title}</h1>
                <p className="mt-2 text-sm leading-6 text-muted-foreground">{description}</p>
                {action && (
                    <Button asChild className="mt-6">
                        <Link href={routes.home}>Back to home</Link>
                    </Button>
                )}
            </div>
        </main>
    );
}
