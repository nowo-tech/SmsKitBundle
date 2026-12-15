<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\Tests\Unit\AuthKit;

use DateTimeImmutable;
use Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationDeliveryException;
use Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationMessage;
use Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationPurpose;
use Nowo\SmsKitBundle\AuthKit\SmsPhoneVerificationNotifier;
use Nowo\SmsKitBundle\Delivery\SafeSender;
use Nowo\SmsKitBundle\Delivery\SyncSmsDelivery;
use Nowo\SmsKitBundle\Exception\PhoneNumberRefusedException;
use Nowo\SmsKitBundle\Policy\DailySendCap;
use Nowo\SmsKitBundle\Policy\PhoneNumberPolicy;
use Nowo\SmsKitBundle\Provider\SmsProviderRegistry;
use Nowo\SmsKitBundle\Sender\ConfiguredSmsSender;
use Nowo\SmsKitBundle\Settings\SmsConfigResolver;
use Nowo\SmsKitBundle\Settings\SmsConfigStatusInterface;
use Nowo\SmsKitBundle\Settings\SmsFallbacks;
use Nowo\SmsKitBundle\Tests\Support\FakeInstanceSettings;
use Nowo\SmsKitBundle\Tests\Support\PhoneNumbers;
use Nowo\SmsKitBundle\Tests\Support\RecordingLogger;
use Nowo\SmsKitBundle\Tests\Support\StubProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function json_encode;
use function str_contains;
use function substr;

final class SmsPhoneVerificationNotifierTest extends TestCase
{
    private const CODE = '482913';

    private StubProvider $provider;

    private RecordingLogger $logger;

    private function configStatus(string $provider = 'stub', bool $missing = false, bool $fails = false): SmsConfigStatusInterface
    {
        return new class($provider, $missing, $fails) implements SmsConfigStatusInterface {
            public function __construct(private readonly string $provider, private readonly bool $missing, private readonly bool $fails)
            {
            }

            public function isProviderUnset(): bool
            {
                return false;
            }

            public function provider(): string
            {
                if ($this->fails) {
                    throw new RuntimeException('settings store down');
                }

                return $this->provider;
            }

            public function missingFields(): array
            {
                return $this->missing ? ['sender'] : [];
            }

            public function hasMissingFields(): bool
            {
                return $this->missing;
            }
        };
    }

    private function notifier(?SmsConfigStatusInterface $status = null, bool $translator = true, bool $webOtpLine = true, int $cap = 0, ?PhoneNumberPolicy $policy = null): SmsPhoneVerificationNotifier
    {
        $this->provider = new StubProvider();
        $this->logger   = new RecordingLogger();
        $sender         = new ConfiguredSmsSender(new SmsProviderRegistry([$this->provider]), new SmsConfigResolver(new FakeInstanceSettings(['sms.provider' => 'stub']), new SmsFallbacks()));

        $trans = null;
        if ($translator) {
            $trans = new Translator('en');
            $trans->addLoader('array', new ArrayLoader());
            $trans->addResource('array', [SmsPhoneVerificationNotifier::BODY_KEY => 'Code %code% (%minutes% min)', SmsPhoneVerificationNotifier::STEP_UP_BODY_KEY => 'Approve %code%'], 'en', 'NowoSmsKitBundle');
            $trans->addResource('array', [SmsPhoneVerificationNotifier::BODY_KEY => 'Código %code% (%minutes% min)'], 'es', 'NowoSmsKitBundle');
        }

        return new SmsPhoneVerificationNotifier(
            new SyncSmsDelivery(new SafeSender($sender, $this->logger)),
            $status ?? $this->configStatus(),
            $policy ?? new PhoneNumberPolicy(PhoneNumbers::util()),
            new DailySendCap(new ArrayAdapter(), $cap),
            $trans,
            $this->logger,
            $webOtpLine,
        );
    }

    private function message(PhoneVerificationPurpose $purpose = PhoneVerificationPurpose::Verification, ?string $number = null, ?string $locale = null, ?string $domain = 'app.example.test'): PhoneVerificationMessage
    {
        return new PhoneVerificationMessage($purpose, $number ?? PhoneNumbers::example('ES', 'mobile'), self::CODE, '+34 ••• •• 00', new DateTimeImmutable('+600 seconds'), $locale, $domain);
    }

