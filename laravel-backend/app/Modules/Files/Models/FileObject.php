<?php

declare(strict_types=1);

namespace App\Modules\Files\Models;

use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\Api\FileStatus;
use App\Modules\Files\Api\StoredFile;
use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Files\FileObjectFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * files.file_object (Kotlin `FileObject`).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $owner_user_id
 * @property FilePurpose $purpose
 * @property string $file_name
 * @property string $mime
 * @property int $declared_size
 * @property int|null $size
 * @property string|null $sha256
 * @property FileStatus $status
 * @property string $storage_key
 * @property CarbonImmutable $upload_expires_at
 * @property string|null $reject_reason
 * @property int $version
 * @property CarbonImmutable $created_at
 */
#[Unguarded]
#[Table(name: 'files_file_object')]
#[UseFactory(FileObjectFactory::class)]
final class FileObject extends Model
{
    /** @use HasFactory<FileObjectFactory> */
    use HasFactory;

    use TenantEntity;

    protected $attributes = ['status' => 'PENDING_UPLOAD'];

    public function toStored(): StoredFile
    {
        return new StoredFile($this->id, $this->file_name, $this->mime, $this->size, $this->status, $this->purpose, $this->owner_user_id, $this->sha256);
    }

    protected function casts(): array
    {
        return [
            'purpose' => FilePurpose::class,
            'status' => FileStatus::class,
            'declared_size' => 'integer',
            'size' => 'integer',
            'upload_expires_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
