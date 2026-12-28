<?php

declare(strict_types=1);

namespace App\Modules\Academic\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Academic\StructureNodeTypeFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A level of the structure tree (Kotlin `StructureNodeType`).
 *
 * @property string $id
 * @property string $type_key
 * @property array<string, string> $label
 * @property int $depth
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'academic_structure_node_type')]
#[UseFactory(StructureNodeTypeFactory::class)]
final class StructureNodeType extends Model
{
    /** @use HasFactory<StructureNodeTypeFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'label' => 'array',
            'depth' => 'integer',
            'version' => 'integer',
        ];
    }
}
