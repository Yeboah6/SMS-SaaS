<?php

namespace App\Enums;

enum PlatformRole: string
{
    case SuperAdmin = 'Super Admin';
    case SaasAdministrator = 'SaaS Administrator';
    case BillingAdministrator = 'Billing Administrator';
    case SupportAdministrator = 'Support Administrator';
    case SalesAdministrator = 'Sales Administrator';

    /**
     * @return array<int, Permission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::SuperAdmin => Permission::platform(),
            self::SaasAdministrator => [
                Permission::PlatformDashboardView, Permission::PlatformSchoolsView, Permission::PlatformSchoolsViewDetails,
                Permission::PlatformSchoolsManage, Permission::PlatformSchoolsUpdate, Permission::PlatformSchoolsSuspend,
                Permission::PlatformSchoolsReactivate, Permission::PlatformSubscriptionsView, Permission::PlatformSettingsManage,
                Permission::PlatformUsersView, Permission::PlatformUsersManage, Permission::PlatformRolesView,
                Permission::PlatformActivityView, Permission::PlatformNotificationsView,
                Permission::PlatformSubscriptionsManage, Permission::PlatformPlansManage,
                Permission::PlatformBillingView,
                // Phase 13: SMS providers, policy, wallets and reconciliation.
                Permission::PlatformSmsView, Permission::PlatformSmsManage,
                // Phase 14: platform analytics (revenue figures only with platform.billing.view, which it has).
                Permission::PlatformAnalyticsView,
            ],
            self::BillingAdministrator => [
                Permission::PlatformDashboardView, Permission::PlatformSchoolsView, Permission::PlatformSubscriptionsView,
                Permission::PlatformBillingManage, Permission::PlatformNotificationsView,
                Permission::PlatformSubscriptionsManage, Permission::PlatformPlansManage,
                Permission::PlatformBillingView, Permission::PlatformBillingRefund,
                // Phase 13: SMS usage, wallets and reconciliation (read only).
                Permission::PlatformSmsView,
                // Phase 14: platform analytics, including revenue. Phase 14.1: and their export, for the revenue
                // figures the billing team reconciles and hands to accounting. No other role but Super Admin has it.
                Permission::PlatformAnalyticsView, Permission::PlatformAnalyticsExport,
            ],
            self::SupportAdministrator => [
                Permission::PlatformDashboardView, Permission::PlatformSchoolsView, Permission::PlatformSchoolsViewDetails,
                Permission::PlatformSupportView, Permission::PlatformSupportManage, Permission::PlatformNotificationsView,
            ],
            self::SalesAdministrator => [
                Permission::PlatformDashboardView, Permission::PlatformSchoolsView, Permission::PlatformSubscriptionsView,
                Permission::PlatformNotificationsView,
                // Phase 14: growth and usage analytics (no revenue: it has no platform.billing.view).
                Permission::PlatformAnalyticsView,
            ],
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $r): string => $r->value, self::cases());
    }
}
