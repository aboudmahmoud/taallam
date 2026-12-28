<?php

declare(strict_types=1);

namespace App\Modules\Addons\Forms;

use App\Modules\Documents\Api\Html;
use App\Modules\Documents\DocumentsApi;
use App\Modules\Files\FilesApi;
use App\Modules\Identity\IdentityApi;
use App\Modules\People\Api\StudentAccess;
use App\Modules\Tenancy\Api\TenantClock;
use App\Platform\Audit\AuditTrail;
use App\Platform\Crypto\FieldEncryptor;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\Authz;
use App\Platform\Sheets\Xlsx;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use stdClass;

/**
 * M34 forms and surveys (Kotlin `FormService`). One answer per person. For an anonymous form nothing links a person to an
 * answer: who took part is a keyed hash, the answer has no person or time, and answers stay hidden until five people have
 * answered.
 *
 * @phpstan-import-type Field from FormRules
 *
 * @phpstan-type Form array{id: string, kind: string, title: array<string, string|null>, anonymous: bool, audience: list<string>, opensAt: CarbonImmutable|null,
 *     closesAt: CarbonImmutable|null, fields: list<Field>}
 * @phpstan-type Report array{columns: list<array{key: string, label: array<string, string|null>, type: string}>, rows: list<array<string, mixed>>, totals: array<string, float>, currency: string}
 */
