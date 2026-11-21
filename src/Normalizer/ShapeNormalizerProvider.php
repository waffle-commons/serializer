<?php

declare(strict_types=1);

namespace Waffle\Commons\Serializer\Normalizer;

use ReflectionClass;
use Waffle\Commons\Contracts\Attribute\Dto;
use Waffle\Commons\Serializer\Exception\NormalizerException;
use Waffle\Commons\Utils\Dto\Shape\DtoShapeReader;
use Waffle\Commons\Utils\Exception\UnsupportedDtoShapeException;

use function array_key_first;
use function class_exists;
use function enum_exists;

/**
 * Hands out a {@see ShapeNormalizer} for any `#[Dto]` class, reading its shape
 * on demand: the development path, with no build step.
 *
 * Each lookup reads the class and every DTO it reaches once, into a
 * {@see ShapeGraph} its nested normalizers come from, so a nested value or a list
 * element never reflects again. It caches nothing between lookups, so nothing
 * survives a worker request. A DTO that reaches a shape the serializer cannot
 * represent fails at the lookup, as it does at compile time. In production,
 * compile the normalizers with `serializer:compile` and serve the generated
 * index instead.
 */
final readonly class ShapeNormalizerProvider implements NormalizerProviderInterface
{
    public function __construct(
        private DtoShapeReader $reader = new DtoShapeReader(),
    ) {}

    /**
     * @throws NormalizerException When the class is a `#[Dto]` the serializer cannot represent.
     */
    #[\Override]
    public function get(string $class): ?DtoNormalizerInterface
    {
        if (
            !class_exists($class)
            || enum_exists($class)
            || new ReflectionClass($class)->getAttributes(Dto::class) === []
        ) {
            return null;
        }

        try {
            $shapes = $this->reader->readGraph($class);
        } catch (UnsupportedDtoShapeException $exception) {
            throw NormalizerException::unsupported($exception);
        }

        // The root comes first, under its declared name.
        $root = array_key_first($shapes);

        return $root === null ? null : ShapeGraph::of($shapes)->get($root);
    }
}
