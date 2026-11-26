<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Tests\Fixtures;

use Kraz\JsonRpcServer\Attribute\JsonRpcMethod;
use Kraz\JsonRpcServer\Attribute\JsonRpcService;

#[JsonRpcService('lost', servers: 'nowhere')]
final class UnknownServerService
{
    #[JsonRpcMethod]
    public function ping(): string
    {
        return 'pong';
    }
}
