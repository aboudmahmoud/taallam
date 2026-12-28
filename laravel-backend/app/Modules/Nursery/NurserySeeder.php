<?php

declare(strict_types=1);

namespace App\Modules\Nursery;

use App\Modules\Tenancy\Api\InstitutionSeeder;
use App\Platform\Tenancy\TenantDB;
use Illuminate\Support\Str;

/** Seeds skill areas, milestones and the sending time from the institution template (Kotlin `NurserySeeder`, R33.1). */
final readonly class NurserySeeder implements InstitutionSeeder
{
    public function section(): string
    {
        return 'nursery';
    }

    public function order(): int
    {
        return 40;
    }

    public function seed(array $part, string $branchId): void
    {
        if (TenantDB::table('nursery_skill_area')->exists()) {
            return;
        }
        $sendAt = is_string($part['sendAt'] ?? null) ? $part['sendAt'] : '15:00';
        TenantDB::insertOrIgnore('nursery_setting', ['send_at' => strlen($sendAt) === 5 ? $sendAt.':00' : $sendAt]);
        foreach (array_values(is_array($part['skillAreas'] ?? null) ? $part['skillAreas'] : []) as $i => $a) {
            if (! is_array($a)) {
                continue;
            }
            $area = (string) Str::uuid7();
            TenantDB::insert('nursery_skill_area', ['id' => $area, 'name' => json_encode($a['name'] ?? [], JSON_UNESCAPED_UNICODE), 'ordinal' => $i]);
            foreach (array_values(is_array($a['milestones'] ?? null) ? $a['milestones'] : []) as $k => $m) {
                if (! is_array($m)) {
                    continue;
                }
                TenantDB::insert('nursery_milestone', [
                    'id' => (string) Str::uuid7(), 'skill_area_id' => $area, 'description' => json_encode($m['description'] ?? [], JSON_UNESCAPED_UNICODE),
                    'age_from_months' => (int) $m['from'], 'age_to_months' => (int) $m['to'], 'ordinal' => $k,
                ]);
            }
        }
    }
}
