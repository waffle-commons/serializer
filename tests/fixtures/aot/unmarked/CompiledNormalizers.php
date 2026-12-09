<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Serializer\Aot\Unmarked;

use Waffle\Commons\Serializer\Normalizer\DtoNormalizerInterface;
use Waffle\Commons\Serializer\Normalizer\NormalizerProviderInterface;

final readonly class CompiledNormalizers implements NormalizerProviderInterface
{
    #[\Override]
    public function get(string $class): ?DtoNormalizerInterface
    {
        return null;
    }
}
