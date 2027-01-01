<?php

declare(strict_types=1);

namespace Waffle\Commons\Serializer\Normalizer;

use BackedEnum;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionException;
use ValueError;
use Waffle\Commons\Contracts\Exception\Validation\ValidationExceptionInterface;
use Waffle\Commons\Serializer\Exception\InvalidPayloadException;
use Waffle\Commons\Serializer\Exception\NormalizerException;
use Waffle\Commons\Utils\Dto\Shape\DtoShape;
use Waffle\Commons\Utils\Dto\Shape\Enum\TypeKind;
use Waffle\Commons\Utils\Dto\Shape\FieldType;

use function array_key_exists;
use function array_keys;
use function assert;
use function sprintf;

/**
 * The decode half of {@see ShapeNormalizer}: checks a decoded payload through
 * {@see Payload} and builds the DTO through its constructor with named
 * arguments (running its `set` hooks). The interpreted twin of the compiled
 * `fromArray()`.
 *
 * A field the payload omits is left out of the arguments when the parameter has
 * a default, so PHP applies it.
 *
 * @internal Built by {@see ShapeNormalizer}; not an application API.
 */
final readonly class ShapeDecoder
{
    public function __construct(
        private DtoShape $shape,
        private NormalizerProviderInterface $normalizers,
    ) {}

    /**
     * @throws InvalidPayloadException
     * @throws NormalizerException
     * @throws ValueError When an argument names no parameter of the constructor (a shape built by hand).
     */
    public function denormalize(#[\SensitiveParameter] array $data, string $path): object
    {
        $arguments = [];
        foreach ($this->shape->inputs as $input) {
            $name = $input->name;
            if (array_key_exists($name, $data)) {
                $arguments[$name] = $this->fromJson($data, $name, $input->type, $path);
                continue;
            }

            if ($input->hasDefault) {
                continue;
            }

            if ($input->required) {
                Payload::missing($path, $name);
            }

            $arguments[$name] = null;
        }

        try {
            return $this->instantiate($arguments);
        } catch (ValidationExceptionInterface|InvalidArgumentException $exception) {
            throw Payload::rejected($exception, $path);
        } catch (ReflectionException $exception) {
            throw NormalizerException::unbuildable($this->shape->class, $exception);
        }
    }

    /**
     * Builds the DTO through its constructor with named arguments.
     *
     * Not ReflectionClass::newInstance(): that internal frame would hold every
     * argument, past the constructor's #[\SensitiveParameter], whenever a trace
     * records arguments. The constructor runs as a closure bound to the new
     * instance, so the only frame holding them is the constructor's own.
     *
     * @param array<string, int|float|string|bool|object|array|null> $arguments
     *
     * @throws ReflectionException When the class cannot be instantiated through a public constructor.
     * @throws ValueError          When an argument names no parameter of the constructor.
     */
    private function instantiate(#[\SensitiveParameter] array $arguments): object
    {
        $reflection = new ReflectionClass($this->shape->class);
        $constructor = $reflection->getConstructor();
        if ($constructor !== null && !$constructor->isPublic()) {
            throw new ReflectionException(sprintf('Access to non-public constructor of class %s', $this->shape->class));
        }

        $dto = $reflection->newInstanceWithoutConstructor();
        if ($constructor !== null) {
            $construct = $constructor->getClosure($dto);
            $construct(...$arguments);
        }

        return $dto;
    }

    /**
     * The constructor argument for `$data[$key]`.
     *
     * @throws InvalidPayloadException
     * @throws NormalizerException
     */
    private function fromJson(
        #[\SensitiveParameter]
        array $data,
        string|int $key,
        FieldType $type,
        string $path,
    ): int|float|string|bool|object|array|null {
        if ($type->nullable && ($data[$key] ?? null) === null) {
            return null;
        }

        return match ($type->kind) {
            TypeKind::Int => Payload::int($data, $key, $path),
            TypeKind::Float => Payload::float($data, $key, $path),
            TypeKind::String => Payload::string($data, $key, $path),
            TypeKind::Bool => Payload::bool($data, $key, $path),
            TypeKind::Enum => $this->enum($data, $key, $type, $path),
            TypeKind::Dto => $this->nested($type)->denormalize(
                Payload::object($data, $key, $path),
                Payload::path($path, $key),
            ),
            TypeKind::List => $this->list($data, $key, $type, $path),
        };
    }

    /**
     * The case whose backing value the payload carries: the compiled normalizers
     * call `Enum::tryFrom()` on the concrete enum.
     *
     * @throws InvalidPayloadException
     * @throws NormalizerException
     */
    private function enum(
        #[\SensitiveParameter]
        array $data,
        string|int $key,
        FieldType $type,
        string $path,
    ): BackedEnum {
        $backing = $type->backing === TypeKind::Int
            ? Payload::int($data, $key, $path)
            : Payload::string($data, $key, $path);

        $cases = $this->cases($type);
        foreach ($cases as $case) {
            if ($case->value === $backing) {
                return $case;
            }
        }

        Payload::unknownCase($cases, $path, $key);
    }

    /**
     * The enum's cases: from the graph, which reads them once per lookup, else by
     * reflection (a normalizer built on another provider).
     *
     * @return list<BackedEnum>
     *
     * @throws NormalizerException
     */
    private function cases(FieldType $type): array
    {
        $enum = $type->class;
        assert($enum !== null, 'An enum field names its enum.');

        return $this->normalizers instanceof ShapeGraph
            ? $this->normalizers->cases($enum)
            : ShapeGraph::readCases($enum);
    }

    /**
     * @return list<int|float|string|bool|object|array|null>
     *
     * @throws InvalidPayloadException
     * @throws NormalizerException
     */
    private function list(#[\SensitiveParameter] array $data, string|int $key, FieldType $type, string $path): array
    {
        $item = $type->item;
        assert($item !== null, 'The shape types a list element.');

        $items = Payload::list($data, $key, $path);
        $field = Payload::path($path, $key);

        $list = [];
        foreach (array_keys($items) as $index) {
            $list[] = $this->fromJson($items, $index, $item, $field);
        }

        return $list;
    }

    /**
     * The normalizer of a nested DTO.
     *
     * @throws NormalizerException
     */
    private function nested(FieldType $type): DtoNormalizerInterface
    {
        $class = $type->class;
        assert($class !== null, 'A DTO field names its class.');

        return $this->normalizers->get($class) ?? throw NormalizerException::missing($class);
    }
}
