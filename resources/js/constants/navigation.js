import {
    Activity,
    ArrowLeftRight,
    ArrowUpCircle,
    Award,
    BarChart3,
    Bell,
    BookOpen,
    Boxes,
    Briefcase,
    Building2,
    CalendarClock,
    CalendarDays,
    ClipboardCheck,
    Coins,
    CreditCard,
    FileSpreadsheet,
    FileText,
    Gauge,
    GraduationCap,
    HandCoins,
    History,
    Landmark,
    Layers,
    LayoutDashboard,
    LifeBuoy,
    HardDrive,
    MessageSquare,
    PlusSquare,
    Link2,
    Mail,
    Megaphone,
    Package,
    Percent,
    PieChart,
    Receipt,
    ReceiptText,
    School,
    Settings,
    ShieldCheck,
    ShoppingCart,
    Send,
    Tags,
    Truck,
    UserCheck,
    UserCircle,
    UserCog,
    UserPlus,
    Users,
    UsersRound,
    Wallet,
} from 'lucide-react';

import { routes } from './routes';

export const platformNavigation = [
    {
        title: 'Overview',
        items: [
            {
                title: 'Dashboard',
                href: routes.platform,
                page: 'platform/dashboard',
                prefetch: 'hover',
                icon: LayoutDashboard,
                permission: 'platform.dashboard.view',
            },
            {
                title: 'Analytics',
                href: `${routes.platform}/analytics`,
                page: 'platform/analytics/index',
                icon: PieChart,
                permission: 'platform.analytics.view',
            },
        ],
    },
    {
        title: 'Platform management',
        items: [
            {
                title: 'Schools',
                href: `${routes.platform}/schools`,
                page: 'platform/schools/index',
                prefetch: 'hover',
                icon: Building2,
                permission: 'platform.schools.view',
            },
            {
                title: 'Platform users',
                href: `${routes.platform}/users`,
                page: 'platform/users/index',
                icon: Users,
                permission: 'platform.users.view',
            },
            {
                title: 'Roles and permissions',
                href: `${routes.platform}/roles`,
                page: 'platform/roles/index',
                icon: ShieldCheck,
                permission: 'platform.roles.view',
            },
        ],
    },
    {
        title: 'Business management',
        items: [
            {
                title: 'Subscriptions',
                href: `${routes.platform}/subscriptions`,
                page: 'platform/subscriptions/index',
                icon: CreditCard,
                permission: 'platform.subscriptions.view',
            },
            {
                title: 'Plans and pricing',
                href: `${routes.platform}/plans`,
                page: 'platform/plans/index',
                icon: Tags,
                permission: 'platform.subscriptions.view',
            },
            {
                title: 'Usage and add-ons',
                href: `${routes.platform}/addons`,
                page: 'platform/addons/index',
                icon: Gauge,
                permission: 'platform.subscriptions.view',
            },
            // Phase 13: storage per school (a subscription entitlement) and SMS (providers, policy, wallets, reconciliation).
            {
                title: 'Storage',
                href: `${routes.platform}/storage`,
                page: 'platform/storage/index',
                icon: HardDrive,
                permission: 'platform.subscriptions.view',
            },
            {
                title: 'SMS',
                href: `${routes.platform}/sms`,
                page: 'platform/sms/index',
                icon: MessageSquare,
                permission: 'platform.sms.view',
            },
            {
                title: 'Subscription activity',
                href: `${routes.platform}/subscriptions/activity`,
                page: 'platform/subscriptions/activity',
                icon: History,
                permission: 'platform.subscriptions.view',
            },
            {
                title: 'Billing and payments',
                href: `${routes.platform}/billing`,
                page: 'platform/billing/index',
                icon: Wallet,
                permission: 'platform.billing.view',
            },
        ],
    },
    {
        title: 'Operations',
        items: [
            {
                title: 'Notifications',
                href: `${routes.platform}/notifications`,
                page: 'platform/notifications/index',
                icon: Bell,
                permission: 'platform.notifications.view',
            },
            {
                title: 'Activity logs',
                href: `${routes.platform}/activity`,
                page: 'platform/activity/index',
                icon: Activity,
                permission: 'platform.activity.view',
            },
            {
                title: 'Support',
                href: `${routes.platform}/support`,
                page: 'platform/support/index',
                icon: LifeBuoy,
                permission: 'platform.support.view',
            },
        ],
    },
    {
        title: 'Configuration',
        items: [
            {
                title: 'Platform settings',
                href: `${routes.platform}/settings`,
                page: 'platform/settings/index',
                icon: Settings,
                permission: 'platform.settings.manage',
            },
        ],
    },
];

