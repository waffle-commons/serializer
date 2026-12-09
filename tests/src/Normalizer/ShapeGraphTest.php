<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Serializer\Normalizer;

use BackedEnum;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionClass;
use ReflectionProperty;
use stdClass;
use Waffle\Commons\Contracts\Attribute\Dto;
use Waffle\Commons\Serializer\Exception\InvalidPayloadException;
use Waffle\Commons\Serializer\Exception\NormalizerException;
use Waffle\Commons\Serializer\Normalizer\ShapeDecoder;
use Waffle\Commons\Serializer\Normalizer\ShapeEncoder;
use Waffle\Commons\Serializer\Normalizer\ShapeGraph;
use Waffle\Commons\Serializer\Normalizer\ShapeNormalizer;
use Waffle\Commons\Serializer\Normalizer\ShapeNormalizerProvider;
use WaffleTests\Commons\Serializer\AbstractTestCase;
use WaffleTests\Commons\Serializer\Fixture\AbstractDto\Base;
use WaffleTests\Commons\Serializer\Fixture\Mixed\Item;
use WaffleTests\Commons\Serializer\Fixture\Mixed\Kind;
use WaffleTests\Commons\Serializer\Fixture\Order;
use WaffleTests\Commons\Serializer\Fixture\OrderLine;
use WaffleTests\Commons\Serializer\Fixture\Status;
use WaffleTests\Commons\Serializer\Fixture\TreeNode;

/**
 * The interpreted path reads each DTO's shape and each enum's cases at most once per lookup, through one
 * graph, and only what the payload or the object reaches.
 */
#[CoversClass(ShapeGraph::class)]
#[CoversClass(ShapeNormalizerProvider::class)]
#[CoversClass(ShapeNormalizer::class)]
#[CoversClass(ShapeDecoder::class)]
#[CoversClass(ShapeEncoder::class)]
final class ShapeGraphTest extends AbstractTestCase
{
    /**
     * Every nested lookup goes through the graph's memo before any read: a class the memo already holds as
     * "not a DTO" is never read again, so a line cannot be built.
     */
    public function testANestedLookupIsServedFromTheMemoFirst(): void
    {
        $graph = new ShapeGraph();
        self::seed($graph, 'shapes', [OrderLine::class => null]);
        $order = $graph->get(Order::class);
        static::assertNotNull($order);

        static::assertInstanceOf(Order::class, $order->denormalize([
            'reference' => 'r',
            'status' => 'paid',
            'lines' => [],
        ]));

        $this->expectException(NormalizerException::class);
        $order->denormalize([
            'reference' => 'r',
            'status' => 'paid',
            'lines' => [['sku' => 's', 'quantity' => 1, 'unitPrice' => 1.5]],
        ]);
    }

    /**
     * An enum value finds its case among the cases the graph holds, never by reflecting again.
     */
    public function testEnumCasesAreServedFromTheMemoFirst(): void
    {
        $graph = new ShapeGraph();
        self::seed($graph, 'cases', [Status::class => [Status::Paid]]);
        $order = $graph->get(Order::class);
        static::assertNotNull($order);

        static::assertInstanceOf(Order::class, $order->denormalize([
            'reference' => 'r',
            'status' => 'paid',
            'lines' => [],
        ]));

        $this->expectException(InvalidPayloadException::class);
        $this->expectExceptionMessage('Field "status" must be one of "paid".');
        $order->denormalize(['reference' => 'r', 'status' => 'draft', 'lines' => []]);
    }

    /**
     * A thousand lines read OrderLine once, and only what the payload reaches is read: the optional Address
     * the payload leaves out is not.
     */
    public function testAThousandLinesReadEachShapeOnceAndOnlyWhatIsReached(): void
    {
        $graph = new ShapeGraph();
        $lines = [];
        for ($i = 0; $i < 1_000; $i++) {
            $lines[] = ['sku' => 'sku-' . $i, 'quantity' => $i + 1, 'unitPrice' => 2.5];
        }

        $order = $graph->get(Order::class)?->denormalize([
            'reference' => 'r',
            'status' => 'paid',
            'lines' => $lines,
            'history' => ['draft', 'paid'],
        ]);

        static::assertInstanceOf(Order::class, $order);
        static::assertCount(1_000, $order->lines);
        static::assertSame([Status::Draft, Status::Paid], $order->history);
        static::assertSame([Order::class, OrderLine::class], self::memo($graph, 'shapes'));
        static::assertSame([Status::class], self::memo($graph, 'cases'));
    }

    public function testTheProviderBuildsAGraphPerLookupAndServesACycle(): void
    {
        $provider = new ShapeNormalizerProvider();

        static::assertNull($provider->get(stdClass::class));
        static::assertNull($provider->get(Status::class));
        $tree = $provider->get(TreeNode::class)?->denormalize(['label' => 'a', 'children' => [['label' => 'b']]]);
        static::assertInstanceOf(TreeNode::class, $tree);
        static::assertCount(1, $tree->children);
    }

    /**
     * @param array<string, list<BackedEnum>|null> $values
     */
    private static function seed(ShapeGraph $graph, string $property, array $values): void
    {
        new ReflectionProperty(ShapeGraph::class, $property)->setValue($graph, $values);
    }

    /**
     * Nothing is kept between lookups: the provider holds its reader and nothing else, so a graph lives for
     * one lookup only.
     */
    public function testTheProviderKeepsNoGraphBetweenLookups(): void
    {
        $properties = array_map(
            static fn(ReflectionProperty $property): string => $property->getName(),
            new ReflectionClass(ShapeNormalizerProvider::class)->getProperties(),
        );

        static::assertSame(['reader'], $properties);
    }

    public function testADtoTheSerializerCannotRepresentIsALogicError(): void
    {
        $dto = new
            #[Dto]
            class([]) {
                /**
                 * @param list<int> $values
                 */
                public function __construct(
                    public array $values,
                ) {}
            };

        $this->expectException(NormalizerException::class);
        new ShapeGraph()->get($dto::class);
    }

    /**
     * M-api-async-09: one rule with the compiler. A #[Dto] enum has no normalizer; a #[Dto] class the reader cannot
     * build is a logic error with its reason, never a silent "no normalizer".
     */
    public function testAnEnumMarkedDtoHasNoNormalizerAndAnAbstractDtoIsALogicError(): void
    {
        $provider = new ShapeNormalizerProvider();

        static::assertNull($provider->get(Kind::class));
        static::assertNotNull($provider->get(Item::class));

        $this->expectException(NormalizerException::class);
        $this->expectExceptionMessage('is not instantiable');
        $provider->get(Base::class);
    }

    public function testAnEnumItCannotReflectIsALogicError(): void
    {
        $this->expectException(NormalizerException::class);
        ShapeGraph::readCases(Order::class);
    }

    /**
     * The keys of one of the graph's memos, in the order they were read.
     *
     * @return list<string>
     */
    private static function memo(ShapeGraph $graph, string $property): array
    {
        $memo = [new ReflectionProperty(ShapeGraph::class, $property)->getValue($graph)];
        if (!is_array($memo[0])) {
            return [];
        }

        $keys = [];
        foreach (array_keys($memo[0]) as $key) {
            if (!is_string($key)) {
                continue;
            }

            $keys[] = $key;
        }

        return $keys;
    }
}
