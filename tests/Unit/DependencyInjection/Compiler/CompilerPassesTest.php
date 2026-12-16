<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\Tests\Unit\DependencyInjection\Compiler;

use LogicException;
use Nowo\InstanceSettingsBundle\Security\InstanceSettingsAccessCheckerInterface;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuard;
use Nowo\SmsKitBundle\AuthKit\LibPhoneNumberCanonicalizer;
use Nowo\SmsKitBundle\Controller\SendTestSmsController;
use Nowo\SmsKitBundle\DependencyInjection\Compiler\OutboundUrlGuardPass;
use Nowo\SmsKitBundle\DependencyInjection\Compiler\PhoneNumberCanonicalizerPass;
use Nowo\SmsKitBundle\DependencyInjection\Compiler\TestActionPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

final class CompilerPassesTest extends TestCase
{
    private function container(bool $controller = true, bool $tokenManager = true, bool $formCsrf = true, ?bool $csrfEnabled = null, bool $checker = true): ContainerBuilder
    {
        $container = new ContainerBuilder();
        if ($controller) {
            $container->setDefinition(SendTestSmsController::class, new Definition(SendTestSmsController::class));
        }
        if ($tokenManager) {
            $container->setDefinition('security.csrf.token_manager', new Definition('stdClass'));
        }
        if ($formCsrf) {
            $container->setDefinition('form.type_extension.csrf', new Definition('stdClass'));
        }
        if ($csrfEnabled !== null) {
            $container->setParameter('form.type_extension.csrf.enabled', $csrfEnabled);
        }
        if ($checker) {
            $container->setDefinition(InstanceSettingsAccessCheckerInterface::class, new Definition('stdClass'));
        }

        return $container;
    }

    public function testTestActionPassAcceptsAProtectedSetup(): void
    {
        (new TestActionPass())->process($this->container(csrfEnabled: true));
        (new TestActionPass())->process($this->container(false, false, false, false, false));
        $this->addToAssertionCount(1);
    }

    public function testTestActionPassFailsClosedWithoutCsrf(): void
    {
        foreach ([$this->container(tokenManager: false), $this->container(formCsrf: false), $this->container(csrfEnabled: false)] as $container) {
            try {
                (new TestActionPass())->process($container);
                self::fail('Expected a CSRF failure.');
            } catch (LogicException $e) {
                self::assertStringContainsString('requires CSRF protection', $e->getMessage());
            }
        }
    }

    public function testOutboundUrlGuardFallback(): void
    {
        $container = new ContainerBuilder();
        (new OutboundUrlGuardPass())->process($container);
        self::assertSame(OutboundUrlGuard::class, $container->getDefinition(OutboundUrlGuard::class)->getClass());

        $existing = new Definition(OutboundUrlGuard::class, [true]);
        $container->setDefinition(OutboundUrlGuard::class, $existing);
        (new OutboundUrlGuardPass())->process($container);
        self::assertSame($existing, $container->getDefinition(OutboundUrlGuard::class));
    }

    public function testCanonicalizerIsBoundExplicitlyOnTheAuthKitServices(): void
    {
        $recorder = 'Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationRecorder';
        $manager  = 'Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationManager';

        // Without SmsKit's canonicalizer (phone_verification disabled) AuthKit's definitions stay untouched.
        $container = new ContainerBuilder();
        $container->setDefinition($recorder, new Definition('stdClass'));
        (new PhoneNumberCanonicalizerPass())->process($container);
        self::assertSame([], $container->getDefinition($recorder)->getArguments());

        // With it, only the AuthKit services that exist get the argument (the manager is absent here).
        $container->setDefinition(LibPhoneNumberCanonicalizer::class, new Definition(LibPhoneNumberCanonicalizer::class));
        (new PhoneNumberCanonicalizerPass())->process($container);
        $argument = $container->getDefinition($recorder)->getArgument('$canonicalizer');
        self::assertInstanceOf(Reference::class, $argument);
        self::assertSame(LibPhoneNumberCanonicalizer::class, (string) $argument);
        self::assertFalse($container->hasDefinition($manager));

        $container->setDefinition($manager, new Definition('stdClass'));
        (new PhoneNumberCanonicalizerPass())->process($container);
        self::assertSame(LibPhoneNumberCanonicalizer::class, (string) $container->getDefinition($manager)->getArgument('$canonicalizer'));
    }
}
