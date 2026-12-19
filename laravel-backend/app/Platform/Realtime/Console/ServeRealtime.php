<?php

declare(strict_types=1);

namespace App\Platform\Realtime\Console;

use App\Platform\Realtime\Gateway\StompGateway;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The realtime gateway process (`realtime` in the deployment, behind the reverse proxy's `/ws`): STOMP over WebSocket
 * for the web, mobile and desktop clients. Stops cleanly on SIGTERM/SIGINT; the supervisor restarts it.
 */
#[Description('Serves STOMP over WebSocket on /ws (chat in real time)')]
#[Signature('realtime:serve {--host= : address to listen on} {--port= : port to listen on}')]
final class ServeRealtime extends Command
{
    public function handle(StompGateway $gateway): int
    {
        $host = (string) ($this->option('host') ?? config('taallam.realtime.host', '0.0.0.0'));
        $port = (int) ($this->option('port') ?? config('taallam.realtime.port', 8090));
        $stop = false;
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, static function () use (&$stop): void {
                $stop = true;
            });
            pcntl_signal(SIGINT, static function () use (&$stop): void {
                $stop = true;
            });
        }
        $this->info('Realtime gateway on '.$gateway->listen($host, $port).' (bus: '.config('taallam.realtime.bus', 'database').')');
        $gateway->run(static fn (): bool => $stop);
        $this->info('Realtime gateway stopped');

        return self::SUCCESS;
    }
}
