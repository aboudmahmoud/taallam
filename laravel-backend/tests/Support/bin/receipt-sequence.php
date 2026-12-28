<?php

declare(strict_types=1);

/*
| One worker process of ReceiptSequenceTest. Prints the committed numbers as a JSON list.
|   php receipt-sequence.php <tenant id> <scope> <count> <rollback every> <worker>
*/

use Illuminate\Contracts\Console\Kernel;
use Tests\Support\Finance\SequenceWorker;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// As in tests/TestCase: only allow-listed code sets the tenant.
config(['tenancy.system_callers' => [...(array) config('tenancy.system_callers'), SequenceWorker::class]]);

[, $tenantId, $scope, $count, $rollbackEvery, $worker] = $argv;

echo json_encode(SequenceWorker::run($tenantId, $scope, (int) $count, (int) $rollbackEvery, (int) $worker), JSON_THROW_ON_ERROR);
