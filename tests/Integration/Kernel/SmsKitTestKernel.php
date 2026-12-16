<?php

declare(strict_types=1);

namespace Nowo\SmsKitBundle\Tests\Integration\Kernel;

use Closure;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nowo\AuthKitBundle\NowoAuthKitBundle;
use Nowo\DoctrineEncryptBundle\NowoDoctrineEncryptBundle;
use Nowo\FormKitBundle\NowoFormKitBundle;
use Nowo\InstanceSettingsBundle\NowoInstanceSettingsBundle;
use Nowo\OutboundUrlGuardBundle\NowoOutboundUrlGuardBundle;
use Nowo\SmsKitBundle\NowoSmsKitBundle;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

use function dirname;
use function in_array;

/**
 * Kernel of the integration tests: Framework, Security (http_basic, in-memory users), Twig, Doctrine on in-memory
 * SQLite, DoctrineEncrypt, FormKit, UiKit, InstanceSettings (admin UI), OutboundUrlGuard and SmsKit. Configuration
 * and routes are injected per test.
 */
final class SmsKitTestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param Closure(ContainerConfigurator): void $services extension configs and services
     * @param Closure(RoutingConfigurator): void $routes routes
     * @param list<string> $without bundle short names to leave out (outbound_url_guard; instance_settings; doctrine =
     *                              DoctrineBundle and DoctrineEncrypt, i.e. no ORM)
     * @param bool $withAuthKit also register NowoAuthKitBundle (AuthKit 2.12 integration tests)
     */
    public function __construct(
        private readonly string $id,
        private readonly Closure $services,
        private readonly Closure $routes,
        private readonly array $without = [],
        private readonly bool $withAuthKit = false,
    ) {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new TwigBundle();
        yield new TwigExtraBundle();
        if (!in_array('doctrine', $this->without, true)) {
            yield new DoctrineBundle();
            yield new NowoDoctrineEncryptBundle();
        }
        yield new NowoFormKitBundle();
        yield new NowoUiKitBundle();
        if (!in_array('instance_settings', $this->without, true)) {
            yield new NowoInstanceSettingsBundle();
        }
        if (!in_array('outbound_url_guard', $this->without, true)) {
            yield new NowoOutboundUrlGuardBundle();
        }
        if ($this->withAuthKit) {
            yield new NowoAuthKitBundle();
        }
        yield new NowoSmsKitBundle();
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 3);
    }

    public function getCacheDir(): string
    {
        return self::baseDir() . '/' . $this->id . '/cache';
    }

    public function getLogDir(): string
    {
        return self::baseDir() . '/' . $this->id . '/log';
    }

    public static function baseDir(): string
    {
        return sys_get_temp_dir() . '/nowo-sms-kit-tests';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test'                  => true,
            'secret'                => 'test-secret',
            'http_method_override'  => false,
            'handle_all_throwables' => true,
            'php_errors'            => ['log' => true],
            'csrf_protection'       => true,
            'form'                  => ['csrf_protection' => true],
            'validation'            => true,
            'http_client'           => true,
            'session'               => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'translator'            => ['default_path' => '%kernel.project_dir%/tests/Fixtures/translations', 'fallbacks' => ['en']],
            'router'                => ['utf8' => true],
        ]);
        $container->extension('twig', ['strict_variables' => true]);
        if (!in_array('doctrine', $this->without, true)) {
            $container->extension('doctrine', [
                'dbal' => ['url' => 'sqlite:///:memory:'],
                'orm'  => [],
            ]);
            $container->extension('nowo_doctrine_encrypt', [
                'default_profile'      => 'default',
                'secret_permissions'   => ['enabled' => false],
                'generate_missing_key' => true,
                'profiles'             => ['default' => ['encryptor_class' => 'Halite', 'secret_directory_path' => self::baseDir() . '/' . $this->id . '/keys']],
            ]);
        }
        $container->extension('security', [
            'password_hashers' => ['Symfony\Component\Security\Core\User\InMemoryUser' => 'plaintext'],
            'providers'        => ['memory' => ['memory' => ['users' => [
                'admin'  => ['password' => 'admin', 'roles' => ['ROLE_ADMIN']],
                'viewer' => ['password' => 'viewer', 'roles' => ['ROLE_USER']],
            ]]]],
            'firewalls' => ['main' => ['lazy' => true, 'http_basic' => true]],
        ]);
        ($this->services)($container);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        ($this->routes)($routes);
    }
}
