<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Tests\Fixtures;

use DateTimeImmutable;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class Product
{
    public function __construct(
        #[Assert\NotBlank]
        public string $name,
        #[Assert\Positive]
        public float $price,
        public DateTimeImmutable|null $availableFrom = null,
    ) {
    }
}
