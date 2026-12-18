<?php

declare(strict_types=1);

namespace App\Modules\Identity\Users;

use App\Modules\Identity\Api\ScopeType;

/**
 * System role templates seeded into every tenant (Kotlin `SystemRoles`, docs/02-permission-matrix.md).
 * Tenants may clone and edit them. Wildcards follow PermissionMatcher. The data scope comes from
 * the role assignment.
 */
final class SystemRoles
{
    private const array READ_ACADEMIC = ['academic:*:view', 'tenancy:branch:view'];

    /**
     * @return array<string, array{name: array{ar: string, en: string}, scope: ScopeType, requiresMfa: bool, permissions: list<string>}>
     *                                                                                                                                   key => template, in the Kotlin order
     */
    public static function all(): array
    {
        return [
            'owner' => [
                'name' => ['ar' => 'مالك المؤسسة / المدير', 'en' => 'Institution owner / admin'], 'scope' => ScopeType::Tenant, 'requiresMfa' => true,
                'permissions' => ['*'],
            ],
            'branch-manager' => [
                'name' => ['ar' => 'مدير الفرع', 'en' => 'Branch manager'], 'scope' => ScopeType::Branch, 'requiresMfa' => true,
                'permissions' => ['academic:*', 'people:*', 'admissions:*', 'curriculum:*', 'scheduling:*', 'attendance:*', 'support:*', 'exams:*:view',
                    'exams:exam:print', 'grading:*:view', 'grading:mark:workflow', 'grading:result:*', 'grading:report-card:*', 'grading:appeal:*',
                    'finance:*:view', 'finance:report:view', 'finance:payment:reverse-approve', 'finance:expense:approve', 'finance:discount:approve',
                    'finance:payroll:approve', 'chat:*', 'notifications:announcement:send',
                    'tutoring:*', 'analytics:*', 'nursery:*', 'university:*', 'common:import:run', 'common:export:run', 'common:audit:view', 'common:report:*',
                    'tenancy:branch:view', 'identity:user:view', 'addons:*'],
            ],
            'supervisor' => [
                'name' => ['ar' => 'مشرف أكاديمي / رئيس قسم', 'en' => 'Academic supervisor / HoD'], 'scope' => ScopeType::Department, 'requiresMfa' => true,
                'permissions' => [...self::READ_ACADEMIC, 'people:student:view', 'people:staff:view', 'curriculum:*', 'content:*', 'homework:*:view', 'scheduling:*:view',
                    'scheduling:substitution:*', 'attendance:record:view', 'support:*', 'questions:*', 'exams:*', 'grading:assessment:view',
                    'grading:mark:view', 'grading:mark:workflow', 'grading:mark:amend', 'grading:scheme:*', 'grading:result:view', 'grading:appeal:*',
                    'chat:conversation:*', 'chat:message:*', 'chat:moderation:view', 'analytics:*', 'nursery:*', 'university:*', 'common:export:run', 'common:report:*',
                    'addons:events:view', 'addons:events:manage', 'addons:forms:*', 'addons:liveclass:*', 'addons:hr:view', 'addons:hr:request', 'addons:certificates:view', 'addons:library:view'],
            ],
            'teacher' => [
                'name' => ['ar' => 'معلم', 'en' => 'Teacher'], 'scope' => ScopeType::Assignments, 'requiresMfa' => false,
                'permissions' => [...self::READ_ACADEMIC, 'people:student:view', 'people:student:scan', 'curriculum:assignment:view', 'curriculum:syllabus:view',
                    'curriculum:plan:*', 'content:item:*', 'homework:*', 'scheduling:timetable:view', 'scheduling:substitution:view',
                    'attendance:record:*', 'attendance:staff:check', 'support:ticket:view', 'support:ticket:comment', 'support:ticket:update', 'support:lesson-question:*',
                    'support:improvement-plan:*', 'questions:question:view', 'questions:question:create', 'questions:question:update',
                    'questions:question:import', 'questions:question:ai-generate', 'exams:exam:view', 'exams:exam:create', 'exams:exam:update',
                    'exams:exam:print', 'exams:sitting:*', 'exams:essay:grade', 'grading:assessment:*', 'grading:mark:view', 'grading:mark:enter',
                    'grading:mark:workflow', 'grading:mark:amend', 'grading:scheme:view', 'grading:result:view', 'grading:appeal:view',
                    'chat:conversation:view', 'chat:conversation:create', 'chat:message:*', 'tutoring:offering:view', 'tutoring:booking:view',
                    'tutoring:booking:check-in', 'tutoring:settlement:view', 'analytics:student:view', 'analytics:subject:view',
                    'analytics:teacher:view', 'analytics:dashboard:view', 'nursery:daily-report:*', 'nursery:milestone:*', 'nursery:pickup:view',
                    'nursery:pickup:verify', 'university:course:view', 'university:registration:view', 'university:grade:enter', 'common:export:run',
                    'addons:events:view', 'addons:forms:respond', 'addons:forms:view', 'addons:liveclass:*', 'addons:hr:view', 'addons:hr:request', 'addons:library:view'],
            ],
            'student' => [
                'name' => ['ar' => 'طالب', 'en' => 'Student'], 'scope' => ScopeType::Self, 'requiresMfa' => false,
                'permissions' => ['academic:class:view', 'academic:subject:view', 'academic:calendar:view', 'curriculum:plan:view', 'content:item:view',
                    'homework:item:view', 'homework:submission:create', 'homework:submission:view', 'scheduling:timetable:view',
                    'attendance:record:view', 'support:ticket:view', 'support:ticket:create', 'support:ticket:comment', 'support:lesson-question:view',
                    'support:lesson-question:create', 'support:improvement-plan:view', 'exams:attempt:take', 'grading:result:view',
                    'grading:report-card:view', 'grading:appeal:view', 'grading:appeal:create', 'chat:conversation:view', 'chat:conversation:create',
                    'chat:message:*', 'tutoring:offering:view', 'tutoring:booking:*', 'analytics:student:view', 'analytics:dashboard:view',
                    'analytics:survey:respond', 'university:course:view', 'university:registration:view', 'university:registration:create',
                    'addons:transport:view', 'addons:library:view', 'addons:canteen:view', 'addons:events:view', 'addons:forms:view', 'addons:forms:respond', 'addons:liveclass:view', 'addons:certificates:view'],
            ],
            'parent' => [
                'name' => ['ar' => 'ولي أمر', 'en' => 'Parent / guardian'], 'scope' => ScopeType::Children, 'requiresMfa' => false,
                'permissions' => ['people:student:view', 'academic:class:view', 'academic:subject:view', 'academic:calendar:view', 'curriculum:plan:view',
                    'content:item:view', 'homework:item:view', 'homework:submission:view', 'scheduling:timetable:view', 'attendance:record:view',
                    'attendance:excuse:create', 'support:ticket:*', 'support:lesson-question:view', 'support:improvement-plan:view',
                    'grading:result:view', 'grading:report-card:view', 'grading:appeal:view', 'grading:appeal:create', 'finance:invoice:view',
                    'finance:ledger:view', 'finance:payment:view', 'finance:payment:pay-online', 'chat:conversation:view', 'chat:conversation:create',
                    'chat:message:*', 'tutoring:offering:view', 'tutoring:booking:*', 'analytics:student:view', 'analytics:dashboard:view',
                    'analytics:survey:respond', 'nursery:daily-report:view', 'nursery:milestone:view', 'nursery:pickup:view', 'nursery:pickup:manage',
                    'identity:consent:view', 'identity:consent:grant', 'university:registration:view',
                    'addons:transport:view', 'addons:library:view', 'addons:canteen:view', 'addons:canteen:configure', 'addons:events:view', 'addons:events:consent', 'addons:forms:view', 'addons:forms:respond', 'addons:liveclass:view', 'addons:certificates:view'],
            ],
            'accountant' => [
                'name' => ['ar' => 'محاسب / أمين صندوق', 'en' => 'Accountant / cashier'], 'scope' => ScopeType::Tenant, 'requiresMfa' => true,
                // Kotlin removes finance:payment:reverse-approve, which this list never contained.
                'permissions' => ['finance:*', 'people:student:view', 'people:guardian:view', 'academic:*:view', 'tenancy:branch:view', 'tutoring:settlement:*',
                    'tutoring:offering:view', 'tutoring:booking:view', 'analytics:dashboard:view', 'common:import:run', 'common:export:run',
                    'common:report:*', 'chat:conversation:*', 'chat:message:*',
                    'addons:inventory:*', 'addons:pos:sell', 'addons:canteen:view', 'addons:canteen:sell', 'addons:hr:view', 'addons:hr:request'],
            ],
            'registrar' => [
                'name' => ['ar' => 'مسجل / استقبال', 'en' => 'Registrar / receptionist'], 'scope' => ScopeType::Branch, 'requiresMfa' => false,
                'permissions' => [...self::READ_ACADEMIC, 'people:*', 'admissions:application:view', 'admissions:application:create', 'admissions:application:update',
                    'attendance:record:*', 'attendance:staff:view', 'support:ticket:*', 'tutoring:offering:*', 'tutoring:booking:*',
                    'finance:payment:collect', 'finance:fee:view', 'exams:exam:print', 'grading:report-card:generate', 'common:import:run',
                    'common:export:run', 'chat:conversation:*', 'chat:message:*', 'nursery:pickup:*', 'university:course:view', 'university:registration:*',
                    'addons:transport:view', 'addons:library:view', 'addons:inventory:view', 'addons:canteen:view', 'addons:events:view', 'addons:certificates:view', 'addons:certificates:issue', 'addons:forms:view', 'addons:forms:respond', 'addons:hr:view', 'addons:hr:request'],
            ],
            'external-learner' => [
                'name' => ['ar' => 'متعلم خارجي', 'en' => 'External learner'], 'scope' => ScopeType::Self, 'requiresMfa' => false,
                'permissions' => ['tutoring:offering:view', 'tutoring:booking:*', 'content:item:view', 'exams:attempt:take', 'grading:result:view',
                    'chat:conversation:view', 'chat:message:*', 'analytics:student:view', 'finance:invoice:view', 'finance:payment:pay-online',
                    'addons:liveclass:view'],
            ],
        ];
    }

