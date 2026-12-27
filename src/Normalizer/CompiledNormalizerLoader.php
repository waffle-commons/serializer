<?php

declare(strict_types=1);

namespace Waffle\Commons\Serializer\Normalizer;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use Throwable;
use Waffle\Commons\Serializer\Compiler\NormalizerCompiler;

use function array_key_exists;
use function array_keys;
use function basename;
use function class_exists;
use function clearstatcache;
use function file_get_contents;
use function fileperms;
use function filesize;
use function getenv;
use function hash;
use function hash_equals;
use function in_array;
use function is_array;
use function is_file;
use function is_string;
use function is_writable;
use function json_decode;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function strtolower;

/**
 * Loads the normalizers `serializer:compile` wrote, for the `WAFFLE_AOT=1`
 * fast path (API-02; the AOT-01 pattern of RFC-019).
 *
 * With the flag on and the compiled files present, `load()` returns the compiled
 * index, backed by the interpreted provider for any DTO the last compilation did
 * not cover. In every other case — the flag off (the development default), the
 * files missing, an index that does not load — it returns the interpreted
 * provider, which reads DTO shapes by reflection, and logs why when the flag
 * asked for more. The two are interchangeable: they accept, reject and word
 * errors the same way.
 *
 * The compiled files are not checked against the current code, so a stale build
 * serves stale normalizers: every successful load says so in the log, with the
 * command to rebuild. Loading happens once, at boot.
 *
 * Unless `requireWriteProtected` is turned off, a build the worker could rewrite is refused
 * before any of it is included (S-A08-02): the directory, the manifest or a
 * listed file writable by the running process, or group- or world-writable.
 */
