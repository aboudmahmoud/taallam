<?php

declare(strict_types=1);

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Api\InstitutionType;

/** Modules that can be toggled per tenant (Kotlin `Features`). Core modules are always on. */
final class Features
{
    public const array ALL = [
        'admissions', 'curriculum', 'content', 'homework', 'scheduling', 'attendance', 'support', 'questions', 'exams',
        'online-exams', 'grading', 'appeals', 'finance', 'online-payments', 'chat', 'notifications-sms', 'notifications-whatsapp',
        'tutoring', 'analytics', 'teacher-evaluation', 'nursery', 'university', 'transport', 'library', 'inventory', 'hr',
        'canteen', 'events', 'certificates', 'forms', 'liveclass', 'ai',
    ];

    /** @return array<string, bool> */
    public static function defaultsFor(InstitutionType $type): array
    {
        $on = match ($type) {
            InstitutionType::School => ['admissions', 'curriculum', 'content', 'homework', 'scheduling', 'attendance', 'support',
                'questions', 'exams', 'online-exams', 'grading', 'appeals', 'finance', 'online-payments', 'chat', 'analytics', 'teacher-evaluation'],
            InstitutionType::Nursery => ['admissions', 'scheduling', 'attendance', 'support', 'finance', 'online-payments', 'chat', 'nursery', 'analytics'],
            InstitutionType::Tutoring => ['content', 'homework', 'scheduling', 'attendance', 'questions', 'exams', 'online-exams', 'grading',
                'finance', 'online-payments', 'chat', 'tutoring', 'analytics'],
            InstitutionType::University => ['admissions', 'curriculum', 'content', 'homework', 'scheduling', 'attendance', 'support', 'questions',
                'exams', 'online-exams', 'grading', 'appeals', 'finance', 'online-payments', 'chat', 'analytics', 'teacher-evaluation', 'university'],
        };

        return array_combine(self::ALL, array_map(static fn (string $f): bool => in_array($f, $on, true), self::ALL));
    }
}
