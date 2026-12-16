<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\Policy;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumber;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use Nowo\SmsKitBundle\Exception\PhoneNumberRefusedException;
use Nowo\SmsKitBundle\Phone\E164;

use function array_map;
use function array_values;
use function constant;
use function defined;
use function in_array;
use function is_string;
use function preg_match;
use function sprintf;
use function strtoupper;

/**
 * Number policy of the AuthKit phone verification codes (2.1.0), against SMS pumping (toll fraud), checked before a
 * code is handed to the delivery:
 *
 * - the number must be a valid number of its numbering plan (libphonenumber): short codes and unassigned ranges are
 *   refused;
 * - its type must not be refused (`refused_types`; default premium rate, shared cost, UAN and voicemail);
 * - its country must be allowed (`allowed_countries`, ISO 3166-1 alpha-2; empty = every country), from the
 *   configuration or a host {@see PhoneNumberPolicySettingsProviderInterface}.
 *
 * The number is checked, sent and counted in its canonical E.164 form ({@see self::canonical()}): spellings that reach
 * the same handset (a trunk `0` kept after the country code, such as `+4407911123456`) are one number.
 *
 * Needs `giggsey/libphonenumber-for-php-lite` (or the full `giggsey/libphonenumber-for-php`). Stateless (worker safe);
 * the daily send cap is {@see DailySendCap}.
 */
final readonly class PhoneNumberPolicy
{
    /** libphonenumber utility class. */
    public const UTIL_CLASS = 'libphonenumber\\PhoneNumberUtil';

    /** Number types `refused_types` accepts (libphonenumber `PhoneNumberType` names, lower case). */
    public const TYPES = ['premium_rate', 'shared_cost', 'uan', 'voicemail', 'toll_free', 'pager', 'personal_number', 'voip', 'fixed_line'];

    /** Types refused by default. */
    public const DEFAULT_REFUSED_TYPES = ['premium_rate', 'shared_cost', 'uan', 'voicemail'];

    /**
     * @param PhoneNumberUtil $util libphonenumber utility, a container service (its read-only numbering-plan metadata
     *                              is loaded once; never fetched with getInstance() in request code)
     * @param list<string> $refusedTypes entries of {@see self::TYPES}
     * @param list<string> $allowedCountries ISO 3166-1 alpha-2 codes; [] = every country
     * @param PhoneNumberPolicySettingsProviderInterface|null $settings host values read per check (null fields keep the configuration)
     */
    public function __construct(
        private PhoneNumberUtil $util,
        private array $refusedTypes = self::DEFAULT_REFUSED_TYPES,
        private array $allowedCountries = [],
        private ?PhoneNumberPolicySettingsProviderInterface $settings = null,
    ) {
    }

    /**
     * The canonical E.164 form of a number (libphonenumber), or null when it is not an E.164 number.
     *
     * @param string $phone E.164 number (whitespace allowed)
     */
    public function canonical(string $phone): ?string
    {
        $number = $this->parse($phone);

        return $number instanceof PhoneNumber ? $this->util->format($number, PhoneNumberFormat::E164) : null;
    }

    /**
     * The allowed countries in force (the host settings, else the configuration); [] = every country.
     *
     * @return list<string>
     */
    public function allowedCountries(): array
    {
        return array_values(array_map(strtoupper(...), $this->settings?->settings()->allowedCountries ?? $this->allowedCountries));
    }

    /**
     * Refuses a number outside the policy.
     *
     * @param string $phone E.164 number
     *
     * @throws PhoneNumberRefusedException when the number is invalid, of a refused type or from a country not allowed
     *
     * @return string the canonical E.164 number (send to and count this one)
     */
    public function assertAllowed(string $phone): string
    {
        $masked = E164::mask($phone);
        $util   = $this->util;
        $number = $this->parse($phone);
        if (!$number instanceof PhoneNumber) {
            throw new PhoneNumberRefusedException(PhoneNumberRefusedException::REASON_INVALID, sprintf('Number %s cannot be parsed.', $masked));
        }
        if (!$util->isValidNumber($number)) {
            throw new PhoneNumberRefusedException(PhoneNumberRefusedException::REASON_INVALID, sprintf('Number %s is not a valid number of its numbering plan.', $masked));
        }

        $type = $util->getNumberType($number);
        foreach ($this->refusedTypes as $refused) {
            $constant = 'libphonenumber\\PhoneNumberType::' . strtoupper($refused);
            if (defined($constant) && $type === constant($constant)) {
                throw new PhoneNumberRefusedException(PhoneNumberRefusedException::REASON_TYPE, sprintf('Number %s is of a refused type (%s).', $masked, $refused));
            }
        }

        $allowed = $this->allowedCountries();
        if ($allowed !== [] && !in_array((string) $util->getRegionCodeForNumber($number), $allowed, true)) {
            throw new PhoneNumberRefusedException(PhoneNumberRefusedException::REASON_COUNTRY, sprintf('Number %s is outside the allowed countries.', $masked));
        }

        return $util->format($number, PhoneNumberFormat::E164);
    }

    private function parse(string $phone): ?PhoneNumber
    {
        if (!E164::isValid($phone)) {
            return null;
        }
        try {
            return $this->util->parse(E164::normalize($phone));
        } catch (NumberParseException) {
            return null;
        }
    }

    /**
     * Whether a value is an ISO 3166-1 alpha-2 code (configuration validation).
     *
     * @param mixed $code candidate
     */
    public static function isCountryCode(mixed $code): bool
    {
        return is_string($code) && preg_match('/^[A-Za-z]{2}$/D', $code) === 1;
    }
}
