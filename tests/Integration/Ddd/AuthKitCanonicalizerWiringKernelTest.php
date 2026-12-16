<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\Tests\Integration\Ddd;

use Nowo\AuthKitBundle\PhoneVerification\PhoneNumberCanonicalizerInterface;
use Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationManager;
use Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationNotifierInterface;
use Nowo\SmsKitBundle\AuthKit\LibPhoneNumberCanonicalizer;
use Nowo\SmsKitBundle\AuthKit\SmsPhoneVerificationNotifier;
use Nowo\SmsKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Psr\Clock\ClockInterface;
use ReflectionProperty;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * ZKN-v-4: with SmsKitBundle and AuthKitBundle both registered, AuthKit's phone verification services are built
 * with SmsKit's canonicalizer (bound by service id), and SmsKit serves the notifier port.
 */
final class AuthKitCanonicalizerWiringKernelTest extends KernelTestCase
{
    public function testAuthKitPhoneVerificationReceivesTheSmsKitCanonicalizer(): void
    {
        $kernel = $this->bootKernel(
            ['default_provider' => 'log', 'auth_kit' => ['phone_verification' => ['enabled' => true, 'delivery' => 'sync']]],
            routes: static function (RoutingConfigurator $routes): void {
                $routes->import('.', 'nowo_sms_kit');
            },
            without: ['instance_settings'],
            extra: static function ($container): void {
                $container->extension('framework', ['lock' => 'flock']);
                $container->services()->set('clock', NativeClock::class);
                $container->services()->alias(ClockInterface::class, 'clock');
                $container->extension('nowo_auth_kit', [
                    'profiles' => ['default' => [
                        'user_class'         => 'Symfony\Component\Security\Core\User\InMemoryUser',
                        'phone_verification' => ['enabled' => true],
                    ]],
                ]);
            },
            withAuthKit: true,
        );
        $container = $this->container($kernel);

        self::assertInstanceOf(SmsPhoneVerificationNotifier::class, $container->get(PhoneVerificationNotifierInterface::class));
        $canonicalizer = $container->get(PhoneNumberCanonicalizerInterface::class);
        self::assertInstanceOf(LibPhoneNumberCanonicalizer::class, $canonicalizer);

        $manager = $container->get(PhoneVerificationManager::class);
        self::assertInstanceOf(PhoneVerificationManager::class, $manager);
        self::assertSame($canonicalizer, (new ReflectionProperty($manager, 'canonicalizer'))->getValue($manager));
    }
}
