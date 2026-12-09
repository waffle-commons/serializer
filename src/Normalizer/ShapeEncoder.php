<?php

declare(strict_types=1);

namespace Waffle\Commons\Serializer\Normalizer;

use BackedEnum;
use ReflectionObject;
use ReflectionProperty;
use stdClass;
use Waffle\Commons\Serializer\Exception\NormalizerException;
use Waffle\Commons\Utils\Dto\Shape\DtoShape;
use Waffle\Commons\Utils\Dto\Shape\Enum\TypeKind;
use Waffle\Commons\Utils\Dto\Shape\FieldType;

use function array_key_exists;
use function array_keys;
use function assert;
use function is_a;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_object;
use function is_string;

/**
 * The encode half of {@see ShapeNormalizer}: reads a DTO's outputs by
 * reflection (running their `get` hooks) and returns its JSON-ready form. The
 * interpreted twin of the compiled `toArray()`.
 *
 * Reflection hands values back untyped: they are kept in an array and narrowed
 * in place (`$values[$key]`), never bound on their own.
 *
 * @internal Built by {@see ShapeNormalizer}; not an application API.
 */
final readonly class ShapeEncoder
{
    public function __construct(
        private DtoShape $shape,
        private NormalizerProviderInterface $normalizers,
    ) {}

    /**
     * @return array<string, int|float|string|bool|array|stdClass|null>
     *
     * @throws NormalizerException
     */
    public function normalize(object $dto): array
    {
        if (!is_a($dto::class, $this->shape->class, true)) {
            throw NormalizerException::mismatch($this->shape->class, $dto);
        }

        $properties = [];
        foreach (new ReflectionObject($dto)->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $properties[$property->getName()] = $property;
        }

        $values = [];
        $data = [];
        foreach ($this->shape->outputs as $output) {
            $property = $properties[$output->name] ?? null;
            assert($property !== null, 'The shape lists only readable properties.');
            $values[$output->name] = $property->getValue($dto);
            $data[$output->name] = $this->toJson($values, $output->name, $output->type);
        }

        return $data;
    }

    /**
     * The JSON-ready form of `$values[$key]`, a property value of `$type`.
     *
     * @throws NormalizerException
     */
    private function toJson(array $values, string|int $key, FieldType $type): int|float|string|bool|array|stdClass|null
    {
        // A typed property holds what its type says: null only when nullable.
        if (($values[$key] ?? null) === null) {
            return null;
        }

        return match ($type->kind) {
            TypeKind::Int, TypeKind::Float, TypeKind::String, TypeKind::Bool => $this->scalar($values, $key),
            TypeKind::Enum => $this->enum($values, $key),
            TypeKind::Dto => $this->dto($values, $key, $type),
            TypeKind::List => $this->list($values, $key, $type),
        };
    }

    private function scalar(array $values, string|int $key): int|float|string|bool
    {
        assert(
            array_key_exists($key, $values)
            && (is_int($values[$key]) || is_float($values[$key]) || is_string($values[$key]) || is_bool($values[$key])),
            'A scalar field.',
        );

        return $values[$key];
    }

    private function enum(array $values, string|int $key): int|string
    {
        assert(array_key_exists($key, $values) && $values[$key] instanceof BackedEnum, 'An enum field.');

        return $values[$key]->value;
    }

    /**
     * A DTO without readable properties is the empty object, `{}`.
     *
     * @return array<string, int|float|string|bool|array|stdClass|null>|stdClass
     *
     * @throws NormalizerException
     */
    private function dto(array $values, string|int $key, FieldType $type): array|stdClass
    {
        // Narrowing does not survive a call: fetch the normalizer first.
        $normalizer = $this->nested($type);
        assert(array_key_exists($key, $values) && is_object($values[$key]), 'A DTO field.');

        $data = $normalizer->normalize($values[$key]);

        return $data === [] ? new stdClass() : $data;
    }

    /**
     * @return list<int|float|string|bool|array|stdClass|null>
     *
     * @throws NormalizerException
     */
    private function list(array $values, string|int $key, FieldType $type): array
    {
        $item = $type->item;
        assert($item !== null && array_key_exists($key, $values) && is_array($values[$key]), 'A list field.');

        $items = $item->kind->isScalar() || $item->class === null
            ? Payload::outputList($values[$key], (string) $key, $item->kind)
            : Payload::outputObjectList($values[$key], (string) $key, $item->class);
        $list = [];
        foreach (array_keys($items) as $index) {
            $list[] = $this->toJson($items, $index, $item);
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
