<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Api;

use App\Platform\Money\CurrencyCode;
use DateTimeZone;
use InvalidArgumentException;
use JsonSerializable;
use TypeError;

/**
 * Tenant-level configuration (M1, Kotlin `TenantSettings`): one JSON document, validated on
 * every change. A violation is an {@see InvalidArgumentException} (400 `invalid-request`), as
 * Kotlin's `require`.
 */
final readonly class TenantSettings implements JsonSerializable
{
    /**
     * @param  list<int>  $weekendDays
     * @param  array<string, mixed>|null  $documentHeader
     * @param  array<string, mixed>|null  $documentFooter
     * @param  list<string>  $loginMethods
     */
    public function __construct(
        public string $currency = 'EGP',
        public string $defaultLocale = 'ar',
        public string $timeZone = 'Africa/Cairo',
        public array $weekendDays = [5, 6],
        public int $weekStartDay = 6,
        public string $numeralStyle = 'LATIN',
        public bool $hijriDisplay = false,
        public string $primaryColor = '#243B8C',
        public string $secondaryColor = '#F5B82E',
        public ?string $logoFileId = null,
        public ?array $documentHeader = null,
        public ?array $documentFooter = null,
        public string $studentCodePattern = '{YY}{BRANCH}{SEQ:5}',
        public bool $rankVisibleToParents = false,
        public int $appealWindowDays = 7,
        public int $appealFeeMinor = 0,
        public int $absenceNotificationDelayMinutes = 15,
        public array $loginMethods = ['PASSWORD', 'PHONE_OTP', 'STUDENT_CODE'],
    ) {
        new CurrencyCode($currency);
        self::check(in_array($defaultLocale, ['ar', 'en'], true), 'defaultLocale must be ar or en');
        self::check(in_array($timeZone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) || $timeZone === 'UTC', "Unknown time zone {$timeZone}");
        self::check(array_all($weekendDays, static fn (int $d): bool => $d >= 1 && $d <= 7), 'weekendDays must be ISO days 1..7');
        self::check($weekStartDay >= 1 && $weekStartDay <= 7, 'weekStartDay must be 1..7');
        self::check(in_array($numeralStyle, ['LATIN', 'ARABIC_INDIC'], true), 'numeralStyle must be LATIN or ARABIC_INDIC');
        self::check(
            preg_match('/^#[0-9A-Fa-f]{6}$/', $primaryColor) === 1 && preg_match('/^#[0-9A-Fa-f]{6}$/', $secondaryColor) === 1,
            'Colors must be #RRGGBB',
        );
        self::check($appealWindowDays >= 0 && $appealWindowDays <= 90, 'appealWindowDays must be 0..90');
        self::check($appealFeeMinor >= 0, 'appealFeeMinor must be >= 0');
        self::check($absenceNotificationDelayMinutes >= 0 && $absenceNotificationDelayMinutes <= 240, 'absenceNotificationDelayMinutes must be 0..240');
    }

    /** The stored JSON document; null or `{}` gives the defaults. */
    public static function fromJson(?string $json): self
    {
        $data = $json === null ? [] : json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        return self::fromArray(is_array($data) ? array_filter($data, is_string(...), ARRAY_FILTER_USE_KEY) : []);
    }

    /**
     * Missing members take their defaults, as Jackson reading the Kotlin data class.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $known = array_intersect_key($data, array_flip(array_keys(get_class_vars(self::class))));
        $defaults = new self;
        $value = static fn (string $key, mixed $default): mixed => array_key_exists($key, $known) && ($known[$key] !== null || $default === null) ? $known[$key] : $default;

        try {
            return new self(
                currency: (string) $value('currency', $defaults->currency),
                defaultLocale: (string) $value('defaultLocale', $defaults->defaultLocale),
                timeZone: (string) $value('timeZone', $defaults->timeZone),
                weekendDays: array_values(array_map(intval(...), (array) $value('weekendDays', $defaults->weekendDays))),
                weekStartDay: (int) $value('weekStartDay', $defaults->weekStartDay),
                numeralStyle: (string) $value('numeralStyle', $defaults->numeralStyle),
                hijriDisplay: (bool) $value('hijriDisplay', $defaults->hijriDisplay),
                primaryColor: (string) $value('primaryColor', $defaults->primaryColor),
                secondaryColor: (string) $value('secondaryColor', $defaults->secondaryColor),
                logoFileId: self::nullableString($value('logoFileId', null)),
                documentHeader: self::nullableMap($value('documentHeader', null)),
                documentFooter: self::nullableMap($value('documentFooter', null)),
                studentCodePattern: (string) $value('studentCodePattern', $defaults->studentCodePattern),
                rankVisibleToParents: (bool) $value('rankVisibleToParents', $defaults->rankVisibleToParents),
                appealWindowDays: (int) $value('appealWindowDays', $defaults->appealWindowDays),
                appealFeeMinor: (int) $value('appealFeeMinor', $defaults->appealFeeMinor),
                absenceNotificationDelayMinutes: (int) $value('absenceNotificationDelayMinutes', $defaults->absenceNotificationDelayMinutes),
                loginMethods: array_values(array_map(strval(...), (array) $value('loginMethods', $defaults->loginMethods))),
            );
        } catch (TypeError $e) {
            throw new InvalidArgumentException('Invalid tenant settings', previous: $e);
        }
    }

    /** @return array<string, mixed> every member, in the order of the Kotlin class */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }

    private static function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new InvalidArgumentException($message);
        }
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @return array<string, mixed>|null */
    private static function nullableMap(mixed $value): ?array
    {
        return is_array($value) ? $value : null;
    }

    /** Kotlin's data class `toString()` (`TenantSettings(currency=EGP, …)`), as the audit records it. */
    public function kotlinString(): string
    {
        $parts = [];
        foreach (get_object_vars($this) as $key => $value) {
            $parts[] = $key.'='.self::kotlinValue($value);
        }

        return 'TenantSettings('.implode(', ', $parts).')';
    }

    private static function kotlinValue(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_array($value) && array_is_list($value) => '['.implode(', ', array_map(self::kotlinValue(...), $value)).']',
            is_array($value) => '{'.implode(', ', array_map(static fn (int|string $k, mixed $v): string => $k.'='.self::kotlinValue($v), array_keys($value), $value)).'}',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value),
        };
    }
}
