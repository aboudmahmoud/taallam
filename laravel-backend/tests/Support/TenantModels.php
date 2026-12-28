<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * Registry of Eloquent models found in app/ (and in the test fixtures), for the isolation
 * harness and the raw-query rule.
 */
final class TenantModels
{
    /**
     * Tenant-owned tables without a model (accessed by the platform with reviewed SQL).
     */
    public const array TABLES_WITHOUT_MODEL = [
        // live classes add-on: meetings for lessons and tutoring sessions, read and written through TenantDB
        'addon_liveclass_live_class',
        // forms add-on: forms, participation hashes and responses, read and written through TenantDB
        'addon_forms_form',
        'addon_forms_participation',
        'addon_forms_response',
        // certificates add-on: templates and issued certificates, read and written through TenantDB
        'addon_certificates_certificate',
        'addon_certificates_template',
        // events add-on: events and consents, read and written through TenantDB
        'addon_events_consent',
        'addon_events_event',
        // canteen add-on: wallets, entries and top-ups, read and written through TenantDB
        'addon_canteen_entry',
        'addon_canteen_top_up',
        'addon_canteen_wallet',
        // HR add-on: leave requests and settings, read and written through TenantDB
        'addon_hr_leave_request',
        'addon_hr_setting',
        // inventory add-on: products, stock movements and sales, read and written through TenantDB
        'addon_inventory_product',
        'addon_inventory_sale',
        'addon_inventory_sale_line',
        'addon_inventory_stock_movement',
        // library add-on: items, copies, loans and settings, read and written through TenantDB
        'addon_library_copy',
        'addon_library_item',
        'addon_library_loan',
        'addon_library_setting',
        // transport add-on: routes, stops, riders, trips and positions, read and written through TenantDB
        'addon_transport_position',
        'addon_transport_rider',
        'addon_transport_route',
        'addon_transport_stop',
        'addon_transport_stop_visit',
        'addon_transport_trip',
        // university: catalogue, sections, windows, registrations and rules, read and written through TenantDB
        'university_course',
        'university_registration',
        'university_registration_window',
        'university_section',
        'university_section_meeting',
        'university_setting',
        // nursery: reports, incidents, milestones and pickups, read and written through TenantDB
        'nursery_daily_report',
        'nursery_incident',
        'nursery_milestone',
        'nursery_milestone_rating',
        'nursery_pickup',
        'nursery_pickup_authorization',
        'nursery_pickup_code',
        'nursery_report_entry',
        'nursery_setting',
        'nursery_skill_area',
        // back office: institutions' subscription, usage, invoices and support sessions, read across tenants on the platform path
        'backoffice_platform_invoice',
        'backoffice_subscription',
        'backoffice_support_session',
        'backoffice_usage_record',
        'platform_job',
        'platform_idempotency_key',
        'platform_sync_op',
        'audit_audit_event',
        'identity_student_activity',
        'identity_phone_directory',
        'people_code_sequence',
        'people_application_event',
        'imports_import_run',
        'curriculum_setting',
        'notification_delivery',
        'notification_device',
        'notification_notification',
        'notification_preference',
        'notification_template',
        'finance_ledger_entry',
        'finance_number_sequence',
        'finance_gateway_checkout',
        'finance_gateway_event',
        'finance_counter_sale',
        'content_content_view',
        'assessment_question_pool_item',
        'assessment_attempt_answer',
        'assessment_attempt_event',
        'ai_agreement',
        'ai_request_log',
        'grading_batch_event',
        'grading_result',
        'grading_scheme_version',
        'grading_setting',
        'support_improvement_plan',
        'support_lesson_answer',
        'support_lesson_question',
        'support_privacy_request',
        'support_ticket',
        'support_ticket_comment',
        'support_ticket_counter',
        'booking_booking',
        'booking_check_in',
        'booking_external_learner',
        'booking_offering',
        'booking_session',
        'booking_settlement',
        'booking_settlement_line',
        'reporting_report',
        'analytics_assessment_fact',
        'analytics_mark_fact',
        'analytics_attendance_fact',
        'analytics_homework_fact',
        'analytics_item_fact',
        'analytics_payment_fact',
        'analytics_payment_reversal_fact',
        'analytics_content_fact',
        'analytics_content_view_fact',
        'analytics_app_usage_fact',
        'analytics_early_warning',
        'analytics_teacher_weights',
        'analytics_observation',
        'analytics_survey',
        'analytics_survey_response',
        'communication_announcement',
        'communication_block',
        'communication_conversation',
        'communication_export',
        'communication_message',
        'communication_message_report',
        'communication_participant',
        'communication_policy',
        'communication_presence',
    ];

    /**
     * @return list<class-string<Model>>
     */
    public static function all(bool $withFixtures = true): array
    {
        $roots = ['App\\' => dirname(__DIR__, 2).'/app'];
        if ($withFixtures) {
            $roots['Tests\\Fixtures\\'] = dirname(__DIR__).'/Fixtures';
        }

        $models = [];
        foreach ($roots as $namespace => $dir) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                /** @var SplFileInfo $file */
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($dir) + 1, -4);
                $class = $namespace.str_replace('/', '\\', $relative);
                if (! class_exists($class)) {
                    continue;
                }
                $reflection = new ReflectionClass($class);
                if ($reflection->isSubclassOf(Model::class) && ! $reflection->isAbstract()) {
                    $models[] = $class;
                }
            }
        }
        sort($models);

        return $models;
    }

    /**
     * @return list<class-string<Model>>
     */
    public static function tenantOwned(bool $withFixtures = true): array
    {
        return array_values(array_filter(
            self::all($withFixtures),
            fn (string $class): bool => in_array(BelongsToTenant::class, class_uses_recursive($class), true),
        ));
    }

    /**
     * @return list<string>
     */
    public static function tenantTables(bool $withFixtures = true): array
    {
        $tables = array_map(fn (string $class): string => (new $class)->getTable(), self::tenantOwned($withFixtures));

        return array_values(array_unique([...$tables, ...self::TABLES_WITHOUT_MODEL, ...array_keys(PendingTenantTables::TABLES)]));
    }
}