    /** Owner of the reserved platform tenant: a platform operator. "*" alone never covers platform permissions. */
    public const array PLATFORM_OWNER_PERMISSIONS = ['*', 'platform:*'];

    /**
     * What a platform operator may do inside an institution that consented to support access
     * (R33.3): no chats, medical files, consents, accounts or roles, no exports, no extending their
     * own access, and money is read-only.
     *
     * @param  iterable<string>  $catalog
     * @return list<string>
     */
    public static function supportPermissions(iterable $catalog): array
    {
        $allowed = [];
        foreach ($catalog as $p) {
            $denied = str_starts_with($p, 'platform:') || str_starts_with($p, 'chat:') || str_starts_with($p, 'people:medical:')
                || str_starts_with($p, 'identity:consent:') || $p === 'tenancy:support:consent' || $p === 'common:export:run'
                || $p === 'common:file:view-any' || str_starts_with($p, 'common:privacy:')
                || (str_starts_with($p, 'identity:') && ! str_ends_with($p, ':view'))
                || (str_starts_with($p, 'finance:') && ! str_ends_with($p, ':view'))
                || in_array($p, ['exams:attempt:take', 'addons:pos:sell', 'addons:canteen:sell'], true);
            if (! $denied) {
                $allowed[] = $p;
            }
        }

        return array_values(array_unique($allowed));
    }
}
