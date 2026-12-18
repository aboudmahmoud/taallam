<?php

declare(strict_types=1);

namespace App\Modules\Documents\Templates;

use App\Modules\Documents\Api\BuiltInPage;
use App\Modules\Documents\Api\DocumentKind;
use App\Modules\Documents\Api\TrustedHtml;
use App\Modules\Documents\DocumentsApi;
use App\Modules\Documents\Models\DocumentTemplate;
use App\Modules\Files\FilesApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Expression;
use Throwable;

/**
 * An institution's own layouts (Kotlin `TemplateService`). At most one template per kind and language is the default,
 * and printing uses it; without one the built-in page is printed. A template is checked when it is saved, so printing
 * does not meet a broken one.
 *
 * @phpstan-import-type Node from TemplateEngine
 *
 * @phpstan-type TemplateInput array{kind: DocumentKind, name: string|null, locale: string, html: string, css: string|null, isDefault: bool|null}
 */
final readonly class TemplateService
{
    /** Labels of the kinds that have no template. */
    private const array LABELS = [
        'BUBBLE_SHEET' => ['ar' => 'ورقة التظليل', 'en' => 'Bubble sheet'], 'INVOICE' => ['ar' => 'الفاتورة', 'en' => 'Invoice'],
        'STATEMENT' => ['ar' => 'كشف الحساب', 'en' => 'Statement'], 'PAYSLIP' => ['ar' => 'قسيمة الراتب', 'en' => 'Payslip'],
    ];

    public function __construct(
        private DocumentsApi $documents,
        private TenancyApi $tenancy,
        private FilesApi $files,
        private AuditTrail $audit,
        private TenantContext $context,
    ) {}

    /** @return list<array<string, mixed>> contract `DocumentTemplateKind` */
    public function kinds(): array
    {
        return array_values(array_map(static function (DocumentKind $k): array {
            $info = TemplateKinds::get($k);
            if ($info === null) {
                return ['kind' => $k->value, 'label' => self::LABELS[$k->value] ?? ['ar' => $k->value, 'en' => null], 'supported' => false, 'reason' => TemplateKinds::unsupported()[$k->value] ?? null, 'fields' => [], 'starters' => (object) []];
            }

            return [
                'kind' => $k->value, 'label' => $info->label, 'supported' => true, 'reason' => null, 'fields' => $info->fields,
                'starters' => [
                    'ar' => ['html' => $info->starterHtml(true), 'css' => $info->starterCss],
                    'en' => ['html' => $info->starterHtml(false), 'css' => $info->starterCss],
                ],
            ];
        }, DocumentKind::cases()));
    }

    /** @return list<DocumentTemplate> */
    public function list(?DocumentKind $kind): array
    {
        $query = DocumentTemplate::query()->orderBy('kind')->orderBy('locale')->oldest();
        if ($kind instanceof DocumentKind) {
            $query->where('kind', $kind->value);
        }

        return array_values($query->get()->all());
    }

    public function get(string $id): DocumentTemplate
    {
        return DocumentTemplate::query()->find($id) ?? throw new NotFoundProblem('DocumentTemplate', $id);
    }

    /** @param TemplateInput $b */
    public function create(array $b): DocumentTemplate
    {
        return TenantDB::transaction(function () use ($b): DocumentTemplate {
            [, $css] = $this->checked($b);
            if ($b['isDefault'] === true) {
                $this->clearDefault($b['kind'], $b['locale']);
            }
            $t = DocumentTemplate::query()->create([
                'kind' => $b['kind']->value, 'name' => self::name($b), 'locale' => $b['locale'], 'html' => $b['html'], 'css' => $css, 'is_default' => $b['isDefault'] === true, 'version' => 1,
            ]);
            $this->audit->record('common.template.create', 'DocumentTemplate', $t->id, after: ['kind' => $b['kind']->value, 'locale' => $b['locale'], 'isDefault' => $b['isDefault'] === true]);

            return $t->refresh();
        });
    }

    /** @param TemplateInput $b */
    public function update(string $id, array $b, ?int $expected): DocumentTemplate
    {
        return TenantDB::transaction(function () use ($id, $b, $expected): DocumentTemplate {
            $old = $this->get($id);
            if ($b['kind']->value !== $old->kind || $b['locale'] !== $old->locale) {
                throw new DomainProblem('invalid-template', 'A template keeps its kind and language; create another one', ['field' => 'kind']);
            }
            [, $css] = $this->checked($b);
            $old->checkVersion($expected);
            if ($b['isDefault'] === true && ! $old->is_default) {
                $this->clearDefault($b['kind'], $b['locale']);
            }
            $old->fill(['name' => self::name($b), 'html' => $b['html'], 'css' => $css, 'is_default' => $b['isDefault'] ?? $old->is_default]);
            // A save with nothing changed still takes a version, as the Kotlin update.
            $old->isDirty() ? $old->save() : $old->touch();
            $this->audit->record('common.template.update', 'DocumentTemplate', $id, after: ['kind' => $old->kind, 'isDefault' => $old->is_default, 'templateVersion' => $old->version]);

            return $old;
        });
    }

    /** The built-in page is printed again when the default is deleted. */
    public function delete(string $id): void
    {
        TenantDB::transaction(function () use ($id): void {
            $this->get($id);
            DocumentTemplate::query()->whereKey($id)->update(['deleted_at' => Instant::toDb(Instant::now()), 'is_default' => false, 'version' => new Expression('version + 1')]);
            $this->audit->record('common.template.delete', 'DocumentTemplate', $id);
        });
    }

    /**
     * A PDF of the template with example values; text, number and yes/no fields can be replaced with $data.
     *
     * @param  TemplateInput  $t
     * @param  array<string, mixed>  $data
     */
    public function preview(array $t, array $data): string
    {
        [$nodes, $css] = $this->checked($t);
        $info = TemplateKinds::get($t['kind']) ?? throw new DomainProblem('template-unsupported', 'unsupported');
        $sample = $info->sample($t['locale'] === 'ar');
        $keys = array_map(static fn (TemplateField $f): string => $f->key, $info->fields);
        $given = [];
        foreach ($data as $k => $v) {
            $s = $sample[$k] ?? null;
            if (is_array($s) || $s instanceof TrustedHtml || ! in_array($k, $keys, true) || ! ($v === null || is_string($v) || is_int($v) || is_float($v) || is_bool($v))) {
                continue;
            }
            $given[$k] = is_string($v) ? mb_substr($v, 0, 500) : $v;
        }

        return $this->documents->renderPdf($this->compose($info, $css, $t['name'] ?? $info->label['ar'], $t['locale'], '', [[...$sample, ...$given]], $nodes));
    }

    public function hasTemplate(DocumentKind $kind, string $lang): bool
    {
        return $this->default($kind, $lang) instanceof DocumentTemplate;
    }

    /**
     * The page to print with DocumentsApi::renderPdf. $copies holds the template fields of each copy, each starting on
     * a new page; values are text, numbers, booleans, TrustedHtml, or lists of maps for repeated rows. `school`,
     * `primaryColor`, `logo` and `date` are added.
     *
     * @param  list<array<string, mixed>>  $copies
     */
    public function page(DocumentKind $kind, string $title, string $lang, BuiltInPage $builtIn, array $copies): string
    {
        $t = $this->default($kind, $lang);
        $info = TemplateKinds::get($kind);
        if (! $t instanceof DocumentTemplate || ! $info instanceof KindInfo) {
            return $this->documents->page($title, $lang, $builtIn->body, $builtIn->css, $builtIn->pageNumbers, $builtIn->landscape);
        }

        return $this->compose($info, $t->css, $title, $lang, $builtIn->css, $copies, TemplateEngine::parse($t->html));
    }

    /**
     * @param  list<array<string, mixed>>  $copies
     * @param  list<Node>  $nodes
     */
    private function compose(KindInfo $info, string $css, string $title, string $lang, string $contentCss, array $copies, array $nodes): string
    {
        $tenant = $this->tenancy->tenantInfo($this->context->require()->requireTenant());
        $name = $tenant?->name;
        try {
            $zone = new \DateTimeZone($tenant->settings->timeZone ?? 'Africa/Cairo');
        } catch (Throwable) {
            $zone = new \DateTimeZone('Africa/Cairo');
        }
        $common = [
            'school' => $name === null ? null : ($lang === 'en' ? ($name['en'] ?? $name['ar'] ?? null) : ($name['ar'] ?? null)),
            'primaryColor' => $tenant?->settings->primaryColor,
            'logo' => $tenant?->settings->logoFileId === null ? null : $this->logo($tenant->settings->logoFileId),
            'date' => CarbonImmutable::now($zone)->toDateString(),
        ];
        $body = implode('', array_map(static fn (array $copy): string => '<div class="copy">'.TemplateEngine::render($nodes, [...$common, ...$copy]).'</div>', $copies));
        // Each copy starts a page; the breaks of the content inside it would add empty ones.
        $breaks = '.copy:not(:last-child) { break-after: page; } .copy .paper { break-after: auto; }';

        return $this->documents->page($title, $lang, $body, implode("\n", [$contentCss, $info->paperCss, $css, $breaks]), $info->pageNumbers, $info->landscape);
    }

    private function logo(string $id): ?string
    {
        try {
            $f = $this->files->info($id);
            $stream = $this->files->open($id);
            $bytes = (string) stream_get_contents($stream);
            fclose($stream);

            return 'data:'.$f->mime.';base64,'.base64_encode($bytes);
        } catch (Throwable) {
            return null;
        }
    }

    private function default(DocumentKind $kind, string $lang): ?DocumentTemplate
    {
        return DocumentTemplate::query()->where('is_default', true)->where('kind', $kind->value)->where('locale', $lang)->first();
    }

    private function clearDefault(DocumentKind $kind, string $locale): void
    {
        DocumentTemplate::query()->where('kind', $kind->value)->where('locale', $locale)->where('is_default', true)
            ->update(['is_default' => false, 'version' => new Expression('version + 1')]);
    }

    /** @param TemplateInput $b */
    private static function name(array $b): string
    {
        $name = $b['name'] === null ? '' : trim($b['name']);

        return $name !== '' ? $name : (TemplateKinds::get($b['kind'])->label['ar'] ?? $b['kind']->value);
    }

    /**
     * The parsed template and its CSS without comments.
     *
     * @param  TemplateInput  $b
     * @return array{0: list<Node>, 1: string}
     */
    private function checked(array $b): array
    {
        $info = TemplateKinds::get($b['kind']) ?? throw new DomainProblem('template-unsupported', TemplateKinds::unsupported()[$b['kind']->value]['en'] ?? 'unsupported', ['field' => 'kind']);
        if (! in_array($b['locale'], ['ar', 'en'], true)) {
            throw new DomainProblem('invalid-language', 'Language is ar or en', ['field' => 'locale']);
        }
        if (mb_strlen($b['name'] ?? '') > 120) {
            throw new DomainProblem('invalid-template', 'The name has at most 120 characters', ['field' => 'name']);
        }
        if (trim($b['html']) === '' || mb_strlen($b['html']) > 1_000_000) {
            throw new DomainProblem('invalid-template', 'The template is empty or too large (1 MB)', ['field' => 'html']);
        }
        $css = $b['css'] ?? '';
        if (mb_strlen($css) > 500_000) {
            throw new DomainProblem('invalid-css', 'The CSS is too large (500 KB)', ['field' => 'css']);
        }
        $nodes = TemplateEngine::parse($b['html']);
        TemplateEngine::check($nodes, $info->fields);

        return [$nodes, CssRules::checked($css)];
    }
}
