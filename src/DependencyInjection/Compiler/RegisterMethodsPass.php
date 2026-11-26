<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\DependencyInjection\Compiler;

use Kraz\JsonRpcServer\Exception\DefinitionException;
use Kraz\JsonRpcServer\Method\MethodDescriber;
use Kraz\JsonRpcServerBundle\KrazJsonRpcServerBundle;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;

use function array_fill_keys;
use function array_keys;
use function array_map;
use function arsort;
use function get_debug_type;
use function implode;
use function is_string;
use function max;
use function sprintf;

use const PHP_INT_MIN;

/**
 * Gives every server the methods of the services declared for it, and the
 * middleware which wraps its calls.
 *
 * Only the map "method → service" is compiled into the container: the
 * services stay lazy, and a mistake in a declaration (an unknown server, two
 * methods of the same name) fails the build of the container instead of a
 * request.
 */
final class RegisterMethodsPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (! $container->hasParameter('kraz_json_rpc_server.servers')) {
            return;
        }

        /** @var list<string> $servers */
        $servers = $container->getParameter('kraz_json_rpc_server.servers');

        $this->registerMethods($container, $servers);
        $this->registerMiddleware($container, $servers);
    }

    /** @param list<string> $servers */
    private function registerMethods(ContainerBuilder $container, array $servers): void
    {
        $describer  = new MethodDescriber();
        $methods    = array_fill_keys($servers, []);
        $references = array_fill_keys($servers, []);

        foreach ($container->findTaggedServiceIds(KrazJsonRpcServerBundle::TAG_SERVICE, true) as $id => $tags) {
            $definition = $container->getDefinition($id);
            if ($definition->isAbstract()) {
                continue;
            }

            $class      = $container->getParameterBag()->resolveValue($definition->getClass());
            $reflection = is_string($class) ? $container->getReflectionClass($class) : null;
            if ($reflection === null) {
                throw new LogicException(sprintf('The service "%s" is tagged "%s", but its class "%s" does not exist.', $id, KrazJsonRpcServerBundle::TAG_SERVICE, is_string($class) ? $class : get_debug_type($class)));
            }

            $class = $reflection->getName();
            try {
                $descriptors = $describer->describeClass($class);
            } catch (DefinitionException $e) {
                throw new LogicException(sprintf('The JSON-RPC service "%s" is not valid: %s', $id, $e->getMessage()), 0, $e);
            }

            if ($descriptors === []) {
                throw new LogicException(sprintf('The JSON-RPC service "%s" exposes nothing: none of the methods of "%s" carries the #[JsonRpcMethod] attribute.', $id, $class));
            }

            foreach ($descriptors as $name => $descriptor) {
                foreach ($descriptor->servers as $server) {
                    if (! isset($methods[$server])) {
                        throw new LogicException(sprintf('The JSON-RPC method "%s" of the service "%s" is declared for the server "%s", which is not configured. The servers under "kraz_json_rpc_server.servers" are: "%s".', $name, $id, $server, implode('", "', $servers)));
                    }

                    if (isset($methods[$server][$name])) {
                        throw new LogicException(sprintf('The JSON-RPC method "%s" of the server "%s" is exposed by both the service "%s" and the service "%s".', $name, $server, $methods[$server][$name][0], $id));
                    }

                    $methods[$server][$name]  = [$id, $class];
                    $references[$server][$id] = new Reference($id);
                }
            }
        }

        foreach ($servers as $server) {
            $container->getDefinition('kraz_json_rpc_server.registry.' . $server)
                ->replaceArgument(0, ServiceLocatorTagPass::register($container, $references[$server]))
                ->replaceArgument(1, $methods[$server]);
        }
    }

    /**
     * A middleware wraps the calls of every server, unless its tag names one
     * in the "server" attribute. The higher the "priority", the further out.
     *
     * @param list<string> $servers
     */
    private function registerMiddleware(ContainerBuilder $container, array $servers): void
    {
        $middleware = array_fill_keys($servers, []);

        foreach ($container->findTaggedServiceIds(KrazJsonRpcServerBundle::TAG_MIDDLEWARE, true) as $id => $tags) {
            foreach ($tags as $tag) {
                $targets = isset($tag['server']) ? [(string) $tag['server']] : $servers;
                foreach ($targets as $server) {
                    if (! isset($middleware[$server])) {
                        throw new LogicException(sprintf('The JSON-RPC middleware "%s" is tagged for the server "%s", which is not configured. The servers under "kraz_json_rpc_server.servers" are: "%s".', $id, $server, implode('", "', $servers)));
                    }

                    $middleware[$server][$id] = max($middleware[$server][$id] ?? PHP_INT_MIN, (int) ($tag['priority'] ?? 0));
                }
            }
        }

        foreach ($servers as $server) {
            // A stable sort: services of the same priority keep the order of their registration.
            arsort($middleware[$server]);
            $container->getDefinition('kraz_json_rpc_server.server.' . $server)
                ->replaceArgument(6, array_map(static fn (string $id): Reference => new Reference($id), array_keys($middleware[$server])));
        }
    }
}
