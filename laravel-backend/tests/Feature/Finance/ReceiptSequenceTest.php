<?php

declare(strict_types=1);

/*
| Ports ReceiptSequenceIT (AT-4.3) at the level that carries it: numbers taken concurrently by separate processes, each
| in its own transaction with some rolled back, are exactly 1..n — no gaps, no duplicates. Separate processes need
| committed data, so no RefreshDatabase transaction here: each run uses a fresh tenant id and removes its sequence rows
| afterwards (the workers set the tenant context directly, so they write no audit rows).
| Payments take their receipt numbers from this sequence inside their own transaction (FinancePaymentsTest).
*/

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->migrateOnce();
    $this->tenant = (string) Str::uuid7();
});

afterEach(function (): void {
    DB::table('finance_number_sequence')->where('tenant_id', $this->tenant)->delete();
});

it('hands out gap-free numbers to concurrent transactions', function (): void {
    $env = [...getenv(), 'APP_ENV' => 'testing', 'DB_DATABASE' => (string) config('database.connections.mysql.database'), 'CACHE_STORE' => 'array'];
    $processes = [];
    foreach (range(1, 6) as $n) {
        $process = proc_open([PHP_BINARY, base_path('tests/Support/bin/receipt-sequence.php'), $this->tenant, 'RCPT:test:2026', '25', '7', (string) $n],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
        expect($process)->toBeResource();
        $processes[] = [$process, $pipes];
    }
    $numbers = [];
    foreach ($processes as [$process, $pipes]) {
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        expect(proc_close($process))->toBe(0, $err);
        array_push($numbers, ...json_decode($out, true, flags: JSON_THROW_ON_ERROR));
    }
    sort($numbers);
    // 6 workers × 25 attempts, every 7th rolled back: 6 × 25 − rollbacks committed, numbered 1..n.
    expect(count($numbers))->toBeGreaterThan(120)->and($numbers)->toBe(range(1, count($numbers)))
        ->and((int) DB::table('finance_number_sequence')->where('tenant_id', $this->tenant)->value('next_value'))->toBe(count($numbers) + 1);
});
