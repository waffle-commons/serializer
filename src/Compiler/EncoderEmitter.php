<?php

declare(strict_types=1);

namespace Waffle\Commons\Serializer\Compiler;

use Waffle\Commons\Utils\Dto\Shape\DtoShape;
use Waffle\Commons\Utils\Dto\Shape\Enum\TypeKind;
use Waffle\Commons\Utils\Dto\Shape\FieldType;
use Waffle\Commons\Utils\Dto\Shape\OutputField;

use function sprintf;
use function var_export;

/**
 * Emits the encode half of a generated normalizer: its static `toArray()`,
 * which reads each output property and returns the DTO's JSON-ready form. The
 * compiled twin of the interpreted {@see \Waffle\Commons\Serializer\Normalizer\ShapeEncoder}.
 *
 * @internal The {@see NormalizerCompiler}'s encode emitter; not an application API.
 */
final readonly class EncoderEmitter
{
    public function __construct(
        private CompilationGraph $graph,
    ) {}

    /**
     * @return list<string>
     */
    public function toArray(DtoShape $shape, ClassContext $context): array
    {
        $entries = [];
        foreach ($shape->outputs as $output) {
            $entries[] = sprintf(
                '            %s => %s,',
                PhpSource::quote($output->name),
                $this->outputValue($output, $context),
            );
        }

        // A DTO without outputs emits `[]` and never throws; any other may hold a list, directly or nested.
        $lines = [
            '    /**',
            '     * @return array<string, int|float|string|bool|array|\\stdClass|null>',
            ...(
                $shape->outputs === []
                    ? []
                    : [
                        '     *',
                        '     * @throws NormalizerException When a list the DTO holds has an element of another kind than declared.',
                    ]
            ),
            '     */',
            sprintf('    public static function toArray(\\%s $dto): array', $shape->class),
            '    {',
        ];

        if ($entries === []) {
            return [...$lines, '        return [];', '    }'];
        }

        foreach ($context->locals as $local) {
            $lines[] = '        ' . $local;
        }

        if ($context->locals !== []) {
            $lines[] = '';
        }

        return [...$lines, '        return [', ...$entries, '        ];', '    }'];
    }

    private function outputValue(OutputField $output, ClassContext $context): string
    {
        $type = $output->type;
        $read = sprintf('$dto->%s', $output->name);

        if ($type->kind === TypeKind::Enum) {
            return $read . ($type->nullable ? '?->value' : '->value');
        }

        if (!$type->nullable || $type->kind !== TypeKind::Dto && $type->kind !== TypeKind::List) {
            return $this->encode($read, $output->name, $type, $context);
        }

        // A nullable object or list is read once into a local, so a `get` hook
        // runs once and the null check narrows the value.
        $local = '$' . $output->name . 'Value';
        $context->addLocal(sprintf('%s = %s;', $local, $read));

        return sprintf('%s === null ? null : %s', $local, $this->encode($local, $output->name, $type, $context));
    }

    /**
     * The JSON-ready form of a non-null value of `$type`.
     */
    private function encode(string $value, string $field, FieldType $type, ClassContext $context): string
    {
        return match ($type->kind) {
            TypeKind::Int, TypeKind::Float, TypeKind::String, TypeKind::Bool => $value,
            TypeKind::Enum => $value . '->value',
            TypeKind::Dto => $this->encodeDto($value, $type),
            TypeKind::List => $this->encodeList($value, $field, $type, $context),
        };
    }

    /**
     * A DTO without readable properties is cast to an object, so it encodes as
     * `{}` rather than `[]`.
     */
    private function encodeDto(string $value, FieldType $type): string
    {
        $class = CompilationGraph::classOf($type);
        $call = sprintf('%s::toArray(%s)', $this->graph->nameOf($class), $value);

        return $this->graph->hasNoOutputs($class) ? '(object) ' . $call : $call;
    }

    private function encodeList(string $value, string $field, FieldType $type, ClassContext $context): string
    {
        $item = CompilationGraph::itemOf($type);
        // The elements are checked against the declared kind, as the interpreted path does: PHP does not
        // enforce #[ListOf] on a DTO the application builds.
        if ($item->kind->isScalar()) {
            return sprintf(
                'Payload::outputList(%s, %s, \\%s::%s)',
                $value,
                var_export($field, true),
                TypeKind::class,
                $item->kind->name,
            );
        }

        $class = CompilationGraph::classOf($item);
        $list = sprintf('Payload::outputObjectList(%s, %s, \\%s::class)', $value, var_export($field, true), $class);

        $context->uses('array_map');
        if ($item->kind === TypeKind::Enum) {
            return sprintf(
                'array_map(static fn(\\%s $case): %s => $case->value, %s)',
                $class,
                $item->backing === TypeKind::Int ? 'int' : 'string',
                $list,
            );
        }

        if ($this->graph->hasNoOutputs($class)) {
            return sprintf(
                'array_map(static fn(\\%s $item): object => (object) %s::toArray($item), %s)',
                $class,
                $this->graph->nameOf($class),
                $list,
            );
        }

        return sprintf('array_map(%s::toArray(...), %s)', $this->graph->nameOf($class), $list);
    }
}
