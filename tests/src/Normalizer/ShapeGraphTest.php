<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Serializer\Normalizer;

use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\Serializer\Exception\InvalidPayloadException;
use Waffle\Commons\Serializer\Exception\NormalizerException;
use Waffle\Commons\Serializer\Normalizer\ShapeGraph;
use Waffle\Commons\Serializer\Normalizer\ShapeNormalizer;
use Waffle\Commons\Serializer\Normalizer\ShapeNormalizerProvider;
use Waffle\Commons\Utils\Dto\Shape\DtoShapeReader;
use WaffleTests\Commons\Serializer\AbstractTestCase;
use WaffleTests\Commons\Serializer\Fixture\Order;
use WaffleTests\Commons\Serializer\Fixture\OrderLine;
use WaffleTests\Commons\Serializer\Fixture\Status;
use WaffleTests\Commons\Serializer\Fixture\TreeNode;

/**
 * The interpreted path reads each DTO's shape once per call, through one graph, and never again per nested
 * value or list element.
 */
#[CoversClass(ShapeGraph::class)]
#[CoversClass(ShapeNormalizerProvider::class)]
#[CoversClass(ShapeNormalizer::class)]
final class ShapeGraphTest extends AbstractTestCase
{
    /**
     * A nested DTO is served from the graph only: a graph that lacks OrderLine's shape cannot build a line,
     * so nothing reads the class again behind it.
     */
    public function testNestedNormalizersComeFromTheGraphOnly(): void
    {
        $shapes = new DtoShapeReader()->readGraph(Order::class);
        static::assertArrayHasKey(OrderLine::class, $shapes);
        unset($shapes[OrderLine::class]);
        $order = new ShapeGraph($shapes)->get(Order::class);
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
     * An enum value finds its case among the cases the graph read once, never by reflecting again.
     */
    public function testEnumCasesComeFromTheGraph(): void
    {
        $shapes = new DtoShapeReader()->readGraph(Order::class);
        $order = new ShapeGraph($shapes, [Status::class => [Status::Paid]])->get(Order::class);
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

    public function testTheGraphReadsTheCasesOfTheEnumsItsInputsName(): void
    {
        $graph = ShapeGraph::of(new DtoShapeReader()->readGraph(Order::class));

        static::assertSame([Status::Draft, Status::Paid, Status::Shipped], $graph->cases(Status::class));
        static::assertNull($graph->cases(TreeNode::class));
    }

    public function testAClassOutsideTheGraphHasNoNormalizer(): void
    {
        $graph = new ShapeGraph(new DtoShapeReader()->readGraph(Order::class));

        static::assertNull($graph->get(TreeNode::class));
        static::assertNull($graph->get(Status::class));
    }

    public function testTheProviderServesAThousandLinesAndACycle(): void
    {
        $provider = new ShapeNormalizerProvider();
        $lines = [];
        for ($i = 0; $i < 1_000; $i++) {
            $lines[] = ['sku' => 'sku-' . $i, 'quantity' => $i + 1, 'unitPrice' => 2.5];
        }

        $order = $provider->get(Order::class)?->denormalize([
            'reference' => 'r',
            'status' => 'paid',
            'lines' => $lines,
            'history' => ['draft', 'paid'],
        ]);
        static::assertInstanceOf(Order::class, $order);
        static::assertCount(1_000, $order->lines);
        static::assertSame([Status::Draft, Status::Paid], $order->history);

        $data = $provider->get(Order::class)?->normalize($order);
        static::assertIsArray($data);
        static::assertSame(['draft', 'paid'], $data['history'] ?? null);

        $tree = $provider->get(TreeNode::class)?->denormalize(['label' => 'a', 'children' => [['label' => 'b']]]);
        static::assertInstanceOf(TreeNode::class, $tree);
    }
}