    public function testAvailability(): void
    {
        self::assertTrue($this->notifier()->isAvailable());
        self::assertTrue($this->notifier($this->configStatus('log'))->isAvailable());
        self::assertFalse($this->notifier($this->configStatus('null'))->isAvailable());
        self::assertFalse($this->notifier($this->configStatus(missing: true))->isAvailable());

        $notifier = $this->notifier($this->configStatus(fails: true));
        self::assertFalse($notifier->isAvailable());
        self::assertSame(RuntimeException::class, $this->logger->records[0]['context']['exception_class']);
    }

    public function testSendsTheVerificationCodeWithTheWebOtpLine(): void
    {
        $notifier = $this->notifier();
        $message  = $this->message();
        $notifier->send($message);

        self::assertCount(1, $this->provider->sent);
        self::assertSame($message->number(), $this->provider->sent[0]->to);
        self::assertSame("Code 482913 (10 min)\n\n@app.example.test #482913", $this->provider->sent[0]->body);
        $logged = (string) json_encode($this->logger->records);
        self::assertStringNotContainsString(self::CODE, $logged, 'never the code');
        self::assertStringNotContainsString(substr($message->number(), 3, -2), $logged, 'never the full number');
        self::assertStringContainsString('verification', $logged);
    }

    public function testStepUpTextAndRecipientLocale(): void
    {
        $notifier = $this->notifier();
        $notifier->send($this->message(PhoneVerificationPurpose::StepUp, domain: null));
        $notifier->send($this->message(locale: 'es', domain: 'Bad Host!'));

        self::assertSame('Approve 482913', $this->provider->sent[0]->body);
        self::assertSame('Código 482913 (10 min)', $this->provider->sent[1]->body, 'an invalid host gets no WebOTP line');
    }

    public function testWithoutTranslatorOrWebOtpLine(): void
    {
        $notifier = $this->notifier(translator: false, webOtpLine: false);
        $notifier->send($this->message());
        $notifier->send($this->message(PhoneVerificationPurpose::StepUp));

        self::assertSame('Your verification code is 482913. It expires in 10 minutes. Never share it.', $this->provider->sent[0]->body);
        self::assertStringStartsWith('Your code to approve a sign-in on another device is 482913.', $this->provider->sent[1]->body);
    }

    public function testARefusedNumberBecomesADeliveryExceptionAndNothingIsSent(): void
    {
        $notifier = $this->notifier();
        try {
            $notifier->send($this->message(number: PhoneNumbers::anyExample('premium_rate')));
            self::fail('The send should be refused.');
        } catch (PhoneVerificationDeliveryException $e) {
            self::assertInstanceOf(PhoneNumberRefusedException::class, $e->getPrevious());
            self::assertStringContainsString('type', $e->getMessage());
        }
        self::assertSame([], $this->provider->sent);
        self::assertSame('type', $this->logger->records[0]['context']['reason']);
        self::assertStringNotContainsString(self::CODE, (string) json_encode($this->logger->records));
    }

    public function testATrunkPrefixSpellingIsSentToTheCanonicalNumber(): void
    {
        // Audit ZKN-L-6: "+44 0 7…" reaches the same handset as "+44 7…": sent to (and counted as) the canonical form.
        $canonical = PhoneNumbers::example('GB', 'mobile');
        $notifier  = $this->notifier();
        $notifier->send($this->message(number: '+440' . substr($canonical, 3)));

        self::assertSame($canonical, $this->provider->sent[0]->to);
    }

    public function testAnOpenGuardIsLoggedLoudly(): void
    {
        // Audit ZKN-L-5: no allowed-country list and no cap: every send warns (kept for compatibility).
        $this->notifier()->send($this->message());
        self::assertSame(['warning'], array_values(array_unique(array_map(static fn (array $r): string => $r['level'], array_filter($this->logger->records, static fn (array $r): bool => str_contains($r['message'], 'anti-pumping'))))));

        foreach ([$this->notifier(cap: 100), $this->notifier(policy: new PhoneNumberPolicy(PhoneNumbers::util(), allowedCountries: ['ES']))] as $guarded) {
            $guarded->send($this->message());
            self::assertSame([], array_filter($this->logger->records, static fn (array $r): bool => str_contains($r['message'], 'anti-pumping')));
        }
    }

    public function testTheDailyCapRefusesFurtherCodes(): void
    {
        $notifier = $this->notifier(cap: 1);
        $notifier->send($this->message());

        $this->expectException(PhoneVerificationDeliveryException::class);
        $this->expectExceptionMessage('daily_cap');
        $notifier->send($this->message());
    }
}
