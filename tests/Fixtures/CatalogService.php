<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Tests\Fixtures;

use DomainException;
use Kraz\JsonRpcServer\Attribute\JsonRpcMethod;
use Kraz\JsonRpcServer\Attribute\JsonRpcService;
use Kraz\JsonRpcServer\Attribute\PublicAccess;
use Kraz\JsonRpcServer\Attribute\RequiresPermission;
use Kraz\JsonRpcServer\Context;
use Kraz\JsonRpcServerBundle\Security\SecurityIdentity;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

use function assert;

#[JsonRpcService('catalog', servers: ['default', 'limited'])]
final class CatalogService
{
    public static int $instances = 0;

    /** @var list<string> */
    public array $notifications = [];

    public function __construct()
    {
        ++self::$instances;
    }

    /**
     * Server time, for anyone.
     */
    #[JsonRpcMethod]
    #[PublicAccess]
    public function ping(): string
    {
        return 'pong';
    }

    /** @return array<string, mixed> */
    #[JsonRpcMethod]
    public function whoami(SecurityIdentity $identity, Context $context): array
    {
        $request = $context->getAttribute(Context::ATTRIBUTE_HTTP_REQUEST);
        assert($request instanceof Request);

        return ['user' => $identity->getUser()->getUserIdentifier(), 'roles' => $identity->getPermissions(), 'path' => $request->getPathInfo()];
    }

    /** @param Product $product the product to add */
    #[JsonRpcMethod]
    #[RequiresPermission('ROLE_ADMIN')]
    public function add(Product $product): Product
    {
        return $product;
    }

    #[JsonRpcMethod]
    public function touch(string $what): void
    {
        $this->notifications[] = $what;
    }

    #[JsonRpcMethod]
    public function guarded(): never
    {
        throw new AccessDeniedException('Decided inside of the method.');
    }

    #[JsonRpcMethod]
    public function broken(): never
    {
        throw new DomainException('Out of stock');
    }

    #[JsonRpcMethod]
    public function crash(): never
    {
        throw new RuntimeException('The database password is hunter2');
    }
}
