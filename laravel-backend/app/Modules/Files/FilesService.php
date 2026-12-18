<?php

declare(strict_types=1);

namespace App\Modules\Files;

use App\Modules\Files\Api\FileAccessResolver;
use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\Api\FileStatus;
use App\Modules\Files\Api\SignedFileLink;
use App\Modules\Files\Api\StoredFile;
use App\Modules\Files\Models\FileObject;
use App\Modules\Files\Scanning\ContentSniffer;
use App\Modules\Files\Scanning\MalwareScanner;
use App\Modules\Files\Storage\FileStorage;
use App\Modules\Files\Storage\TooLarge;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\PermissionMatcher;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Uploads, encrypted storage, scanning and signed downloads (Kotlin `FilesService`).
 */
final readonly class FilesService
{
    public const int MAX_SIZE = 104_857_600;

    public const int HEAD_BYTES = 512;

    public const int UPLOAD_TTL_SECONDS = 15 * 60;

    public const int LINK_TTL_SECONDS = 5 * 60;

    private const array IMAGES = ['image/png', 'image/jpeg', 'image/webp'];

    private const array OFFICE = [
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    /**
     * @param  Closure(): iterable<FileAccessResolver>  $resolvers
     */
    public function __construct(
        private FileStorage $storage,
        private ?MalwareScanner $scanner,
        private TenantContext $context,
        private Closure $resolvers,
        #[SensitiveParameter] private string $signingKey,
    ) {}

    /** @return list<string> */
    public static function acceptedTypes(FilePurpose $purpose): array
    {
        return match ($purpose) {
            FilePurpose::Import => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'text/csv', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            FilePurpose::Avatar, FilePurpose::NurseryPhoto => self::IMAGES,
            FilePurpose::Document, FilePurpose::ReceiptAttachment, FilePurpose::Scan => [...self::IMAGES, 'application/pdf'],
            FilePurpose::Content, FilePurpose::Submission, FilePurpose::Chat => array_values(array_diff(ContentSniffer::allowed(), ['application/zip'])),
            FilePurpose::Generated => [...self::IMAGES, ...self::OFFICE, 'application/pdf', 'text/csv'],
        };
    }

    /** Keeps the display name safe for Content-Disposition: no path parts or control characters. */
    public static function sanitize(string $name): string
    {
        $name = (string) Str::afterLast(Str::afterLast($name, '/'), '\\');
        $name = (string) preg_replace('/[\p{Cc}"]/u', '', $name);
        $name = trim($name);

        return mb_substr($name === '' ? 'file' : $name, 0, 255);
    }

    public function createUpload(string $fileName, string $mime, int $size, FilePurpose $purpose, ?string $sha256): FileObject
    {
        $context = $this->context->require();
        if (trim($fileName) === '' || mb_strlen($fileName) > 255) {
            throw new InvalidArgumentException('fileName must be 1-255 characters');
        }
        if ($size < 1 || $size > self::MAX_SIZE) {
            throw new InvalidArgumentException('size must be between 1 byte and 100 MiB');
        }
        if ($purpose === FilePurpose::Generated) {
            throw new InvalidArgumentException('GENERATED files are created by the server');
        }
        if (! in_array($mime, self::acceptedTypes($purpose), true)) {
            throw new DomainProblem('file-type-not-allowed', "Type {$mime} is not accepted for {$purpose->value}");
        }
        if ($sha256 !== null && preg_match('/^[0-9a-fA-F]{64}$/', $sha256) !== 1) {
            throw new InvalidArgumentException('sha256 must be 64 hex characters');
        }
        $now = CarbonImmutable::now('UTC');
        $id = (string) Str::uuid7();

        return TenantDB::transaction(fn (): FileObject => FileObject::query()->create([
            'id' => $id,
            'owner_user_id' => $context->requireUser(),
            'purpose' => $purpose,
            'file_name' => self::sanitize($fileName),
            'mime' => $mime,
            'declared_size' => $size,
            'sha256' => $sha256 === null ? null : strtolower($sha256),
            'storage_key' => self::storageKey($context->requireTenant(), $purpose, $now, $id),
            'upload_expires_at' => $now->addSeconds(self::UPLOAD_TTL_SECONDS),
        ]));
    }

    /**
     * Receives the bytes of a pending upload, verifies type, size and checksum, scans it and
     * makes it READY. A rejected file is 422 `file-rejected`, and stays REJECTED.
     *
     * @param  resource  $body
     */
    public function receive(string $fileId, $body): FileObject
    {
        $user = $this->context->require()->requireUser();
        $file = FileObject::query()->find($fileId);
        if ($file === null || $file->owner_user_id !== $user) {
            throw new NotFoundProblem('File', $fileId);
        }
        if ($file->status !== FileStatus::PendingUpload) {
            throw new ConflictProblem('upload-closed', 'Content was already uploaded');
        }
        if (CarbonImmutable::now()->isAfter($file->upload_expires_at)) {
            throw new DomainProblem('upload-expired', 'The upload ticket expired; request a new one');
        }

        // The head is checked first; the stream then continues from a buffer that holds it.
        $head = (string) fread($body, self::HEAD_BYTES);
        $reason = ContentSniffer::check($file->mime, $head);
        if ($reason !== null) {
            $this->reject($file, $reason);
        }
        $replay = fopen('php://temp', 'w+b');
        if ($replay === false) {
            throw new InvalidArgumentException('Cannot buffer the upload');
        }
        fwrite($replay, $head);
        stream_copy_to_stream($body, $replay);
        rewind($replay);

        $digest = hash_init('sha256');
        try {
            $written = $this->storage->put($file->storage_key, $replay, $file->declared_size, static function (string $plain) use ($digest): void {
                hash_update($digest, $plain);
            });
        } catch (TooLarge) {
            $this->reject($file, 'content is larger than declared');
        } finally {
            fclose($replay);
        }
        $sha = hash_final($digest);
        if ($file->sha256 !== null && $file->sha256 !== $sha) {
            $this->reject($file, 'checksum mismatch');
        }

        $this->update($fileId, static function (FileObject $f) use ($written, $sha): void {
            $f->status = FileStatus::Scanning;
            $f->size = $written;
            $f->sha256 = $sha;
        });
        if ($this->scanner !== null) {
            $content = $this->storage->get($file->storage_key);
            try {
                $result = $this->scanner->scan($content);
            } finally {
                fclose($content);
            }
            if (! $result->isClean()) {
                Log::warning("Rejected file {$fileId}: malware signature {$result->signature}");
                $this->reject($file, 'malware detected');
            }
        }

        return $this->update($fileId, static function (FileObject $f): void {
            $f->status = FileStatus::Ready;
        });
    }

    /**
     * Metadata plus a short-lived signed download link, when the caller may read the file.
     *
     * @return array{0: FileObject, 1: SignedFileLink|null}
     */
    public function describe(string $fileId, string $baseUrl): array
    {
        $file = FileObject::query()->find($fileId);
        if ($file === null || ! $this->canRead($file)) {
            throw new NotFoundProblem('File', $fileId);
        }

        return [$file, $file->status === FileStatus::Ready ? $this->sign($file, $baseUrl) : null];
    }

    /**
     * Streams a file for a signed link; the signature, not a bearer token, authorizes it (links
     * are used by img tags and downloads). The link format is Kotlin's, so old links still work.
     *
     * @return array{0: FileObject, 1: resource}
     */
    public function openSigned(string $fileId, string $tenantId, int $exp, string $sig): array
    {
        $expected = $this->mac("{$fileId}|{$tenantId}|{$exp}");
        if (! hash_equals($expected, $sig) || CarbonImmutable::now()->getTimestamp() > $exp) {
            throw new NotFoundProblem('File', $fileId);
        }
        // Kotlin `tx.asSystem(tenant)`: the link names the tenant; nothing else of a caller exists.
        $link = new RequestContext($tenantId, scope: AccessScope::tenant(), requestId: $this->context->current()?->requestId, systemReason: 'signed file link');
        $file = $this->context->runWith($link, static fn (): ?FileObject => FileObject::query()->find($fileId));
        if ($file === null || $file->status !== FileStatus::Ready) {
            throw new NotFoundProblem('File', $fileId);
        }

        return [$file, $this->storage->get($file->storage_key)];
    }

    public function info(string $fileId): StoredFile
    {
        return (FileObject::query()->find($fileId) ?? throw new NotFoundProblem('File', $fileId))->toStored();
    }

    /** @return resource the decrypted content of a READY file; the caller closes it */
    public function open(string $fileId)
    {
        $file = FileObject::query()->find($fileId) ?? throw new NotFoundProblem('File', $fileId);
        if ($file->status !== FileStatus::Ready) {
            throw new DomainProblem('file-not-ready', "File {$fileId} is not ready");
        }

        return $this->storage->get($file->storage_key);
    }

    /** Stores server-generated content as a READY file owned by the current user. */
    public function store(string $fileName, string $mime, FilePurpose $purpose, string $content): StoredFile
    {
        $context = $this->context->require();
        $now = CarbonImmutable::now('UTC');
        $id = (string) Str::uuid7();
        $key = self::storageKey($context->requireTenant(), $purpose, $now, $id);
        $in = fopen('php://temp', 'w+b');
        if ($in === false) {
            throw new InvalidArgumentException('Cannot buffer the content');
        }
        fwrite($in, $content);
        rewind($in);
        try {
            $this->storage->put($key, $in, strlen($content), static function (): void {});
        } finally {
            fclose($in);
        }

        return TenantDB::transaction(fn (): FileObject => FileObject::query()->create([
            'id' => $id, 'owner_user_id' => $context->userId, 'purpose' => $purpose, 'file_name' => self::sanitize($fileName),
            'mime' => $mime, 'declared_size' => strlen($content), 'sha256' => hash('sha256', $content), 'storage_key' => $key,
            'upload_expires_at' => $now, 'size' => strlen($content), 'status' => FileStatus::Ready,
        ]))->toStored();
    }

    public function signedLink(string $fileId, string $baseUrl): ?SignedFileLink
    {
        $file = FileObject::query()->find($fileId);

        return $file === null || $file->status !== FileStatus::Ready ? null : $this->sign($file, $baseUrl);
    }

    /**
     * @param  iterable<string>  $fileIds
     * @return array<string, StoredFile>
     */
    public function infos(iterable $fileIds): array
    {
        $ids = array_values(array_unique([...$fileIds]));
        if ($ids === []) {
            return [];
        }

        return FileObject::query()->whereIn('id', $ids)->get()->mapWithKeys(static fn (FileObject $f): array => [$f->id => $f->toStored()])->all();
    }

    public function requireOwnReadyFile(string $fileId, ?FilePurpose $purpose = null): StoredFile
    {
        $user = $this->context->require()->userId;
        $file = FileObject::query()->find($fileId);
        if ($file === null || $file->owner_user_id !== $user) {
            throw new NotFoundProblem('File', $fileId);
        }
        if ($file->status !== FileStatus::Ready) {
            throw new DomainProblem('file-not-ready', "File {$fileId} is not ready");
        }
        if ($purpose !== null && $file->purpose !== $purpose) {
            throw new DomainProblem('file-purpose-mismatch', "File {$fileId} was not uploaded for {$purpose->value}");
        }

        return $file->toStored();
    }

    private function canRead(FileObject $file): bool
    {
        $context = $this->context->require();
        if ($file->owner_user_id !== null && $file->owner_user_id === $context->userId) {
            return true;
        }
        if (PermissionMatcher::anyMatches($context->permissions, 'common:file:view-any')) {
            return true;
        }
        foreach (($this->resolvers)() as $resolver) {
            if ($resolver->canRead($file->id) === true) {
                return true;
            }
        }

        return false;
    }

    private function sign(FileObject $file, string $baseUrl): SignedFileLink
    {
        $exp = CarbonImmutable::now()->getTimestamp() + self::LINK_TTL_SECONDS;
        $tenant = $this->context->require()->requireTenant();
        $sig = $this->mac("{$file->id}|{$tenant}|{$exp}");

        return new SignedFileLink(
            "{$baseUrl}/api/v1/files/{$file->id}/content?t={$tenant}&exp={$exp}&sig={$sig}",
            new DateTimeImmutable('@'.$exp),
        );
    }

    /** HMAC-SHA256 with the "file-links" key, base64url without padding (Kotlin `mac`). */
    private function mac(string $data): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', $data, $this->signingKey, true)), '+/', '-_'), '=');
    }

    private function reject(FileObject $file, string $reason): never
    {
        $this->storage->delete($file->storage_key);
        $this->update($file->id, static function (FileObject $f) use ($reason): void {
            $f->status = FileStatus::Rejected;
            $f->reject_reason = $reason;
        });
        throw new DomainProblem('file-rejected', "The file was rejected: {$reason}");
    }

    /** @param Closure(FileObject): void $change */
    private function update(string $id, Closure $change): FileObject
    {
        return TenantDB::transaction(static function () use ($id, $change): FileObject {
            $file = FileObject::query()->find($id) ?? throw new NotFoundProblem('File', $id);
            $change($file);
            $file->save();

            return $file;
        });
    }

    private static function storageKey(string $tenantId, FilePurpose $purpose, CarbonImmutable $at, string $id): string
    {
        return sprintf('tenants/%s/%s/%04d/%02d/%s', $tenantId, strtolower($purpose->value), $at->year, $at->month, $id);
    }
}
