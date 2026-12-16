<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\DependencyInjection;

use LogicException;
use Nowo\AuthKitBundle\PasswordReset\PasswordResetNotifierInterface;
use Nowo\AuthKitBundle\PhoneVerification\PhoneNumberCanonicalizerInterface;
use Nowo\AuthKitBundle\PhoneVerification\PhoneVerificationNotifierInterface;
use Nowo\FormKitBundle\Form\CsrfOnlyFormFactory;
use Nowo\InstanceSettingsBundle\Event\SettingsChangedEvent;
use Nowo\InstanceSettingsBundle\NowoInstanceSettingsBundle;
use Nowo\InstanceSettingsBundle\Security\InstanceSettingsAccessCheckerInterface;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuard;
use Nowo\SmsKitBundle\AuthKit\LibPhoneNumberCanonicalizer;
use Nowo\SmsKitBundle\AuthKit\PhoneNumberResolverInterface;
use Nowo\SmsKitBundle\AuthKit\PropertyPhoneNumberResolver;
use Nowo\SmsKitBundle\AuthKit\SmsPasswordResetNotifier;
use Nowo\SmsKitBundle\AuthKit\SmsPhoneVerificationNotifier;
use Nowo\SmsKitBundle\Command\SendSmsCommand;
use Nowo\SmsKitBundle\Controller\SendTestSmsController;
use Nowo\SmsKitBundle\Delivery\DeferredSmsDelivery;
use Nowo\SmsKitBundle\Delivery\MessengerSmsDelivery;
use Nowo\SmsKitBundle\Delivery\SafeSender;
use Nowo\SmsKitBundle\Delivery\SendSmsMessage;
use Nowo\SmsKitBundle\Delivery\SendSmsMessageHandler;
use Nowo\SmsKitBundle\Delivery\SyncSmsDelivery;
use Nowo\SmsKitBundle\Http\HttpPolicy;
use Nowo\SmsKitBundle\Http\ProviderHttpClient;
use Nowo\SmsKitBundle\NowoSmsKitBundle;
use Nowo\SmsKitBundle\Policy\DailySendCap;
use Nowo\SmsKitBundle\Policy\DestinationPolicy;
use Nowo\SmsKitBundle\Policy\PhoneNumberPolicy;
use Nowo\SmsKitBundle\Provider\LogSmsProvider;
use Nowo\SmsKitBundle\Provider\NullSmsProvider;
use Nowo\SmsKitBundle\Provider\SmsBridgeProvider;
use Nowo\SmsKitBundle\Provider\SmsProviderInterface;
use Nowo\SmsKitBundle\Provider\SmsProviderRegistry;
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
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

use function array_key_exists;
use function array_map;
use function array_values;
use function class_exists;
use function interface_exists;
use function is_array;
use function is_bool;
use function is_string;
use function sprintf;
use function strtoupper;

/**
 * Loads `nowo_sms_kit`: providers and their registry, the guarded HTTP client, the configuration resolver, the sender,
 * the `sms` settings section, the CLI, and (when enabled) the send-test action and the AuthKit adapter.
 *
 * 1.5 (architecture bar rule 8): Instance Settings is optional. Without NowoInstanceSettingsBundle the settings
 * resolver, the `sms` section and the send-test action (it lives on that settings page) are not registered, and the
 * configuration comes from `config_provider` (a host service) or, by default, from the bundle configuration
 * ({@see FallbackSmsConfigProvider}). No Doctrine is needed then.
 */
final class NowoSmsKitExtension extends Extension
{
    /** Service id of the rate limiter factory of the send-test action. */
    public const TEST_RATE_LIMITER = 'nowo_sms_kit.send_test.rate_limiter';

    /** Container parameter: true when the configuration is read from Instance Settings (1.5). */
    public const INSTANCE_SETTINGS_PARAMETER = 'nowo_sms_kit.instance_settings';

