<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Serializer\Json;

use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use stdClass;
use Waffle\Commons\Serializer\Exception\InvalidPayloadException;
use Waffle\Commons\Serializer\Exception\MalformedPayloadException;
use Waffle\Commons\Serializer\Exception\PayloadTooLargeException;
use Waffle\Commons\Serializer\Json\JsonCodec;
use WaffleTests\Commons\Serializer\AbstractTestCase;

#[CoversClass(JsonCodec::class)]
#[CoversClass(MalformedPayloadException::class)]
#[CoversClass(PayloadTooLargeException::class)]
#[CoversClass(InvalidPayloadException::class)]
final class JsonCodecTest extends AbstractTestCase
{
    /**
     * A limit that is not positive is refused when the codec is built, not at the first request (a depth of 0
     * made json_decode() throw an untranslated ValueError, a 500).
     *
     * @return iterable<string, array{array{maxBytes?: int, maxDepth?: int}, string}>
     */
    public static function invalidLimits(): iterable
    {
        yield 'no bytes' => [['maxBytes' => 0], 'The JSON codec\'s maxBytes must be at least 1, 0 given.'];
        yield 'negative bytes' => [['maxBytes' => -1], 'The JSON codec\'s maxBytes must be at least 1, -1 given.'];
        yield 'no depth' => [['maxDepth' => 0], 'The JSON codec\'s maxDepth must be at least 1, 0 given.'];
        yield 'a depth past PHP\'s' => [
            ['maxDepth' => 2_147_483_648],
            'The JSON codec\'s maxDepth must be at most 2147483647, 2147483648 given.',
        ];
    }

    /**
     * @param array{maxBytes?: int, maxDepth?: int} $limits
     */
    #[DataProvider('invalidLimits')]
    public function testRefusesALimitItCannotHonour(array $limits, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new JsonCodec(...$limits);
    }

    public function testKeepsItsLimitsReadable(): void
    {
        $codec = new JsonCodec(maxBytes: 10, maxDepth: 3);

        static::assertSame(10, $codec->maxBytes);
        static::assertSame(3, $codec->maxDepth);
    }

    public function testAcceptsTheBoundariesOfEachLimit(): void
    {
        $lowest = new JsonCodec(maxBytes: 1, maxDepth: 1);
        static::assertSame(1, $lowest->maxBytes);
        static::assertSame(1, $lowest->maxDepth);

        $deepest = new JsonCodec(maxDepth: JsonCodec::MAX_DEPTH);
        static::assertSame(JsonCodec::MAX_DEPTH, $deepest->maxDepth);
        static::assertSame(['a' => 1], $deepest->decodeObject('{"a":1}'), 'The deepest limit json_decode() accepts.');
    }

    public function testDecodesAnObject(): void
    {
        $codec = new JsonCodec();

        static::assertSame(['a' => 1, 'b' => ['c' => true]], $codec->decodeObject('{"a": 1, "b": {"c": true}}'));
        static::assertSame([], $codec->decodeObject(' {} '));
        static::assertSame(JsonCodec::DEFAULT_MAX_BYTES, $codec->maxBytes);
        static::assertSame(JsonCodec::DEFAULT_MAX_DEPTH, $codec->maxDepth);
    }

    public function testABodyAtTheByteLimitIsDecodedAndOneByteMoreIsNot(): void
    {
        $codec = new JsonCodec(maxBytes: 9);

        static::assertSame(['a' => 12], $codec->decodeObject('{"a": 12}'));

        try {
            $codec->decodeObject('{"a": 123}');
            static::fail('The body was decoded.');
        } catch (PayloadTooLargeException $exception) {
            static::assertSame(413, $exception->getCode());
            static::assertSame(9, $exception->limit);
            static::assertSame('The payload is larger than 9 bytes.', $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedBodies(): iterable
    {
        yield 'truncated' => ['{"a": '];
        yield 'empty' => [''];
        yield 'not UTF-8' => ["{\"a\": \"\xB1\"}"];
        yield 'too deep' => ['{"a": {"b": {"c": 1}}}'];
    }

    #[DataProvider('malformedBodies')]
    public function testAMalformedOrTooDeepBodyIsA400(string $body): void
    {
        try {
            new JsonCodec(maxDepth: 3)->decodeObject($body);
            static::fail('The body was decoded.');
        } catch (MalformedPayloadException $exception) {
            static::assertSame(400, $exception->getCode());
            static::assertSame('The payload is not valid JSON.', $exception->getMessage());
            static::assertInstanceOf(JsonException::class, $exception->getPrevious());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonObjects(): iterable
    {
        yield 'a list' => ['[1, 2]'];
        yield 'a string' => ['"text"'];
        yield 'a number' => ['42'];
        yield 'null' => ['null'];
    }

    #[DataProvider('nonObjects')]
    public function testJsonThatIsNotAnObjectIsA422(string $body): void
    {
        try {
            new JsonCodec()->decodeObject($body);
            static::fail('The body was decoded.');
        } catch (InvalidPayloadException $exception) {
            static::assertSame('The payload must be a JSON object.', $exception->getMessage());
            static::assertNull($exception->getField());
        }
    }

    public function testEncodesUtf8WithItsFractionsAndSlashesKept(): void
    {
        $codec = new JsonCodec();

        static::assertSame('{"city":"Montréal/Nord","price":2.0,"list":[1]}', $codec->encode([
            'city' => 'Montréal/Nord',
            'price' => 2.0,
            'list' => [1],
        ]));
        static::assertSame('{}', $codec->encode(new stdClass()));
    }

    public function testAStringThatIsNotUtf8CannotBeEncoded(): void
    {
        $this->expectException(JsonException::class);

        new JsonCodec()->encode(['name' => "\xB1"]);
    }

    public function testTheLimitsAreWorkerSafeSoAContainerMayShareTheCodec(): void
    {
        // A validating hook cannot be readonly. A container locks on every boot (D-076), and its
        // dev-mode compliance scan (DIAG-02) refuses a shared service's mutable property unless it
        // carries #[WorkerSafe]: both limits are set once, at construction.
        foreach (['maxBytes', 'maxDepth'] as $limit) {
            $property = new ReflectionProperty(JsonCodec::class, $limit);

            static::assertCount(1, $property->getAttributes(WorkerSafe::class), $limit);
        }
    }
}
