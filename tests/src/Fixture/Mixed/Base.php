<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Serializer\Fixture\Mixed;

use Waffle\Commons\Contracts\Attribute\Dto;

/**
 * An abstract class marked #[Dto]: not instantiable, so not a DTO either path builds.
 */
#[Dto]
abstract readonly class Base
{
    public function __construct(
        public string $name,
    ) {}
}
