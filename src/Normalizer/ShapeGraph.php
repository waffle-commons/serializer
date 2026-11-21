<?php

declare(strict_types=1);

namespace Waffle\Commons\Serializer\Normalizer;

use BackedEnum;
use ReflectionEnum;
use ReflectionException;
use Waffle\Commons\Serializer\Exception\NormalizerException;
use Waffle\Commons\Utils\Dto\Shape\DtoShape;
use Waffle\Commons\Utils\Dto\Shape\Enum\TypeKind;
use Waffle\Commons\Utils\Dto\Shape\FieldType;

use function array_key_exists;
use function assert;

/**
 * The normalizers of one DTO graph, built from shapes read once.
 *
 * {@see ShapeNormalizerProvider} reads a DTO and every DTO it reaches in one pass and hands its normalizer
 * this graph, so a nested DTO or a list element never reflects on its class again, and an enum value finds
 * its case among cases read once. It is immutable and built for one lookup: nothing outlives the call that
 * asked for it.
 */
final readonly class ShapeGraph implements NormalizerProviderInterface
{
    /**
     * @param array<class-string, DtoShape>    $shapes Keyed by class name.
     * @param array<string, list<BackedEnum>> $cases  The cases of the enums the shapes read, keyed by enum.
     */
    public function __construct(
        private array $shapes,
        private array $cases = [],
    ) {}

    /**
     * The graph of these shapes, with the cases of every enum their inputs read, each enum reflected once.
     *
     * @param array<class-string, DtoShape> $shapes
     *
     * @throws NormalizerException When an enum cannot be reflected.
     */
    public static function of(array $shapes): self
    {
        $cases = [];
        foreach ($shapes as $shape) {
            foreach ($shape->inputs as $input) {
                $type = $input->type;
                while ($type->kind === TypeKind::List && $type->item instanceof FieldType) {
                    $type = $type->item;
                }

                if ($type->kind !== TypeKind::Enum || $type->class === null || array_key_exists($type->class, $cases)) {
                    continue;
                }

                $cases[$type->class] = self::readCases($type->class);
            }
        }

        return new self($shapes, $cases);
    }

    /**
     * The cases of a backed enum, read once by the graph, or null when the graph did not read it.
     *
     * @return list<BackedEnum>|null
     */
    public function cases(string $enum): ?array
    {
        return $this->cases[$enum] ?? null;
    }

    /**
     * The cases of a backed enum, by reflection.
     *
     * @param class-string $enum
     *
     * @return list<BackedEnum>
     *
     * @throws NormalizerException When the enum cannot be reflected.
     */
    public static function readCases(string $enum): array
    {
        try {
            $reflection = new ReflectionEnum($enum);
        } catch (ReflectionException $exception) {
            throw NormalizerException::unbuildable($enum, $exception);
        }

        $cases = [];
        foreach ($reflection->getCases() as $case) {
            $instance = $case->getValue();
            assert($instance instanceof BackedEnum, 'The shape types a backed enum.');
            $cases[] = $instance;
        }

        return $cases;
    }

    #[\Override]
    public function get(string $class): ?DtoNormalizerInterface
    {
        return array_key_exists($class, $this->shapes) ? new ShapeNormalizer($this->shapes[$class], $this) : null;
    }
}
