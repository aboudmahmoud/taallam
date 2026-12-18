<?php

declare(strict_types=1);

namespace App\Modules\Documents\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Documents\DocumentTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An institution's own layout of a printed paper (Kotlin `documents.template`).
 *
 * @property string $id
 * @property string $kind
 * @property string $name
 * @property string $locale
 * @property string $html
 * @property string $css
 * @property bool $is_default
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'documents_template')]
#[UseFactory(DocumentTemplateFactory::class)]
final class DocumentTemplate extends Model
{
    /** @use HasFactory<DocumentTemplateFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'version' => 'integer'];
    }
}
