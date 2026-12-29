import { fireEvent, render, screen, within } from '@testing-library/react';

import { describe, expect, it, vi } from 'vitest';
import { PageHeader } from '@/components/shared/page-header';
import { PlaceholderPanel } from '@/components/shared/placeholder-panel';
import { Button } from '@/components/ui/button';
import { PlatformLayout } from '@/layouts/platform/platform-layout';
import { PortalLayout } from '@/layouts/portal/portal-layout';
import { SchoolLayout } from '@/layouts/school/school-layout';
import { preloadPage, preloadPagesWhenIdle } from '@/utils/pages';

let currentUrl = '/platform';
let tenant = { context: 'platform', school: null };
let permissions = ['platform.dashboard.view', 'platform.schools.view', 'platform.subscriptions.view'];

// The menu's early loading (prefetch mode and cache time, page files) is shown as data attributes and spies.
vi.mock('@/utils/pages', () => ({ preloadPage: vi.fn(), preloadPagesWhenIdle: vi.fn(() => () => undefined) }));

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, prefetch, cacheFor, ...rest }) => (
        <a href={href} data-prefetch={prefetch} data-cache-for={cacheFor} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
    router: { post: vi.fn() },
    usePage: () => ({
        url: currentUrl,
        props: {
            name: 'School Management System',
            tenant,
            authorization: { context: 'platform', isPlatformUser: true, roles: ['Super Admin'], permissions, membership: null },
            platform: { name: 'School Management System', logoUrl: null, supportEmail: null },
            platformNotifications: { unread: 3, recent: [] },
            auth: { user: { id: 1, name: 'Ama Owusu', email: 'ama@example.test' } },
            flash: { success: null, error: null, status: null },
        },
    }),
}));

describe('workspace layouts', () => {
    it('renders the platform layout with its brand, navigation and content', () => {
        currentUrl = '/platform';
        permissions = ['platform.dashboard.view', 'platform.schools.view', 'platform.subscriptions.view'];
        render(
            <PlatformLayout>
                <p>Page content</p>
            </PlatformLayout>,
        );

        expect(screen.getAllByText('Platform administration').length).toBeGreaterThan(0);
        const nav = screen.getAllByRole('navigation', { name: 'Main navigation' })[0];
        expect(within(nav).getByRole('link', { name: 'Dashboard' })).toHaveAttribute('aria-current', 'page');
        expect(screen.getByText('Page content')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Notifications/ })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Account menu' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Open menu' })).toBeInTheDocument();
    });

    it('renders the school layout with a school name from the tenant context', () => {
        currentUrl = '/school';
        tenant = { context: 'school', school: { name: 'Bright Future Academy', logoUrl: null } };
        render(
            <SchoolLayout>
                <p>School content</p>
            </SchoolLayout>,
        );

        expect(screen.getAllByText('School administration').length).toBeGreaterThan(0);
        expect(screen.getAllByText('Bright Future Academy').length).toBeGreaterThan(0);
        expect(screen.getByText('School content')).toBeInTheDocument();
    });

    it('renders the portal layout foundation', () => {
        currentUrl = '/portal';
        tenant = { context: 'school', school: { name: 'Royal Academy', logoUrl: null } };
        render(
            <PortalLayout>
                <p>Portal content</p>
            </PortalLayout>,
        );

        expect(screen.getAllByText('Portal').length).toBeGreaterThan(0);
        expect(screen.getAllByText('Royal Academy').length).toBeGreaterThan(0);
        expect(screen.getByText('Portal content')).toBeInTheDocument();
    });
});

describe('platform navigation', () => {
    it('shows only the sections the user has permission for', () => {
        currentUrl = '/platform/schools';
        permissions = [...permissions, 'platform.billing.view'];
        render(
            <PlatformLayout>
                <p>Content</p>
            </PlatformLayout>,
        );

        const nav = screen.getAllByRole('navigation', { name: 'Main navigation' })[0];
        expect(within(nav).getByRole('link', { name: 'Schools' })).toHaveAttribute('aria-current', 'page');
        expect(within(nav).getByRole('link', { name: 'Dashboard' })).not.toHaveAttribute('aria-current');
        expect(within(nav).queryByRole('link', { name: 'Platform users' })).not.toBeInTheDocument();
        expect(within(nav).queryByText('Platform settings')).not.toBeInTheDocument();
        // Subscriptions arrived in Phase 6, billing and payments in Phase 7.
        expect(within(nav).getByRole('link', { name: 'Subscriptions' })).toHaveAttribute('href', '/platform/subscriptions');
        expect(within(nav).getByRole('link', { name: 'Billing and payments' })).toHaveAttribute('href', '/platform/billing');
        expect(within(nav).queryByText('Soon')).not.toBeInTheDocument();
    });

    it('loads the pages of its links early: data when pressed (or hovered, for main links), files when idle', () => {
        currentUrl = '/platform/schools';
        permissions = ['platform.dashboard.view', 'platform.schools.view', 'platform.subscriptions.view'];
        vi.mocked(preloadPagesWhenIdle).mockClear();
        render(
            <PlatformLayout>
                <p>Content</p>
            </PlatformLayout>,
        );

        const nav = screen.getAllByRole('navigation', { name: 'Main navigation' })[0];
        const dashboard = within(nav).getByRole('link', { name: 'Dashboard' });
        const plans = within(nav).getByRole('link', { name: 'Plans and pricing' });
        expect(dashboard).toHaveAttribute('data-prefetch', 'hover');
        expect(dashboard).toHaveAttribute('data-cache-for', '10s');
        expect(plans).toHaveAttribute('data-prefetch', 'click');
        expect(plans).toHaveAttribute('data-cache-for', '5s');

        // Only the pages of links this member sees, in menu order.
        expect(preloadPagesWhenIdle).toHaveBeenCalledWith([
            'platform/dashboard',
            'platform/schools/index',
            'platform/subscriptions/index',
            'platform/plans/index',
            'platform/addons/index',
            'platform/storage/index',
            'platform/subscriptions/activity',
        ]);

        fireEvent.pointerEnter(plans);
        expect(preloadPage).toHaveBeenCalledWith('platform/plans/index');
    });

    it('shows the unread notification count', () => {
        currentUrl = '/platform';
        render(
            <PlatformLayout>
                <p>Content</p>
            </PlatformLayout>,
        );

        expect(screen.getByRole('button', { name: 'Notifications, 3 unread' })).toBeInTheDocument();
    });
});

