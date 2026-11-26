<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Tests\Fixtures;

use Kraz\JsonRpcServer\Attribute\JsonRpcMethod;
use Kraz\JsonRpcServer\Attribute\JsonRpcService;

#[JsonRpcService('catalog')]
final class DuplicateService
{
    #[JsonRpcMethod]
    public function ping(): string
    {
        return 'pong';
    }
}
