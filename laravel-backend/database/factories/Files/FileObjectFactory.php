<?php

declare(strict_types=1);

namespace Database\Factories\Files;

use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\Models\FileObject;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<FileObject> */
final class FileObjectFactory extends Factory
{
    protected $model = FileObject::class;

    public function definition(): array
    {
        return [
            'file_name' => 'f'.Str::lower(Str::random(10)).'.pdf',
            'purpose' => FilePurpose::Document,
            'mime' => 'application/pdf',
            'declared_size' => 10,
            'storage_key' => 'tenants/x/document/2026/01/'.Str::uuid7(),
            'upload_expires_at' => now()->addMinutes(15),
        ];
    }
}
