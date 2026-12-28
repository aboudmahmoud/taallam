<?php

declare(strict_types=1);

use App\Platform\RunMode;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

it('makes a small tutoring institution with its groups, attendance, marks and invoices', function (): void {
    config(['taallam.mode' => 'stage']);
    app()->instance(RunMode::class, RunMode::Stage);
    $this->artisan('demo:seed', ['codes' => ['demo-tutor'], '--small' => true])->assertSuccessful();

    foreach (['people_student', 'attendance_record', 'grading_mark', 'finance_invoice'] as $table) {
        expect(DB::table($table)->count())->toBeGreaterThan(0, $table);
    }
    // The owner opens the account with one press, as every demonstration account.
    $accounts = $this->getJson('/api/v1/public/sign-in-mode')->assertOk()->assertJsonPath('mode', 'STAGE')->json('accounts');
    $roles = array_column(array_filter($accounts, static fn (array $a): bool => $a['tenantCode'] === 'demo-tutor'), 'roleKey');
    expect($roles)->toContain('owner', 'student', 'parent');
});

it('refuses to make demonstration data outside the stage mode', function (): void {
    config(['taallam.mode' => 'production']);
    $this->artisan('demo:seed')->assertFailed();
});