export const schoolNavigation = [
    {
        items: [
            { title: 'Dashboard', href: routes.school, page: 'school/dashboard', prefetch: 'hover', icon: LayoutDashboard },
            {
                title: 'Reports and analytics',
                href: `${routes.school}/reports`,
                page: 'school/reports/directory',
                icon: PieChart,
                permission: 'reports.view',
            },
        ],
    },
    {
        title: 'People',
        items: [
            {
                title: 'Students',
                href: `${routes.school}/students`,
                page: 'school/students/index',
                prefetch: 'hover',
                icon: GraduationCap,
                permission: 'students.view',
            },
            {
                title: 'Admissions',
                href: `${routes.school}/admissions`,
                page: 'school/admissions/index',
                icon: UserPlus,
                permission: 'students.admit',
            },
            {
                title: 'Parents/Guardians',
                href: `${routes.school}/parents`,
                page: 'school/parents/index',
                icon: UsersRound,
                permission: 'parents.view',
            },
            { title: 'Teachers', href: `${routes.school}/teachers`, page: 'school/staff/index', icon: Users, permission: 'teachers.view' },
            { title: 'Staff', href: `${routes.school}/staff`, page: 'school/staff/index', icon: Briefcase, permission: 'staff.view' },
        ],
    },
    {
        title: 'Academics',
        items: [
            { title: 'Classes', href: `${routes.school}/classes`, page: 'school/classes/index', icon: School, permission: 'classes.view' },
            {
                title: 'Subjects',
                href: `${routes.school}/subjects`,
                page: 'school/subjects/index',
                icon: BookOpen,
                permission: 'subjects.view',
            },
            {
                title: 'Teaching assignments',
                href: `${routes.school}/teaching-assignments`,
                page: 'school/teaching-assignments/index',
                icon: Link2,
                permission: 'teachers.view',
            },
            {
                title: 'Timetable',
                href: `${routes.school}/timetable`,
                page: 'school/timetable/index',
                icon: CalendarClock,
                permission: 'timetable.view',
            },
            {
                title: 'Calendar',
                href: `${routes.school}/calendar`,
                page: 'school/calendar/index',
                icon: CalendarDays,
                permission: 'calendar.view',
            },
            {
                title: 'Promotions',
                href: `${routes.school}/promotions`,
                page: 'school/promotions/index',
                icon: ArrowUpCircle,
                permission: 'students.promote',
            },
        ],
    },
    {
        title: 'Attendance',
        items: [
            {
                title: 'Class registers',
                href: `${routes.school}/attendance`,
                page: 'school/attendance/index',
                icon: ClipboardCheck,
                permission: 'attendance.view',
            },
            {
                title: 'Staff attendance',
                href: `${routes.school}/staff-attendance`,
                page: 'school/staff-attendance/index',
                icon: UserCheck,
                permission: 'staff_attendance.view',
            },
        ],
    },
    {
        title: 'Assessment',
        items: [
            {
                title: 'Examinations',
                href: `${routes.school}/examinations`,
                page: 'school/examinations/index',
                icon: FileText,
                permission: 'examinations.view',
            },
            {
                title: 'Academic reports',
                href: `${routes.school}/academic-reports`,
                page: 'school/academic-reports/index',
                icon: BarChart3,
                permission: 'reports.view',
            },
        ],
    },
    {
        // Phase 11: the school's own money (fees, payments, expenses). Not the platform subscription, which stays below.
        title: 'School finance',
        items: [
            {
                title: 'Finance dashboard',
                href: `${routes.school}/finance`,
                page: 'school/finance/dashboard',
                icon: Landmark,
                permission: 'finance.view',
            },
            {
                title: 'Student accounts',
                href: `${routes.school}/finance/accounts`,
                page: 'school/finance/accounts/index',
                icon: Users,
                permission: 'finance.invoices.view',
            },
            {
                title: 'Invoices',
                href: `${routes.school}/finance/invoices`,
                page: 'school/finance/invoices/index',
                icon: ReceiptText,
                permission: 'finance.invoices.view',
            },
            {
                title: 'Payments',
                href: `${routes.school}/finance/payments`,
                page: 'school/finance/payments/index',
                icon: HandCoins,
                permission: 'finance.payments.view',
            },
            {
                title: 'Fee structures',
                href: `${routes.school}/finance/fee-structures`,
                page: 'school/finance/fee-structures/index',
                icon: Layers,
                permission: 'finance.fee_structures.view',
            },
            {
                title: 'Discounts',
                href: `${routes.school}/finance/discounts`,
                page: 'school/finance/discounts/index',
                icon: Percent,
                permission: 'finance.discounts.manage',
            },
            {
                title: 'Scholarships',
                href: `${routes.school}/finance/scholarships`,
                page: 'school/finance/scholarships/index',
                icon: Award,
                permission: 'finance.scholarships.manage',
            },
            {
                title: 'Expenses',
                href: `${routes.school}/finance/expenses`,
                page: 'school/finance/expenses/index',
                icon: Receipt,
                permission: 'finance.expenses.view',
            },
            {
                title: 'Finance reports',
                href: `${routes.school}/finance/reports`,
                page: 'school/reports/index',
                icon: FileSpreadsheet,
                permission: 'finance.reports.view',
            },
            {
                title: 'Finance settings',
                href: `${routes.school}/finance/settings`,
                page: 'school/finance/settings',
                icon: Coins,
                permission: 'finance.manage',
            },
        ],
    },
    {
        title: 'Inventory',
        items: [
            {
                title: 'Items and stock',
                href: `${routes.school}/inventory/items`,
                page: 'school/inventory/items/index',
                icon: Package,
                permission: 'inventory.view',
            },
            {
                title: 'Sales',
                href: `${routes.school}/inventory/sales`,
                page: 'school/inventory/sales/index',
                icon: ShoppingCart,
                permission: 'inventory.sales.view',
            },
            {
                title: 'Purchases',
                href: `${routes.school}/inventory/purchases`,
                page: 'school/inventory/purchases/index',
                icon: Boxes,
                permission: 'inventory.view',
            },
            {
                title: 'Stock movements',
                href: `${routes.school}/inventory/movements`,
                page: 'school/inventory/movements/index',
                icon: ArrowLeftRight,
                permission: 'inventory.view',
            },
            {
                title: 'Suppliers',
                href: `${routes.school}/suppliers`,
                page: 'school/finance/suppliers/index',
                icon: Truck,
                permission: 'inventory.view',
            },
            {
                title: 'Inventory reports',
                href: `${routes.school}/inventory/reports`,
                page: 'school/reports/index',
                icon: BarChart3,
                permission: 'inventory.reports.view',
            },
        ],
    },
    {
        // Phase 12: announcements received and sent, notifications, message wording and the delivery log.
        title: 'Communication',
        items: [
            { title: 'Announcements', href: `${routes.school}/announcements`, page: 'school/announcements/index', icon: Megaphone },
            { title: 'Notifications', href: `${routes.school}/notifications`, page: 'school/notifications/index', icon: Bell },
            {
                title: 'Send announcements',
                href: `${routes.school}/communication/announcements`,
                page: 'school/communication/announcements/index',
                icon: Send,
                permission: 'announcements.manage',
            },
            {
                title: 'Message templates',
                href: `${routes.school}/communication/templates`,
                page: 'school/communication/templates/index',
                icon: Mail,
                permission: 'communication.templates.manage',
            },
            {
                title: 'Delivery log',
                href: `${routes.school}/communication/deliveries`,
                page: 'school/communication/deliveries/index',
                icon: Activity,
                permission: 'communication.deliveries.view',
            },
            // Phase 13: SMS wallet and log (sms.view) and bulk SMS (sms.send).
            { title: 'SMS', href: `${routes.school}/sms`, page: 'school/sms/index', icon: MessageSquare, permission: 'sms.view' },
            { title: 'Bulk SMS', href: `${routes.school}/sms/bulk`, page: 'school/sms/bulk/index', icon: Send, permission: 'sms.send' },
        ],
    },
    {
        title: 'Administration',
        items: [
            {
                title: 'Users and roles',
                href: `${routes.school}/access`,
                page: 'school/access/index',
                icon: UserCog,
                permission: 'users.manage',
            },
            {
                title: 'Subscription',
                href: `${routes.school}/subscription`,
                page: 'school/subscription/index',
                icon: CreditCard,
                permission: 'subscription.view',
            },
            {
                title: 'Billing',
                href: `${routes.school}/billing`,
                page: 'school/billing/index',
                icon: Wallet,
                permission: 'subscription.view',
            },
            {
                title: 'Add-ons',
                href: `${routes.school}/addons`,
                page: 'school/addons/index',
                icon: PlusSquare,
                permission: 'subscription.view',
            },
            {
                title: 'Storage',
                href: `${routes.school}/storage`,
                page: 'school/storage/index',
                icon: HardDrive,
                permission: 'storage.view',
            },
            { title: 'Activity log', href: `${routes.school}/audit`, page: 'school/audit/index', icon: History, permission: 'audit.view' },
            {
                title: 'Settings',
                href: `${routes.school}/settings`,
                page: 'school/settings/index',
                icon: Settings,
                permission: 'school.settings.manage',
            },
            { title: 'My account', href: `${routes.school}/account`, page: 'school/account/show', icon: UserCircle },
        ],
    },
];

