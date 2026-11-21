<?php

declare(strict_types=1);

namespace Waffle\Commons\Serializer\Command;

use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Waffle\Commons\Contracts\Attribute\Dto;
use Waffle\Commons\Contracts\Console\CommandInterface;
use Waffle\Commons\Contracts\Console\Enum\ExitCode;
use Waffle\Commons\Contracts\Console\InputInterface;
use Waffle\Commons\Contracts\Console\OutputInterface;
use Waffle\Commons\Serializer\Compiler\NormalizerCompiler;
use Waffle\Commons\Serializer\Normalizer\CompiledNormalizerLoader;
use Waffle\Commons\Utils\Dto\Shape\DtoShapeReader;
use Waffle\Commons\Utils\Exception\UnsupportedDtoShapeException;
use Waffle\Commons\Utils\File\AtomicFile;
use Waffle\Commons\Utils\File\PhpLint;
use Waffle\Commons\Utils\Service\ClassParser;

use function array_key_exists;
use function basename;
use function class_exists;
use function count;
use function file_exists;
use function file_get_contents;
use function glob;
use function is_dir;
use function mkdir;
use function sort;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function unlink;

/**
 * `waffle serializer:compile` — compiles the normalizer of every `#[Dto]` class
 * under a source directory, for the `WAFFLE_AOT=1` fast path (API-02).
 *
 * It finds the DTOs by scanning the PHP files (the class name comes from
 * `utils`' tokenizer-based `ClassParser`), hands them to the
 * {@see NormalizerCompiler}, and writes one file per class, each atomically, into
 * the directory {@see CompiledNormalizerLoader} reads. A file a previous run
 * generated for a DTO that no longer exists is removed; any other file in the
 * directory is left alone.
 *
 * Like `container:compile`, it runs at build time, after every change to a DTO.
 */
final readonly class CompileCommand implements CommandInterface
{
    public const string DEFAULT_SOURCE = 'src';

    public function __construct(
        private NormalizerCompiler $compiler = new NormalizerCompiler(),
        private ClassParser $parser = new ClassParser(),
        private DtoShapeReader $reader = new DtoShapeReader(),
    ) {}

    #[\Override]
    public function getName(): string
    {
        return 'serializer:compile';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Compiles the normalizer of every #[Dto] class for the WAFFLE_AOT=1 fast path.';
    }

    #[\Override]
    public function getHelp(): string
    {
        return (
            "Scans the source directory for #[Dto] classes and writes their compiled\n"
            . "normalizers, one file per class, where the WAFFLE_AOT=1 loader reads them.\n"
            . "Re-run it after any change to a DTO.\n\n"
            . "  --source=<dir>          Where the DTOs live (default: src).\n"
            . "  --output=<dir>          Where to write (default: var/cache/serializer).\n"
            . '  --namespace=<namespace> The namespace of the generated classes (default: Waffle\\Generated\\Serializer).'
        );
    }

    #[\Override]
    public function getSynopsis(): string
    {
        return 'serializer:compile [--source=<dir>] [--output=<dir>] [--namespace=<namespace>]';
    }

    #[\Override]
    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $source = $input->getOption('source') ?? self::DEFAULT_SOURCE;
        $target = $input->getOption('output') ?? CompiledNormalizerLoader::DEFAULT_DIRECTORY;
        $namespace = $input->getOption('namespace') ?? NormalizerCompiler::DEFAULT_NAMESPACE;

        if (!is_dir($source)) {
            $output->writeError(sprintf('The source directory "%s" does not exist.', $source));

            return ExitCode::NO_INPUT->value;
        }

        $classes = $this->dtoClasses($source, $output);

        try {
            $files = $this->compiler->compile($classes, $namespace);
        } catch (UnsupportedDtoShapeException $exception) {
            $output->writeError(sprintf('Serializer compilation failed: %s', $exception->getMessage()));

            return ExitCode::DATA_ERR->value;
        } catch (InvalidArgumentException) {
            // The compiler refuses a namespace it would embed verbatim: `php -l` alone passes an injected statement.
            $output->writeError(sprintf(
                '--namespace must be a PHP qualified name (letters, digits, "_", separated by "\\"), "%s" given.',
                $namespace,
            ));

            return ExitCode::USAGE->value;
        }

        $lintFailed = false;
        if (!self::write($target, $files, $lintFailed)) {
            $output->writeError(
                $lintFailed
                    ? sprintf(
                        'A generated file failed (or could not get) the PHP syntax check; "%s" was not updated.',
                        $target,
                    )
                    : sprintf('Cannot write the compiled normalizers to "%s".', $target),
            );

            return ExitCode::CONFIG->value;
        }

        $output->writeLine(sprintf('Compiled %d DTO normalizer(s) to "%s".', count($classes), $target));

        return ExitCode::SUCCESS->value;
    }

    /**
     * The `#[Dto]` classes declared under `$directory`, sorted by name.
     *
     * @return list<class-string>
     */
    private function dtoClasses(string $directory, OutputInterface $output): array
    {
        $classes = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $directory,
            FilesystemIterator::SKIP_DOTS,
        ));
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $class = $this->parser->className($file->getPathname());
            if (!class_exists($class) || new ReflectionClass($class)->getAttributes(Dto::class) === []) {
                continue;
            }

            // One rule with the interpreted provider (M-api-async-09): a #[Dto] the reader does not build (an
            // enum, an abstract class) is skipped and named, not a reason to fail the whole tree.
            $reason = $this->reader->whyUnsupported($class);
            if ($reason !== null) {
                $output->writeLine(sprintf('Skipped %s: %s.', $class, $reason));

                continue;
            }

            $classes[] = $class;
        }

        sort($classes);

        return $classes;
    }

    /**
     * Writes each file atomically (a temporary file renamed over it), then
     * removes the generated files no DTO needs any more.
     *
     * @param array<string, string> $files File name => PHP source.
     */
    private static function write(string $directory, array $files, bool &$lintFailed = false): bool
    {
        if (file_exists($directory) && !is_dir($directory)) {
            return false;
        }

        if (!is_dir($directory) && !mkdir($directory, 0o755, true) && !is_dir($directory)) {
            return false;
        }

        foreach ($files as $name => $source) {
            // Whole or not at all, and a generated PHP file is linted before it replaces the last one.
            $verify = str_ends_with($name, '.php')
                ? static function (string $temporary) use (&$lintFailed): bool {
                    // False too when the check cannot run (no checker, or frankenphp): nothing is replaced.
                    $lintFailed = !PhpLint::passes($temporary);

                    return !$lintFailed;
                }
                : null;
            try {
                $written = AtomicFile::write($directory . '/' . $name, $source, verify: $verify);
            } catch (\Random\RandomException) {
                return false;
            }

            if (!$written) {
                return false;
            }
        }

        $existing = glob($directory . '/*.php');
        foreach ($existing === false ? [] : $existing as $path) {
            if (array_key_exists(basename($path), $files)) {
                continue;
            }

            $contents = file_get_contents($path);
            if ($contents !== false && str_contains($contents, NormalizerCompiler::GENERATED_MARKER)) {
                unlink($path);
            }
        }

        return true;
    }
}