final readonly class CompiledNormalizerLoader
{
    /** Environment flag that opts a worker into the compiled fast path. */
    public const string ENV_FLAG = 'WAFFLE_AOT';

    /** Where `serializer:compile` writes by default, relative to the application root. */
    public const string DEFAULT_DIRECTORY = 'var/cache/serializer';

    /** The largest manifest the loader reads: a build's manifest is a few kilobytes. */
    public const int MAX_MANIFEST_BYTES = 1_048_576;

    /** The command to re-run after any change to a DTO. */
    public const string REBUILD_COMMAND = 'bin/waffle serializer:compile';

    /** The group- and world-write permission bits. */
    private const int SHARED_WRITE_BITS = 0o022;

    /**
     * @param bool $requireWriteProtected When true, the default, a build the running process can write (the
     *                                    directory, the manifest or a listed file), or that is group- or
     *                                    world-writable, is refused and the interpreted provider serves: a
     *                                    file-write primitive in the worker must never become code execution at
     *                                    the next boot. Compile the build at image build, into a directory the
     *                                    worker cannot write; pass false in development only.
     */
    public function __construct(
        private string $directory,
        private string $namespace = NormalizerCompiler::DEFAULT_NAMESPACE,
        private string $index = NormalizerCompiler::DEFAULT_INDEX,
        private LoggerInterface $logger = new NullLogger(),
        private NormalizerProviderInterface $interpreted = new ShapeNormalizerProvider(),
        private bool $requireWriteProtected = true,
    ) {}

    public function load(): NormalizerProviderInterface
    {
        if (!self::enabled()) {
            return $this->interpreted;
        }

        $indexFile = $this->directory . '/' . $this->index . '.php';
        if (!is_file($indexFile)) {
            $this->logger->warning('AOT fast path enabled but no compiled normalizers were found; falling back to the interpreted serializer.', [
                'directory' => $this->directory,
            ]);

            return $this->interpreted;
        }

        $files = $this->trustedFiles();
        if ($files === null) {
            return $this->interpreted;
        }

        try {
            foreach ($files as $file) {
                require_once $file;
            }

            $class = $this->namespace . '\\' . $this->index;
            $compiled = class_exists($class) ? new ReflectionClass($class)->newInstance() : null;
            if (!$compiled instanceof NormalizerProviderInterface) {
                $this->logger->warning('The compiled normalizer index is missing or is not a normalizer provider; falling back to the interpreted serializer.', [
                    'class' => $class,
                ]);

                return $this->interpreted;
            }
        } catch (Throwable $exception) {
            $this->logger->warning('Failed to load the compiled normalizers; falling back to the interpreted serializer.', [
                'directory' => $this->directory,
                'error' => $exception->getMessage(),
            ]);

            return $this->interpreted;
        }

        $this->logger->warning('AOT compiled normalizers loaded — they are NOT validated against the current code; '
        . 'a stale build serves OUTDATED normalizers. Regenerate them with "'
        . self::REBUILD_COMMAND
        . '" after ANY change to a DTO.', [
            'directory' => $this->directory,
            'rebuild_command' => self::REBUILD_COMMAND,
        ]);

        return new FallbackNormalizerProvider($compiled, $this->interpreted);
    }

    /**
     * The files of the build, as its manifest names them, or null (and a warning) when the build cannot be
     * trusted. Only those files are ever required: each one a plain name in the directory, matching the
     * SHA-256 the manifest records, and carrying the generated marker, so a stray PHP file next to them never
     * runs. The manifest sits in the same directory and is not signed: it does not stop whoever can write the
     * directory, which is why the build belongs in one the workers cannot write.
     *
     * @return list<string>|null
     */
    private function trustedFiles(): ?array
    {
        $manifestPath = $this->directory . '/' . NormalizerCompiler::MANIFEST;
        $size = is_file($manifestPath) ? filesize($manifestPath) : false;
        if ($size !== false && $size > self::MAX_MANIFEST_BYTES) {
            return $this->untrusted('the manifest is larger than any build writes; rebuild it');
        }

        $manifest = is_file($manifestPath) ? file_get_contents($manifestPath) : false;
        $decoded = [is_string($manifest) ? json_decode($manifest, true, 4) : null];
        if (!is_array($decoded[0]) || !array_key_exists('files', $decoded[0]) || !is_array($decoded[0]['files'])) {
            return $this->untrusted('the build has no manifest (' . NormalizerCompiler::MANIFEST . '); rebuild it');
        }

        $listed = $decoded[0]['files'];
        $files = [];
        foreach (array_keys($listed) as $name) {
            $digest = [$listed[$name] ?? null];
            if (
                !is_string($name)
                || !is_string($digest[0])
                || !str_ends_with($name, '.php')
                || basename($name) !== $name
            ) {
                return $this->untrusted('the manifest names a file outside the build; rebuild it');
            }

            $path = $this->directory . '/' . $name;
            $source = is_file($path) ? file_get_contents($path) : false;
            if (
                !is_string($source)
                || !hash_equals($digest[0], hash('sha256', $source))
                || !str_contains($source, NormalizerCompiler::GENERATED_MARKER)
            ) {
                return $this->untrusted(sprintf('the file "%s" does not match its manifest; rebuild it', $name));
            }

            $files[] = $path;
        }

        if ($this->requireWriteProtected) {
            foreach ([$this->directory, $manifestPath, ...$files] as $path) {
                if (self::writable($path)) {
                    return $this->untrusted(sprintf(
                        '"%s" is writable by the worker or shared with other users; compile the build into a '
                        . 'directory the worker cannot write',
                        $path,
                    ));
                }
            }
        }

        return $files;
    }

    /**
     * Whether the running process can write `$path`, or its group or every user can.
     */
    private static function writable(string $path): bool
    {
        clearstatcache(true, $path);
        $mode = fileperms($path);

        return is_writable($path) || $mode === false || ($mode & self::SHARED_WRITE_BITS) !== 0;
    }

    /**
     * @return null Always: the build is not loaded.
     */
    private function untrusted(string $why): null
    {
        $this->logger->warning(
            sprintf('The compiled normalizers are not loaded: %s. Falling back to the interpreted serializer.', $why),
            [
                'directory' => $this->directory,
            ],
        );

        return null;
    }

    /**
     * Whether the `WAFFLE_AOT` flag is set to an on value (`1`, `true`, `on`, `yes`).
     */
    private static function enabled(): bool
    {
        $value = getenv(self::ENV_FLAG);

        return is_string($value) && in_array(strtolower($value), ['1', 'true', 'on', 'yes'], true);
    }
}
