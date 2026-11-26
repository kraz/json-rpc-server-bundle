<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Tests\Fixtures;

use Kraz\JsonRpcServer\Attribute\JsonRpcMethod;
use Kraz\JsonRpcServer\Attribute\JsonRpcService;
use Kraz\JsonRpcServer\Attribute\RequiresPermission;

#[JsonRpcService('admin', servers: 'admin')]
#[RequiresPermission('ROLE_ADMIN')]
final class AdminService
{
    #[JsonRpcMethod]
    public function purge(string $what = 'cache'): string
    {
        return 'purged ' . $what;
    }
}
