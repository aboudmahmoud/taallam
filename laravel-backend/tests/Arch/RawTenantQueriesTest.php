<?php

declare(strict_types=1);

use Tests\Support\RawTenantQueryScanner;
use Tests\Support\TenantModels;

/*
| No raw access to tenant tables outside TenantDB (P01-T03, 03 §5.1 L3).
*/

it('finds no raw query on a tenant table in app/', function (): void {
    $scanner = new RawTenantQueryScanner(TenantModels::tenantTables());
    $root = dirname(__DIR__, 2);

    expect($scanner->scanDirectory($root.'/app', [(string) realpath($root.'/app/Platform/Tenancy/TenantDB.php')]))->toBe([]);
});

it('catches raw table(), raw SQL and scope bypasses on tenant tables', function (): void {
    $scanner = new RawTenantQueryScanner(['test_widget', 'platform_job']);

    $source = <<<'PHP'
        <?php
        DB::table('test_widget')->get();
        DB::connection('x')->table('platform_job')->delete();
        DB::select('select * from platform_job where id = ?', [1]);
        Widget::withoutGlobalScopes()->get();
        DB::table('platform_outbox_event')->get();
        TenantDB::table('test_widget')->get();
        PHP;

    expect($scanner->scanSource($source))->toBe([
        '2: raw table() on tenant table test_widget; use TenantDB::table()',
        '3: raw table() on tenant table platform_job; use TenantDB::table()',
        '4: raw SQL on tenant table platform_job',
        '5: withoutGlobalScope(s) bypasses the tenant scope',
    ]);
});

it('skips files marked as reviewed', function (): void {
    $scanner = new RawTenantQueryScanner(['platform_job']);

    expect($scanner->scanSource("<?php\n/** @tenant-reviewed: tenant_id in every where */\nDB::table('platform_job')->get();"))->toBe([]);
});

it('knows the tenant tables of the models', function (): void {
    expect(TenantModels::tenantTables())->toContain('test_widget', 'platform_job');
});
