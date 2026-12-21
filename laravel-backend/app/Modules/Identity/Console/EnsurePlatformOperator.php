<?php

declare(strict_types=1);

namespace App\Modules\Identity\Console;

use App\Modules\Identity\Users\PlatformOperator;
use App\Platform\Http\Problems\DomainProblem;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * Makes the platform operator account now, without the queue: for a server where platform:bootstrap ran but the
 * outbox worker has not delivered `tenancy.tenant-provisioned` (no cron yet, or the delivery failed). Safe to run
 * again: an existing account is left as it is.
 */
#[Signature('platform:ensure-operator {--phone= : the operator phone; default taallam.platform.operator_phone}'
    .' {--name= : the operator name; default taallam.platform.operator_name}')]
#[Description('Creates the platform tenant and its operator account now, without the queue (idempotent)')]
final class EnsurePlatformOperator extends Command
{
    public function handle(PlatformOperator $operator): int
    {
        $given = (string) ($this->option('phone') ?? config('taallam.platform.operator_phone', ''));
        $phone = SetPassword::e164($given);
        if ($phone === null) {
            $this->error('The operator phone must be an Egyptian mobile (01xxxxxxxxx) or in international form (+201xxxxxxxxx).'
                .' Pass --phone=, or set TAALLAM_PLATFORM_OPERATORPHONE and run php artisan config:cache');

            return self::FAILURE;
        }
        $name = trim((string) ($this->option('name') ?? config('taallam.platform.operator_name', '')));
        $name = $name === '' || str_starts_with($name, '<') ? 'Platform operator' : $name;

        try {
            $result = $operator->ensure($name, $phone);
        } catch (DomainProblem|InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($result['tenantCreated']) {
            $this->info('Created the platform institution (taallam-platform)');
        }
        $this->info($result['created']
            ? "Created the operator account for {$phone} with the owner role"
            : "The operator account for {$phone} already exists; made sure it has the owner role");
        $this->line('Next: set a password with identity:set-password taallam-platform '.$phone.' (see the deploy guide)');

        return self::SUCCESS;
    }
}
