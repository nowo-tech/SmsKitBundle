<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\Policy;

/**
 * Runtime values of the phone number policy given by a host {@see PhoneNumberPolicySettingsProviderInterface} (2.1.0),
 * e.g. instance settings. A null field keeps the configured value
 * (`nowo_sms_kit.auth_kit.phone_verification.allowed_countries` / `daily_cap`).
 */
final readonly class PhoneNumberPolicySettings
{
    /**
     * @param list<string>|null $allowedCountries ISO 3166-1 alpha-2 codes (any case); [] = every country; null = configured
     * @param int|null $dailyCap sends per UTC day for the instance, 0 = no cap; null = configured
     */
    public function __construct(
        public ?array $allowedCountries = null,
        public ?int $dailyCap = null,
    ) {
    }
}
