<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\Tests\Support;

use libphonenumber\PhoneNumber;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use RuntimeException;

use function constant;
use function sprintf;
use function strtoupper;

/**
 * libphonenumber's own example numbers (the numbering-plan metadata), so the policy tests carry no realistic number.
 */
final class PhoneNumbers
{
    /**
     * E.164 example number of a region and a type (PhoneNumberType name, lower case).
     */
    public static function example(string $region, string $type): string
    {
        $util   = self::util();
        $number = $util->getExampleNumberForType($region, constant('libphonenumber\\PhoneNumberType::' . strtoupper($type)));
        if (!$number instanceof PhoneNumber) {
            throw new RuntimeException(sprintf('No %s example number for %s.', $type, $region));
        }

        return $util->format($number, PhoneNumberFormat::E164);
    }

    /**
     * The first example number of a type in any region (types such as voicemail exist in a few plans only).
     */
    public static function anyExample(string $type): string
    {
        $util = self::util();
        foreach ($util->getSupportedRegions() as $region) {
            $number = $util->getExampleNumberForType($region, constant('libphonenumber\\PhoneNumberType::' . strtoupper($type)));
            if ($number instanceof PhoneNumber) {
                return $util->format($number, PhoneNumberFormat::E164);
            }
        }

        throw new RuntimeException(sprintf('No %s example number.', $type)); // @codeCoverageIgnore
    }

    /**
     * The libphonenumber utility of the tests (the bundle injects a container service instead).
     */
    public static function util(): PhoneNumberUtil
    {
        // @phpstan-ignore frankenphp.worker.noSingletonGetInstance (test helper, never runs in a worker)
        return PhoneNumberUtil::getInstance();
    }
}
