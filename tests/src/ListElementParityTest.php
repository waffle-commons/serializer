<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Serializer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use stdClass;
use Waffle\Commons\Serializer\Exception\NormalizerException;
use Waffle\Commons\Serializer\Normalizer\NormalizerProviderInterface;
use Waffle\Commons\Serializer\Normalizer\Payload;
use Waffle\Commons\Serializer\Normalizer\ShapeDecoder;
use Waffle\Commons\Serializer\Normalizer\ShapeEncoder;
use Waffle\Commons\Serializer\Normalizer\ShapeNormalizer;
use Waffle\Commons\Serializer\Normalizer\ShapeNormalizerProvider;
use Waffle\Commons\Serializer\Serializer;
use WaffleTests\Commons\Serializer\Compiled\CompiledNormalizers;
use WaffleTests\Commons\Serializer\Fixture\Measures;
use WaffleTests\Commons\Serializer\Fixture\Order;
use WaffleTests\Commons\Serializer\Fixture\OrderLine;
use WaffleTests\Commons\Serializer\Fixture\Priority;
use WaffleTests\Commons\Serializer\Fixture\Status;

/**
 * PHP does not enforce #[ListOf] on a property, so a DTO the application builds may hold a list element of the
 * wrong kind. Both normalizers refuse it the same way, with the same message, instead of emitting it (the
 * compiled path did, as an object's public properties) or failing with a TypeError (the compiled path on a null).
 */
#[CoversClass(Payload::class)]
#[CoversClass(ShapeNormalizer::class)]
#[CoversClass(ShapeDecoder::class)]
#[CoversClass(ShapeEncoder::class)]
#[CoversClass(NormalizerException::class)]
final class ListElementParityTest extends AbstractTestCase
{
    /**
     * @return iterable<string, array{object, string}>
     */
    public static function wrongElements(): iterable
    {
        yield 'a string in an int list' => [
            self::build(Measures::class, [1, 'x'], [], [], []),
            'Field "counts[1]" must hold int, string given.',
        ];
        yield 'an object in a scalar list' => [
            self::build(Measures::class, [], [], [true, new stdClass()], []),
            'Field "flags[1]" must hold bool, stdClass given.',
        ];
        yield 'a null in an enum list' => [
            self::build(Measures::class, [], [], [], [Priority::Low, null]),
            'Field "priorities[1]" must hold ' . Priority::class . ', null given.',
        ];
        yield 'a string in an enum list' => [
            self::build(Measures::class, [], [], [], ['1']),
            'Field "priorities[0]" must hold ' . Priority::class . ', string given.',
        ];
        yield 'a null in a DTO list' => [
            self::build(Order::class, 'r', Status::Paid, [new OrderLine('s', 1, 1.0), null]),
            'Field "lines[1]" must hold ' . OrderLine::class . ', null given.',
        ];
        yield 'another class in a DTO list' => [
            self::build(Order::class, 'r', Status::Paid, [new stdClass()]),
            'Field "lines[0]" must hold ' . OrderLine::class . ', stdClass given.',
        ];
        yield 'a string in a nullable list' => [
            self::build(Measures::class, [], [], [], [], ['a', 2]),
            'Field "notes[1]" must hold string, int given.',
        ];
    }

    #[DataProvider('wrongElements')]
    public function testBothNormalizersRefuseAWrongListElementAlike(object $dto, string $message): void
    {
        foreach (self::providers() as $path => $normalizers) {
            try {
                new Serializer($normalizers)->serialize($dto);
                static::fail(sprintf('The %s path emitted the list.', $path));
            } catch (NormalizerException $exception) {
                static::assertSame($message, $exception->getMessage(), $path);
            }
        }
    }

    public function testAnIntInAFloatListIsEmittedAsAFloatOnBothPaths(): void
    {
        $dto = self::build(Measures::class, [1], [2, 0.5], [false], [Priority::High], ['n']);
        $outputs = [];
        foreach (self::providers() as $path => $normalizers) {
            $outputs[$path] = new Serializer($normalizers)->serialize($dto);
        }

        static::assertSame($outputs['compiled'], $outputs['interpreted']);
        static::assertStringContainsString('"ratios":[2.0,0.5]', $outputs['compiled']);
    }

    /**
     * A DTO built with lists its #[ListOf] does not allow, as an application can: PHP does not enforce it, and
     * reflection keeps the analyser from refusing what the test means to send.
     *
     * @param class-string $class
     * @param list<int|float|string|bool|object|array|null> $arguments
     */
    private static function build(string $class, int|float|string|bool|object|array|null ...$arguments): object
    {
        return new ReflectionClass($class)->newInstanceArgs($arguments) ?? static::fail('The DTO was not built.');
    }

    /**
     * @return array{compiled: NormalizerProviderInterface, interpreted: NormalizerProviderInterface}
     */
    private static function providers(): array
    {
        return ['compiled' => new CompiledNormalizers(), 'interpreted' => new ShapeNormalizerProvider()];
    }
}
