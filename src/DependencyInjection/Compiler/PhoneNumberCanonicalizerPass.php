<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\DependencyInjection\Compiler;

use Nowo\SmsKitBundle\AuthKit\LibPhoneNumberCanonicalizer;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Binds AuthKit's phone verification services to SmsKit's number canonicalizer by service id instead of leaving the
 * choice to type-based autowiring of the port alias (ZKN-v-4): the per-number limit and the code binding of AuthKit
 * must use the canonical E.164 number SmsKit sends to, whatever the alias resolution order.
 */
final class PhoneNumberCanonicalizerPass implements CompilerPassInterface
{
    /** AuthKit services that take a `$canonicalizer` argument. */
    private const AUTH_KIT_SERVICES = [
        'Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationRecorder',
        'Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationManager',
    ];

    /**
     * Sets `$canonicalizer` on the AuthKit services that are registered, when SmsKit registered its canonicalizer.
     *
     * @param ContainerBuilder $container container being compiled
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(LibPhoneNumberCanonicalizer::class)) {
            return;
        }

        foreach (self::AUTH_KIT_SERVICES as $id) {
            if ($container->hasDefinition($id)) {
                $container->getDefinition($id)->setArgument('$canonicalizer', new Reference(LibPhoneNumberCanonicalizer::class));
            }
        }
    }
}
