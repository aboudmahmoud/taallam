<?php

declare(strict_types=1);

namespace Database\Factories\People;

use App\Modules\People\Models\PersonDocument;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<PersonDocument> */
final class PersonDocumentFactory extends Factory
{
    protected $model = PersonDocument::class;

    public function definition(): array
    {
        return ['file_id' => (string) Str::uuid7(), 'owner_id' => (string) Str::uuid7(), 'owner_type' => 'STUDENT', 'doc_type' => 'OTHER', 'verification' => 'PENDING'];
    }
}