    /**
     * @param string $authKitNotifierInterface AuthKit notifier interface the adapter decorates (overridable in tests)
     * @param string $messageBusInterface Messenger bus interface required by `delivery: messenger` (overridable in tests)
     * @param string $phoneVerificationNotifierInterface AuthKit 2.12 phone verification port (overridable in tests)
     * @param string $phoneNumberUtilClass libphonenumber utility class required by the phone verification notifier (overridable in tests)
     * @param string $phoneNumberCanonicalizerInterface AuthKit 2.12 number canonicalizer port (overridable in tests)
     */
    public function __construct(
        private readonly string $authKitNotifierInterface = PasswordResetNotifierInterface::class,
        private readonly string $messageBusInterface = MessageBusInterface::class,
        private readonly string $phoneVerificationNotifierInterface = PhoneVerificationNotifierInterface::class,
        private readonly string $phoneNumberUtilClass = PhoneNumberPolicy::UTIL_CLASS,
        private readonly string $phoneNumberCanonicalizerInterface = PhoneNumberCanonicalizerInterface::class,
    ) {
    }

    /**
     * `nowo_sms_kit`.
     */
    public function getAlias(): string
    {
        return Configuration::ALIAS;
    }

    /**
     * Registers the services from the processed configuration.
     *
     * @param array<array<string, mixed>> $configs raw configuration blocks
     * @param ContainerBuilder $container container being built
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(new Configuration(), $configs);
        $this->assertLiteralBooleans($config);

        /* @var array{default_provider: string, sender: string|null, config_provider: string|null, http: array{timeout: float, max_duration: float, allow_private_endpoints: bool, resolve_dns: bool, require_https: bool, max_response_bytes: int}, destinations: array{allowed_country_codes: list<string>, denied_prefixes: list<string>, rate_limit: array{per_destination: array{enabled: bool, limit: int, interval: string}, global: array{enabled: bool, limit: int, interval: string}}}, providers: array{log: array{enabled: bool}, twilio: array{enabled: bool, api_base_url: string, account_sid: string|null, auth_token: string|null, messaging_service_sid: string|null}, sms_bridge: array{enabled: bool, base_url: string|null, api_mode: string, account_sid: string|null, auth_token: string|null, device_id: string|null}}, test_action: array{enabled: bool, path: string, rate_limit: array{limit: int, interval: string}}, auth_kit: array{password_reset: array{enabled: bool, phone_property: string, phone_resolver: string|null, delivery: string, messenger_failures: string}, phone_verification: array{enabled: bool, delivery: string, web_otp_line: bool, refused_types: list<string>, allowed_countries: list<string>, daily_cap: int, daily_cap_alert_percent: int, settings_provider: string|null, cache_pool: string}}} $config */
        $settings = $this->hasInstanceSettings($container);
        $this->assertProviderSource($configs, $config['config_provider'], $settings);
        $testAction = $config['test_action'];
        // The send-test action is a button of the Instance Settings `sms` page: without that bundle there is no page.
        $testAction['enabled'] = $testAction['enabled'] && $settings;

        $container->setParameter(self::INSTANCE_SETTINGS_PARAMETER, $settings);
        $container->setParameter('nowo_sms_kit.test_action.enabled', $testAction['enabled']);
        $container->setParameter('nowo_sms_kit.test_action.path', $testAction['path']);

        $container->registerForAutoconfiguration(SmsProviderInterface::class)->addTag(NowoSmsKitBundle::PROVIDER_TAG);

