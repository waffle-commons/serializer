<?php

declare(strict_types=1);

namespace Waffle\Commons\Serializer\Normalizer;

use Waffle\Commons\Serializer\Exception\NormalizerException;
use Waffle\Commons\Utils\Dto\Shape\DtoShapeReader;

/**
 * Hands out a {@see ShapeNormalizer} for any `#[Dto]` class, reading its shape
 * on demand: the development path, with no build step.
 *
 * Each lookup builds a new {@see ShapeGraph}: within it, each DTO the payload or
 * the object reaches, and each enum it reads, is reflected once, not once per
 * nested value or list element. Nothing is kept between lookups, so nothing
 * survives a worker request. In production, compile the normalizers with
 * `serializer:compile` and serve the generated index instead.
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
        return new ShapeGraph($this->reader)->get($class);
    }
}
