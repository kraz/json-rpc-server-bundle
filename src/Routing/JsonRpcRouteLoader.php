<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Routing;

use Kraz\JsonRpcServerBundle\KrazJsonRpcServerBundle;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Creates the route of every server which is configured with a path:
 *
 *     # config/routes/json_rpc.yaml
 *     json_rpc:
 *         resource: .
 *         type: kraz_json_rpc_server
 *
 * The routes are named "kraz_json_rpc_server.<server>".
 */
final class JsonRpcRouteLoader extends Loader
{
    /**
     * @param array<string, array{path: ?string, host: ?string, smd: bool, max_body_size: int}> $endpoints
     */
    public function __construct(private readonly array $endpoints)
    {
        parent::__construct();
    }

    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        foreach ($this->endpoints as $name => $endpoint) {
            if (null === $endpoint['path']) {
                continue;
            }

            $routes->add('kraz_json_rpc_server.'.$name, new Route(
                $endpoint['path'],
                [
                    '_controller' => 'kraz_json_rpc_server.controller',
                    KrazJsonRpcServerBundle::ROUTE_SERVER_ATTRIBUTE => $name,
                    '_format' => 'json',
                ],
                host: $endpoint['host'] ?? '',
                methods: ['GET', 'POST'],
            ));
        }

        return $routes;
    }

    public function supports(mixed $resource, ?string $type = null): bool
    {
        return KrazJsonRpcServerBundle::ROUTE_TYPE === $type;
    }
}
