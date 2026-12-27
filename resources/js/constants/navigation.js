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
            { title: 'Dashboard', href: routes.platform, icon: LayoutDashboard, permission: 'platform.dashboard.view' },
            { title: 'Analytics', href: `${routes.platform}/analytics`, icon: PieChart, permission: 'platform.analytics.view' },
        ],
    },
    {
        title: 'Platform management',
        items: [
            { title: 'Schools', href: `${routes.platform}/schools`, icon: Building2, permission: 'platform.schools.view' },
            { title: 'Platform users', href: `${routes.platform}/users`, icon: Users, permission: 'platform.users.view' },
            { title: 'Roles and permissions', href: `${routes.platform}/roles`, icon: ShieldCheck, permission: 'platform.roles.view' },
        ],
    },
    {
        title: 'Business management',
        items: [
            {
                title: 'Subscriptions',
                href: `${routes.platform}/subscriptions`,
                icon: CreditCard,
                permission: 'platform.subscriptions.view',
            },
            { title: 'Plans and pricing', href: `${routes.platform}/plans`, icon: Tags, permission: 'platform.subscriptions.view' },
            { title: 'Usage and add-ons', href: `${routes.platform}/addons`, icon: Gauge, permission: 'platform.subscriptions.view' },
            // Phase 13: storage per school (a subscription entitlement) and SMS (providers, policy, wallets, reconciliation).
            { title: 'Storage', href: `${routes.platform}/storage`, icon: HardDrive, permission: 'platform.subscriptions.view' },
            { title: 'SMS', href: `${routes.platform}/sms`, icon: MessageSquare, permission: 'platform.sms.view' },
            {
                title: 'Subscription activity',
                href: `${routes.platform}/subscriptions/activity`,
                icon: History,
                permission: 'platform.subscriptions.view',
            },
            { title: 'Billing and payments', href: `${routes.platform}/billing`, icon: Wallet, permission: 'platform.billing.view' },
        ],
    },
    {
        title: 'Operations',
        items: [
            { title: 'Notifications', href: `${routes.platform}/notifications`, icon: Bell, permission: 'platform.notifications.view' },
            { title: 'Activity logs', href: `${routes.platform}/activity`, icon: Activity, permission: 'platform.activity.view' },
            { title: 'Support', href: `${routes.platform}/support`, icon: LifeBuoy, permission: 'platform.support.view' },
        ],
    },
    {
        title: 'Configuration',
        items: [
            { title: 'Platform settings', href: `${routes.platform}/settings`, icon: Settings, permission: 'platform.settings.manage' },
        ],
    },
];

