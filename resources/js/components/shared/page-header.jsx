import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { Fragment } from 'react';

export function PageHeader({ title, description, breadcrumbs = [], actions }) {
    return (
        <div className="page-heading mb-6 flex items-center justify-between gap-5">
            <div className="min-w-0">
                {breadcrumbs.length > 0 && (
                    <nav aria-label="Breadcrumb" className="mb-2">
                        <ol className="flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground">
                            {breadcrumbs.map((item, index) => (
                                <Fragment key={`${item.title}-${index}`}>
                                    {index > 0 && <ChevronRight className="size-3" aria-hidden="true" />}
                                    <li>
                                        {item.href && index < breadcrumbs.length - 1 ? (
                                            <Link href={item.href} className="hover:text-primary">
                                                {item.title}
                                            </Link>
                                        ) : (
                                            <span
                                                aria-current={index === breadcrumbs.length - 1 ? 'page' : undefined}
                                                className={index === breadcrumbs.length - 1 ? 'text-foreground' : undefined}
                                            >
                                                {item.title}
                                            </span>
                                        )}
                                    </li>
                                </Fragment>
                            ))}
                        </ol>
                    </nav>
                )}
                <h1 className="text-2xl font-semibold">{title}</h1>
                {description && <p className="mt-2 max-w-2xl text-xs text-muted-foreground">{description}</p>}
            </div>
            {actions && <div className="header-actions flex items-center gap-2">{actions}</div>}
        </div>
    );
}