        $this->registerProviders($container, $config['http'], $config['providers']);
        $this->registerDestinations($container, $config['destinations']);
        $this->registerSender($container, $config['default_provider'], $config['sender'], $config['providers'], $testAction['enabled'], $config['config_provider'], $settings);
        $this->registerTestAction($container, $testAction);
        $this->registerAuthKit($container, $config['auth_kit']['password_reset']);
        $this->registerPhoneVerification($container, $config['auth_kit']['phone_verification']);
    }

    /**
     * @param array{timeout: float, max_duration: float, allow_private_endpoints: bool, resolve_dns: bool, require_https: bool, max_response_bytes: int} $http
     * @param array{log: array{enabled: bool}, twilio: array{enabled: bool}, sms_bridge: array{enabled: bool}} $providers
     */
    private function registerProviders(ContainerBuilder $container, array $http, array $providers): void
    {
        $container->setDefinition(HttpPolicy::class, new Definition(HttpPolicy::class, [
            $http['timeout'],
            $http['max_duration'],
            $http['allow_private_endpoints'],
            $http['resolve_dns'],
            $http['require_https'],
            $http['max_response_bytes'],
        ]));
        $container->setDefinition(ProviderHttpClient::class, (new Definition(ProviderHttpClient::class, [
            new Reference('http_client'),
            new Reference(OutboundUrlGuard::class),
            new Reference(HttpPolicy::class),
            new Reference('logger'),
        ]))->addTag('monolog.logger', ['channel' => 'sms']));

        // Tag priority = order of the provider choices in the settings form.
        $container->setDefinition(NullSmsProvider::class, (new Definition(NullSmsProvider::class))
            ->addTag(NowoSmsKitBundle::PROVIDER_TAG, ['priority' => 100]));
        if ($providers['log']['enabled']) {
            $container->setDefinition(LogSmsProvider::class, (new Definition(LogSmsProvider::class, [
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]))->addTag(NowoSmsKitBundle::PROVIDER_TAG, ['priority' => 90])->addTag('monolog.logger', ['channel' => 'sms']));
        }
        if ($providers['twilio']['enabled']) {
            $container->setDefinition(TwilioProvider::class, (new Definition(TwilioProvider::class, [new Reference(ProviderHttpClient::class)]))
                ->addTag(NowoSmsKitBundle::PROVIDER_TAG, ['priority' => 80]));
        }
        if ($providers['sms_bridge']['enabled']) {
            $container->setDefinition(SmsBridgeProvider::class, (new Definition(SmsBridgeProvider::class, [new Reference(ProviderHttpClient::class)]))
                ->addTag(NowoSmsKitBundle::PROVIDER_TAG, ['priority' => 70]));
        }

        $container->setDefinition(SmsProviderRegistry::class, new Definition(SmsProviderRegistry::class, [
            new TaggedIteratorArgument(NowoSmsKitBundle::PROVIDER_TAG),
        ]));
    }

    /**
     * @param string $defaultProvider `default_provider`
     * @param string|null $sender `sender`
     * @param array{twilio: array{api_base_url: string, account_sid: string|null, auth_token: string|null, messaging_service_sid: string|null}, sms_bridge: array{base_url: string|null, api_mode: string, account_sid: string|null, auth_token: string|null, device_id: string|null}} $providers `providers`
     * @param bool $testAction `test_action.enabled`
     * @param string|null $configProvider `config_provider` (null = the settings resolver, or the bundle configuration
     *                                    without Instance Settings)
     * @param bool $settings NowoInstanceSettingsBundle registered
     */
    private function registerSender(ContainerBuilder $container, string $defaultProvider, ?string $sender, array $providers, bool $testAction, ?string $configProvider = null, bool $settings = true): void
    {
        $twilio = $providers['twilio'];
        $bridge = $providers['sms_bridge'];

        $container->setDefinition(SmsFallbacks::class, new Definition(SmsFallbacks::class, [
            $defaultProvider,
            $sender,
            $twilio['account_sid'],
            $twilio['auth_token'],
            $twilio['messaging_service_sid'],
            $twilio['api_base_url'],
            $bridge['base_url'],
            $bridge['api_mode'],
            $bridge['account_sid'],
            $bridge['auth_token'],
            $bridge['device_id'],
        ]));

        if ($settings) {
            $container->setDefinition(SmsConfigResolver::class, (new Definition(SmsConfigResolver::class, [
                new Reference(InstanceSettingsInterface::class),
                new Reference(SmsFallbacks::class),
                new Reference('request_stack', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]))
                ->addTag('kernel.reset', ['method' => 'reset'])
                ->addTag('kernel.event_listener', ['event' => SettingsChangedEvent::class, 'method' => 'onSettingsChanged'])
                // Since 1.5.1: outside HTTP the memo has no request to bind to; rebuild it per Messenger message and
                // per console command, so a consumer follows settings saved by another process (kernel reset false).
                ->addTag('kernel.event_listener', ['event' => DeferredSmsDelivery::WORKER_MESSAGE_RECEIVED, 'method' => 'reset'])
                ->addTag('kernel.event_listener', ['event' => 'console.command', 'method' => 'reset'])
                ->addTag('kernel.event_listener', ['event' => 'console.terminate', 'method' => 'reset']));
        }
        // 1.4 (DDD P2): the configuration source is a port; the settings resolver stays the default. 1.5: without
        // Instance Settings the default is the bundle configuration.
        $container->setDefinition(FallbackSmsConfigProvider::class, new Definition(FallbackSmsConfigProvider::class, [new Reference(SmsFallbacks::class)]));
        $custom = is_string($configProvider) && $configProvider !== '';
        $container->setAlias(SmsConfigProviderInterface::class, $custom ? $configProvider : ($settings ? SmsConfigResolver::class : FallbackSmsConfigProvider::class));

        // Public: host health / status pages read it.
        $container->setDefinition(SmsConfigStatus::class, (new Definition(SmsConfigStatus::class, [
            new Reference(SmsConfigProviderInterface::class),
            new Reference(SmsProviderRegistry::class),
            // "No provider chosen yet" is a property of the settings store only.
            $custom || !$settings ? null : new Reference(InstanceSettingsInterface::class),
        ]))->setPublic(true));
        $container->setAlias(SmsConfigStatusInterface::class, SmsConfigStatus::class)->setPublic(true);

        $container->setDefinition(ConfiguredSmsSender::class, (new Definition(ConfiguredSmsSender::class, [
            new Reference(SmsProviderRegistry::class),
            new Reference(SmsConfigProviderInterface::class),
            new Reference('logger'),
            new Reference(DestinationPolicy::class),
            new Reference(OutboundUrlGuard::class),
        ]))->addTag('monolog.logger', ['channel' => 'sms']));
        $container->setAlias(SmsSenderInterface::class, ConfiguredSmsSender::class)->setPublic(true);

        if ($settings) {
            $this->registerSettingsSection($container, $testAction);
        }

        $container->setDefinition(SendSmsCommand::class, (new Definition(SendSmsCommand::class, [
            new Reference(SmsSenderInterface::class),
        ]))->addTag('console.command', ['command' => SendSmsCommand::NAME]));
    }

    /**
     * The `sms` Instance Settings section (only with NowoInstanceSettingsBundle).
     *
     * @param bool $testAction effective `test_action.enabled`
     */
    private function registerSettingsSection(ContainerBuilder $container, bool $testAction): void
    {
        $container->setDefinition(SmsSettingsSection::class, (new Definition(SmsSettingsSection::class, [
            new Reference(SmsProviderRegistry::class),
            new Reference('router', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference(CsrfOnlyFormFactory::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $testAction,
            new Reference(SmsFallbacks::class),
            new ServiceClosureArgument(new Reference(SmsConfigStatus::class)),
        ]))->addTag(NowoInstanceSettingsBundle::SECTION_TAG));
    }

    /**
     * 2.0 (rule 8, owner decision Q7): Instance Settings is only suggested, so a host that got it through this package
     * loses it on `composer update` (and Flex removes its bundle line). Without it, and without a `config_provider` or
     * an explicit `default_provider`, the provider would silently be "null": AuthKit reset codes would never be sent and
     * nothing would say why. Fail the container build instead. An explicit `default_provider` (also `'null'` or an
     * `%env()%` placeholder) is a deliberate host choice and stays valid.
     *
     * @param array<array<string, mixed>> $configs raw configuration blocks
     * @param string|null $configProvider `config_provider`
     * @param bool $settings NowoInstanceSettingsBundle registered
     *
     * @throws LogicException when no provider source is configured
     */
    private function assertProviderSource(array $configs, ?string $configProvider, bool $settings): void
    {
        if ($settings || (is_string($configProvider) && $configProvider !== '')) {
            return;
        }
        foreach ($configs as $block) {
            if (array_key_exists('default_provider', $block)) {
                return;
            }
        }

        throw new LogicException('NowoSmsKitBundle: no SMS provider source is configured. The "sms" settings page needs nowo-tech/instance-settings-bundle, which is no longer installed with this bundle since 2.0: run "composer require nowo-tech/instance-settings-bundle" (and register NowoInstanceSettingsBundle), or set nowo_sms_kit.default_provider (\'null\' keeps SMS disabled on purpose) or nowo_sms_kit.config_provider. See docs/UPGRADING.md, "To 2.0.0".');
    }

    /**
     * NowoInstanceSettingsBundle is registered (or its extension is loaded).
     */
    private function hasInstanceSettings(ContainerBuilder $container): bool
    {
        $bundles = $container->hasParameter('kernel.bundles') ? $container->getParameter('kernel.bundles') : [];

        return (is_array($bundles) && isset($bundles['NowoInstanceSettingsBundle'])) || $container->hasExtension('nowo_instance_settings');
    }

    /**
     * @param array{enabled: bool, path: string, rate_limit: array{limit: int, interval: string}} $testAction
     */
    private function registerTestAction(ContainerBuilder $container, array $testAction): void
    {
        $container->setDefinition(SmsKitRouteLoader::class, (new Definition(SmsKitRouteLoader::class, [
            $testAction['enabled'],
            $testAction['path'],
        ]))->addTag('routing.loader'));

        if (!$testAction['enabled']) {
            return;
        }

        $container->setDefinition(self::TEST_RATE_LIMITER . '.storage', new Definition(CacheStorage::class, [new Reference('cache.app')]));
        $container->setDefinition(self::TEST_RATE_LIMITER, new Definition(RateLimiterFactory::class, [
            [
                'id'       => 'nowo_sms_kit_send_test',
                'policy'   => 'sliding_window',
                'limit'    => $testAction['rate_limit']['limit'],
                'interval' => $testAction['rate_limit']['interval'],
            ],
            new Reference(self::TEST_RATE_LIMITER . '.storage'),
        ]));

        // REQ-SF-004 rule 7: not autoconfigured (no `routing.controller` tag from #[Route]); the route comes only from
        // the `nowo_sms_kit` loader.
        $container->setDefinition(SendTestSmsController::class, (new Definition(SendTestSmsController::class, [
            new Reference(InstanceSettingsAccessCheckerInterface::class),
            new Reference(CsrfOnlyFormFactory::class),
            new Reference(SmsSenderInterface::class),
            new Reference(SmsConfigProviderInterface::class),
            new Reference(self::TEST_RATE_LIMITER),
            new Reference('router'),
            new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('logger'),
        ]))
            ->addTag('monolog.logger', ['channel' => 'sms'])
            ->setAutoconfigured(false)
            ->setPublic(true)
            ->addTag('controller.service_arguments'));
    }

    /**
     * @param array{allowed_country_codes: list<string>, denied_prefixes: list<string>, rate_limit: array{per_destination: array{enabled: bool, limit: int, interval: string}, global: array{enabled: bool, limit: int, interval: string}}} $destinations
     */
    private function registerDestinations(ContainerBuilder $container, array $destinations): void
    {
        $limiters = [];
        foreach (['per_destination', 'global'] as $name) {
            $budget = $destinations['rate_limit'][$name];
            if (!$budget['enabled']) {
                $limiters[$name] = null;
                continue;
            }
            $id = 'nowo_sms_kit.destinations.' . $name . '_limiter';
            $container->setDefinition($id . '.storage', new Definition(CacheStorage::class, [new Reference('cache.app')]));
            $container->setDefinition($id, new Definition(RateLimiterFactory::class, [
                ['id' => 'nowo_sms_kit_' . $name, 'policy' => 'sliding_window', 'limit' => $budget['limit'], 'interval' => $budget['interval']],
                new Reference($id . '.storage'),
            ]));
            $limiters[$name] = new Reference($id);
        }

        $container->setDefinition(DestinationPolicy::class, new Definition(DestinationPolicy::class, [
            array_values($destinations['allowed_country_codes']),
            array_values($destinations['denied_prefixes']),
            $limiters['per_destination'],
            $limiters['global'],
        ]));
    }

    /**
     * @param array{enabled: bool, phone_property: string, phone_resolver: string|null, delivery: string, messenger_failures: string} $passwordReset
     */
    private function registerAuthKit(ContainerBuilder $container, array $passwordReset): void
    {
        if (!$passwordReset['enabled']) {
            return;
        }
        if (!interface_exists($this->authKitNotifierInterface)) {
            throw new LogicException('NowoSmsKitBundle: nowo_sms_kit.auth_kit.password_reset.enabled requires nowo-tech/auth-kit-bundle (composer require nowo-tech/auth-kit-bundle).');
        }

        $container->setDefinition(PropertyPhoneNumberResolver::class, new Definition(PropertyPhoneNumberResolver::class, [$passwordReset['phone_property']]));
        $resolver = $passwordReset['phone_resolver'];
        $container->setAlias(PhoneNumberResolverInterface::class, is_string($resolver) && $resolver !== '' ? $resolver : PropertyPhoneNumberResolver::class);

        $delivery = $this->registerDelivery($container, $passwordReset['delivery'], $passwordReset['messenger_failures'], 'password_reset');

        $container->setDefinition(SmsPasswordResetNotifier::class, (new Definition(SmsPasswordResetNotifier::class, [
            new Reference('.inner'),
            new Reference($delivery),
            new Reference(PhoneNumberResolverInterface::class),
            new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->setDecoratedService($this->authKitNotifierInterface));
    }

    /**
     * 2.1.0: the AuthKit phone verification notifier, its number policy and its daily send cap. Registered after the
     * password-reset adapter, so a Messenger handler it already registered (with its `messenger_failures`) is kept.
     *
     * @param array{enabled: bool, delivery: string, web_otp_line: bool, refused_types: list<string>, allowed_countries: list<string>, daily_cap: int, daily_cap_alert_percent: int, settings_provider: string|null, cache_pool: string} $phoneVerification
     */
    private function registerPhoneVerification(ContainerBuilder $container, array $phoneVerification): void
    {
        if (!$phoneVerification['enabled']) {
            return;
        }
        if (!interface_exists($this->phoneVerificationNotifierInterface)) {
            throw new LogicException('NowoSmsKitBundle: nowo_sms_kit.auth_kit.phone_verification.enabled requires nowo-tech/auth-kit-bundle 2.12 or later (composer require "nowo-tech/auth-kit-bundle:^2.12").');
        }
        if (!class_exists($this->phoneNumberUtilClass)) {
            throw new LogicException('NowoSmsKitBundle: nowo_sms_kit.auth_kit.phone_verification.enabled requires libphonenumber (composer require giggsey/libphonenumber-for-php-lite).');
        }

        $provider = $phoneVerification['settings_provider'];
        $settings = is_string($provider) && $provider !== '' ? new Reference($provider) : null;

        // libphonenumber's utility (read-only numbering-plan metadata) as a service: built once by the container.
        $container->register($this->phoneNumberUtilClass, $this->phoneNumberUtilClass)->setFactory([$this->phoneNumberUtilClass, 'getInstance']);
        $container->setDefinition(PhoneNumberPolicy::class, (new Definition(PhoneNumberPolicy::class, [
            new Reference($this->phoneNumberUtilClass),
            array_values($phoneVerification['refused_types']),
            array_values(array_map(strtoupper(...), $phoneVerification['allowed_countries'])),
            $settings,
        ]))->setPublic(true));
        $container->setDefinition(DailySendCap::class, (new Definition(DailySendCap::class, [
            new Reference($phoneVerification['cache_pool']),
            $phoneVerification['daily_cap'],
            $phoneVerification['daily_cap_alert_percent'],
            $settings,
            new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('lock.factory', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('clock', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->setPublic(true));

        $delivery = $this->registerDelivery($container, $phoneVerification['delivery'], 'log', 'phone_verification');

        $container->setDefinition(SmsPhoneVerificationNotifier::class, (new Definition(SmsPhoneVerificationNotifier::class, [
            new Reference($delivery),
            new Reference(SmsConfigStatusInterface::class),
            new Reference(PhoneNumberPolicy::class),
            new Reference(DailySendCap::class),
            new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $phoneVerification['web_otp_line'],
        ]))->addTag('monolog.logger', ['channel' => 'sms']));
        $container->setAlias($this->phoneVerificationNotifierInterface, SmsPhoneVerificationNotifier::class)->setPublic(true);
        // AuthKit keys its per-number limit and its code binding on the canonical number (audit ZKN-L-6).
        $container->setDefinition(LibPhoneNumberCanonicalizer::class, new Definition(LibPhoneNumberCanonicalizer::class, [new Reference(PhoneNumberPolicy::class)]));
        $container->setAlias($this->phoneNumberCanonicalizerInterface, LibPhoneNumberCanonicalizer::class)->setPublic(true);
    }

    /**
     * Registers the failure-safe sender and one delivery (shared by the AuthKit adapters) and returns its service id.
     *
     * @param string $mode deferred, messenger or sync
     * @param string $messengerFailures log or rethrow (messenger only; the first adapter that registers the handler wins)
     * @param string $feature configuration key named in errors
     */
    private function registerDelivery(ContainerBuilder $container, string $mode, string $messengerFailures, string $feature): string
    {
        if (!$container->hasDefinition(SafeSender::class)) {
            $container->setDefinition(SafeSender::class, (new Definition(SafeSender::class, [
                new Reference(SmsSenderInterface::class),
                new Reference('logger'),
            ]))->addTag('monolog.logger', ['channel' => 'sms']));
        }

        $delivery = match ($mode) {
            'sync'      => SyncSmsDelivery::class,
            'messenger' => MessengerSmsDelivery::class,
            default     => DeferredSmsDelivery::class,
        };
        if ($container->hasDefinition($delivery)) {
            return $delivery;
        }
        if ($delivery === MessengerSmsDelivery::class) {
            if (!interface_exists($this->messageBusInterface)) {
                throw new LogicException('NowoSmsKitBundle: nowo_sms_kit.auth_kit.' . $feature . '.delivery: messenger requires symfony/messenger.');
            }
            $container->setDefinition(MessengerSmsDelivery::class, (new Definition(MessengerSmsDelivery::class, [
                new Reference('messenger.default_bus'),
                new Reference('logger'),
            ]))->addTag('monolog.logger', ['channel' => 'sms']));
            $handlerArguments = [new Reference(SafeSender::class)];
            if ($messengerFailures === 'rethrow') {
                $handlerArguments[] = new Reference(SmsSenderInterface::class);
            }
            $container->setDefinition(SendSmsMessageHandler::class, (new Definition(SendSmsMessageHandler::class, $handlerArguments))
                ->addTag('messenger.message_handler', ['handles' => SendSmsMessage::class]));
        } elseif ($delivery === SyncSmsDelivery::class) {
            $container->setDefinition(SyncSmsDelivery::class, new Definition(SyncSmsDelivery::class, [new Reference(SafeSender::class)]));
        } else {
            $container->setDefinition(DeferredSmsDelivery::class, (new Definition(DeferredSmsDelivery::class, [
                new Reference(SafeSender::class),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]))
                ->addTag('monolog.logger', ['channel' => 'sms'])
                ->addTag('kernel.reset', ['method' => 'reset'])
                ->addTag('kernel.event_listener', ['event' => 'kernel.terminate', 'method' => 'flush'])
                ->addTag('kernel.event_listener', ['event' => 'console.terminate', 'method' => 'flush'])
                // Messenger consumers never reach kernel.terminate: send what a message queued when it is handled,
                // drop it when it fails (rolled back; a retry queues it again). Event names as strings, symfony/messenger
                // stays optional.
                ->addTag('kernel.event_listener', ['event' => DeferredSmsDelivery::WORKER_MESSAGE_HANDLED, 'method' => 'flush'])
                ->addTag('kernel.event_listener', ['event' => DeferredSmsDelivery::WORKER_MESSAGE_FAILED, 'method' => 'discard']));
        }

        return $delivery;
    }

    /**
     * Security switches must be literal booleans: an `%env(bool:…)%` placeholder is a non-empty string while the
     * container is built and would read as true (fail open).
     *
     * @param array<string, mixed> $config processed configuration
     */
    private function assertLiteralBooleans(array $config): void
    {
        /** @var array<string, array<string, mixed>> $config */
        $passwordReset     = $config['auth_kit']['password_reset'] ?? null;
        $phoneVerification = $config['auth_kit']['phone_verification'] ?? null;
        $switches          = [
            'http.allow_private_endpoints'             => $config['http']['allow_private_endpoints'] ?? null,
            'http.require_https'                       => $config['http']['require_https'] ?? null,
            'http.resolve_dns'                         => $config['http']['resolve_dns'] ?? null,
            'test_action.enabled'                      => $config['test_action']['enabled'] ?? null,
            'auth_kit.password_reset.enabled'          => is_array($passwordReset) ? ($passwordReset['enabled'] ?? null) : null,
            'auth_kit.phone_verification.enabled'      => is_array($phoneVerification) ? ($phoneVerification['enabled'] ?? null) : null,
            'auth_kit.phone_verification.web_otp_line' => is_array($phoneVerification) ? ($phoneVerification['web_otp_line'] ?? null) : null,
        ];
        foreach ($switches as $path => $value) {
            if (!is_bool($value)) {
                throw new InvalidConfigurationException(sprintf('nowo_sms_kit.%s must be a literal boolean (true or false); environment placeholders such as %%env(bool:...)%% are not supported for security switches.', $path));
            }
        }
    }
}
