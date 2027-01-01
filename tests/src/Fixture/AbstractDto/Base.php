<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Serializer\Fixture\AbstractDto;

use Waffle\Commons\Contracts\Attribute\Dto;

/**
 * An abstract class marked #[Dto]: not instantiable, so still a DTO: both paths refuse it, with this reason.
 */
#[Dto]
abstract readonly class Base
{
    public function __construct(
        public string $name,
    ) {}
}
