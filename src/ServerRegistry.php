<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle;

use InvalidArgumentException;
use Kraz\JsonRpcServer\Server;
use Psr\Container\ContainerInterface;

use function array_keys;
use function implode;
use function sprintf;

/**
 * The JSON-RPC servers of the application, by name.
 */
final readonly class ServerRegistry
{
    /** @param array<string, array{path: ?string, host: ?string, smd: bool, max_body_size: int}> $endpoints */
    public function __construct(
        private ContainerInterface $servers,
        private array $endpoints,
    ) {
    }

    public function has(string $name): bool
    {
        return isset($this->endpoints[$name]);
    }

    public function get(string $name): Server
    {
        if (! $this->has($name)) {
            throw new InvalidArgumentException(sprintf('There is no JSON-RPC server named "%s". The configured servers are: "%s".', $name, implode('", "', $this->getNames())));
        }

        return $this->servers->get($name);
    }

    /** @return list<string> */
    public function getNames(): array
    {
        return array_keys($this->endpoints);
    }

    /**
     * The HTTP settings of a server.
     *
     * @return array{path: ?string, host: ?string, smd: bool, max_body_size: int}
     */
    public function getEndpoint(string $name): array
    {
        return $this->endpoints[$name] ?? throw new InvalidArgumentException(sprintf('There is no JSON-RPC server named "%s".', $name));
    }
}
