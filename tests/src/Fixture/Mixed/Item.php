<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Serializer\Fixture\Mixed;

use Waffle\Commons\Contracts\Attribute\Dto;

/**
 * The one DTO of this folder: it compiles whatever else sits beside it.
 */
#[Dto]
final readonly class Item
{
    public function __construct(
        public string $name,
        public Kind $kind,
    ) {}
}
