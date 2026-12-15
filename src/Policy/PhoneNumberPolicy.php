<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\Policy;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;
use LogicException;
use Nowo\SmsKitBundle\Exception\PhoneNumberRefusedException;
use Nowo\SmsKitBundle\Phone\E164;

use function array_map;
use function class_exists;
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
     * @param list<string> $refusedTypes entries of {@see self::TYPES}
     * @param list<string> $allowedCountries ISO 3166-1 alpha-2 codes; [] = every country
     * @param PhoneNumberPolicySettingsProviderInterface|null $settings host values read per check (null fields keep the configuration)
     * @param string $utilClass libphonenumber utility class (overridable in tests)
     *
     * @throws LogicException when libphonenumber is not installed
     */
    public function __construct(
        private array $refusedTypes = self::DEFAULT_REFUSED_TYPES,
        private array $allowedCountries = [],
        private ?PhoneNumberPolicySettingsProviderInterface $settings = null,
        string $utilClass = self::UTIL_CLASS,
    ) {
        if (!class_exists($utilClass)) {
            throw new LogicException('NowoSmsKitBundle: the phone number policy needs libphonenumber: composer require giggsey/libphonenumber-for-php-lite');
        }
    }

    /**
     * Refuses a number outside the policy.
     *
     * @param string $phone E.164 number
     *
     * @throws PhoneNumberRefusedException when the number is invalid, of a refused type or from a country not allowed
     */
    public function assertAllowed(string $phone): void
    {
        $masked = E164::mask($phone);
        $util   = PhoneNumberUtil::getInstance();
        try {
            if (!E164::isValid($phone)) {
                throw new NumberParseException(NumberParseException::NOT_A_NUMBER, 'Not E.164.');
            }
            $number = $util->parse(E164::normalize($phone));
        } catch (NumberParseException) {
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

        $allowed = $this->settings?->settings()->allowedCountries ?? $this->allowedCountries;
        if ($allowed === []) {
            return;
        }
        $region = (string) $util->getRegionCodeForNumber($number);
        if (!in_array($region, array_map(strtoupper(...), $allowed), true)) {
            throw new PhoneNumberRefusedException(PhoneNumberRefusedException::REASON_COUNTRY, sprintf('Number %s is outside the allowed countries.', $masked));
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
