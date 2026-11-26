<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Serializer;

use DateTimeInterface;
use Kraz\JsonRpcServer\Exception\InvalidParamsException;
use Kraz\JsonRpcServer\Method\ParameterType;
use Kraz\JsonRpcServer\Params\ValueConverterInterface;
use Kraz\JsonRpcServerBundle\SymfonyExceptionConverter;
use stdClass;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use UnitEnum;

use function class_exists;
use function count;
use function is_a;
use function is_array;
use function is_object;
use function sprintf;

/**
 * Adds what Symfony offers for the parameters which are objects: mapping by
 * the Serializer (optional) and validation by the Validator.
 */
final readonly class ObjectValueConverter implements ValueConverterInterface
{
    public function __construct(
        private ValueConverterInterface $inner,
        private DenormalizerInterface|null $denormalizer = null,
        private ValidatorInterface|null $validator = null,
    ) {
    }

    public function convert(mixed $value, ParameterType $type, string $path): mixed
    {
        $class = $this->getMappedClass($type);

        if ($class !== null && $this->denormalizer !== null && is_array($value)) {
            try {
                $converted = $this->denormalizer->denormalize($value, $class, 'json');
            } catch (SerializerException $e) {
                throw new InvalidParamsException(sprintf('Invalid params: "%s" cannot be mapped: %s', $path, $e->getMessage()), ['parameter' => $path], $e);
            }
        } else {
            $converted = $this->inner->convert($value, $type, $path);
        }

        if ($this->validator !== null && is_object($converted) && ! $converted instanceof UnitEnum && ! $converted instanceof DateTimeInterface && ! $converted instanceof stdClass) {
            $violations = $this->validator->validate($converted);
            if (count($violations) > 0) {
                throw new InvalidParamsException(sprintf('Invalid params: "%s" is not valid.', $path), ['parameter' => $path, 'violations' => SymfonyExceptionConverter::describeViolations($violations, $path)]);
            }
        }

        return $converted;
    }

    /** @return class-string|null the class of the parameter, when it is exactly one class the Serializer should build */
    private function getMappedClass(ParameterType $type): string|null
    {
        if (count($type->names) !== 1) {
            return null;
        }

        $name = $type->names[0];
        if (! class_exists($name) || $name === stdClass::class || is_a($name, UnitEnum::class, true) || is_a($name, DateTimeInterface::class, true)) {
            return null;
        }

        return $name;
    }
}
