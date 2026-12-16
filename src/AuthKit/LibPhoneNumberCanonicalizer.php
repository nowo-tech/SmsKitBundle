<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\AuthKit;

use Nowo\AuthKitBundle\PhoneVerification\PhoneNumberCanonicalizerInterface;
use Nowo\SmsKitBundle\Policy\PhoneNumberPolicy;

/**
 * AuthKit's number canonicalizer port (AuthKit 2.12+) on libphonenumber (2.1.0): aliased with
 * `nowo_sms_kit.auth_kit.phone_verification.enabled`, so AuthKit keys its per-number send limit and its code binding on
 * the canonical E.164 number (`+4407911123456` and `+447911123456` are one number). Stateless (worker safe).
 */
final readonly class LibPhoneNumberCanonicalizer implements PhoneNumberCanonicalizerInterface
{
    /**
     * @param PhoneNumberPolicy $policy the number policy that parses numbers with libphonenumber
     */
    public function __construct(
        private PhoneNumberPolicy $policy,
    ) {
    }

    /**
     * The canonical E.164 form of the number (libphonenumber), or null when it is not an E.164 number.
     */
    public function canonical(string $number): ?string
    {
        return $this->policy->canonical($number);
    }
}
