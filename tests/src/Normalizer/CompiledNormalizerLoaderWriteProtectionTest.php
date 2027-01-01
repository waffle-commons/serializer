<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Serializer\Normalizer;

use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Waffle\Commons\Serializer\Compiler\NormalizerCompiler;
use Waffle\Commons\Serializer\Normalizer\CompiledNormalizerLoader;
use Waffle\Commons\Serializer\Normalizer\FallbackNormalizerProvider;
use Waffle\Commons\Serializer\Normalizer\ShapeNormalizerProvider;
use WaffleTests\Commons\Serializer\AbstractTestCase as TestCase;
use WaffleTests\Commons\Serializer\Fixture\Contact;

use function chmod;
use function class_exists;
use function clearstatcache;
use function file_put_contents;
use function is_dir;
use function is_file;
use function mkdir;
use function putenv;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * S-A08-02: a protected load refuses a build the worker process could rewrite,
 * so a file-write primitive in the worker never becomes code execution at the
 * next boot. Each test compiles into its own namespace: a refused build must
 * leave its classes undeclared, and a loaded one must not collide with another.
 */
#[CoversClass(CompiledNormalizerLoader::class)]
final class CompiledNormalizerLoaderWriteProtectionTest extends TestCase
{
    private const string NAMESPACE = 'WaffleTests\\Commons\\Serializer\\Aot\\Protection\\';

    /** A native file system: a bind mount from the host may report every file writable. */
    private string $directory = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/serializer-aot-' . uniqid('', true);
        putenv(CompiledNormalizerLoader::ENV_FLAG . '=1');
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv(CompiledNormalizerLoader::ENV_FLAG);
        self::remove($this->directory);
        parent::tearDown();
    }

    public function testAProtectedLoadRefusesABuildInADirectoryTheWorkerCanWrite(): void
    {
        $this->build('WritableDirectory', 0o444, 0o755);

        $this->assertRefused('WritableDirectory', 'writable by the worker');
    }

    public function testAProtectedLoadRefusesAFileTheWorkerCanWrite(): void
    {
        $this->build('WritableFile', 0o644, 0o555);

        $this->assertRefused('WritableFile', 'writable by the worker');
    }

    public function testAProtectedLoadRefusesAGroupWritableFile(): void
    {
        $this->build('GroupWritable', 0o464, 0o555);

        $this->assertRefused('GroupWritable', 'writable by the worker');
    }

    public function testAProtectedLoadServesABuildTheWorkerCannotWrite(): void
    {
        $this->build('ReadOnly', 0o444, 0o555);

        $provider = new CompiledNormalizerLoader(
            $this->directory,
            self::NAMESPACE . 'ReadOnly',
            interpreted: new ShapeNormalizerProvider(),
            requireWriteProtected: true,
        )->load();

        static::assertInstanceOf(FallbackNormalizerProvider::class, $provider);
        static::assertTrue(class_exists(self::NAMESPACE . 'ReadOnly\\CompiledNormalizers', false));
    }

    public function testAnUnprotectedLoadStillServesAWritableBuild(): void
    {
        $this->build('Unprotected', 0o644, 0o755);

        $provider = new CompiledNormalizerLoader(
            $this->directory,
            self::NAMESPACE . 'Unprotected',
            requireWriteProtected: false,
        )->load();

        static::assertInstanceOf(FallbackNormalizerProvider::class, $provider);
    }

    public function testALoadIsProtectedByDefault(): void
    {
        $this->build('ByDefault', 0o644, 0o755);
        $interpreted = new ShapeNormalizerProvider();

        $loader = new CompiledNormalizerLoader(
            $this->directory,
            self::NAMESPACE . 'ByDefault',
            interpreted: $interpreted,
        );

        static::assertSame($interpreted, $loader->load());
        static::assertFalse(class_exists(self::NAMESPACE . 'ByDefault\\CompiledNormalizers', false));
    }

    private function assertRefused(string $namespace, string $why): void
    {
        $interpreted = new ShapeNormalizerProvider();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with($this->stringContains($why));

        $loader = new CompiledNormalizerLoader(
            $this->directory,
            self::NAMESPACE . $namespace,
            logger: $logger,
            interpreted: $interpreted,
            requireWriteProtected: true,
        );

        static::assertSame($interpreted, $loader->load());
        static::assertFalse(
            class_exists(self::NAMESPACE . $namespace . '\\CompiledNormalizers', false),
            'A refused build is never included.',
        );
    }

    /**
     * Compiles one DTO into the work directory, then sets the files' and the directory's modes.
     */
    private function build(string $namespace, int $fileMode, int $directoryMode): void
    {
        mkdir($this->directory, 0o755, true);
        $files = new NormalizerCompiler()->compile([Contact::class], self::NAMESPACE . $namespace);
        foreach ($files as $name => $source) {
            file_put_contents($this->directory . '/' . $name, $source);
            chmod($this->directory . '/' . $name, $fileMode);
        }

        chmod($this->directory, $directoryMode);
        clearstatcache();
    }

    private static function remove(string $path): void
    {
        if (is_file($path)) {
            unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        chmod($path, 0o755);
        $entries = scandir($path);
        foreach ($entries === false ? [] : $entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            self::remove($path . '/' . $entry);
        }

        rmdir($path);
    }
}
