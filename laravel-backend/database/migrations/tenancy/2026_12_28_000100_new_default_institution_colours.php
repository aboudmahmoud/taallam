<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Institutions that never chose their own colours follow the platform's new ones; a colour of their own stays. */
return new class extends Migration
{
    public function up(): void
    {
        $this->swap(['#0F6E56', '#F2A541'], ['#243B8C', '#F5B82E']);
    }

    public function down(): void
    {
        $this->swap(['#243B8C', '#F5B82E'], ['#0F6E56', '#F2A541']);
    }

    /**
     * @param  array{string, string}  $from
     * @param  array{string, string}  $to
     */
    private function swap(array $from, array $to): void
    {
        DB::update(
            "UPDATE tenancy_tenant SET settings = JSON_SET(settings, '$.primaryColor', ?, '$.secondaryColor', ?)
              WHERE JSON_UNQUOTE(JSON_EXTRACT(settings, '$.primaryColor')) = ? AND JSON_UNQUOTE(JSON_EXTRACT(settings, '$.secondaryColor')) = ?",
            [...$to, ...$from],
        );
    }
};
