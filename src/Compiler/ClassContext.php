<?php

declare(strict_types=1);

namespace Waffle\Commons\Serializer\Compiler;

use IgorPhp\IgorBundle\Attribute\WorkerSafe;

use function in_array;

/**
 * What the emitters collect while they generate ONE normalizer class: the
 * functions it imports, the private helpers it appends, and the locals its
 * `toArray()` assigns before it returns.
 *
 * A new context is made for each generated class and dropped with it, at build
 * time; no service holds one.
 *
 * @internal The {@see NormalizerCompiler}'s per-class generation context; not an application API.
 */
final class ClassContext
{
    /** @var list<string> */
    public private(set) array $functions = [];

    /** @var list<list<string>> */
    public private(set) array $helpers = [];

    /** @var list<string> */
    public private(set) array $locals = [];

    /**
     * Records a function the class calls, once.
     */
    #[WorkerSafe(
        reason: 'a build-time accumulator: NormalizerCompiler::compile() makes one per generated class and keeps none',
    )]
    public function uses(string $function): void
    {
        if (!in_array($function, $this->functions, true)) {
            $this->functions[] = $function;
        }
    }

    /**
     * @param list<string> $lines A private method appended to the class.
     */
    #[WorkerSafe(
        reason: 'a build-time accumulator: NormalizerCompiler::compile() makes one per generated class and keeps none',
    )]
    public function addHelper(array $lines): void
    {
        $this->helpers[] = $lines;
    }

    /**
     * An assignment `toArray()` makes before its return.
     */
    #[WorkerSafe(
        reason: 'a build-time accumulator: NormalizerCompiler::compile() makes one per generated class and keeps none',
    )]
    public function addLocal(string $assignment): void
    {
        $this->locals[] = $assignment;
    }
}
