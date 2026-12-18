<?php

declare(strict_types=1);

namespace Tests\Support\Academic;

/** People helpers on top of {@see School} (Kotlin `SchoolTest.createStudent` / `enroll`). */
final class People
{
    public static function createStudent(School $s, string $nameAr, string $birth = '2018-05-01', string $gender = 'MALE'): string
    {
        return (string) test()->postJson('/api/v1/students', ['branchId' => $s->branchId, 'fullName' => ['ar' => $nameAr], 'birthDate' => $birth, 'gender' => $gender], $s->auth)
            ->assertCreated()->json('id');
    }

    public static function enroll(School $s, string $studentId, string $classCode, string $on): void
    {
        test()->postJson("/api/v1/students/{$studentId}/enrollments", ['academicYearId' => $s->yearId, 'classSectionId' => $s->classes[$classCode], 'enrolledOn' => $on], $s->auth)
            ->assertCreated();
    }
}
