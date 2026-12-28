<?php

declare(strict_types=1);

/*
| One relay process of OutboxConcurrencyTest: relays batches until none is left for it, with the
| consumers of the test. Prints how many events it took.
|   php outbox-relay.php <batch size>
*/

use App\Platform\Outbox\OutboxConsumers;
use App\Platform\Outbox\OutboxRelay;
use Illuminate\Contracts\Console\Kernel;
use Tests\Fixtures\Consumers\CatchAllConsumer;
use Tests\Fixtures\Consumers\RecordingConsumer;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$consumers = $app->make(OutboxConsumers::class);
$consumers->register(RecordingConsumer::class);
$consumers->register(CatchAllConsumer::class);

$relay = $app->make(OutboxRelay::class);
$taken = 0;
while (($batch = $relay->relayOnce((int) $argv[1])) > 0) {
    $taken += $batch;
}

echo $taken;
