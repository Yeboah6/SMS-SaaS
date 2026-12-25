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
    Link2,
    Package,
    Percent,
    Receipt,
    ReceiptText,
    School,
    Settings,
    ShieldCheck,
    ShoppingCart,
    Tags,
    Truck,
    UserCheck,
    UserPlus,
    Users,
    UsersRound,
    Wallet,
} from 'lucide-react';

import { routes } from './routes';

export const platformNavigation = [
    {
        title: 'Overview',
        items: [{ title: 'Dashboard', href: routes.platform, icon: LayoutDashboard, permission: 'platform.dashboard.view' }],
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
    { items: [{ title: 'Dashboard', href: routes.school, icon: LayoutDashboard }] },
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
        title: 'Administration',
        items: [
            { title: 'Subscription', href: `${routes.school}/subscription`, icon: CreditCard, permission: 'subscription.view' },
            { title: 'Billing', href: `${routes.school}/billing`, icon: Wallet, permission: 'subscription.view' },
            { title: 'Settings', href: `${routes.school}/settings`, icon: Settings, permission: 'school.settings.manage' },
        ],
    },
];

export const portalNavigation = [{ items: [{ title: 'Home', href: routes.portal, icon: LayoutDashboard }] }];
