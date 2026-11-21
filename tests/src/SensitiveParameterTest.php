<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Serializer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;
use Waffle\Commons\Serializer\Exception\InvalidPayloadException;
use Waffle\Commons\Serializer\Json\JsonCodec;
use Waffle\Commons\Serializer\Normalizer\NormalizerProviderInterface;
use Waffle\Commons\Serializer\Normalizer\ShapeNormalizer;
use Waffle\Commons\Serializer\Normalizer\ShapeNormalizerProvider;
use Waffle\Commons\Serializer\Serializer;
use WaffleTests\Commons\Serializer\Compiled\CompiledNormalizers;
use WaffleTests\Commons\Serializer\Fixture\Account;
use WaffleTests\Commons\Serializer\Fixture\Customer;

/**
 * A rejected body's secrets never sit in the serializer's own frames: every parameter of the decode chain that
 * holds the body is a `#[\SensitiveParameter]`, on the interpreted and the compiled path alike, so a trace
 * recorded with its arguments (`zend.exception_ignore_args=0`, as in development) shows none of it.
 */
#[CoversClass(Serializer::class)]
#[CoversClass(ShapeNormalizer::class)]
#[CoversClass(JsonCodec::class)]
final class SensitiveParameterTest extends AbstractTestCase
{
    /** A value no fixture holds, so any trace that shows it took it from the body. */
    private const string NEEDLE = 'n33dle-do-not-trace';

    /**
     * @return iterable<string, array{NormalizerProviderInterface, class-string, string}>
     */
    public static function rejectedBodies(): iterable
    {
        $root = '{"id":"c","email":"nope","password":"' . self::NEEDLE . '"}';
        $nested = '{"owner":' . $root . '}';

        yield 'interpreted, at the root' => [new ShapeNormalizerProvider(), Customer::class, $root];
        yield 'interpreted, nested' => [new ShapeNormalizerProvider(), Account::class, $nested];
        yield 'compiled, at the root' => [new CompiledNormalizers(), Customer::class, $root];
        yield 'compiled, nested' => [new CompiledNormalizers(), Account::class, $nested];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('rejectedBodies')]
    public function testARejectedBodyLeavesNoSecretInATrace(
        NormalizerProviderInterface $normalizers,
        string $class,
        string $json,
    ): void {
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            new Serializer($normalizers)->deserialize($json, $class);
            static::fail('The body was accepted.');
        } catch (InvalidPayloadException $exception) {
            static::assertSame([], self::framesHolding($exception, self::NEEDLE));
        } finally {
            if (is_string($previous)) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    /**
     * The serializer's own frames, across the exception chain, whose string or array arguments hold the
     * needle. Objects are skipped: an exception argument carries its own trace, which this walk reads.
     * PHP's internal frames are left out: ReflectionClass::newInstance() (the interpreted path only) holds
     * the constructor's arguments whatever the DTO marks, and the compiled path has no such frame.
     *
     * @return list<string>
     */
    private static function framesHolding(Throwable $exception, string $needle): array
    {
        $frames = [];
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            foreach ($current->getTrace() as $frame) {
                $class = $frame['class'] ?? null;
                if (
                    !is_string($class)
                    || !str_starts_with($class, 'Waffle\\Commons\\Serializer\\')
                    && !str_starts_with($class, 'WaffleTests\\Commons\\Serializer\\Compiled\\')
                ) {
                    continue;
                }

                if (self::holds($frame['args'] ?? [], $needle)) {
                    $frames[] = $class;
                }
            }
        }

        return $frames;
    }

    /**
     * Whether a string or an array among the arguments holds the needle.
     *
     * @param list<string|int|float|bool|array|object|null> $arguments
     */
    private static function holds(array $arguments, string $needle): bool
    {
        foreach ($arguments as $argument) {
            if (!is_string($argument) && !is_array($argument)) {
                continue;
            }

            if (str_contains(var_export($argument, true), $needle)) {
                return true;
            }
        }

        return false;
    }
}
