<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\Tests\Unit\Policy;

use LogicException;
use Nowo\SmsKitBundle\Exception\PhoneNumberRefusedException;
use Nowo\SmsKitBundle\Policy\PhoneNumberPolicy;
use Nowo\SmsKitBundle\Policy\PhoneNumberPolicySettings;
use Nowo\SmsKitBundle\Policy\PhoneNumberPolicySettingsProviderInterface;
use Nowo\SmsKitBundle\Tests\Support\PhoneNumbers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function substr;

final class PhoneNumberPolicyTest extends TestCase
{
    public function testAMobileNumberIsAllowed(): void
    {
        $this->expectNotToPerformAssertions();
        (new PhoneNumberPolicy())->assertAllowed(PhoneNumbers::example('ES', 'mobile'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedTypes(): iterable
    {
        yield 'premium rate' => ['premium_rate'];
        yield 'shared cost' => ['shared_cost'];
        yield 'uan' => ['uan'];
        yield 'voicemail' => ['voicemail'];
    }

    #[DataProvider('refusedTypes')]
    public function testRefusedTypesByDefault(string $type): void
    {
        $number = PhoneNumbers::anyExample($type);

        try {
            (new PhoneNumberPolicy())->assertAllowed($number);
            self::fail('The number should be refused.');
        } catch (PhoneNumberRefusedException $e) {
            self::assertSame(PhoneNumberRefusedException::REASON_TYPE, $e->reason);
            self::assertStringContainsString($type, $e->getMessage());
            self::assertStringNotContainsString(substr($number, 3, -2), $e->getMessage(), 'the message holds the masked number');
        }
    }

    public function testAConfiguredTypeIsRefusedAndAnUnknownNameIgnored(): void
    {
        $policy = new PhoneNumberPolicy(['toll_free', 'not_a_type']);
        (new PhoneNumberPolicy([]))->assertAllowed(PhoneNumbers::example('ES', 'toll_free'));

        $this->expectException(PhoneNumberRefusedException::class);
        $policy->assertAllowed(PhoneNumbers::example('ES', 'toll_free'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidNumbers(): iterable
    {
        yield 'not E.164' => ['0034600'];
        yield 'unknown country code' => ['+9991234567'];
        yield 'short code' => ['+3411811'];
    }

    #[DataProvider('invalidNumbers')]
    public function testInvalidNumbersAreAlwaysRefused(string $number): void
    {
        try {
            (new PhoneNumberPolicy([]))->assertAllowed($number);
            self::fail('The number should be refused.');
        } catch (PhoneNumberRefusedException $e) {
            self::assertSame(PhoneNumberRefusedException::REASON_INVALID, $e->reason);
        }
    }

    public function testAllowedCountries(): void
    {
        $policy = new PhoneNumberPolicy(allowedCountries: ['es', 'PT']);
        $policy->assertAllowed(PhoneNumbers::example('ES', 'mobile'));
        $policy->assertAllowed(PhoneNumbers::example('PT', 'mobile'));

        try {
            $policy->assertAllowed(PhoneNumbers::example('FR', 'mobile'));
            self::fail('The number should be refused.');
        } catch (PhoneNumberRefusedException $e) {
            self::assertSame(PhoneNumberRefusedException::REASON_COUNTRY, $e->reason);
        }
    }

    public function testTheHostProviderOverridesTheAllowedCountries(): void
    {
        $settings = new class implements PhoneNumberPolicySettingsProviderInterface {
            /** @var list<string>|null */
            public ?array $countries = ['FR'];

            public function settings(): PhoneNumberPolicySettings
            {
                return new PhoneNumberPolicySettings($this->countries);
            }
        };
        $policy = new PhoneNumberPolicy(allowedCountries: ['ES'], settings: $settings);
        $policy->assertAllowed(PhoneNumbers::example('FR', 'mobile'));

        $settings->countries = null; // keeps the configuration
        $policy->assertAllowed(PhoneNumbers::example('ES', 'mobile'));

        $settings->countries = []; // every country
        $policy->assertAllowed(PhoneNumbers::example('DE', 'mobile'));

        $settings->countries = ['ES'];
        $this->expectException(PhoneNumberRefusedException::class);
        $policy->assertAllowed(PhoneNumbers::example('FR', 'mobile'));
    }

    public function testLibphonenumberIsRequired(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('giggsey/libphonenumber-for-php-lite');
        new PhoneNumberPolicy(utilClass: 'App\\Missing\\PhoneNumberUtil');
    }

    public function testCountryCodeValidation(): void
    {
        self::assertTrue(PhoneNumberPolicy::isCountryCode('es'));
        self::assertFalse(PhoneNumberPolicy::isCountryCode('ESP'));
        self::assertFalse(PhoneNumberPolicy::isCountryCode(34));
    }
}
