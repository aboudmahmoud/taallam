<?php

declare(strict_types=1);

namespace App\Modules\Files\Http\Controllers;

use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\FilesService;
use App\Modules\Files\Models\FileObject;
use App\Platform\Http\Input;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Time\Instant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Upload tickets, uploads and signed downloads (Kotlin `FilesController`). */
final readonly class FilesController
{
    public function __construct(private FilesService $files) {}

    /** `POST /api/v1/files` → 201 UploadTicket. */
    public function createUpload(Request $request): JsonResponse
    {
        $body = $request->validate([
            'fileName' => ['required', 'string'],
            'mime' => ['required', 'string'],
            'size' => ['required', 'integer'],
            'purpose' => ['required', Rule::in(array_column(FilePurpose::cases(), 'value'))],
            'sha256' => ['nullable', 'string'],
        ]);
        $f = $this->files->createUpload(
            (string) $body['fileName'], (string) $body['mime'], (int) $body['size'], FilePurpose::from((string) $body['purpose']), Input::string($body, 'sha256'),
        );

        return response()->json([
            'fileId' => $f->id,
            'uploadUrl' => $request->root()."/api/v1/files/{$f->id}/content",
            'method' => 'PUT',
            'headers' => ['Content-Type' => $f->mime],
            'expiresAt' => Instant::toJson($f->upload_expires_at),
        ], 201);
    }

    /** `PUT /api/v1/files/{id}/content`: the raw content; the caller's bearer token is required. */
    public function upload(Request $request, string $id): JsonResponse
    {
        $body = $request->getContent(true);
        if (! is_resource($body)) {
            throw new InvalidArgumentException('Cannot read the request body');
        }

        return response()->json(self::info($this->files->receive(strtolower($id), $body), null, null));
    }

    /** `GET /api/v1/files/{id}`: metadata and, when READY, a five-minute signed link. */
    public function get(Request $request, string $id): JsonResponse
    {
        [$file, $link] = $this->files->describe(strtolower($id), $request->root());

        return response()->json(self::info($file, $link?->url, $link === null ? null : Instant::toJson($link->expiresAt)));
    }

    /** `GET /api/v1/files/{id}/content?t=&exp=&sig=`: public, authorized by the signature. */
    public function download(Request $request, string $id): StreamedResponse
    {
        $tenant = $request->query('t');
        $exp = $request->query('exp');
        $sig = $request->query('sig');
        if (! is_string($tenant) || ! is_string($exp) || ! is_string($sig) || preg_match('/^-?\d{1,19}$/', $exp) !== 1) {
            throw new NotFoundProblem('File', $id);
        }
        [$file, $stream] = $this->files->openSigned(strtolower($id), strtolower($tenant), (int) $exp, $sig);

        return response()->stream(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $file->mime,
            'Content-Disposition' => self::attachment($file->file_name),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return array<string, mixed> contract `FileInfo` */
    private static function info(FileObject $f, ?string $downloadUrl, ?string $expiresAt): array
    {
        return [
            'id' => $f->id, 'fileName' => $f->file_name, 'mime' => $f->mime, 'size' => $f->size, 'status' => $f->status->value,
            'downloadUrl' => $downloadUrl, 'expiresAt' => $expiresAt,
        ];
    }

    /**
     * Spring `ContentDisposition.attachment().filename(name, UTF_8).build().toString()`: the
     * name as an RFC 2047 "Q" word in `filename` and RFC 5987 in `filename*`.
     */
    public static function attachment(string $name): string
    {
        $q = '';
        $star = '';
        foreach (str_split($name) as $c) {
            $b = ord($c);
            // RFC 2047 §4.2: space as "_", printable ASCII except "=", "?" and "_" as itself.
            $q .= match (true) {
                $b === 32 => '_',
                $b >= 33 && $b <= 126 && ! in_array($c, ['=', '?', '_'], true) => $c,
                default => sprintf('=%02X', $b),
            };
            // RFC 5987 attr-char.
            $star .= ctype_alnum($c) || str_contains('!#$&+-.^_`|~', $c) ? $c : sprintf('%%%02X', $b);
        }

        return "attachment; filename=\"=?UTF-8?Q?{$q}?=\"; filename*=UTF-8''{$star}";
    }
}
