<?php

declare(strict_types=1);

namespace Waffle\Commons\Serializer\Compiler;

use Waffle\Commons\Utils\Dto\Shape\DtoShape;
use Waffle\Commons\Utils\Dto\Shape\FieldType;

use function array_keys;
use function assert;
use function in_array;
use function str_replace;

/**
 * The DTOs one compilation covers, each with the name of its generated
 * normalizer class.
 *
 * @internal Shared by the {@see NormalizerCompiler}'s emitters; not an application API.
 */
final readonly class CompilationGraph
{
    /** @var array<class-string, string> */
    public array $names;

    /**
     * @param array<class-string, DtoShape> $shapes Every DTO the compilation reaches, sorted by class name.
     */
    public function __construct(
        public array $shapes,
    ) {
        $this->names = self::classNames(array_keys($shapes));
    }

    /**
     * The generated normalizer class of a DTO the compilation covers.
     */
    public function nameOf(string $class): string
    {
        $name = $this->names[$class] ?? null;
        assert($name !== null, 'Every DTO the shapes reach is compiled.');

        return $name;
    }

    /**
     * Whether the DTO has no readable property, so it encodes as `{}` rather than `[]`.
     */
    public function hasNoOutputs(string $class): bool
    {
        return ($this->shapes[$class] ?? null)?->outputs === [];
    }

    /**
     * @return class-string
     */
    public static function classOf(FieldType $type): string
    {
        $class = $type->class;
        assert($class !== null, 'A DTO or enum type names its class.');

        return $class;
    }

    public static function itemOf(FieldType $type): FieldType
    {
        $item = $type->item;
        assert($item !== null, 'A list type has an element type.');

        return $item;
    }

    /**
     * One generated class name per DTO: its namespaced name without separators,
     * plus `Normalizer`, numbered when two DTOs would collide.
     *
     * @param list<class-string> $classes
     *
     * @return array<class-string, string>
     */
    private static function classNames(array $classes): array
    {
        $names = [];
        foreach ($classes as $class) {
            $base = str_replace('\\', '', $class);
            $name = $base . 'Normalizer';
            for ($suffix = 2; in_array($name, $names, true); $suffix++) {
                $name = $base . $suffix . 'Normalizer';
            }

            $names[$class] = $name;
        }

        return $names;
    }
}
