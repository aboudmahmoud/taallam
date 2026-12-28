<?php

declare(strict_types=1);

namespace App\Modules\People\IdCards;

use App\Modules\Academic\AcademicApi;
use App\Modules\Documents\Api\BuiltInPage;
use App\Modules\Documents\Api\DocumentKind;
use App\Modules\Documents\Api\DocumentTemplatesApi;
use App\Modules\Documents\Api\Html;
use App\Modules\Documents\DocumentsApi;
use App\Modules\Files\FilesApi;
use App\Modules\People\Api\StudentSummary;
use App\Modules\People\Models\Student;
use App\Modules\People\Students\StudentScopes;
use App\Modules\People\Students\StudentService;
use App\Modules\Tenancy\Api\BranchInfo;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Qr\QrImage;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Time\Instant;
use Throwable;

/**
 * Student ID cards (Kotlin `IdCardService`): the card's data, a printable CR80 PDF (the institution's ID_CARD template
 * when it has one) and the PNG shown in the mobile apps, each carrying a freshly signed QR payload; and verification
 * of a scanned card.
 *
 * The Kotlin service draws the built-in card with Java2D; here it is an HTML page printed by the documents engine
 * (Gotenberg), at the same CR80 size, which also renders the PNG (Gotenberg's screenshot route).
 *
 * @phpstan-type CardData array{studentId: string, studentCode: string, fullName: array{ar: string, en: string|null}, className: array{ar: string, en: string|null}|null, branchName: array{ar: string, en: string|null}, tenantName: array{ar: string, en: string|null}, photoUrl: string|null, qrPayload: string, issuedAt: string, validUntil: string|null}
 * @phpstan-type CardContent array{tenantName: string, branchName: string, studentName: string, studentNameEn: string|null, studentCode: string, className: string|null, validUntil: string|null, validUntilDate: string|null, qrPayload: string, primaryColor: string, photo: string|null}
 */
