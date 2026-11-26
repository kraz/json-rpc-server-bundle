<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Serializer;

use Kraz\JsonRpcServer\Invocation;
use Kraz\JsonRpcServer\ResultNormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

use function is_array;
use function is_object;

/**
 * Lets a method return objects: the Symfony Serializer, when it is installed,
 * normalizes them (serialization groups, names, dates and all) before the
 * result is encoded.
 */
final readonly class SerializerResultNormalizer implements ResultNormalizerInterface
{
    public function __construct(private NormalizerInterface|null $normalizer = null)
    {
    }

    public function normalize(mixed $result, Invocation $invocation): mixed
    {
        if ($this->normalizer === null || ! self::containsObjects($result)) {
            return $result;
        }

        return $this->normalizer->normalize($result, 'json', ['json_rpc_method' => $invocation->method->name]);
    }

    private static function containsObjects(mixed $value): bool
    {
        if (is_object($value)) {
            return true;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if ((is_object($item) || is_array($item)) && self::containsObjects($item)) {
                    return true;
                }
            }
        }

        return false;
    }
}
