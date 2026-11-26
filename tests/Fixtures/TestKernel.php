<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Tests\Fixtures;

use Kraz\JsonRpcServerBundle\KrazJsonRpcServerBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function array_replace_recursive;
use function dirname;
use function hash;
use function serialize;
use function sys_get_temp_dir;

/**
 * A minimal application: three JSON-RPC servers behind a firewall which
 * authenticates static API keys.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed>          $bundleConfig merged over the default configuration of the bundle
     * @param array<class-string, string[]> $services     additional services: class => tags
     */
    public function __construct(
        private readonly array $bundleConfig = [],
        private readonly array $services = [],
        bool $debug = false,
    ) {
        parent::__construct('test', $debug);
    }

    /** @inheritDoc */
    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new KrazJsonRpcServerBundle();
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/kraz_json_rpc_server_bundle/' . $this->getVariant() . '/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir() . '/kraz_json_rpc_server_bundle/' . $this->getVariant() . '/log';
    }

    protected function getContainerClass(): string
    {
        return 'KrazJsonRpcServerBundleTest' . $this->getVariant() . 'Container';
    }

    private function getVariant(): string
    {
        return hash('xxh32', serialize([$this->bundleConfig, $this->services, $this->debug]));
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'validation' => ['enabled' => true, 'email_validation_mode' => 'html5'],
            'serializer' => ['enabled' => true],
            'property_info' => ['enabled' => true, 'with_constructor_extractor' => true],
            'rate_limiter' => [
                'rpc' => ['policy' => 'fixed_window', 'limit' => 3, 'interval' => '1 hour', 'lock_factory' => null, 'cache_pool' => 'cache.app'],
            ],
            // Not the array adapter: it is emptied between two requests, and the limiter must remember.
            'cache' => ['app' => 'cache.adapter.filesystem', 'system' => 'cache.adapter.array'],
        ]);

        $container->extension('security', [
            'providers' => ['none' => ['memory' => ['users' => []]]],
            'firewalls' => [
                'rpc' => [
                    'stateless' => true,
                    'access_token' => [
                        'token_handler' => 'kraz_json_rpc_server.api_key_handler',
                        'token_extractors' => ['kraz_json_rpc_server.api_key_extractor', 'header'],
                    ],
                ],
            ],
        ]);

        $container->extension('kraz_json_rpc_server', array_replace_recursive([
            'api_keys' => [
                'keys' => [
                    'reader' => ['key' => 'reader-key', 'roles' => ['ROLE_READER']],
                    'admin' => ['key' => 'admin-key', 'roles' => ['ROLE_READER', 'ROLE_ADMIN']],
                ],
            ],
            'servers' => [
                'default' => ['path' => '/rpc', 'description' => 'The public API'],
                'admin' => ['path' => '/admin/rpc', 'smd' => false, 'max_batch_size' => 2, 'max_body_size' => 300],
                'limited' => ['path' => '/limited/rpc', 'rate_limiter' => 'rpc', 'default_access' => 'public'],
            ],
        ], $this->bundleConfig));

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set('logger', NullLogger::class);
        $services->set(CatalogService::class)->public();
        $services->set(AdminService::class);
        $services->set(AuditMiddleware::class)->public();
        $services->set(DomainExceptionConverter::class);
        foreach ($this->services as $class => $tags) {
            $service = $services->set($class);
            foreach ($tags as $tag) {
                $service->tag($tag);
            }
        }
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', KrazJsonRpcServerBundle::ROUTE_TYPE);
    }
}