export const schoolNavigation = [
    {
        items: [
            { title: 'Dashboard', href: routes.school, icon: LayoutDashboard },
            { title: 'Reports and analytics', href: `${routes.school}/reports`, icon: PieChart, permission: 'reports.view' },
        ],
    },
    {
        title: 'People',
        items: [
            { title: 'Students', href: `${routes.school}/students`, icon: GraduationCap, permission: 'students.view' },
            { title: 'Admissions', href: `${routes.school}/admissions`, icon: UserPlus, permission: 'students.admit' },
            { title: 'Parents/Guardians', href: `${routes.school}/parents`, icon: UsersRound, permission: 'parents.view' },
            { title: 'Teachers', href: `${routes.school}/teachers`, icon: Users, permission: 'teachers.view' },
            { title: 'Staff', href: `${routes.school}/staff`, icon: Briefcase, permission: 'staff.view' },
        ],
    },
    {
        title: 'Academics',
        items: [
            { title: 'Classes', href: `${routes.school}/classes`, icon: School, permission: 'classes.view' },
            { title: 'Subjects', href: `${routes.school}/subjects`, icon: BookOpen, permission: 'subjects.view' },
            { title: 'Teaching assignments', href: `${routes.school}/teaching-assignments`, icon: Link2, permission: 'teachers.view' },
            { title: 'Timetable', href: `${routes.school}/timetable`, icon: CalendarClock, permission: 'timetable.view' },
            { title: 'Calendar', href: `${routes.school}/calendar`, icon: CalendarDays, permission: 'calendar.view' },
            { title: 'Promotions', href: `${routes.school}/promotions`, icon: ArrowUpCircle, permission: 'students.promote' },
        ],
    },
    {
        title: 'Attendance',
        items: [
            { title: 'Class registers', href: `${routes.school}/attendance`, icon: ClipboardCheck, permission: 'attendance.view' },
            { title: 'Staff attendance', href: `${routes.school}/staff-attendance`, icon: UserCheck, permission: 'staff_attendance.view' },
        ],
    },
    {
        title: 'Assessment',
        items: [
            { title: 'Examinations', href: `${routes.school}/examinations`, icon: FileText, permission: 'examinations.view' },
            { title: 'Academic reports', href: `${routes.school}/academic-reports`, icon: BarChart3, permission: 'reports.view' },
        ],
    },
    {
        // Phase 11: the school's own money (fees, payments, expenses). Not the platform subscription, which stays below.
        title: 'School finance',
        items: [
            { title: 'Finance dashboard', href: `${routes.school}/finance`, icon: Landmark, permission: 'finance.view' },
            { title: 'Student accounts', href: `${routes.school}/finance/accounts`, icon: Users, permission: 'finance.invoices.view' },
            { title: 'Invoices', href: `${routes.school}/finance/invoices`, icon: ReceiptText, permission: 'finance.invoices.view' },
            { title: 'Payments', href: `${routes.school}/finance/payments`, icon: HandCoins, permission: 'finance.payments.view' },
            {
                title: 'Fee structures',
                href: `${routes.school}/finance/fee-structures`,
                icon: Layers,
                permission: 'finance.fee_structures.view',
            },
            { title: 'Discounts', href: `${routes.school}/finance/discounts`, icon: Percent, permission: 'finance.discounts.manage' },
            {
                title: 'Scholarships',
                href: `${routes.school}/finance/scholarships`,
                icon: Award,
                permission: 'finance.scholarships.manage',
            },
            { title: 'Expenses', href: `${routes.school}/finance/expenses`, icon: Receipt, permission: 'finance.expenses.view' },
            {
                title: 'Finance reports',
                href: `${routes.school}/finance/reports`,
                icon: FileSpreadsheet,
                permission: 'finance.reports.view',
            },
            { title: 'Finance settings', href: `${routes.school}/finance/settings`, icon: Coins, permission: 'finance.manage' },
        ],
    },
    {
        title: 'Inventory',
        items: [
            { title: 'Items and stock', href: `${routes.school}/inventory/items`, icon: Package, permission: 'inventory.view' },
            { title: 'Sales', href: `${routes.school}/inventory/sales`, icon: ShoppingCart, permission: 'inventory.sales.view' },
            { title: 'Purchases', href: `${routes.school}/inventory/purchases`, icon: Boxes, permission: 'inventory.view' },
            { title: 'Stock movements', href: `${routes.school}/inventory/movements`, icon: ArrowLeftRight, permission: 'inventory.view' },
            { title: 'Suppliers', href: `${routes.school}/suppliers`, icon: Truck, permission: 'inventory.view' },
            {
                title: 'Inventory reports',
                href: `${routes.school}/inventory/reports`,
                icon: BarChart3,
                permission: 'inventory.reports.view',
            },
        ],
    },
    {
        // Phase 12: announcements received and sent, notifications, message wording and the delivery log.
        title: 'Communication',
        items: [
            { title: 'Announcements', href: `${routes.school}/announcements`, icon: Megaphone },
            { title: 'Notifications', href: `${routes.school}/notifications`, icon: Bell },
            {
                title: 'Send announcements',
                href: `${routes.school}/communication/announcements`,
                icon: Send,
                permission: 'announcements.manage',
            },
            {
                title: 'Message templates',
                href: `${routes.school}/communication/templates`,
                icon: Mail,
                permission: 'communication.templates.manage',
            },
            {
                title: 'Delivery log',
                href: `${routes.school}/communication/deliveries`,
                icon: Activity,
                permission: 'communication.deliveries.view',
            },
            // Phase 13: SMS wallet and log (sms.view) and bulk SMS (sms.send).
            { title: 'SMS', href: `${routes.school}/sms`, icon: MessageSquare, permission: 'sms.view' },
            { title: 'Bulk SMS', href: `${routes.school}/sms/bulk`, icon: Send, permission: 'sms.send' },
        ],
    },
    {
        title: 'Administration',
        items: [
            { title: 'Users and roles', href: `${routes.school}/access`, icon: UserCog, permission: 'users.manage' },
            { title: 'Subscription', href: `${routes.school}/subscription`, icon: CreditCard, permission: 'subscription.view' },
            { title: 'Billing', href: `${routes.school}/billing`, icon: Wallet, permission: 'subscription.view' },
            { title: 'Add-ons', href: `${routes.school}/addons`, icon: PlusSquare, permission: 'subscription.view' },
            { title: 'Storage', href: `${routes.school}/storage`, icon: HardDrive, permission: 'storage.view' },
            { title: 'Activity log', href: `${routes.school}/audit`, icon: History, permission: 'audit.view' },
            { title: 'Settings', href: `${routes.school}/settings`, icon: Settings, permission: 'school.settings.manage' },
            { title: 'My account', href: `${routes.school}/account`, icon: UserCircle },
        ],
    },
];

export const portalNavigation = [{ items: [{ title: 'Home', href: routes.portal, icon: LayoutDashboard }] }];

/**
 * Phase 12. The portal menu for what the member is in this school (the `portal` shared prop): teaching links for
 * teachers (the attendance, examination and timetable pages are the school's own, filtered by permission), one link per
 * child for parents, and the student's own record. The server checks every page again.
 */
export function portalNavigationFor(portal) {
    const sections = [{ items: [{ title: 'Home', href: routes.portal, icon: LayoutDashboard }] }];

    if (portal?.teacher) {
        sections.push({
            title: 'Teaching',
            items: [
                { title: 'My classes', href: `${routes.portal}/teaching`, icon: School },
                { title: 'My timetable', href: `${routes.portal}/teaching/timetable`, icon: CalendarClock },
                { title: 'Class registers', href: `${routes.school}/attendance`, icon: ClipboardCheck, permission: 'attendance.view' },
                { title: 'Examinations', href: `${routes.school}/examinations`, icon: FileText, permission: 'examinations.view' },
                { title: 'Calendar', href: `${routes.school}/calendar`, icon: CalendarDays, permission: 'calendar.view' },
            ],
        });
    }

    if (portal?.children?.length) {
        sections.push({
            title: portal.children.length === 1 ? 'My child' : 'My children',
            items: portal.children.map((child) => ({
                title: child.name,
                href: `${routes.portal}/children/${child.id}`,
                icon: GraduationCap,
            })),
        });
    }

    if (portal?.student) {
        sections.push({ title: 'My school', items: [{ title: 'My record', href: `${routes.portal}/my`, icon: GraduationCap }] });
    }

    sections.push({
        title: 'Messages',
        items: [
            { title: 'Announcements', href: `${routes.portal}/announcements`, icon: Megaphone },
            { title: 'Notifications', href: `${routes.portal}/notifications`, icon: Bell },
        ],
    });
    sections.push({ title: 'Account', items: [{ title: 'My account', href: `${routes.portal}/account`, icon: UserCircle }] });

    return sections;
}
