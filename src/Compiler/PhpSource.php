<?php

declare(strict_types=1);

namespace Waffle\Commons\Serializer\Compiler;

use BackedEnum;

use function implode;
use function is_bool;
use function is_string;
use function sort;
use function sprintf;
use function str_replace;
use function var_export;

/**
 * Writes PHP source: a file around one class, and the literals the generated
 * code embeds.
 *
 * @internal The {@see NormalizerCompiler}'s source writer; not an application API.
 */
final readonly class PhpSource
{
    /**
     * One file: the header, its imports, then one class.
     *
     * @param list<string> $classes   The classes the body names.
     * @param list<string> $functions The functions the body calls.
     * @param list<string> $body
     */
    public static function file(string $namespace, array $classes, array $functions, array $body): string
    {
        sort($classes);
        sort($functions);

        $lines = ['<?php', '', 'declare(strict_types=1);', '', sprintf('namespace %s;', $namespace), ''];
        foreach ($classes as $class) {
            $lines[] = sprintf('use %s;', $class);
        }

        if ($functions !== []) {
            $lines[] = '';
            foreach ($functions as $function) {
                $lines[] = sprintf('use function %s;', $function);
            }
        }

        return implode("\n", [...$lines, '', ...$body]) . "\n";
    }

    /**
     * A parameter default as a PHP literal.
     *
     * @param int|float|string|bool|BackedEnum|array{}|null $value
     */
    public static function export(int|float|string|bool|BackedEnum|array|null $value): string
    {
        return match (true) {
            $value === null => 'null',
            $value === [] => '[]',
            is_bool($value) => $value ? 'true' : 'false',
            is_string($value) => self::quote($value),
            $value instanceof BackedEnum => sprintf('\\%s::%s', $value::class, $value->name),
            default => var_export($value, true),
        };
    }

    /**
     * A single-quoted PHP string literal.
     */
    public static function quote(string $value): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }
}
