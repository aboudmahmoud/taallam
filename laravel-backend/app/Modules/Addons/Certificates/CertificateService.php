<?php

declare(strict_types=1);

namespace App\Modules\Addons\Certificates;

use App\Modules\Documents\Api\BuiltInPage;
use App\Modules\Documents\Api\DocumentKind;
use App\Modules\Documents\Api\DocumentTemplatesApi;
use App\Modules\Documents\Api\Html;
use App\Modules\Documents\Api\RendererUnavailable;
use App\Modules\Documents\Api\TrustedHtml;
use App\Modules\Documents\DocumentsApi;
use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\FilesApi;
use App\Modules\People\Api\StudentAccess;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\Api\TenantClock;
use App\Modules\Tenancy\Api\TenantInfo;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Jobs\JobService;
use App\Platform\Jobs\JobView;
use App\Platform\Qr\QrImage;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use stdClass;

/**
 * M34 certificates (Kotlin `CertificateService`): printed from a template with a QR of a public page that confirms them.
 * The code starts with the institution's code (so the page finds the tenant) and ends with 80 random bits, so codes cannot
 * be guessed.
 *
 * @phpstan-type Template array{id: string, title: array<string, string|null>, body: string, locale: string, signatory: string|null}
 * @phpstan-type Certificate array{id: string, code: string, holderId: string, holderType: string, holderName: string, title: string, issuedOn: string, fileId: string|null, revoked: bool}
 * @phpstan-type Recipient array{id: string, type: string, name: array<string, string|null>}
 */