describe('school navigation', () => {
    it('shows Settings only to people who can manage school settings', () => {
        currentUrl = '/school/settings';
        tenant = { context: 'school', school: { name: 'Bright Future Academy', logoUrl: null } };
        permissions = ['school.dashboard.view'];
        const { unmount } = render(
            <SchoolLayout>
                <p>Content</p>
            </SchoolLayout>,
        );
        expect(
            within(screen.getAllByRole('navigation', { name: 'Main navigation' })[0]).queryByRole('link', { name: 'Settings' }),
        ).not.toBeInTheDocument();
        unmount();

        permissions = ['school.dashboard.view', 'school.settings.manage'];
        render(
            <SchoolLayout>
                <p>Content</p>
            </SchoolLayout>,
        );
        const nav = screen.getAllByRole('navigation', { name: 'Main navigation' })[0];
        expect(within(nav).getByRole('link', { name: 'Settings' })).toHaveAttribute('href', '/school/settings');
        expect(within(nav).getByRole('link', { name: 'Settings' })).toHaveAttribute('aria-current', 'page');
    });

    it('shows the Phase 9 people and academic sections by permission', () => {
        currentUrl = '/school/students/01HZX';
        tenant = { context: 'school', school: { name: 'Bright Future Academy', logoUrl: null } };
        // A teacher's defaults: students, classes and subjects, but not admissions, parents or staff records.
        permissions = ['students.view', 'classes.view', 'subjects.view'];
        render(
            <SchoolLayout>
                <p>Content</p>
            </SchoolLayout>,
        );
        const nav = screen.getAllByRole('navigation', { name: 'Main navigation' })[0];
        expect(within(nav).getByRole('link', { name: 'Students' })).toHaveAttribute('href', '/school/students');
        expect(within(nav).getByRole('link', { name: 'Students' })).toHaveAttribute('aria-current', 'page');
        expect(within(nav).getByRole('link', { name: 'Classes' })).toHaveAttribute('href', '/school/classes');
        expect(within(nav).getByRole('link', { name: 'Subjects' })).toHaveAttribute('href', '/school/subjects');
        for (const hidden of ['Admissions', 'Parents/Guardians', 'Teachers', 'Staff']) {
            expect(within(nav).queryByRole('link', { name: hidden })).not.toBeInTheDocument();
        }
    });

    it('uses the school colour for the logo badge when there is no logo', () => {
        currentUrl = '/school';
        tenant = { context: 'school', school: { name: 'Bright Future Academy', logoUrl: null, primaryColor: '#1A5FD0' } };
        render(
            <SchoolLayout>
                <p>Content</p>
            </SchoolLayout>,
        );

        expect(document.querySelector('[style*="background-color"]')).toHaveStyle({ backgroundColor: '#1A5FD0' });
    });
});

describe('shared components', () => {
    it('renders breadcrumbs with the last item marked as the current page', () => {
        render(<PageHeader title="Dashboard" breadcrumbs={[{ title: 'Platform', href: '/platform' }, { title: 'Dashboard' }]} />);

        expect(screen.getByRole('heading', { name: 'Dashboard', level: 1 })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Platform' })).toHaveAttribute('href', '/platform');
        expect(screen.getByText('Dashboard', { selector: '[aria-current="page"]' })).toBeInTheDocument();
    });

    it('labels placeholder content clearly', () => {
        render(<PlaceholderPanel title="Schools" description="Coming later." />);

        expect(screen.getByText('Placeholder')).toBeInTheDocument();
        expect(screen.getByText('Coming later.')).toBeInTheDocument();
    });

    it('does not submit forms by accident: buttons default to type="button"', () => {
        render(<Button>Save</Button>);

        expect(screen.getByRole('button', { name: 'Save' })).toHaveAttribute('type', 'button');
    });
});
