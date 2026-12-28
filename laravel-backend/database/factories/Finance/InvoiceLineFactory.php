<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\FeeItem;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\InvoiceLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<InvoiceLine> */
final class InvoiceLineFactory extends Factory
{
    protected $model = InvoiceLine::class;

    public function definition(): array
    {
        return ['amount_minor' => random_int(1, 1000000), 'invoice_id' => Invoice::factory(), 'fee_item_id' => FeeItem::factory(), 'description' => ['ar' => 'رسوم']];
    }
}
