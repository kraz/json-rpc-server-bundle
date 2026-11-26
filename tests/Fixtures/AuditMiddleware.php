<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Tests\Fixtures;

use Kraz\JsonRpcServer\Invocation;
use Kraz\JsonRpcServer\Middleware\MiddlewareInterface;

final class AuditMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    public array $calls = [];

    public function process(Invocation $invocation, callable $next): mixed
    {
        $this->calls[] = ($invocation->context->identity?->getIdentifier() ?? 'anonymous') . ' ' . $invocation->method->name;

        return $next($invocation);
    }
}
