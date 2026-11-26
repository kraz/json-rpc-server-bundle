<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\RateLimit;

use InvalidArgumentException;
use Kraz\JsonRpcServer\RateLimit\RateLimit;
use Kraz\JsonRpcServer\RateLimit\RateLimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

use function max;
use function time;

/**
 * Lets a limiter of framework.rate_limiter guard a JSON-RPC server.
 */
final readonly class SymfonyRateLimiter implements RateLimiterInterface
{
    public function __construct(private RateLimiterFactoryInterface $factory)
    {
    }

    public function consume(string $key, int $tokens = 1): RateLimit
    {
        $limiter = $this->factory->create($key);

        try {
            $limit    = $limiter->consume($tokens);
            $accepted = $limit->isAccepted();
        } catch (InvalidArgumentException) {
            // More calls in one payload than the limiter can ever grant: look at the budget without touching it.
            $limit    = $limiter->consume(0);
            $accepted = false;
        }

        return new RateLimit(
            $accepted,
            $limit->getLimit(),
            $limit->getRemainingTokens(),
            $accepted ? 0 : max(1, $limit->getRetryAfter()->getTimestamp() - time()),
        );
    }
}
