<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Tenancy\BranchFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $code
 * @property array<string, string|null> $name
 * @property array<string, string|null>|null $address
 * @property string|null $phone
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'tenancy_branch')]
#[UseFactory(BranchFactory::class)]
final class Branch extends Model
{
    /** @use HasFactory<BranchFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return ['name' => 'array', 'address' => 'array', 'version' => 'integer'];
    }
}
