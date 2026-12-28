<?php

declare(strict_types=1);

namespace App\Modules\Backoffice\Onboarding;

use App\Modules\Tenancy\Api\InstitutionType;
use App\Platform\Http\Problems\DomainProblem;
use RuntimeException;

/** Institution templates (Kotlin `InstitutionTemplates`, R33.1): one JSON document per template, a section per module. */
final class InstitutionTemplates
{
    public const array KEYS = ['egypt-national-k12', 'nursery-basic', 'tutoring-center', 'university-credit-hours'];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $all = null;

    /** @return array<string, mixed> */
    public function get(string $key): array
    {
        return $this->all()[$key] ?? throw new DomainProblem('unknown-template', "Unknown template {$key}");
    }

    public function defaultFor(InstitutionType $type): string
    {
        foreach ($this->all() as $key => $t) {
            if ($t['institutionType'] === $type->value) {
                return $key;
            }
        }

        throw new RuntimeException("No template for {$type->value}");
    }

    /** @return list<array{key: string, institutionType: string, name: array<string, string|null>, summary: array<string, string|null>}> */
    public function list(): array
    {
        $out = [];
        foreach ($this->all() as $key => $t) {
            /** @var array<string, string|null> $name */
            $name = $t['name'];
            /** @var array<string, string|null> $summary */
            $summary = $t['summary'];
            $out[] = ['key' => $key, 'institutionType' => (string) $t['institutionType'], 'name' => $name, 'summary' => $summary];
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private function all(): array
    {
        if ($this->all === null) {
            $this->all = [];
            foreach (self::KEYS as $key) {
                $file = resource_path("backoffice/templates/{$key}.json");
                $raw = is_file($file) ? file_get_contents($file) : false;
                $doc = $raw === false ? null : json_decode($raw, true);
                if (! is_array($doc) || ! is_string($doc['institutionType'] ?? null)) {
                    throw new RuntimeException("Template {$key} is missing");
                }
                /** @var array<string, mixed> $doc */
                $this->all[$key] = $doc;
            }
        }

        return $this->all;
    }
}
