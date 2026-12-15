<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\Policy;

/**
 * Host port of the phone number policy values that change at runtime (2.1.0): the allowed countries and the daily
 * send cap, read per send (e.g. from an instance setting). Set its service id in
 * `nowo_sms_kit.auth_kit.phone_verification.settings_provider`. Must be stateless or answer per call (worker mode).
 */
interface PhoneNumberPolicySettingsProviderInterface
{
    /**
     * Current values; null fields keep the configuration.
     */
    public function settings(): PhoneNumberPolicySettings;
}
