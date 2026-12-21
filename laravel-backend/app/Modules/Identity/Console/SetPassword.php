<?php

declare(strict_types=1);

namespace App\Modules\Identity\Console;

use App\Modules\Identity\Auth\ConsolePasswords;
use App\Platform\Http\Problems\DomainProblem;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Sets the password of the account with a phone in an institution, so it can sign in with
 * "password" where no SMS provider sends the codes yet. The password is asked twice, hidden: it is
 * never an argument (shell history) and never printed or logged.
 */
#[Description('Set the password of an account (institution code and phone), asked twice without echo')]
#[Signature('identity:set-password {tenant : institution code, e.g. taallam-platform} {phone : the account phone, +201xxxxxxxxx or 01xxxxxxxxx}')]
final class SetPassword extends Command
{
    public function handle(ConsolePasswords $passwords): int
    {
        $phone = self::e164((string) $this->argument('phone'));
        if ($phone === null) {
            $this->error('The phone must be an Egyptian mobile (01xxxxxxxxx) or in international form (+201xxxxxxxxx)');

            return self::FAILURE;
        }
        $password = (string) $this->secret('New password (at least 10 characters)');
        if ($password !== (string) $this->secret('The same password again')) {
            $this->error('The two passwords differ; nothing changed');

            return self::FAILURE;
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
