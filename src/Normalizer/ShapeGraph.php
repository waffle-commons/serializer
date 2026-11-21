<?php

declare(strict_types=1);

namespace Waffle\Commons\Serializer\Normalizer;

use BackedEnum;
use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use ReflectionEnum;
use ReflectionException;
use Waffle\Commons\Contracts\Attribute\Dto;
use Waffle\Commons\Serializer\Exception\NormalizerException;
use Waffle\Commons\Utils\Dto\Shape\DtoShape;
use Waffle\Commons\Utils\Dto\Shape\DtoShapeReader;
use Waffle\Commons\Utils\Exception\UnsupportedDtoShapeException;

use function array_key_exists;
use function assert;
use function class_exists;

/**
 * The interpreted normalizers of one lookup, each DTO shape and each enum's cases read at most once.
 *
 * {@see ShapeNormalizerProvider} builds one per lookup and hands it to the normalizer it returns, as the
 * provider of every nested DTO: a nested value or a list element reads its class on first use only, and finds
 * an enum's case among cases read once. Only what the payload or the object reaches is read. Nothing is kept
 * beyond the lookup: the provider builds a new graph each time and never holds one.
 *
 * @internal The interpreted path's own memo; applications use {@see ShapeNormalizerProvider}.
 */
final class ShapeGraph implements NormalizerProviderInterface
{
    /** @var array<string, DtoShape|null> The shapes read so far; null for a class that is not a DTO. */
    private array $shapes = [];

    /** @var array<string, list<BackedEnum>> The cases read so far, by enum. */
    private array $cases = [];

    public function __construct(
        private readonly DtoShapeReader $reader = new DtoShapeReader(),
    ) {}

    /**
     * @throws NormalizerException When the class is a `#[Dto]` the serializer cannot represent.
     */
    #[\Override]
    #[WorkerSafe(
        reason: 'a memo of one lookup: ShapeNormalizerProvider builds a graph per get() and keeps none, so nothing outlives the call',
    )]
    public function get(string $class): ?DtoNormalizerInterface
    {
        if (!array_key_exists($class, $this->shapes)) {
            $this->shapes[$class] = $this->read($class);
        }

        $shape = $this->shapes[$class];

        return $shape === null ? null : new ShapeNormalizer($shape, $this);
    }

    /**
     * The cases of a backed enum, read once per graph.
     *
     * @param class-string $enum
     *
     * @return list<BackedEnum>
     *
     * @throws NormalizerException When the enum cannot be reflected.
     */
    #[WorkerSafe(
        reason: 'a memo of one lookup: ShapeNormalizerProvider builds a graph per get() and keeps none, so nothing outlives the call',
    )]
    public function cases(string $enum): array
    {
        return $this->cases[$enum] ??= self::readCases($enum);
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

    /**
     * @throws NormalizerException
     */
    private function read(string $class): ?DtoShape
    {
        // One rule with serializer:compile (M-api-async-09): a #[Dto] enum is not a DTO; a #[Dto] class the
        // reader cannot build is still one, and fails below with its reason.
        if (!class_exists($class) || !DtoShapeReader::isDto($class)) {
            return null;
        }

        try {
            return $this->reader->read($class);
        } catch (UnsupportedDtoShapeException $exception) {
            throw NormalizerException::unsupported($exception);
        }
    }
}
