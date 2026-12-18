<?php

declare(strict_types=1);

namespace App\Platform\Modules;

/**
 * The application modules, mirroring the Gradle modules of the Kotlin backend (03 §3).
 *
 * Order follows the Flyway version order of the existing migrations (V0100 tenancy … V2224
 * document templates), which is also the dependency order. Each entry maps the module key
 * (used for `routes/api/{key}.php` and `database/migrations/{key}/`) to its folder below
 * `app/Modules`.
 */
final class ModuleRegistry
{
    /** @var array<string, string> module key => path below app/Modules */
    public const array MODULES = [
        'tenancy' => 'Tenancy',
        'identity' => 'Identity',
        'audit' => 'Audit',
        'files' => 'Files',
        'academic' => 'Academic',
        'people' => 'People',
        'curriculum' => 'Curriculum',
        'imports' => 'Imports',
        'scheduling' => 'Scheduling',
        'attendance' => 'Attendance',
        'notification' => 'Notification',
        'finance' => 'Finance',
        'content' => 'Content',
        'assessment' => 'Assessment',
        'grading' => 'Grading',
        'communication' => 'Communication',
        'support' => 'Support',
        'analytics' => 'Analytics',
        'booking' => 'Booking',
        'backoffice' => 'Backoffice',
        'nursery' => 'Nursery',
        'university' => 'University',
        'addons-transport' => 'Addons/Transport',
        'addons-library' => 'Addons/Library',
        'addons-inventory' => 'Addons/Inventory',
        'addons-hr' => 'Addons/Hr',
        'addons-canteen' => 'Addons/Canteen',
        'addons-events' => 'Addons/Events',
        'addons-certificates' => 'Addons/Certificates',
        'addons-forms' => 'Addons/Forms',
        'addons-liveclass' => 'Addons/LiveClass',
        'ai' => 'Ai',
        'reporting' => 'Reporting',
        'documents' => 'Documents',
    ];

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::MODULES);
    }

    /**
     * PHP namespace of a module, e.g. `App\Modules\Addons\Transport`.
     */
    public static function namespaceOf(string $key): string
    {
        return 'App\\Modules\\'.str_replace('/', '\\', self::MODULES[$key]);
    }
}
