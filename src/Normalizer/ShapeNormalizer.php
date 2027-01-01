<?php

declare(strict_types=1);

namespace Waffle\Commons\Serializer\Normalizer;

use stdClass;
use ValueError;
use Waffle\Commons\Serializer\Exception\InvalidPayloadException;
use Waffle\Commons\Serializer\Exception\NormalizerException;
use Waffle\Commons\Utils\Dto\Shape\DtoShape;

/**
 * Normalizes one DTO by interpreting its shape at run time.
 *
 * It is the fallback when no compiled normalizer exists (the development path),
 * and the reference the compiled normalizers are tested against: both call the
 * same {@see Payload} checks, so they accept, reject and emit the same things.
 *
 * Unlike the compiled normalizers it uses reflection: {@see ShapeEncoder} reads
 * the outputs (running their `get` hooks), and {@see ShapeDecoder} runs the
 * constructor, as a closure bound to a new instance, with named arguments
 * (running its `set` hooks). A field the payload omits is left out of the
 * arguments when the parameter has a default, so PHP applies it.
 */
final readonly class ShapeNormalizer implements DtoNormalizerInterface
{
    private ShapeEncoder $encoder;

    private ShapeDecoder $decoder;

    public function __construct(DtoShape $shape, NormalizerProviderInterface $normalizers)
    {
        $this->encoder = new ShapeEncoder($shape, $normalizers);
        $this->decoder = new ShapeDecoder($shape, $normalizers);
    }

    /**
     * @return array<string, int|float|string|bool|array|stdClass|null>
     *
     * @throws NormalizerException
     */
    #[\Override]
    public function normalize(object $dto): array
    {
        return $this->encoder->normalize($dto);
    }

    /**
     * @throws InvalidPayloadException
     * @throws NormalizerException
     * @throws ValueError When an argument names no parameter of the constructor (a shape built by hand).
     */
    #[\Override]
    public function denormalize(#[\SensitiveParameter] array $data, string $path = ''): object
    {
        return $this->decoder->denormalize($data, $path);
    }
}