final readonly class IdCardService
{
    /** Pixel size of the Kotlin card image (CR80 at 300 dpi). */
    public const int PNG_WIDTH = 1011;

    public const int PNG_HEIGHT = 638;

    public function __construct(
        private StudentService $students,
        private AcademicApi $academic,
        private TenancyApi $tenancy,
        private FilesApi $files,
        private IdCardSigner $signer,
        private DocumentsApi $documents,
        private DocumentTemplatesApi $templates,
        private StudentScopes $scopes,
        private AuditTrail $audit,
        private TenantContext $context,
    ) {}

    /** @return CardData */
    public function data(string $studentId): array
    {
        $s = $this->students->visible($studentId);
        $tenantId = $this->context->require()->requireTenant();
        $tenant = $this->tenancy->tenantInfo($tenantId) ?? throw new NotFoundProblem('Tenant', $tenantId);
        $branch = array_values(array_filter($this->tenancy->branches(), static fn (BranchInfo $b): bool => $b->id === $s->branch_id))[0] ?? throw new NotFoundProblem('Branch', $s->branch_id);
        $classId = $this->students->currentClasses([$s->id])[$s->id] ?? null;
        $class = $classId === null ? null : $this->academic->classInfo($classId);
        $year = $class === null ? null : $this->academic->year($class->academicYearId);
        $now = Instant::now();

        return [
            'studentId' => $s->id, 'studentCode' => $s->student_code, 'fullName' => self::text($s->full_name), 'className' => $class === null ? null : self::text($class->name),
            'branchName' => self::text($branch->name), 'tenantName' => self::text($tenant->name),
            'photoUrl' => $s->photo_file_id === null ? null : $this->files->signedUrl($s->photo_file_id),
            'qrPayload' => $this->signer->sign($tenantId, $s->id, $s->student_code, $now->getTimestamp()), 'issuedAt' => Instant::toJson($now),
            'validUntil' => $year?->endsOn->toDateString(),
        ];
    }

    /** The printable CR80 card; printing is audited. */
    public function pdf(string $studentId, string $locale): string
    {
        $lang = str_starts_with($locale, 'en') ? 'en' : 'ar';
        $c = $this->content($studentId, $locale, 'people.id-card.print');
        if ($this->templates->hasTemplate(DocumentKind::IdCard, $lang)) {
            $fields = [
                'branch' => $c['branchName'], 'studentName' => $lang === 'en' ? ($c['studentNameEn'] ?? $c['studentName']) : $c['studentName'], 'studentNameEn' => $c['studentNameEn'],
                'studentCode' => $c['studentCode'], 'className' => $c['className'], 'validUntil' => $c['validUntilDate'], 'photo' => $c['photo'], 'qr' => QrImage::dataUri($c['qrPayload']),
            ];

            return $this->documents->renderPdf($this->templates->page(DocumentKind::IdCard, $c['studentCode'], $lang, new BuiltInPage(''), [$fields]));
        }

        return $this->documents->renderPdf($this->builtIn($c, $lang, false));
    }

    /** The card as an image, for the digital card shown in the mobile apps; viewing it is audited. */
    public function png(string $studentId, string $locale): string
    {
        $lang = str_starts_with($locale, 'en') ? 'en' : 'ar';

        return $this->documents->renderPng($this->builtIn($this->content($studentId, $locale, 'people.id-card.view'), $lang, true), self::PNG_WIDTH, self::PNG_HEIGHT);
    }

    /** Resolves a scanned card. Only branch-level scope applies: the holder presents the card, so gate staff may identify them. */
    public function verify(string $payload): StudentSummary
    {
        $claims = $this->signer->verify($payload);
        if ($claims['t'] !== $this->context->require()->requireTenant()) {
            throw new DomainProblem('invalid-card', 'The card belongs to another institution');
        }
        $s = Student::query()->find($claims['s']);
        if (! $s instanceof Student || $s->student_code !== $claims['c']) {
            throw new NotFoundProblem('Student', $claims['s']);
        }
        $branches = $this->scopes->branchesOnly();
        if ($branches !== null && ! in_array($s->branch_id, $branches, true)) {
            throw new NotFoundProblem('Student', $claims['s']);
        }

        return $this->students->summaries([$s->id])[0] ?? throw new NotFoundProblem('Student', $claims['s']);
    }

    /** @return CardContent */
    private function content(string $studentId, string $locale, string $action): array
    {
        $d = $this->data($studentId);
        $s = Student::query()->findOrFail($d['studentId']);
        $tenant = $this->tenancy->tenantInfo($this->context->require()->requireTenant());
        $this->audit->record($action, 'Student', $d['studentId']);
        $en = str_starts_with($locale, 'en');
        $resolve = static fn (array $t): string => $en && ($t['en'] ?? null) !== null ? (string) $t['en'] : (string) $t['ar'];

        return [
            'tenantName' => $resolve($d['tenantName']), 'branchName' => $resolve($d['branchName']), 'studentName' => $d['fullName']['ar'], 'studentNameEn' => $d['fullName']['en'],
            'studentCode' => $d['studentCode'], 'className' => $d['className'] === null ? null : $resolve($d['className']),
            'validUntil' => $d['validUntil'] === null ? null : ($en ? 'Valid until '.$d['validUntil'] : 'صالحة حتى '.$d['validUntil']), 'validUntilDate' => $d['validUntil'],
            'qrPayload' => $d['qrPayload'], 'primaryColor' => $tenant->settings->primaryColor ?? '#243B8C', 'photo' => $s->photo_file_id === null ? null : $this->photo($s->photo_file_id),
        ];
    }

    /** The photo as a data URI, or nothing when it cannot be read. */
    private function photo(string $fileId): ?string
    {
        try {
            $info = $this->files->info($fileId);
            if (! str_starts_with($info->mime, 'image/')) {
                return null;
            }
            $stream = $this->files->open($fileId);
            $bytes = (string) stream_get_contents($stream);
            fclose($stream);

            return 'data:'.$info->mime.';base64,'.base64_encode($bytes);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The built-in card, laid out as the Kotlin Java2D drawing: a brand band with the institution and branch, the photo
     * frame on the right, name, English name, class and code beside it, the QR code at the bottom left.
     *
     * @param  CardContent  $c
     */
    private function builtIn(array $c, string $lang, bool $image): string
    {
        $brand = preg_match('/^#[0-9A-Fa-f]{6}$/', $c['primaryColor']) === 1 ? $c['primaryColor'] : '#243B8C';
        $line = static fn (?string $text, string $class): string => $text === null ? '' : '<div class="'.$class.'">'.Html::esc($text).'</div>';
        $photo = $c['photo'] === null ? '' : '<img src="'.Html::esc($c['photo']).'" alt="">';
        $body = '<div class="card" dir="rtl">'
            .'<div class="band">'.$line($c['tenantName'], 'tenant').$line($c['branchName'], 'branch').'</div>'
            .'<div class="photo">'.$photo.'</div>'
            .'<div class="who">'.$line($c['studentName'], 'name').$line($c['studentNameEn'], 'line').$line($c['className'], 'line')
            .'<div class="code" dir="ltr">'.Html::esc($c['studentCode']).'</div></div>'
            .$line($c['validUntil'], 'valid')
            .'<img class="qr" src="'.QrImage::dataUri($c['qrPayload']).'" alt="">'
            .'</div>';
        // 1 mm of the card is 11.81 px of the 1011 × 638 image; the image is the page at 3.125 × zoom.
        $css = "@page { size: 85.6mm 54mm; margin: 0; }\n"
            .($image ? "html { zoom: 3.125; }\n" : '')
            ."html, body { width: 85.6mm; height: 54mm; overflow: hidden; }\n"
            .".card { position: relative; width: 85.6mm; height: 54mm; background: #fff; overflow: hidden; }\n"
            .".band { position: absolute; top: 0; left: 0; right: 0; height: 10.16mm; background: {$brand}; color: #fff; padding: 0 3.4mm; text-align: right; }\n"
            .".tenant { font-weight: 700; font-size: 10.5pt; line-height: 5.6mm; padding-top: 0.6mm; white-space: nowrap; }\n"
            .".branch { font-size: 7.2pt; line-height: 3.6mm; white-space: nowrap; }\n"
            .".photo { position: absolute; top: 12.7mm; right: 3.4mm; width: 18.6mm; height: 22.9mm; background: #EEEEEE; border: 0.25mm solid {$brand}; box-sizing: border-box; }\n"
            .".photo img { width: 100%; height: 100%; object-fit: cover; }\n"
            .".who { position: absolute; top: 14mm; right: 24.5mm; left: 3.4mm; text-align: right; color: #1A1A1A; }\n"
            .".name { font-weight: 700; font-size: 10pt; line-height: 4.4mm; }\n"
            .".line { font-size: 7.2pt; line-height: 4.2mm; }\n"
            .".code { font-family: monospace; font-weight: 700; font-size: 9.6pt; line-height: 5mm; text-align: right; }\n"
            .".valid { position: absolute; bottom: 3.4mm; right: 3.4mm; font-size: 5.8pt; color: #555555; }\n"
            .'.qr { position: absolute; bottom: 3.4mm; left: 3.4mm; width: 22mm; height: 22mm; image-rendering: pixelated; }';

        return $this->documents->page($c['studentCode'], $lang, $body, $css, pageNumbers: false);
    }

    /**
     * @param  array<string, string|null>  $t
     * @return array{ar: string, en: string|null}
     */
    private static function text(array $t): array
    {
        return ['ar' => (string) ($t['ar'] ?? ''), 'en' => $t['en'] ?? null];
    }
}
