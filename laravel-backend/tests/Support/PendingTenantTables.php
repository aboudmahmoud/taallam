<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Tenant tables created by the P02 schema whose module is not ported yet, so they have no
 * BelongsToTenant model. The isolation harness treats them as accounted for until then.
 * Porting a module (P03 onwards) removes its lines here and adds the models with factories;
 * the harness then covers them. Nothing may be added here except by the schema.
 */
final class PendingTenantTables
{
    /** @var array<string, string> table => module */
    public const array TABLES = [
        'addon_canteen_entry' => 'addons-canteen',
        'addon_canteen_top_up' => 'addons-canteen',
        'addon_canteen_wallet' => 'addons-canteen',
        'addon_certificates_certificate' => 'addons-certificates',
        'addon_certificates_template' => 'addons-certificates',
        'addon_events_consent' => 'addons-events',
        'addon_events_event' => 'addons-events',
        'addon_forms_form' => 'addons-forms',
        'addon_forms_participation' => 'addons-forms',
        'addon_forms_response' => 'addons-forms',
        'addon_hr_leave_request' => 'addons-hr',
        'addon_hr_setting' => 'addons-hr',
        'addon_inventory_product' => 'addons-inventory',
        'addon_inventory_sale' => 'addons-inventory',
        'addon_inventory_sale_line' => 'addons-inventory',
        'addon_inventory_stock_movement' => 'addons-inventory',
        'addon_library_copy' => 'addons-library',
        'addon_library_item' => 'addons-library',
        'addon_library_loan' => 'addons-library',
        'addon_library_setting' => 'addons-library',
        'addon_liveclass_live_class' => 'addons-liveclass',
        'addon_transport_position' => 'addons-transport',
        'addon_transport_rider' => 'addons-transport',
        'addon_transport_route' => 'addons-transport',
        'addon_transport_stop' => 'addons-transport',
        'addon_transport_stop_visit' => 'addons-transport',
        'addon_transport_trip' => 'addons-transport',
        'analytics_app_usage_fact' => 'analytics',
        'analytics_assessment_fact' => 'analytics',
        'analytics_attendance_fact' => 'analytics',
        'analytics_content_fact' => 'analytics',
        'analytics_content_view_fact' => 'analytics',
        'analytics_early_warning' => 'analytics',
        'analytics_homework_fact' => 'analytics',
        'analytics_item_fact' => 'analytics',
        'analytics_mark_fact' => 'analytics',
        'analytics_observation' => 'analytics',
        'analytics_payment_fact' => 'analytics',
        'analytics_payment_reversal_fact' => 'analytics',
        'analytics_survey' => 'analytics',
        'analytics_survey_response' => 'analytics',
        'analytics_teacher_weights' => 'analytics',
        'backoffice_platform_invoice' => 'backoffice',
        'backoffice_subscription' => 'backoffice',
        'backoffice_support_session' => 'backoffice',
        'backoffice_usage_record' => 'backoffice',
        'booking_booking' => 'booking',
        'booking_check_in' => 'booking',
        'booking_external_learner' => 'booking',
        'booking_offering' => 'booking',
        'booking_session' => 'booking',
        'booking_settlement' => 'booking',
        'booking_settlement_line' => 'booking',
        'nursery_daily_report' => 'nursery',
        'nursery_incident' => 'nursery',
        'nursery_milestone' => 'nursery',
        'nursery_milestone_rating' => 'nursery',
        'nursery_pickup' => 'nursery',
        'nursery_pickup_authorization' => 'nursery',
        'nursery_pickup_code' => 'nursery',
        'nursery_report_entry' => 'nursery',
        'nursery_setting' => 'nursery',
        'nursery_skill_area' => 'nursery',
        'reporting_report' => 'reporting',
        'university_course' => 'university',
        'university_registration' => 'university',
        'university_registration_window' => 'university',
        'university_section' => 'university',
        'university_section_meeting' => 'university',
        'university_setting' => 'university',
    ];
}
