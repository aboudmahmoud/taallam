<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Database\Triggers;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * `migrate:fresh` of 220 tables takes minutes on a slow disk, so the test database is rebuilt
 * only when a migration file changed since its last build: the fingerprint of every
 * migration file is kept in the test database itself.
 */
final class SchemaFingerprint
{
    private const string TABLE = 'testing_schema_fingerprint';

    public static function migrateIfChanged(callable $fresh): void
    {
        $fingerprint = self::current();
        if (Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->value('fingerprint') === $fingerprint) {
            return;
        }

        $fresh();
        Triggers::forget();
        Schema::create(self::TABLE, function (Blueprint $table): void {
            $table->string('fingerprint', 64);
        });
        DB::table(self::TABLE)->insert(['fingerprint' => $fingerprint]);
    }

    public static function current(): string
    {
        $files = [];
        foreach ([dirname(__DIR__, 2).'/database/migrations', dirname(__DIR__).'/Fixtures/migrations'] as $dir) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                /** @var SplFileInfo $file */
                if ($file->getExtension() === 'php') {
                    $files[substr($file->getPathname(), strlen($dir))] = sha1_file($file->getPathname());
                }
            }
        }
        ksort($files);
        // A database built with triggers is not the one TAALLAM_DB_TRIGGERS=false expects, nor the other way round.
        $files['#triggers'] = (string) json_encode(config('taallam.database.triggers'));

        return hash('sha256', (string) json_encode($files));
    }
}
