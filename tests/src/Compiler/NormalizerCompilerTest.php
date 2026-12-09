<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Serializer\Compiler;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\Serializer\Compiler\ClassContext;
use Waffle\Commons\Serializer\Compiler\CompilationGraph;
use Waffle\Commons\Serializer\Compiler\DecoderEmitter;
use Waffle\Commons\Serializer\Compiler\EncoderEmitter;
use Waffle\Commons\Serializer\Compiler\NormalizerCompiler;
use Waffle\Commons\Serializer\Compiler\PhpSource;
use Waffle\Commons\Utils\Exception\UnsupportedDtoShapeException;
use WaffleTests\Commons\Serializer\AbstractTestCase;
use WaffleTests\Commons\Serializer\Fixture\Clash\A\BC;
use WaffleTests\Commons\Serializer\Fixture\Clash\AB\C;
use WaffleTests\Commons\Serializer\Fixture\Fixtures;
use WaffleTests\Commons\Serializer\Fixture\Order;
use WaffleTests\Commons\Serializer\Fixture\Sealed;

use function array_keys;
use function array_reverse;
use function array_values;
use function class_exists;
use function file_put_contents;
use function getenv;
use function interface_exists;
use function preg_match_all;
use function scandir;
use function sprintf;
use function str_ends_with;

#[CoversClass(NormalizerCompiler::class)]
#[CoversClass(ClassContext::class)]
#[CoversClass(CompilationGraph::class)]
#[CoversClass(DecoderEmitter::class)]
#[CoversClass(EncoderEmitter::class)]
#[CoversClass(PhpSource::class)]
final class NormalizerCompilerTest extends AbstractTestCase
{
    /**
     * The golden files are the compiler's output for the fixture matrix; Mago
     * lints and analyzes them like hand-written code. After a deliberate change
     * to the compiler, regenerate them with `WAFFLE_UPDATE_GOLDEN=1 composer tests`.
     */
    public function testTheGeneratedFilesMatchTheGoldenFiles(): void
    {
        $files = new NormalizerCompiler()->compile(Fixtures::ROOTS, Fixtures::COMPILED_NAMESPACE);

        if (getenv('WAFFLE_UPDATE_GOLDEN') === '1') {
            foreach ($files as $name => $source) {
                file_put_contents(Fixtures::GOLDEN_DIRECTORY . '/' . $name, $source);
            }
        }

        static::assertSame($this->goldenFiles(), array_keys($files));
        foreach ($files as $name => $source) {
            static::assertStringEqualsFile(Fixtures::GOLDEN_DIRECTORY . '/' . $name, $source);
        }
    }

    /**
     * M-api-async-15: every class a generated file imports exists, so a rename of one
     * fails the build here rather than when the generated code is loaded.
     */
    public function testEveryClassTheGeneratedFilesImportExists(): void
    {
        $imports = [];
        foreach (new NormalizerCompiler()->compile(Fixtures::ROOTS, Fixtures::COMPILED_NAMESPACE) as $source) {
            $matches = [];
            preg_match_all('/^use ([A-Za-z0-9_\\\\]+);$/m', $source, $matches);
            $imports = [...$imports, ...($matches[1] ?? [])];
        }

        static::assertNotSame([], $imports);
        foreach ($imports as $import) {
            static::assertTrue(
                class_exists($import) || interface_exists($import),
                sprintf('The generated code imports "%s", which does not exist.', $import),
            );
        }
    }

    public function testRefusesANamespaceOrAnIndexThatIsNotAPhpName(): void
    {
        foreach ([
            ['App; echo 1;', 'CompiledNormalizers'],
            ['App',          'Bad-Index'],
        ] as [$namespace, $index]) {
            try {
                new NormalizerCompiler()->compile([], $namespace, $index);
                static::fail('The name was accepted.');
            } catch (InvalidArgumentException $exception) {
                static::assertStringContainsString('must be a PHP', $exception->getMessage());
            }
        }
    }

    public function testTheOutputDoesNotDependOnTheOrderOfTheRoots(): void
    {
        $compiler = new NormalizerCompiler();

        static::assertSame(
            $compiler->compile(Fixtures::ROOTS),
            $compiler->compile(array_values(array_reverse(Fixtures::ROOTS))),
        );
    }

    public function testTwoDtosThatFlattenToTheSameNameAreNumbered(): void
    {
        $files = new NormalizerCompiler()->compile([BC::class, C::class], 'App\\Generated');

        static::assertSame(
            [
                'CompiledNormalizers.php',
                'WaffleTestsCommonsSerializerFixtureClashABC2Normalizer.php',
                'WaffleTestsCommonsSerializerFixtureClashABCNormalizer.php',
                'serializer-manifest.json',
            ],
            array_keys($files),
        );
        // Sorted by class name, `…\Clash\AB\C` comes first (`B` sorts before `\`)
        // and keeps the plain name; `…\Clash\A\BC` is numbered.
        static::assertStringContainsString(
            '\WaffleTests\Commons\Serializer\Fixture\Clash\A\BC::class => new WaffleTestsCommonsSerializerFixtureClashABC2Normalizer(),',
            $files['CompiledNormalizers.php'] ?? '',
        );
    }

    public function testNoDtoCompilesToAnEmptyIndexInTheGivenNamespace(): void
    {
        $files = new NormalizerCompiler()->compile([], 'App\\Generated', 'Normalizers');

        static::assertSame(['Normalizers.php', 'serializer-manifest.json'], array_keys($files));
        $index = $files['Normalizers.php'] ?? '';
        static::assertStringContainsString("namespace App\\Generated;\n", $index);
        static::assertStringContainsString(
            'final readonly class Normalizers implements NormalizerProviderInterface',
            $index,
        );
        static::assertStringContainsString('$this->normalizers = [];', $index);
        static::assertStringNotContainsString('use function', $index);
    }

    public function testTheDefaultNamespaceAndIndex(): void
    {
        $files = new NormalizerCompiler()->compile([Order::class]);

        static::assertStringContainsString(
            "namespace Waffle\\Generated\\Serializer;\n",
            $files['CompiledNormalizers.php'] ?? '',
        );
    }

    public function testAClassThatIsNotADtoIsRefused(): void
    {
        $this->expectException(UnsupportedDtoShapeException::class);

        new NormalizerCompiler()->compile([Sealed::class]);
    }

    /**
     * @return list<string>
     */
    private function goldenFiles(): array
    {
        $entries = scandir(Fixtures::GOLDEN_DIRECTORY);
        if ($entries === false) {
            static::fail('The golden directory cannot be read.');
        }

        $files = [];
        foreach ($entries as $entry) {
            if (!str_ends_with($entry, '.php') && $entry !== NormalizerCompiler::MANIFEST) {
                continue;
            }

            $files[] = $entry;
        }

        return $files;
    }
}
