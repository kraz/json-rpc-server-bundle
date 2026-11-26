<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle;

use Kraz\JsonRpcServer\Attribute\JsonRpcService;
use Kraz\JsonRpcServer\Auth\AccessPolicy;
use Kraz\JsonRpcServer\ExceptionConverterInterface;
use Kraz\JsonRpcServer\Method\ContainerMethodRegistry;
use Kraz\JsonRpcServer\Method\MethodDescriber;
use Kraz\JsonRpcServer\Middleware\MiddlewareInterface;
use Kraz\JsonRpcServer\Params\ArgumentResolver;
use Kraz\JsonRpcServer\Params\ValueConverter;
use Kraz\JsonRpcServer\Server;
use Kraz\JsonRpcServer\ServerOptions;
use Kraz\JsonRpcServer\Smd\SmdGenerator;
use Kraz\JsonRpcServerBundle\Command\DebugCommand;
use Kraz\JsonRpcServerBundle\Controller\JsonRpcController;
use Kraz\JsonRpcServerBundle\DependencyInjection\Compiler\RegisterMethodsPass;
use Kraz\JsonRpcServerBundle\RateLimit\SymfonyRateLimiter;
use Kraz\JsonRpcServerBundle\Routing\JsonRpcRouteLoader;
use Kraz\JsonRpcServerBundle\Security\ApiKeyExtractor;
use Kraz\JsonRpcServerBundle\Security\ApiKeyHandler;
use Kraz\JsonRpcServerBundle\Security\SecurityAuthenticator;
use Kraz\JsonRpcServerBundle\Security\SecurityAuthorizationChecker;
use Kraz\JsonRpcServerBundle\Serializer\ObjectValueConverter;
use Kraz\JsonRpcServerBundle\Serializer\SerializerResultNormalizer;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;

use function array_filter;
use function array_keys;
use function interface_exists;
use function preg_match;

/**
 * Integrates kraz/json-rpc-server into Symfony: any number of named servers,
 * each one an HTTP endpoint of the application.
 */