export const portalNavigation = [
    { items: [{ title: 'Home', href: routes.portal, page: 'portal/home', prefetch: 'hover', icon: LayoutDashboard }] },
];

/**
 * Phase 12. The portal menu for what the member is in this school (the `portal` shared prop): teaching links for
 * teachers (the attendance, examination and timetable pages are the school's own, filtered by permission), one link per
 * child for parents, and the student's own record. The server checks every page again.
 */
export function portalNavigationFor(portal) {
    const sections = [{ items: [{ title: 'Home', href: routes.portal, page: 'portal/home', prefetch: 'hover', icon: LayoutDashboard }] }];

    if (portal?.teacher) {
        sections.push({
            title: 'Teaching',
            items: [
                { title: 'My classes', href: `${routes.portal}/teaching`, page: 'portal/teaching/classes', icon: School },
                {
                    title: 'My timetable',
                    href: `${routes.portal}/teaching/timetable`,
                    page: 'portal/teaching/timetable',
                    icon: CalendarClock,
                },
                {
                    title: 'Class registers',
                    href: `${routes.school}/attendance`,
                    page: 'school/attendance/index',
                    icon: ClipboardCheck,
                    permission: 'attendance.view',
                },
                {
                    title: 'Examinations',
                    href: `${routes.school}/examinations`,
                    page: 'school/examinations/index',
                    icon: FileText,
                    permission: 'examinations.view',
                },
                {
                    title: 'Calendar',
                    href: `${routes.school}/calendar`,
                    page: 'school/calendar/index',
                    icon: CalendarDays,
                    permission: 'calendar.view',
                },
            ],
        });
    }

    if (portal?.children?.length) {
        sections.push({
            title: portal.children.length === 1 ? 'My child' : 'My children',
            items: portal.children.map((child) => ({
                title: child.name,
                href: `${routes.portal}/children/${child.id}`,
                page: 'portal/children/show',
                icon: GraduationCap,
            })),
        });
    }

    if (portal?.student) {
        sections.push({
            title: 'My school',
            items: [{ title: 'My record', href: `${routes.portal}/my`, page: 'portal/my/show', icon: GraduationCap }],
        });
    }

    sections.push({
        title: 'Messages',
        items: [
            { title: 'Announcements', href: `${routes.portal}/announcements`, page: 'portal/announcements/index', icon: Megaphone },
            { title: 'Notifications', href: `${routes.portal}/notifications`, page: 'portal/notifications/index', icon: Bell },
        ],
    });
    sections.push({
        title: 'Account',
        items: [{ title: 'My account', href: `${routes.portal}/account`, page: 'portal/account/show', icon: UserCircle }],
    });

    return sections;
}
