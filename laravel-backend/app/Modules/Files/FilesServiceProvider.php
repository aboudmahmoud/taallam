<?php

declare(strict_types=1);

namespace App\Modules\Files;

use App\Modules\Files\Api\FileAccessResolver;
use App\Modules\Files\Scanning\ClamAvScanner;
use App\Modules\Files\Scanning\MalwareScanner;
use App\Modules\Files\Storage\FileStorage;
use App\Modules\Files\Storage\LocalEncryptedFileStorage;
use App\Modules\Files\Storage\StreamCipher;
use App\Modules\Files\Usage\FilesUsage;
use App\Modules\Tenancy\Api\UsageMeter;
use App\Platform\Crypto\FieldEncryptor;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the files module (Kotlin `FilesConfig`): local encrypted storage under
 * `taallam.files.root` (relative paths from the project root, as Kotlin from its working
 * directory), clamd when `taallam.files.clamav.host` is set.
 */
final class FilesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([FilesUsage::class], UsageMeter::TAG);
        $this->app->singleton(function (): FileStorage {
            $root = (string) config('taallam.files.root', 'data/files');
            // An absolute path on Windows starts with a drive or a backslash.
            if (preg_match('#^([/\\\\]|[A-Za-z]:)#', $root) !== 1) {
                $root = base_path($root);
            }

            return new LocalEncryptedFileStorage($root, new StreamCipher($this->app->make(FieldEncryptor::class)->derivedKey('files')));
        });
        // Kotlin: no scanner bean without a host. Tests bind their own MalwareScanner.
        $host = trim((string) config('taallam.files.clamav.host', ''));
        if ($host !== '') {
            $this->app->singleton(MalwareScanner::class, static fn (): ClamAvScanner => new ClamAvScanner($host, (int) config('taallam.files.clamav.port', 3310)));
        }
        $this->app->scoped(FilesService::class, fn (): FilesService => new FilesService(
            $this->app->make(FileStorage::class),
            $this->scanner(),
            $this->app->make(TenantContext::class),
            fn (): iterable => $this->app->tagged(FileAccessResolver::TAG),
            $this->app->make(FieldEncryptor::class)->derivedKey('file-links'),
        ));
        $this->app->scoped(FilesApi::class);
    }

    private function scanner(): ?MalwareScanner
    {
        if ($this->app->bound(MalwareScanner::class)) {
            return $this->app->make(MalwareScanner::class);
        }
        Log::warning('taallam.files.clamav.host is not set: uploads are type-checked but not virus-scanned (development only)');

        return null;
    }
}
