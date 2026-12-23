<?php

namespace App\Enums\Subscriptions;

/**
 * The entitlement keys plans can grant. Code checks these keys (never plan names). Which plan grants which key
 * is data in `plan_features`, configured by platform administrators; defaultsFor() holds the approved allocation
 * used only when the catalogue is first created.
 */
enum Feature: string
{
    // Included in every plan
    case CoreModules = 'core.modules';
    case StandardPortals = 'portals.standard';
    case SchoolAdministration = 'administration.standard';
    // Standard and above
    case AdvancedAnalytics = 'analytics.advanced';
    case EnhancedGrading = 'grading.enhanced';
    case Audit = 'audit.standard';
    case ImportExport = 'data.import_export';
    // Professional and above
    case CustomReports = 'reports.custom';
    case AdvancedAudit = 'audit.advanced';
    case Automation = 'automation';
    case ApiAccess = 'api.access';
    case PrioritySupport = 'support.priority';
    // Enterprise
    case MultiCampus = 'campus.multi';
    case CustomIntegrations = 'integrations.custom';
    case CustomStorageAndSms = 'arrangements.storage_sms';
    case DedicatedOnboarding = 'onboarding.dedicated';
    case ServiceLevelAgreement = 'support.sla';
    case EnterpriseConfiguration = 'configuration.enterprise';

    public function label(): string
    {
        return match ($this) {
            self::CoreModules => 'Core school management modules',
            self::StandardPortals => 'Standard school-facing portals',
            self::SchoolAdministration => 'Standard school administration',
            self::AdvancedAnalytics => 'Advanced analytics',
            self::EnhancedGrading => 'Enhanced grading',
            self::Audit => 'Audit capabilities',
            self::ImportExport => 'Import and export',
            self::CustomReports => 'Custom reports',
            self::AdvancedAudit => 'Advanced audit capabilities',
            self::Automation => 'Automation',
            self::ApiAccess => 'Configurable API access',
            self::PrioritySupport => 'Priority support',
            self::MultiCampus => 'Multi-campus support',
            self::CustomIntegrations => 'Custom integrations',
            self::CustomStorageAndSms => 'Custom storage and SMS arrangements',
            self::DedicatedOnboarding => 'Dedicated onboarding and support',
            self::ServiceLevelAgreement => 'Service-level agreement',
            self::EnterpriseConfiguration => 'Enterprise-specific configuration',
        };
    }

    /** Features every plan must keep: essential school management is never withheld. */
    public function isCore(): bool
    {
        return in_array($this, [self::CoreModules, self::StandardPortals, self::SchoolAdministration], true);
    }

    /**
     * Approved allocation (docs/09-saas-subscriptions/02-plan-features.md). Used to create the catalogue only.
     *
     * @return array<int, self>
     */
    public static function defaultsFor(string $planCode): array
    {
        $starter = [self::CoreModules, self::StandardPortals, self::SchoolAdministration];
        $standard = [...$starter, self::AdvancedAnalytics, self::EnhancedGrading, self::Audit, self::ImportExport];
        $professional = [...$standard, self::CustomReports, self::AdvancedAudit, self::Automation, self::ApiAccess, self::PrioritySupport];

        return match ($planCode) {
            'starter' => $starter,
            'standard' => $standard,
            'professional' => $professional,
            'enterprise' => [...$professional, self::MultiCampus, self::CustomIntegrations, self::CustomStorageAndSms, self::DedicatedOnboarding, self::ServiceLevelAgreement, self::EnterpriseConfiguration],
            default => $starter,
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $f): string => $f->value, self::cases());
    }
}
