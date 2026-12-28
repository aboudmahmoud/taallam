<?php

declare(strict_types=1);

namespace App\Modules\Identity\Console;

use App\Modules\Identity\Auth\ConsolePasswords;
use App\Platform\Http\Problems\DomainProblem;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Console\Exception\RuntimeException as SymfonyRuntimeException;

/**
 * Sets the password of the account with a phone in an institution, so it can sign in with
 * "password" where no SMS provider sends the codes yet. The password is asked twice, hidden: it is
 * never an argument (shell history) and never printed or logged. Where the terminal cannot hide typing (no stty, as
 * on shared hosting) the command refuses instead of echoing; --stdin then reads it from a pipe, e.g. after bash `read -s`.
 */
#[Description('Set the password of an account (institution code and phone), asked twice without echo')]
#[Signature('identity:set-password {tenant : institution code, e.g. taallam-platform} {phone : the account phone, +201xxxxxxxxx or 01xxxxxxxxx}'
    .' {--stdin : read the password from standard input (first line), for terminals that cannot hide typing}')]
final class SetPassword extends Command
{
    public function handle(ConsolePasswords $passwords): int
    {
        $phone = self::e164((string) $this->argument('phone'));
        if ($phone === null) {
            $this->error('The phone must be an Egyptian mobile (01xxxxxxxxx) or in international form (+201xxxxxxxxx)');

            return self::FAILURE;
        }
        if ((bool) $this->option('stdin')) {
            $password = self::firstLine(STDIN);
        } else {
            try {
                // The tests answer through a mocked output, without a terminal.
                if (! app()->runningUnitTests() && ! stream_isatty(STDIN)) {
                    throw new SymfonyRuntimeException('not a terminal');
                }
                // No fallback: where typing cannot be hidden, Symfony would show the password on the screen.
                $password = (string) $this->secret('New password (at least 10 characters)', false);
                $again = (string) $this->secret('The same password again', false);
            } catch (SymfonyRuntimeException) {
                $this->error('This terminal cannot hide what you type (or the input is not a terminal), so the password is not asked here. Use --stdin, e.g.:');
                $this->line("  read -rsp 'Password: ' P; echo; read -rsp 'Again: ' Q; echo; [ \"\$P\" = \"\$Q\" ] && printf '%s\\n' \"\$P\" | php artisan identity:set-password {$this->argument('tenant')} {$phone} --stdin; unset P Q");

                return self::FAILURE;
            }
            if ($password !== $again) {
                $this->error('The two passwords differ; nothing changed');

                return self::FAILURE;
            }
        }
        try {
            $passwords->set((string) $this->argument('tenant'), $phone, $password);
        } catch (DomainProblem|RuntimeException $e) {
            $this->error($e->getMessage().'; nothing changed');

            return self::FAILURE;
        }
        $this->info("Password set for {$phone}. Sign in with the institution code, this phone and the password.");

        return self::SUCCESS;
    }

    /**
     * The first line of `$stream`, without its line end.
     *
     * @param  resource  $stream
     */
    public static function firstLine($stream): string
    {
        $line = fgets($stream);

        return $line === false ? '' : rtrim($line, "\r\n");
    }

    /** As normalizePhone() of the web sign-in page: 01x…, 1x…, 0020…, +… and Arabic-Indic digits. */
    public static function e164(string $input): ?string
    {
        $digits = preg_replace('/[\s\-()]/u', '', strtr($input, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ])) ?? '';

        return match (true) {
            preg_match('/^\+[1-9]\d{7,14}$/', $digits) === 1 => $digits,
            preg_match('/^00[1-9]\d{7,14}$/', $digits) === 1 => '+'.substr($digits, 2),
            preg_match('/^01[0125]\d{8}$/', $digits) === 1 => '+2'.$digits,
            preg_match('/^1[0125]\d{8}$/', $digits) === 1 => '+20'.$digits,
            default => null,
        };
    }
}
