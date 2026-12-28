<?php

declare(strict_types=1);

namespace App\Modules\Addons\Certificates;

use App\Modules\Files\Api\FileAccessResolver;
use Illuminate\Support\ServiceProvider;

/** Certificates add-on (Kotlin `addons` certificates, M34): templates, batch issue as PDFs, public verification. */
final class CertificatesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([CertificateFileAccess::class], FileAccessResolver::TAG);
    }
}
