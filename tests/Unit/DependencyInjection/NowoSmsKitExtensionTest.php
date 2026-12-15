<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\Tests\Unit\DependencyInjection;

use LogicException;
use Nowo\AuthKitBundle\PasswordReset\PasswordResetNotifierInterface;
use Nowo\AuthKitBundle\PhoneVerification\PhoneNumberCanonicalizerInterface;
use Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationNotifierInterface;
use Nowo\InstanceSettingsBundle\DependencyInjection\NowoInstanceSettingsExtension;
use Nowo\InstanceSettingsBundle\Event\SettingsChangedEvent;
use Nowo\InstanceSettingsBundle\NowoInstanceSettingsBundle;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Nowo\SmsKitBundle\AuthKit\LibPhoneNumberCanonicalizer;
use Nowo\SmsKitBundle\AuthKit\PhoneNumberResolverInterface;
use Nowo\SmsKitBundle\AuthKit\PropertyPhoneNumberResolver;
use Nowo\SmsKitBundle\AuthKit\SmsPasswordResetNotifier;
use Nowo\SmsKitBundle\AuthKit\SmsPhoneVerificationNotifier;
use Nowo\SmsKitBundle\Command\SendSmsCommand;
use Nowo\SmsKitBundle\Controller\SendTestSmsController;
use Nowo\SmsKitBundle\Delivery\DeferredSmsDelivery;
use Nowo\SmsKitBundle\Delivery\MessengerSmsDelivery;
use Nowo\SmsKitBundle\Delivery\SendSmsMessage;
use Nowo\SmsKitBundle\Delivery\SendSmsMessageHandler;
use Nowo\SmsKitBundle\Delivery\SyncSmsDelivery;
use Nowo\SmsKitBundle\DependencyInjection\NowoSmsKitExtension;
use Nowo\SmsKitBundle\Http\HttpPolicy;
use Nowo\SmsKitBundle\NowoSmsKitBundle;
use Nowo\SmsKitBundle\Policy\DailySendCap;
use Nowo\SmsKitBundle\Policy\DestinationPolicy;
use Nowo\SmsKitBundle\Policy\PhoneNumberPolicy;
use Nowo\SmsKitBundle\Provider\LogSmsProvider;
use Nowo\SmsKitBundle\Provider\NullSmsProvider;
use Nowo\SmsKitBundle\Provider\SmsBridgeProvider;
use Nowo\SmsKitBundle\Provider\SmsProviderInterface;
use Nowo\SmsKitBundle\Provider\TwilioProvider;
use Nowo\SmsKitBundle\Routing\SmsKitRouteLoader;
use Nowo\SmsKitBundle\Sender\ConfiguredSmsSender;
use Nowo\SmsKitBundle\Sender\SmsSenderInterface;
use Nowo\SmsKitBundle\Settings\FallbackSmsConfigProvider;
use Nowo\SmsKitBundle\Settings\SmsConfigProviderInterface;
use Nowo\SmsKitBundle\Settings\SmsConfigResolver;
use Nowo\SmsKitBundle\Settings\SmsConfigStatus;
use Nowo\SmsKitBundle\Settings\SmsConfigStatusInterface;
use Nowo\SmsKitBundle\Settings\SmsFallbacks;
use Nowo\SmsKitBundle\Settings\SmsSettingsSection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;

final class NowoSmsKitExtensionTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config = [], ?NowoSmsKitExtension $extension = null, bool $instanceSettings = true): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', $instanceSettings ? ['NowoInstanceSettingsBundle' => NowoInstanceSettingsBundle::class] : []);
        ($extension ?? new NowoSmsKitExtension())->load([$config], $container);

        return $container;
    }

    public function testRegistersTheDefaultServices(): void
    {
        $container = $this->load();

        self::assertSame('nowo_sms_kit', (new NowoSmsKitExtension())->getAlias());
        foreach ([NullSmsProvider::class => 100, LogSmsProvider::class => 90, TwilioProvider::class => 80, SmsBridgeProvider::class => 70] as $id => $priority) {
            self::assertSame([['priority' => $priority]], $container->getDefinition($id)->getTag(NowoSmsKitBundle::PROVIDER_TAG));
        }
        self::assertTrue($container->getAlias(SmsSenderInterface::class)->isPublic());
        self::assertSame(ConfiguredSmsSender::class, (string) $container->getAlias(SmsSenderInterface::class));
        self::assertTrue($container->getDefinition(SmsSettingsSection::class)->hasTag(NowoInstanceSettingsBundle::SECTION_TAG));
        self::assertTrue($container->getDefinition(SmsSettingsSection::class)->getArgument(3));
        self::assertSame([['command' => 'nowo:sms:send']], $container->getDefinition(SendSmsCommand::class)->getTag('console.command'));
        self::assertTrue($container->getDefinition(SmsConfigResolver::class)->hasTag('kernel.reset'));
        self::assertSame(
            [
                ['event' => SettingsChangedEvent::class, 'method' => 'onSettingsChanged'],
                ['event' => WorkerMessageReceivedEvent::class, 'method' => 'reset'],
                ['event' => 'console.command', 'method' => 'reset'],
                ['event' => 'console.terminate', 'method' => 'reset'],
            ],
            $container->getDefinition(SmsConfigResolver::class)->getTag('kernel.event_listener'),
        );
        self::assertTrue($container->getDefinition(SmsKitRouteLoader::class)->hasTag('routing.loader'));
        self::assertTrue($container->hasDefinition(NowoSmsKitExtension::TEST_RATE_LIMITER));
        self::assertFalse($container->getDefinition(SendTestSmsController::class)->isAutoconfigured());
        self::assertTrue($container->getDefinition(SendTestSmsController::class)->hasTag('controller.service_arguments'));
        self::assertSame([5.0, 15.0, false, true, true, 65536], $container->getDefinition(HttpPolicy::class)->getArguments());
        self::assertSame([[], DestinationPolicy::DEFAULT_DENIED_PREFIXES, null, null], $container->getDefinition(DestinationPolicy::class)->getArguments());
        self::assertSame('null', $container->getDefinition(SmsFallbacks::class)->getArgument(0));
        self::assertTrue($container->getParameter('nowo_sms_kit.test_action.enabled'));
        self::assertSame('/admin/settings/sms/test', $container->getParameter('nowo_sms_kit.test_action.path'));
        self::assertArrayHasKey(SmsProviderInterface::class, $container->getAutoconfiguredInstanceof());
        self::assertFalse($container->hasDefinition(SmsPasswordResetNotifier::class));
    }

    public function testTheConfigurationSourceIsAPort(): void
    {
        $default = $this->load();
        self::assertSame(SmsConfigResolver::class, (string) $default->getAlias(SmsConfigProviderInterface::class));
        self::assertSame(SmsConfigProviderInterface::class, (string) $default->getDefinition(ConfiguredSmsSender::class)->getArgument(1));
        self::assertSame(SmsConfigProviderInterface::class, (string) $default->getDefinition(SendTestSmsController::class)->getArgument(3));
        self::assertSame(InstanceSettingsInterface::class, (string) $default->getDefinition(SmsConfigStatus::class)->getArgument(2));
        self::assertTrue($default->hasDefinition(FallbackSmsConfigProvider::class));

        $custom = $this->load(['config_provider' => FallbackSmsConfigProvider::class]);
        self::assertSame(FallbackSmsConfigProvider::class, (string) $custom->getAlias(SmsConfigProviderInterface::class));
        self::assertSame(SmsConfigProviderInterface::class, (string) $custom->getDefinition(SmsConfigStatus::class)->getArgument(0));
        self::assertNull($custom->getDefinition(SmsConfigStatus::class)->getArgument(2));
    }

    public function testWithoutInstanceSettingsTheBundleConfigurationIsTheSource(): void
    {
        $container = $this->load(['default_provider' => 'log'], instanceSettings: false);

        self::assertFalse($container->getParameter(NowoSmsKitExtension::INSTANCE_SETTINGS_PARAMETER));
        self::assertSame(FallbackSmsConfigProvider::class, (string) $container->getAlias(SmsConfigProviderInterface::class));
        self::assertFalse($container->hasDefinition(SmsConfigResolver::class));
        self::assertFalse($container->hasDefinition(SmsSettingsSection::class));
        self::assertNull($container->getDefinition(SmsConfigStatus::class)->getArgument(2));
        self::assertSame(SmsConfigStatus::class, (string) $container->getAlias(SmsConfigStatusInterface::class));
        self::assertFalse($container->getParameter('nowo_sms_kit.test_action.enabled'));
        self::assertFalse($container->hasDefinition(SendTestSmsController::class));
        self::assertFalse($container->getDefinition(SmsKitRouteLoader::class)->getArgument(0));

        $host = $this->load(['config_provider' => 'app.sms_config'], instanceSettings: false);
        self::assertSame('app.sms_config', (string) $host->getAlias(SmsConfigProviderInterface::class));

        $extensionOnly = new ContainerBuilder();
        $extensionOnly->registerExtension(new NowoInstanceSettingsExtension());
        (new NowoSmsKitExtension())->load([[]], $extensionOnly);
        self::assertTrue($extensionOnly->getParameter(NowoSmsKitExtension::INSTANCE_SETTINGS_PARAMETER));
    }

    public function testWithoutInstanceSettingsAnUnsetProviderSourceFailsTheBuild(): void
    {
        foreach ([[], ['sender' => 'Acme'], ['config_provider' => '']] as $config) {
            try {
                $this->load($config, instanceSettings: false);
                self::fail('Expected a LogicException.');
            } catch (LogicException $e) {
                self::assertStringContainsString('composer require nowo-tech/instance-settings-bundle', $e->getMessage());
                self::assertStringContainsString('nowo_sms_kit.default_provider', $e->getMessage());
                self::assertStringContainsString('"To 2.0.0"', $e->getMessage());
            }
        }

        // Several blocks without a provider source (an empty `nowo_sms_kit:` block plus `when@prod` values) do not count.
        $this->expectException(LogicException::class);
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', []);
        (new NowoSmsKitExtension())->load([[], ['sender' => 'Acme']], $container);
    }

    public function testWithoutInstanceSettingsAnExplicitProviderSourceIsAccepted(): void
    {
        foreach ([['default_provider' => 'null'], ['default_provider' => ''], ['default_provider' => '%env(SMS_PROVIDER)%'], ['config_provider' => 'app.sms_config']] as $config) {
            $container = new ContainerBuilder();
            $container->setParameter('kernel.bundles', []);
            (new NowoSmsKitExtension())->load([[], $config], $container);
            self::assertFalse($container->getParameter(NowoSmsKitExtension::INSTANCE_SETTINGS_PARAMETER));
        }
        // With Instance Settings the "sms" page is the source: nothing to configure.
        self::assertTrue($this->load()->getParameter(NowoSmsKitExtension::INSTANCE_SETTINGS_PARAMETER));
    }

    public function testOptionalProvidersAndTestActionCanBeDisabled(): void
    {
        $container = $this->load([
            'providers'   => ['log' => ['enabled' => false], 'twilio' => ['enabled' => false], 'sms_bridge' => ['enabled' => false]],
            'test_action' => ['enabled' => false],
        ]);

        self::assertTrue($container->hasDefinition(NullSmsProvider::class));
        self::assertFalse($container->hasDefinition(LogSmsProvider::class));
        self::assertFalse($container->hasDefinition(TwilioProvider::class));
        self::assertFalse($container->hasDefinition(SmsBridgeProvider::class));
        self::assertFalse($container->hasDefinition(SendTestSmsController::class));
        self::assertFalse($container->hasDefinition(NowoSmsKitExtension::TEST_RATE_LIMITER));
        self::assertFalse($container->getDefinition(SmsKitRouteLoader::class)->getArgument(0));
        self::assertFalse($container->getDefinition(SmsSettingsSection::class)->getArgument(3));
    }

    public function testAuthKitAdapterDecoratesTheNotifier(): void
    {
        $container = $this->load(['auth_kit' => ['password_reset' => ['enabled' => true, 'phone_property' => 'mobile']]]);

        $definition = $container->getDefinition(SmsPasswordResetNotifier::class);
        self::assertSame([PasswordResetNotifierInterface::class, null, 0], $definition->getDecoratedService());
        self::assertSame('.inner', (string) $definition->getArgument(0));
        self::assertSame(DeferredSmsDelivery::class, (string) $definition->getArgument(1));
        self::assertTrue($container->getDefinition(DeferredSmsDelivery::class)->hasTag('kernel.reset'));
        self::assertSame(
            [
                ['event' => 'kernel.terminate', 'method' => 'flush'],
                ['event' => 'console.terminate', 'method' => 'flush'],
                ['event' => WorkerMessageHandledEvent::class, 'method' => 'flush'],
                ['event' => WorkerMessageFailedEvent::class, 'method' => 'discard'],
            ],
            $container->getDefinition(DeferredSmsDelivery::class)->getTag('kernel.event_listener'),
        );
        self::assertSame(PropertyPhoneNumberResolver::class, (string) $container->getAlias(PhoneNumberResolverInterface::class));
        self::assertSame('mobile', $container->getDefinition(PropertyPhoneNumberResolver::class)->getArgument(0));
    }

    public function testAuthKitAdapterWithACustomPhoneResolver(): void
    {
        $container = $this->load(['auth_kit' => ['password_reset' => ['enabled' => true, 'phone_resolver' => 'app.phone_resolver']]]);

        self::assertSame('app.phone_resolver', (string) $container->getAlias(PhoneNumberResolverInterface::class));
    }

    public function testAuthKitAdapterNeedsAuthKit(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('requires nowo-tech/auth-kit-bundle');
        $this->load(['auth_kit' => ['password_reset' => ['enabled' => true]]], new NowoSmsKitExtension('App\\Missing\\NotifierInterface'));
    }

    public function testAuthKitDeliveryVariants(): void
    {
        $sync = self::load(['auth_kit' => ['password_reset' => ['enabled' => true, 'delivery' => 'sync']]]);
        self::assertSame(SyncSmsDelivery::class, (string) $sync->getDefinition(SmsPasswordResetNotifier::class)->getArgument(1));

        $messenger = self::load(['auth_kit' => ['password_reset' => ['enabled' => true, 'delivery' => 'messenger']]]);
        self::assertSame(MessengerSmsDelivery::class, (string) $messenger->getDefinition(SmsPasswordResetNotifier::class)->getArgument(1));
        self::assertSame([['handles' => SendSmsMessage::class]], $messenger->getDefinition(SendSmsMessageHandler::class)->getTag('messenger.message_handler'));
        self::assertCount(1, $messenger->getDefinition(SendSmsMessageHandler::class)->getArguments(), 'failures are swallowed by default');

        $rethrow = self::load(['auth_kit' => ['password_reset' => ['enabled' => true, 'delivery' => 'messenger', 'messenger_failures' => 'rethrow']]]);
        self::assertSame(SmsSenderInterface::class, (string) $rethrow->getDefinition(SendSmsMessageHandler::class)->getArgument(1));
    }

    public function testMessengerDeliveryNeedsMessenger(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('requires symfony/messenger');
        self::load(['auth_kit' => ['password_reset' => ['enabled' => true, 'delivery' => 'messenger']]], new NowoSmsKitExtension(messageBusInterface: 'App\\Missing\\BusInterface'));
    }

    public function testDestinationBudgets(): void
    {
        $container = self::load(['destinations' => ['allowed_country_codes' => ['34'], 'rate_limit' => ['per_destination' => ['limit' => 3, 'interval' => '1 hour'], 'global' => ['enabled' => true]]]]);
        $arguments = $container->getDefinition(DestinationPolicy::class)->getArguments();

        self::assertSame(['34'], $arguments[0]);
        self::assertSame('nowo_sms_kit.destinations.per_destination_limiter', (string) $arguments[2]);
        self::assertSame('nowo_sms_kit.destinations.global_limiter', (string) $arguments[3]);
        self::assertSame(3, $container->getDefinition('nowo_sms_kit.destinations.per_destination_limiter')->getArgument(0)['limit']);
    }

    public function testPhoneVerificationNotifierIsOptIn(): void
    {
        $container = self::load();
        self::assertFalse($container->hasDefinition(SmsPhoneVerificationNotifier::class));
        self::assertFalse($container->hasAlias(PhoneVerificationNotifierInterface::class));
    }

    public function testPhoneVerificationNotifierIsAliasedToTheAuthKitPort(): void
    {
        $container = self::load(['auth_kit' => ['phone_verification' => [
            'enabled'                 => true,
            'allowed_countries'       => ['es', 'PT'],
            'refused_types'           => ['premium_rate', 'toll_free'],
            'daily_cap'               => 500,
            'daily_cap_alert_percent' => 90,
            'settings_provider'       => 'app.sms_policy_settings',
            'web_otp_line'            => false,
        ]]]);

        self::assertSame(SmsPhoneVerificationNotifier::class, (string) $container->getAlias(PhoneVerificationNotifierInterface::class));
        self::assertSame(LibPhoneNumberCanonicalizer::class, (string) $container->getAlias(PhoneNumberCanonicalizerInterface::class));
        $notifier = $container->getDefinition(SmsPhoneVerificationNotifier::class);
        self::assertSame(DeferredSmsDelivery::class, (string) $notifier->getArgument(0));
        self::assertSame(SmsConfigStatusInterface::class, (string) $notifier->getArgument(1));
        self::assertFalse($notifier->getArgument(6));

        $policy = $container->getDefinition(PhoneNumberPolicy::class)->getArguments();
        self::assertSame(PhoneNumberPolicy::UTIL_CLASS, (string) $policy[0]);
        self::assertSame(['getInstance'], [$container->getDefinition(PhoneNumberPolicy::UTIL_CLASS)->getFactory()[1] ?? null]);
        self::assertSame(['premium_rate', 'toll_free'], $policy[1]);
        self::assertSame(['ES', 'PT'], $policy[2]);
        self::assertSame('app.sms_policy_settings', (string) $policy[3]);

        $cap = $container->getDefinition(DailySendCap::class)->getArguments();
        self::assertSame('cache.app', (string) $cap[0]);
        self::assertSame([500, 90], [$cap[1], $cap[2]]);
        self::assertSame('lock.factory', (string) $cap[5]);
    }

    public function testPhoneVerificationReusesThePasswordResetDelivery(): void
    {
        $container = self::load(['auth_kit' => [
            'password_reset'     => ['enabled' => true, 'delivery' => 'messenger', 'messenger_failures' => 'rethrow'],
            'phone_verification' => ['enabled' => true, 'delivery' => 'messenger'],
        ]]);

        self::assertSame(MessengerSmsDelivery::class, (string) $container->getDefinition(SmsPhoneVerificationNotifier::class)->getArgument(0));
        self::assertCount(2, $container->getDefinition(SendSmsMessageHandler::class)->getArguments(), 'the password-reset handler (rethrow) is kept');

        $sync = self::load(['auth_kit' => ['phone_verification' => ['enabled' => true, 'delivery' => 'sync']]]);
        self::assertSame(SyncSmsDelivery::class, (string) $sync->getDefinition(SmsPhoneVerificationNotifier::class)->getArgument(0));
        self::assertNull($sync->getDefinition(PhoneNumberPolicy::class)->getArgument(3));
    }

    public function testPhoneVerificationNeedsAuthKitTwoTwelve(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('nowo-tech/auth-kit-bundle 2.12');
        self::load(['auth_kit' => ['phone_verification' => ['enabled' => true]]], new NowoSmsKitExtension(phoneVerificationNotifierInterface: 'App\\Missing\\PhoneVerificationNotifierInterface'));
    }

    public function testPhoneVerificationNeedsLibphonenumber(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('giggsey/libphonenumber-for-php-lite');
        self::load(['auth_kit' => ['phone_verification' => ['enabled' => true]]], new NowoSmsKitExtension(phoneNumberUtilClass: 'App\\Missing\\PhoneNumberUtil'));
    }

    public function testPhoneVerificationSwitchesMustBeLiteralBooleans(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('auth_kit.phone_verification.enabled');
        self::load(['auth_kit' => ['phone_verification' => ['enabled' => '%env(bool:SMS_PHONE_VERIFICATION)%']]]);
    }
}
