<?php

declare(strict_types=1);

namespace App\Modules\Academic\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Academic\StructureNodeFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A node of a branch's structure tree: stage, grade … (Kotlin `StructureNode`).
 *
 * @property string $id
 * @property string $branch_id
 * @property string|null $parent_id
 * @property string $type_id
 * @property string $code
 * @property array<string, string> $name
 * @property int $sort_order
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'academic_structure_node')]
#[UseFactory(StructureNodeFactory::class)]
final class StructureNode extends Model
{
    /** @use HasFactory<StructureNodeFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'sort_order' => 'integer',
            'version' => 'integer',
        ];
    }
}
