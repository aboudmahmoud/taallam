<?php

declare(strict_types=1);

namespace App\Demo\Console;

use App\Demo\DemoData;
use App\Platform\RunMode;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** `demo:seed`: makes the demonstration institutions with a whole term of work. Never on a production server. */
#[Signature('demo:seed {codes?* : demo, demo-tutor, demo-center, demo-university, demo-nursery; all when left out} {--small : a few classes and three weeks, for a quick try}')]
#[Description('Creates the demonstration institutions with months of attendance, marks and payments')]
final class SeedDemo extends Command
{
    public function handle(): int
    {
        if (RunMode::current() !== RunMode::Stage) {
            $this->error('Demonstration data needs TAALLAM_MODE=stage; its accounts open without a password');

            return self::FAILURE;
        }
        // The events are delivered here, one after another, and one session lasts the whole run.
        config(['queue.default' => 'sync', 'taallam.security.jwt.access_ttl' => 'P400D', 'taallam.stage.tenants' => [...DemoData::codes(), 'taallam-platform']]);
        $began = microtime(true);
        /** @var list<string> $codes */
        $codes = (array) $this->argument('codes');
        $data = resolve(DemoData::class);
        $made = $data->seed($codes === [] ? DemoData::codes() : $codes, (bool) $this->option('small'), fn (string $line) => $this->line($line));
        $this->info(sprintf('%d institutions in %d s, %d calls, %d parts left out', count($made), (int) (microtime(true) - $began), $data->calls, count($data->problems)));

        return $data->problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
