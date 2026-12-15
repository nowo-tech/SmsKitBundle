<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\Exception;

use Nowo\SmsKitBundle\Policy\PhoneNumberPolicy;

/**
 * The phone number policy ({@see PhoneNumberPolicy}, 2.1.0) refuses the number: not a valid
 * number of its country (short codes included), a refused number type (premium rate, shared cost, UAN, voicemail, …),
 * a country outside the allowed list, or the daily send cap is reached. The message holds the masked number only.
 */
final class PhoneNumberRefusedException extends SmsSendException
{
    /** Not a valid number of its numbering plan (short codes, unassigned ranges). */
    public const REASON_INVALID = 'invalid';

    /** A refused number type (`refused_types`). */
    public const REASON_TYPE = 'type';

    /** A country outside `allowed_countries`. */
    public const REASON_COUNTRY = 'country';

    /** The daily send cap of the instance is reached. */
    public const REASON_DAILY_CAP = 'daily_cap';

    /**
     * @param string $reason one of the REASON_* constants
     * @param string $message masked description (never the full number)
     */
    public function __construct(
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }
}
