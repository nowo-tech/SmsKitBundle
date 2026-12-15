<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\Tests\Integration\Ddd;

use DateTimeImmutable;
use Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationDeliveryException;
use Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationMessage;
use Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationNotifierInterface;
use Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationPurpose;
use Nowo\SmsKitBundle\AuthKit\SmsPhoneVerificationNotifier;
use Nowo\SmsKitBundle\Event\DailySendCapEvent;
use Nowo\SmsKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\SmsKitBundle\Tests\Support\PhoneNumbers;
use Nowo\SmsKitBundle\Tests\Support\RecordingLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function json_encode;

/**
 * 2.1.0: the AuthKit phone verification notifier wired in a real kernel without Instance Settings nor Doctrine, used
 * by successive sends of one kept-alive kernel (FrankenPHP worker mode, kernel reset off): the daily cap counter lives
 * in the cache pool, never in a service.
 */
final class PhoneVerificationNotifierKernelTest extends KernelTestCase
{
    public function testTheAuthKitPortIsServedBySmsKit(): void
    {
        $kernel = $this->bootKernel(
            ['default_provider' => 'log', 'auth_kit' => ['phone_verification' => ['enabled' => true, 'delivery' => 'sync', 'daily_cap' => 2, 'daily_cap_alert_percent' => 50, 'allowed_countries' => ['ES']]]],
            routes: static function (RoutingConfigurator $routes): void {
                $routes->import('.', 'nowo_sms_kit');
            },
            without: ['instance_settings', 'doctrine'],
        );
        $container = $this->container($kernel);
        $notifier  = $container->get(PhoneVerificationNotifierInterface::class);
        self::assertInstanceOf(SmsPhoneVerificationNotifier::class, $notifier);
        self::assertTrue($notifier->isAvailable());

        $events     = [];
        $dispatcher = $container->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(DailySendCapEvent::class, static function (DailySendCapEvent $event) use (&$events): void {
            $events[] = $event->kind;
        });

        $number = PhoneNumbers::example('ES', 'mobile');
        for ($i = 0; $i < 2; ++$i) {
            $notifier->send(new PhoneVerificationMessage(PhoneVerificationPurpose::Verification, $number, '123456', '+34 ••• •• 00', new DateTimeImmutable('+10 minutes'), 'en', 'localhost'));
        }
        self::assertSame([DailySendCapEvent::THRESHOLD, DailySendCapEvent::REACHED], $events);

        try {
            $notifier->send(new PhoneVerificationMessage(PhoneVerificationPurpose::StepUp, $number, '654321', '+34 ••• •• 00', new DateTimeImmutable('+1 minute')));
            self::fail('The daily cap should refuse the third code.');
        } catch (PhoneVerificationDeliveryException) {
        }

        $this->expectException(PhoneVerificationDeliveryException::class);
        try {
            $notifier->send(new PhoneVerificationMessage(PhoneVerificationPurpose::Verification, PhoneNumbers::example('FR', 'mobile'), '123456', '+33 ••• •• 00', new DateTimeImmutable('+10 minutes')));
        } finally {
            $logger = $container->get('logger');
            self::assertInstanceOf(RecordingLogger::class, $logger);
            $logged = (string) json_encode($logger->records);
            self::assertStringNotContainsString('123456', $logged);
            self::assertStringNotContainsString('654321', $logged);
        }
    }
}
