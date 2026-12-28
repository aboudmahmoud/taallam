<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The two plans the Kotlin migration V2000__backoffice_init.sql inserts, with the same ids. */
return new class extends Migration
{
    private const array CORE = [
        'admissions', 'curriculum', 'content', 'homework', 'scheduling', 'attendance', 'support', 'questions', 'exams', 'online-exams', 'grading', 'appeals',
        'finance', 'online-payments', 'chat',
    ];

    public function up(): void
    {
        $now = now()->utc()->format('Y-m-d H:i:s.u');
        DB::table('backoffice_plan')->insertOrIgnore([
            [
                'id' => '019b0000-0000-7000-8000-000000000001', 'plan_key' => 'standard', 'name' => json_encode(['ar' => 'الأساسية', 'en' => 'Standard'], JSON_UNESCAPED_UNICODE),
                'pricing' => 'PER_STUDENT', 'price_minor' => 1500, 'currency' => 'EGP', 'billing_cycle' => 'MONTHLY',
                'modules' => json_encode([...self::CORE, 'analytics', 'teacher-evaluation', 'tutoring', 'nursery', 'university']), 'limits' => '{}', 'created_at' => $now,
            ],
            [
                'id' => '019b0000-0000-7000-8000-000000000002', 'plan_key' => 'complete', 'name' => json_encode(['ar' => 'الكاملة', 'en' => 'Complete'], JSON_UNESCAPED_UNICODE),
                'pricing' => 'PER_STUDENT', 'price_minor' => 2500, 'currency' => 'EGP', 'billing_cycle' => 'MONTHLY',
                'modules' => json_encode([...self::CORE, 'notifications-sms', 'notifications-whatsapp', 'analytics', 'teacher-evaluation', 'tutoring', 'nursery', 'university',
                    'transport', 'library', 'inventory', 'hr', 'canteen', 'events', 'certificates', 'forms', 'liveclass', 'ai']),
                'limits' => '{}', 'created_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        DB::table('backoffice_plan')->whereIn('id', ['019b0000-0000-7000-8000-000000000001', '019b0000-0000-7000-8000-000000000002'])->delete();
    }
};
