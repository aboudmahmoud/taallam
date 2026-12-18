<?php

declare(strict_types=1);

namespace App\Platform\Money;

use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/**
 * ISO 4217 currency code (Kotlin `CurrencyCode`). The number of minor digits follows the
 * JDK currency table the Kotlin side used (`Currency.defaultFractionDigits`, at least 0).
 */
final readonly class CurrencyCode implements JsonSerializable, Stringable
{
    /** Codes whose minor digits are not 2. */
    private const array DIGITS = [
        // 0 digits
        'BIF' => 0, 'BYR' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0,
        'KRW' => 0, 'PYG' => 0, 'RWF' => 0, 'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0,
        'XOF' => 0, 'XPF' => 0, 'ADP' => 0, 'BEF' => 0, 'ESP' => 0, 'GRD' => 0, 'ITL' => 0, 'LUF' => 0,
        'MGF' => 0, 'PTE' => 0, 'TPE' => 0, 'TRL' => 0,
        // funds and metals: -1 in the JDK, read as 0
        'XAG' => 0, 'XAU' => 0, 'XBA' => 0, 'XBB' => 0, 'XBC' => 0, 'XBD' => 0, 'XDR' => 0, 'XPD' => 0,
        'XPT' => 0, 'XSU' => 0, 'XTS' => 0, 'XUA' => 0, 'XXX' => 0, 'XFO' => 0, 'XFU' => 0,
        // 3 digits
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
        // 4 digits
        'CLF' => 4, 'UYW' => 4,
    ];

    /** Other known codes (2 digits). */
    private const array CODES = [
        'AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN', 'BAM', 'BBD', 'BDT', 'BGN',
        'BMD', 'BND', 'BOB', 'BOV', 'BRL', 'BSD', 'BTN', 'BWP', 'BYN', 'BZD', 'CAD', 'CDF', 'CHE', 'CHF',
        'CHW', 'CNY', 'COP', 'COU', 'CRC', 'CUC', 'CUP', 'CVE', 'CZK', 'DKK', 'DOP', 'DZD', 'EGP', 'ERN',
        'ETB', 'EUR', 'FJD', 'FKP', 'GBP', 'GEL', 'GHS', 'GIP', 'GMD', 'GTQ', 'GYD', 'HKD', 'HNL', 'HRK',
        'HTG', 'HUF', 'IDR', 'ILS', 'INR', 'IRR', 'JMD', 'KES', 'KGS', 'KHR', 'KPW', 'KYD', 'KZT', 'LAK',
        'LBP', 'LKR', 'LRD', 'LSL', 'MAD', 'MDL', 'MGA', 'MKD', 'MMK', 'MNT', 'MOP', 'MRU', 'MUR', 'MVR',
        'MWK', 'MXN', 'MXV', 'MYR', 'MZN', 'NAD', 'NGN', 'NIO', 'NOK', 'NPR', 'NZD', 'PAB', 'PEN', 'PGK',
        'PHP', 'PKR', 'PLN', 'QAR', 'RON', 'RSD', 'RUB', 'SAR', 'SBD', 'SCR', 'SDG', 'SEK', 'SGD', 'SHP',
        'SLE', 'SLL', 'SOS', 'SRD', 'SSP', 'STN', 'SVC', 'SYP', 'SZL', 'THB', 'TJS', 'TMT', 'TOP', 'TRY',
        'TTD', 'TWD', 'TZS', 'UAH', 'USD', 'USN', 'UYU', 'UZS', 'VED', 'VES', 'WST', 'XCD', 'XCG', 'YER',
        'ZAR', 'ZMW', 'ZWG', 'ZWL',
    ];

    public function __construct(public string $code)
    {
        if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
            throw new InvalidArgumentException("Invalid ISO 4217 code: {$code}");
        }
        if (! isset(self::DIGITS[$code]) && ! in_array($code, self::CODES, true)) {
            throw new InvalidArgumentException("Unknown ISO 4217 code: {$code}");
        }
    }

    public static function of(string $code): self
    {
        return new self($code);
    }

    public static function egp(): self
    {
        return new self('EGP');
    }

    public static function usd(): self
    {
        return new self('USD');
    }

    /** @return int<0, 4> */
    public function minorDigits(): int
    {
        return self::DIGITS[$this->code] ?? 2;
    }

    public function equals(self $other): bool
    {
        return $this->code === $other->code;
    }

    public function __toString(): string
    {
        return $this->code;
    }

    public function jsonSerialize(): string
    {
        return $this->code;
    }
}