final readonly class FormService
{
    private const int MIN_ANONYMOUS = 5;

    private const array NUMERIC = ['NUMBER', 'RATING', 'LIKERT'];

    private string $key;

    public function __construct(
        private StudentAccess $access,
        private TenantClock $clock,
        private IdentityApi $identity,
        private FilesApi $files,
        private DocumentsApi $documents,
        private TenantContext $context,
        private AuditTrail $audit,
        FieldEncryptor $enc,
    ) {
        $this->key = $enc->derivedKey('form-participation');
    }

    /**
     * Managers see every form; others those meant for them that have opened.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $manager = Authz::has('addons:forms:manage');
        $now = $this->clock->now();
        $forms = array_filter(
            $this->rows(TenantDB::table('addon_forms_form')->whereNull('deleted_at')->latest()->orderByDesc('id')->limit(300)),
            fn (array $f): bool => $manager || $this->isFor($f) && ($f['opensAt'] === null || ! $f['opensAt']->greaterThan($now)),
        );

        return array_values(array_map(fn (array $f): array => $this->view($f, $manager), $forms));
    }

    /**
     * @param  array{kind: string|null, title: array{ar: string, en: string|null}, anonymous: bool, audience: list<string>, opensAt: CarbonImmutable|null, closesAt: CarbonImmutable|null, fields: list<Field>}  $b
     * @return array<string, mixed>
     */
    public function create(array $b): array
    {
        $kind = $b['kind'] ?? 'FORM';
        if (! in_array($kind, ['FORM', 'SURVEY', 'TEACHER_FEEDBACK', 'OBSERVATION'], true)) {
            throw new DomainProblem('invalid-kind', "Unknown form kind {$kind}");
        }
        if (array_any($b['audience'], static fn (string $a): bool => ! in_array($a, ['STUDENT', 'PARENT', 'TEACHER', 'STAFF'], true))) {
            throw new DomainProblem('invalid-audience', 'The audience is students, parents, teachers or staff');
        }
        if ($b['opensAt'] !== null && $b['closesAt'] !== null && ! $b['closesAt']->greaterThan($b['opensAt'])) {
            throw new DomainProblem('invalid-range', 'The form closes before it opens');
        }
        FormRules::checkFields($b['fields']);
        if ($b['anonymous'] && array_any($b['fields'], static fn (array $f): bool => $f['type'] === 'FILE')) {
            throw new DomainProblem('anonymous-file', 'An attachment would reveal who answered');
        }
        $id = (string) Str::uuid7();
        TenantDB::transaction(function () use ($b, $id, $kind): void {
            TenantDB::insert('addon_forms_form', [
                'id' => $id, 'kind' => $kind, 'title' => json_encode($b['title'], JSON_UNESCAPED_UNICODE), 'anonymous' => $b['anonymous'],
                'audience' => json_encode(array_values(array_unique($b['audience']))), 'opens_at' => $b['opensAt'] === null ? null : Instant::toDb($b['opensAt']),
                'closes_at' => $b['closesAt'] === null ? null : Instant::toDb($b['closesAt']), 'fields' => json_encode($b['fields'], JSON_UNESCAPED_UNICODE),
                'created_at' => Instant::toDb($this->clock->now()), 'created_by' => $this->context->require()->requireUser(),
            ]);
            $this->audit->record('forms.form.create', 'Form', $id, after: ['kind' => $kind, 'anonymous' => $b['anonymous']]);
        });

        return $this->view($this->form($id, false), true);
    }

    /** @return array<string, mixed> */
    public function close(string $id): array
    {
        $this->form($id, true);
        $now = Instant::toDb($this->clock->now());
        TenantDB::transaction(function () use ($id, $now): void {
            TenantDB::table('addon_forms_form')->where('id', $id)->where(static fn (Builder $q): Builder => $q->whereNull('closes_at')->orWhere('closes_at', '>', $now))
                ->update(['closes_at' => $now]);
            $this->audit->record('forms.form.close', 'Form', $id);
        });

        return $this->view($this->form($id, false), true);
    }

    /** @param  array<string, mixed>  $answers */
    public function submit(string $id, array $answers): void
    {
        $f = $this->rows(TenantDB::table('addon_forms_form')->where('id', $id)->whereNull('deleted_at'))[0] ?? null;
        if ($f === null || ! $this->isFor($f)) {
            throw new NotFoundProblem('Form', $id);
        }
        if (! $this->isOpen($f)) {
            throw new ConflictProblem('form-closed', 'The form is not open');
        }
        $checked = FormRules::check($f['fields'], $answers);
        foreach ($f['fields'] as $field) {
            if ($field['type'] === 'FILE' && is_string($checked[$field['key']] ?? null)) {
                $this->files->requireOwnReadyFile($checked[$field['key']]);
            }
        }
        $user = $this->context->require()->requireUser();
        TenantDB::transaction(function () use ($id, $f, $checked, $user): void {
            if (TenantDB::insertOrIgnore('addon_forms_participation', ['form_id' => $id, 'person_hash' => $this->hash($id, $user)]) === 0) {
                throw new ConflictProblem('already-answered', 'You have already answered');
            }
            TenantDB::insert('addon_forms_response', [
                // A time-ordered id would tell when an anonymous answer came in.
                'id' => $f['anonymous'] ? (string) Str::uuid() : (string) Str::uuid7(), 'form_id' => $id, 'user_id' => $f['anonymous'] ? null : $user,
                'answers' => json_encode((object) $checked, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
                'submitted_at' => $f['anonymous'] ? null : Instant::toDb($this->clock->now()),
            ]);
            // The audit trail names its actor, so an anonymous answer leaves none.
            if (! $f['anonymous']) {
                $this->audit->record('forms.response.submit', 'Form', $id);
            }
        });
    }

    /**
     * Everyone's answers, for managers; choices are shown as text, and the last row averages ratings and numbers.
     *
     * @return array{0: Form, 1: Report}
     */
    public function report(string $id): array
    {
        Authz::require('addons:forms:manage');
        $f = $this->rows(TenantDB::table('addon_forms_form')->where('id', $id))[0] ?? throw new NotFoundProblem('Form', $id);
        $english = $this->context->require()->locale === 'en';
        $pick = static fn (array $t): string => (string) ($english ? ($t['en'] ?? $t['ar']) : $t['ar']);
        $list = TenantDB::table('addon_forms_response')->where('form_id', $id)->oldest('submitted_at')->orderBy('id')->get()->all();
        if ($f['anonymous'] && count($list) < self::MIN_ANONYMOUS) {
            throw new DomainProblem('too-few-responses', 'Anonymous answers show after '.self::MIN_ANONYMOUS.' people have answered', ['responses' => count($list), 'needed' => self::MIN_ANONYMOUS]);
        }
        $names = $this->identity->contacts(array_values(array_unique(array_filter(array_map(static fn (stdClass $r): ?string => $r->user_id === null ? null : (string) $r->user_id, $list)))));
        $columns = $f['anonymous'] ? [] : [['key' => '_name', 'label' => ['ar' => 'الاسم', 'en' => 'Name'], 'type' => 'STRING'], ['key' => '_at', 'label' => ['ar' => 'وقت الإرسال', 'en' => 'Submitted'], 'type' => 'STRING']];
        foreach ($f['fields'] as $field) {
            $columns[] = ['key' => $field['key'], 'label' => $field['label'], 'type' => in_array($field['type'], self::NUMERIC, true) ? 'NUMBER' : ($field['type'] === 'DATE' ? 'DATE' : 'STRING')];
        }
        $rows = [];
        $numbers = [];
        foreach ($list as $r) {
            $answers = (array) json_decode((string) $r->answers, true);
            $row = [];
            if (! $f['anonymous']) {
                $row['_name'] = ($names[(string) $r->user_id] ?? null)?->displayName;
                $row['_at'] = $r->submitted_at === null ? null : $this->clock->shown(Instant::fromDb((string) $r->submitted_at));
            }
            foreach ($f['fields'] as $field) {
                $v = $answers[$field['key']] ?? null;
                $row[$field['key']] = match ($field['type']) {
                    'SINGLE' => is_int($v) && isset($field['options'][$v]) ? $pick($field['options'][$v]) : null,
                    'MULTI' => is_array($v) ? implode('، ', array_map(static fn (mixed $i): string => is_int($i) && isset($field['options'][$i]) ? $pick($field['options'][$i]) : '', $v)) : null,
                    default => $v,
                };
                if (in_array($field['type'], self::NUMERIC, true) && (is_int($v) || is_float($v))) {
                    $numbers[$field['key']][] = (float) $v;
                }
            }
            $rows[] = $row;
        }
        $totals = [];
        foreach ($f['fields'] as $field) {
            if (isset($numbers[$field['key']])) {
                $totals[$field['key']] = round(array_sum($numbers[$field['key']]) / count($numbers[$field['key']]), 2);
            }
        }

        return [$f, ['columns' => $columns, 'rows' => $rows, 'totals' => $totals, 'currency' => $this->clock->currency()]];
    }

    /**
     * @param  Form  $f
     * @param  Report  $r
     */
    public function xlsx(array $f, array $r): string
    {
        $english = $this->context->require()->locale === 'en';
        $label = static fn (array $t): string => (string) ($english ? ($t['en'] ?? $t['ar']) : $t['ar']);
        $sheet = [array_map(static fn (array $c): array => ['value' => $label($c['label']), 'style' => 'bold'], $r['columns'])];
        foreach ([...$r['rows'], $r['totals']] as $data) {
            $sheet[] = array_map(static function (array $c) use ($data): array {
                $v = $data[$c['key']] ?? null;

                return ['value' => is_int($v) || is_float($v) || $v === null ? $v : (is_array($v) ? implode(', ', $v) : (string) $v)];
            }, $r['columns']);
        }

        return Xlsx::write([['name' => 'responses', 'rtl' => ! $english, 'widths' => [], 'rows' => $sheet]]);
    }

    /**
     * @param  Form  $f
     * @param  Report  $r
     */
    public function pdf(array $f, array $r): string
    {
        $english = $this->context->require()->locale === 'en';
        $pick = static fn (array $t): string => (string) ($english ? ($t['en'] ?? $t['ar']) : $t['ar']);
        $line = static fn (array $d, string $tag): string => '<tr>'.implode('', array_map(static function (array $c) use ($d, $tag): string {
            $v = $d[$c['key']] ?? null;

            return "<{$tag}>".Html::esc($v === null ? null : (is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_UNICODE)))."</{$tag}>";
        }, $r['columns'])).'</tr>';
        $head = [];
        foreach ($r['columns'] as $c) {
            $head[$c['key']] = $pick($c['label']);
        }
        $body = '<h1>'.Html::esc($pick($f['title'])).'</h1><table><thead>'.$line($head, 'th').'</thead><tbody>'
            .implode('', array_map(static fn (array $row): string => $line($row, 'td'), $r['rows'])).$line($r['totals'], 'th').'</tbody></table>';

        return $this->documents->renderPdf($this->documents->page($pick($f['title']), $english ? 'en' : 'ar', $body,
            'h1{font-size:16pt}table{width:100%;border-collapse:collapse;font-size:9pt}th,td{border:1px solid #999;padding:4px;text-align:start}', landscape: true));
    }

    /** A file answered to a form is readable by those who read its answers. */
    public function canRead(string $fileId): ?bool
    {
        $n = TenantDB::table('addon_forms_response')->whereRaw("json_search(answers, 'one', ?) is not null", [$fileId])->exists();

        return $n ? Authz::has('addons:forms:manage') : null;
    }

    private function hash(string $formId, string $userId): string
    {
        return hash_hmac('sha256', "{$formId}:{$userId}", $this->key);
    }

    /** What the caller is to a form's audience. */
    private function callerKind(): string
    {
        return match ($this->access->scope()->kind) {
            AccessScope::CHILDREN => 'PARENT',
            AccessScope::SELF => 'STUDENT',
            AccessScope::ASSIGNMENTS => 'TEACHER',
            default => 'STAFF',
        };
    }

    /** @param  Form  $f */
    private function isFor(array $f): bool
    {
        $kind = $this->callerKind();

        return $f['audience'] === [] || in_array($kind, $f['audience'], true) || in_array('STAFF', $f['audience'], true) && $kind === 'TEACHER';
    }

    /** @param  Form  $f */
    private function isOpen(array $f): bool
    {
        $now = $this->clock->now();

        return ($f['opensAt'] === null || ! $now->lessThan($f['opensAt'])) && ($f['closesAt'] === null || $now->lessThan($f['closesAt']));
    }

    /**
     * @param  Form  $f
     * @return array<string, mixed>
     */
    private function view(array $f, bool $manager): array
    {
        $answered = TenantDB::table('addon_forms_participation')->where('form_id', $f['id'])->where('person_hash', $this->hash($f['id'], $this->context->require()->requireUser()))->exists();

        return [
            'id' => $f['id'], 'kind' => $f['kind'], 'title' => $f['title'], 'anonymous' => $f['anonymous'], 'audience' => $f['audience'],
            'opensAt' => $f['opensAt'] === null ? null : Instant::toJson($f['opensAt']), 'closesAt' => $f['closesAt'] === null ? null : Instant::toJson($f['closesAt']),
            'fields' => $f['fields'], 'open' => $this->isOpen($f), 'answered' => $answered,
            'responses' => $manager ? TenantDB::table('addon_forms_response')->where('form_id', $f['id'])->count() : null, 'canSeeResponses' => $manager,
        ];
    }

    /** @return Form */
    private function form(string $id, bool $live): array
    {
        $q = TenantDB::table('addon_forms_form')->where('id', $id);

        return $this->rows($live ? $q->whereNull('deleted_at') : $q)[0] ?? throw new NotFoundProblem('Form', $id);
    }

    /** @return list<Form> */
    private function rows(Builder $q): array
    {
        $at = static fn (mixed $v): ?CarbonImmutable => $v === null ? null : CarbonImmutable::instance(Instant::fromDb((string) $v));

        return array_values(array_map(static function (stdClass $r) use ($at): array {
            $audience = json_decode((string) $r->audience, true);
            /** @var list<Field> $fields */
            $fields = (array) json_decode((string) $r->fields, true);

            return [
                'id' => (string) $r->id, 'kind' => (string) $r->kind, 'title' => (array) json_decode((string) $r->title, true), 'anonymous' => (bool) $r->anonymous,
                'audience' => is_array($audience) ? array_values(array_map(strval(...), $audience)) : [], 'opensAt' => $at($r->opens_at), 'closesAt' => $at($r->closes_at),
                'fields' => $fields,
            ];
        }, $q->get()->all()));
    }
}
