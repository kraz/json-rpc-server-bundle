<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Tests\Fixtures;

use DomainException;
use Kraz\JsonRpcServer\Context;
use Kraz\JsonRpcServer\Exception\JsonRpcException;
use Kraz\JsonRpcServer\ExceptionConverterInterface;
use Kraz\JsonRpcServer\Message\Request;
use Throwable;

final class DomainExceptionConverter implements ExceptionConverterInterface
{
    public function convert(Throwable $exception, Request $request, Context $context): JsonRpcException|null
    {
        return $exception instanceof DomainException ? new JsonRpcException($exception->getMessage(), 4000) : null;
    }
}