final class KrazJsonRpcServerBundle extends AbstractBundle
{
    public const string TAG_SERVICE             = 'kraz_json_rpc_server.service';
    public const string TAG_MIDDLEWARE          = 'kraz_json_rpc_server.middleware';
    public const string TAG_EXCEPTION_CONVERTER = 'kraz_json_rpc_server.exception_converter';
    public const string ROUTE_TYPE              = 'kraz_json_rpc_server';
    public const string ROUTE_SERVER_ATTRIBUTE  = '_json_rpc_server';

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(new RegisterMethodsPass());
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->fixXmlConfig('server')
            ->children()
                ->enumNode('object_mapping')
                    ->info('How a JSON object is mapped onto a parameter which is a class: "native" passes its members to the constructor by name, "serializer" denormalizes it with the Symfony Serializer.')
                    ->values(['native', 'serializer'])
                    ->defaultValue('native')
                ->end()
                ->booleanNode('validation')
                    ->info('Validates every parameter which is an object with the Symfony Validator, when it is installed.')
                    ->defaultTrue()
                ->end()
                ->arrayNode('api_keys')
                    ->info('Static API keys, for a firewall which uses "access_token" with the "kraz_json_rpc_server.api_key_handler" token handler.')
                    ->addDefaultsIfNotSet()
                    ->fixXmlConfig('key')
                    ->children()
                        ->scalarNode('header')
                            ->info('The header "kraz_json_rpc_server.api_key_extractor" reads the key from.')
                            ->defaultValue('X-API-Key')
                            ->cannotBeEmpty()
                        ->end()
                        ->scalarNode('query_parameter')
                            ->info('Also accept the key as this query parameter of the URI ("?key=..."), for clients which cannot send a header. The key ends up in every log which records URIs: use on trusted networks only. Off (null) by default.')
                            ->defaultNull()
                        ->end()
                        ->arrayNode('keys')
                            ->info('The clients, indexed by the user identifier they are authenticated as.')
                            ->useAttributeAsKey('identifier')
                            ->arrayPrototype()
                                ->children()
                                    ->scalarNode('key')->info('The secret; keep it in the environment or in the vault.')->isRequired()->cannotBeEmpty()->end()
                                    ->arrayNode('roles')->scalarPrototype()->end()->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('servers')
                    ->info('The JSON-RPC servers of the application. A server named "default" is created when there is none.')
                    ->useAttributeAsKey('name')
                    ->validate()
                        ->ifTrue(static fn (array $servers): bool => array_filter(array_keys($servers), static fn (string|int $name): bool => preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', (string) $name) !== 1) !== [])
                        ->thenInvalid('The name of a server may consist of letters, digits and underscores only, and cannot begin with a digit.')
                    ->end()
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('path')
                                ->info('The path of the endpoint, for the route loader of the bundle. Leave it out to define the route yourself.')
                                ->defaultNull()
                            ->end()
                            ->scalarNode('host')->info('Restricts the route of the endpoint to a host.')->defaultNull()->end()
                            ->scalarNode('description')->info('Published in the service mapping description.')->defaultNull()->end()
                            ->booleanNode('debug')
                                ->info('Tells the caller why an "Internal error" happened. Follows kernel.debug by default.')
                                ->defaultNull()
                            ->end()
                            ->integerNode('max_batch_size')->info('Number of calls allowed in a batch; 0 turns the limit off.')->min(0)->defaultValue(100)->end()
                            ->integerNode('max_body_size')->info('Size limit of a request body, in bytes; 0 turns the limit off.')->min(0)->defaultValue(1_048_576)->end()
                            ->enumNode('default_access')
                                ->info('Who may call a method which carries no access attribute.')
                                ->values(['authenticated', 'public'])
                                ->defaultValue('authenticated')
                            ->end()
                            ->booleanNode('smd')->info('Whether "GET <path>?smd" answers with the service mapping description.')->defaultTrue()->end()
                            ->scalarNode('rate_limiter')
                                ->info('The name of a limiter configured under framework.rate_limiter. Every call of a payload consumes a token.')
                                ->defaultNull()
                            ->end()
                            ->scalarNode('cache_pool')
                                ->info('The cache pool which keeps the method metadata; unused in debug mode. Null turns the cache off.')
                                ->defaultValue('cache.system')
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /** @param array<mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->registerAttributeForAutoconfiguration(JsonRpcService::class, static function (ChildDefinition $definition): void {
            $definition->addTag(self::TAG_SERVICE);
        });
        $builder->registerForAutoconfiguration(MiddlewareInterface::class)->addTag(self::TAG_MIDDLEWARE);
        $builder->registerForAutoconfiguration(ExceptionConverterInterface::class)->addTag(self::TAG_EXCEPTION_CONVERTER);

        $builder->register('kraz_json_rpc_server.method_describer', MethodDescriber::class);
        $builder->register('kraz_json_rpc_server.smd_generator', SmdGenerator::class);

        $builder->register('kraz_json_rpc_server.security.authenticator', SecurityAuthenticator::class)
            ->setArguments([new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE)]);
        $builder->register('kraz_json_rpc_server.security.authorization_checker', SecurityAuthorizationChecker::class)
            ->setArguments([new Reference('security.authorization_checker', ContainerInterface::NULL_ON_INVALID_REFERENCE)]);
        $builder->register('kraz_json_rpc_server.exception_converter', SymfonyExceptionConverter::class)
            ->addTag(self::TAG_EXCEPTION_CONVERTER, ['priority' => -1000]);

        $builder->register('kraz_json_rpc_server.value_converter.native', ValueConverter::class);
        $builder->register('kraz_json_rpc_server.value_converter', ObjectValueConverter::class)
            ->setArguments([
                new Reference('kraz_json_rpc_server.value_converter.native'),
                $config['object_mapping'] === 'serializer' ? new Reference('serializer') : null,
                $config['validation'] === true ? new Reference('validator', ContainerInterface::NULL_ON_INVALID_REFERENCE) : null,
            ]);
        $builder->register('kraz_json_rpc_server.argument_resolver', ArgumentResolver::class)
            ->setArguments([new Reference('kraz_json_rpc_server.value_converter')]);
        $builder->register('kraz_json_rpc_server.result_normalizer', SerializerResultNormalizer::class)
            ->setArguments([new Reference('serializer', ContainerInterface::NULL_ON_INVALID_REFERENCE)]);

        if (interface_exists(AccessTokenHandlerInterface::class)) {
            $builder->register('kraz_json_rpc_server.api_key_handler', ApiKeyHandler::class)
                ->setArguments([$config['api_keys']['keys']]);
            $builder->register('kraz_json_rpc_server.api_key_extractor', ApiKeyExtractor::class)
                ->setArguments([$config['api_keys']['header'], $config['api_keys']['query_parameter']]);
        }

        $servers = $config['servers'];
        if ($servers === []) {
            $servers['default'] = [
                'path' => '/json-rpc',
                'host' => null,
                'description' => null,
                'debug' => null,
                'max_batch_size' => 100,
                'max_body_size' => 1_048_576,
                'default_access' => 'authenticated',
                'smd' => true,
                'rate_limiter' => null,
                'cache_pool' => 'cache.system',
            ];
        }

        $kernelDebug = (bool) $builder->getParameter('kernel.debug');
        $locator     = [];
        $endpoints   = [];
        foreach ($servers as $name => $server) {
            $name = (string) $name;

            $builder->register($registryId = 'kraz_json_rpc_server.registry.' . $name, ContainerMethodRegistry::class)
                ->setArguments([
                    null, // the locator of the method services, see RegisterMethodsPass
                    [],   // the method map, see RegisterMethodsPass
                    new Reference('kraz_json_rpc_server.method_describer'),
                    $kernelDebug || $server['cache_pool'] === null ? null : new Reference($server['cache_pool']),
                    'kraz_json_rpc_server.' . $name . '.',
                ]);

            $rateLimiter = null;
            if ($server['rate_limiter'] !== null) {
                $builder->register($limiterId = 'kraz_json_rpc_server.rate_limiter.' . $name, SymfonyRateLimiter::class)
                    ->setArguments([new Reference('limiter.' . $server['rate_limiter'])]);
                $rateLimiter = new Reference($limiterId);
            }

            $options = new Definition(ServerOptions::class, [
                $name,
                $server['description'],
                $server['debug'] ?? $kernelDebug,
                $server['max_batch_size'],
                64,
                new Definition(AccessPolicy::class)->setFactory([AccessPolicy::class, $server['default_access']]),
            ]);

            $builder->register($serverId = 'kraz_json_rpc_server.server.' . $name, Server::class)
                ->setArguments([
                    new Reference($registryId),
                    $options,
                    new Reference('kraz_json_rpc_server.security.authenticator'),
                    new Reference('kraz_json_rpc_server.security.authorization_checker'),
                    $rateLimiter,
                    new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    [], // the middleware, see RegisterMethodsPass
                    new TaggedIteratorArgument(self::TAG_EXCEPTION_CONVERTER),
                    new Reference('kraz_json_rpc_server.argument_resolver'),
                    new Reference('kraz_json_rpc_server.result_normalizer'),
                ])
                ->addTag('monolog.logger', ['channel' => 'json_rpc']);

            $builder->registerAliasForArgument($serverId, Server::class, $name . '.server');
            $locator[$name]   = new Reference($serverId);
            $endpoints[$name] = [
                'path' => $server['path'],
                'host' => $server['host'],
                'smd' => $server['smd'],
                'max_body_size' => $server['max_body_size'],
            ];
        }

        if (isset($locator['default'])) {
            $builder->setAlias(Server::class, 'kraz_json_rpc_server.server.default');
        }

        $builder->setParameter('kraz_json_rpc_server.servers', array_keys($locator));

        $builder->register('kraz_json_rpc_server.server_registry', ServerRegistry::class)
            ->setArguments([new ServiceLocatorArgument($locator), $endpoints]);
        $builder->setAlias(ServerRegistry::class, 'kraz_json_rpc_server.server_registry');

        $builder->register('kraz_json_rpc_server.controller', JsonRpcController::class)
            ->setArguments([new Reference('kraz_json_rpc_server.server_registry'), new Reference('kraz_json_rpc_server.smd_generator')])
            ->setPublic(true)
            ->addTag('controller.service_arguments');

        $builder->register('kraz_json_rpc_server.route_loader', JsonRpcRouteLoader::class)
            ->setArguments([$endpoints])
            ->addTag('routing.loader');

        $builder->register('kraz_json_rpc_server.command.debug', DebugCommand::class)
            ->setArguments([new Reference('kraz_json_rpc_server.server_registry')])
            ->addTag('console.command');
    }
}