final readonly class CertificateService
{
    /** Without the letters and digits people mix up (0/O, 1/I/L). */
    private const string ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(
        private StudentAccess $access,
        private TenantClock $clock,
        private PeopleApi $people,
        private DocumentsApi $documents,
        private DocumentTemplatesApi $templates,
        private FilesApi $files,
        private JobService $jobs,
        private TenancyApi $tenancy,
        private SystemAccess $system,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    /** @return list<Template> */
    public function templates(): array
    {
        return $this->templateRows(TenantDB::table('addon_certificates_template')->whereNull('deleted_at')->oldest()->orderBy('id'));
    }

    /**
     * Templates are kept as they were for certificates already issued, so a change makes a new one and retires the old.
     *
     * @param  array{title: array{ar: string, en: string|null}, body: string, locale: string|null, signatory: string|null}  $b
     * @return Template
     */
    public function saveTemplate(?string $id, array $b): array
    {
        if (trim($b['body']) === '' || mb_strlen($b['body']) > 3000) {
            throw new DomainProblem('body-required', 'Write the certificate text (at most 3000 characters)');
        }
        if (! str_contains(str_replace(' ', '', $b['body']), '{{name}}')) {
            throw new DomainProblem('name-placeholder-required', 'The text must contain {{name}}');
        }
        $locale = $b['locale'] ?? 'ar';
        if (! in_array($locale, ['ar', 'en'], true)) {
            throw new DomainProblem('invalid-language', 'Language is ar or en');
        }
        $tid = (string) Str::uuid7();
        TenantDB::transaction(function () use ($id, $b, $tid, $locale): void {
            if ($id !== null) {
                $this->retire($id);
            }
            TenantDB::insert('addon_certificates_template', [
                'id' => $tid, 'title' => json_encode($b['title'], JSON_UNESCAPED_UNICODE), 'body' => trim($b['body']), 'locale' => $locale,
                'signatory' => $b['signatory'] === null ? null : mb_substr(trim($b['signatory']), 0, 200), 'created_at' => Instant::toDb($this->clock->now()),
                'created_by' => $this->context->require()->requireUser(),
            ]);
            $this->audit->record('certificates.template.save', 'CertificateTemplate', $tid, after: ['replaces' => $id]);
        });

        return $this->templateRows(TenantDB::table('addon_certificates_template')->where('id', $tid))[0];
    }

    public function deleteTemplate(string $id): void
    {
        TenantDB::transaction(fn () => $this->retire($id));
    }

    /**
     * Issues one certificate per recipient in the background; the job's result lists their codes and files.
     *
     * @param  list<string>  $recipientIds
     * @param  array<string, string>  $fields
     */
    public function issue(string $templateId, array $recipientIds, array $fields): JobView
    {
        if (! $this->documents->available()) {
            throw new RendererUnavailable;
        }
        $ids = array_values(array_unique($recipientIds));
        if ($ids === [] || count($ids) > 500) {
            throw new DomainProblem('recipients-required', 'Choose 1 to 500 recipients');
        }
        if (count($fields) > 20 || array_any($fields, static fn (string $v): bool => mb_strlen($v) > 500)) {
            throw new DomainProblem('invalid-fields', 'Too many fields, or a value is too long');
        }
        [$template, $recipients] = TenantDB::transaction(function () use ($templateId, $ids): array {
            $t = $this->templateRows(TenantDB::table('addon_certificates_template')->where('id', $templateId)->whereNull('deleted_at'))[0]
                ?? throw new NotFoundProblem('CertificateTemplate', $templateId);
            $students = [];
            foreach ($this->people->studentSummaries($ids) as $s) {
                $students[$s->id] = $s;
            }
            $staff = $this->people->staff(array_values(array_diff($ids, array_keys($students))));
            $out = [];
            foreach ($ids as $id) {
                if (isset($students[$id]) && $this->access->sees($id)) {
                    $out[] = ['id' => $id, 'type' => 'STUDENT', 'name' => $students[$id]->fullName];
                } elseif (isset($staff[$id]) && $this->access->inBranch($staff[$id]->branchId)) {
                    $out[] = ['id' => $id, 'type' => 'STAFF', 'name' => $staff[$id]->fullName];
                } else {
                    throw new NotFoundProblem('Recipient', $id);
                }
            }

            return [$t, $out];
        });

        return $this->jobs->start('CERTIFICATES', new CertificateWork($template, $recipients, $fields));
    }

    /**
     * Renders, stores and records one certificate (run by the job).
     *
     * @param  Template  $template
     * @param  Recipient  $r
     * @param  array<string, string>  $fields
     * @return array{id: string, code: string, holderId: string, fileId: string}
     */
    public function issueOne(array $template, array $r, array $fields): array
    {
        $info = TenantDB::transaction(fn (): ?TenantInfo => $this->tenancy->tenantInfo($this->context->tenantId())) ?? throw new NotFoundProblem('Tenant', $this->context->tenantId());
        $ar = $template['locale'] === 'ar';
        $pick = static fn (array $t): string => (string) ($ar ? $t['ar'] : ($t['en'] ?? $t['ar']));
        $code = "{$info->code}-".$this->randomCode();
        $today = $this->clock->today();
        $values = [...$fields, 'name' => $pick($r['name']), 'date' => $today->toDateString(), 'institution' => $pick($info->name)];
        $title = $pick($template['title']);
        $html = TenantDB::transaction(fn (): string => $this->html($template, $title, $pick($info->name), $values, $code, $info->settings->primaryColor));
        $pdf = $this->documents->renderPdf($html);

        return TenantDB::transaction(function () use ($template, $r, $code, $today, $title, $pick, $pdf): array {
            $file = $this->files->store("certificate-{$code}.pdf", 'application/pdf', FilePurpose::Generated, $pdf);
            $id = (string) Str::uuid7();
            TenantDB::insert('addon_certificates_certificate', [
                'id' => $id, 'code' => $code, 'template_id' => $template['id'], 'holder_id' => $r['id'], 'holder_type' => $r['type'], 'holder_name' => mb_substr($pick($r['name']), 0, 200),
                'title' => mb_substr($title, 0, 500), 'issued_on' => $today->toDateString(), 'file_id' => $file->id, 'issued_by' => $this->context->require()->requireUser(),
            ]);
            $this->audit->record('certificates.certificate.issue', 'Certificate', $id, after: ['code' => $code, 'holderId' => $r['id']]);

            return ['id' => $id, 'code' => $code, 'holderId' => $r['id'], 'fileId' => $file->id];
        });
    }

    /** @return list<Certificate> */
    public function list(?string $holderId): array
    {
        $q = TenantDB::table('addon_certificates_certificate')->latest('issued_on')->orderByDesc('id');
        $q = $holderId === null ? $q->limit(300) : $q->where('holder_id', $holderId);

        return array_values(array_filter($this->rows($q), $this->sees(...)));
    }

    /** @return Certificate */
    public function revoke(string $id, string $reason): array
    {
        if (trim($reason) === '') {
            throw new DomainProblem('reason-required', 'Say why the certificate is revoked');
        }

        return TenantDB::transaction(function () use ($id, $reason): array {
            $c = $this->rows(TenantDB::table('addon_certificates_certificate')->where('id', $id)->lockForUpdate())[0] ?? null;
            if ($c === null || ! $this->sees($c)) {
                throw new NotFoundProblem('Certificate', $id);
            }
            if ($c['revoked']) {
                throw new ConflictProblem('already-revoked', 'The certificate was already revoked');
            }
            TenantDB::table('addon_certificates_certificate')->where('id', $id)->update(['revoked_at' => Instant::toDb($this->clock->now())]);
            $this->audit->record('certificates.certificate.revoke', 'Certificate', $id, after: ['reason' => $reason]);

            $c['revoked'] = true;

            return $c;
        });
    }

    public function canRead(string $fileId): ?bool
    {
        $c = $this->rows(TenantDB::table('addon_certificates_certificate')->where('file_id', $fileId))[0] ?? null;

        return $c === null ? null : $this->sees($c);
    }

    /**
     * Public: an unknown, revoked or malformed code is simply not valid, with nothing else said.
     *
     * @return array{valid: bool, holderName?: string, title?: string, issuedOn?: string, institution?: string}
     */
    public function verify(string $code): array
    {
        $c = trim($code);
        $at = strrpos($c, '-');
        if ($at === false || $at === 0 || strlen($c) > 120) {
            return ['valid' => false];
        }
        $prefix = strtolower(substr($c, 0, $at));
        $tenantId = $this->tenancy->findTenantIdByCode($prefix);
        if ($tenantId === null) {
            return ['valid' => false];
        }

        return $this->system->asSystem($tenantId, 'certificate verification', function () use ($tenantId, $prefix, $c, $at): array {
            $row = $this->rows(TenantDB::table('addon_certificates_certificate')->where('code', $prefix.'-'.strtoupper(substr($c, $at + 1))))[0] ?? null;
            $name = $this->tenancy->tenantInfo($tenantId)?->name;

            return $row === null || $row['revoked'] || $name === null
                ? ['valid' => false]
                : ['valid' => true, 'holderName' => $row['holderName'], 'title' => $row['title'], 'issuedOn' => $row['issuedOn'], 'institution' => (string) $name['ar']];
        });
    }

    private function retire(string $id): void
    {
        if (TenantDB::table('addon_certificates_template')->where('id', $id)->whereNull('deleted_at')->update(['deleted_at' => Instant::toDb($this->clock->now())]) === 0) {
            throw new NotFoundProblem('CertificateTemplate', $id);
        }
    }

    /**
     * One's own (or one's children's) certificates; issuers see everyone's in their branches.
     *
     * @param  Certificate  $c
     */
    private function sees(array $c): bool
    {
        $family = $this->access->family();
        if ($family !== null) {
            return in_array($c['holderId'], $family, true);
        }
        if ($c['holderId'] === $this->access->staffId()) {
            return true;
        }
        if (! Authz::has('addons:certificates:issue') && ! Authz::has('addons:certificates:view')) {
            return false;
        }
        if ($c['holderType'] === 'STUDENT') {
            return $this->access->sees($c['holderId']);
        }
        $staff = $this->people->staff([$c['holderId']])[$c['holderId']] ?? null;

        return Authz::has('addons:certificates:issue') && $staff !== null && $this->access->inBranch($staff->branchId);
    }

    private function randomCode(): string
    {
        $out = '';
        for ($i = 0; $i < 16; $i++) {
            $out .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $out;
    }

    /**
     * @param  Template  $t
     * @param  array<string, string>  $values
     */
    private function html(array $t, string $title, string $institution, array $values, string $code, string $color): string
    {
        $filled = str_replace("\n", '<br>', (string) preg_replace_callback('/\{\{\s*([\w.-]+)\s*}}/u', static fn (array $m): string => '<b>'.Html::esc($values[$m[1]] ?? '').'</b>', Html::esc($t['body'])));
        $ar = $t['locale'] === 'ar';
        $qr = QrImage::dataUri(rtrim((string) config('taallam.web.base_url'), '/')."/verify/{$code}", 240, 2);
        $tint = preg_match('/^#[0-9A-Fa-f]{6}$/', $color) === 1 ? $color : '#0F6E56';
        $sign = $t['signatory'] === null ? '' : '<div class="line"></div>'.Html::esc($t['signatory']);
        $hint = $ar ? 'امسح الرمز للتحقق من الشهادة' : 'Scan to verify this certificate';
        $body = '<div class="frame"><div class="school">'.Html::esc($institution).'</div><h1>'.Html::esc($title).'</h1><p class="text">'.$filled.'</p>'
            .'<div class="foot"><div class="sign">'.$sign.'</div><div class="qr"><img src="'.$qr.'" alt=""><div dir="ltr">'.Html::esc($code).'</div><div>'.$hint.'</div></div></div></div>';
        $css = ".frame{border:6px double {$tint};border-radius:12px;padding:14mm 18mm;height:150mm;display:flex;flex-direction:column;text-align:center;box-sizing:border-box}"
            .".school{font-size:18pt;color:{$tint};font-weight:700}h1{font-size:30pt;margin:8mm 0 6mm;color:{$tint}}.text{font-size:16pt;line-height:2;flex:1;margin:0}"
            .'.foot{display:flex;justify-content:space-between;align-items:flex-end}.sign{min-width:60mm;font-size:12pt}.line{border-top:1px solid #333;margin-bottom:2mm}'
            .'.qr{font-size:8pt;color:#333}.qr img{width:26mm;height:26mm;image-rendering:pixelated}';
        $fields = [
            'title' => $title, 'holderName' => $values['name'] ?? null, 'text' => new TrustedHtml($filled), 'signatory' => $t['signatory'], 'code' => $code, 'qr' => $qr,
            'content' => new TrustedHtml($body),
        ];

        return $this->templates->page(DocumentKind::Certificate, $title, $t['locale'], new BuiltInPage($body, $css, false, true), [$fields]);
    }

    /** @return list<Template> */
    private function templateRows(Builder $q): array
    {
        return array_values(array_map(static fn (stdClass $r): array => [
            'id' => (string) $r->id, 'title' => (array) json_decode((string) $r->title, true), 'body' => (string) $r->body, 'locale' => (string) $r->locale,
            'signatory' => $r->signatory === null ? null : (string) $r->signatory,
        ], $q->get()->all()));
    }

    /** @return list<Certificate> */
    private function rows(Builder $q): array
    {
        return array_values(array_map(static fn (stdClass $r): array => [
            'id' => (string) $r->id, 'code' => (string) $r->code, 'holderId' => (string) $r->holder_id, 'holderType' => (string) $r->holder_type, 'holderName' => (string) $r->holder_name,
            'title' => (string) $r->title, 'issuedOn' => substr((string) $r->issued_on, 0, 10), 'fileId' => $r->file_id === null ? null : (string) $r->file_id, 'revoked' => $r->revoked_at !== null,
        ], $q->get()->all()));
    }
}
