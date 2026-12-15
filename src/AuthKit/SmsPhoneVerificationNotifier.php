<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\AuthKit;

use Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationDeliveryException;
use Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationMessage;
use Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationNotifierInterface;
use Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationPurpose;
use Nowo\SmsKitBundle\Delivery\SmsDeliveryInterface;
use Nowo\SmsKitBundle\Exception\PhoneNumberRefusedException;
use Nowo\SmsKitBundle\Message\SmsMessage;
use Nowo\SmsKitBundle\NowoSmsKitBundle;
use Nowo\SmsKitBundle\Phone\E164;
use Nowo\SmsKitBundle\Policy\DailySendCap;
use Nowo\SmsKitBundle\Policy\PhoneNumberPolicy;
use Nowo\SmsKitBundle\Settings\SmsConfigStatusInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use function ceil;
use function max;
use function preg_match;
use function strtr;
use function time;

/**
 * AuthKit phone verification notifier (2.1.0): sends the AuthKit `phone_verification` code and the QR sign-in SMS
 * step-up code (`qr_login.approve_requires: sms_code`) by SMS. Implements AuthKit's
 * `PhoneVerificationNotifierInterface` (AuthKit 2.12+), aliased to it by
 * `nowo_sms_kit.auth_kit.phone_verification.enabled`.
 *
 * Before the code leaves the request, the number goes through the {@see PhoneNumberPolicy} (valid number, refused
 * types, allowed countries; the code goes to its canonical E.164 form) and the {@see DailySendCap}; with neither an
 * allowed-country list nor a cap in force, every send logs a warning; a refusal becomes AuthKit's
 * `PhoneVerificationDeliveryException` (AuthKit shows a generic error). The text comes from the `NowoSmsKitBundle`
 * translation domain in the recipient's locale and ends with the WebOTP / SMS Retriever origin-bound line
 * `@<host> #<code>` when AuthKit gives the host, so browsers can offer the code (autocomplete="one-time-code").
 *
 * Logs carry the masked number and the purpose only: never the code nor the message body. Stateless (worker safe).
 */
final readonly class SmsPhoneVerificationNotifier implements PhoneVerificationNotifierInterface
{
    /** Translation key of the verification SMS (`%code%`, `%minutes%`). */
    public const BODY_KEY = 'auth_kit.phone_verification.sms_body';

    /** Translation key of the QR sign-in step-up SMS (`%code%`, `%minutes%`). */
    public const STEP_UP_BODY_KEY = 'auth_kit.phone_verification.step_up_sms_body';

    /** Host names allowed in the WebOTP line (a lower-case DNS name, optional port). */
    private const DOMAIN_PATTERN = '/^(?=.{1,253}(:\d{1,5})?$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*(:\d{1,5})?$/D';

    /**
     * @param SmsDeliveryInterface $delivery deferred, sync or Messenger delivery
     * @param SmsConfigStatusInterface $status whether a provider is configured
     * @param PhoneNumberPolicy $policy number policy
     * @param DailySendCap $cap daily send cap
     * @param TranslatorInterface|null $translator translator of the SMS body
     * @param LoggerInterface $logger PSR-3 logger
     * @param bool $webOtpLine append the `@<host> #<code>` line when AuthKit gives the host
     */
    public function __construct(
        private SmsDeliveryInterface $delivery,
        private SmsConfigStatusInterface $status,
        private PhoneNumberPolicy $policy,
        private DailySendCap $cap,
        private ?TranslatorInterface $translator = null,
        private LoggerInterface $logger = new NullLogger(),
        private bool $webOtpLine = true,
    ) {
    }

    /**
     * True when an SMS provider other than `null` is active with its required settings.
     */
    public function isAvailable(): bool
    {
        try {
            return $this->status->provider() !== 'null' && !$this->status->hasMissingFields();
        } catch (Throwable $e) {
            $this->logger->warning('SMS configuration status unavailable; phone verification is off.', ['exception_class' => $e::class]);

            return false;
        }
    }

    /**
     * Checks the number against the policy and the daily cap, then hands the code to the delivery.
     *
     * @param PhoneVerificationMessage $message code, number, purpose, locale and host
     *
     * @throws PhoneVerificationDeliveryException when the number, the policy or the daily cap refuses the send
     */
    public function send(PhoneVerificationMessage $message): void
    {
        $context = ['to' => E164::mask($message->number()), 'purpose' => $message->purpose->value];
        try {
            // Sent to (and counted as) the canonical number: trunk-prefix spellings are one number.
            $to = $this->policy->assertAllowed($message->number());
            $this->cap->consume();
        } catch (PhoneNumberRefusedException $e) {
            $this->logger->notice('Phone verification SMS refused by the number policy.', $context + ['reason' => $e->reason]);

            throw new PhoneVerificationDeliveryException('The number policy refused the phone verification SMS (' . $e->reason . ').', 0, $e);
        }

        if ($this->policy->allowedCountries() === [] && $this->cap->cap() === 0) {
            // Audit ZKN-L-5: open anti-pumping guard (kept for compatibility), said loudly on every send.
            $this->logger->warning('Phone verification SMS sent without an anti-pumping limit: set nowo_sms_kit.auth_kit.phone_verification.allowed_countries or daily_cap (or a settings_provider).', $context);
        }
        $this->delivery->deliver(new SmsMessage($to, $this->body($message)));
        $this->logger->info('Phone verification SMS handed to the delivery.', $context);
    }

    private function body(PhoneVerificationMessage $message): string
    {
        $params = [
            '%code%'    => $message->code(),
            '%minutes%' => (string) max(1, (int) ceil(($message->expiresAt->getTimestamp() - time()) / 60)),
        ];
        $key      = $message->purpose === PhoneVerificationPurpose::StepUp ? self::STEP_UP_BODY_KEY : self::BODY_KEY;
        $fallback = $message->purpose === PhoneVerificationPurpose::StepUp
            ? 'Your code to approve a sign-in on another device is %code%. If you did not try to sign in, ignore this message.'
            : 'Your verification code is %code%. It expires in %minutes% minutes. Never share it.';
        $body = $this->translator?->trans($key, $params, NowoSmsKitBundle::TRANSLATION_DOMAIN, $message->locale) ?? strtr($fallback, $params);

        $domain = $message->domain;
        if ($this->webOtpLine && $domain !== null && preg_match(self::DOMAIN_PATTERN, $domain) === 1) {
            $body .= "\n\n@" . $domain . ' #' . $message->code();
        }

        return $body;
    }
}
