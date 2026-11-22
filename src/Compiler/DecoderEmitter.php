<?php

declare(strict_types=1);

namespace Waffle\Commons\Serializer\Compiler;

use Waffle\Commons\Utils\Dto\Shape\DtoShape;
use Waffle\Commons\Utils\Dto\Shape\Enum\TypeKind;
use Waffle\Commons\Utils\Dto\Shape\FieldType;
use Waffle\Commons\Utils\Dto\Shape\InputField;

use function array_push;
use function implode;
use function sprintf;
use function ucfirst;

/**
 * Emits the decode half of a generated normalizer: its static `fromArray()`,
 * which checks each field through `Payload` and calls the DTO's constructor
 * with named arguments, plus one private helper per list of enums or DTOs. The
 * compiled twin of the interpreted {@see \Waffle\Commons\Serializer\Normalizer\ShapeDecoder}.
 *
 * @internal The {@see NormalizerCompiler}'s decode emitter; not an application API.
 */
final readonly class DecoderEmitter
{
    public function __construct(
        private CompilationGraph $graph,
    ) {}

    /**
     * @return list<string>
     */
    public function fromArray(DtoShape $shape, ClassContext $context): array
    {
        $lines = [
            '    /**',
            '     * @throws InvalidPayloadException',
            '     */',
            sprintf(
                "    public static function fromArray(#[\\SensitiveParameter] array \$data, string \$path = ''): \\%s",
                $shape->class,
            ),
            '    {',
            '        try {',
        ];

        if ($shape->inputs === []) {
            $lines[] = sprintf('            return new \\%s();', $shape->class);
        } else {
            $lines[] = sprintf('            return new \\%s(', $shape->class);
            foreach ($shape->inputs as $input) {
                $lines[] = sprintf('                %s: %s,', $input->name, $this->inputValue($input, $context));
            }

            $lines[] = '            );';
        }

        array_push(
            $lines,
            '        } catch (ValidationExceptionInterface|InvalidArgumentException $exception) {',
            '            throw Payload::rejected($exception, $path);',
            '        }',
            '    }',
        );

        return $lines;
    }

    /**
     * The argument for one constructor parameter. A required field is passed to
     * its check, which reports it missing; an optional one falls back to its
     * default, or to `null`.
     */
    private function inputValue(InputField $input, ClassContext $context): string
    {
        $decoded = $this->decodeField($input, $context);
        if ($input->required) {
            return $decoded;
        }

        $context->uses('array_key_exists');
        $key = PhpSource::quote($input->name);
        $present = sprintf('array_key_exists(%s, $data)', $key);

        if (!$input->type->nullable) {
            return sprintf('%s ? %s : %s', $present, $decoded, PhpSource::export($input->default));
        }

        if (!$input->hasDefault || $input->default === null) {
            return sprintf('%s && $data[%s] !== null ? %s : null', $present, $key, $decoded);
        }

        // Three outcomes (absent, null, a value): a match, not a nested ternary.
        return implode("\n", [
            'match (true) {',
            sprintf('                    !%s => %s,', $present, PhpSource::export($input->default)),
            sprintf('                    $data[%s] === null => null,', $key),
            sprintf('                    default => %s,', $decoded),
            '                }',
        ]);
    }

    /**
     * A list of enums or of DTOs is decoded by a private helper, one per field.
     */
    private function decodeField(InputField $input, ClassContext $context): string
    {
        $type = $input->type;
        $key = PhpSource::quote($input->name);
        if ($type->kind !== TypeKind::List) {
            return $this->decode($type, '$data', $key, '$path');
        }

        $item = CompilationGraph::itemOf($type);
        if ($item->kind->isScalar()) {
            return sprintf('Payload::%sList($data, %s, $path)', $item->kind->value, $key);
        }

        $context->uses('array_keys');
        $helper = 'listOf' . ucfirst($input->name);
        $context->addHelper([
            '    /**',
            sprintf('     * @return list<\\%s>', CompilationGraph::classOf($item)),
            '     *',
            '     * @throws InvalidPayloadException',
            '     */',
            sprintf(
                '    private static function %s(#[\\SensitiveParameter] array $data, string $path): array',
                $helper,
            ),
            '    {',
            sprintf('        $items = Payload::list($data, %s, $path);', $key),
            sprintf('        $field = Payload::path($path, %s);', $key),
            '',
            '        $list = [];',
            '        foreach (array_keys($items) as $index) {',
            sprintf('            $list[] = %s;', $this->decode($item, '$items', '$index', '$field')),
            '        }',
            '',
            '        return $list;',
            '    }',
        ]);

        return sprintf('self::%s($data, $path)', $helper);
    }

    /**
     * The constructor argument for `$data[$key]`, a non-list value of `$type`,
     * checked in place by `Payload`. `$data`, `$key` and `$path` are PHP
     * expressions.
     */
    private function decode(FieldType $type, string $data, string $key, string $path): string
    {
        $where = sprintf('%s, %s, %s', $data, $key, $path);

        return match ($type->kind) {
            TypeKind::Int, TypeKind::Float, TypeKind::String, TypeKind::Bool => sprintf(
                'Payload::%s(%s)',
                $type->kind->value,
                $where,
            ),
            TypeKind::Enum => sprintf(
                '\\%1$s::tryFrom(Payload::%2$s(%3$s)) ?? Payload::unknownCase(\\%1$s::cases(), %4$s, %5$s)',
                CompilationGraph::classOf($type),
                $type->backing === TypeKind::Int ? 'int' : 'string',
                $where,
                $path,
                $key,
            ),
            TypeKind::Dto, TypeKind::List => sprintf(
                '%s::fromArray(Payload::object(%s), Payload::path(%s, %s))',
                $this->graph->nameOf(CompilationGraph::classOf($type)),
                $where,
                $path,
                $key,
            ),
        };
    }
}
