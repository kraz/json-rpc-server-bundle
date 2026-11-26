<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle;

use Kraz\JsonRpcServer\Context;
use Kraz\JsonRpcServer\Exception\AccessDeniedException;
use Kraz\JsonRpcServer\Exception\AuthenticationException;
use Kraz\JsonRpcServer\Exception\InvalidParamsException;
use Kraz\JsonRpcServer\Exception\JsonRpcException;
use Kraz\JsonRpcServer\ExceptionConverterInterface;
use Kraz\JsonRpcServer\Message\Request;
use Symfony\Component\Security\Core\Exception\AccessDeniedException as SecurityAccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException as SecurityAuthenticationException;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Throwable;

/**
 * Gives the exceptions of the Symfony components a method is likely to throw
 * the JSON-RPC error they stand for.
 */
final class SymfonyExceptionConverter implements ExceptionConverterInterface
{
    public function convert(Throwable $exception, Request $request, Context $context): JsonRpcException|null
    {
        return match (true) {
            $exception instanceof SecurityAccessDeniedException => new AccessDeniedException(previous: $exception),
            $exception instanceof SecurityAuthenticationException => new AuthenticationException(previous: $exception),
            $exception instanceof ValidationFailedException => new InvalidParamsException(data: ['violations' => self::describeViolations($exception->getViolations())], previous: $exception),
            default => null,
        };
    }

    /** @return list<array{path: string, message: string}> */
    public static function describeViolations(ConstraintViolationListInterface $violations, string $prefix = ''): array
    {
        $described = [];
        foreach ($violations as $violation) {
            $path        = $violation->getPropertyPath();
            $described[] = [
                'path' => $prefix === '' ? $path : ($path === '' ? $prefix : $prefix . '.' . $path),
                'message' => (string) $violation->getMessage(),
            ];
        }

        return $described;
    }
}
